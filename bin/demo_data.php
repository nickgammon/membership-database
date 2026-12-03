<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Put a handful of invented members in the database, so the pages can be
 * demonstrated before any real data exists.
 *
 *     php bin/demo_data.php [--force]
 *
 * Refuses to run if there are already more than a few members, so it cannot be
 * let loose on the real register by accident.  Everybody it adds is obviously
 * fictional.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require_once dirname(__DIR__) . '/include/bootstrap.php';

$force = in_array('--force', array_slice($argv, 1), true);
$existing = Database::count(MEMBER_TABLE);

if ($existing > 5 && !$force) {
    exit("There are already {$existing} members. Refusing to add demonstration data.\n"
       . "Use --force if that is really what you want.\n");
}

// Look up the reference data by name, so this does not depend on id numbers.
$types  = Database::fetchPairs('SELECT `Description`, `Contact_Type_ID` FROM `' . CONTACT_TYPE_TABLE . '`');
$groups = Database::fetchPairs('SELECT `Name`, `Group_ID` FROM `' . GROUP_TABLE . '`');

$people = [
    ['Marjorie', 'Haldane',  null,                              '2009-07-01', null,
     ['Email address' => 'marjorie.haldane@example.com', 'Mobile phone' => '0412 345 678',
      'Postal address' => "14 Rathdowne Street\nCarlton VIC 3053"],
     ['Administrator', 'Secretary']],

    ['Keith',    'Mortlake', null,                              '1994-03-12', null,
     ['Salutation' => 'Dr',
      'Email address' => 'kmortlake@example.com', 'Home phone' => '03 9876 5432',
      'Postal address' => "PO Box 221\nCanterbury VIC 3126",
      'Web URL' => 'https://example.com/mortlake-ephemera'],
     ['Administrator', 'Treasurer']],

    ['Annetta',  'Beaumaris', null,                             '2018-11-02', null,
     ['Salutation' => 'Professor',
      'Email address' => 'annetta.b@example.com', 'Mobile phone' => '0499 111 222',
      'Street address' => "7/92 Glenferrie Road\nHawthorn VIC 3122"],
     ['Newsletter contributor', 'Volunteer']],

    ['Douglas',  'Finnerty', null,                              '2003-06-30', '2024-06-30',
     ['Email address' => 'dfinnerty@example.com',
      'Postal address' => "3 Barkly Avenue\nArmadale VIC 3143"],
     []],

    [null,       null,       'State Library Ephemera Collection', '1987-09-01', null,
     ['Email address' => 'ephemera@example.edu.au', 'Home phone' => '03 8000 1000',
      'Postal address' => "328 Swanston Street\nMelbourne VIC 3000",
      'Web URL' => 'https://example.edu.au/ephemera'],
     []],

    ['Pearl',    'Wonthaggi', null,                             '2021-02-14', null,
     ['Email address' => 'pearl.w@example.com', 'Mobile phone' => '0400 987 654',
      'Facebook handle' => 'pearl.collects.paper'],
     ['Volunteer']],

    ['Hubert',   'Narracan',  null,                             '1999-08-20', null,
     ['Home phone' => '03 5555 1234',
      'Postal address' => "Lot 9 Thorpdale Road\nTrafalgar VIC 3824"],
     ['Newsletter contributor']],
];

$added = 0;

Database::transaction(function () use ($people, $types, $groups, &$added) {
    foreach ($people as [$given, $family, $org, $joined, $left, $contacts, $inGroups]) {

        // Do not duplicate somebody who is already there.
        $already = $org !== null
            ? Database::exists(MEMBER_TABLE, '`Organisation` = ?', [$org])
            : Database::exists(MEMBER_TABLE, '`Given_Name` = ? AND `Family_Name` = ?',
                               [$given, $family]);
        if ($already) {
            continue;
        }

        $memberId = Database::insert(MEMBER_TABLE, [
            'Given_Name'    => $given ?? '',
            'Family_Name'   => $family ?? '',
            'Organisation'  => $org,
            'Date_Joined'   => $joined,
            'Date_Left'     => $left,
            'Creation_Date' => nowSql(),
            'Created_IP'    => 'cli',
        ]);
        $added++;

        // The first of each kind is the preferred one.
        $preferredKinds = [];
        foreach ($contacts as $typeName => $value) {
            if (!isset($types[$typeName])) {
                continue;
            }
            $kind = Database::fetchColumn(
                'SELECT `Kind` FROM `' . CONTACT_TYPE_TABLE . '` WHERE `Contact_Type_ID` = ?',
                [$types[$typeName]]
            );
            $preferred = isset($preferredKinds[$kind]) ? 0 : 1;
            $preferredKinds[$kind] = true;

            Database::insert(CONTACT_TABLE, [
                'Member_ID'       => $memberId,
                'Contact_Type_ID' => $types[$typeName],
                'Contact'         => $value,
                'Preferred'       => $preferred,
                'Creation_Date'   => nowSql(),
                'Created_IP'      => 'cli',
            ]);
        }

        foreach ($inGroups as $groupName) {
            if (!isset($groups[$groupName])) {
                continue;
            }
            Database::insertIgnore(MEMBER_GROUP_TABLE, [
                'Member_ID'     => $memberId,
                'Group_ID'      => $groups[$groupName],
                'Creation_Date' => nowSql(),
                'Created_IP'    => 'cli',
            ]);
        }

        printf("  %-40s %s\n",
               trim(($given ?? '') . ' ' . ($family ?? '')) ?: $org,
               $left ? '(left ' . $left . ')' : '');
    }
});

echo "\nAdded {$added} demonstration member", $added === 1 ? '' : 's', ".\n";
echo "None of them has a login. Use bin/make_admin.php to create one.\n";
