<?php
/**
 * Create or update the database tables.
 *
 *     php bin/install_schema.php
 *
 * Applies every schema/*.sql file in name order, substituting the configured
 * table prefix for {PREFIX}.  Every statement is CREATE TABLE IF NOT EXISTS or
 * INSERT IGNORE, so running this twice is harmless and is the normal way to
 * add new tables to an existing installation.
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
        $what = preg_match('/^(CREATE TABLE(?: IF NOT EXISTS)?|INSERT(?: IGNORE)?(?: INTO)?)\s+`?([A-Za-z0-9_]+)`?/i',
                           $statement, $m)
            ? strtolower($m[1]) . ' ' . $m[2]
            : substr(preg_replace('/\s+/', ' ', $statement), 0, 60);

        $affected = Database::execute($statement);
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
          MEMBER_GROUP_TABLE, SESSION_TABLE, AUDIT_TABLE, LABEL_TABLE] as $table) {
    printf("  %-24s %6d rows\n", $table, Database::count($table));
}
echo "\nDone.\n";
