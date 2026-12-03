<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Interests and skills: add, rename, delete.
 *
 * One page for both, because they are the same shape and MemberTags already
 * describes them. ?kind=interest or ?kind=skill chooses which.
 *
 * An entry held by any member cannot be deleted, because the members holding
 * it would quietly lose it.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/MemberTags.php';

Auth::requireCan('admin');

$kindName = getStr('kind');
$kind     = MemberTags::kind($kindName);

if ($kind === null) {
    Page::top('Not found');
    Page::notice('That is not a list this system keeps.', 'error');
    echo '<p><a href="setup.php">Back to setup</a></p>';
    Page::bottom();
    exit;
}

$id    = reqInt('id');
$isNew = getStr('new') !== '';

$errors = [];
$row    = null;

if (!$isNew && $id !== null) {
    $row = MemberTags::find($kindName, $id);
    if (!$row) {
        Page::top('Not found');
        Page::notice('There is no ' . $kind['one'] . ' with that number. It may have been deleted.', 'error');
        echo '<p><a href="tags.php?kind=' . he($kindName) . '">Back to the ' . he($kind['many']) . '</a></p>';
        Page::bottom();
        exit;
    }
}

/** This page's URL, for the kind in hand. */
function tagUrl(string $kindName, string $extra = ''): string
{
    return 'tags.php?kind=' . urlencode($kindName) . $extra;
}


// ===========================================================================
// POST
// ===========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = postStr('action');

    if ($action === 'delete' && $id !== null) {
        $inUse = MemberTags::useCount($kindName, $id);
        if ($inUse > 0) {
            $errors[] = sprintf(
                'This %s cannot be deleted while %d member%s %s it — %s. '
                . '<a href="members.php?status=all&amp;%s=%d">See them all</a>, '
                . 'take it off them, and then it can go.',
                $kind['one'], $inUse, $inUse === 1 ? '' : 's',
                $inUse === 1 ? 'has' : 'have',
                MemberTags::memberNames($kindName, $id),
                $kindName, $id
            );
        } else {
            Database::delete($kind['table'], '`' . $kind['key'] . '` = ?', [$id]);
            Auth::audit($kindName . '_deleted', 'Deleted ' . $kind['one'] . ' ' . $id . ': ' . $row['Name']);
            setFlash('Deleted ' . $row['Name'] . '.', 'warn');
            redirect(tagUrl($kindName));
        }
    }

    if ($action === 'save') {
        $name        = postStr('Name');
        $description = postStr('Description');
        $sortOrder   = reqInt('Sort_Order') ?? 0;

        if ($name === '') {
            $errors[] = 'Please give the ' . $kind['one'] . ' a name.';
        } elseif (mb_strlen($name) > 80) {
            $errors[] = 'That name is too long: 80 characters at most.';
        } else {
            $clash = Database::fetchOne(
                'SELECT `' . $kind['key'] . '` FROM `' . $kind['table'] . '` WHERE `Name` = ?',
                [$name]
            );
            if ($clash && (int) $clash[$kind['key']] !== (int) $id) {
                $errors[] = 'There is already ' . ($kind['one'] === 'interest' ? 'an' : 'a')
                          . ' ' . $kind['one'] . ' called ' . $name . '.';
            }
        }

        if (!$errors) {
            $fields = [
                'Name'        => $name,
                'Description' => $description !== '' ? $description : null,
                'Sort_Order'  => $sortOrder,
            ];

            if ($isNew || $id === null) {
                $newId = Database::insert($kind['table'], $fields);
                Auth::audit($kindName . '_added', 'Added ' . $kind['one'] . ' ' . $newId . ': ' . $name);
                setFlash('Added ' . $name . '.');
            } else {
                Database::update($kind['table'], $fields, '`' . $kind['key'] . '` = ?', [$id]);
                Auth::audit($kindName . '_changed', 'Changed ' . $kind['one'] . ' ' . $id . ': ' . $name);
                setFlash('Saved.');
            }
            redirect(tagUrl($kindName));
        }

        $row = array_merge($row ?? [], [
            $kind['key']  => $id,
            'Name'        => $name,
            'Description' => $description,
            'Sort_Order'  => $sortOrder,
        ]);
    }
}


// ===========================================================================
// The list
// ===========================================================================
if ($row === null && !$isNew) {
    $entries = MemberTags::allWithCounts($kindName);

    Page::top($kind['heading'], '');
    ?>
    <p class="breadcrumb"><a href="setup.php">&larr; Setup</a></p>
    <h1><?= he($kind['heading']) ?></h1>
    <p class="count"><?= he($kind['blurb']) ?></p>

    <?php foreach ($errors as $e) { echo '<p class="notice notice-error">', $e, '</p>'; } ?>

    <?php if (!$entries): ?>
      <p class="empty">
        No <?= he($kind['many']) ?> yet.
        <a href="<?= he(tagUrl($kindName, '&new=1')) ?>">Add the first one</a>.
      </p>
    <?php else: ?>
      <table>
        <thead>
          <tr><th>Name</th><th>Members</th><th>Order</th><th></th></tr>
        </thead>
        <tbody>
        <?php foreach ($entries as $e): ?>
          <?php $eid = (int) $e[$kind['key']]; ?>
          <tr>
            <td>
              <a href="<?= he(tagUrl($kindName, '&id=' . $eid)) ?>"><?= he($e['Name']) ?></a>
              <?php if ($e['Description']): ?>
                <span class="org"><?= he($e['Description']) ?></span>
              <?php endif; ?>
            </td>
            <td class="date">
              <?php if ((int) $e['Used'] > 0): ?>
                <a href="members.php?status=all&amp;<?= he($kindName) ?>=<?= $eid ?>">
                  <?= (int) $e['Used'] ?></a>
              <?php else: ?>
                <span class="hint">none</span>
              <?php endif; ?>
            </td>
            <td class="date"><?= (int) $e['Sort_Order'] ?></td>
            <td class="date">
              <a href="<?= he(tagUrl($kindName, '&id=' . $eid)) ?>">
                <?= (int) $e['Used'] === 0 ? 'rename or delete' : 'rename' ?></a>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>

    <p class="actions">
      <a class="button" href="<?= he(tagUrl($kindName, '&new=1')) ?>">
        Add <?= $kind['one'] === 'interest' ? 'an' : 'a' ?> <?= he($kind['one']) ?></a>
    </p>
    <?php
    Page::bottom();
    exit;
}


// ===========================================================================
// The edit form
// ===========================================================================
$inUse = (!$isNew && $id !== null) ? MemberTags::useCount($kindName, $id) : 0;
$title = $isNew ? 'Add ' . ($kind['one'] === 'interest' ? 'an' : 'a') . ' ' . $kind['one']
                : (string) $row['Name'];

Page::top($title, '');
?>
<p class="breadcrumb">
  <a href="<?= he(tagUrl($kindName)) ?>">&larr; All <?= he($kind['many']) ?></a>
</p>
<h1><?= he($title) ?></h1>

<?php foreach ($errors as $e) { echo '<p class="notice notice-error">', $e, '</p>'; } ?>

<form method="post" action="<?= he(tagUrl($kindName, $isNew ? '&new=1' : '&id=' . (int) $id)) ?>"
      class="record">
  <?= csrfField() ?>
  <input type="hidden" name="action" value="save">

  <fieldset>
    <legend><?= he(ucfirst($kind['one'])) ?></legend>
    <p>
      <label for="Name">Name</label>
      <input type="text" id="Name" name="Name" value="<?= he($row['Name'] ?? '') ?>"
             maxlength="80" required autofocus>
      <span class="hint">Renaming is safe at any time; nothing depends on the wording.</span>
    </p>
    <p>
      <label for="Description">Description</label>
      <input type="text" id="Description" name="Description"
             value="<?= he($row['Description'] ?? '') ?>" maxlength="255">
    </p>
    <p>
      <label for="Sort_Order">Order</label>
      <input type="number" id="Sort_Order" name="Sort_Order" step="10"
             value="<?= (int) ($row['Sort_Order'] ?? 0) ?>">
      <span class="hint">Lowest first in lists. Leave gaps of ten so a new one can slot in.</span>
    </p>
  </fieldset>

  <p class="actions">
    <button type="submit" class="primary"><?= $isNew ? 'Add' : 'Save' ?></button>
    <a class="clear" href="<?= he(tagUrl($kindName)) ?>">Cancel</a>
  </p>
</form>

<?php if (!$isNew): ?>
  <section class="panel<?= $inUse === 0 ? ' danger' : '' ?>">
    <h2>Delete</h2>
    <?php if ($inUse > 0): ?>
      <p class="hint">
        This <?= he($kind['one']) ?> cannot be deleted: <?= $inUse ?>
        member<?= $inUse === 1 ? '' : 's' ?> <?= $inUse === 1 ? 'has' : 'have' ?> it
        — <?= MemberTags::memberNames($kindName, (int) $id) ?>.
        <a href="members.php?status=all&amp;<?= he($kindName) ?>=<?= (int) $id ?>">See them all</a>.
      </p>
    <?php else: ?>
      <p class="hint">No member has this <?= he($kind['one']) ?>, so it can be deleted.</p>
      <form method="post" action="<?= he(tagUrl($kindName, '&id=' . (int) $id)) ?>"
            onsubmit="return confirm('Delete this <?= he($kind['one']) ?>?');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="danger">Delete this <?= he($kind['one']) ?></button>
      </form>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php
Page::bottom();
