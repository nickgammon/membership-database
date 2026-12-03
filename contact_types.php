<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Contact types: add, rename, delete.
 *
 * Each type has a Kind, and the Kind is what the rest of the application acts
 * on — 'address' is what the label printer looks for, 'email' and 'phone' are
 * the columns on the member list, and 'date' makes the value be checked and
 * stored as a real date.  The wording of the Description is free; the Kind is
 * chosen from the list the code understands.
 *
 * A type in use cannot be deleted, because the contact details recorded
 * against it would go with it.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/MemberQuery.php';

Auth::requireCan('admin');

$id    = reqInt('id');
$isNew = getStr('new') !== '';

$errors = [];
$row    = null;

if (!$isNew && $id !== null) {
    $row = Database::fetchOne(
        'SELECT * FROM `' . CONTACT_TYPE_TABLE . '` WHERE `Contact_Type_ID` = ?', [$id]
    );
    if (!$row) {
        Page::top('Not found');
        Page::notice('There is no contact type with that number. It may have been deleted.', 'error');
        echo '<p><a href="contact_types.php">Back to the contact types</a></p>';
        Page::bottom();
        exit;
    }
}


/** How many contact details are recorded against a type. */
function typeUseCount(int $typeId): int
{
    return Database::count(CONTACT_TABLE, '`Contact_Type_ID` = ?', [$typeId]);
}


/** A few of the members who have a detail of this type, for a message. */
function typeMemberNames(int $typeId, int $limit = 6): string
{
    $rows = Database::fetchAll(
        'SELECT DISTINCT m.`Member_ID`, m.`Given_Name`, m.`Family_Name`, m.`Organisation`
           FROM `' . CONTACT_TABLE . '` c
           JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = c.`Member_ID`
          WHERE c.`Contact_Type_ID` = ?
          ORDER BY m.`Family_Name`, m.`Given_Name`
          LIMIT ' . (int) ($limit + 1),
        [$typeId]
    );
    $names = [];
    foreach (array_slice($rows, 0, $limit) as $m) {
        $n = trim($m['Given_Name'] . ' ' . $m['Family_Name']) ?: (string) $m['Organisation'];
        $names[] = '<a href="member.php?id=' . (int) $m['Member_ID'] . '">' . he($n) . '</a>';
    }
    $text = implode(', ', $names);
    if (count($rows) > $limit) {
        $text .= ' and others';
    }
    return $text;
}


/**
 * How many existing values of a type would fail the rules of a different
 * Kind.  Changing Mobile phone to a date would not break anything today, but
 * every one of those numbers would be refused the next time somebody edited
 * that member, so it is worth saying so before the change is made.
 */
function valuesFailingKind(int $typeId, string $kind): int
{
    $failures = 0;
    foreach (Database::fetchList(
        'SELECT `Contact` FROM `' . CONTACT_TABLE . '` WHERE `Contact_Type_ID` = ?', [$typeId]
    ) as $value) {
        $err = null;
        if (Contacts::clean($kind, (string) $value, $err) === null) {
            $failures++;
        }
    }
    return $failures;
}


// ===========================================================================
// POST
// ===========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = postStr('action');

    // -----------------------------------------------------------------
    if ($action === 'delete' && $id !== null) {
        $inUse = typeUseCount($id);
        if ($inUse > 0) {
            $errors[] = sprintf(
                'This contact type cannot be deleted: %d contact detail%s recorded against it, '
                . 'and %s would be deleted with it. Change or remove %s first — %s.',
                $inUse,
                $inUse === 1 ? ' is' : 's are',
                $inUse === 1 ? 'it' : 'they',
                $inUse === 1 ? 'it' : 'them',
                typeMemberNames($id)
            );
        } elseif (Database::count(CONTACT_TYPE_TABLE) <= 1) {
            $errors[] = 'This is the only contact type. Add another before deleting this one.';
        } else {
            Database::delete(CONTACT_TYPE_TABLE, '`Contact_Type_ID` = ?', [$id]);
            Auth::audit('contact_type_deleted', 'Deleted contact type ' . $id . ': ' . $row['Description']);
            setFlash('Deleted the ' . $row['Description'] . ' contact type.', 'warn');
            redirect('contact_types.php');
        }
    }

    // -----------------------------------------------------------------
    if ($action === 'save') {
        $description = postStr('Description');
        $kind        = postStr('Kind');
        $multiline   = postStr('Multiline') !== '' ? 1 : 0;
        $sortOrder   = reqInt('Sort_Order') ?? 0;

        if ($description === '') {
            $errors[] = 'A contact type needs a description.';
        } elseif (mb_strlen($description) > 100) {
            $errors[] = 'That description is too long: 100 characters at most.';
        } else {
            $clash = Database::fetchOne(
                'SELECT `Contact_Type_ID` FROM `' . CONTACT_TYPE_TABLE . '` WHERE `Description` = ?',
                [$description]
            );
            if ($clash && (int) $clash['Contact_Type_ID'] !== (int) $id) {
                $errors[] = 'There is already a contact type called ' . $description . '.';
            }
        }

        if (!array_key_exists($kind, MemberQuery::KINDS)) {
            $errors[] = 'Please choose what kind of detail this is.';
        }

        if (!$errors) {
            $fields = [
                'Description' => $description,
                'Kind'        => $kind,
                'Multiline'   => $multiline,
                'Sort_Order'  => $sortOrder,
            ];

            if ($isNew || $id === null) {
                $newId = Database::insert(CONTACT_TYPE_TABLE, $fields);
                Auth::audit('contact_type_added', 'Added contact type ' . $newId . ': ' . $description);
                setFlash('Added the ' . $description . ' contact type.');
            } else {
                $newId = $id;
                Database::update(CONTACT_TYPE_TABLE, $fields, '`Contact_Type_ID` = ?', [$id]);
                Auth::audit('contact_type_changed', 'Changed contact type ' . $id . ': ' . $description);

                $changedKind = $kind !== $row['Kind'];
                $bad = $changedKind ? valuesFailingKind($id, $kind) : 0;
                setFlash($bad > 0
                    ? sprintf('Saved. Note that %d existing value%s no longer fit%s the rules for %s, '
                            . 'and will be refused the next time that member is edited.',
                              $bad, $bad === 1 ? '' : 's', $bad === 1 ? 's' : '',
                              MemberQuery::KINDS[$kind])
                    : 'Saved.', $bad > 0 ? 'warn' : 'ok');
            }
            redirect('contact_types.php');
        }

        $row = array_merge($row ?? [], [
            'Contact_Type_ID' => $id,
            'Description'     => $description,
            'Kind'            => $kind,
            'Multiline'       => $multiline,
            'Sort_Order'      => $sortOrder,
        ]);
    }
}


// ===========================================================================
// The list
// ===========================================================================
if ($row === null && !$isNew) {
    $types = Database::fetchAll(
        'SELECT t.*,
                (SELECT COUNT(*) FROM `' . CONTACT_TABLE . '` c
                  WHERE c.`Contact_Type_ID` = t.`Contact_Type_ID`) AS `Used`
           FROM `' . CONTACT_TYPE_TABLE . '` t
          ORDER BY t.`Sort_Order`, t.`Description`'
    );

    Page::top('Contact types', '');
    ?>
    <p class="breadcrumb"><a href="setup.php">&larr; Setup</a></p>
    <h1>Contact types</h1>
    <p class="count">
      The kinds of contact detail a member can have. A member may have any
      number of any of them.
    </p>

    <?php foreach ($errors as $e) { echo '<p class="notice notice-error">', $e, '</p>'; } ?>

    <table>
      <thead>
        <tr><th>Description</th><th>Kind</th><th>In use</th><th>Order</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($types as $t): ?>
        <tr>
          <td>
            <a href="contact_types.php?id=<?= (int) $t['Contact_Type_ID'] ?>">
              <?= he($t['Description']) ?></a>
            <?php if ((int) $t['Multiline'] === 1): ?>
              <span class="badge">multi-line</span>
            <?php endif; ?>
          </td>
          <td><?= he(MemberQuery::KINDS[$t['Kind']] ?? $t['Kind']) ?></td>
          <td class="date">
            <?= (int) $t['Used'] > 0
                  ? (int) $t['Used']
                  : '<span class="hint">none</span>' ?>
          </td>
          <td class="date"><?= (int) $t['Sort_Order'] ?></td>
          <td class="date">
            <a href="contact_types.php?id=<?= (int) $t['Contact_Type_ID'] ?>">
              <?= (int) $t['Used'] === 0 ? 'rename or delete' : 'rename' ?></a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <p class="actions"><a class="button" href="contact_types.php?new=1">Add a contact type</a></p>
    <?php
    Page::bottom();
    exit;
}


// ===========================================================================
// The edit form
// ===========================================================================
$inUse = (!$isNew && $id !== null) ? typeUseCount($id) : 0;
$title = $isNew ? 'Add a contact type' : (string) $row['Description'];

Page::top($isNew ? 'Add a contact type' : $title, '');
?>
<p class="breadcrumb"><a href="contact_types.php">&larr; All contact types</a></p>
<h1><?= he($title) ?></h1>

<?php foreach ($errors as $e) { echo '<p class="notice notice-error">', $e, '</p>'; } ?>

<form method="post" action="contact_types.php<?= $isNew ? '?new=1' : '?id=' . (int) $id ?>" class="record">
  <?= csrfField() ?>
  <input type="hidden" name="action" value="save">

  <fieldset>
    <legend><?= $isNew ? 'New contact type' : 'Contact type' ?></legend>

    <p>
      <label for="Description">Description</label>
      <input type="text" id="Description" name="Description"
             value="<?= he($row['Description'] ?? '') ?>" maxlength="100" required autofocus>
      <span class="hint">
        What an editor sees in the list, such as "Work phone" or "Date of birth".
        Renaming is safe at any time.
      </span>
    </p>

    <p>
      <label for="Kind">Kind</label>
      <select id="Kind" name="Kind" required>
        <?php foreach (MemberQuery::KINDS as $value => $caption): ?>
          <option value="<?= he($value) ?>"
            <?= ($row['Kind'] ?? 'other') === $value ? ' selected' : '' ?>>
            <?= he($caption) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <span class="hint">
        What the rest of the system does with it, and how the value is checked.
        <?php if ($inUse > 0): ?>
          Changing this will not alter the <?= $inUse ?> value<?= $inUse === 1 ? '' : 's' ?>
          already recorded, but they will have to satisfy the new rules the next
          time they are edited.
        <?php endif; ?>
      </span>
    </p>

    <div class="grid-2">
      <p>
        <label for="Sort_Order">Order</label>
        <input type="number" id="Sort_Order" name="Sort_Order" step="10"
               value="<?= (int) ($row['Sort_Order'] ?? 0) ?>">
        <span class="hint">
          Lowest first. Also decides which address a label prefers when a member
          has more than one.
        </span>
      </p>
      <p>
        <label>
          <input type="checkbox" name="Multiline" value="1"
                 <?= (int) ($row['Multiline'] ?? 0) === 1 ? ' checked' : '' ?>>
          Several lines
        </label>
        <span class="hint">Tick for addresses, so the edit form offers a box rather than one line.</span>
      </p>
    </div>
  </fieldset>

  <p class="actions">
    <button type="submit" class="primary"><?= $isNew ? 'Add contact type' : 'Save' ?></button>
    <a class="clear" href="contact_types.php">Cancel</a>
  </p>
</form>

<?php if (!$isNew): ?>
  <section class="panel<?= $inUse === 0 ? ' danger' : '' ?>">
    <h2>Delete</h2>
    <?php if ($inUse > 0): ?>
      <p class="hint">
        This contact type cannot be deleted: <?= $inUse ?>
        contact detail<?= $inUse === 1 ? '' : 's' ?>
        <?= $inUse === 1 ? 'is' : 'are' ?> recorded against it, and
        <?= $inUse === 1 ? 'it' : 'they' ?> would be deleted too —
        <?= typeMemberNames((int) $id) ?>.
      </p>
    <?php else: ?>
      <p class="hint">Nothing is recorded against this type, so it can be deleted.</p>
      <form method="post" action="contact_types.php?id=<?= (int) $id ?>"
            onsubmit="return confirm('Delete this contact type?');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="danger">Delete this contact type</button>
      </form>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php
Page::bottom();
