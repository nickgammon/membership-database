<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * The member list: search, filter and page through the register.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/MemberQuery.php';
require_once __DIR__ . '/include/MemberTags.php';

Auth::requireCan('view');

$query    = getStr('q');
$groupIds = MemberQuery::groupIds();
$groupMatch = MemberQuery::groupMatch();
$noEmailOnly = MemberQuery::noEmailOnly();
$extra       = MemberQuery::extraFilters();
$status   = getStr('status', 'current');
$sort     = getStr('sort', 'name');
$page     = max(1, reqInt('page') ?? 1);
$pageSize = max(10, (int) config('page_size', 50));

$status = MemberQuery::status($status);
$sort   = MemberQuery::sort($sort);

$allGroups = Database::fetchAll(
    'SELECT * FROM `' . GROUP_TABLE . '` ORDER BY `Sort_Order`, `Name`'
);
$allCategories = Database::fetchAll(
    'SELECT * FROM `' . CATEGORY_TABLE . '` ORDER BY `Name`'
);
$allInterests  = MemberTags::all('interest');
$allSkills     = MemberTags::all('skill');

// ---------------------------------------------------------------------------
// Who to show.  MemberQuery owns the meaning of the filters so that the label
// printer selects exactly the same people (include/MemberQuery.php).
// ---------------------------------------------------------------------------
$params   = [];
$whereSql = MemberQuery::where($query, $groupIds, $status, $params, $groupMatch, $noEmailOnly, $extra);

$total = (int) Database::fetchColumn(
    'SELECT COUNT(*) FROM `' . MEMBER_TABLE . '` m WHERE ' . $whereSql, $params
);

$pages  = max(1, (int) ceil($total / $pageSize));
$page   = min($page, $pages);
$offset = ($page - 1) * $pageSize;

// MemberQuery::nameOrder() rather than `Family_Name`, `Given_Name`: an
// institution has no personal name, so those two tie across every
// organisation and leave them in primary-key order.  See the method.
$orderBy = match ($sort) {
    'joined' => 'm.`Date_Joined` DESC, ' . MemberQuery::nameOrder(),
    'left'   => 'm.`Date_Left` DESC, ' . MemberQuery::nameOrder(),
    default  => MemberQuery::nameOrder(),
};

$members = Database::fetchAll(
    'SELECT m.*
       FROM `' . MEMBER_TABLE . '` m
      WHERE ' . $whereSql . '
      ORDER BY ' . $orderBy . '
      LIMIT ' . (int) $pageSize . ' OFFSET ' . (int) $offset,
    $params
);
// LIMIT and OFFSET above are interpolated because they are integers this
// script computed, not input: placeholders there are sent as strings and
// rejected.

// Groups, email addresses and phone numbers for everybody on this page, in two
// queries rather than two per member.  Fetched as lists rather than with
// LIMIT 1 sub-selects so that a member with a mobile *and* a home phone shows
// both; the preferred one of each kind comes first.
$groupsByMember   = [];
$contactsByMember = [];
$tagsByMember     = ['interest' => [], 'skill' => []];

if ($members) {
    $ids    = array_column($members, 'Member_ID');
    $holes  = implode(',', array_fill(0, count($ids), '?'));

    foreach (Database::fetchAll(
        'SELECT mg.`Member_ID`, g.`Name`
           FROM `' . MEMBER_GROUP_TABLE . '` mg
           JOIN `' . GROUP_TABLE . '` g ON g.`Group_ID` = mg.`Group_ID`
          WHERE mg.`Member_ID` IN (' . $holes . ')
          ORDER BY g.`Sort_Order`, g.`Name`',
        $ids
    ) as $row) {
        $groupsByMember[(int) $row['Member_ID']][] = $row['Name'];
    }

    // One query each, for the whole page, rather than two per member.
    foreach (['interest', 'skill'] as $tagKind) {
        $tagsByMember[$tagKind] = MemberTags::namesForMembers($tagKind, $ids);
    }

    foreach (Database::fetchAll(
        'SELECT c.`Member_ID`, c.`Contact`, t.`Kind`
           FROM `' . CONTACT_TABLE . '` c
           JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
          WHERE c.`Member_ID` IN (' . $holes . ')
            AND t.`Kind` IN (\'email\', \'phone\')
          ORDER BY t.`Sort_Order`, c.`Preferred` DESC, c.`Sort_Order`, c.`Contact_ID`',
        $ids
    ) as $row) {
        $contactsByMember[(int) $row['Member_ID']][$row['Kind']][] = $row['Contact'];
    }
}

/**
 * A link to this same list with one parameter changed.
 */
function listUrl(array $changes = []): string
{
    $params = array_merge([
        'q'          => getStr('q'),
        'group'      => MemberQuery::groupIds(),
        'groupmatch' => MemberQuery::groupMatch() === 'all' ? 'all' : null,
        'paid'          => $extra['paid'] ?? null,
        'category'      => $extra['category'] ?? null,
        'interest'      => $extra['interest'] ?? null,
        'interestmatch' => ($extra['interestmatch'] ?? 'any') === 'all' ? 'all' : null,
        'skill'         => $extra['skill'] ?? null,
        'skillmatch'    => ($extra['skillmatch'] ?? 'any') === 'all' ? 'all' : null,
        'status'     => getStr('status', 'current'),
        'sort'       => getStr('sort', 'name'),
        'page'       => reqInt('page'),
    ], $changes);

    $params = array_filter($params, fn($v) => $v !== null && $v !== '' && $v !== 0 && $v !== []);
    return 'members.php' . ($params ? '?' . http_build_query($params) : '');
}

Page::top('Members', '', 'wide');
?>
<div class="page-head">
  <h1>Members</h1>
  <p class="count">
    <?= number_format($total) ?> <?= $total === 1 ? 'member' : 'members' ?>
    <?= $status === 'current' ? 'currently on the register' : ($status === 'left' ? 'who have left' : 'in total') ?>
  </p>
</div>

<form method="get" action="members.php" class="filters">
  <div class="filter-line">
    <p class="search-field">
      <label for="q" class="visually-hidden">Search</label>
      <input type="search" id="q" name="q" value="<?= he($query) ?>"
             placeholder="Name, organisation, notes, email, phone, address&hellip;" autofocus>
    </p>

    <p>
      <label for="paid">Payment</label>
      <select id="paid" name="paid">
        <option value="">All</option>
        <option value="paid"<?= ($extra['paid'] ?? '') === 'paid' ? ' selected' : '' ?>>Paid up</option>
        <option value="unpaid"<?= ($extra['paid'] ?? '') === 'unpaid' ? ' selected' : '' ?>>Not paid</option>
      </select>
    </p>

    <p>
      <label for="status">Showing</label>
      <select id="status" name="status">
        <option value="current"<?= $status === 'current' ? ' selected' : '' ?>>Current members</option>
        <option value="left"<?= $status === 'left' ? ' selected' : '' ?>>Members who have left</option>
        <option value="all"<?= $status === 'all' ? ' selected' : '' ?>>Everybody</option>
      </select>
    </p>

    <p>
      <label for="category">Category</label>
      <select id="category" name="category">
        <option value="">Any category</option>
        <option value="none"<?= ($extra['category'] ?? null) === 'none' ? ' selected' : '' ?>>
          No category
        </option>
        <?php foreach ($allCategories as $c): ?>
          <option value="<?= (int) $c['Category_ID'] ?>"
            <?= ($extra['category'] ?? null) === (int) $c['Category_ID'] ? ' selected' : '' ?>>
            <?= he($c['Name']) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </p>

    <p>
      <label for="email">Email</label>
      <select id="email" name="email">
        <option value="">Any</option>
        <option value="yes"<?= ($extra['email'] ?? '') === 'yes' ? ' selected' : '' ?>>Has one</option>
        <option value="no"<?= $noEmailOnly ? ' selected' : '' ?>>Has none</option>
      </select>
    </p>

    <p>
      <label for="post">Postal address</label>
      <select id="post" name="post">
        <option value="">Any</option>
        <option value="yes"<?= ($extra['post'] ?? '') === 'yes' ? ' selected' : '' ?>>Has one</option>
        <option value="no"<?= ($extra['post'] ?? '') === 'no' ? ' selected' : '' ?>>Has none</option>
      </select>
    </p>

    <p class="filter-go">
      <button type="submit" class="primary">Search</button>
      <?php if ($query !== '' || $groupIds || $status !== 'current' || $noEmailOnly || $extra): ?>
        <a class="clear" href="members.php">Clear</a>
      <?php endif; ?>
    </p>
  </div>

  <?php
  /**
   * One block of tick boxes with its any/all chooser.
   *
   * Groups, interests and skills are picked the same way, so they are
   * rendered by the same function: three hand-written copies would drift,
   * and the next such list should cost one call.
   */
  function filterTicks(string $legend, string $field, array $items, string $idKey,
                       array $selected, string $matchValue, string $hint,
                       ?string $detailLabel = null, string $detailValue = ''): void
  {
      if (!$items) {
          return;
      }

      // Alphabetical here, whatever order the list is kept in elsewhere.  On
      // the member's own record the curated Sort_Order is the useful one —
      // Secretary and Treasurer near the top — but somebody searching has a
      // name in mind and wants to find it by eye.  strnatcasecmp rather than
      // Collator: intl is not among the extensions the live host promises.
      usort($items, fn(array $a, array $b): int
          => strnatcasecmp((string) $a['Name'], (string) $b['Name']));
      ?>
      <fieldset class="filter-groups">
        <legend>
          <?= he($legend) ?>
          <?php if (count($items) > 1): ?>
            &mdash;
            <select name="<?= he($field) ?>match" class="inline-select">
              <option value="any"<?= $matchValue === 'any' ? ' selected' : '' ?>>any of those ticked</option>
              <option value="all"<?= $matchValue === 'all' ? ' selected' : '' ?>>all of those ticked</option>
            </select>
          <?php endif; ?>
        </legend>
        <ul class="group-ticks">
          <?php foreach ($items as $item): ?>
            <li>
              <label>
                <input type="checkbox" name="<?= he($field) ?>[]"
                       value="<?= (int) $item[$idKey] ?>"
                  <?= in_array((int) $item[$idKey], $selected, true) ? ' checked' : '' ?>>
                <?= he($item['Name']) ?>
              </label>
            </li>
          <?php endforeach; ?>
        </ul>
        <?php if ($detailLabel !== null): ?>
          <?php // Inside the same fieldset as the ticks, because the two combine:
                // ticking Postcards and typing Gippsland means one interest that
                // is both, and a box floating elsewhere on the form would not
                // say so.  See MemberQuery::where(). ?>
          <p class="filter-detail">
            <label for="<?= he($field) ?>detail"><?= he($detailLabel) ?> mentioning</label>
            <input type="search" id="<?= he($field) ?>detail"
                   name="<?= he($field) ?>detail" value="<?= he($detailValue) ?>"
                   placeholder="Gippsland, Cadbury, beer bottle&hellip;">
          </p>
        <?php endif; ?>
        <?php if ($hint !== ''): ?>
          <span class="hint"><?= $hint ?></span>
        <?php endif; ?>
      </fieldset>
      <?php
  }

  filterTicks('Groups', 'group', $allGroups, 'Group_ID', $groupIds, $groupMatch,
      'Tick none for everybody. Tick several to combine them &mdash; weekday and '
      . 'weekend volunteers together, say.');

  filterTicks('Interests', 'interest', $allInterests, 'Interest_ID',
      $extra['interest'] ?? [], $extra['interestmatch'] ?? 'any',
      'For a mailout to everybody interested in paintings <em>or</em> drawings, '
      . 'tick both and leave it on <em>any</em>. The box above searches what '
      . 'members wrote beside an interest of theirs, so it finds the collector '
      . 'of Cadbury wrappers whatever they were filed under.',
      MemberTags::kind('interest')['detail'],
      (string) ($extra['interestdetail'] ?? ''));

  filterTicks('Skills', 'skill', $allSkills, 'Skill_ID',
      $extra['skill'] ?? [], $extra['skillmatch'] ?? 'any', '');
  ?>

</form>

<?php if (!$members): ?>
  <p class="empty">
    <?= $query !== '' || $groupIds || $noEmailOnly || $extra
          ? 'No members match that selection.'
          : 'There are no members on the register yet.' ?>
    <?php if (Auth::can('edit')): ?>
      <a href="member.php?new=1">Add the first one</a>.
    <?php endif; ?>
  </p>
<?php else: ?>

<table class="members">
  <thead>
    <tr>
      <th><a href="<?= he(listUrl(['sort' => 'name', 'page' => null])) ?>">Name</a></th>
      <th>Email</th>
      <th>Phone</th>
      <th>Notes</th>
      <th><a href="<?= he(listUrl(['sort' => 'joined', 'page' => null])) ?>">Joined</a></th>
      <?php if ($status !== 'current'): ?>
        <th><a href="<?= he(listUrl(['sort' => 'left', 'page' => null])) ?>">Left</a></th>
      <?php endif; ?>
    </tr>
  </thead>
  <tbody>
    <?php foreach ($members as $m): ?>
      <?php
        $id   = (int) $m['Member_ID'];
        $name = trim($m['Given_Name'] . ' ' . $m['Family_Name']);
        if ($name === '') {
            $name = (string) $m['Organisation'];
        }
      ?>
      <tr<?= $m['Date_Left'] !== null ? ' class="left"' : '' ?>>
        <td>
          <a href="member.php?id=<?= $id ?>" class="member-name"><?= he($name) ?></a>
          <?php if ($m['Organisation'] !== null && $m['Organisation'] !== '' && $name !== $m['Organisation']): ?>
            <span class="org"><?= he($m['Organisation']) ?></span>
          <?php endif; ?>
          <?php if ($m['Username'] !== null): ?>
            <span class="badge" title="Has a login">login</span>
          <?php endif; ?>
        </td>
        <td>
          <?php foreach ($contactsByMember[$id]['email'] ?? [] as $email): ?>
            <div><a href="mailto:<?= he($email) ?>"><?= he($email) ?></a></div>
          <?php endforeach; ?>
        </td>
        <td class="phone">
          <?php foreach ($contactsByMember[$id]['phone'] ?? [] as $phone): ?>
            <div><?= he($phone) ?></div>
          <?php endforeach; ?>
        </td>
        <?php
          // Built first, so the cell can be marked empty: on a narrow screen
          // the list becomes stacked cards and a blank line would show as a
          // gap.  The template cannot leave the cell truly empty, because the
          // whitespace between PHP tags counts as content to :empty.
          $noteLines = [];
          foreach ([
              'Groups'    => $groupsByMember[$id] ?? [],
              'Skills'    => $tagsByMember['skill'][$id] ?? [],
              'Interests' => $tagsByMember['interest'][$id] ?? [],
          ] as $caption => $values) {
              if ($values) {
                  $noteLines[] = '<div><span class="note-label">' . he($caption) . ':</span> '
                               . he(implode(', ', $values)) . '</div>';
              }
          }

          // The member's own notes, last.  Flattened to one line and cut
          // short: a note can run to paragraphs, and one long one would
          // stretch every row of the list.  The full text is a click away on
          // the member's own page, and hovering shows it here.
          $ownNotes = trim(preg_replace('/\s+/', ' ', (string) ($m['Notes'] ?? '')));
          if ($ownNotes !== '') {
              $shown = mb_strlen($ownNotes) > 110
                  ? rtrim(mb_substr($ownNotes, 0, 110)) . '…'
                  : $ownNotes;
              $noteLines[] = '<div title="' . he($ownNotes) . '">'
                           . '<span class="note-label">Notes:</span> ' . he($shown) . '</div>';
          }
        ?>
        <td class="member-notes<?= $noteLines ? '' : ' no-notes' ?>"><?= implode('', $noteLines) ?></td>
        <td class="date"><?= he(showDate($m['Date_Joined'])) ?></td>
        <?php if ($status !== 'current'): ?>
          <td class="date"><?= he(showDate($m['Date_Left'])) ?></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
  </tbody>
</table>

<?php if ($pages > 1): ?>
  <nav class="pager">
    <?php if ($page > 1): ?>
      <a href="<?= he(listUrl(['page' => $page - 1])) ?>">&larr; Previous</a>
    <?php endif; ?>
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?>
      <a href="<?= he(listUrl(['page' => $page + 1])) ?>">Next &rarr;</a>
    <?php endif; ?>
  </nav>
<?php endif; ?>

<?php endif; ?>

<p class="actions">
  <?php if (Auth::can('edit')): ?>
    <a class="button" href="member.php?new=1">Add a member</a>
  <?php endif; ?>
  <?php $selection = http_build_query(
      MemberQuery::selectionParams($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra)); ?>
  <a class="button" href="<?= he('emails.php' . ($selection ? '?' . $selection : '')) ?>">
    Email list for this selection</a>
  <a class="button" href="<?= he('labels.php' . ($selection ? '?' . $selection : '')) ?>">
    Print labels for this selection</a>
</p>
<?php
Page::bottom();
