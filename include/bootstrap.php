<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Every page starts with:
 *
 *     require_once __DIR__ . '/include/bootstrap.php';
 *
 * In order this file: starts output buffering so the error handler can discard
 * a half-written page, loads the helpers and classes, reads the configuration
 * from outside the web root, registers the error handler, starts the PHP
 * session, connects to the database, names the tables, and restores the login.
 *
 * There is nothing society-specific here.  All of that is in the config file.
 */

ob_start();                 // lets ErrorHandler throw away partial output

require_once __DIR__ . '/utils.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/ChangeLog.php';
require_once __DIR__ . '/ErrorHandler.php';
require_once __DIR__ . '/Auth.php';
require_once __DIR__ . '/Page.php';
require_once __DIR__ . '/Contacts.php';
require_once __DIR__ . '/Membership.php';


// ---------------------------------------------------------------------------
// Configuration, from outside the web root so it can never be served as text.
//
// include/local-paths.php is optional and git-ignored: it exists only to point
// a particular machine at a different config directory.  On cPanel hosting
// that is the account's home directory, which is above public_html.
// ---------------------------------------------------------------------------
$localPaths = __DIR__ . '/local-paths.php';
if (file_exists($localPaths)) {
    require $localPaths;                      // may define CONFIG_DIR
}
if (!defined('CONFIG_DIR')) {
    define('CONFIG_DIR', '/var/www/config');
}

$_configFile    = CONFIG_DIR . '/esa.php';
$_passwordsFile = CONFIG_DIR . '/esa_passwords.php';

foreach ([$_configFile, $_passwordsFile] as $_f) {
    if (!is_readable($_f)) {
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        exit("Configuration file not readable: {$_f}\n\n"
           . "Copy the sample configuration into place and make it readable by the web server.\n");
    }
}

$config = require $_configFile;
$config = array_replace_recursive($config, require $_passwordsFile);
unset($_configFile, $_passwordsFile, $_f);


// Australian local time for every date() and strtotime() call.  Without this
// PHP works in UTC and an evening edit is stamped with tomorrow's date.
date_default_timezone_set($config['timezone'] ?? 'Australia/Melbourne');

ErrorHandler::register(
    (bool) ($config['debug'] ?? false),
    (string) ($config['society']['webmaster'] ?? '')
);


// ---------------------------------------------------------------------------
// PHP session — used only for the CSRF token and one-off flash messages.
// Staying logged in is the cookie in Auth, not this.
// ---------------------------------------------------------------------------
if (PHP_SAPI !== 'cli' && session_status() !== PHP_SESSION_ACTIVE) {
    // Secure and the application's own path, not php.ini's defaults.
    //
    // Without Secure the cookie is sent in clear on any http:// request to
    // this host -- an <img src="http://..."> is enough to cause one -- and
    // the redirect to HTTPS happens only AFTER that request has been made,
    // so forcing HTTPS does not by itself protect the cookie.  This session
    // carries the CSRF token and the flash messages rather than the login,
    // so it is defence in depth and not a hole; it is still wrong to leave.
    //
    // The path keeps it out of the neighbours' requests: installed in a
    // subdirectory of somebody else's site, "/" means this cookie travels
    // with every request to their pages too.
    session_set_cookie_params([
        'path'     => Auth::cookiePath(),
        'secure'   => Auth::secure(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}


// ---------------------------------------------------------------------------
// Database
// ---------------------------------------------------------------------------
Database::connect(
    sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        $config['db']['host'],
        $config['db']['name'],
        $config['db']['charset'] ?? 'utf8mb4'
    ),
    $config['db']['user'],
    $config['db']['password']
);


// ---------------------------------------------------------------------------
// Table names.
//
// Defined once here from the configured prefix, so that two societies can
// share one database on a hosting plan that rations them, and so that no SQL
// anywhere in the application hard-codes a table name.
// ---------------------------------------------------------------------------
$_prefix = $config['table_prefix'] ?? 'esa_';

define('MEMBER_TABLE',       $_prefix . 'member');
define('CONTACT_TABLE',      $_prefix . 'contact');
define('CONTACT_TYPE_TABLE', $_prefix . 'contact_type');
define('GROUP_TABLE',        $_prefix . 'group');
define('MEMBER_GROUP_TABLE', $_prefix . 'member_group');
define('SESSION_TABLE',      $_prefix . 'session');
define('AUDIT_TABLE',        $_prefix . 'audit');
define('LABEL_TABLE',        $_prefix . 'label');
define('CATEGORY_TABLE',        $_prefix . 'member_category');
define('INTEREST_TABLE',        $_prefix . 'interest');
define('MEMBER_INTEREST_TABLE', $_prefix . 'member_interest');
define('SKILL_TABLE',           $_prefix . 'skill');
define('MEMBER_SKILL_TABLE',    $_prefix . 'member_skill');
define('PAYMENT_TABLE',         $_prefix . 'payment');
define('CHANGE_TABLE',          $_prefix . 'db_audit');

unset($_prefix);


// Restore the login from the browser's cookie, if it has one.  Not in CLI scripts,
// which have no browser and no cookie.
if (PHP_SAPI !== 'cli') {
    Auth::init();
}
