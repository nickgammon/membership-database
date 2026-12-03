<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Print address labels for whatever selection of members is in hand.
 *
 * The selection comes straight from the member list's filters, so "print
 * labels for the volunteers" or "print labels for everyone matching Kew" needs
 * no special list here: search on the member list, then press Print labels.
 * MemberQuery owns the meaning of the filters, so the two pages cannot drift.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/MemberQuery.php';
require_once __DIR__ . '/include/Labels.php';

Auth::requireCan('view');

// ---- The selection, carried from the member list -------------------------
$query   = getStr('q');
$groupIds   = MemberQuery::groupIds();
$groupMatch = MemberQuery::groupMatch();
$noEmailOnly = MemberQuery::noEmailOnly();
$extra       = MemberQuery::extraFilters();
$status  = MemberQuery::status(getStr('status', 'current'));

// ---- Label options -------------------------------------------------------
$sort     = in_array(getStr('sort'), ['name', 'postcode'], true) ? getStr('sort') : 'name';
$skip     = max(0, reqInt('skip') ?? 0);
$outlines = getStr('outlines') !== '';
$labelId  = reqInt('label');

$stationery = Labels::find($labelId) ?? Labels::preferred();

if ($stationery === null) {
    Page::top('Print labels');
    Page::notice('There is no label stationery defined yet, so there is nothing to print onto.', 'warn');
    echo '<p><a class="button" href="label_setup.php">Set up label stationery</a></p>';
    Page::bottom();
    exit;
}

// ---- Who gets a label ----------------------------------------------------
$params   = [];
$whereSql = MemberQuery::where($query, $groupIds, $status, $params, $groupMatch, $noEmailOnly, $extra);

$members = Database::fetchAll(
    'SELECT m.`Member_ID`, m.`Given_Name`, m.`Family_Name`, m.`Organisation`,
            ' . MemberQuery::addressSubselect() . ' AS `Address`,
            ' . MemberQuery::salutationSubselect() . ' AS `Salutation`
       FROM `' . MEMBER_TABLE . '` m
      WHERE ' . $whereSql . '
      ORDER BY m.`Family_Name`, m.`Given_Name`',
    $params
);

$withAddress = [];
$noAddress   = [];

foreach ($members as $m) {
    if (trim((string) $m['Address']) === '') {
        $noAddress[] = $m;
    } else {
        $m['Postcode'] = MemberQuery::postcodeOf($m['Address']);
        $withAddress[] = $m;
    }
}

// Postcode order is what Australia Post wants for a bulk lodgement.  Members
// whose address has no four-digit number — overseas ones — sort to the end
// rather than silently to the front.
if ($sort === 'postcode') {
    usort($withAddress, function (array $a, array $b): int {
        $pa = $a['Postcode'] === '' ? 'zzzz' : $a['Postcode'];
        $pb = $b['Postcode'] === '' ? 'zzzz' : $b['Postcode'];
        return [$pa, $a['Family_Name'], $a['Given_Name']]
           <=> [$pb, $b['Family_Name'], $b['Given_Name']];
    });
}

// ---- Print ---------------------------------------------------------------
if (getStr('action') === 'print') {
    $blocks = array_fill(0, $skip, []);          // skip over a part-used sheet
    foreach ($withAddress as $m) {
        $blocks[] = MemberQuery::labelBlock($m);
    }

    if (!$withAddress) {
        setFlash('Nobody in that selection has a postal address, so there are no labels to print.', 'warn');
        redirect('labels.php?' . http_build_query(
            MemberQuery::selectionParams($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra)
            + ['label' => (int) $stationery['Label_ID'], 'sort' => $sort]
        ));
    }

    Auth::audit('labels_printed', sprintf(
        '%d labels, %s, %s%s',
        count($withAddress),
        $stationery['Description'],
        MemberQuery::describe($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra),
        $skip ? ", skipping {$skip}" : ''
    ));

    header('Content-Type: text/html; charset=utf-8');
    echo Labels::renderSheet($stationery, $blocks, [
        'outlines' => $outlines,
        'heading'  => MemberQuery::describe($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra) . ' — address labels',
    ]);
    exit;
}

// ---- Which addresses will not fit ---------------------------------------
$linesPerLabel = Labels::linesPerLabel($stationery);
$tooLong = [];
foreach ($withAddress as $m) {
    $lines = count(MemberQuery::labelBlock($m));
    if ($lines > $linesPerLabel) {
        $tooLong[] = $m + ['Lines' => $lines];
    }
}

$allLabels  = Labels::all();
$perSheet   = Labels::perSheet($stationery);
$sheetCount = (int) ceil((count($withAddress) + $skip) / $perSheet);

Page::top('Print labels', '');
?>
<p class="breadcrumb"><a href="<?= he('members.php?' . http_build_query(MemberQuery::selectionParams($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra))) ?>">&larr; Back to the member list</a></p>

<h1>Print labels</h1>

<section class="panel">
  <h2>Who</h2>
  <p><strong><?= he(MemberQuery::describe($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra)) ?></strong></p>
  <dl class="facts">
    <dt>Selected</dt><dd><?= count($members) ?></dd>
    <dt>With a postal address</dt>
    <dd><?= count($withAddress) ?><?= $withAddress ? '' : ' — nothing to print' ?></dd>
    <?php if ($noAddress): ?>
      <dt>No address</dt>
      <dd>
        <?= count($noAddress) ?> will be left out:
        <?php
          $names = [];
          foreach (array_slice($noAddress, 0, 8) as $m) {
              $n = trim($m['Given_Name'] . ' ' . $m['Family_Name']) ?: (string) $m['Organisation'];
              $names[] = '<a href="member.php?id=' . (int) $m['Member_ID'] . '">' . he($n) . '</a>';
          }
          echo implode(', ', $names);
          if (count($noAddress) > 8) {
              echo ' and ' . (count($noAddress) - 8) . ' more';
          }
        ?>
      </dd>
    <?php endif; ?>
  </dl>
  <p class="hint">
    To change who is included, go back to the member list, search or filter
    there, and press <em>Print labels</em> again.
  </p>
</section>

<form method="get" action="labels.php" class="record">
  <?= MemberQuery::selectionHiddenFields($query, $groupIds, $status, $groupMatch,
                                         $noEmailOnly, $extra, ['noemail']) ?>
  <input type="hidden" name="action" value="print">

  <fieldset>
    <legend>Stationery</legend>
    <p>
      <label for="label">Label sheet</label>
      <select id="label" name="label" onchange="this.form.elements['action'].value=''; this.form.submit();">
        <?php foreach ($allLabels as $l): ?>
          <option value="<?= (int) $l['Label_ID'] ?>"
            <?= (int) $l['Label_ID'] === (int) $stationery['Label_ID'] ? ' selected' : '' ?>>
            <?= he($l['Description']) ?>
          </option>
        <?php endforeach; ?>
      </select>
      <span class="hint">
        <?= (int) $stationery['Label_Count_Across'] ?> across &times;
        <?= (int) $stationery['Label_Count_Down'] ?> down =
        <?= $perSheet ?> per sheet, each
        <?= he(rtrim(rtrim((string) $stationery['Label_Width'], '0'), '.')) ?> &times;
        <?= he(rtrim(rtrim((string) $stationery['Label_Height'], '0'), '.')) ?> mm,
        about <?= $linesPerLabel ?> line<?= $linesPerLabel === 1 ? '' : 's' ?> of text.
        <a href="label_setup.php?id=<?= (int) $stationery['Label_ID'] ?>">Adjust the measurements</a>.
      </span>
    </p>
  </fieldset>

  <fieldset>
    <legend>Options</legend>

    <div class="grid-2">
      <p>
        <label for="sort">Order</label>
        <select id="sort" name="sort">
          <option value="name"<?= $sort === 'name' ? ' selected' : '' ?>>By family name</option>
          <option value="postcode"<?= $sort === 'postcode' ? ' selected' : '' ?>>By postcode</option>
        </select>
        <span class="hint">Postcode order is what Australia Post wants for a bulk lodgement.</span>
      </p>
      <p>
        <label for="skip">Skip the first</label>
        <input type="number" id="skip" name="skip" value="<?= (int) $skip ?>"
               min="0" max="<?= $perSheet - 1 ?>" step="1">
        <span class="hint">
          Labels already peeled off the top of a part-used sheet. 0 for a fresh sheet.
        </span>
      </p>
    </div>

    <p>
      <label>
        <input type="checkbox" name="noemail" value="1"<?= $noEmailOnly ? ' checked' : '' ?>>
        Only members with no email address
      </label>
      <span class="hint">
        For posting to the people an email could not reach, without also posting
        to everybody who received it.
      </span>
    </p>

    <p>
      <label>
        <input type="checkbox" name="outlines" value="1"<?= $outlines ? ' checked' : '' ?>>
        Draw the label edges
      </label>
      <span class="hint">
        For a test print on plain paper: hold it up to a real sheet of labels to
        check the alignment before using one.
      </span>
    </p>
  </fieldset>

  <?php if ($tooLong): ?>
    <?php Page::notice(sprintf(
        '%d address%s longer than the %d line%s this stationery fits, so the last line may be cut off: %s. A larger label, or a smaller font, would hold them.',
        count($tooLong),
        count($tooLong) === 1 ? ' is' : 'es are',
        $linesPerLabel,
        $linesPerLabel === 1 ? '' : 's',
        implode(', ', array_map(
            fn($m) => trim($m['Given_Name'] . ' ' . $m['Family_Name']) ?: (string) $m['Organisation'],
            array_slice($tooLong, 0, 6)
        )) . (count($tooLong) > 6 ? ' and others' : '')
    ), 'warn'); ?>
  <?php endif; ?>

  <p class="actions">
    <button type="submit" class="primary" formtarget="_blank"
            <?= $withAddress ? '' : 'disabled' ?>>
      Print <?= count($withAddress) ?> label<?= count($withAddress) === 1 ? '' : 's' ?>
      <?= $sheetCount > 0 ? '(' . $sheetCount . ' sheet' . ($sheetCount === 1 ? '' : 's') . ')' : '' ?>
    </button>
    <a class="clear" href="label_setup.php">Label stationery</a>
  </p>
  <p class="hint">
    Opens in a new tab. Set the print margins to None and the scale to 100%,
    or nothing will line up.
  </p>
</form>
<?php
Page::bottom();
