<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Member categories: add, rename, delete.
 *
 * A member is in exactly one category, or none. The fee is recorded for
 * reference — what the category costs now — and nothing calculates with it,
 * because how renewals work has not been settled. Complimentary marks the
 * categories that pay nothing at all, which is a different thing from a fee
 * that happens to be zero this year.
 *
 * A category in use cannot be deleted. The foreign key would set those
 * members' category to NULL rather than refuse, which is exactly the sort of
 * quiet data loss worth stopping at the door.
 */
require_once __DIR__ . '/include/bootstrap.php';

Auth::requireCan('admin');

$id    = reqInt('id');
$isNew = getStr('new') !== '';

$errors = [];
$row    = null;

if (!$isNew && $id !== null) {
    $row = Database::fetchOne(
        'SELECT * FROM `' . CATEGORY_TABLE . '` WHERE `Category_ID` = ?', [$id]
    );
    if (!$row) {
        Page::top('Not found');
        Page::notice('There is no category with that number. It may have been deleted.', 'error');
        echo '<p><a href="member_categories.php">Back to the categories</a></p>';
        Page::bottom();
        exit;
    }
}

/** How many members are in a category. */
function categoryUseCount(int $categoryId): int
{
    return Database::count(MEMBER_TABLE, '`Category_ID` = ?', [$categoryId]);
}


// ===========================================================================
// POST
// ===========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = postStr('action');

    if ($action === 'delete' && $id !== null) {
        $inUse = categoryUseCount($id);
        if ($inUse > 0) {
            $errors[] = sprintf(
                'This category cannot be deleted while %d member%s in it. '
                . '<a href="members.php?status=all&amp;category=%d">See who</a>, '
                . 'move them to another category, and then it can go.',
                $inUse, $inUse === 1 ? ' is' : 's are', $id
            );
        } else {
            Database::delete(CATEGORY_TABLE, '`Category_ID` = ?', [$id]);
            Auth::audit('category_deleted', 'Deleted category ' . $id . ': ' . $row['Name']);
            setFlash('Deleted the ' . $row['Name'] . ' category.', 'warn');
            redirect('member_categories.php');
        }
    }

    if ($action === 'save') {
        $name          = postStr('Name');
        $description   = postStr('Description');
        $complimentary = postStr('Complimentary') !== '' ? 1 : 0;
        $sortOrder     = reqInt('Sort_Order') ?? 0;
        $feeRaw        = postStr('Fee');

        if ($name === '') {
            $errors[] = 'A category needs a name.';
        } elseif (mb_strlen($name) > 60) {
            $errors[] = 'That name is too long: 60 characters at most.';
        } else {
            $clash = Database::fetchOne(
                'SELECT `Category_ID` FROM `' . CATEGORY_TABLE . '` WHERE `Name` = ?', [$name]
            );
            if ($clash && (int) $clash['Category_ID'] !== (int) $id) {
                $errors[] = 'There is already a category called ' . $name . '.';
            }
        }

        $fee = 0.0;
        if ($feeRaw === '') {
            $fee = 0.0;
        } elseif (!is_numeric($feeRaw)) {
            $errors[] = 'The fee must be a number, or blank for nothing.';
        } elseif ((float) $feeRaw < 0) {
            $errors[] = 'The fee cannot be negative.';
        } else {
            $fee = round((float) $feeRaw, 2);
        }

        if (!$errors && $complimentary === 1 && $fee > 0) {
            $errors[] = 'A complimentary category cannot also have a fee. '
                      . 'Either clear the fee or untick complimentary.';
        }

        if (!$errors) {
            $fields = [
                'Name'          => $name,
                'Description'   => $description !== '' ? $description : null,
                'Fee'           => $fee,
                'Complimentary' => $complimentary,
                'Sort_Order'    => $sortOrder,
            ];

            if ($isNew || $id === null) {
                $newId = Database::insert(CATEGORY_TABLE, $fields);
                Auth::audit('category_added', 'Added category ' . $newId . ': ' . $name);
                setFlash('Added the ' . $name . ' category.');
            } else {
                Database::update(CATEGORY_TABLE, $fields, '`Category_ID` = ?', [$id]);
                Auth::audit('category_changed', 'Changed category ' . $id . ': ' . $name);
                setFlash('Saved.');
            }
            redirect('member_categories.php');
        }

        $row = array_merge($row ?? [], [
            'Category_ID'   => $id,
            'Name'          => $name,
            'Description'   => $description,
            'Fee'           => $feeRaw,
            'Complimentary' => $complimentary,
            'Sort_Order'    => $sortOrder,
        ]);
    }
}


// ===========================================================================
// The list
// ===========================================================================
if ($row === null && !$isNew) {
    $categories = Database::fetchAll(
        'SELECT c.*,
                (SELECT COUNT(*) FROM `' . MEMBER_TABLE . '` m
                  WHERE m.`Category_ID` = c.`Category_ID`) AS `Members`
           FROM `' . CATEGORY_TABLE . '` c
          ORDER BY c.`Sort_Order`, c.`Name`'
    );
    $uncategorised = Database::count(MEMBER_TABLE, '`Category_ID` IS NULL');

    Page::top('Member categories', '');
    ?>
    <p class="breadcrumb"><a href="setup.php">&larr; Setup</a></p>
    <h1>Member categories</h1>
    <p class="count">
      What kind of membership someone holds. A member is in one category, or none.
    </p>

    <?php foreach ($errors as $e) { echo '<p class="notice notice-error">', $e, '</p>'; } ?>

    <table>
      <thead>
        <tr><th>Name</th><th>Fee</th><th>Members</th><th>Order</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($categories as $c): ?>
        <tr>
          <td>
            <a href="member_categories.php?id=<?= (int) $c['Category_ID'] ?>"><?= he($c['Name']) ?></a>
            <?php if ((int) $c['Complimentary'] === 1): ?>
              <span class="badge">complimentary</span>
            <?php endif; ?>
            <?php if ($c['Description']): ?>
              <span class="org"><?= he($c['Description']) ?></span>
            <?php endif; ?>
          </td>
          <td class="date">
            <?= (int) $c['Complimentary'] === 1
                  ? '<span class="hint">nothing</span>'
                  : '$' . number_format((float) $c['Fee'], 2) ?>
          </td>
          <td class="date">
            <?php if ((int) $c['Members'] > 0): ?>
              <a href="members.php?status=all&amp;category=<?= (int) $c['Category_ID'] ?>">
                <?= (int) $c['Members'] ?></a>
            <?php else: ?>
              <span class="hint">none</span>
            <?php endif; ?>
          </td>
          <td class="date"><?= (int) $c['Sort_Order'] ?></td>
          <td class="date">
            <a href="member_categories.php?id=<?= (int) $c['Category_ID'] ?>">
              <?= (int) $c['Members'] === 0 ? 'rename or delete' : 'rename' ?></a>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <?php if ($uncategorised > 0): ?>
      <p class="hint">
        <a href="members.php?status=all&amp;category=none"><?= $uncategorised ?>
        member<?= $uncategorised === 1 ? '' : 's' ?></a>
        <?= $uncategorised === 1 ? 'has' : 'have' ?> no category.
      </p>
    <?php endif; ?>

    <p class="actions"><a class="button" href="member_categories.php?new=1">Add a category</a></p>
    <?php
    Page::bottom();
    exit;
}


// ===========================================================================
// The edit form
// ===========================================================================
$inUse = (!$isNew && $id !== null) ? categoryUseCount($id) : 0;
$title = $isNew ? 'Add a category' : (string) $row['Name'];

Page::top($title, '');
?>
<p class="breadcrumb"><a href="member_categories.php">&larr; All categories</a></p>
<h1><?= he($title) ?></h1>

<?php foreach ($errors as $e) { echo '<p class="notice notice-error">', $e, '</p>'; } ?>

<form method="post" action="member_categories.php<?= $isNew ? '?new=1' : '?id=' . (int) $id ?>"
      class="record">
  <?= csrfField() ?>
  <input type="hidden" name="action" value="save">

  <fieldset>
    <legend>Category</legend>
    <p>
      <label for="Name">Name</label>
      <input type="text" id="Name" name="Name" value="<?= he($row['Name'] ?? '') ?>"
             maxlength="60" required autofocus>
    </p>
    <p>
      <label for="Description">Description</label>
      <input type="text" id="Description" name="Description"
             value="<?= he($row['Description'] ?? '') ?>" maxlength="255">
    </p>

    <div class="grid-2">
      <p>
        <label for="Fee">Fee</label>
        <input type="number" id="Fee" name="Fee" step="0.01" min="0"
               value="<?= he(isset($row['Fee']) ? (string) (float) $row['Fee'] : '0') ?>">
        <span class="hint">
          What it costs now, for reference. Nothing is calculated from it yet.
        </span>
      </p>
      <p>
        <label for="Sort_Order">Order</label>
        <input type="number" id="Sort_Order" name="Sort_Order" step="10"
               value="<?= (int) ($row['Sort_Order'] ?? 0) ?>">
      </p>
    </div>

    <p>
      <label>
        <input type="checkbox" name="Complimentary" value="1"
               <?= (int) ($row['Complimentary'] ?? 0) === 1 ? ' checked' : '' ?>>
        Complimentary
      </label>
      <span class="hint">
        Pays nothing at all — a life member, say. Different from a fee that
        happens to be zero this year.
      </span>
    </p>
  </fieldset>

  <p class="actions">
    <button type="submit" class="primary"><?= $isNew ? 'Add category' : 'Save' ?></button>
    <a class="clear" href="member_categories.php">Cancel</a>
  </p>
</form>

<?php if (!$isNew): ?>
  <section class="panel<?= $inUse === 0 ? ' danger' : '' ?>">
    <h2>Delete</h2>
    <?php if ($inUse > 0): ?>
      <p class="hint">
        This category cannot be deleted: <?= $inUse ?> member<?= $inUse === 1 ? '' : 's' ?>
        <?= $inUse === 1 ? 'is' : 'are' ?> in it.
        <a href="members.php?status=all&amp;category=<?= (int) $id ?>">See who</a>
        and move them first.
      </p>
    <?php else: ?>
      <p class="hint">No member is in this category, so it can be deleted.</p>
      <form method="post" action="member_categories.php?id=<?= (int) $id ?>"
            onsubmit="return confirm('Delete this category?');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="danger">Delete this category</button>
      </form>
    <?php endif; ?>
  </section>
<?php endif; ?>
<?php
Page::bottom();
