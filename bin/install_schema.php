<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Create or update the database tables.
 *
 *     php bin/install_schema.php
 *
 * Applies every schema/*.sql file in name order, substituting the configured
 * table prefix for {PREFIX}.  Running it twice is harmless and is the normal
 * way to add new tables to an existing installation: CREATE TABLE IF NOT
 * EXISTS and INSERT IGNORE are idempotent in themselves, the "already there"
 * errors from a repeated ALTER are swallowed below, and the few UPDATEs in
 * schema files are written so that applying them again changes nothing.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require_once dirname(__DIR__) . '/include/bootstrap.php';

$dir = dirname(__DIR__) . '/schema';
$files = glob($dir . '/*.sql');
sort($files);

if (!$files) {
    exit("No .sql files found in {$dir}\n");
}

$prefix = config('table_prefix', 'esa_');
echo 'Database: ', config('db.name'), '  prefix: ', $prefix === '' ? '(none)' : $prefix, "\n\n";

foreach ($files as $file) {
    echo basename($file), "\n";

    $sql = file_get_contents($file);
    $sql = str_replace('{PREFIX}', $prefix, $sql);

    // Drop full-line comments so they cannot confuse the split below.
    $sql = preg_replace('/^\s*--.*$/m', '', $sql);

    foreach (explode(';', $sql) as $statement) {
        $statement = trim($statement);
        if ($statement === '') {
            continue;
        }

        // Name the object being touched, for a readable transcript.
        $what = preg_match('/^(CREATE TABLE(?: IF NOT EXISTS)?|INSERT(?: IGNORE)?(?: INTO)?|ALTER TABLE)\s+`?([A-Za-z0-9_]+)`?/i',
                           $statement, $m)
            ? strtolower($m[1]) . ' ' . $m[2]
              . (preg_match('/\b(?:ADD (?:COLUMN|KEY|CONSTRAINT))\s+`?([A-Za-z0-9_]+)`?/i', $statement, $c)
                 ? ' add ' . $c[1] : '')
            : substr(preg_replace('/\s+/', ' ', $statement), 0, 60);

        // MySQL has no ADD COLUMN IF NOT EXISTS, so re-running a file that
        // adds a column would fail where every CREATE TABLE and INSERT in the
        // same file is happily idempotent.  Rather than lose the "safe to
        // re-run" contract — which is how later schema files get applied —
        // swallow exactly the errors that mean "that is already there", and
        // say so, so the transcript still accounts for every statement.
        $alreadyThere = [
            1060 => 'column already there',
            1061 => 'key already there',
            1826 => 'foreign key already there',
            1091 => 'nothing to drop',
        ];

        try {
            $affected = Database::execute($statement);
        } catch (PDOException $e) {
            $code   = (int) ($e->errorInfo[1] ?? 0);
            $reason = $alreadyThere[$code] ?? null;

            // Re-adding a foreign key does not come back as a tidy "duplicate
            // constraint name".  MariaDB reports the generic 1005 "can't
            // create table" with errno 121 buried in the message, so match on
            // both rather than trusting 1005 alone, which would also swallow
            // genuine failures.
            if ($reason === null && $code === 1005 && str_contains($e->getMessage(), 'errno: 121')) {
                $reason = 'foreign key already there';
            }

            if ($reason === null) {
                throw $e;
            }
            echo '  ', $what, '  (', $reason, ")\n";
            continue;
        }

        echo '  ', $what;
        if (stripos($what, 'insert') === 0) {
            echo '  (', $affected, ' row', $affected === 1 ? '' : 's', ' added)';
        }
        echo "\n";
    }
    echo "\n";
}

// Report what we ended up with.
echo "Tables now present:\n";
foreach ([MEMBER_TABLE, CONTACT_TYPE_TABLE, CONTACT_TABLE, GROUP_TABLE,
          MEMBER_GROUP_TABLE, SESSION_TABLE, AUDIT_TABLE, LABEL_TABLE,
          CATEGORY_TABLE, INTEREST_TABLE, MEMBER_INTEREST_TABLE,
          SKILL_TABLE, MEMBER_SKILL_TABLE, PAYMENT_TABLE] as $table) {
    printf("  %-24s %6d rows\n", $table, Database::count($table));
}
echo "\nDone.\n";
