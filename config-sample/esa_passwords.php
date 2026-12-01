<?php
/**
 * SAMPLE secrets file.  Copy this outside the web root, next to esa.php, and
 * put the real database password in it.  Never commit the real one.
 *
 * Merged over esa.php with array_replace_recursive(), so the shape here must
 * mirror the shape there: nesting under 'db' lands the value on
 * $config['db']['password'].
 */
return [
    'db' => [
        'password' => 'put-the-real-database-password-here',
    ],
];
