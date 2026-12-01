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
    public static function where(string $query, ?int $groupId, string $status, array &$params): string
    {
        $where  = ['1'];
        $params = [];

        if ($status === 'current') {
            $where[] = 'm.`Date_Left` IS NULL';
        } elseif ($status === 'left') {
            $where[] = 'm.`Date_Left` IS NOT NULL';
        }

        if ($groupId !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM `' . MEMBER_GROUP_TABLE . '` mg
                                 WHERE mg.`Member_ID` = m.`Member_ID` AND mg.`Group_ID` = ?)';
            $params[] = $groupId;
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
    public static function describe(string $query, ?int $groupId, string $status): string
    {
        $parts = [];

        $parts[] = match ($status) {
            'left'  => 'former members',
            'all'   => 'all members',
            default => 'current members',
        };

        if ($groupId !== null) {
            $name = Database::fetchColumn(
                'SELECT `Name` FROM `' . GROUP_TABLE . '` WHERE `Group_ID` = ?', [$groupId]
            );
            if ($name !== null) {
                $parts[] = 'in ' . $name;
            }
        }

        if ($query !== '') {
            $parts[] = 'matching "' . $query . '"';
        }

        return ucfirst(implode(', ', $parts));
    }


    /**
     * The sub-select that picks one member's best postal address.
     *
     * Ordering by Preferred first honours an explicit choice; then by the
     * contact type's Sort_Order, which is why Postal address is seeded ahead
     * of Street address — a postal address is the right one to post to.  No
     * type name is hard-coded, so a society that adds its own address types
     * only has to place them in the order it wants.
     */
    public static function addressSubselect(): string
    {
        return '(SELECT c.`Contact`
                   FROM `' . CONTACT_TABLE . '` c
                   JOIN `' . CONTACT_TYPE_TABLE . '` t ON t.`Contact_Type_ID` = c.`Contact_Type_ID`
                  WHERE c.`Member_ID` = m.`Member_ID` AND t.`Kind` = \'address\'
                  ORDER BY c.`Preferred` DESC, t.`Sort_Order`, c.`Contact_ID`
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
