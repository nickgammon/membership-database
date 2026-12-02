<?php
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


    /** Whether to keep only members an email cannot reach. */
    public static function noEmailOnly(): bool
    {
        $raw = $_GET['noemail'] ?? $_POST['noemail'] ?? '';
        return is_scalar($raw) && (string) $raw !== '' && (string) $raw !== '0';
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
                                            bool $noEmailOnly = false): array
    {
        $params = [];
        if ($noEmailOnly) { $params['noemail'] = 1; }
        if ($query !== '')   { $params['q'] = $query; }
        if ($groupIds)       { $params['group'] = $groupIds; }
        if (count($groupIds) > 1 && $groupMatch === 'all') { $params['groupmatch'] = 'all'; }
        if ($status !== 'current') { $params['status'] = $status; }
        return $params;
    }


    /** Clean up a sort order from the query string. */
    public static function sort(string $sort, string $default = 'name'): string
    {
        return in_array($sort, self::SORTS, true) ? $sort : $default;
    }


    /**
     * Build the WHERE clause for the member table aliased as m, appending the
     * bound values to $params.
     *
     * Each search word must match somewhere about the member — their name,
     * their organisation, or any one of their contact details — so "smith kew"
     * finds the Smith who lives in Kew.  Words are ANDed; a word matching a
     * different field from its neighbour is fine.
     */
    public static function where(string $query, array $groupIds, string $status,
                                 array &$params, string $groupMatch = 'any',
                                 bool $noEmailOnly = false): string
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

        // Members an email cannot reach.  The point of it is to label exactly
        // the people a mailing missed, so that posting the newsletter does not
        // also post it to everybody who already had it by email.
        if ($noEmailOnly) {
            $where[] = 'NOT EXISTS (SELECT 1
                                      FROM `' . CONTACT_TABLE . '` c
                                      JOIN `' . CONTACT_TYPE_TABLE . '` t
                                        ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
                                     WHERE c.`Member_ID` = m.`Member_ID`
                                       AND t.`Kind` = \'email\'
                                       AND TRIM(c.`Contact`) <> \'\')';
        }

        foreach (preg_split('/\s+/', $query, -1, PREG_SPLIT_NO_EMPTY) as $word) {
            // Escape the LIKE wildcards so a member searching for "50%" does
            // not match everybody.
            $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $word) . '%';
            $where[] = '(m.`Given_Name` LIKE ? OR m.`Family_Name` LIKE ? OR m.`Organisation` LIKE ?
                         OR EXISTS (SELECT 1 FROM `' . CONTACT_TABLE . '` c
                                     WHERE c.`Member_ID` = m.`Member_ID` AND c.`Contact` LIKE ?))';
            array_push($params, $like, $like, $like, $like);
        }

        return implode("\n       AND ", $where);
    }


    /**
     * A one-line description of the current selection, for page headings and
     * the label sheet's title.
     */
    public static function describe(string $query, array $groupIds, string $status,
                                     string $groupMatch = 'any', bool $noEmailOnly = false): string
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
                  ORDER BY `Sort_Order`, `Name`',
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

        if ($noEmailOnly) {
            $parts[] = 'with no email address';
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
