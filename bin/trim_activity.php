<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Remove event-log entries from before this register was loaded.
 *
 *     php bin/trim_activity.php                    # what would go, and why
 *     php bin/trim_activity.php --go               # remove them
 *     php bin/trim_activity.php --before=2026-12-05 --go
 *
 * The event log is append-only in normal use, and that is the point of it.
 * This exists for one situation, which an import creates and nothing else
 * does: **a replaced register leaves entries naming member ids that have
 * since been handed to different people.**  `import_access.php --wipe`
 * preserves the ids Access gave, so after a load the old entries do not
 * merely lose their names -- some of them silently acquire new ones, and the
 * page then shows a lockout or a password change against a real member who
 * had nothing to do with it.  That is the false attribution CLAUDE.md forbids
 * for `Modified_By`, arriving by a different road.
 *
 * Three things hold this together, and a second caller must keep all three:
 *
 *   - It is **refused outside the command line.**  A web route that could
 *     erase the record of what people did would be the first thing worth
 *     using a stolen administrator's login for -- the same reasoning as
 *     `ChangeLog::suspend()`.  Do not add a page that does this.
 *   - It **writes one entry of its own**, saying how many went and from
 *     before when, so the log explains its own earliest date instead of
 *     merely starting there.  That entry is written after the delete, so it
 *     survives it.
 *   - It **reports before it removes anything.**  Without `--go` it only
 *     counts, because "older than the register" is a judgement about a
 *     cutoff, and the cutoff is worth reading before it is acted on.
 *
 * The default cutoff is when the oldest member record was created, which is
 * when the register was loaded.  It is derived rather than written down so
 * that this cannot be run with last year's date still in the command.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require_once dirname(__DIR__) . '/include/bootstrap.php';

// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------
$go     = false;
$before = null;
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--go') {
        $go = true;
    } elseif (preg_match('/^--before=(.+)$/', $a, $m)) {
        $before = $m[1];
    } else {
        exit("Unknown argument: {$a}\nTry --before=YYYY-MM-DD, --go\n");
    }
}

// ---------------------------------------------------------------------------
// The cutoff
// ---------------------------------------------------------------------------
$loaded = Database::fetchColumn(
    'SELECT MIN(`Creation_Date`) FROM `' . MEMBER_TABLE . '`');

if ($before === null) {
    if ($loaded === null) {
        exit("There are no members, so there is no register to date the log against.\n"
           . "Give a cutoff explicitly: --before=YYYY-MM-DD\n");
    }
    $cutoff = (string) $loaded;
    $why    = 'when the oldest member record was created';
} else {
    $stamp = strtotime($before);
    if ($stamp === false) {
        exit("Not a date I can read: {$before}\n");
    }
    // A bare date means midnight, which is what somebody typing one means.
    $cutoff = date(strlen(trim($before)) <= 10 ? 'Y-m-d 00:00:00' : 'Y-m-d H:i:s', $stamp);
    $why    = 'given on the command line';

    // A cutoff in the future means the whole log, which is never what was
    // meant and is what a mistyped year does.  `strtotime` is generous --
    // "tuesday" is a date to it, and the next one -- so this catches a typo
    // as well as a slip of the finger on the year.
    if ($stamp > time()) {
        exit("That cutoff is in the future ({$cutoff}), which would remove the whole log.\n");
    }
}

// ---------------------------------------------------------------------------
// What is there
// ---------------------------------------------------------------------------
$total = (int) Database::count(AUDIT_TABLE);
$doomed = (int) Database::fetchColumn(
    'SELECT COUNT(*) FROM `' . AUDIT_TABLE . '` WHERE `Audit_Date` < ?', [$cutoff]);

// Of those, the two kinds that matter: ones with nobody left to name, and
// ones whose id now belongs to somebody else.  The second is the reason this
// script exists, so it is counted and listed rather than summarised.
$orphaned = (int) Database::fetchColumn(
    'SELECT COUNT(*)
       FROM `' . AUDIT_TABLE . '` a
       LEFT JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = a.`Member_ID`
      WHERE a.`Audit_Date` < ? AND a.`Member_ID` IS NOT NULL
        AND m.`Member_ID` IS NULL', [$cutoff]);

$reused = Database::fetchAll(
    'SELECT a.`Member_ID`, COUNT(*) AS `n`,
            TRIM(CONCAT(COALESCE(m.`Given_Name`, \'\'), \' \',
                        COALESCE(m.`Family_Name`, \'\'))) AS `Name`,
            m.`Organisation` AS `Org`
       FROM `' . AUDIT_TABLE . '` a
       JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = a.`Member_ID`
      WHERE a.`Audit_Date` < ?
      GROUP BY a.`Member_ID`, `Name`, `Org`
      ORDER BY `n` DESC, a.`Member_ID`', [$cutoff]);

printf("Event log: %d entries, %s to %s.\n",
       $total,
       (string) Database::fetchColumn('SELECT MIN(`Audit_Date`) FROM `' . AUDIT_TABLE . '`'),
       (string) Database::fetchColumn('SELECT MAX(`Audit_Date`) FROM `' . AUDIT_TABLE . '`'));
printf("Cutoff:    %s (%s).\n", $cutoff, $why);
printf("Older:     %d entries, of which %d name a member who is gone.\n", $doomed, $orphaned);

if ($reused !== []) {
    echo "\nEntries older than the register that still name a member:\n";
    foreach ($reused as $r) {
        printf("  member %-5s %3d %-8s now reads as: %s\n",
               $r['Member_ID'], $r['n'], $r['n'] == 1 ? 'entry' : 'entries',
               trim((string) $r['Name']) ?: (string) $r['Org'] ?: '(no name)');
    }
    echo "  -- read this list before --go.  Some of these ids the import happened\n"
       . "     to keep, so the name is right and a true entry is about to go; the\n"
       . "     rest were handed to a different person, which is the whole point.\n"
       . "     Nothing here can tell the two apart -- the import reset the dates\n"
       . "     it would take -- so it is a judgement, which is why it is printed.\n";
}

if ($doomed === 0) {
    echo "\nNothing to remove.\n";
    exit(0);
}

if (!$go) {
    printf("\nNothing removed.  Add --go to remove those %d entries.\n", $doomed);
    exit(0);
}

// ---------------------------------------------------------------------------
// Remove them, then say so in the log itself
// ---------------------------------------------------------------------------
// Not Database::delete(): that reads every row first for the change history,
// and the event log is not a watched table, so the read would be for nothing.
Database::execute(
    'DELETE FROM `' . AUDIT_TABLE . '` WHERE `Audit_Date` < ?', [$cutoff]);

$left = (int) Database::count(AUDIT_TABLE);

Auth::audit('activity_log_trimmed',
            sprintf('%d entries from before %s removed from %s at the command line',
                    $doomed, substr($cutoff, 0, 16), AUDIT_TABLE));

printf("\nRemoved %d entries from before %s; %d remain, and one entry now says so.\n",
       $doomed, $cutoff, $left);
