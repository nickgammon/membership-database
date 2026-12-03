<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Interests and skills: two reference lists a member can hold any number of.
 *
 * They are the same shape — a name table and a link table — so they are
 * described here as data and handled by one set of operations, rather than
 * written out twice and left to drift apart. Adding a third such list (say
 * "Languages") is an entry in KINDS, a schema file, and nothing else.
 *
 * They are NOT folded into one table with a type column: the society
 * maintains them separately, and a skill is not an interest that happens to
 * be flagged. Keeping them apart also keeps the foreign keys honest.
 *
 * Groups are deliberately not handled here. They look similar but carry the
 * Grants_Login flag and the self-lockout guards that go with it, so they have
 * their own page where that logic is visible.
 */
class MemberTags
{
    /**
     * Each kind, with the tables behind it and the words to show.
     * `table` and `link` are filled in at run time from the configured prefix.
     */
    public static function kinds(): array
    {
        return [
            'interest' => [
                'table'    => INTEREST_TABLE,
                'link'     => MEMBER_INTEREST_TABLE,
                'key'      => 'Interest_ID',
                'one'      => 'interest',
                'many'     => 'interests',
                'heading'  => 'Interests',
                'blurb'    => 'What members collect or care about. A member may have any number, '
                            . 'and the member list can be searched by one.',
            ],
            'skill' => [
                'table'    => SKILL_TABLE,
                'link'     => MEMBER_SKILL_TABLE,
                'key'      => 'Skill_ID',
                'one'      => 'skill',
                'many'     => 'skills',
                'heading'  => 'Skills',
                'blurb'    => 'What members can help with. A member may have any number, '
                            . 'and the member list can be searched by one.',
            ],
        ];
    }


    /** One kind by name, or null if it is not one of ours. */
    public static function kind(string $name): ?array
    {
        return self::kinds()[$name] ?? null;
    }


    /**
     * Every entry in a kind's reference list, alphabetically.
     *
     * The tick boxes that use this are a list to find a name in by eye, so
     * the curated Sort_Order is no help; tags.php keeps it, through
     * allWithCounts() below, being the page where it is set.
     */
    public static function all(string $name): array
    {
        $k = self::kind($name);
        return $k === null ? [] : Database::fetchAll(
            'SELECT * FROM `' . $k['table'] . '` ORDER BY `Name`'
        );
    }


    /** The same, with a count of how many members hold each. */
    public static function allWithCounts(string $name): array
    {
        $k = self::kind($name);
        if ($k === null) {
            return [];
        }
        return Database::fetchAll(
            'SELECT r.*,
                    (SELECT COUNT(*) FROM `' . $k['link'] . '` l
                      WHERE l.`' . $k['key'] . '` = r.`' . $k['key'] . '`) AS `Used`
               FROM `' . $k['table'] . '` r
              ORDER BY r.`Sort_Order`, r.`Name`'
        );
    }


    public static function find(string $name, ?int $id): ?array
    {
        $k = self::kind($name);
        if ($k === null || $id === null) {
            return null;
        }
        return Database::fetchOne(
            'SELECT * FROM `' . $k['table'] . '` WHERE `' . $k['key'] . '` = ?', [$id]
        );
    }


    /** The ids a member holds. */
    public static function forMember(string $name, int $memberId): array
    {
        $k = self::kind($name);
        return $k === null ? [] : array_map('intval', Database::fetchList(
            'SELECT `' . $k['key'] . '` FROM `' . $k['link'] . '` WHERE `Member_ID` = ?',
            [$memberId]
        ));
    }


    /** The names a member holds, in display order. */
    public static function namesForMember(string $name, int $memberId): array
    {
        $k = self::kind($name);
        return $k === null ? [] : Database::fetchList(
            'SELECT r.`Name`
               FROM `' . $k['link'] . '` l
               JOIN `' . $k['table'] . '` r ON r.`' . $k['key'] . '` = l.`' . $k['key'] . '`
              WHERE l.`Member_ID` = ?
              ORDER BY r.`Sort_Order`, r.`Name`',
            [$memberId]
        );
    }


    /**
     * The names held by each of several members, keyed by member id — one
     * query for a whole page of members rather than one each.
     */
    public static function namesForMembers(string $name, array $memberIds): array
    {
        $k = self::kind($name);
        if ($k === null || !$memberIds) {
            return [];
        }
        $holes = implode(',', array_fill(0, count($memberIds), '?'));
        $out = [];
        foreach (Database::fetchAll(
            'SELECT l.`Member_ID`, r.`Name`
               FROM `' . $k['link'] . '` l
               JOIN `' . $k['table'] . '` r ON r.`' . $k['key'] . '` = l.`' . $k['key'] . '`
              WHERE l.`Member_ID` IN (' . $holes . ')
              ORDER BY r.`Sort_Order`, r.`Name`',
            $memberIds
        ) as $row) {
            $out[(int) $row['Member_ID']][] = $row['Name'];
        }
        return $out;
    }


    /**
     * Replace a member's entries with exactly the ids given, ignoring any that
     * are not real so a tampered form cannot create dangling links.
     */
    /**
     * Set which of these a member has, and return how many rows changed.
     *
     * $wasIds is what the form had ticked when it loaded.  Given it, only this
     * editor's own ticks and un-ticks are applied, so an interest somebody
     * else added while the form was open survives rather than being removed
     * again by a form that never knew about it.  Given null, the submitted set
     * replaces whatever is there, which is the old behaviour and the right one
     * for a caller with no form behind it.
     */
    public static function save(string $name, int $memberId, array $wantIds,
                                ?array $wasIds = null): int
    {
        $k = self::kind($name);
        if ($k === null) {
            return 0;
        }

        $valid = array_map('intval', Database::fetchList(
            'SELECT `' . $k['key'] . '` FROM `' . $k['table'] . '`'
        ));
        $want = array_values(array_intersect(array_map('intval', $wantIds), $valid));
        $have = self::forMember($name, $memberId);
        $was  = $wasIds === null ? null : array_map('intval', $wasIds);

        $wantAdded   = $was === null ? $want : array_diff($want, $was);
        $wantRemoved = $was === null ? $have : array_diff($was, $want);

        $toAdd    = array_diff($wantAdded, $have);
        $toRemove = array_diff(array_intersect($wantRemoved, $have), $want);
        $changed  = 0;

        foreach ($toAdd as $add) {
            Database::insert($k['link'], [
                'Member_ID'     => $memberId,
                $k['key']       => $add,
                'Creation_Date' => nowSql(),
                'Created_By'    => Auth::memberId(),
                'Created_IP'    => clientIp(),
            ]);
            $changed++;
        }

        foreach ($toRemove as $remove) {
            Database::delete(
                $k['link'], '`Member_ID` = ? AND `' . $k['key'] . '` = ?', [$memberId, $remove]
            );
            $changed++;
        }

        return $changed;
    }


    /** How many members hold this entry. */
    public static function useCount(string $name, int $id): int
    {
        $k = self::kind($name);
        return $k === null ? 0
            : Database::count($k['link'], '`' . $k['key'] . '` = ?', [$id]);
    }


    /** A few of the members holding it, as links, for an explanatory message. */
    public static function memberNames(string $name, int $id, int $limit = 6): string
    {
        $k = self::kind($name);
        if ($k === null) {
            return '';
        }
        $rows = Database::fetchAll(
            'SELECT m.`Member_ID`, m.`Given_Name`, m.`Family_Name`, m.`Organisation`
               FROM `' . $k['link'] . '` l
               JOIN `' . MEMBER_TABLE . '` m ON m.`Member_ID` = l.`Member_ID`
              WHERE l.`' . $k['key'] . '` = ?
              ORDER BY m.`Family_Name`, m.`Given_Name`
              LIMIT ' . (int) ($limit + 1),
            [$id]
        );
        $names = [];
        foreach (array_slice($rows, 0, $limit) as $m) {
            $n = trim($m['Given_Name'] . ' ' . $m['Family_Name']) ?: (string) $m['Organisation'];
            $names[] = '<a href="member.php?id=' . (int) $m['Member_ID'] . '">' . he($n) . '</a>';
        }
        return implode(', ', $names) . (count($rows) > $limit ? ' and others' : '');
    }
}
