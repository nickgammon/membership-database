<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Create the first administrator, or reset an administrator's password.
 *
 *     php bin/make_admin.php <given name> <family name> <username> [email]
 *     php bin/make_admin.php --member=12 <username>
 *
 * There has to be a way in before anybody can log in, and this is it.  It runs
 * from the command line only, so it is not a back door on the live site.
 *
 * If the username already exists, the password is reset and the member is put
 * back in the Administrator group.  With --member it attaches a login to a
 * member who is already in the database rather than creating a new one.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require_once dirname(__DIR__) . '/include/bootstrap.php';

// ---- Arguments ----------------------------------------------------------
$memberId = null;
$words    = [];

foreach (array_slice($argv, 1) as $arg) {
    if (preg_match('/^--member=(\d+)$/', $arg, $m)) {
        $memberId = (int) $m[1];
    } elseif (str_starts_with($arg, '--')) {
        exit("Unknown option: {$arg}\n");
    } else {
        $words[] = $arg;
    }
}

if ($memberId !== null) {
    if (count($words) !== 1) {
        exit("Usage: php bin/make_admin.php --member=<id> <username>\n");
    }
    [$username] = $words;
    $given = $family = $email = null;
} else {
    if (count($words) < 3 || count($words) > 4) {
        exit("Usage: php bin/make_admin.php <given name> <family name> <username> [email]\n"
           . "   or: php bin/make_admin.php --member=<id> <username>\n");
    }
    [$given, $family, $username] = $words;
    $email = $words[3] ?? null;
}

if (!preg_match('/^[A-Za-z0-9._-]{3,60}$/', $username)) {
    exit("A username must be 3 to 60 characters, letters, digits, dot, dash or underscore.\n");
}


// ---- The group that grants access --------------------------------------
//
// This script exists to create an administrator, so it wants a group that
// grants administration and not merely a way in: dropping somebody into a
// view-only group would leave them unable to set anybody else up, which is the
// one thing they are here to do.
$group = Database::fetchOne(
    'SELECT * FROM `' . GROUP_TABLE . '`
      WHERE `Grants_Login` = 1 AND `Grants_Administration` = 1
      ORDER BY `Sort_Order` LIMIT 1'
);
if (!$group) {
    exit("No group grants both login and administration. Run bin/install_schema.php first.\n");
}


// ---- Find or create the member -----------------------------------------
$existingByName = Database::fetchOne(
    'SELECT * FROM `' . MEMBER_TABLE . '` WHERE `Username` = ?', [$username]
);

if ($memberId !== null) {
    $member = Database::fetchOne(
        'SELECT * FROM `' . MEMBER_TABLE . '` WHERE `Member_ID` = ?', [$memberId]
    );
    if (!$member) {
        exit("There is no member {$memberId}.\n");
    }
    if ($existingByName && (int) $existingByName['Member_ID'] !== $memberId) {
        exit("The username '{$username}' already belongs to member "
           . $existingByName['Member_ID'] . ".\n");
    }
    echo 'Attaching login to existing member ', $memberId, ': ',
         trim($member['Given_Name'] . ' ' . $member['Family_Name']), "\n";

} elseif ($existingByName) {
    $member   = $existingByName;
    $memberId = (int) $member['Member_ID'];
    echo 'Username already exists — resetting the password for member ', $memberId, ': ',
         trim($member['Given_Name'] . ' ' . $member['Family_Name']), "\n";

} else {
    $memberId = Database::insert(MEMBER_TABLE, [
        'Given_Name'    => $given,
        'Family_Name'   => $family,
        'Date_Joined'   => date('Y-m-d'),
        'Creation_Date' => nowSql(),
        'Created_IP'    => 'cli',
    ]);
    echo 'Created member ', $memberId, ': ', trim($given . ' ' . $family), "\n";

    if ($email !== null && $email !== '') {
        $typeId = Database::fetchColumn(
            'SELECT `Contact_Type_ID` FROM `' . CONTACT_TYPE_TABLE . '`
              WHERE `Kind` = ? ORDER BY `Sort_Order` LIMIT 1', ['email']
        );
        if ($typeId) {
            Database::insert(CONTACT_TABLE, [
                'Member_ID'       => $memberId,
                'Contact_Type_ID' => $typeId,
                'Contact'         => $email,
                'Preferred'       => 1,
                'Creation_Date'   => nowSql(),
                'Created_IP'      => 'cli',
            ]);
            echo '  recorded email address ', $email, "\n";
        }
    }
}


// ---- Password ----------------------------------------------------------
$password = promptPassword('Password (at least 10 characters): ');
$again    = promptPassword('Again: ');

if ($password !== $again) {
    exit("Those did not match. Nothing changed.\n");
}
$problem = Auth::passwordProblem($password);
if ($problem !== null) {
    exit($problem . " Nothing changed.\n");
}


// ---- Apply --------------------------------------------------------------
Database::transaction(function () use ($memberId, $username, $password, $group) {
    Database::update(MEMBER_TABLE, [
        'Username'          => $username,
        'Password_Hash'     => Auth::hash($password),
        'Blocked'           => 0,
        'Failed_Logins'     => 0,
        'Date_Left'         => null,
        'Modification_Date' => nowSql(),
        // Explicitly nobody: this runs from a shell with no logged-in
        // member.  Leaving the previous Modified_By in place would pair a
        // fresh timestamp with a stale name, and the record would claim
        // somebody made a change they had nothing to do with.
        'Modified_By'       => null,
        'Modified_IP'       => 'cli',
    ], '`Member_ID` = ?', [$memberId]);

    // Ignored if already there, so re-running does not fail on the composite
    // primary key -- and does not log a change that did not happen either.
    Database::insertIgnore(MEMBER_GROUP_TABLE, [
        'Member_ID'     => $memberId,
        'Group_ID'      => $group['Group_ID'],
        'Creation_Date' => nowSql(),
        'Created_IP'    => 'cli',
    ]);
});

Auth::revokeAll($memberId);
Auth::audit('admin_created', "Login '{$username}' set from the command line", $memberId, $username);

echo "\nDone. Member ", $memberId, " can now log in as '", $username, "' and is in the ",
     $group['Name'], " group.\n";


/**
 * Ask for a password without echoing it, when the terminal allows that.
 */
function promptPassword(string $prompt): string
{
    echo $prompt;

    $silent = false;
    if (function_exists('exec') && stripos(PHP_OS_FAMILY, 'win') === false) {
        exec('stty -echo 2>/dev/null', $out, $status);
        $silent = ($status === 0);
    }

    $line = fgets(STDIN);

    if ($silent) {
        exec('stty echo 2>/dev/null');
        echo "\n";
    }

    // Tidied the same way the web pages tidy it, so a password set here can
    // be typed into the login form and vice versa.
    return $line === false ? '' : Auth::tidyPassword(rtrim($line, "\r\n"));
}
