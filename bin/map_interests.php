<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Propose how the Access register's free-text interests map onto a curated
 * interest plus a member's own note.
 *
 *     php bin/map_interests.php /var/www/import/csv/MemberInterests.csv
 *     php bin/map_interests.php <csv> --out=/var/www/import/interest_map.csv
 *
 * This does NOT write to the database.  It reads the exported MemberInterests
 * table and writes a review file: one row per distinct original string, with
 * the interest and the note it would become, and a flag where it could not
 * work it out.  Somebody then goes through it -- which is the point.  Mapping
 * a few hundred strings of somebody else's shorthand is not a thing to do
 * silently inside an import and hope.
 *
 * Why there is a mapping to do at all: the Access `Interests` table was not a
 * vocabulary.  It holds 360 distinct values for 284 members and 311 of them
 * belong to exactly one person, because what each member collects was typed
 * straight into the list -- "GIPPSLAND POSTCARDS", "BEER BOTTLE LABELS".
 * Here the bucket and the particulars are separate things: a short curated
 * interest, and the member's own words beside it in
 * esa_member_interest.Detail.  See schema/011_interest_detail.sql.
 *
 * The HEADS table below is a proposal, not a decision.  The society has to
 * settle its own interest list, and the sensible order of work is to run this,
 * read the output with them, correct it, and only then import.
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("This script runs from the command line only.\n");
}

require_once dirname(__DIR__) . '/include/bootstrap.php';


// ---------------------------------------------------------------------------
// The proposed curated list, and the words in the old data that point at each.
//
// Longest term wins, so POSTCARDS beats CARDS and SHEET MUSIC beats MUSIC;
// that is done by sorting, not by the order written here.  Terms match on
// whole words, so CARDS does not fire inside CARDED.
//
// Deliberately coarse.  Thirty-odd buckets a committee member can scan is the
// goal; everything finer belongs in the note.
// ---------------------------------------------------------------------------
const HEADS = [
    // --- paper formats, which is most of what an ephemera society collects --
    'Postcards'          => ['POSTCARDS', 'POST CARDS', 'PCARDS', 'POSTCARD'],
    'Cigarette cards'    => ['CIG CARDS', 'CIGARETTE CARDS', 'CIG & TRADE CARDS',
                             'POST & CIG CARDS', 'CIGARETTE'],
    'Trade cards'        => ['TRADE CARDS', 'TRADE CARD'],
    'Swap cards'         => ['SWAP CARDS', 'SWAP & SHOW CARDS', 'SWAP'],
    'Greeting cards'     => ['CHRISTMAS CARDS', 'GREETING CARDS', 'XMAS CARDS'],
    'Business cards'     => ['BUSINESS CARDS', 'BUSINESS CARD'],
    'Cards, other'       => ['CARDS', 'CARD'],
    'Labels'             => ['LABELS', 'LABEL'],
    'Packaging'          => ['PACKAGING', 'WRAPPERS', 'WRAPPER', 'BOXES', 'CARTONS'],
    'Tins'               => ['TINS', 'TIN'],
    'Bags'               => ['BAGS', 'BAG', 'SHOWBAGS', 'SHOW/SAMPLE BAGS'],
    'Advertising'        => ['ADVERTISING', 'ADVERT', 'ADVERTS', 'ADVERTISMENTS',
                             'ADVERTISEMENTS', 'PROMOTIONAL'],
    'Posters'            => ['POSTERS', 'POSTER'],
    'Signs'              => ['SIGNS', 'SIGN', 'MIRRORS', 'ENAMEL & TIN SIGNS'],
    'Brochures'          => ['BROCHURES', 'BROCHURE', 'PAMPHLETS', 'PAMPHLET',
                             'LEAFLETS', 'FLYERS', 'FLYER'],
    'Catalogues'         => ['CATALOGUES', 'CATALOGUE', 'AUCTIONS', 'AUCTION'],
    'Menus'              => ['MENUS', 'MENU', 'MENUES'],
    'Tickets'            => ['TICKETS', 'TICKET'],
    'Programmes'         => ['PROGRAMMES', 'PROGRAMS', 'PROGRAMME', "PROG'S", 'PROGS'],
    'Invitations'        => ['INVITATIONS', 'INVITATION'],
    'Letterheads'        => ['LETTERHEADS', 'LETTERHEAD', 'BILLHEADS'],
    'Letters'            => ['LETTERS', 'LETTER', 'CORRESPONDENCE', 'ENVELOPES'],
    'Timetables'         => ['TIMETABLES', 'TIMETABLE'],
    'Maps'               => ['MAPS', 'MAP'],
    'Bookmarks'          => ['BOOKMARKS', 'BOOKMARK'],
    'Bookplates'         => ['BOOKPLATES', 'BOOKPLATE', 'EXLIBRIS'],
    'Books'              => ['BOOKS', 'BOOK', 'COOKBOOKS', 'ANNUALS', 'CHAPBOOKS',
                             'LITERATURE'],
    'Magazines'          => ['MAGAZINES', 'MAGAZINE', 'MAGS'],
    'Newspapers'         => ['NEWSPAPERS', 'NEWSPAPER'],
    'Comics'             => ['COMICS', 'COMIC'],
    'Diaries'            => ['DIARIES', 'DIARY'],
    'Calendars'          => ['CALENDARS', 'CALENDAR'],
    'Blotters'           => ['BLOTTERS', 'BLOTTER'],
    'Stationery'         => ['STATIONERY', 'NIB', 'NIBS', 'INK & PENCIL ITEMS',
                             'PENS', 'PENCILS'],
    'Prints'             => ['PRINTS', 'PRINT', 'LITHOGRAPHS', 'ENGRAVINGS'],
    'Photographs'        => ['PHOTOGRAPHS', 'PHOTOGRAPH', 'PHOTOGRAPHIC', 'PHOTOS',
                             'PHOTOES', 'PHOTOGRAPHY', 'PHOTO'],
    'Autographs'         => ['AUTOGRAPHS', 'AUTOGRAPH', 'SIGNATURES', 'SIGNED'],
    'Stamps and postal'  => ['STAMPS', 'STAMP', 'PHILATELY', 'POSTMARKS',
                             'CINDERALLES', 'CINDERELLAS'],
    'Badges and pins'    => ['BADGES', 'BADGE', 'PINS', 'BUTTONS', 'MEDALLIONS',
                             'MEDALS'],
    'Memorabilia'        => ['MEMORABILIA', 'COLLECTABLES', 'COLLECTIBLES'],

    // --- subjects ----------------------------------------------------------
    'Australiana'        => ['AUSTRALIANA', 'AUSTRALIA', 'AUSTRALIAN'],
    'Local history'      => ['HISTORY', 'HISTORICAL', 'TOWNS', 'SUBURBS',
                             'URBAN DEVELOPMENT', 'REAL ESTATE', 'HOUSING',
                             'CORNER SHOPS', 'HOTELS'],
    'Military and war'   => ['MILITARY', 'WW1', 'WW2', 'WAR', 'BOER', 'POW',
                             'LIFESAVING', 'PATRIOTIC', 'PATRIIOTIC'],
    'Transport'          => ['RAILWAYS', 'RAILWAY', 'TRAMS', 'SHIPPING', 'FLEET',
                             'AVIATION', 'AIRCRAFT', 'AUTOMOTIVE', 'MOTORING',
                             'TRANSPORT', 'RACV', 'SPACE'],
    'Sport'              => ['FOOTBALL', 'CRICKET', 'SPORT', 'OLYMPIC', 'RACING',
                             'SKATING', 'GOLF', 'RUGBY', 'AFL', 'VFL', 'SWANS',
                             'SCANLENS'],
    'Food and drink'     => ['CONFECTIONARY', 'CONFECTIONERY', 'CHOCOLATE', 'BEER',
                             'WINE', 'RUM', 'GROCERY', 'BISCUIT', 'MILK BAR',
                             'FOOD', 'SOFT DRINKS', 'TEA', 'CADBURY', 'COLES',
                             'BROCKHOFF', 'MACROBERTSON', 'MACROBERTSONS',
                             'MACKROBERTSONS', 'DISTILLERY', 'PRESERVING'],
    'Theatre and film'   => ['MOVIE', 'MOVIES', 'CINEMA', 'THEATRE', 'THEATRICAL',
                             'FILM', 'SHOWBIZ', 'PERFORMING ARTS', 'ANIMATION',
                             'PUPPETS'],
    'Music'              => ['MUSIC', 'SHEET MUSIC', 'ORCHESTRA', 'RECORDS',
                             'PHONOGRAPHS', 'GRAMOPHONE'],
    'Art and design'     => ['ART', 'GRAPHICS', 'ILLUSTRATION', 'TYPOGRAPHY',
                             'FOLK ART', 'NORMAN LINDSAY', 'OUTHWAITE'],
    'Toys and games'     => ['TOYS', 'TOY', 'DOLLS', 'BARBIE', 'GAMES', 'GAME',
                             'TEDDY BEARS', 'LEGO', 'VIEWMASTER', 'MONEY BOXES',
                             'SUPER HEROES', 'MICKEY MOUSE', 'BIGGLES'],
    'Royalty'            => ['ROYALTY', 'ROYAL', 'QUEEN', 'CORONATION', 'JUBILEE'],
    'Politics'           => ['POLITICAL', 'POLITICS', 'ELECTION', 'EIGHT HOUR DAY',
                             'INDUSTRIAL', 'UNION'],
    'Religion'           => ['RELIGIOUS', 'RELIGION', 'CHURCH', 'MASONIC'],
    'Education'          => ['EDUCATION', 'SCHOOL', 'SCHOOLS', 'UNIVERSITY'],
    'Health and medicine'=> ['HEALTH', 'MEDICAL', 'HOSPITAL', 'NUTRITION',
                             'DIETETICS', 'INFANT FEEDING', 'PHARMACY'],
    'Fashion and textiles'=> ['FASHION', 'COSMETICS', 'CLOTHING', 'SHOES',
                              'JEWELLERY', 'NEEDLEWORK', 'KNITTING', 'SEWING',
                              'APRONS'],
    'Home and garden'    => ['GARDENING', 'KITCHENALIA', 'GARAGENALIA',
                             'DOMESTIC', 'FURNITURE', 'POTTERY', 'CERAMICS',
                             'CHINA', 'PLANT NURSERIES', 'WASHING', 'ANTIQUES',
                             'ARCHITECHTURE', 'ARCHITECTURE', 'BUILDING'],
    'Natural history'    => ['BOTANY', 'FAUNA', 'BIRD', 'BIRDS', 'CAVES',
                             'KOOKABURRAS', 'ANIMALS'],
    'Funeralia'          => ['FUNERALIA', 'MEMENTO MORI', 'WILLS', 'FUNERAL'],
    'Photographic gear'  => ['CAMERAS', 'CAMERA', 'RADIOS', 'RADIO', 'TELEPHONES',
                             'TELEPHONE', 'WIRELESS'],

    // --- the catch-all, last on purpose ------------------------------------
    'General ephemera'   => ['EPHEMERA', 'PAPER', 'ALL SORTS', 'ALL KINDS',
                             'ALL TYPES', 'VARIOUS', 'GENERAL', 'ANYTHING',
                             'EVERYTHING', 'MISC', 'STUFF', 'FREE ITEMS',
                             'SMALL PRINTED ITEMS', 'RESEARCH MATERIAL',
                             'JOB PRINTING', 'PRINTING'],
];

/**
 * Strings that are not interests at all and must not become one.  They are
 * instructions somebody left themselves in a field that had nowhere else to
 * put them.
 */
const NOT_AN_INTEREST = ['DO NOT LIST', 'TITLES', 'AUST SOLLO'];

/** Words left as typed rather than title-cased, being initialisms. */
const KEEP_AS_IS = ['AFL', 'VFL', 'WW1', 'WW2', 'ACF', 'POW', 'MCC', 'CBD', 'CC',
                    'FC', 'USA', 'UK', 'US', 'NSW', 'VIC', 'QLD', 'WA', 'SA',
                    'TAS', 'ACT', 'NT', 'IRO', 'UFO', 'LGBTQI+', 'RACV', 'GC'];

/**
 * Words that say nothing and should not survive into a note.  "MILK BAR
 * ITEMS" is about milk bars; the ITEMS is filler, and a note reading "Items"
 * is worse than no note at all.
 */
const FILLER = ['ITEMS', 'ITEM', 'RELATED', 'MATERIAL', 'STUFF', 'ETC', 'MISC',
                'ALL', 'SORTS', 'KINDS', 'TYPES', 'VARIOUS', 'GENERAL',
                'ANYTHING', 'EVERYTHING', 'AND', 'OF', 'THE', 'TO', 'DO',
                'WITH', 'IN', 'ON', 'A', 'AN', 'OR', 'MY', 'SOME',
                // This is an ephemera society: every one of these strings
                // could have said EPHEMERA and a third of them did.
                'EPHEMERA'];

/**
 * The bucket of last resort.  Its terms are long -- EPHEMERA is eight
 * characters -- so under a plain longest-wins rule it would beat the specific
 * head it sits beside, and "HEALTH EPHEMERA" would land in General ephemera
 * with a note reading Health.  It is therefore tried only once everything
 * else has failed, whatever the lengths involved.
 */
const CATCH_ALL = 'General ephemera';


// ---------------------------------------------------------------------------

$args = array_slice($argv, 1);
$in   = null;
$out  = '/var/www/import/interest_map.csv';
foreach ($args as $a) {
    if (str_starts_with($a, '--out=')) {
        $out = substr($a, 6);
    } elseif ($in === null) {
        $in = $a;
    }
}
$in ??= '/var/www/import/csv/MemberInterests.csv';

if (!is_readable($in)) {
    exit("Cannot read {$in}\nExport it first with:\n"
       . "  mdb-export Ephemera_BackEnd.accdb MemberInterests > MemberInterests.csv\n");
}

// Count how many members hold each distinct string, so the review file can be
// read most-used first: getting the common ones right matters most.
$held = [];
$rows = 0;
$fh = fopen($in, 'r');
$header = fgetcsv($fh);
$col = array_search('Interest', $header ?: [], true);
if ($col === false) {
    exit("No 'Interest' column in {$in}; found: " . implode(', ', $header ?: []) . "\n");
}
while (($r = fgetcsv($fh)) !== false) {
    $v = trim(preg_replace('/\s+/', ' ', (string) ($r[$col] ?? '')));
    if ($v === '') {
        continue;
    }
    $held[$v] = ($held[$v] ?? 0) + 1;
    $rows++;
}
fclose($fh);

// Longest term first, so a specific head beats a general one -- POSTCARDS
// before CARDS, SHEET MUSIC before MUSIC -- with the catch-all held back to
// the end regardless of length.
$terms = [];
foreach (HEADS as $head => $words) {
    foreach ($words as $w) {
        $terms[] = [$head === CATCH_ALL ? 1 : 0, strlen($w), $w, $head];
    }
}
usort($terms, fn(array $a, array $b): int
    => [$a[0], -$a[1]] <=> [$b[0], -$b[1]]);

/** Title-case a shouted string, leaving initialisms alone. */
function readable(string $s): string
{
    $words = preg_split('/(\s+)/', trim($s), -1, PREG_SPLIT_DELIM_CAPTURE);
    $out = '';
    foreach ($words as $w) {
        if (trim($w) === '') {
            $out .= $w;
            continue;
        }
        $out .= in_array(strtoupper($w), KEEP_AS_IS, true) || !ctype_upper(preg_replace('/[^A-Za-z]/', '', $w) ?: 'a')
            ? $w
            : mb_convert_case(mb_strtolower($w), MB_CASE_TITLE);
    }
    return $out;
}

/** A string with the filler words taken out. */
function unfiller(string $s): string
{
    $kept = array_filter(
        preg_split('/\s+/', trim($s), -1, PREG_SPLIT_NO_EMPTY) ?: [],
        fn(string $w): bool => !in_array(trim($w, " \t-&,/'"), FILLER, true)
    );
    $s = implode(' ', $kept);
    // Removing a word from the middle of "ACF/POW/FUNNY MONEY" leaves the
    // separators either side of the hole; collapse those runs rather than
    // write "Acf/ /Funny Money" into somebody's record.
    // ' $1 ' not '$1 ': keeping only the trailing space gave "Post& Cig Cards".
    $s = preg_replace('#[\s\-&,/]*([\-&,/])[\s\-&,/]*#', ' $1 ', $s);
    return trim(preg_replace('/\s+/', ' ', $s), " \t-&,/");
}

/** Letters and digits only, for comparing a phrase with an interest name. */
function squash(string $s): string
{
    return strtolower(preg_replace('/[^A-Za-z0-9]/', '', $s) ?? '');
}

$result = [];
$stats  = ['mapped' => 0, 'with_note' => 0, 'review' => 0, 'skipped' => 0];
$byHead = [];

foreach ($held as $original => $members) {
    $upper = strtoupper($original);

    if (in_array($upper, NOT_AN_INTEREST, true)) {
        $result[] = [$original, $members, '', '', 'skip: not an interest'];
        $stats['skipped']++;
        continue;
    }

    $head = $note = null;
    foreach ($terms as [, , $term, $h]) {
        // Whole words only, so CARDS does not fire inside CARDED.
        $pattern = '/(?<![A-Z0-9])' . preg_quote($term, '/') . '(?![A-Z0-9])/';
        if (!preg_match($pattern, $upper)) {
            continue;
        }
        $head = $h;

        // What is left once the matched term is removed -- the qualifier, and
        // the whole point of the exercise: "GIPPSLAND POSTCARDS" leaves
        // "GIPPSLAND".
        $note = unfiller((string) preg_replace($pattern, ' ', $upper));

        // Nothing left, which happens two ways and they want opposite
        // treatment.  Either the string really was just the interest name
        // ("POSTCARDS"), where a note would only repeat it; or the matched
        // term WAS the informative part and a broad head swallowed it
        // ("FOOTBALL" under Sport, "MILK BAR ITEMS" under Food and drink),
        // where dropping it would throw away everything the member said.
        // Telling them apart: compare what they wrote with the interest it
        // landed in.
        if ($note === '') {
            $meaningful = unfiller($upper);
            $note = str_contains(squash($h), squash($meaningful)) && $meaningful !== ''
                ? ''
                : $meaningful;
        }
        break;
    }

    if ($head === null) {
        // Nothing recognisable.  The whole string becomes the note and a
        // person picks the interest: better an obvious gap in a review file
        // than a confident guess in the database.
        $result[] = [$original, $members, '', readable($original), 'REVIEW: no interest matched'];
        $stats['review']++;
        continue;
    }

    $result[] = [$original, $members, $head, readable((string) $note), ''];
    $stats['mapped']++;
    if ($note !== '') {
        $stats['with_note']++;
    }
    $byHead[$head] = ($byHead[$head] ?? 0) + $members;
}

// Most-held first, then alphabetically, so review time goes where it counts.
usort($result, fn(array $a, array $b): int => [$b[1], $a[0]] <=> [$a[1], $b[0]]);

$dir = dirname($out);
if (!is_dir($dir)) {
    exit("Output directory {$dir} does not exist.\n");
}
$fh = fopen($out, 'w');
fputcsv($fh, ['Original', 'Members', 'Proposed_Interest', 'Proposed_Note', 'Flag']);
foreach ($result as $r) {
    fputcsv($fh, $r);
}
fclose($fh);
@chmod($out, 0640);

$distinct = count($held);
printf("Read %d links over %d distinct strings from %s\n\n", $rows, $distinct, $in);
printf("  mapped to an interest     %4d  (%d%%)\n", $stats['mapped'],
       $distinct ? (int) round(100 * $stats['mapped'] / $distinct) : 0);
printf("    ...of which keep a note %4d\n", $stats['with_note']);
printf("  need a person             %4d  (%d%%)\n", $stats['review'],
       $distinct ? (int) round(100 * $stats['review'] / $distinct) : 0);
printf("  not an interest at all    %4d\n", $stats['skipped']);

echo "\nProposed interest list, by how many members would hold it:\n";
arsort($byHead);
foreach ($byHead as $head => $n) {
    printf("  %-24s %4d\n", $head, $n);
}
printf("\n  %d interests, down from %d strings.\n", count($byHead), $distinct);

echo "\nWrote {$out}\n";
echo "Read it with the society before importing anything: the interest list is\n";
echo "theirs to settle, and the REVIEW rows need a human.\n";
