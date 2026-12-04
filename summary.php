<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * How many members fall into each of the member list's filters.
 *
 * Every number here is counted through MemberQuery::where(), the same
 * definition the member list, the label printer and the email list use, and
 * every number is a link to the list showing exactly those members. Counting
 * with a hand-written GROUP BY would be fewer queries, but the summary would
 * then be free to disagree with the list it claims to summarise — and a
 * statistic nobody can click through to check is a statistic nobody can
 * trust. One small COUNT(*) per line is a price worth paying for that.
 *
 * One filter is deliberately absent, and it is the only one: `interestdetail`,
 * the free-text search over what a member wrote beside an interest. Every
 * other filter is a closed set of choices, so it yields a fixed list of lines
 * to count. That one takes any string anybody might type, and the honest
 * summary of it would be a count per distinct note — a few hundred lines of
 * one, which is a report of the data rather than a summary of the filters.
 * A filter added later still needs a box here unless it is free text too.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/MemberQuery.php';
require_once __DIR__ . '/include/MemberTags.php';

Auth::requireCan('view');

/**
 * How many members match a selection, counted exactly as the member list
 * would count them.
 */
function tally(string $status, array $extra = [], array $groupIds = [],
               bool $noEmailOnly = false): int
{
    $params = [];
    $where  = MemberQuery::where('', $groupIds, $status, $params, 'any',
                                 $noEmailOnly, $extra);

    return (int) Database::fetchColumn(
        'SELECT COUNT(*) FROM `' . MEMBER_TABLE . '` m WHERE ' . $where, $params);
}


/** The member list, showing the people behind one of these numbers. */
function listLink(array $params): string
{
    return 'members.php?' . http_build_query($params);
}


// ---- Which population the breakdowns are counted over --------------------
//
// Defaults to current members, as the member list does, so a number here and
// the same number there mean the same thing.  The Showing section below is
// counted over the whole register whatever this is set to, because that is
// what Showing *means*.
$status = MemberQuery::status(getStr('status', 'current'));

$population = tally($status);
$everyone   = tally('all');

$allGroups = Database::fetchAll(
    'SELECT * FROM `' . GROUP_TABLE . '` ORDER BY `Name`');
$allCategories = Database::fetchAll(
    'SELECT * FROM `' . CATEGORY_TABLE . '` ORDER BY `Name`');

// Everything on this page is listed alphabetically, as the search form's tick
// boxes are, so the two read the same way.  MemberTags::all() now orders by
// name itself, so there is nothing to re-sort here.
$allInterests = MemberTags::all('interest');
$allSkills    = MemberTags::all('skill');

Page::top('Summary', '', 'wide');
?>
<h1>Summary</h1>

<form method="get" action="summary.php" class="filters summary-filters">
  <p>
    <label for="status">Counting</label>
    <select id="status" name="status" onchange="this.form.submit()">
      <option value="current"<?= $status === 'current' ? ' selected' : '' ?>>current members</option>
      <option value="left"<?= $status === 'left' ? ' selected' : '' ?>>former members</option>
      <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>everybody on the register</option>
    </select>
    <button type="submit">Show</button>
    <span class="hint">
      <?= $population ?> member<?= $population === 1 ? '' : 's' ?>, which every
      breakdown below is counted over &mdash; except Showing, which counts the
      whole register.
    </span>
  </p>
</form>

<div class="summary-grid">

<?php
// ---- Showing -------------------------------------------------------------
// Always the whole register: these three are what the choice above is between,
// so counting them inside one of them would be circular.
$rows = [['All', $everyone, ['status' => 'all'], false]];
foreach (['current' => 'Current members', 'left' => 'Former members'] as $key => $label) {
    $rows[] = [$label, tally($key), ['status' => $key], $key === $status];
}
summaryPanel('Showing', $rows, '');

// ---- Payment -------------------------------------------------------------
$rows = [['All', $population, ['status' => $status], false]];
foreach (['paid' => 'Paid up', 'unpaid' => 'Not paid'] as $key => $label) {
    $rows[] = [$label, tally($status, ['paid' => $key]),
               ['status' => $status, 'paid' => $key], false];
}
summaryPanel('Payment', $rows,
    'From the paid-until date against today. A member with no paid-until date '
    . 'at all counts as not paid, which is who you want in front of you when '
    . 'chasing renewals.');

// ---- Contactable ---------------------------------------------------------
// Two independent questions, not four slices of one, which is why they are in
// one box with a rule between rather than two boxes: the useful reading is
// "these can be emailed, those have to be posted to, and this many are
// neither".  The negative email case keeps its long-standing noemail=1.
$rows = [
    ['All', $population, ['status' => $status], false],
    ['With email address', tally($status, ['email' => 'yes']),
        ['status' => $status, 'email' => 'yes'], false],
    ['No email address', tally($status, [], [], true),
        ['status' => $status, 'noemail' => 1], false],
    ['With postal address', tally($status, ['post' => 'yes']),
        ['status' => $status, 'post' => 'yes'], false],
    ['No postal address', tally($status, ['post' => 'no']),
        ['status' => $status, 'post' => 'no'], false],
];
summaryPanel('Contactable', $rows, unreachableNote($status));

// ---- Category ------------------------------------------------------------
$rows = [['All', $population, ['status' => $status], false]];
foreach ($allCategories as $c) {
    $id = (int) $c['Category_ID'];
    $rows[] = [$c['Name'], tally($status, ['category' => $id]),
               ['status' => $status, 'category' => $id], false];
}
$rows[] = ['Not set', tally($status, ['category' => 'none']),
           ['status' => $status, 'category' => 'none'], false];
summaryPanel('Category', $rows, 'One each, so these add up to the total.');

// ---- Groups --------------------------------------------------------------
$rows = [['All', $population, ['status' => $status], false]];
foreach ($allGroups as $g) {
    $id = (int) $g['Group_ID'];
    $rows[] = [$g['Name'], tally($status, [], [$id]),
               ['status' => $status, 'group' => [$id]], false];
}
summaryPanel('Groups', $rows, overlapNote('group', $status, $population));

// ---- Interests and skills ------------------------------------------------
foreach (['interest' => ['Interests', $allInterests, 'Interest_ID'],
          'skill'    => ['Skills', $allSkills, 'Skill_ID']] as $kind => [$heading, $items, $idKey]) {
    $rows = [['All', $population, ['status' => $status], false]];
    foreach ($items as $t) {
        $id = (int) $t[$idKey];
        $rows[] = [$t['Name'], tally($status, [$kind => [$id]]),
                   ['status' => $status, $kind => [$id]], false];
    }
    summaryPanel($heading, $rows, overlapNote($kind, $status, $population));
}
?>

</div>
<?php
Page::bottom();


// ===========================================================================
// Rendering
// ===========================================================================

/**
 * One box of counts.  $rows is a list of [label, count, link parameters,
 * whether it is the population currently being counted over].
 */
function summaryPanel(string $heading, array $rows, string $note): void
{
    ?>
    <section class="panel summary-panel">
      <h2><?= he($heading) ?></h2>
      <table class="summary-counts">
        <tbody>
          <?php foreach ($rows as [$label, $count, $params, $isCurrent]): ?>
            <?php
              $classes = array_filter([
                  $label === 'All' ? 'summary-all'  : '',
                  $isCurrent       ? 'summary-here' : '',
              ]);
            ?>
            <tr<?= $classes ? ' class="' . he(implode(' ', $classes)) . '"' : '' ?>>
              <th scope="row">
                <?php if ($count > 0): ?>
                  <a href="<?= he(listLink($params)) ?>"><?= he($label) ?></a>
                <?php else: ?>
                  <?= he($label) ?>
                <?php endif; ?>
              </th>
              <td class="summary-number<?= $count === 0 ? ' summary-zero' : '' ?>"><?= $count ?></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
      <?php if ($rows && count($rows) === 1): ?>
        <p class="hint">None have been set up yet.</p>
      <?php endif; ?>
      <?php if ($note !== ''): ?>
        <p class="hint"><?= $note ?></p>
      <?php endif; ?>
    </section>
    <?php
}


/**
 * How many of them cannot be reached at all: no email address and nowhere to
 * post to either.  That is the number somebody has to do something about, and
 * neither of the four lines above shows it.
 */
function unreachableNote(string $status): string
{
    $stranded = tally($status, ['post' => 'no'], [], true);

    $note = 'The two pairs overlap: most members have both. A member with no '
          . 'email address can still be posted to.';

    if ($stranded > 0) {
        $note .= ' <strong>' . $stranded . '</strong> '
               . ($stranded === 1 ? 'has' : 'have') . ' neither, so there is no '
               . 'way to reach ' . ($stranded === 1 ? 'them' : 'them') . ' at all.';
    }

    return $note;
}


/**
 * The note under a box whose lines can overlap.
 *
 * Groups, interests and skills are many per member, so the lines do not add up
 * to the total and saying so costs one sentence.  The count of members holding
 * none of them belongs here too: it is a question worth asking of an imported
 * register, and there is no filter on the member list to link it to.
 */
function overlapNote(string $kind, string $status, int $population): string
{
    [$linkTable, $what] = match ($kind) {
        'group'    => [MEMBER_GROUP_TABLE, 'no group'],
        'interest' => [MEMBER_INTEREST_TABLE, 'no interests recorded'],
        default    => [MEMBER_SKILL_TABLE, 'no skills recorded'],
    };

    $params = [];
    $where  = MemberQuery::where('', [], $status, $params, 'any', false, []);

    $none = (int) Database::fetchColumn(
        'SELECT COUNT(*) FROM `' . MEMBER_TABLE . '` m
          WHERE ' . $where . '
            AND NOT EXISTS (SELECT 1 FROM `' . $linkTable . '` l
                             WHERE l.`Member_ID` = m.`Member_ID`)',
        $params);

    $note = 'A member may be in several, so these do not add up to '
          . $population . '.';

    if ($none > 0) {
        $note .= ' ' . $none . ' ' . ($none === 1 ? 'has' : 'have') . ' ' . $what . '.';
    }

    return $note;
}
