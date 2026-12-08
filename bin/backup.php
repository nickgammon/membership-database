<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Write a dated dump of this register, and delete the old ones.
 *
 *     php bin/backup.php                  # into the configured directory
 *     php bin/backup.php --dir=/path --keep=30
 *     php bin/backup.php --plain          # do not compress
 *     php bin/backup.php --list           # what is there now
 *
 * Meant for a cron job.  On the society's hosting there is no shell, so this
 * is the only way a backup happens at all; INSTALL.md has the cPanel cron
 * line.  It prints one summary line and nothing else when all is well, so a
 * daily email from cron stays readable and silence means something broke.
 *
 * ---------------------------------------------------------------------------
 * Why PHP and not mysqldump
 * ---------------------------------------------------------------------------
 * Three reasons, and all three are about the live host rather than this one:
 *
 *   - `mysqldump` need not be installed, and nothing here may assume a binary
 *     exists on shared hosting -- the same rule that keeps the label printer
 *     off Inkscape.
 *   - A cron command naming the database password puts it on a command line
 *     that cPanel displays on screen and emails with every run.  This script
 *     reads the password from the configuration file, where it already is.
 *   - MariaDB's dump writes a `/*M!999999 ... sandbox mode *\/` line that
 *     MySQL and phpMyAdmin have both been seen to reject.  Writing the file
 *     here means it loads wherever it has to.
 *
 * The cost is that this handles tables and rows and nothing else -- no views,
 * triggers, routines or events.  This schema has none, by design (see the
 * change history in CLAUDE.md for why there are no triggers), so the dump is
 * complete.  Add any of those and this script quietly stops being a backup.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require_once dirname(__DIR__) . '/include/bootstrap.php';

// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------
$opt = ['dir' => null, 'keep' => null, 'plain' => false, 'list' => false];
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--plain') {
        $opt['plain'] = true;
    } elseif ($a === '--list') {
        $opt['list'] = true;
    } elseif (preg_match('/^--(dir|keep)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    } else {
        exit("Unknown argument: {$a}\nTry --dir=, --keep=, --plain, --list\n");
    }
}

// The default sits beside the configuration directory, which is above the web
// root wherever this is installed properly -- so a dump is never fetchable
// over HTTP even if somebody later points a document root at the wrong place.
$dir  = rtrim((string) ($opt['dir'] ?? config('backup.dir', dirname(CONFIG_DIR) . '/backups')), '/');
// 60 rather than a fortnight, and the reason is not disk: a dump is about
// 40K, so sixty of them are under 3MB.  It is how long somebody might take to
// notice.  A register quietly mangled and not spotted for three weeks is
// unrecoverable from a fortnight of dumps -- every one of them already holds
// the damage.  Depth is the cheap part of a backup; noticing is the slow part.
$keep = max(1, (int) ($opt['keep'] ?? config('backup.keep', 60)));

if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
    exit("Cannot create the backup directory {$dir}\n"
       . "Make it by hand, or pass --dir= somewhere writable above the web root.\n");
}
if (!is_writable($dir)) {
    exit("The backup directory is not writable: {$dir}\n");
}

/** The dumps already there, oldest first. */
function existing(string $dir): array
{
    $found = glob($dir . '/esa-*.sql*') ?: [];
    sort($found);                       // the names are dated, so this is age order
    return $found;
}

if ($opt['list']) {
    $found = existing($dir);
    printf("%s holds %d dump%s:\n", $dir, count($found), count($found) === 1 ? '' : 's');
    foreach ($found as $f) {
        printf("  %-40s %8s  %s\n", basename($f),
               number_format((int) filesize($f) / 1024, 1) . 'K',
               date('Y-m-d H:i', (int) filemtime($f)));
    }
    exit;
}

// ---------------------------------------------------------------------------
// Write it
// ---------------------------------------------------------------------------
$prefix = (string) config('table_prefix', 'esa_');

// From information_schema, not SHOW TABLES LIKE: the pattern of a SHOW cannot
// be a placeholder, and LIKE would treat the underscore in "esa_" as a
// wildcard matching anything.  LEFT() compares the prefix literally, and
// BASE TABLE skips views -- so the claim above that there is nothing here but
// tables and rows is enforced rather than asserted.
$tables = Database::fetchList(
    'SELECT `TABLE_NAME` FROM `information_schema`.`TABLES`
      WHERE `TABLE_SCHEMA` = DATABASE() AND `TABLE_TYPE` = \'BASE TABLE\'
        AND LEFT(`TABLE_NAME`, CHAR_LENGTH(?)) = ?',
    [$prefix, $prefix]);

if (!$tables) {
    exit("No tables with the prefix {$prefix} -- nothing to back up, which is itself worth knowing.\n");
}

// Only this society's tables, so two sharing one database do not dump each
// other's members.
sort($tables);

$gzip = !$opt['plain'] && function_exists('gzopen');
$name = sprintf('esa-%s.sql%s', date('Y-m-d'), $gzip ? '.gz' : '');
$path = $dir . '/' . $name;
$temp = $path . '.part';                 // so a failure never replaces yesterday's

$fh = $gzip ? gzopen($temp, 'wb9') : fopen($temp, 'wb');
if ($fh === false) {
    exit("Cannot write {$temp}\n");
}
$write = function (string $s) use ($fh, $gzip): void {
    if (($gzip ? gzwrite($fh, $s) : fwrite($fh, $s)) === false) {
        throw new RuntimeException('Writing the dump failed part way through');
    }
};

$pdo  = Database::pdo();
$rows = 0;

$write("-- " . config('society.name', 'Membership register') . " -- written by bin/backup.php\n"
     . '-- ' . date('r') . ", tables with the prefix {$prefix}\n"
     . "-- Load with:  mysql -u <user> -p <database> < this-file\n"
     . "-- or through phpMyAdmin's Import tab.  It DROPS each table first.\n\n"
     . "SET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n\n");

foreach ($tables as $table) {
    $create = Database::fetchOne('SHOW CREATE TABLE `' . $table . '`');
    $write("DROP TABLE IF EXISTS `{$table}`;\n" . array_values($create)[1] . ";\n\n");

    // In chunks, so a large table is never all in memory at once.  LIMIT and
    // OFFSET are interpolated as validated integers, never bound: placeholders
    // there are sent as strings and rejected.
    $offset = 0;
    $chunk  = 500;
    while (true) {
        $batch = Database::fetchAll(
            'SELECT * FROM `' . $table . '` LIMIT ' . $chunk . ' OFFSET ' . (int) $offset);
        if (!$batch) {
            break;
        }
        $columns = '`' . implode('`, `', array_keys($batch[0])) . '`';
        foreach ($batch as $row) {
            $values = [];
            foreach ($row as $v) {
                $values[] = $v === null ? 'NULL' : $pdo->quote((string) $v);
            }
            $write("INSERT INTO `{$table}` ({$columns}) VALUES (" . implode(', ', $values) . ");\n");
            $rows++;
        }
        $offset += $chunk;
        if (count($batch) < $chunk) {
            break;
        }
    }
    $write("\n");
}

$write("SET FOREIGN_KEY_CHECKS = 1;\n");
$gzip ? gzclose($fh) : fclose($fh);

if (!rename($temp, $path)) {
    @unlink($temp);
    exit("Cannot put the finished dump at {$path}\n");
}
chmod($path, 0600);

// ---------------------------------------------------------------------------
// Rotate
// ---------------------------------------------------------------------------
$found   = existing($dir);
$removed = 0;
foreach (array_slice($found, 0, max(0, count($found) - $keep)) as $old) {
    if (unlink($old)) {
        $removed++;
    }
}

// The directory, not just the file name: this line is read months later in a
// cron email by somebody who needs to know where to look.
printf("%s: %d tables, %d rows, %s%s. Keeping %d of %d.\n",
    $path, count($tables), $rows,
    number_format((int) filesize($path) / 1024, 1) . 'K',
    $gzip ? ' gzipped' : ' (not compressed: no zlib)',
    min($keep, count($found)), count($found) + $removed);
