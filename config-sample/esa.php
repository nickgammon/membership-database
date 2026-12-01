<?php
/**
 * SAMPLE configuration.  Copy this OUTSIDE the web root and edit it.
 *
 * On cPanel hosting the right place is the account's home directory, which is
 * above public_html, for example:
 *
 *     /home/ephemer/config/esa.php
 *     /home/ephemer/config/esa_passwords.php
 *
 * Then create include/local-paths.php in the application with:
 *
 *     <?php define('CONFIG_DIR', '/home/ephemer/config');
 *
 * Everything society-specific is in this file.  The code contains no reference
 * to any particular society, so the same application serves another one by
 * copying this file and changing the values.
 */
return [

    // ---- Identity of the society this instance serves -------------------
    'society' => [
        'name'       => 'Example Historical Society',
        'short_name' => 'ESA',
        'email'      => 'membership@examplesociety.org.au',
        'web_site'   => 'https://examplesociety.org.au/',
        'webmaster'  => 'webmaster@example.com',   // where error reports go
    ],

    // ---- Database ------------------------------------------------------
    // cPanel prefixes both names with the account name, so these usually look
    // like 'ephemer_esa' and 'ephemer_esaapp'.
    'db' => [
        'host'    => 'localhost',
        'name'    => 'esa',
        'user'    => 'esa_app',
        'charset' => 'utf8mb4',
    ],

    // Prefix on every table name.  Lets two societies share one database on a
    // hosting plan that rations them.  Changing it means re-running
    // bin/install_schema.php; it does not rename existing tables.
    'table_prefix' => 'esa_',

    // ---- Behaviour -----------------------------------------------------
    'timezone' => 'Australia/Melbourne',
    'debug'    => false,         // true only while developing: it shows stack traces

    'cookie_name'  => 'esa_login',
    'cookie_path'  => null,      // null = derive from the installed path
    'session_days' => 60,        // how long a remembered browser stays logged in

    'max_failed_logins' => 5,    // then lock the account for...
    'lockout_minutes'   => 15,

    'page_size' => 50,           // members per page in the list

    // Set true only if the site really is behind a reverse proxy, otherwise a
    // visitor could forge their own address in the audit trail.
    'trust_proxy' => false,
];
