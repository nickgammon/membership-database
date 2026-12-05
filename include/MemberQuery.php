<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Turning the member list's filters into a WHERE clause.
 *
 * Extracted so that the member list and the label printer select exactly the
 * same people.  "Print labels for what I am looking at" is the whole point of
 * the labels page, and that promise only holds if there is one definition of
 * what the filters mean.
 */
class MemberQuery
{
    /**
     * The kinds of contact detail the code itself knows about, and what each
     * one makes happen.  A contact type's Kind decides behaviour, so these
     * values are not free text: 'address' is what the label printer looks for
     * and 'email' and 'phone' are the columns on the member list.  The contact
     * types page offers exactly this list.
     */
    public const KINDS = [
        'salutation' => 'Salutation — goes before the name on labels',
        'email'   => 'Email address — feeds email lists',
        'phone'   => 'Phone number — shown in the Phone column',
        'address' => 'Postal address — used for printing labels',
        'date'    => 'Date — checked and stored as a real date',
        'url'     => 'Web address',
        'handle'  => 'Social media name',
        'other'   => 'Something else',
    ];

    public const STATUSES = ['current', 'left', 'all'];
    public const SORTS    = ['name', 'joined', 'left', 'postcode'];


    /** Clean up a status from the query string. */
    public static function status(string $status): string
    {
        return in_array($status, self::STATUSES, true) ? $status : 'current';
    }


    /**
     * The group ids asked for, from the request.
     *
     * Accepts group[]=5&group[]=7 and also a bare group=5, so that links and
     * bookmarks made before several groups could be chosen still work.  Ids
     * that no longer exist are dropped, which keeps the tick boxes, the
     * description and the query agreeing with each other after a group has
     * been deleted.
     */
    public static function groupIds(): array
    {
        $raw = $_GET['group'] ?? $_POST['group'] ?? null;
        if ($raw === null || $raw === '' || $raw === []) {
            return [];
        }

        $wanted = [];
        foreach (is_array($raw) ? $raw : [$raw] as $value) {
            if (is_scalar($value) && preg_match('/^\d+$/', (string) $value)) {
                $wanted[] = (int) $value;
            }
        }
        if (!$wanted) {
            return [];
        }
        $wanted = array_values(array_unique($wanted));

        $real = array_map('intval', Database::fetchList(
            'SELECT `Group_ID` FROM `' . GROUP_TABLE . '`
              WHERE `Group_ID` IN (' . implode(', ', array_fill(0, count($wanted), '?')) . ')',
            $wanted
        ));

        return array_values(array_intersect($wanted, $real));
    }


    /**
     * The category, interest and skill asked for, as an array to pass to
     * where(), describe() and selectionParams().
     *
     * Category is a single choice; interests and skills are lists combined
     * with any or all, exactly as the groups are, because a mailout to
     * everybody interested in paintings or drawings is one selection.
     */
    public static function extraFilters(): array
    {
        $out = [];

        $paid = $_GET['paid'] ?? $_POST['paid'] ?? '';
        if ($paid === 'paid' || $paid === 'unpaid') {
            $out['paid'] = $paid;
        }

        // Whether they can be reached at all.  Two independent questions:
        // "has an email address" and "has somewhere to post to", because
        // "email them, post to the rest" is two selections of one list.
        //
        // The negative of the email one is the long-standing noemail=1, which
        // the email list and the label printer already pass to each other, so
        // this reads only the positive.  One spelling per question.
        if (($_GET['email'] ?? $_POST['email'] ?? '') === 'yes') {
            $out['email'] = 'yes';
        }

        $post = $_GET['post'] ?? $_POST['post'] ?? '';
        if ($post === 'yes' || $post === 'no') {
            $out['post'] = $post;
        }

        $category = $_GET['category'] ?? $_POST['category'] ?? null;
        if ($category === 'none') {
            $out['category'] = 'none';
        } elseif (is_scalar($category) && preg_match('/^\d+$/', (string) $category)) {
            $out['category'] = (int) $category;
        }

        // Interests and skills are chosen the same way groups are: several at
        // once, combined with any or all.  A mailout to everybody interested
        // in paintings or drawings is one selection, not two.  A bare
        // interest=2 is still understood, so links from the interests page
        // and older bookmarks keep working.
        foreach (['interest' => INTEREST_TABLE, 'skill' => SKILL_TABLE] as $name => $table) {
            $raw = $_GET[$name] ?? $_POST[$name] ?? null;
            $ids = [];
            foreach (is_array($raw) ? $raw : [$raw] as $v) {
                if (is_scalar($v) && preg_match('/^\d+$/', (string) $v)) {
                    $ids[] = (int) $v;
                }
            }
            $ids = array_values(array_unique($ids));

            if ($ids) {
                // Drop ids that no longer exist, so the tick boxes, the
                // heading and the query keep agreeing after a deletion.
                $key  = $name === 'interest' ? 'Interest_ID' : 'Skill_ID';
                $real = array_map('intval', Database::fetchList(
                    'SELECT `' . $key . '` FROM `' . $table . '`
                      WHERE `' . $key . '` IN (' . implode(',', array_fill(0, count($ids), '?')) . ')',
                    $ids
                ));
                $ids = array_values(array_intersect($ids, $real));
            }

            if ($ids) {
                $out[$name] = $ids;
                $mode = $_GET[$name . 'match'] ?? $_POST[$name . 'match'] ?? '';
                $out[$name . 'match'] = $mode === 'all' ? 'all' : 'any';
            }
        }

        // The words a member wrote against an interest of theirs.  This is
        // where most of what the register actually knows about collecting
        // lives -- "Cadbury", "Gippsland", "Norman Lindsay" are details, not
        // interests -- so without this filter the field would be decorative
        // and the question the membership secretary gets asked most, who
        // collects X, would have no answer.
        //
        // One substring, not split into words like `q` is: these are short
        // phrases and "beer bottle" should not also match a note saying beer
        // somewhere and bottle somewhere else.
        $detail = $_GET['interestdetail'] ?? $_POST['interestdetail'] ?? '';
        if (is_scalar($detail) && trim((string) $detail) !== '') {
            $out['interestdetail'] = trim((string) $detail);
        }

        return $out;
    }


    /** Whether to keep only members an email cannot reach. */
    public static function noEmailOnly(): bool
    {
        // Two spellings, one reader.  noemail=1 is the long-standing one that
        // the email list and the label printer pass to each other; email=no is
        // what the member list's Email dropdown submits, so that one control
        // can offer "has one" and "has none" without a second parameter
        // meaning the same thing as the first.
        $raw = $_GET['noemail'] ?? $_POST['noemail'] ?? '';
        if (is_scalar($raw) && (string) $raw !== '' && (string) $raw !== '0') {
            return true;
        }

        return ($_GET['email'] ?? $_POST['email'] ?? '') === 'no';
    }


    /** Whether the chosen groups are combined with or or and. */
    public static function groupMatch(string $value = ''): string
    {
        if ($value === '') {
            $value = is_string($_GET['groupmatch'] ?? null) ? $_GET['groupmatch']
                   : (string) ($_POST['groupmatch'] ?? '');
        }
        return $value === 'all' ? 'all' : 'any';
    }


    /**
     * The selection as query-string parameters, for carrying it from the
     * member list to the label printer and the email list.
     */
    public static function selectionParams(string $query, array $groupIds,
                                            string $status, string $groupMatch = 'any',
                                            bool $noEmailOnly = false,
                                            array $extra = []): array
    {
        $params = [];
        if ($noEmailOnly) { $params['noemail'] = 1; }
        if (in_array($extra['paid'] ?? null, ['paid', 'unpaid'], true)) {
            $params['paid'] = $extra['paid'];
        }
        if (($extra['email'] ?? null) === 'yes') { $params['email'] = 'yes'; }
        if (in_array($extra['post'] ?? null, ['yes', 'no'], true)) {
            $params['post'] = $extra['post'];
        }
        if (($extra['category'] ?? null) === 'none' || is_int($extra['category'] ?? null)) {
            $params['category'] = $extra['category'];
        }
        foreach (['interest', 'skill'] as $name) {
            $ids = $extra[$name] ?? [];
            if (!is_array($ids) || !$ids) {
                continue;
            }
            $params[$name] = $ids;
            if (count($ids) > 1 && ($extra[$name . 'match'] ?? 'any') === 'all') {
                $params[$name . 'match'] = 'all';
            }
        }
        if (is_string($extra['interestdetail'] ?? null) && $extra['interestdetail'] !== '') {
            $params['interestdetail'] = $extra['interestdetail'];
        }
        if ($query !== '')   { $params['q'] = $query; }
        if ($groupIds)       { $params['group'] = $groupIds; }
        if (count($groupIds) > 1 && $groupMatch === 'all') { $params['groupmatch'] = 'all'; }
        if ($status !== 'current') { $params['status'] = $status; }
        return $params;
    }


    /**
     * The whole selection as hidden form fields.
     *
     * The label and email pages each have their own form, and anything the
     * selection contains that the form does not carry is silently dropped on
     * submission — printing labels for "everyone interested in stamps" would
     * quietly print them for everybody.  That has now been the same fault
     * three times, so the fields are generated from selectionParams() rather
     * than listed by hand on each page, and a filter added later is carried
     * everywhere without anybody remembering to do it.
     *
     * $except names the parameters the page has a visible control for, which
     * must not also appear as a hidden field: two inputs of one name would
     * leave an unticked box unable to turn its filter off.
     */
    public static function selectionHiddenFields(string $query, array $groupIds, string $status,
                                                  string $groupMatch = 'any', bool $noEmailOnly = false,
                                                  array $extra = [], array $except = []): string
    {
        $params = self::selectionParams($query, $groupIds, $status, $groupMatch, $noEmailOnly, $extra);

        $html = '';
        foreach ($params as $name => $value) {
            if (in_array($name, $except, true)) {
                continue;
            }
            foreach ((array) $value as $one) {
                $html .= '<input type="hidden" name="' . he($name)
                       . (is_array($value) ? '[]' : '') . '" value="' . he((string) $one) . '">' . "\n";
            }
        }

        // The page needs q and status even when they are at their defaults,
        // because selectionParams() leaves those out of a URL for tidiness.
        if (!isset($params['q']) && !in_array('q', $except, true)) {
            $html .= '<input type="hidden" name="q" value="' . he($query) . '">' . "\n";
        }
        if (!isset($params['status']) && !in_array('status', $except, true)) {
            $html .= '<input type="hidden" name="status" value="' . he($status) . '">' . "\n";
        }

        return $html;
    }


    /** Clean up a sort order from the query string. */
    public static function sort(string $sort, string $default = 'name'): string
    {
        return in_array($sort, self::SORTS, true) ? $sort : $default;
    }


    /**
     * The ORDER BY that puts members in the order a person reads them: by
     * name, as the name is actually shown.
     *
     * It cannot be `Family_Name, Given_Name`, which is what every page used
     * to say.  An institutional member has no personal name at all -- their
     * name lives in `Organisation` -- so all fourteen of them tied on an
     * empty family name and came out in whatever order the engine felt like,
     * which was primary-key order: the Narracan Historical Society of Gippsland
     * ahead of the Beaumaris Philatelic Society.  Sorting on the name that is displayed
     * puts each organisation under its own letter, among the surnames, which
     * is where somebody looking for it will go.
     *
     * The leading test pushes a member with no name of any kind to the end.
     * There is one in the imported register, and an empty sort key would
     * otherwise park it at the top of the first page for ever.
     *
     * One definition, used by the list, the label printer and the email
     * list, so the three cannot drift into disagreeing about the order the
     * same selection comes out in.
     */
    public static function nameOrder(string $alias = 'm'): string
    {
        $name = "COALESCE(NULLIF(`$alias`.`Family_Name`, ''), `$alias`.`Organisation`, '')";

        return "($name = ''), $name, `$alias`.`Given_Name`";
    }


    /**
     * Build the WHERE clause for the member table aliased as m, appending the
     * bound values to $params.
     *
     * Each search word must match somewhere about the member — their name,
     * their organisation, their notes, or any one of their contact details
     * — so "smith kew" finds the Smith who lives in Kew.  Words are ANDed;
     * a word matching a different field from its neighbour is fine.
     *
     * Interests, skills and groups are deliberately NOT searched here.
     * Each has its own tick boxes, and folding them in would make a search
     * for "volunteer" quietly return everybody in the Volunteer group
     * alongside the member whose notes mention volunteering.  Nor are the
     * free-text notes beside an interest, for the same reason: they have
     * their own box, `interestdetail`, which says what it is searching.
     */
    public static function where(string $query, array $groupIds, string $status,
                                 array &$params, string $groupMatch = 'any',
                                 bool $noEmailOnly = false, array $extra = []): string
    {
        $where  = ['1'];
        $params = [];

        if ($status === 'current') {
            $where[] = 'm.`Date_Left` IS NULL';
        } elseif ($status === 'left') {
            $where[] = 'm.`Date_Left` IS NOT NULL';
        }

        if ($groupIds) {
            if ($groupMatch === 'all') {
                // In every one of them: one EXISTS each, ANDed together.
                foreach ($groupIds as $gid) {
                    $where[] = 'EXISTS (SELECT 1 FROM `' . MEMBER_GROUP_TABLE . '` mg
                                         WHERE mg.`Member_ID` = m.`Member_ID`
                                           AND mg.`Group_ID` = ?)';
                    $params[] = $gid;
                }
            } else {
                // In any of them.  One EXISTS with an IN list rather than a
                // join, so a member in three of the chosen groups still yields
                // one row instead of three.
                $holes = implode(', ', array_fill(0, count($groupIds), '?'));
                $where[] = 'EXISTS (SELECT 1 FROM `' . MEMBER_GROUP_TABLE . '` mg
                                     WHERE mg.`Member_ID` = m.`Member_ID`
                                       AND mg.`Group_ID` IN (' . $holes . '))';
                foreach ($groupIds as $gid) {
                    $params[] = $gid;
                }
            }
        }

        // Payment status, from Paid_Until against today.
        //
        // The date is bound from PHP rather than compared with CURDATE(),
        // because the database server's idea of today is its own: on shared
        // hosting it is quite likely to be UTC while the application works in
        // Melbourne time, and a membership that lapses a few hours early is
        // the sort of thing nobody notices until they are chasing the wrong
        // person.
        //
        // A member with no Paid_Until at all counts as not paid.  Most of an
        // imported register will arrive that way, and "not paid" is read as
        // "not known to be paid" — which is who you want in front of you when
        // chasing renewals.
        $paid = $extra['paid'] ?? null;
        if ($paid === 'paid') {
            $where[] = 'm.`Paid_Until` IS NOT NULL AND m.`Paid_Until` >= ?';
            $params[] = date('Y-m-d');
        } elseif ($paid === 'unpaid') {
            $where[] = '(m.`Paid_Until` IS NULL OR m.`Paid_Until` < ?)';
            $params[] = date('Y-m-d');
        }

        // Member category.  The string 'none' is a real choice — "who has not
        // been given a category yet" is a question worth asking of imported
        // data — so it is distinct from the parameter being absent.
        $category = $extra['category'] ?? null;
        if ($category === 'none') {
            $where[] = 'm.`Category_ID` IS NULL';
        } elseif (is_int($category)) {
            $where[] = 'm.`Category_ID` = ?';
            $params[] = $category;
        }

        // Interests and skills, each combined with any or all, exactly as the
        // groups are.  Any-of is one EXISTS with an IN list rather than a
        // join, so a member holding three of the chosen interests still
        // yields one row; all-of is one EXISTS each, ANDed.
        foreach ([
            'interest' => [MEMBER_INTEREST_TABLE, 'Interest_ID'],
            'skill'    => [MEMBER_SKILL_TABLE,    'Skill_ID'],
        ] as $name => [$linkTable, $keyColumn]) {
            $wanted = $extra[$name] ?? [];
            if (!is_array($wanted) || !$wanted) {
                continue;
            }

            if (($extra[$name . 'match'] ?? 'any') === 'all') {
                foreach ($wanted as $id) {
                    $where[] = 'EXISTS (SELECT 1 FROM `' . $linkTable . '` l
                                         WHERE l.`Member_ID` = m.`Member_ID`
                                           AND l.`' . $keyColumn . '` = ?)';
                    $params[] = $id;
                }
            } else {
                $holes = implode(', ', array_fill(0, count($wanted), '?'));
                $where[] = 'EXISTS (SELECT 1 FROM `' . $linkTable . '` l
                                     WHERE l.`Member_ID` = m.`Member_ID`
                                       AND l.`' . $keyColumn . '` IN (' . $holes . '))';
                foreach ($wanted as $id) {
                    $params[] = $id;
                }
            }
        }

        // The free-text note against an interest.  Its own EXISTS, narrowed to
        // the chosen interests when there are any, so "Postcards" plus
        // "Gippsland" means one interest row that is both -- rather than a
        // member who collects postcards and has written Gippsland against
        // something else entirely.
        //
        // Deliberately not folded into the per-interest tests above: with
        // interestmatch=all that would read as "every chosen interest mentions
        // Gippsland", which is not a question anybody asks.
        $detail = $extra['interestdetail'] ?? null;
        if (is_string($detail) && $detail !== '') {
            $sql = 'EXISTS (SELECT 1 FROM `' . MEMBER_INTEREST_TABLE . '` d
                             WHERE d.`Member_ID` = m.`Member_ID`
                               AND d.`Detail` LIKE ?';
            $chosen = $extra['interest'] ?? [];
            if (is_array($chosen) && $chosen) {
                $sql .= ' AND d.`Interest_ID` IN ('
                      . implode(', ', array_fill(0, count($chosen), '?')) . ')';
            }
            $where[] = $sql . ')';
            $params[] = '%' . self::escapeLike($detail) . '%';
            if (is_array($chosen) && $chosen) {
                foreach ($chosen as $cid) {
                    $params[] = $cid;
                }
            }
        }

        // Members an email cannot reach.  The point of it is to label exactly
        // the people a mailing missed, so that posting the newsletter does not
        // also post it to everybody who already had it by email.
        if ($noEmailOnly) {
            $where[] = 'NOT ' . self::hasContact('email');
        }

        // The other side of the same question, and the same for a postal
        // address.  "Has somewhere to post to" is defined exactly as the label
        // printer defines it, so the summary's count and the number of labels
        // that come out of the printer agree.
        if (($extra['email'] ?? null) === 'yes') {
            $where[] = self::hasContact('email');
        }

        $post = $extra['post'] ?? null;
        if ($post === 'yes') {
            $where[] = self::hasContact('address');
        } elseif ($post === 'no') {
            $where[] = 'NOT ' . self::hasContact('address');
        }

        foreach (preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $like = '%' . self::escapeLike($word) . '%';
            $where[] = '(m.`Given_Name` LIKE ? OR m.`Family_Name` LIKE ?
                         OR m.`Organisation` LIKE ? OR m.`Notes` LIKE ?
                         OR EXISTS (SELECT 1 FROM `' . CONTACT_TABLE . '` c
                                     WHERE c.`Member_ID` = m.`Member_ID` AND c.`Contact` LIKE ?))';
            array_push($params, $like, $like, $like, $like, $like);
        }

        return implode("\n       AND ", $where);
    }


    /**
     * A search term with the LIKE wildcards made literal, so that somebody
     * searching for "50%" does not match everybody.
     *
     * One definition rather than the same str_replace written at each call
     * site: there are two now, and the second was added without noticing the
     * first for long enough to be worth preventing.
     */
    private static function escapeLike(string $term): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term);
    }


    /**
     * A one-line description of the current selection, for page headings and
     * the label sheet's title.
     */
    public static function describe(string $query, array $groupIds, string $status,
                                     string $groupMatch = 'any', bool $noEmailOnly = false,
                                     array $extra = []): string
    {
        $parts = [];

        $parts[] = match ($status) {
            'left'  => 'former members',
            'all'   => 'all members',
            default => 'current members',
        };

        if ($groupIds) {
            $names = Database::fetchList(
                'SELECT `Name` FROM `' . GROUP_TABLE . '`
                  WHERE `Group_ID` IN (' . implode(', ', array_fill(0, count($groupIds), '?')) . ')
                  ORDER BY `Name`',
                $groupIds
            );
            if ($names) {
                // "in Volunteer or Newsletter contributor" reads as the filter
                // actually behaves, which matters on a label sheet heading.
                $last = array_pop($names);
                $joiner = $groupMatch === 'all' ? ' and ' : ' or ';
                $parts[] = 'in ' . ($names ? implode(', ', $names) . $joiner . $last : $last);
            }
        }

        if (($extra['paid'] ?? null) === 'paid') {
            $parts[] = 'paid up';
        } elseif (($extra['paid'] ?? null) === 'unpaid') {
            $parts[] = 'not paid up';
        }

        $category = $extra['category'] ?? null;
        if ($category === 'none') {
            $parts[] = 'with no category';
        } elseif (is_int($category)) {
            $name = Database::fetchColumn(
                'SELECT `Name` FROM `' . CATEGORY_TABLE . '` WHERE `Category_ID` = ?', [$category]);
            if ($name !== null) {
                $parts[] = 'in category ' . $name;
            }
        }

        foreach (['interest' => INTEREST_TABLE, 'skill' => SKILL_TABLE] as $name => $table) {
            $ids = $extra[$name] ?? [];
            if (!is_array($ids) || !$ids) {
                continue;
            }
            $key = $name === 'interest' ? 'Interest_ID' : 'Skill_ID';
            $names = Database::fetchList(
                'SELECT `Name` FROM `' . $table . '`
                  WHERE `' . $key . '` IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')
                  ORDER BY `Name`',
                $ids
            );
            if (!$names) {
                continue;
            }
            // "interested in Paintings or Drawings" reads as the filter
            // behaves, which matters on a label-sheet heading.
            $last   = array_pop($names);
            $joiner = ($extra[$name . 'match'] ?? 'any') === 'all' ? ' and ' : ' or ';
            $list   = $names ? implode(', ', $names) . $joiner . $last : $last;
            $parts[] = ($name === 'interest' ? 'interested in ' : 'skilled in ') . $list;
        }

        if (is_string($extra['interestdetail'] ?? null) && $extra['interestdetail'] !== '') {
            $parts[] = 'whose interest notes mention "' . $extra['interestdetail'] . '"';
        }

        if ($noEmailOnly) {
            $parts[] = 'with no email address';
        }

        if (($extra['email'] ?? null) === 'yes') {
            $parts[] = 'with an email address';
        }

        if (($extra['post'] ?? null) === 'yes') {
            $parts[] = 'with a postal address';
        } elseif (($extra['post'] ?? null) === 'no') {
            $parts[] = 'with no postal address';
        }

        if ($query !== '') {
            $parts[] = 'matching "' . $query . '"';
        }

        return ucfirst(implode(', ', $parts));
    }


    /**
     * The sub-select that picks one member's best postal address.
     *
     * The contact type's Sort_Order comes FIRST, before the Preferred tick.
     * That is deliberate and was once the other way round, which was a bug:
     * Preferred is auto-elected as whichever entry of a kind was recorded
     * first, so a member whose street address was typed in before their postal
     * one had the street address printed on the label.  Type precedence is the
     * thing an editor can see and set — Postal address is seeded ahead of
     * Street address on the contact types page — whereas the tick is a
     * side-effect of data entry order.  No type name is hard-coded, so a
     * society that adds its own address types only has to place them in the
     * order it wants.  Preferred still decides between two entries of the
     * SAME type, which is what it is good for.
     */
    /**
     * Whether a member has a usable contact detail of one kind: present, and
     * not just whitespace.
     *
     * One definition, so that "has an email address" is exactly the
     * complement of "has no email address" rather than nearly so.  A row
     * holding only spaces is not a way of reaching anybody.
     */
    private static function hasContact(string $kind): string
    {
        return 'EXISTS (SELECT 1
                          FROM `' . CONTACT_TABLE . '` c
                          JOIN `' . CONTACT_TYPE_TABLE . '` t
                            ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
                         WHERE c.`Member_ID` = m.`Member_ID`
                           AND t.`Kind` = \'' . $kind . '\'
                           AND TRIM(c.`Contact`) <> \'\')';
    }


    public static function addressSubselect(): string
    {
        return '(SELECT c.`Contact`
                   FROM `' . CONTACT_TABLE . '` c
                   JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
                  WHERE c.`Member_ID` = m.`Member_ID` AND t.`Kind` = \'address\'
                  ORDER BY t.`Sort_Order`, c.`Preferred` DESC, c.`Contact_ID`
                  LIMIT 1)';
    }


    /**
     * The sub-select that picks one member's salutation.
     *
     * Same shape and ordering as addressSubselect(): the contact type's own
     * order decides first, so a society with both "Salutation" and "Title"
     * controls which wins by reordering them, and the Preferred tick only
     * breaks a tie between two entries of the same type.
     */
    public static function salutationSubselect(): string
    {
        return '(SELECT c.`Contact`
                   FROM `' . CONTACT_TABLE . '` c
                   JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
                  WHERE c.`Member_ID` = m.`Member_ID` AND t.`Kind` = \'salutation\'
                  ORDER BY t.`Sort_Order`, c.`Preferred` DESC, c.`Contact_ID`
                  LIMIT 1)';
    }


    /**
     * The postcode in a free-text address: the last four-digit number in it.
     * Australian postcodes are always four digits and always last, so this is
     * reliable for local addresses and simply finds nothing for overseas ones,
     * which then sort together at the end.
     */
    public static function postcodeOf(?string $address): string
    {
        if ($address === null || $address === '') {
            return '';
        }
        if (preg_match_all('/\b(\d{4})\b/', $address, $m)) {
            return end($m[1]);
        }
        return '';
    }


    /**
     * The lines that go on a label for one member: who they are, then where
     * they live.
     */
    public static function labelBlock(array $member): array
    {
        $lines = [];

        $name = trim(($member['Given_Name'] ?? '') . ' ' . ($member['Family_Name'] ?? ''));
        $org  = trim((string) ($member['Organisation'] ?? ''));

        // "Dr John Smith".  Only in front of a person's name: a salutation on
        // an institutional member, which has no personal name at all, would
        // read as nonsense.
        $salutation = trim((string) ($member['Salutation'] ?? ''));
        if ($salutation !== '' && $name !== '') {
            $name = $salutation . ' ' . $name;
        }

        if ($name !== '') {
            $lines[] = $name;
            if ($org !== '' && $org !== $name) {
                $lines[] = $org;
            }
        } elseif ($org !== '') {
            $lines[] = $org;
        }

        foreach (preg_split('/\r\n|\r|\n/', (string) ($member['Address'] ?? '')) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return $lines;
    }
}
