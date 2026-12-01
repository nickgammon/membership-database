<?php
/**
 * Groups: add, rename, delete.
 *
 * Groups do two jobs — they pick people out for a mailing, and the
 * Grants_Login flag decides who may use this system at all — so there are two
 * things this page must not let happen: deleting a group somebody is still in,
 * and taking away the access the person doing it is relying on.
 */
require_once __DIR__ . '/include/bootstrap.php';

Auth::requireLogin();

$id    = reqInt('id');
$isNew = getStr('new') !== '';

$errors = [];
$row    = null;

if (!$isNew && $id !== null) {
    $row = Database::fetchOne('SELECT * FROM `' . GROUP_TABLE . '` WHERE `Group_ID` = ?', [$id]);
    if (!$row) {
        Page::top('Not found');
        Page::notice('There is no group with that number. It may have been deleted.', 'error');
        echo '<p><a href="groups.php">Back to the groups</a></p>';
        Page::bottom();
        exit;
    }
}


/** How many members are in a group. */
function groupUseCount(int $groupId): int
{
    return Database::count(MEMBER_GROUP_TABLE, '`Group_ID` = ?', [$groupId]);
}


/** A few of the members in a group, as links, for an explanatory message. */
function groupMemberNames(int $groupId, int $limit = 6): string
{
    $rows = Database::fetchAll(
        'SELECT m.`Member_ID`, m.`Given_Name`, m.`Family_Name`, m.`Organisation`
           FROM `' . MEMBER_GROUP_TABLE . '` mg
           JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = mg.`Member_ID`
          WHERE mg.`Group_ID` = ?
          ORDER BY m.`Family_Name`, m.`Given_Name`
          LIMIT ' . (int) ($limit + 1),
        [$groupId]
    );
    $names = [];
    foreach (array_slice($rows, 0, $limit) as $m) {
        $n = trim($m['Given_Name'] . ' ' . $m['Family_Name']) ?: (string) $m['Organisation'];
        $names[] = he($n);
    }
    $text = implode(', ', $names);
    if (count($rows) > $limit) {
        $text .= ' and others';
    }
    return $text;
}


// ===========================================================================
// POST
// ===========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = postStr('action');

    // -----------------------------------------------------------------
    if ($action === 'delete' && $id !== null) {
        $inUse = groupUseCount($id);
        if ($inUse > 0) {
            $errors[] = sprintf(
                'This group cannot be deleted while %d member%s still in it. Take them out first — %s.',
                $inUse,
                $inUse === 1 ? ' is' : 's are',
                '<a href="members.php?status=all&group=' . $id . '">see who</a>'
            );
        } else {
            Database::execute('DELETE FROM `' . GROUP_TABLE . '` WHERE `Group_ID` = ?', [$id]);
            Auth::audit('group_deleted', 'Deleted group ' . $id . ': ' . $row['Name']);
            setFlash('Deleted the ' . $row['Name'] . ' group.', 'warn');
            redirect('groups.php');
        }
    }

    // -----------------------------------------------------------------
    if ($action === 'save') {
        $name        = postStr('Name');
        $description = postStr('Description');
        $grants      = postStr('Grants_Login') !== '' ? 1 : 0;
        $sortOrder   = reqInt('Sort_Order') ?? 0;

        if ($name === '') {
            $errors[] = 'A group needs a name.';
        } elseif (mb_strlen($name) > 60) {
            $errors[] = 'That name is too long: 60 characters at most.';
        } else {
            $clash = Database::fetchOne(
                'SELECT `Group_ID` FROM `' . GROUP_TABLE . '` WHERE `Name` = ?', [$name]
            );
            if ($clash && (int) $clash['Group_ID'] !== (int) $id) {
                $errors[] = 'There is already a group called ' . $name . '.';
            }
        }

        // Taking the login flag off a group could lock the person doing it out
        // of the system on their very next click, so check before, not after.
        if (!$isNew && $id !== null && (int) $row['Grants_Login'] === 1 && $grants === 0) {
            $otherGranting = (int) Database::fetchColumn(
                'SELECT COUNT(*)
                   FROM `' . MEMBER_GROUP_TABLE . '` mg
                   JOIN `' . GROUP_TABLE . '` g ON g.`Group_ID` = mg.`Group_ID`
                  WHERE mg.`Member_ID` = ? AND g.`Grants_Login` = 1 AND g.`Group_ID` <> ?',
                [Auth::memberId(), $id]
            );
            if ($otherGranting === 0) {
                $errors[] = 'You cannot take the login flag off ' . he($row['Name'])
                          . ', because it is the only group giving you access — you would be '
                          . 'locked out immediately.';
            }
        }

        if (!$errors) {
            $fields = [
                'Name'         => $name,
                'Description'  => $description !== '' ? $description : null,
                'Grants_Login' => $grants,
                'Sort_Order'   => $sortOrder,
            ];

            if ($isNew || $id === null) {
                $newId = Database::insert(GROUP_TABLE, $fields);
                Auth::audit('group_added', 'Added group ' . $newId . ': ' . $name);
                setFlash('Added the ' . $name . ' group.');
            } else {
                $newId = $id;
                Database::update(GROUP_TABLE, $fields, '`Group_ID` = ?', [$id]);

                // If the flag has just been withdrawn, the members of this
                // group may no longer be entitled to be logged in.  End their
                // sessions and let Auth decide again at the next login.
                if ((int) $row['Grants_Login'] === 1 && $grants === 0) {
                    foreach (Database::fetchList(
                        'SELECT `Member_ID` FROM `' . MEMBER_GROUP_TABLE . '` WHERE `Group_ID` = ?',
                        [$id]
                    ) as $memberId) {
                        if ((int) $memberId !== Auth::memberId()) {
                            Auth::revokeAll((int) $memberId);
                        }
                    }
                }

                Auth::audit('group_changed', 'Changed group ' . $id . ': ' . $name);
                setFlash('Saved.');
            }
            redirect('groups.php');
        }

        $row = array_merge($row ?? [], [
            'Group_ID'     => $id,
            'Name'         => $name,
            'Description'  => $description,
            'Grants_Login' => $grants,
            'Sort_Order'   => $sortOrder,
        ]);
    }
}


// ===========================================================================
// The list
// ===========================================================================
if ($row === null && !$isNew) {
    $groups = Database::fetchAll(
        'SELECT g.*,
                (SELECT COUNT(*) FROM `' . MEMBER_GROUP_TABLE . '` mg
                  WHERE mg.`Group_ID` = g.`Group_ID`) AS `Members`
           FROM `' . GROUP_TABLE . '` g
          ORDER BY g.`Sort_Order`, g.`Name`'
    );

    Page::top('Groups', '');
    ?>
    <p class="breadcrumb"><a href="setup.php">&larr; Setup</a></p>
    <h1>Groups</h1>
    <p class="count">
      Groups pick people out for a mailing. One of them also decides who may
      use this system.
    </p>

    <?php foreach ($errors as $e) { echo '<p class="notice notice-error">', $e, '</p>'; } ?>

    <table>
      <thead>
        <tr><th>Name</th><th>Members</th><th>Order</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($groups as $g): ?>
        <tr>
          <td>
            <a href="groups.php?id=<?= (int) $g['Group_ID'] ?>"><?= he($g['Name']) ?></a>
            <?php if ((int) $g['Grants_Login'] === 1): ?>
              <span class="badge">grants login</span>
            <?php endif; ?>
            <?php if ($g['Description']): ?>
              <span class="org"><?= he($g['Description']) ?></span>
            <?php endif; ?>
          </td>
          <td class="date">
            <?php if ((int) $g['Members'] > 0): ?>
              <a href="members.php?status=all&amp;group=<?= (int) $g['Group_ID'] ?>">
                <?= (int) $g['Members'] ?>
              </a>
            <?php else: ?>
              <span class="hint">none</span>
            <?php endif; ?>
          </td>
          <td class="date"><?= (int) $g['Sort_Order'] ?></td>
          <td class="date">
            <?php if ((int) $g['Members'] === 0): ?>
              <a href="groups.php?id=<?= (int) $g['Group_ID'] ?>">rename or delete</a>
            <?php else: ?>
              <a href="groups.php?id=<?= (int) $g['Group_ID'] ?>">rename</a>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <p class="actions"><a class="button" href="groups.php?new=1">Add a group</a></p>
    <?php
    Page::bottom();
    exit;
}


// ===========================================================================
// The edit form
// ===========================================================================
$inUse = (!$isNew && $id !== null) ? groupUseCount($id) : 0;
$title = $isNew ? 'Add a group' : (string) $row['Name'];

Page::top($isNew ? 'Add a group' : $title, '');
?>
<p class="breadcrumb"><a href="groups.php">&larr; All groups</a></p>
<h1><?= he($title) ?></h1>

<?php foreach ($errors as $e) { echo '<p class="notice notice-error">', $e, '</p>'; } ?>

<form method="post" action="groups.php<?= $isNew ? '?new=1' : '?id=' . (int) $id ?>" class="record">
  <?= csrfField() ?>
  <input type="hidden" name="action" value="save">

  <fieldset>
    <legend><?= $isNew ? 'New group' : 'Group' ?></legend>

    <p>
      <label for="Name">Name</label>
      <input type="text" id="Name" name="Name" value="<?= he($row['Name'] ?? '') ?>"
             maxlength="60" required autofocus>
      <span class="hint">Renaming is safe at any time; nothing in the code depends on the wording.</span>
    </p>

    <p>
      <label for="Description">Description</label>
      <input type="text" id="Description" name="Description"
             value="<?= he($row['Description'] ?? '') ?>" maxlength="255">
    </p>

    <div class="grid-2">
      <p>
        <label for="Sort_Order">Order</label>
        <input type="number" id="Sort_Order" name="Sort_Order" step="10"
               value="<?= (int) ($row['Sort_Order'] ?? 0) ?>">
        <span class="hint">Lowest first in lists. Leave gaps of ten so a new group can slot in.</span>
      </p>
      <p>
        <label>
          <input type="checkbox" name="Grants_Login" value="1"
                 <?= (int) ($row['Grants_Login'] ?? 0) === 1 ? ' checked' : '' ?>>
          Members of this group may log in
        </label>
        <span class="hint">
          This is the only thing that grants access. Tick it for the committee
          roles that maintain the database; leave it clear for mailing groups.
        </span>
      </p>
    </div>
  </fieldset>

  <p class="actions">
    <button type="submit" class="primary"><?= $isNew ? 'Add group' : 'Save' ?></button>
    <a class="clear" href="groups.php">Cancel</a>
  </p>
</form>

<?php if (!$isNew): ?>
  <section class="panel<?= $inUse === 0 ? ' danger' : '' ?>">
    <h2>Delete</h2>
    <?php if ($inUse > 0): ?>
      <p class="hint">
        This group cannot be deleted: <?= $inUse ?>
        member<?= $inUse === 1 ? '' : 's' ?>
        <?= $inUse === 1 ? 'is' : 'are' ?> still in it
        — <?= groupMemberNames((int) $id) ?>.
        <a href="members.php?status=all&amp;group=<?= (int) $id ?>">See them all</a>,
        take them out, and then it can go.
      </p>
    <?php else: ?>
      <p class="hint">Nobody is in this group, so it can be deleted.</p>
      <form method="post" action="groups.php?id=<?= (int) $id ?>"
            onsubmit="return confirm('Delete this group?');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="danger">Delete this group</button>
      </form>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php
Page::bottom();
