<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Label stationery: the exact geometry of each kind of label sheet.
 *
 * This page exists because label printing almost never works first time.
 * Printers disagree about where the top of the paper is by a millimetre or
 * two, and the fix is to nudge the top and left offsets — which should not
 * require phpMyAdmin.  Everything here is millimetres except the font size,
 * which is points.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/Labels.php';

Auth::requireCan('edit');

$id    = reqInt('id');
$isNew = getStr('new') !== '';

/** The numeric fields, with the label shown beside each and a short note. */
const LABEL_FIELDS = [
    'Page_Width'         => ['Page width',           'Usually 210 for A4.'],
    'Page_Height'        => ['Page height',          'Usually 297 for A4.'],
    'Label_Count_Across' => ['Labels across',        ''],
    'Label_Count_Down'   => ['Labels down',          ''],
    'Label_Width'        => ['Label width',          ''],
    'Label_Height'       => ['Label height',         ''],
    'Horizontal_Gap'     => ['Gap between columns',  'Often 2.5, sometimes 0.'],
    'Vertical_Gap'       => ['Gap between rows',     'Usually 0 — the rows touch.'],
    'X_Offset'           => ['Left margin',          'Paper edge to the first label.'],
    'Y_Offset'           => ['Top margin',           'Paper edge to the first label. The one most often needing a nudge.'],
    'Text_Inset_X'       => ['Text inset, sides',    'Keeps the text off the sticker edge.'],
    'Text_Inset_Y'       => ['Text inset, top',      ''],
    'Font_Size'          => ['Font size (points)',   'Smaller fits more lines.'],
    'Line_Height'        => ['Line spacing',         '1.2 is comfortable; 1.0 is tight.'],
];

$errors = [];
$row    = null;

if (!$isNew && $id !== null) {
    $row = Labels::find($id);
    if (!$row) {
        Page::top('Not found');
        Page::notice('There is no label stationery with that number.', 'error');
        echo '<p><a href="label_setup.php">Back to the list</a></p>';
        Page::bottom();
        exit;
    }
}


// ===========================================================================
// POST
// ===========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    requireCsrf();
    $action = postStr('action');

    if ($action === 'make_default' && $id !== null) {
        Labels::setDefault($id);
        Auth::audit('label_default', 'Default stationery set to ' . $id);
        setFlash('That stationery is now the one offered first.');
        redirect('label_setup.php');
    }

    if ($action === 'delete' && $id !== null) {
        if (Database::count(LABEL_TABLE) <= 1) {
            $errors[] = 'This is the only stationery defined. Add another before deleting this one.';
        } else {
            Database::delete(LABEL_TABLE, '`Label_ID` = ?', [$id]);
            Auth::audit('label_deleted', 'Deleted stationery ' . $id . ': ' . $row['Description']);
            setFlash('Deleted ' . $row['Description'] . '.', 'warn');
            redirect('label_setup.php');
        }
    }

    if ($action === 'save') {
        $fields = ['Description' => postStr('Description')];

        foreach (array_keys(LABEL_FIELDS) as $name) {
            $raw = postStr($name);
            if ($raw === '' || !is_numeric($raw)) {
                $errors[] = LABEL_FIELDS[$name][0] . ' must be a number.';
                $fields[$name] = 0;
            } else {
                $fields[$name] = (float) $raw;
            }
        }
        $fields['Label_Count_Across'] = (int) $fields['Label_Count_Across'];
        $fields['Label_Count_Down']   = (int) $fields['Label_Count_Down'];
        $fields['Font_Family']        = postStr('Font_Family') !== ''
            ? postStr('Font_Family') : 'Arial, Helvetica, sans-serif';
        $fields['Notes'] = postStr('Notes') !== '' ? postStr('Notes') : null;

        if (!$errors) {
            $errors = Labels::problems($fields);
        }

        $clash = Database::fetchOne(
            'SELECT `Label_ID` FROM `' . LABEL_TABLE . '` WHERE `Description` = ?',
            [$fields['Description']]
        );
        if ($clash && (int) $clash['Label_ID'] !== (int) $id) {
            $errors[] = 'Another stationery already has that description.';
        }

        if (!$errors) {
            $fields['Modification_Date'] = nowSql();
            $fields['Modified_By']       = Auth::memberId();
            $fields['Modified_IP']       = clientIp();

            if ($isNew || $id === null) {
                $fields['Creation_Date'] = nowSql();
                $fields['Created_By']    = Auth::memberId();
                $fields['Created_IP']    = clientIp();
                $newId = Database::insert(LABEL_TABLE, $fields);
                Auth::audit('label_added', 'Added stationery ' . $newId);
                setFlash('Stationery added.');
            } else {
                $newId = $id;
                Database::update(LABEL_TABLE, $fields, '`Label_ID` = ?', [$id]);
                Auth::audit('label_changed', 'Changed stationery ' . $id);
                setFlash('Measurements saved.');
            }
            redirect('label_setup.php?id=' . $newId);
        }

        // Redisplay what was typed.
        $row = array_merge($row ?? [], $fields, ['Label_ID' => $id]);
    }
}


// ===========================================================================
// The list, when no particular stationery is being edited
// ===========================================================================
if ($row === null && !$isNew) {
    $all = Labels::all();

    Page::top('Label stationery', '');
    ?>
    <p class="breadcrumb"><a href="labels.php">&larr; Print labels</a></p>
    <h1>Label stationery</h1>
    <p class="count">
      One entry per kind of label sheet. The measurements are what the printer
      is told, so this is where alignment problems get fixed.
    </p>

    <?php foreach ($errors as $e) { Page::notice($e, 'error'); } ?>

    <table>
      <thead>
        <tr><th>Description</th><th>Layout</th><th>Label size</th><th>Offsets</th><th>Font</th><th></th></tr>
      </thead>
      <tbody>
      <?php foreach ($all as $l): ?>
        <?php $num = fn($v) => rtrim(rtrim((string) $v, '0'), '.'); ?>
        <tr>
          <td>
            <a href="label_setup.php?id=<?= (int) $l['Label_ID'] ?>"><?= he($l['Description']) ?></a>
            <?php if ((int) $l['Is_Default'] === 1): ?>
              <span class="badge">default</span>
            <?php endif; ?>
            <?php if ($l['Notes']): ?><span class="org"><?= he($l['Notes']) ?></span><?php endif; ?>
          </td>
          <td class="date">
            <?= (int) $l['Label_Count_Across'] ?> &times; <?= (int) $l['Label_Count_Down'] ?>
            = <?= Labels::perSheet($l) ?>
          </td>
          <td class="date"><?= he($num($l['Label_Width'])) ?> &times; <?= he($num($l['Label_Height'])) ?> mm</td>
          <td class="date"><?= he($num($l['X_Offset'])) ?>, <?= he($num($l['Y_Offset'])) ?> mm</td>
          <td class="date"><?= he($num($l['Font_Size'])) ?> pt</td>
          <td>
            <?php if ((int) $l['Is_Default'] !== 1): ?>
              <form method="post" action="label_setup.php?id=<?= (int) $l['Label_ID'] ?>" class="inline-form">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="make_default">
                <button type="submit" class="link-button">Make default</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>

    <p class="actions"><a class="button" href="label_setup.php?new=1">Add stationery</a></p>
    <?php
    Page::bottom();
    exit;
}


// ===========================================================================
// The edit form
// ===========================================================================
$title = $isNew ? 'Add label stationery' : (string) $row['Description'];

Page::top($isNew ? 'Add label stationery' : $title, '');
?>
<p class="breadcrumb"><a href="label_setup.php">&larr; All stationery</a></p>
<h1><?= he($title) ?></h1>

<?php foreach ($errors as $e) { Page::notice($e, 'error'); } ?>

<form method="post" action="label_setup.php<?= $isNew ? '?new=1' : '?id=' . (int) $id ?>" class="record">
  <?= csrfField() ?>
  <input type="hidden" name="action" value="save">

  <fieldset>
    <legend>What it is</legend>
    <p>
      <label for="Description">Description</label>
      <input type="text" id="Description" name="Description"
             value="<?= he($row['Description'] ?? '') ?>" required>
      <span class="hint">The Avery or PPS code is the most useful thing to put here.</span>
    </p>
    <p>
      <label for="Notes">Notes</label>
      <input type="text" id="Notes" name="Notes" value="<?= he($row['Notes'] ?? '') ?>">
    </p>
    <p>
      <label for="Font_Family">Font</label>
      <input type="text" id="Font_Family" name="Font_Family"
             value="<?= he($row['Font_Family'] ?? 'Arial, Helvetica, sans-serif') ?>">
      <span class="hint">
        A CSS font list. Keep to fonts every machine has — Arial, Helvetica,
        Times New Roman — since the printing is done by the browser.
      </span>
    </p>
  </fieldset>

  <fieldset>
    <legend>Measurements (millimetres)</legend>
    <div class="grid-2">
      <?php foreach (LABEL_FIELDS as $name => [$caption, $note]): ?>
        <p>
          <label for="<?= $name ?>"><?= he($caption) ?></label>
          <input type="number" step="0.01" id="<?= $name ?>" name="<?= $name ?>"
                 value="<?= he((string) ($row[$name] ?? '')) ?>" required>
          <?php if ($note !== ''): ?><span class="hint"><?= he($note) ?></span><?php endif; ?>
        </p>
      <?php endforeach; ?>
    </div>
  </fieldset>

  <p class="actions">
    <button type="submit" class="primary"><?= $isNew ? 'Add stationery' : 'Save measurements' ?></button>
    <a class="clear" href="label_setup.php">Cancel</a>
  </p>
</form>

<?php if (!$isNew): ?>
  <section class="panel">
    <h2>Check the alignment</h2>
    <p class="hint">
      Print a sheet with the label edges drawn, on plain paper, and hold it
      against a real sheet of labels. If the printing sits 2 mm too high, add 2
      to the top margin; too far left, add to the left margin.
    </p>
    <p>
      <a class="button" target="_blank"
         href="labels.php?action=print&amp;outlines=1&amp;status=all&amp;label=<?= (int) $id ?>">
        Test print with edges
      </a>
    </p>
  </section>

  <?php if (Database::count(LABEL_TABLE) > 1): ?>
    <section class="panel danger">
      <h2>Delete</h2>
      <form method="post" action="label_setup.php?id=<?= (int) $id ?>"
            onsubmit="return confirm('Delete this stationery definition?');">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="delete">
        <button type="submit" class="danger">Delete this stationery</button>
      </form>
    </section>
  <?php endif; ?>
<?php endif; ?>
<?php
Page::bottom();
