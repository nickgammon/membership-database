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
     *
     * `detail` names the free-text field on the LINK row, or is null for a
     * kind that has none. It is a per-kind flag rather than something every
     * such list gets, because the two differ: what a member collects is
     * always narrower than any list the society would agree on, so an
     * interest wants their own words beside it, while "will answer queries"
     * is complete as it stands. See schema/011_interest_detail.sql.
     */
    public static function kinds(): array
    {
        return [
            'interest' => [
                'table'       => INTEREST_TABLE,
                'link'        => MEMBER_INTEREST_TABLE,
                'key'         => 'Interest_ID',
                'one'         => 'interest',
                'many'        => 'interests',
                'heading'     => 'Interests',
                'blurb'       => 'What members collect or care about. A member may have any number, '
                               . 'and the member list can be searched by one. Each may carry a note '
                               . 'in the member\'s own words, which is searched too.',
                'detail'      => 'Details',
                'detail_hint' => 'Optional, and in their words: Postcards &mdash; '
                               . '<em>Gippsland</em>; Labels &mdash; <em>beer bottle</em>; '
                               . 'Advertising &mdash; <em>Cadbury</em>.',
            ],
            'skill' => [
                'table'       => SKILL_TABLE,
                'link'        => MEMBER_SKILL_TABLE,
                'key'         => 'Skill_ID',
                'one'         => 'skill',
                'many'        => 'skills',
                'heading'     => 'Skills',
                'blurb'       => 'What members can help with. A member may have any number, '
                               . 'and the member list can be searched by one.',
                'detail'      => null,
                'detail_hint' => null,
            ],
        ];
    }


    /** Does this kind carry a free-text note on each link row? */
    public static function hasDetail(string $name): bool
    {
        return (self::kind($name)['detail'] ?? null) !== null;
    }


    /**
     * Tidy a detail for storing: null where there is nothing to say.
     *
     * Trimmed and newline-normalised like every other posted string, and
     * cut to the column width rather than left for MySQL to truncate or
     * reject depending on its mood about strict mode.
     */
    public static function cleanDetail(string $value): ?string
    {
        $value = trim(lf($value));
        if ($value === '') {
            return null;
        }
        return mb_substr($value, 0, 255);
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


    /**
     * The free-text detail a member has against each of these, keyed by id.
     *
     * Only ids with something recorded appear, so a caller reading it with
     * `?? null` gets null for a tick with no note, which is what the column
     * holds.
     */
    public static function detailsForMember(string $name, int $memberId): array
    {
        $k = self::kind($name);
        if ($k === null || $k['detail'] === null) {
            return [];
        }
        $out = [];
        foreach (Database::fetchAll(
            'SELECT `' . $k['key'] . '` AS `id`, `Detail`
               FROM `' . $k['link'] . '`
              WHERE `Member_ID` = ? AND `Detail` IS NOT NULL AND `Detail` <> \'\'',
            [$memberId]
        ) as $row) {
            $out[(int) $row['id']] = (string) $row['Detail'];
        }
        return $out;
    }


    /**
     * The names a member holds, in display order, each with their own note in
     * brackets after it — "Postcards (Gippsland)".
     *
     * The note is the point of the entry as often as the bucket is, so a list
     * that showed only the curated name would be the less informative half of
     * what is recorded.
     */
    public static function namesForMember(string $name, int $memberId): array
    {
        $k = self::kind($name);
        if ($k === null) {
            return [];
        }
        return array_map(
            static fn(array $r): string => self::label($r),
            Database::fetchAll(
                'SELECT r.`Name`' . ($k['detail'] === null ? '' : ', l.`Detail`') . '
                   FROM `' . $k['link'] . '` l
                   JOIN `' . $k['table'] . '` r ON r.`' . $k['key'] . '` = l.`' . $k['key'] . '`
                  WHERE l.`Member_ID` = ?
                  ORDER BY r.`Sort_Order`, r.`Name`',
                [$memberId]
            )
        );
    }


    /** A name with its detail in brackets, where there is one. */
    private static function label(array $row): string
    {
        $detail = trim((string) ($row['Detail'] ?? ''));
        return $detail === '' ? (string) $row['Name'] : $row['Name'] . ' (' . $detail . ')';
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
            'SELECT l.`Member_ID`, r.`Name`' . ($k['detail'] === null ? '' : ', l.`Detail`') . '
               FROM `' . $k['link'] . '` l
               JOIN `' . $k['table'] . '` r ON r.`' . $k['key'] . '` = l.`' . $k['key'] . '`
              WHERE l.`Member_ID` IN (' . $holes . ')
              ORDER BY r.`Sort_Order`, r.`Name`',
            $memberIds
        ) as $row) {
            $out[(int) $row['Member_ID']][] = self::label($row);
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
                                ?array $wasIds = null,
                                array $wantDetails = [], ?array $wasDetails = null): int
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

        // The free-text notes, for a kind that has them.  Keyed by id and
        // tidied here, so a caller only has to hand over what the form sent.
        $detailed    = $k['detail'] !== null;
        $haveDetails = $detailed ? self::detailsForMember($name, $memberId) : [];
        $wantD       = [];
        $wasD        = null;
        if ($detailed) {
            foreach ($wantDetails as $id => $v) {
                $wantD[(int) $id] = is_string($v) ? self::cleanDetail($v) : null;
            }
            if ($wasDetails !== null) {
                $wasD = [];
                foreach ($wasDetails as $id => $v) {
                    $wasD[(int) $id] = is_string($v) ? self::cleanDetail($v) : null;
                }
            }
        }

        foreach ($toAdd as $add) {
            $row = [
                'Member_ID'     => $memberId,
                $k['key']       => $add,
                'Creation_Date' => nowSql(),
                'Created_By'    => Auth::memberId(),
                'Created_IP'    => clientIp(),
            ];
            if ($detailed) {
                // Written with the insert rather than by an update after it:
                // one row in the change history instead of two, and a new
                // tick with a note is one act as the editor sees it.
                $row['Detail'] = $wantD[$add] ?? null;
            }
            Database::insert($k['link'], $row);
            $changed++;
        }

        foreach ($toRemove as $remove) {
            Database::delete(
                $k['link'], '`Member_ID` = ? AND `' . $k['key'] . '` = ?', [$memberId, $remove]
            );
            $changed++;
        }

        // Notes on entries that were already there and are staying.  These
        // merge as deltas exactly as the ticks do: a note is written only
        // where THIS editor moved it, judged against what their form loaded,
        // so a note somebody else wrote while the form sat open survives
        // instead of being overwritten with the stale value beside it.
        //
        // With no baseline the comparison falls back to what is stored, which
        // is the write-everything case -- a form rendered before this existed,
        // or a request made by hand, must still save.
        if ($detailed) {
            foreach (array_intersect($have, $want) as $id) {
                $new = $wantD[$id] ?? null;
                if (($haveDetails[$id] ?? null) === $new) {
                    continue;                       // nothing to do
                }
                if ($wasD !== null && ($wasD[$id] ?? null) === $new) {
                    continue;                       // not this editor's change
                }
                Database::update(
                    $k['link'], ['Detail' => $new],
                    '`Member_ID` = ? AND `' . $k['key'] . '` = ?', [$memberId, $id]
                );
                $changed++;
            }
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
