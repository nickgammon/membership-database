<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * The event log: what people did, as opposed to what the data was.
 *
 * Reads `esa_audit`, which Auth::audit() fills.  The companion to audit.php,
 * which reads the other log -- and they stay two pages over two tables rather
 * than one merged view, for the reasons under "The change history" in
 * CLAUDE.md.  One menu item reaches both, through Page::views().
 *
 * This log existed from the first commit and nothing displayed it, which made
 * three things invisible that are the whole reason for keeping it: refused
 * sign-ins, every time member details left the system by email list, label
 * sheet or backup, and -- sharpest of all -- the `change_log_suspended` entry
 * that exists precisely so a gap in the change history is explained rather
 * than merely puzzling.  That safeguard only works if somebody can read it.
 *
 * It needs ADMINISTER, where audit.php needs editing.  The rows carry
 * attempted usernames from failed sign-ins, lock-outs and password changes,
 * and the rule elsewhere is that the login panel is administrators-only on
 * purpose -- so there is nothing here to withhold from the reader, because
 * anybody who can read it may already see all of it.  The cost, stated
 * plainly: an editor who can see that an address changed cannot see that the
 * email list was exported.
 */
require_once __DIR__ . '/include/bootstrap.php';
require_once __DIR__ . '/include/Activity.php';

Auth::requireCan('admin');

const ACTIVITY_PAGE_SIZE = 50;

$page = max(1, reqInt('page') ?? 1);

// ---- The filters ---------------------------------------------------------
$from     = getStr('from') !== '' ? getStr('from') : null;
$to       = getStr('to')   !== '' ? getStr('to')   : null;
$who      = getStr('who');
$about    = reqInt('member');
$family   = getStr('family');
$event    = getStr('event');

// A date that is not a date is dropped rather than argued about, exactly as
// audit.php does it: an empty filter shows everything, which is the safe way
// to be wrong.
$isDate = static fn(?string $d): bool
    => $d !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) === 1;
$from = $isDate($from) ? $from : null;
$to   = $isDate($to)   ? $to   : null;

if ($from !== null && $to !== null && $from > $to) {
    [$from, $to] = [$to, $from];        // entered the wrong way round
}

// The events that exist, from the table rather than from Activity::LABELS --
// so an event added to the code later turns up in this filter without anybody
// remembering to list it here.
$known = Database::fetchList(
    'SELECT DISTINCT `Event` FROM `' . AUDIT_TABLE . '` ORDER BY `Event`');

// **An unrecognised filter value must match NOTHING, never everything.**
// Dropping it and showing the lot is how a stale bookmark turns "show me the
// refused sign-ins" into every entry there is, which somebody then reads as
// that many refusals.  That is the silently-widened selection CLAUDE.md warns
// about under "Choosing who", and it is worse on a log than on a label sheet:
// the wrong number here is evidence.
$impossible = false;

$families = Activity::families();
if ($family !== '' && !isset($families[$family])) {
    $impossible = true;
}

// An event name is an OPEN vocabulary -- the literals are passed to
// Auth::audit() from a dozen pages, with no table defining them -- so "no
// entries of that kind yet" is an ordinary state rather than a malformed
// request, and `$known` is what exists today, not what is permitted.  So the
// filter is kept whether or not it is in that list: an event with no entries
// then matches nothing all by itself, which is the honest answer.  It is bound
// as a parameter, so an unknown value is a string comparison and nothing more.
$eventIsKnown = in_array($event, $known, true);

$where  = ['1'];
$params = [];

if ($impossible) {
    $where[] = '0';
}
if ($from !== null) {
    $where[]  = 'a.`Audit_Date` >= ?';
    $params[] = $from . ' 00:00:00';
}
if ($to !== null) {
    // Inclusive of the whole closing day, which is what somebody picking a
    // date means.  A plain <= would stop at midnight and lose the day.
    $where[]  = 'a.`Audit_Date` < ?';
    $params[] = date('Y-m-d', strtotime($to . ' +1 day')) . ' 00:00:00';
}
if ($who === 'cli') {
    $where[] = 'a.`Remote_IP` = \'cli\'';
} elseif ($who !== '' && preg_match('/^\d+$/', $who)) {
    $where[]  = 'a.`Member_ID` = ?';
    $params[] = (int) $who;
}
if ($about !== null) {
    // Which member the entry is ABOUT, as opposed to who did it.  The test
    // lives in Activity, where the same convention names the member in the
    // Detail column; see "Which member an entry is about" there.
    [$clause, $args] = Activity::aboutSql($about);
    $where[] = str_replace('`Detail`', 'a.`Detail`', $clause);
    $params  = array_merge($params, $args);
}
if ($event !== '') {
    $where[]  = 'a.`Event` = ?';
    $params[] = $event;
} elseif ($family !== '') {
    // A family with no events would become "IN ()", which is a syntax error.
    // It cannot happen with the map as it stands, and the guard costs nothing.
    $events = Activity::eventsIn($family);
    if ($events !== []) {
        $where[] = 'a.`Event` IN (' . implode(',', array_fill(0, count($events), '?')) . ')';
        $params  = array_merge($params, $events);
    }
}
$sql = implode(' AND ', $where);

$total  = (int) Database::fetchColumn(
    'SELECT COUNT(*) FROM `' . AUDIT_TABLE . '` a WHERE ' . $sql, $params);
$pages  = max(1, (int) ceil($total / ACTIVITY_PAGE_SIZE));
$page   = min($page, $pages);
$offset = ($page - 1) * ACTIVITY_PAGE_SIZE;

// LIMIT and OFFSET interpolated as validated integers, not bound: placeholders
// there are sent as strings and rejected.
$rows = Database::fetchAll(
    'SELECT a.*,
            TRIM(CONCAT(COALESCE(m.`Given_Name`, \'\'), \' \',
                        COALESCE(m.`Family_Name`, \'\'))) AS `Who_Name`,
            m.`Organisation` AS `Who_Org`,
            (m.`Member_ID` IS NOT NULL) AS `Who_Remains`
       FROM `' . AUDIT_TABLE . '` a
       LEFT JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = a.`Member_ID`
      WHERE ' . $sql . '
      ORDER BY a.`Audit_ID` DESC
      LIMIT ' . (int) ACTIVITY_PAGE_SIZE . ' OFFSET ' . (int) $offset,
    $params
);

// Everybody who appears in the log, for the filter -- rather than every member
// with a login, because the useful list is the one with entries behind it.
$whoAppears = Database::fetchAll(
    'SELECT DISTINCT a.`Member_ID`,
            TRIM(CONCAT(COALESCE(m.`Given_Name`, \'\'), \' \',
                        COALESCE(m.`Family_Name`, \'\'))) AS `Name`,
            m.`Username`,
            (m.`Member_ID` IS NOT NULL) AS `Remains`
       FROM `' . AUDIT_TABLE . '` a
       LEFT JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = a.`Member_ID`
      WHERE a.`Member_ID` IS NOT NULL
      ORDER BY `Name`'
);
$hasCli = Database::exists(AUDIT_TABLE, '`Remote_IP` = \'cli\'');
$oldest = Database::fetchColumn('SELECT MIN(`Audit_Date`) FROM `' . AUDIT_TABLE . '`');

// ---------------------------------------------------------------------------
// Everybody the log says something ABOUT, for the Member filter
// ---------------------------------------------------------------------------
// Read out of the details, since there is no column for it; the ids are
// narrowed in SQL first so only details that mention somebody come back.
// That is a scan, and it is affordable because this log holds one row per
// deliberate act rather than one per request -- a few thousand over a
// society's lifetime.  If it ever is not, the answer is a column on the
// table, not a cleverer query.
$aboutIds = [];
foreach (Database::fetchList(
             'SELECT `Detail` FROM `' . AUDIT_TABLE . '`
               WHERE `Detail` LIKE \'%member %\'') as $detail) {
    foreach (Activity::mentionedIds($detail) as $id) {
        $aboutIds[$id] = true;
    }
}
// An id arriving in the query string is offered too, even with nothing behind
// it, so the dropdown shows what is being filtered on rather than reading
// "Anybody" over an empty table.
if ($about !== null) {
    $aboutIds[$about] = true;
}

$aboutAppears = [];
if ($aboutIds !== []) {
    $aboutAppears = Database::fetchPairs(
        'SELECT `Member_ID`,
                COALESCE(NULLIF(TRIM(CONCAT(COALESCE(`Given_Name`, \'\'), \' \',
                                            COALESCE(`Family_Name`, \'\'))), \'\'),
                         NULLIF(TRIM(`Organisation`), \'\')) AS `Name`
           FROM `' . MEMBER_TABLE . '`
          WHERE `Member_ID` IN ('
              . implode(',', array_map('intval', array_keys($aboutIds))) . ')');

    // A member who has gone keeps their place in the list: the entries about
    // them are still there, and are often the ones somebody is looking for.
    foreach (array_keys($aboutIds) as $id) {
        if (!isset($aboutAppears[$id])) {
            $aboutAppears[$id] = 'member ' . $id . ', no longer in the register';
        }
    }
    uasort($aboutAppears, 'strnatcasecmp');
}

// ---------------------------------------------------------------------------
// The members the details on this page mention
// ---------------------------------------------------------------------------
// A detail says "Member 21: family name" rather than naming anybody, and that
// is right in the stored record: a name moves -- this very entry is somebody
// correcting one -- and an id does not.  So the name is looked up for the
// page instead, which also means the twelve entries already written get it.
//
// Reading the ids out of the text is the only way: `Member_ID` on the row is
// who *acted*, and this log has no column for who it was about.  Every writer
// spells it "member <id>", so one pattern finds them all; see the detail
// strings in member.php and Auth.php.
$mentioned = [];
foreach ($rows as $r) {
    foreach (Activity::mentionedIds($r['Detail'] ?? null) as $id) {
        $mentioned[$id] = true;
    }
}

$mentionedNames = [];
if ($mentioned !== []) {
    $ids = array_keys($mentioned);
    $mentionedNames = Database::fetchPairs(
        'SELECT `Member_ID`,
                COALESCE(NULLIF(TRIM(CONCAT(COALESCE(`Given_Name`, \'\'), \' \',
                                            COALESCE(`Family_Name`, \'\'))), \'\'),
                         NULLIF(TRIM(`Organisation`), \'\'))
           FROM `' . MEMBER_TABLE . '`
          WHERE `Member_ID` IN (' . implode(',', array_map('intval', $ids)) . ')');
}


/** This page with one filter changed. */
function activityUrl(array $changes = []): string
{
    $params = array_merge([
        'from'   => getStr('from') ?: null,
        'to'     => getStr('to') ?: null,
        'who'    => getStr('who') ?: null,
        'member' => reqInt('member'),
        'family' => getStr('family') ?: null,
        'event'  => getStr('event') ?: null,
        'page'   => reqInt('page'),
    ], $changes);

    $query = http_build_query(array_filter(
        $params, fn($v) => $v !== null && $v !== ''));

    return 'activity.php' . ($query !== '' ? '?' . $query : '');
}


/**
 * Who the entry is about: a member's name where there is one, the username
 * that was typed where there is not, and the command line where nobody was
 * logged in.
 *
 * Member_ID is the person signed in for most events, but for a refused
 * sign-in it is whoever owns the username that was tried -- and for
 * "no such login" it is null, because no such person exists.  That is why the
 * attempted username matters here and is shown in quotes: it is the only
 * record of what somebody typed.
 *
 * An id with nobody behind it is said so rather than called nobody.  The log
 * outlives the register -- deliberately, since a deleted member's actions are
 * exactly what somebody later wants to look up -- so a member who has since
 * gone leaves an id and no name.  Reading that as "nobody signed in" would
 * be wrong twice over: somebody did, and the id is the one clue left as to
 * who.  Worth knowing that the clue can mislead after an import, because
 * `import_access.php` preserves the ids Access gave and may hand this one to
 * a different person; `bin/trim_activity.php` is for exactly that.
 */
function whoActed(array $row): string
{
    $name = trim((string) $row['Who_Name']) ?: trim((string) ($row['Who_Org'] ?? ''));
    if ($name !== '') {
        return $name;
    }
    if (($row['Username'] ?? '') !== '') {
        return '“' . $row['Username'] . '”';
    }
    if ($row['Member_ID'] !== null) {
        return 'member ' . (int) $row['Member_ID']
             . ($row['Who_Remains'] ? ', no name recorded' : ', no longer in the register');
    }
    return (string) $row['Remote_IP'] === 'cli' ? 'command line' : 'nobody signed in';
}

/**
 * The detail broken into pieces, so a member it mentions can be a link.
 *
 * Returns a list of segments, each either ['text' => string] or
 * ['id' => int, 'name' => string].  **Pieces rather than HTML, deliberately:**
 * there are no pre-built-HTML exceptions in this application, and the detail
 * is text a person typed as often as not.  The template escapes each piece.
 *
 * An id with no name behind it is left as the words that were stored.  The
 * member has gone, and inventing anything there would be worse than the id.
 */
function detailParts(?string $detail, array $names): array
{
    $detail = (string) $detail;
    if ($detail === '') {
        return [];
    }

    // Two capture groups, so the split yields three entries per match:
    // the text before it, the phrase, and the id inside the phrase.
    $bits  = preg_split(Activity::MENTIONS, $detail, -1, PREG_SPLIT_DELIM_CAPTURE);
    $parts = [];
    foreach ($bits as $i => $piece) {
        if ($i % 3 === 2) {
            continue;                       // the id, already read from the phrase
        }
        if ($i % 3 === 0) {
            if ($piece !== '') {
                $parts[] = ['text' => $piece];
            }
            continue;
        }
        $id = (int) preg_replace('/\D+/', '', $piece);
        if (isset($names[$id]) && (string) $names[$id] !== '') {
            $parts[] = ['id' => $id, 'name' => (string) $names[$id]];
        } else {
            $parts[] = ['text' => $piece];  // as written: there is nobody to name
        }
    }
    return $parts;
}


Page::top('Activity', '', 'wide');
?>
<h1>Audit</h1>
<?php Page::views(['audit.php' => 'Record changes', 'activity.php' => 'Activity'],
                  'activity.php'); ?>
<p class="count">
  What people did: signed in, printed labels, took an email list, downloaded a
  backup.
  <?php if ($oldest): ?>
    Kept since <?= he(showDate(substr((string) $oldest, 0, 10))) ?>.
  <?php endif; ?>
</p>

<form method="get" action="activity.php" class="filters">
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
      <label for="who">Who</label>
      <select id="who" name="who">
        <option value="">Anybody</option>
        <?php foreach ($whoAppears as $u): ?>
          <option value="<?= (int) $u['Member_ID'] ?>"
                  <?= $who === (string) $u['Member_ID'] ? ' selected' : '' ?>>
            <?= he(trim((string) $u['Name'])
                   ?: ((string) ($u['Username'] ?? '') !== ''
                        ? (string) $u['Username']
                        : 'member ' . (int) $u['Member_ID']
                          . ($u['Remains'] ? ', no name recorded'
                                           : ', no longer in the register'))) ?>
          </option>
        <?php endforeach; ?>
        <?php if ($hasCli): ?>
          <option value="cli"<?= $who === 'cli' ? ' selected' : '' ?>>Command line</option>
        <?php endif; ?>
      </select>
    </p>
    <?php if ($aboutAppears !== []): ?>
      <p>
        <label for="member">Member</label>
        <select id="member" name="member">
          <option value="">Anybody</option>
          <?php foreach ($aboutAppears as $id => $name): ?>
            <option value="<?= (int) $id ?>"<?= $about === (int) $id ? ' selected' : '' ?>>
              <?= he((string) $name) ?>
            </option>
          <?php endforeach; ?>
        </select>
      </p>
    <?php endif; ?>
    <p>
      <label for="family">Kind</label>
      <select id="family" name="family">
        <option value="">Anything</option>
        <?php foreach ($families as $key => $label): ?>
          <option value="<?= he($key) ?>"<?= $family === $key ? ' selected' : '' ?>>
            <?= he($label) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </p>
    <p>
      <label for="event">Event</label>
      <select id="event" name="event">
        <option value="">Any</option>
        <?php
          // Alphabetical by the words on screen, not by the stored name:
          // this is a list somebody finds an entry in by eye.
          $choices = [];
          foreach ($known as $name) {
              $choices[$name] = Activity::label($name);
          }
          // A chosen event with no entries is still the active filter, so it
          // has to appear here -- otherwise the box reads "Any" while the
          // page is showing one event's worth of nothing.
          if ($event !== '' && !$eventIsKnown) {
              $choices[$event] = Activity::label($event);
          }
          uasort($choices, 'strnatcasecmp');
        ?>
        <?php foreach ($choices as $name => $label): ?>
          <option value="<?= he($name) ?>"<?= $event === $name ? ' selected' : '' ?>>
            <?= he(ucfirst($label)) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </p>
    <p class="filter-go">
      <button type="submit" class="primary">Show</button>
      <a class="clear" href="activity.php">Clear</a>
    </p>
  </div>
  <?php if ($event !== '' && $family !== ''): ?>
    <p class="hint">
      One event is chosen, so the <em>kind</em> above is not being applied.
      <a href="<?= he(activityUrl(['event' => null, 'page' => null])) ?>">Show the whole kind</a>
    </p>
  <?php endif; ?>
</form>

<p class="count">
  <?= $total ?> entr<?= $total === 1 ? 'y' : 'ies' ?><?= $total > ACTIVITY_PAGE_SIZE
      ? ', most recent first' : '' ?>.
</p>

<?php if (!$rows): ?>
  <p class="empty">
    <?php // "Nothing matches" is wrong when nothing has been recorded at all. ?>
    <?= count($where) > 1
          ? 'Nothing matches that. Try widening the dates.'
          : 'Nothing has been recorded yet.' ?>
  </p>
<?php else: ?>

<table class="audit">
  <thead>
    <tr><th>When</th><th>Who</th><th>What happened</th><th>Detail</th><th>Address</th></tr>
  </thead>
  <tbody>
  <?php foreach ($rows as $r): ?>
    <?php $ev = (string) $r['Event']; $mark = Activity::notable($ev); ?>
    <tr<?= $mark !== '' ? ' class="activity-' . he($mark) . '"' : '' ?>>
      <td class="date" title="<?= he((string) $r['Audit_Date']) ?>">
        <?= he(showDate(substr((string) $r['Audit_Date'], 0, 10))) ?>
        <span class="audit-time"><?= he(date('g:ia', strtotime((string) $r['Audit_Date']))) ?></span>
      </td>
      <?php
        // No "only this person" link here, unlike audit.php: the Who filter
        // above is a dropdown of everybody who appears in the log, so a link
        // per row would be a second way to do the same thing.  On audit.php
        // the equivalent link filters by who the change was *about*, which
        // has no dropdown, so it stays there.
      ?>
      <td>
        <?php if ($r['Member_ID'] !== null && trim((string) $r['Who_Name'] . (string) $r['Who_Org']) !== ''): ?>
          <a href="member.php?id=<?= (int) $r['Member_ID'] ?>"><?= he(whoActed($r)) ?></a>
        <?php else: ?>
          <span class="hint-inline"><?= he(whoActed($r)) ?></span>
        <?php endif; ?>
      </td>
      <td>
        <span class="badge"><?= he(Activity::label($ev)) ?></span>
      </td>
      <?php
        // Echoed in one block rather than laid out across lines: a newline
        // between the pieces would show as a space before the colon in
        // "Marjorie Haldane: family name".
      ?>
      <td><?php foreach (detailParts($r['Detail'] ?? null, $mentionedNames) as $part) {
              if (isset($part['id'])) {
                  echo '<a href="member.php?id=', (int) $part['id'],
                       '" title="member ', (int) $part['id'], '">',
                       he($part['name']), '</a>';
              } else {
                  echo he($part['text']);
              }
          } ?></td>
      <td class="ip">
        <?= he((string) $r['Remote_IP'] === 'cli' ? 'command line' : (string) $r['Remote_IP']) ?>
      </td>
    </tr>
  <?php endforeach; ?>
  </tbody>
</table>

<?php if ($pages > 1): ?>
  <nav class="pager">
    <?php if ($page > 1): ?>
      <a href="<?= he(activityUrl(['page' => $page - 1])) ?>">&larr; Newer</a>
    <?php endif; ?>
    <span>Page <?= $page ?> of <?= $pages ?></span>
    <?php if ($page < $pages): ?>
      <a href="<?= he(activityUrl(['page' => $page + 1])) ?>">Older &rarr;</a>
    <?php endif; ?>
  </nav>
<?php endif; ?>

<?php endif; ?>

<p class="hint">
  <strong>Who</strong> is the person who was signed in — or, for a refused
  sign-in, the account whose username was typed, in quotation marks when no
  such member exists. <em>Command line</em> means one of the
  <code>bin/</code> scripts rather than a browser. Entries are never amended or
  deleted by these pages; that is what makes the log worth having.
</p>
<?php
Page::bottom();
