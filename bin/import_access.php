<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Load the society's Access register into this database.
 *
 *     php bin/import_access.php --wipe
 *     php bin/import_access.php --wipe --csv=/var/www/import/csv \
 *                               --map=/var/www/import/interest_map.csv \
 *                               --admin=nick --admin-name="Nick Gammon"
 *
 * Reads the CSVs exported from Ephemera_BackEnd.accdb with mdb-export, and the
 * reviewed interest map from bin/map_interests.php.  `--wipe` is required and
 * destructive: it empties the members, groups, interests, skills and
 * categories first, so this is a replace rather than a merge.  It refuses to
 * run without it on a database that already holds members.
 *
 * Take a mysqldump first.  It does not take one for you, because on the live
 * host there may be no shell to take it from and a tool that silently does
 * nothing on the machine that matters is worse than one that never pretended.
 *
 * ---------------------------------------------------------------------------
 * What it decides, and what it refuses to decide
 * ---------------------------------------------------------------------------
 * The rule throughout: NORMALISE FORMATTING, NEVER INVENT A VALUE.  So the
 * shouted names are title-cased, because ALL CAPITALS is a typing convention
 * and nobody wants it on a label; but a join date of 2105-02-02 is imported
 * as it stands and reported, because only a person knows whether that was
 * 2005 or 2015.
 *
 * The one place that rule is bent is Date_Left, and it is bent knowingly.
 * Access records departure as `IsActive = 0` with no date anywhere.  This
 * model has no way to say "gone, date unknown": Date_Left IS NULL means
 * current, so leaving it null would put 57 former members back on the mailing
 * lists.  The least-bad date available is taken as a proxy and every one of
 * them is reported.
 *
 * Member ids are preserved from Access.  Their register has no separate member
 * number, so the id IS the member number as far as the committee is concerned,
 * and keeping it means the imported rows can still be checked against the
 * .accdb file.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require_once dirname(__DIR__) . '/include/bootstrap.php';
require_once dirname(__DIR__) . '/include/MemberTags.php';
require_once dirname(__DIR__) . '/include/Contacts.php';

// ---------------------------------------------------------------------------

/** Words that mark a name as an organisation rather than a person. */
const ORG_WORDS = ['SOCIETY', 'SOC', 'LIBRARY', 'LIBRARIES', 'ARCHIVE', 'ARCHIVES',
                   'CENTRE', 'CENTER', 'MUSEUM', 'UNIVERSITY', 'COLLECTION',
                   'COLLECTIONS', 'DEPOSIT', 'SERIALS', 'ACQUISITIONS',
                   'ASSOCIATION', 'INSTITUTE', 'GALLERY', 'COUNCIL', 'TRUST',
                   'HISTORICAL', 'COMPANY', 'PTY', 'LTD', 'INC', 'DEPT',
                   'DEPARTMENT', 'SCHOOL', 'COLLEGE', 'FOUNDATION', 'CLUB',
                   'GROUP', 'SERVICES', 'STUDIES'];

/** Left as typed when title-casing: initialisms and the like. */
const NAME_AS_IS = ['II', 'III', 'IV', 'OAM', 'AM', 'AO', 'OBE', 'MBE', 'QC', 'KC',
                    'JP', 'NSW', 'VIC', 'QLD', 'WA', 'SA', 'TAS', 'ACT', 'NT',
                    'USA', 'UK', 'NZ', 'ESA', 'CBD', 'NAT'];

/** The group that grants access.  Nothing in the Access data grants anything. */
const ADMIN_GROUP = 'Administrator';

/**
 * Skills the society has said are one skill worded twice, as
 * lower-cased Access spelling => the spelling to keep it under.
 *
 * The importer finds these candidates itself and reports them, but will not
 * merge on its own: which wording the society wants is theirs to choose, and
 * two similar entries are sometimes two real things. Once they have chosen,
 * the decision belongs here, or the next --wipe re-import undoes it.
 */
const SKILL_SAME_AS = [
    'will exchange or deal' => 'will deal/exchange',
];

/** The key a skill folds under: case ignored, then the merges above applied. */
function skillKey(string $raw): string
{
    $key = mb_strtolower(tidy($raw));
    return SKILL_SAME_AS[$key] ?? $key;
}


// ---------------------------------------------------------------------------
// Arguments
// ---------------------------------------------------------------------------
$opt = ['csv' => '/var/www/import/csv',
        'map' => '/var/www/import/interest_map.csv',
        'admin' => null, 'admin-name' => null, 'wipe' => false];
foreach (array_slice($argv, 1) as $a) {
    if ($a === '--wipe') {
        $opt['wipe'] = true;
    } elseif (preg_match('/^--([a-z-]+)=(.*)$/', $a, $m)) {
        $opt[$m[1]] = $m[2];
    } else {
        exit("Unknown argument: {$a}\n");
    }
}

$existing = Database::count(MEMBER_TABLE);
if ($existing > 0 && !$opt['wipe']) {
    exit("There are already {$existing} members and --wipe was not given.\n"
       . "This script replaces rather than merges; nothing has been changed.\n");
}

// The row-by-row change history is turned off for the whole run, not just for
// the wipe: the 26,439 inserts that follow are as little use in it as the
// 24,342 deletes before them.  One entry at the end says what was loaded, and
// ChangeLog::suspend() records the suspension itself, so the gap is explained
// to whoever reads the history afterwards and wonders where the register came
// from.  Unconditional because there is no other kind of run: without --wipe
// this script only gets this far on an empty register, which is still a bulk
// load of the same size.
ChangeLog::suspend(sprintf('bin/import_access.php loading the Access register from %s',
                           $opt['csv']));

/** Read one exported table, or stop with a usable message. */
function table(string $name): array
{
    global $opt;
    $path = rtrim($opt['csv'], '/') . '/' . $name . '.csv';
    if (!is_readable($path)) {
        exit("Cannot read {$path}\n"
           . "Export it first:  mdb-export Ephemera_BackEnd.accdb {$name} > {$path}\n");
    }
    $fh = fopen($path, 'r');
    $head = fgetcsv($fh);
    $rows = [];
    while (($r = fgetcsv($fh)) !== false) {
        if (count($r) === 1 && ($r[0] ?? '') === '') {
            continue;
        }
        $rows[] = array_combine($head, array_pad(array_slice($r, 0, count($head)),
                                                 count($head), null));
    }
    fclose($fh);
    return $rows;
}

/** Collapse whitespace and trim. */
function tidy(?string $s): string
{
    return trim(preg_replace('/\s+/', ' ', (string) $s) ?? '');
}

/**
 * Small words that take no capital inside a name: "Society of Gippsland",
 * "Centre for Regional Studies", "H and M Narracan".
 *
 * `van`, `de`, `di`, `da` and `von` are deliberately absent. They belong to
 * the same class of word, but their casing is the bearer's own choice -- some
 * write `Van`, some `van`, and each is right for the person who signs it -- and
 * there is nothing in a shouted register that says which. The society's own
 * register holds bearers of both conventions. Left as typed.
 */
const PARTICLES = ['OF', 'THE', 'AND', 'FOR', 'IN', 'ON', 'AT', 'TO', 'A', 'AN'];

/**
 * Initialisms that survive the title-casing of an interest note.
 *
 * Every one of these is in their data: title-cased they would come out "Afl",
 * "Fc", "Racv", which is worse than the shouting it is meant to cure.  The
 * list is deliberately explicit rather than a rule like "keep short words",
 * which would also keep DO, NOT and PRE.  A few obvious siblings of the ones
 * present are included, since the only thing an entry here can do is stop a
 * word being re-cased.
 */
const NOTE_AS_IS = ['AFL', 'VFL', 'NRL', 'AFC', 'FC', 'CC', 'GC', 'IRO', 'ACF', 'RACV',
                    'RSL', 'CWA', 'POW', 'RAAF', 'RAN', 'AIF', 'ANZAC', 'GPO', 'PO', 'TV', 'ABC',
                    'LGBT', 'LGBTQ', 'LGBTQI', 'LGBTQI+', 'WWI', 'WWII', 'WW1', 'WW2', 'MCG'];

/**
 * Title-case a shouted name.
 *
 * Done word by word rather than on the whole string, because the two name
 * columns are often in different cases and get joined: FNAME "RESEARCH" with
 * SNAME "LIBRARY Serials" is one organisation, and a whole-string test for
 * "is this shouted" sees mixed case and leaves the shouted half shouting. A
 * word already in mixed case was typed deliberately and is never touched, so
 * the thirty-odd recent entries keep exactly what somebody typed.
 */
function properName(string $s, array $alsoKeep = []): string
{
    $s = tidy($s);
    if ($s === '') {
        return '';
    }

    $out = [];
    $wordIndex = 0;
    foreach (preg_split('/(\s+|-)/', $s, -1, PREG_SPLIT_DELIM_CAPTURE) as $w) {
        if (trim($w) === '' || $w === '-') {
            $out[] = $w;
            continue;
        }
        $wordIndex++;

        // The keep test ignores punctuation round the word, or "LGBTQI+," and
        // "AFL." would miss a list holding LGBTQI+ and AFL.  It strips
        // punctuation ONLY -- stripping every non-letter took the digit off
        // WW1 and WW2, which then title-cased to "Ww1".
        $bare = mb_strtoupper(preg_replace('/^[^\p{L}\p{N}+]+|[^\p{L}\p{N}+]+$/u', '', $w) ?: $w);
        $keep = array_merge(NAME_AS_IS, $alsoKeep);
        if (in_array(mb_strtoupper($w), $keep, true) || in_array($bare, $keep, true)) {
            $out[] = mb_strtoupper($w);
            continue;
        }
        if ($wordIndex > 1 && in_array(mb_strtoupper($w), PARTICLES, true)) {
            $out[] = mb_strtolower($w);
            continue;
        }
        // Is this word shouted?  Not "has no lower-case letter", which is too
        // generous: "McROBERT" has one and is plainly still shouting, and was
        // imported that way until this counted instead.
        $upper = preg_match_all('/\p{Lu}/u', $w);
        $lower = preg_match_all('/\p{Ll}/u', $w);
        if ($upper <= $lower) {
            $out[] = $w;              // deliberately cased: somebody meant it
            continue;
        }

        $t = mb_convert_case(mb_strtolower($w), MB_CASE_TITLE);
        // Mc and O' take a capital on the letter after them, which holds for
        // every such name in this register -- McCarthy, McGowan, O'Neill.
        // "Mac" does NOT: MacKay and Mackenzie are both ordinary, so it keeps
        // the plain title case and is reported instead of guessed.
        $t = preg_replace_callback("/^(Mc|O')(\p{L})/u",
                                   fn(array $m): string => $m[1] . mb_strtoupper($m[2]), $t);
        $out[] = $t;
    }
    return implode('', $out);
}

/**
 * An interest note, de-shouted.
 *
 * The same word-by-word rule the names get, plus the note initialisms and one
 * repair: MB_CASE_TITLE treats a digit as a word boundary, so "1950S" comes
 * back "1950S" and "30'S" comes back "30'S" -- the letter after a digit is
 * taken for the start of a new word and capitalised. In a note those are
 * decades, and they want a small s.
 *
 * A note a member typed in lower case is left alone, exactly as a
 * deliberately cased name is: "germany weimer period" is how they wrote it,
 * and only shouting is being cured here.
 */
function readableNote(string $s): string
{
    $out = properName($s, NOTE_AS_IS);

    // A single capital straight after a digit, not part of a run of capitals:
    // 1950S and 30'S are decades, but 1ST AIF must keep its AIF.
    return (string) preg_replace_callback(
        '/(\d[\x27\x{2019}]?)(\p{Lu})(?!\p{Lu})/u',
        fn(array $m): string => $m[1] . mb_strtolower($m[2]),
        $out);
}

/** Does this name look like an organisation? */
function looksLikeOrg(string $whole): bool
{
    foreach (preg_split('/[^A-Za-z&\']+/', mb_strtoupper($whole), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $w) {
        if (in_array($w, ORG_WORDS, true)) {
            return true;
        }
    }
    return false;
}

/** A date column from Access as YYYY-MM-DD, or null. */
function onlyDate(?string $s): ?string
{
    $s = trim((string) $s);
    return preg_match('/^(\d{4}-\d{2}-\d{2})/', $s, $m) ? $m[1] : null;
}

$notes = [];                         // everything a person has to look at
function flag(string $group, string $line): void
{
    global $notes;
    $notes[$group][] = $line;
}


// ---------------------------------------------------------------------------
// Read everything before writing anything
// ---------------------------------------------------------------------------
$members    = table('Members');
$mGroups    = table('MemberGroups');
$mInterests = table('MemberInterests');
$mSkills    = table('MemberSkills');
$groups     = table('Groups');
$categories = table('MemberCategory');
$users      = table('User');

if (!is_readable($opt['map'])) {
    exit("Cannot read the interest map at {$opt['map']}\n"
       . "Make it first:  php bin/map_interests.php\n");
}
$map = [];
$fh = fopen($opt['map'], 'r');
fgetcsv($fh);
while (($r = fgetcsv($fh)) !== false) {
    if (($r[0] ?? '') === '') {
        continue;
    }
    $map[tidy($r[0])] = ['interest' => tidy($r[2] ?? ''), 'note' => tidy($r[3] ?? '')];
}
fclose($fh);

printf("Read from %s:\n  %d members, %d group links, %d interest links, %d skill links\n",
       $opt['csv'], count($members), count($mGroups), count($mInterests), count($mSkills));
printf("  %d interest mappings from %s\n\n", count($map), $opt['map']);

// Access enforced no referential integrity -- the relationship it does declare
// says so in as many words -- so a deleted member leaves its links behind.
// Found and reported here rather than left to INSERT IGNORE, which suppresses
// a foreign-key failure as a warning and would drop them without a word.
$realMember = [];
foreach ($members as $m) {
    $realMember[(int) $m['ID']] = true;
}
foreach ([['MemberGroups', $mGroups, 'MemberID', 'GroupName'],
          ['MemberInterests', $mInterests, 'ID', 'Interest'],
          ['MemberSkills', $mSkills, 'ID', 'Skills']] as [$what, $rows, $key, $value]) {
    foreach ($rows as $r) {
        if (!isset($realMember[(int) $r[$key]])) {
            flag('orphans', sprintf('%s has "%s" against member %d, who is not in the Members '
                . 'table at all. Skipped.', $what, tidy($r[$value]), (int) $r[$key]));
        }
    }
}


// ---------------------------------------------------------------------------
// Wipe
// ---------------------------------------------------------------------------
if ($opt['wipe']) {
    echo "Emptying the register:\n";
    // Members first: the children go with them by foreign key.  Nothing is
    // written to the change history -- see ChangeLog::suspend() above.
    foreach ([MEMBER_TABLE => 'members', GROUP_TABLE => 'groups',
              INTEREST_TABLE => 'interests', SKILL_TABLE => 'skills',
              CATEGORY_TABLE => 'categories', PAYMENT_TABLE => 'payments'] as $t => $what) {
        $n = Database::count($t);
        if ($n > 0) {
            Database::delete($t, '1 = 1', []);
        }
        printf("  %-12s %d removed\n", $what, $n);
    }
    echo "\n";
}


// ---------------------------------------------------------------------------
// Reference data
// ---------------------------------------------------------------------------
echo "Reference data:\n";

// Member categories, keeping the society's own words.  "Institutions - Free"
// is the only one that plainly pays nothing; no fee is set, because the Access
// register does not record one and a guessed fee on a treasurer's screen is
// worse than a blank.
$categoryId = [];
$order = 0;
foreach ($categories as $c) {
    $name = tidy($c['Category']);
    if ($name === '') {
        continue;
    }
    $categoryId[mb_strtolower($name)] = Database::insert(CATEGORY_TABLE, [
        'Name'          => $name,
        'Complimentary' => str_contains(mb_strtolower($name), 'free') ? 1 : 0,
        'Sort_Order'    => $order += 10,
    ]);
}
printf("  %-22s %d\n", 'categories', count($categoryId));

// Groups.  Two rows in Access have no name at all and cannot become a group.
// Nothing in their data grants any access, so the Administrator group is added
// here -- without it the imported database has no way to log in at all.
$groupId = [];
$order = 0;
foreach ($groups as $g) {
    $name = tidy($g['GroupName']);
    if ($name === '') {
        flag('groups', 'Access group ' . $g['GroupID'] . ' has no name; skipped.');
        continue;
    }
    $groupId[mb_strtolower($name)] = Database::insert(GROUP_TABLE, [
        'Name' => $name, 'Sort_Order' => $order += 10,
    ]);
}
$fromAccess = count($groupId);

// Two groups this importer invents, and they must be reported as such rather
// than counted in with the society's own: the website flag is a column in
// Access and belongs here as a group, being a list you post to; and nothing in
// their data grants any access at all.
foreach (['Subscribed to website' => null, ADMIN_GROUP => 'admin'] as $name => $kind) {
    if (isset($groupId[mb_strtolower($name)])) {
        continue;
    }
    $groupId[mb_strtolower($name)] = Database::insert(GROUP_TABLE, [
        'Name'       => $name,
        'Description' => $kind === 'admin'
            ? 'Full access, including the Setup pages and other people\'s logins.'
            : 'Asked to be kept up to date through the website.',
        'Grants_Login'          => $kind === 'admin' ? 1 : 0,
        'Grants_Viewing'        => $kind === 'admin' ? 1 : 0,
        'Grants_Editing'        => $kind === 'admin' ? 1 : 0,
        'Grants_Administration' => $kind === 'admin' ? 1 : 0,
        'Sort_Order'            => $kind === 'admin' ? 0 : ($order += 10),
    ]);
}
printf("  %-22s %d from Access, plus %d added here (%s, Subscribed to website)\n",
       'groups', $fromAccess, count($groupId) - $fromAccess, ADMIN_GROUP);

// Interests: whatever the reviewed map proposes, alphabetically.
$interestNames = array_values(array_unique(array_filter(
    array_column($map, 'interest'), fn(string $s): bool => $s !== '')));
usort($interestNames, 'strnatcasecmp');
$interestId = [];
foreach ($interestNames as $name) {
    $interestId[mb_strtolower($name)] = Database::insert(INTEREST_TABLE, ['Name' => $name]);
}
printf("  %-22s %d\n", 'interests', count($interestId));

// Skills.  Three things to get right here, each of which went wrong first.
//
//   - Case variants fold together: Access holds both "WILL ANSWER QUERIES"
//     (25 members) and "will answer queries" (1).  The name kept is the most
//     used variant, not whichever happened to come first in the file -- that
//     put the scruffy one-off in the Setup list and left it lower case.
//   - A skill is created only if a REAL member holds it.  "Mountain biking"
//     was held by one member who no longer exists, so importing it gave an
//     entry nobody held and nobody asked for.
//   - The Skills reference table is not the source.  It carries entries no
//     member holds, which is where "Thai boxing" came from; what members
//     actually hold is the only honest list.  Unused entries are reported.
$variants = [];           // candidates for the name: same skill, different case
$mergedIn = [];           // folded in by SKILL_SAME_AS; reported, never the name
foreach ($mSkills as $r) {
    $raw = tidy($r['Skills']);
    if ($raw === '' || !isset($realMember[(int) $r['ID']])) {
        continue;
    }
    $key = skillKey($raw);
    if (mb_strtolower($raw) !== $key) {
        // A different wording the society has merged: it must not get a vote
        // on the surviving name, or one member's phrasing could rename the
        // skill fifteen others are under.
        $mergedIn[$key][$raw] = true;
        $variants[$key] ??= [];
        continue;
    }
    $variants[$key][$raw] = ($variants[$key][$raw] ?? 0) + 1;
}
$skillId = [];
$skillName = [];
foreach ($variants as $key => $forms) {
    arsort($forms);
    $skillName[$key] = $forms === []
        ? properName($key)
        : properName((string) array_key_first($forms));
    $skillId[$key] = Database::insert(SKILL_TABLE, ['Name' => $skillName[$key]]);

    $also = array_merge(array_slice(array_keys($forms), 1),
                        array_keys($mergedIn[$key] ?? []));
    if ($also !== []) {
        flag('skills', sprintf('"%s" was also spelled %s; folded into one.',
            $skillName[$key],
            implode(', ', array_map(fn(string $f): string => '"' . $f . '"', $also))));
    }
}
// Near-duplicates by wording rather than case, which only a person can merge:
// "will exchange or deal" and "Will Deal/Exchange" are plainly the same offer.
$words = static fn(string $s): array => array_unique(preg_split('/[^a-z]+/', mb_strtolower($s), -1, PREG_SPLIT_NO_EMPTY) ?: []);
$keys = array_keys($skillId);
foreach ($keys as $i => $a) {
    foreach (array_slice($keys, $i + 1) as $b) {
        $shared = array_intersect($words($a), $words($b));
        if (count($shared) >= 2) {
            flag('skills', sprintf('"%s" and "%s" look like the same skill worded twice. '
                . 'Imported separately; merge them on the Setup page if they are.',
                $skillName[$a], $skillName[$b]));
        }
    }
}
foreach (table('Skills') as $r) {
    if (tidy($r['Skill']) !== '' && !isset($skillId[skillKey($r['Skill'])])) {
        flag('skills', sprintf('"%s" is in their Skills list but no member holds it; '
            . 'not imported.', properName(tidy($r['Skill']))));
    }
}
printf("  %-22s %d\n", 'skills', count($skillId));

// Contact types: everything the Access columns need.  Fax is the only one
// missing, and seven members still have one.
$typeId = [];
foreach (Database::fetchAll('SELECT `Contact_Type_ID`, `Description` FROM `' . CONTACT_TYPE_TABLE . '`') as $t) {
    $typeId[mb_strtolower($t['Description'])] = (int) $t['Contact_Type_ID'];
}
if (!isset($typeId['fax'])) {
    $typeId['fax'] = Database::insert(CONTACT_TYPE_TABLE, [
        'Description' => 'Fax', 'Kind' => 'phone', 'Sort_Order' => 35,
    ]);
    printf("  %-22s added\n", 'Fax contact type');
}
echo "\n";


// ---------------------------------------------------------------------------
// Who the Access logins belong to
// ---------------------------------------------------------------------------
// Access keeps logins in their own table, with no link to a member.  Matched
// on given name and surname together: surname alone puts David Wood and
// Beverley Wood in the same bucket.
$loginFor = [];                      // Access User.ID  => member id
$userName = [];                      // Access User.ID  => username
foreach ($users as $u) {
    $fn = mb_strtoupper(tidy($u['Firstname']));
    $ln = mb_strtoupper(tidy($u['LastName']));
    $hits = array_values(array_filter($members, fn(array $m): bool
        => mb_strtoupper(tidy($m['SNAME'])) === $ln && mb_strtoupper(tidy($m['FNAME'])) === $fn));

    if (count($hits) === 1) {
        $loginFor[(int) $u['ID']] = (int) $hits[0]['ID'];
        $userName[(int) $u['ID']]  = mb_strtolower(tidy($u['Username']));
    } elseif ($hits === []) {
        flag('logins', sprintf('%s (%s %s) matches no member, so gets no login.%s',
            tidy($u['Username']) ?: '(no username)', tidy($u['Firstname']), tidy($u['LastName']),
            $ln === 'USER' ? ' This is Access\'s own "System User", not a person.' : ''));
    } else {
        flag('logins', sprintf('%s (%s %s) matches %d members; no login set.',
            tidy($u['Username']), tidy($u['Firstname']), tidy($u['LastName']), count($hits)));
    }
}


// ---------------------------------------------------------------------------
// Members
// ---------------------------------------------------------------------------
$today = date('Y-m-d');
$count = ['members' => 0, 'orgs' => 0, 'contacts' => 0, 'left' => 0,
          'renamed' => 0, 'groups' => 0, 'interests' => 0, 'notes' => 0, 'skills' => 0];

Database::transaction(function () use (
    $members, $mGroups, $mInterests, $mSkills, $map, $categoryId, $groupId,
    $interestId, $skillId, $typeId, $loginFor, $userName, $users, $today, &$count
) {
    // Group links are by NAME in Access, so the spelling variants have to be
    // folded together or "Show & Tell" silently loses its members.
    $groupByName = [];
    foreach ($groupId as $lower => $id) {
        $groupByName[preg_replace('/[^a-z0-9]/', '', $lower)] = $id;
    }
    $canonGroup = function (string $raw) use ($groupByName): ?int {
        $key = preg_replace('/[^a-z0-9]/', '', mb_strtolower(tidy($raw)));
        $key = str_replace('showtell', 'showandtell', $key);     // "Show & Tell"
        return $groupByName[$key] ?? null;
    };

    $byMember = static function (array $rows, string $key): array {
        $out = [];
        foreach ($rows as $r) {
            $out[(int) $r[$key]][] = $r;
        }
        return $out;
    };
    $groupsOf    = $byMember($mGroups, 'MemberID');
    $interestsOf = $byMember($mInterests, 'ID');
    $skillsOf    = $byMember($mSkills, 'ID');

    // Two people with one name is usually two rows for one person.  An
    // imported register arrives with some, and they are much easier to merge
    // now than after somebody has edited one of the pair.
    $sameName = [];
    foreach ($members as $m) {
        $key = mb_strtolower(tidy($m['FNAME']) . '|' . tidy($m['SNAME']));
        if ($key !== '|') {
            $sameName[$key][] = (int) $m['ID'];
        }
    }
    foreach ($sameName as $key => $ids) {
        if (count($ids) > 1) {
            flag('duplicates', sprintf('"%s" appears %d times: members %s. Possibly one person.',
                properName(str_replace('|', ' ', $key)), count($ids), implode(', ', $ids)));
        }
    }

    foreach ($members as $m) {
        $id    = (int) $m['ID'];
        $fname = tidy($m['FNAME']);
        $sname = tidy($m['SNAME']);
        $whole = trim($fname . ' ' . $sname);

        // Institutions have their name split across the two name columns --
        // FNAME "NARRACAN HISTORICAL", SNAME "SOCIETY OF GIPPSLAND" -- so for
        // those the two are rejoined into Organisation and the person columns
        // left empty, which is what this model expects.
        $isOrg = $whole !== '' && looksLikeOrg($whole);
        if ($isOrg) {
            $count['orgs']++;
        }
        $shouted = $whole !== '' && $whole !== properName($whole);
        if ($shouted) {
            $count['renamed']++;
        }

        // Names where title-casing is a judgement rather than a rule, so a
        // person can check the few that matter instead of all 249.  Case
        // insensitive: the thing being matched is the shouted original, so a
        // case-sensitive \bMac missed every one of them.
        if ($shouted && preg_match("/(\bMa?c\p{L}|['\x{2019}]|-)/ui", $whole)) {
            flag('names', sprintf('Member %d: "%s" came in as "%s". Mac/Mc, apostrophes and '
                . 'hyphens are guesswork; check it reads right.', $id, properName($whole), $whole));
        }

        $joined = onlyDate($m['JOINED']);
        $paid   = onlyDate($m['PAID']);
        if ($joined !== null && ($joined > $today || $joined < '1950-01-01')) {
            flag('dates', sprintf('Member %d (%s) joined %s, which cannot be right. '
                                . 'Imported as it stands.', $id, properName($whole) ?: '(no name)', $joined));
        }

        // Departure.  Access has only IsActive, with no date, and this model
        // reads a null Date_Left as "still a member" -- so a proxy is needed
        // or 57 former members go back on the mailing lists.  Best available,
        // in order: the date their membership was paid to, then when the row
        // was last touched.
        $left = null;
        if ((string) $m['IsActive'] === '0') {
            $left = ($paid !== null && $paid <= $today) ? $paid
                  : (onlyDate($m['LastUpdated']) ?? $joined ?? $today);
            $count['left']++;
            flag('left', sprintf('Member %d (%s): left date set to %s, derived from %s.',
                $id, properName($whole) ?: '(no name)', $left,
                ($paid !== null && $paid <= $today) ? 'their paid-until date'
                    : (onlyDate($m['LastUpdated']) !== null ? 'when the row was last amended'
                                                            : 'their join date')));
        }

        $category = mb_strtolower(tidy($m['MEMBERCATEGORY']));

        if ($whole === '') {
            flag('members', sprintf('Member %d has no name of any kind in Access. '
                                  . 'Imported as a nameless row.', $id));
        }

        Database::insert(MEMBER_TABLE, [
            'Member_ID'         => $id,                 // their member number
            'Given_Name'        => $isOrg ? '' : properName($fname),
            'Family_Name'       => $isOrg ? '' : properName($sname),
            'Organisation'      => $isOrg ? properName($whole) : null,
            'Category_ID'       => $categoryId[$category] ?? null,
            'Date_Joined'       => $joined,
            'Paid_Until'        => $paid,
            'Welcome_Pack_Sent' => onlyDate($m['WELCOMEPACKSENTDATE']),
            'Date_Left'         => $left,
            'Creation_Date'     => nowSql(),
            'Created_IP'        => 'cli',
            // Who last touched it, as Access recorded it.  Null rather than a
            // guess where that was Access's own "System User" or somebody with
            // no member row: a fresh timestamp beside a wrong name is the
            // false attribution this project forbids.
            'Modification_Date' => tidy($m['LastUpdated']) !== '' ? tidy($m['LastUpdated']) : null,
            'Modified_By'       => $loginFor[(int) ($m['UpdatedBy'] ?? 0)] ?? null,
            'Modified_IP'       => tidy($m['LastUpdated']) !== '' ? 'imported' : null,
        ]);
        $count['members']++;

        if ($category !== '' && !isset($categoryId[$category])) {
            flag('members', sprintf('Member %d has category %s, which is not in '
                . 'the MemberCategory table; left with none.', $id, tidy($m['MEMBERCATEGORY'])));
        }

        // --- contacts -----------------------------------------------------
        // Postal address is assembled from the four Access columns into the
        // one multi-line value this model keeps.
        $street = tidy($m['STREET']);
        $town   = tidy($m['TOWN']);
        $state  = mb_strtoupper(tidy($m['STATE']));
        $pcode  = tidy($m['PCODE']);
        $where  = trim($town . ' ' . $state . ' ' . $pcode);
        $postal = trim(($street !== '' ? properName($street) . "\n" : '')
                     . ($where !== '' ? properName($town) . ' ' . trim($state . ' ' . $pcode) : ''));

        $wanted = [
            'salutation'     => properName(tidy($m['TITLE'])),
            'email address'  => mb_strtolower(tidy($m['EMAIL'])),
            'home phone'     => tidy($m['TELH']),
            'business phone' => tidy($m['TELB']),
            'fax'            => tidy($m['FAX']),
            'postal address' => trim(preg_replace('/[ \t]+/', ' ', $postal)),
        ];

        $seenKind = [];
        foreach ($wanted as $typeName => $value) {
            if ($value === '' || !isset($typeId[$typeName])) {
                continue;
            }
            $kind = (string) Database::fetchColumn(
                'SELECT `Kind` FROM `' . CONTACT_TYPE_TABLE . '` WHERE `Contact_Type_ID` = ?',
                [$typeId[$typeName]]);

            // Checked the same way the form checks it, but never rejected: a
            // bad value already in their register is a thing to report and
            // fix, not a reason to drop a member's only phone number.
            $error = null;
            $clean = Contacts::clean($kind, $value, $error);
            if ($clean === null || $clean === '') {
                flag('contacts', sprintf('Member %d %s "%s": %s. Imported as typed.',
                    $id, $typeName, $value, $error ?? 'not valid'));
                $clean = $value;
            }

            Database::insert(CONTACT_TABLE, [
                'Member_ID'       => $id,
                'Contact_Type_ID' => $typeId[$typeName],
                'Contact'         => $clean,
                'Preferred'       => isset($seenKind[$kind]) ? 0 : 1,
                'Creation_Date'   => nowSql(),
                'Created_IP'      => 'cli',
            ]);
            $seenKind[$kind] = true;
            $count['contacts']++;
        }

        // --- groups -------------------------------------------------------
        $inGroups = [];
        foreach ($groupsOf[$id] ?? [] as $g) {
            $gid = $canonGroup((string) $g['GroupName']);
            if ($gid === null) {
                if (tidy($g['GroupName']) !== '') {
                    flag('groups', sprintf('Member %d is in group "%s", which is not in the '
                        . 'Groups table; skipped.', $id, tidy($g['GroupName'])));
                }
                continue;
            }
            $inGroups[$gid] = true;
        }
        if ((string) $m['SUBSCRIBEDTOWEBSITE'] === '1') {
            $inGroups[$groupId['subscribed to website']] = true;
        }
        foreach (array_keys($inGroups) as $gid) {
            Database::insertIgnore(MEMBER_GROUP_TABLE, [
                'Member_ID' => $id, 'Group_ID' => $gid,
                'Creation_Date' => nowSql(), 'Created_IP' => 'cli',
            ]);
            $count['groups']++;
        }

        // --- interests, through the reviewed map --------------------------
        // One row per interest per member, so two originals landing on the
        // same bucket have their notes joined rather than one overwriting the
        // other.
        $want = [];
        foreach ($interestsOf[$id] ?? [] as $r) {
            $original = tidy($r['Interest']);
            if ($original === '') {
                continue;
            }
            $hit = $map[$original] ?? null;
            if ($hit === null) {
                flag('interests', sprintf('Member %d has interest "%s", which is not in the '
                    . 'map; skipped.', $id, $original));
                continue;
            }
            // Flagged rows carry no interest; their words are kept against the
            // catch-all so nothing is lost and they can be found and fixed.
            $name = $hit['interest'] !== '' ? $hit['interest'] : 'General ephemera';
            // readableNote() on BOTH branches, not just the fallback. The
            // mapped notes were de-shouted by map_interests.php already, so it
            // is a no-op on them -- but keeping the rule in one place means a
            // hand-edited map row cannot slip a shouted note past it.
            $note = readableNote($hit['interest'] !== '' ? $hit['note'] : $original);
            if (!isset($interestId[mb_strtolower($name)])) {
                continue;                       // "skip: not an interest"
            }
            $iid = $interestId[mb_strtolower($name)];
            if ($note !== '') {
                $want[$iid][] = $note;
            } else {
                $want[$iid] ??= [];
            }
        }
        foreach ($want as $iid => $parts) {
            $note = implode(', ', array_unique(array_filter($parts)));
            Database::insertIgnore(MEMBER_INTEREST_TABLE, [
                'Member_ID' => $id, 'Interest_ID' => $iid,
                'Detail' => $note !== '' ? mb_substr($note, 0, 255) : null,
                'Creation_Date' => nowSql(), 'Created_IP' => 'cli',
            ]);
            $count['interests']++;
            if ($note !== '') {
                $count['notes']++;
            }
        }

        // --- skills -------------------------------------------------------
        foreach ($skillsOf[$id] ?? [] as $r) {
            // skillKey(), not a lower-cased name of its own: it applies the
            // SKILL_SAME_AS merges as well as folding case, and a second
            // spelling of the key here dropped the one link that needed it.
            $name = tidy($r['Skills']) === '' ? '' : skillKey($r['Skills']);
            if ($name === '' || !isset($skillId[$name])) {
                continue;
            }
            Database::insertIgnore(MEMBER_SKILL_TABLE, [
                'Member_ID' => $id, 'Skill_ID' => $skillId[$name],
                'Creation_Date' => nowSql(), 'Created_IP' => 'cli',
            ]);
            $count['skills']++;
        }
    }

    // --- the logins ------------------------------------------------------
    // Their own passwords, as asked, but hashed on the way in: this database
    // never holds a readable password, and Auth::hash() is the only way one
    // gets stored.  They are 8 and 9 characters, under the ten the pages ask
    // for, so logging in works and changing it will demand something longer.
    foreach ($users as $u) {
        $uid = (int) $u['ID'];
        if (!isset($loginFor[$uid])) {
            continue;
        }
        $plain = (string) $u['Password'];
        if (trim($plain) === '') {
            flag('logins', sprintf('%s has no password in Access; no login set.',
                                   $userName[$uid]));
            continue;
        }
        Database::update(MEMBER_TABLE, [
            'Username'      => $userName[$uid],
            'Password_Hash' => Auth::hash($plain),
        ], '`Member_ID` = ?', [$loginFor[$uid]]);
        Database::insertIgnore(MEMBER_GROUP_TABLE, [
            'Member_ID' => $loginFor[$uid], 'Group_ID' => $groupId[mb_strtolower(ADMIN_GROUP)],
            'Creation_Date' => nowSql(), 'Created_IP' => 'cli',
        ]);
        if (mb_strlen(trim($plain)) < 10) {
            flag('logins', sprintf('%s kept their Access password, which is %d characters. '
                . 'The pages ask for ten, so it works to log in but not to set.',
                $userName[$uid], mb_strlen(trim($plain))));
        }

        // A login on a member who has left cannot be used: Auth::eligibleMember()
        // wants Date_Left to be null, and is re-checked on every request.  The
        // import does not override the register to suit a login -- the data says
        // they have gone -- but somebody has to know, because the usual owner of
        // such an account is whoever maintains the thing.
        $left = Database::fetchColumn(
            'SELECT `Date_Left` FROM `' . MEMBER_TABLE . '` WHERE `Member_ID` = ?',
            [$loginFor[$uid]]);
        if ($left !== null) {
            flag('logins', sprintf('%s (member %d) has a login but is marked in Access as no '
                . 'longer active, so CANNOT log in. Clear their leaving date if they should.',
                $userName[$uid], $loginFor[$uid]));
        }
    }
});

printf("Imported:\n");
foreach (['members' => 'members', 'orgs' => '  ...of them organisations',
          'renamed' => '  ...whose name was ALL CAPS', 'left' => '  ...marked as having left',
          'contacts' => 'contact details', 'groups' => 'group memberships',
          'interests' => 'interests', 'notes' => '  ...carrying a note',
          'skills' => 'skills'] as $k => $label) {
    printf("  %-30s %d\n", $label, $count[$k]);
}
printf("  %-30s %d\n", 'logins from Access', count($loginFor));


// ---------------------------------------------------------------------------
// An extra administrator to test with
// ---------------------------------------------------------------------------
if ($opt['admin'] !== null) {
    $username = mb_strtolower(tidy($opt['admin']));
    if (Database::exists(MEMBER_TABLE, '`Username` = ?', [$username])) {
        echo "\nA member already has the username {$username}; no test login made.\n";
    } else {
        // Four words from a small list beats a shorter scramble: long enough
        // for the ten-character rule and possible to read down a phone.
        $words = ['ephemera', 'postcard', 'bookplate', 'letterhead', 'trade', 'label',
                  'wrapper', 'ticket', 'poster', 'almanac', 'blotter', 'playbill'];
        $pick = [];
        while (count($pick) < 3) {
            $w = $words[random_int(0, count($words) - 1)];
            if (!in_array($w, $pick, true)) {
                $pick[] = $w;          // distinct, or "ticket-ticket-label" happens
            }
        }
        $password = implode('-', $pick) . '-' . random_int(10, 99);

        $name = tidy($opt['admin-name'] ?? '') ?: 'Test Administrator';
        $parts = explode(' ', $name, 2);
        $newId = Database::insert(MEMBER_TABLE, [
            'Given_Name'    => $parts[0],
            'Family_Name'   => $parts[1] ?? '',
            'Notes'         => 'Login created by bin/import_access.php for testing.',
            'Creation_Date' => nowSql(),
            'Created_IP'    => 'cli',
            'Username'      => $username,
            'Password_Hash' => Auth::hash($password),
        ]);
        Database::insertIgnore(MEMBER_GROUP_TABLE, [
            'Member_ID' => $newId, 'Group_ID' => $groupId[mb_strtolower(ADMIN_GROUP)],
            'Creation_Date' => nowSql(), 'Created_IP' => 'cli',
        ]);
        echo "\n", str_repeat('-', 68), "\n";
        printf("Test administrator: member %d, %s\n", $newId, $name);
        printf("  username  %s\n  password  %s\n", $username, $password);
        echo "This is the only time the password is shown; it is stored hashed.\n";
        echo str_repeat('-', 68), "\n";
    }
}


// ---------------------------------------------------------------------------
// One entry for the whole load
// ---------------------------------------------------------------------------
// Recording ends here, so anything done to the register after this script --
// including by the next person to press Save -- is in the history as usual.
ChangeLog::resume();
Auth::audit('register_imported', sprintf(
    '%d members (%d organisations, %d marked as having left), %d contact details, '
  . '%d group memberships, %d interests, %d skills, %d logins, from %s. The '
  . 'individual rows are not in the change history: see ChangeLog::suspend().',
    $count['members'], $count['orgs'], $count['left'], $count['contacts'],
    $count['groups'], $count['interests'], $count['skills'], count($loginFor),
    $opt['csv']));

echo "\nThe change history holds no row-by-row entries for this load, by design;\n",
     "the event log holds one entry saying what it loaded.\n";


// ---------------------------------------------------------------------------
// What needs a person
// ---------------------------------------------------------------------------
$titles = ['members' => 'Member rows', 'dates' => 'Dates that cannot be right',
           'orphans' => 'Links to members who no longer exist',
           'skills' => 'Skills',
           'duplicates' => 'Possible duplicate people',
           'names' => 'Names where the capitals are a guess',
           'left' => 'Leaving dates, which Access did not record',
           'contacts' => 'Contact values that failed their own checks',
           'groups' => 'Groups', 'interests' => 'Interests', 'logins' => 'Logins'];
$total = array_sum(array_map('count', $notes));
echo "\n", $total === 0 ? "Nothing flagged for review.\n"
                        : "{$total} things for somebody to look at:\n";
foreach ($titles as $key => $title) {
    if (empty($notes[$key])) {
        continue;
    }
    printf("\n%s (%d):\n", $title, count($notes[$key]));
    foreach (array_slice($notes[$key], 0, 60) as $line) {
        echo '  - ', $line, "\n";
    }
    if (count($notes[$key]) > 60) {
        printf("  ... and %d more\n", count($notes[$key]) - 60);
    }
}
echo "\nDone.\n";
