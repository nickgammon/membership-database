<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Hand an administrator a copy of the nightly database dump.
 *
 * The point is custody rather than use: a committee member who holds a recent
 * dump means the society's register does not depend on one volunteer's
 * goodwill or one hosting company staying in business.  Nobody needs to
 * install an FTP client, and no second password has to be issued -- which was
 * the alternative, and browsers dropped ftp:// years ago anyway.
 *
 * Four things here are deliberate:
 *
 *  1. It is ADMINISTRATION, not editing or viewing.  A dump is every member's
 *     name, address and telephone number plus the password hashes, so handing
 *     one over is the same kind of act as setting somebody's password -- see
 *     "Who may do what" in CLAUDE.md.
 *
 *  2. The servable set is built from the filesystem, not from the request.
 *     See the download branch below.
 *
 *  3. It can only list and download.  Making and deleting dumps belongs to
 *     cron and bin/backup.php; a web page that could delete them would be a
 *     way to destroy the backups with a stolen login.
 *
 *  4. It says how old the newest dump is, and complains when that is more
 *     than STALE_DAYS.  The cron line's one line of output is the heartbeat,
 *     but it goes to one person's mailbox; this puts the same fact where any
 *     administrator will see it.  A backup nobody checks is a backup nobody
 *     has.
 */
require_once __DIR__ . '/include/bootstrap.php';

// This single line is the whole of the "check at the last moment" question.
// Powers are re-read from the member's groups on every request and never
// cached in the session, so it answers what this person may do *now* -- in
// the same request that streams the bytes, before any of them are sent.
// Dropping somebody from the Administrator group stops them downloading on
// their very next click.
Auth::requireCan('admin');

/**
 * What a finished dump is called.  Used twice, and that is the point: it
 * builds the list and it validates the request, so the two cannot disagree.
 *
 * It also excludes `esa-2026-12-11.sql.gz.part`, the temporary name
 * bin/backup.php writes under before renaming.  Offering one of those would
 * hand somebody a truncated dump that looks exactly like a good one.
 */
const DUMP_NAME = '/^esa-\d{4}-\d{2}-\d{2}\.sql(\.gz)?$/';

const STALE_DAYS = 2;       // the same threshold bin/pull_backup.sh warns at

$dir  = rtrim((string) config('backup.dir', dirname(CONFIG_DIR) . '/backups'), '/');
$keep = max(1, (int) config('backup.keep', 60));

/**
 * The finished dumps, newest first.  The names are dated, so a sort is age order.
 *
 * Readable and unreadable are returned apart, because the difference matters a
 * great deal to whoever is reading this page.  bin/backup.php writes dumps
 * 0600 into a 0700 directory, which is exactly right where PHP runs as the
 * account that owns them -- cPanel, and so the live installation.  Where the
 * web server is a different user, as on a Debian box running Apache as
 * www-data, the page can see nothing at all; and reporting that as "no backups
 * yet" would be a lie about the one thing this page exists to tell the truth
 * about.  So the two cases are distinguished and said out loud.
 */
function dumps(string $dir): array
{
    $readable = $blocked = [];
    foreach (glob($dir . '/esa-*.sql*') ?: [] as $path) {
        if (!preg_match(DUMP_NAME, basename($path))) {
            continue;
        }
        if (is_readable($path)) {
            $readable[] = $path;
        } else {
            $blocked[] = $path;
        }
    }
    rsort($readable);
    rsort($blocked);
    return ['readable' => $readable, 'blocked' => $blocked];
}


/** Who this script is running as, for a permissions message.  Not always knowable. */
function webUser(): string
{
    if (function_exists('posix_geteuid') && function_exists('posix_getpwuid')) {
        $who = posix_getpwuid(posix_geteuid());
        if (is_array($who) && isset($who['name'])) {
            return (string) $who['name'];
        }
    }
    return 'the web server';
}

/** The date a dump is OF, which is in its name, rather than when it was written. */
function dumpDate(string $name): string
{
    return substr($name, 4, 10);
}

/** Whole days between two dates, so "today" means today's date and not "within 24 hours". */
function daysOld(string $date): int
{
    return (int) round(((int) strtotime('today') - (int) strtotime($date)) / 86400);
}

function ageWords(int $days): string
{
    if ($days <= 0) {
        return 'made today';
    }
    return $days === 1 ? 'made yesterday' : "made {$days} days ago";
}

function sizeWords(string $path): string
{
    return number_format((int) filesize($path) / 1024, 1) . 'K';
}

$found   = dumps($dir);
$files   = $found['readable'];
$blocked = $found['blocked'];

// Told apart so the page can say which of three quite different things is
// true: there is no backup directory, or there is one it cannot read, or there
// is one and nothing has been written to it yet.
$cannotRead = $blocked !== [] || (is_dir($dir) && !is_readable($dir));

// ---------------------------------------------------------------------------
// Downloading one
// ---------------------------------------------------------------------------

$want = getStr('file');

if ($want !== '') {
    $name = basename($want);            // nothing from the request reaches a path
    $path = $dir . '/' . $name;

    // Three tests, and the middle one is the one that matters: the file has to
    // be one this directory actually offers.  So the set that can be served is
    // exactly the set of finished dumps, derived from the filesystem -- no
    // pattern loosened here later can reach the configuration files, which sit
    // in the next directory along and hold the database password.
    if (!preg_match(DUMP_NAME, $name)
        || !in_array($path, $files, true)
        || !is_readable($path)) {
        http_response_code(404);
        Page::top('No such backup', '');
        echo "<h1>No such backup</h1>\n";
        Page::notice('There is no backup by that name. It may have been rotated away.', 'error');
        echo '<p><a href="backups.php">Back to the backups</a></p>' . "\n";
        Page::bottom();
        exit;
    }

    // Recorded before the file moves, not after: if the transfer breaks half
    // way the log still says somebody took a copy, which is the safe direction
    // to be wrong in.  This is the one question the audit trail has to be able
    // to answer here -- who holds a copy of the whole register.
    Auth::audit('backup_downloaded', $name . ', ' . sizeWords($path));

    // bootstrap.php holds the page in an output buffer so the error handler can
    // discard a half-written one.  Every level has to go before a byte of the
    // file is sent, or the dump arrives with HTML stuck on the front and will
    // not restore.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    // The file is already gzipped.  Compressing the response as well would
    // make Content-Length a lie and hand the browser something it cannot open.
    @ini_set('zlib.output_compression', '0');

    // The name passed DUMP_NAME, so it holds no quote, space or newline to
    // break out of the header with.  Validating first is what makes this safe.
    header('Content-Type: ' . (str_ends_with($name, '.gz') ? 'application/gzip' : 'application/sql'));
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . (string) filesize($path));
    header('Cache-Control: no-store, private');     // never in a shared cache

    readfile($path);
    exit;
}

// ---------------------------------------------------------------------------
// The list
// ---------------------------------------------------------------------------

$latest    = $files[0] ?? null;
$latestAge = $latest === null ? null : daysOld(dumpDate(basename($latest)));

Page::top('Backups', '');
?>
<h1>Backups</h1>
<p class="count">
  A copy of the whole register is made every night and the most recent
  <?= $keep ?> are kept. You can take one away from here.
</p>

<?php if ($latestAge !== null && $latestAge > STALE_DAYS): ?>
  <?php Page::notice(sprintf(
      'The newest backup was %s. One is supposed to be made every night, so '
      . 'something has stopped working — tell whoever looks after the website.',
      ageWords($latestAge)), 'warn'); ?>
<?php endif; ?>

<?php if ($latest === null && $cannotRead): ?>

<section class="panel">
  <h2>The backups cannot be read from here</h2>
  <p class="hint">
    <?php if ($blocked !== []): ?>
      There <?= count($blocked) === 1 ? 'is' : 'are' ?> <?= count($blocked) ?>
      backup<?= count($blocked) === 1 ? '' : 's' ?> in
      <code><?= he($dir) ?></code>, but this page is not allowed to open
      <?= count($blocked) === 1 ? 'it' : 'them' ?>.
    <?php else: ?>
      <code><?= he($dir) ?></code> exists, but this page is not allowed to look
      inside it.
    <?php endif; ?>
    That is a permissions setting, not a missing backup — <strong>the backups
    themselves are fine</strong>.
  </p>
  <p class="hint">
    This happens where the web server runs as a different user from the one that
    writes the dumps. The directory and the files in it need to be readable by
    <code><?= he(webUser()) ?></code>. Whoever installed this can fix it; there
    is nothing to do on this page.
  </p>
</section>

<?php elseif ($latest === null): ?>

<section class="panel">
  <h2>There are no backups yet</h2>
  <p class="hint">
    <code><?= he($dir) ?></code>
    <?= is_dir($dir) ? 'is empty' : 'does not exist' ?>. Either the nightly job
    has not run yet, or it is not set up on this installation. Whoever looks
    after the website can check it.
  </p>
</section>

<?php else: ?>

<section class="panel">
  <h2>The latest backup</h2>
  <p>
    <a class="button" href="backups.php?file=<?= he(urlencode(basename($latest))) ?>">
      Download <?= he(basename($latest)) ?>
    </a>
  </p>
  <p class="hint">
    <?= he(ucfirst(ageWords($latestAge))) ?>, on
    <?= he(showDate(dumpDate(basename($latest)))) ?>. <?= he(sizeWords($latest)) ?>.
  </p>
</section>

<section class="panel">
  <h2>What this file is, and where to keep it</h2>
  <p class="hint">
    It holds <strong>every member's name, postal address, telephone number and
    email address</strong>, and it is not encrypted. Treat it the way you would
    treat the society's paper membership file — because that is what it is.
  </p>
  <p class="hint">
    <strong>A USB stick kept somewhere safe is a better home for it than your
    Downloads folder</strong>, where it will sit for years and be forgotten, and
    where it would go with the computer if the computer were ever sold, repaired
    or handed on. If you do leave it on the computer, delete it when you no
    longer want it.
  </p>
  <p class="hint">
    It is not a file to open or read. It is what somebody technical would use to
    rebuild this system from nothing if the website were lost — so holding a copy
    is the whole point of having one, and reading it is not. Keeping one means the
    register does not depend on any single person or company still being there.
  </p>
</section>

<?php if (count($files) > 1): ?>
<section class="panel">
  <h2>Earlier backups</h2>
  <p class="hint">
    Older copies matter when something was spoiled and not noticed for a while:
    by then every recent backup already holds the damage, and the one you want is
    from before it happened.
  </p>
  <table>
    <thead>
      <tr><th>Date</th><th>Age</th><th>Size</th><th></th></tr>
    </thead>
    <tbody>
    <?php foreach (array_slice($files, 1) as $path): ?>
      <?php $name = basename($path); $days = daysOld(dumpDate($name)); ?>
      <tr>
        <td><?= he(showDate(dumpDate($name))) ?></td>
        <td class="hint-inline"><?= he($days === 1 ? '1 day' : $days . ' days') ?></td>
        <td class="hint-inline"><?= he(sizeWords($path)) ?></td>
        <td><a href="backups.php?file=<?= he(urlencode($name)) ?>">Download</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</section>
<?php endif; ?>

<?php endif; ?>

<p><a href="setup.php">Back to Setup</a></p>
<?php
Page::bottom();
