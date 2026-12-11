<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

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

    // Wrong guesses from one address, whatever usernames they were aimed at,
    // before that address is refused for the same lockout_minutes.  It catches
    // the spray the per-account counter cannot see: one likely password tried
    // against every username touches a different counter each time.  Keep it
    // well above max_failed_logins -- a whole committee can share one office
    // or mobile-network address, and locking the room out would be worse than
    // the attack.  0 switches it off.
    'max_failed_logins_address' => 20,

    'page_size' => 50,           // members per page in the list

    // ---- Backups -------------------------------------------------------
    // bin/backup.php writes a dated dump and deletes the old ones.  Both
    // keys have working defaults, so uncomment only to change them.  The
    // directory MUST be above the web root: it holds every member's details
    // and every password hash.  The default is a `backups` directory beside
    // the configuration one, which is above the web root by definition.
    // 'backup' => [
    //     'dir'  => '/home/<account>/backups',
    //     'keep' => 60,        // dumps to keep; one is written per day
    // ],

    // Email lists are shown in batches of this many addresses, because mail
    // providers cap how many recipients you may send to in an hour. Gmail and
    // most cPanel hosts sit somewhere between 100 and 500 a day; 90 at a time
    // is a safe default. Lower it if mail starts being deferred.
    'email_batch_size' => 90,

    // The day the membership year ends, as MM-DD. Used only to suggest a
    // period when recording a payment; nothing is calculated from it
    // automatically.
    'membership_year_end' => '06-30',

    // Set true only if the site really is behind a reverse proxy, otherwise a
    // visitor could forge their own address in the audit trail.
    'trust_proxy' => false,
];
