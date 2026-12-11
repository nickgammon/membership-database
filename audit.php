<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * The change history: who changed what, when, and what it was before.
 *
 * Reads `esa_db_audit`, which include/ChangeLog.php fills from every write
 * that goes through Database::insert(), update() or delete().  Most recent
 * first, because the question is nearly always "what just happened" or "when
 * did this change", and both are answered from the top.
 *
 * Filtering is deliberately plain SQL built here rather than through
 * MemberQuery: this selects log rows, not members, and the two have nothing
 * in common but the word "filter".
 *
 * Open to editors, because "who changed this address" is an editing question
 * and the people who need the answer are the ones maintaining the register.
 * Two things are held back from anybody who is not an administrator, both for
 * the same reason -- the login panel is administrators-only on purpose:
 * usernames (ChangeLog::ADMIN_ONLY) and the username fallback for a member
 * with no name recorded.
 */
require_once __DIR__ . '/include/bootstrap.php';

Auth::requireCan('edit');

const AUDIT_PAGE_SIZE = 50;

$page = max(1, reqInt('page') ?? 1);

// ---- The filters ---------------------------------------------------------
$from   = postDate('from') ?? (getStr('from') !== '' ? getStr('from') : null);
$to     = postDate('to')   ?? (getStr('to')   !== '' ? getStr('to')   : null);
$userId = getStr('user');
$table  = getStr('table');
$memberId = reqInt('member');
$op     = getStr('op');

// A date that is not a date is dropped rather than argued about: an empty
// filter shows everything, which is the safe way to be wrong.
$isDate = static fn(?string $d): bool
    => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
$from = $isDate($from) ? $from : null;
$to   = $isDate($to)   ? $to   : null;

if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];        // entered the wrong way round
}

$watched = ChangeLog::watched();
if ($table !== '' && !isset($watched[$table])) {
    $table = '';
}
if (!in_array($op, ['insert', 'update', 'delete'], true)) {
    $op = '';
}

$where  = ['1'];
$params = [];

if ($from !== null) {
    $where[]  = 'a.`when` >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to !== null) {
    // Inclusive of the whole closing day, which is what somebody picking a
    // date means.  A plain <= would stop at midnight and lose the day.
    $where[]  = 'a.`when` < ?';
    $params[] = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
}
if ($userId === 'cli') {
    $where[] = 'a.`user_id` IS NULL';
} elseif ($userId !== '' && preg_match('/^\d+$/', $userId)) {
    $where[]  = 'a.`user_id` = ?';
    $params[] = (int) $userId;
}
if ($table !== '') {
    $where[]  = 'a.`entity_table` = ?';
    $params[] = $table;
}
if ($memberId !== null) {
    $where[]  = 'a.`member_id` = ?';
    $params[] = $memberId;
}
if ($op !== '') {
    $where[]  = 'a.`op` = ?';
    $params[] = $op;
}
$sql = implode(' AND ', $where);

$total  = (int) Database::fetchColumn(
    'SELECT COUNT(*) FROM `' . CHANGE_TABLE . '` a WHERE ' . $sql, $params);
$pages  = max(1, (int) ceil($total / AUDIT_PAGE_SIZE));
$page   = min($page, $pages);
$offset = ($page - 1) * AUDIT_PAGE_SIZE;

// LIMIT and OFFSET interpolated as validated integers, not bound: placeholders
// there are sent as strings and rejected.
$rows = Database::fetchAll(
    'SELECT a.*,
            TRIM(CONCAT(COALESCE(u.`Given_Name`, \'\'), \' \',
                        COALESCE(u.`Family_Name`, \'\'))) AS `By_Name`,
            u.`Username` AS `By_Username`,
            TRIM(CONCAT(COALESCE(m.`Given_Name`, \'\'), \' \',
                        COALESCE(m.`Family_Name`, \'\'))) AS `About_Name`,
            m.`Organisation` AS `About_Org`
       FROM `' . CHANGE_TABLE . '` a
       LEFT JOIN `' . MEMBER_TABLE . '` u ON u.`Member_ID` = a.`user_id`
       LEFT JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = a.`member_id`
      WHERE ' . $sql . '
      ORDER BY a.`id` DESC
      LIMIT ' . (int) AUDIT_PAGE_SIZE . ' OFFSET ' . (int) $offset,
    $params
);

// Everybody who appears in the log as having changed something, for the
// filter — rather than every member with a login, because the useful list is
// the one with entries behind it.
$whoDidThings = Database::fetchAll(
    'SELECT DISTINCT a.`user_id`,
            TRIM(CONCAT(COALESCE(u.`Given_Name`, \'\'), \' \',
                        COALESCE(u.`Family_Name`, \'\'))) AS `Name`,
            u.`Username`
       FROM `' . CHANGE_TABLE . '` a
       LEFT JOIN `' . MEMBER_TABLE . '` u ON u.`Member_ID` = a.`user_id`
      WHERE a.`user_id` IS NOT NULL
      ORDER BY `Name`'
);
$hasCli = Database::exists(CHANGE_TABLE, '`user_id` IS NULL');

// ---------------------------------------------------------------------------
// Which of the contact details on this page are addresses
// ---------------------------------------------------------------------------
// An address is shown as a block whether or not it was typed on more than one
// line.  Deciding that by "does it contain a newline" was not enough: three
// addresses in this register were entered on a single line, and showing those
// as a run of text hid the fact -- which is worth seeing, because they print
// on a label the same way.  The Kind is what says this is an address; the
// contact type's Description is free text and may be renamed to anything.
$addressTypes = [];
foreach ($rows as $r) {
    if ((string) $r['entity_table'] !== CONTACT_TABLE) {
        continue;
    }
    $snapshot = ChangeLog::decode($r['after_json'] ?? null)
              + ChangeLog::decode($r['before_json'] ?? null);
    if (isset($snapshot['Contact_Type_ID'])) {
        $addressTypes[(int) $snapshot['Contact_Type_ID']] = false;
    }
}
if ($addressTypes !== []) {
    foreach (Database::fetchList(
                 'SELECT `Contact_Type_ID` FROM `' . CONTACT_TYPE_TABLE . '`
                   WHERE `Kind` = \'address\'
                     AND `Contact_Type_ID` IN ('
                   . implode(',', array_map('intval', array_keys($addressTypes))) . ')')
             as $typeId) {
        $addressTypes[(int) $typeId] = true;
    }
}

// Everybody the history says something about, for the Member filter.  This is
// `member_id`, not `user_id`: who the change concerned rather than who made
// it, which is the question the column exists to answer.
$aboutAppears = Database::fetchPairs(
    'SELECT DISTINCT a.`member_id`,
            COALESCE(NULLIF(TRIM(CONCAT(COALESCE(m.`Given_Name`, \'\'), \' \',
                                        COALESCE(m.`Family_Name`, \'\'))), \'\'),
                     NULLIF(TRIM(m.`Organisation`), \'\')) AS `Name`
       FROM `' . CHANGE_TABLE . '` a
       LEFT JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = a.`member_id`
      WHERE a.`member_id` IS NOT NULL');

// Offered even when the member has gone, or when the id came in the query
// string with nothing behind it: the entries are what somebody is after, and
// a dropdown reading "Anybody" over a filtered table would be a lie.
if ($memberId !== null && !isset($aboutAppears[$memberId])) {
    $aboutAppears[$memberId] = null;
}
foreach ($aboutAppears as $id => $name) {
    if ((string) $name === '') {
        $aboutAppears[$id] = 'member ' . $id . ', no longer in the register';
    }
}
uasort($aboutAppears, 'strnatcasecmp');

$oldest = Database::fetchColumn('SELECT MIN(`when`) FROM `' . CHANGE_TABLE . '`');


/** This page with one filter changed. */
function auditUrl(array $changes = []): string
{
    $params = array_merge([
        'from'   => getStr('from') ?: null,
        'to'     => getStr('to') ?: null,
        'user'   => getStr('user') ?: null,
        'table'  => getStr('table') ?: null,
        'member' => reqInt('member'),
        'op'     => getStr('op') ?: null,
        'page'   => reqInt('page'),
    ], $changes);

    $query = http_build_query(array_filter(
        $params, fn($v) => $v !== null && $v !== ''));

    return 'audit.php' . ($query !== '' ? '?' . $query : '');
}


/** Who made a change: a name, a username, or the command line. */
function whoDid(array $row): string
{
    if ($row['user_id'] === null) {
        return 'command line';
    }

    $name = trim((string) $row['By_Name']);
    if ($name !== '') {
        return $name;
    }

    // Falling back to the username would hand an editor the very thing
    // ChangeLog::ADMIN_ONLY withholds, by a side door.
    return Auth::can('admin') && ($row['By_Username'] ?? '') !== ''
        ? (string) $row['By_Username']
        : 'member ' . $row['user_id'];
}


/**
 * What the change was about, in words: the member if it concerns one, else
 * the named thing, else the table's own label.
 */
function whatAbout(array $row): string
{
    $table    = (string) $row['entity_table'];
    $snapshot = ChangeLog::decode($row['after_json'] ?? null)
              + ChangeLog::decode($row['before_json'] ?? null);

    $name = ChangeLog::entityName(
        $table,
        $row['entity_id'] === null ? null : (int) $row['entity_id'],
        $snapshot
    );

    if ($name === null) {
        // Since deleted, so take the name from the snapshot — which is why
        // one is kept.  Not the contact value: an address is several lines
        // long and belongs in the change column, not the heading.
        foreach (['Name', 'Description'] as $column) {
            if (isset($snapshot[$column]) && $snapshot[$column] !== '') {
                $name = (string) $snapshot[$column];
                break;
            }
        }
    }

    if ($name !== null) {
        $name = trim(preg_replace('/\s+/', ' ', $name) ?? $name);
        if (mb_strlen($name) > 40) {
            $name = mb_substr($name, 0, 40) . '…';
        }
    }

    return ChangeLog::label($table) . ($name !== null && $name !== '' ? ' — ' . $name : '');
}


/** A value as it should read in the log: visibly empty when it is empty. */
function auditValue(string $value, bool $asBlock = false): string
{
    // A postal address is the common multi-line value here, and flattening it
    // made the one field most worth reading the least readable -- four lines
    // run together, with any wrap landing under the field's name instead of
    // under the value.  A value with lines in it keeps them and is drawn as
    // one block; so is anything the caller says is an address, even on a
    // single line, because that is a fact about the data worth seeing rather
    // than hiding.  Everything else stays inline: a box round a date would be
    // noise.
    $hasLines = preg_match('/\R/', $value) === 1;

    if ($hasLines) {
        // Trailing blanks and CRLF come in from textareas; the lines
        // themselves are left exactly as they were typed.
        $value = trim(preg_replace('/[ \t]+(\R)/', '$1', lf($value)) ?? $value);
    } else {
        $value = trim(preg_replace('/\s+/', ' ', $value) ?? $value);
    }

    $block = $hasLines || $asBlock;

    if ($value === '') {
        return '<span class="audit-empty">empty</span>';
    }
    if (mb_strlen($value) > 120) {
        $value = rtrim(mb_substr($value, 0, 120)) . '…';
    }

    return $block
        ? '<span class="audit-value audit-block">' . he($value) . '</span>'
        : '<span class="audit-value">' . he($value) . '</span>';
}

// The other log needs administer, so an editor is offered no tab to it: a tab
// that answers with 403 is worse than no tab.  See activity.php for why the
// two are separate pages over separate tables.
$views = ['audit.php' => 'Record changes'];
if (Auth::can('admin')) {
    $views['activity.php'] = 'Activity';
}

Page::top('Audit', '', 'wide');
?>
<h1>Audit</h1>
<?php Page::views($views, 'audit.php'); ?>
<p class="count">
  Every change to the register: what it was, what it became, and who did it.
  <?php if ($oldest): ?>
    Kept since <?= he(showDate(substr((string) $oldest, 0, 10))) ?>.
  <?php endif; ?>
</p>

<form method="get" action="audit.php" class="filters">
  <div class="filter-row">
    <p>
      <label for="from">From</label>
      <input type="date" id="from" name="from" value="<?= he($from ?? '') ?>">
    </p>
    <p>
      <label for="to">To</label>
      <input type="date" id="to" name="to" value="<?= he($to ?? '') ?>">
    </p>
    <p>
      <label for="user">Changed by</label>
      <select id="user" name="user">
        <option value="">Anybody</option>
        <?php foreach ($whoDidThings as $u): ?>
          <option value="<?= (int) $u['user_id'] ?>"
                  <?= $userId === (string) $u['user_id'] ? ' selected' : '' ?>>
            <?= he(trim((string) $u['Name']) ?: whoDid(['user_id' => $u['user_id'],
                                                          'By_Name' => '',
                                                          'By_Username' => $u['Username']])) ?>
          </option>
        <?php endforeach; ?>
        <?php if ($hasCli): ?>
          <option value="cli"<?= $userId === 'cli' ? ' selected' : '' ?>>Command line</option>
        <?php endif; ?>
      </select>
    </p>
    <?php if ($aboutAppears !== []): ?>
      <p>
        <label for="member">Member</label>
        <select id="member" name="member">
          <option value="">Anybody</option>
          <?php foreach ($aboutAppears as $id => $name): ?>
            <option value="<?= (int) $id ?>"<?= $memberId === (int) $id ? ' selected' : '' ?>>
              <?= he((string) $name) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </p>
    <?php endif; ?>
    <p>
      <label for="table">What</label>
      <select id="table" name="table">
        <option value="">Anything</option>
        <?php foreach ($watched as $name => $spec): ?>
          <option value="<?= he($name) ?>"<?= $table === $name ? ' selected' : '' ?>>
            <?= he(ucfirst($spec['label'])) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </p>
    <p>
      <label for="op">Kind</label>
      <select id="op" name="op">
        <option value="">Any</option>
        <option value="insert"<?= $op === 'insert' ? ' selected' : '' ?>>Added</option>
        <option value="update"<?= $op === 'update' ? ' selected' : '' ?>>Changed</option>
        <option value="delete"<?= $op === 'delete' ? ' selected' : '' ?>>Removed</option>
      </select>
    </p>
    <p class="filter-go">
      <button type="submit" class="primary">Show</button>
      <a class="clear" href="audit.php">Clear</a>
    </p>
  </div>
</form>

<p class="count">
  <?= $total ?> change<?= $total === 1 ? '' : 's' ?><?= $total > AUDIT_PAGE_SIZE
      ? ', most recent first' : '' ?>.
</p>

<?php if (!$rows): ?>
  <p class="empty">
    <?php // "Nothing matches" is wrong when nothing has been recorded at all. ?>
    <?= count($where) > 1
          ? 'Nothing matches that. Try widening the dates.'
          : 'Nothing has been recorded yet. Changes made from now on will appear here.' ?>
  </p>
<?php else: ?>

<table class="audit">
  <thead>
    <tr>
      <th>When</th><th>Changed by</th><th>Kind</th><th>What</th><th>Member</th><th>Change</th>
    </tr>
  </thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <?php
      $before = ChangeLog::decode($r['before_json']);
      $after  = ChangeLog::decode($r['after_json']);
      $op     = (string) $r['op'];

      // Is this entry's `Contact` column an address?  Only the contact table
      // has one, and only its Kind can say; see $addressTypes above.
      $typeId  = (int) ($after['Contact_Type_ID'] ?? $before['Contact_Type_ID'] ?? 0);
      $isAddress = (string) $r['entity_table'] === CONTACT_TABLE
                && ($addressTypes[$typeId] ?? false);
    ?>
    <tr class="audit-<?= he($op) ?>">
      <td class="date" title="<?= he((string) $r['when']) ?>">
        <?= he(showDate(substr((string) $r['when'], 0, 10))) ?>
        <span class="audit-time"><?= he(date('g:ia', strtotime((string) $r['when']))) ?></span>
      </td>
      <td>
        <?php if ($r['user_id'] !== null): ?>
          <a href="<?= he(auditUrl(['user' => (int) $r['user_id'], 'page' => null])) ?>"><?= he(whoDid($r)) ?></a>
        <?php else: ?>
          <span class="hint-inline"><?= he(whoDid($r)) ?></span>
        <?php endif; ?>
      </td>
      <td><span class="badge"><?= he(['insert' => 'added', 'update' => 'changed',
                                      'delete' => 'removed'][$op] ?? $op) ?></span></td>
      <td><?= he(whatAbout($r)) ?></td>
      <td>
        <?php if ($r['member_id'] !== null): ?>
          <?php $who = trim((string) $r['About_Name']) ?: (string) ($r['About_Org'] ?? ''); ?>
          <?php if ($who !== ''): ?>
            <a href="member.php?id=<?= (int) $r['member_id'] ?>"><?= he($who) ?></a>
          <?php else: ?>
            <span class="hint-inline">member <?= (int) $r['member_id'] ?>, no longer in the register</span>
          <?php endif; ?>
        <?php endif; ?>
      </td>
      <td class="audit-change">
        <?php if ($op === 'update'): ?>
          <?php $changed = ChangeLog::interesting($before, $after); ?>
          <?php if (!$changed): ?>
            <span class="hint-inline">nothing recorded</span>
          <?php else: ?>
            <ul class="audit-fields">
              <?php foreach ($changed as $column => [$was, $now]): ?>
                <li>
                  <span class="audit-field"><?= he($column) ?></span>
                  <?php
                    // No whitespace inside .audit-values: a newline before
                    // the first value renders as a space, which indents a
                    // bordered block away from the column it belongs to.
                  ?>
                  <?php $block = $isAddress && $column === 'Contact'; ?>
                  <span class="audit-values"><?php if (ChangeLog::readableBy($column)): ?><?=
                    auditValue($was, $block) ?> <span class="audit-arrow">&rarr;</span> <?=
                    auditValue($now, $block) ?><?php else: ?><span class="audit-empty"><?=
                    he(ChangeLog::WITHHELD) ?></span><?php endif; ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        <?php else: ?>
          <?php
            // For an addition or a removal the whole row is the change, so
            // show the columns that say something: no stamps, no raw ids.
            $snapshot = ChangeLog::readable($op === 'delete' ? $before : $after);
          ?>
          <?php if (!$snapshot): ?>
            <?php
              // Nothing left to say once the ids are dropped, which is the
              // normal case for a group or interest: "added group membership
              // — Volunteer" is the whole story and repeating it here, or
              // apologising for having no detail, only adds noise.
            ?>
          <?php else: ?>
            <ul class="audit-fields">
              <?php foreach ($snapshot as $column => $value): ?>
                <li>
                  <span class="audit-field"><?= he($column) ?></span>
                  <span class="audit-values"><?=
                      auditValue((string) $value, $isAddress && $column === 'Contact') ?></span>
                </li>
              <?php endforeach; ?>
            </ul>
          <?php endif; ?>
        <?php endif; ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<?php if ($pages > 1): ?>
  <nav class="pager">
    <?php if ($page > 1): ?>
      <a href="<?= he(auditUrl(['page' => $page - 1])) ?>">&larr; Newer</a>
    <?php endif; ?>
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?>
      <a href="<?= he(auditUrl(['page' => $page + 1])) ?>">Older &rarr;</a>
    <?php endif; ?>
  </nav>
<?php endif; ?>

<?php endif; ?>

<p class="hint">
  Changes made through these pages, and by the command-line scripts. A change
  made directly in the database — in phpMyAdmin, say — leaves no entry here,
  which is one reason not to do that to a live register.
</p>
<?php
Page::bottom();
