<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * The row-level change history: what the data was before, and after, and who
 * changed it.
 *
 * `Auth::audit()` records what people DID.  This records what the DATA WAS,
 * one row per inserted, amended or deleted row with a JSON snapshot either
 * side, so that "when did this member's address change, and who changed it"
 * has an answer.  See schema/010_db_audit.sql for why it is written from here
 * rather than by MySQL triggers.
 *
 * Everything hangs off `Database::insert()`, `update()` and `delete()`, which
 * are the only places in this application that name a table and a set of
 * values together.  That is also the one weakness of doing it this way: a
 * write made outside the application — in phpMyAdmin, say — leaves no trace.
 * The answer to that is not to write SQL by hand against a live register.
 *
 * Two rules it must not break:
 *
 *   - It never records a password hash.  The member row carries one, and a
 *     history table full of hashes, rendered on a page, would be a worse
 *     leak than anything it could tell you.  REDACTED names the columns that
 *     are recorded as having changed without recording the value.
 *   - It never throws.  A register that cannot save a member because the
 *     history table is missing would be a self-inflicted outage; a missing
 *     history row is a lesser loss than a refused amendment.  So the write is
 *     wrapped, and failure is silent by design.
 *
 * One thing can switch it off: suspend(), from the command line only, for a
 * bulk load that would otherwise write tens of thousands of entries nobody
 * will ever read.  See there for why that is not a hole in the history.
 */

class ChangeLog
{
    /** Columns whose value is never written down, only the fact of a change. */
    public const REDACTED = ['Password_Hash'];

    /**
     * Columns whose value only an administrator may read.
     *
     * The change history is open to editors, because "who changed this
     * address" is an editing question.  A username is not: the login panel is
     * administrators-only on purpose, and the login form is deliberately
     * vague about whether an account exists at all, so a history that let an
     * editor read off every administrator's username would quietly undo both.
     * The entry still shows — somebody did change the record, and hiding that
     * would be a lie — but the value is withheld.
     *
     * Password hashes need no entry here: they are redacted when written, so
     * nobody sees them, administrator or not.
     */
    public const ADMIN_ONLY = ['Username'];

    /**
     * Columns that are the machinery of logging in, not somebody's record.
     *
     * An update touching only these is not a change anybody wants to read
     * about: every single login writes Date_Last_Login, and a mistyped
     * password writes Failed_Logins.  Both already have their own entry in
     * the event log, where they belong.  Left in, they would be most of this
     * table and would push the real amendments off the first page.
     *
     * Only when they are the ONLY thing that moved — a login recorded at the
     * same moment as a genuine edit is still worth seeing.
     */
    public const BOOKKEEPING = [
        'Date_Last_Login', 'Failed_Logins', 'Date_Last_Failed_Login',
    ];

    /** The watched tables, built once the table constants exist. */
    private static ?array $watched = null;

    /** Whether recording is turned off for this run; see suspend(). */
    private static bool $suspended = false;


    /**
     * The tables this watches: for each, the id to file the change under, the
     * column naming the member it concerns, and what to call it on the page.
     *
     * For a link table the id is the *other* end — the group, interest or
     * skill — because "who was added to the Administrator group" is a
     * question worth being able to ask, and the member is carried separately
     * anyway.
     *
     * Not watched: the session table, which writes itself hourly for every
     * logged-in browser; the event log; and this table, which would recurse.
     */
    public static function watched(): array
    {
        if (self::$watched === null) {
            self::$watched = [
                MEMBER_TABLE          => ['key' => 'Member_ID',       'member' => 'Member_ID', 'label' => 'member'],
                CONTACT_TABLE         => ['key' => 'Contact_ID',      'member' => 'Member_ID', 'label' => 'contact detail'],
                MEMBER_GROUP_TABLE    => ['key' => 'Group_ID',        'member' => 'Member_ID', 'label' => 'group membership'],
                MEMBER_INTEREST_TABLE => ['key' => 'Interest_ID',     'member' => 'Member_ID', 'label' => 'interest'],
                MEMBER_SKILL_TABLE    => ['key' => 'Skill_ID',        'member' => 'Member_ID', 'label' => 'skill'],
                PAYMENT_TABLE         => ['key' => 'Payment_ID',      'member' => 'Member_ID', 'label' => 'payment'],
                GROUP_TABLE           => ['key' => 'Group_ID',        'member' => null,        'label' => 'group'],
                CONTACT_TYPE_TABLE    => ['key' => 'Contact_Type_ID', 'member' => null,        'label' => 'contact type'],
                CATEGORY_TABLE        => ['key' => 'Category_ID',     'member' => null,        'label' => 'member category'],
                INTEREST_TABLE        => ['key' => 'Interest_ID',     'member' => null,        'label' => 'interest list'],
                SKILL_TABLE           => ['key' => 'Skill_ID',        'member' => null,        'label' => 'skill list'],
                LABEL_TABLE           => ['key' => 'Label_ID',        'member' => null,        'label' => 'label stationery'],
            ];
        }
        return self::$watched;
    }


    /**
     * What goes when a row goes: child table => the column pointing back.
     *
     * The database does these itself, with ON DELETE CASCADE, and it does
     * them without telling anybody — which is the whole reason this log is
     * not built on triggers.  Declaring them here lets Database::delete()
     * record the children before the parent disappears, so deleting a member
     * leaves a full account of what they had.
     *
     * Keep this in step with the foreign keys in schema/.  A cascade that is
     * not listed is a silent hole in the history.
     */
    public static function cascades(): array
    {
        return [
            MEMBER_TABLE   => [CONTACT_TABLE         => 'Member_ID',
                               MEMBER_GROUP_TABLE    => 'Member_ID',
                               MEMBER_INTEREST_TABLE => 'Member_ID',
                               MEMBER_SKILL_TABLE    => 'Member_ID',
                               PAYMENT_TABLE         => 'Member_ID'],
            GROUP_TABLE    => [MEMBER_GROUP_TABLE    => 'Group_ID'],
            INTEREST_TABLE => [MEMBER_INTEREST_TABLE => 'Interest_ID'],
            SKILL_TABLE    => [MEMBER_SKILL_TABLE    => 'Skill_ID'],
        ];
    }


    public static function watching(string $table): bool
    {
        // The history table is not itself watched, which is what stops this
        // recording its own writes for ever.
        return !self::$suspended && isset(self::watched()[$table]);
    }


    /**
     * Turn recording off for the rest of this script.  For a bulk load, and
     * for nothing else.
     *
     * bin/import_access.php --wipe empties the register and loads it again,
     * which through the ordinary path wrote 50,875 history rows in one run --
     * 26,439 inserts and 24,342 deletes.  Not one of them answers a question
     * anybody has: "the importer loaded the register" is a single fact, the
     * .accdb files are the record of what it loaded, and fifty thousand
     * entries bury every real amendment made afterwards.  The caller says
     * what the load did, once, in the event log.
     *
     * Two things make this safe to offer at all:
     *
     *   - It is refused anywhere but the command line.  If a web request
     *     could switch the history off, the first thing worth doing with a
     *     stolen editor's login would be to switch it off and then make the
     *     change.  No page calls this, and none should.
     *   - The suspension is itself recorded, by Auth::audit(), in the event
     *     log -- the other log, which is deliberately not watched here, so
     *     there is no recursion.  A gap in the history is then explained
     *     rather than merely puzzling.
     *
     * Because watching() is what Database::update() and delete() consult
     * before reading the old rows at all, this also makes a bulk load
     * substantially faster.  That is a side effect, not the reason.
     */
    public static function suspend(string $why): void
    {
        if (PHP_SAPI !== 'cli') {
            throw new RuntimeException(
                'The change history can only be suspended from the command line.');
        }
        if (self::$suspended) {
            return;
        }
        self::$suspended = true;
        Auth::audit('change_log_suspended', $why);
    }


    /** Record changes again.  Pairs with suspend(). */
    public static function resume(): void
    {
        self::$suspended = false;
    }


    /** Whether recording is off, for a caller that wants to say so. */
    public static function suspended(): bool
    {
        return self::$suspended;
    }


    /**
     * Record one row's worth of change.  $before is null for an insert,
     * $after null for a delete.
     */
    public static function record(string $table, string $op, ?array $before, ?array $after): void
    {
        if (!self::watching($table)) {
            return;
        }

        $spec = self::watched()[$table];
        $row  = $after ?? $before ?? [];

        // An update that moved nothing is not a change.  This happens often:
        // saving a form re-writes the amendment stamp even when the editor
        // altered nothing, and a log full of those hides the real entries.
        // Nor is one that moved only login bookkeeping: see BOOKKEEPING.
        if ($op === 'update') {
            $moved = self::fieldsChanged($before ?? [], $after ?? []);
            if ($moved === [] || array_diff_key($moved,
                    array_flip(array_merge(self::BOOKKEEPING, self::UNINTERESTING))) === []) {
                return;
            }
        }

        // Which columns really moved, judged on the real values before any of
        // them are redacted away.  encode() needs to know, because a redacted
        // column that changed and one that did not must not come out looking
        // the same -- see encode().
        $moved = $op === 'update'
            ? array_keys(self::fieldsChanged($before ?? [], $after ?? []))
            : [];

        try {
            Database::insert(CHANGE_TABLE, [
                'user_id'      => Auth::memberId(),
                'entity_table' => $table,
                'entity_id'    => isset($row[$spec['key']]) ? (int) $row[$spec['key']] : null,
                'member_id'    => $spec['member'] !== null && isset($row[$spec['member']])
                                    ? (int) $row[$spec['member']] : null,
                'op'           => $op,
                'before_json'  => $before === null ? null : self::encode($before, $moved),
                'after_json'   => $after  === null ? null : self::encode($after, $moved, true),
            ]);
        } catch (Throwable $e) {
            // Deliberately swallowed: see the note at the top of this file.
            // Losing a history row must never cost somebody their amendment.
        }
    }


    /** What stands in for a redacted value, and for one that just changed. */
    public const NOT_RECORDED = '(not recorded)';
    public const JUST_SET     = '(set, not recorded)';


    /**
     * A row as JSON, with the secrets taken out.
     *
     * A redacted column is kept, as a marker, rather than dropped: "a password
     * was set here" is exactly what somebody reading the history needs to
     * see, and dropping the key would make it look as though nothing happened.
     *
     * Which marker matters, and getting it wrong hid the commonest case.  The
     * page works out what changed by comparing these two snapshots, so if a
     * replaced hash and an untouched one both read "(not recorded)" then
     * resetting somebody's password shows as no change at all — while setting
     * a first password, going from null, shows up fine.  So the side that
     * changed says so: $moved names the columns that really moved, judged
     * before redaction, and $after picks the marker that differs.
     */
    private static function encode(array $row, array $moved = [], bool $after = false): string
    {
        foreach (self::REDACTED as $column) {
            if (!array_key_exists($column, $row)) {
                continue;
            }
            if ($row[$column] === null || $row[$column] === '') {
                $row[$column] = null;           // renders as "empty"
                continue;
            }
            $row[$column] = $after && in_array($column, $moved, true)
                ? self::JUST_SET
                : self::NOT_RECORDED;
        }

        $json = json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
                                | JSON_INVALID_UTF8_SUBSTITUTE);

        return $json === false ? '{}' : $json;
    }


    /** A JSON snapshot back to an array; [] if it will not decode. */
    public static function decode(?string $json): array
    {
        if ($json === null || $json === '') {
            return [];
        }
        $row = json_decode($json, true);
        return is_array($row) ? $row : [];
    }


    /**
     * Which columns differ, as column => [before, after].
     *
     * Compared as strings, with null and '' treated alike, because a value
     * read back from the database and the same value posted by a form differ
     * in type without differing in meaning — the same reasoning as
     * Baseline::same(), which does this for the member form.
     */
    public static function fieldsChanged(array $before, array $after): array
    {
        $flat = static fn(mixed $v): string => $v === null ? '' : (string) $v;
        $changed = [];

        foreach (array_keys($before + $after) as $column) {
            $was = array_key_exists($column, $before) ? $flat($before[$column]) : '';
            $now = array_key_exists($column, $after)  ? $flat($after[$column])  : '';
            if ($was !== $now) {
                $changed[$column] = [$was, $now];
            }
        }
        return $changed;
    }


    /** What to call a table on the page. */
    public static function label(string $table): string
    {
        return self::watched()[$table]['label'] ?? $table;
    }


    /**
     * Where to look up the name of the thing a change was filed under:
     *
     *   table => [table holding the names, its key, the name column,
     *             which column of the snapshot holds the id to look up]
     *
     * A link table points at the far end, so "added to Administrator" can be
     * written out in words rather than as "group membership 1".
     *
     * The last element matters for contacts, where it differs from the id the
     * change is filed under: a contact's entity_id is the contact row, but
     * what identifies it to a reader is its TYPE — "contact detail — Postal
     * address" — which lives in a different column.  Looking the type up by
     * the contact's own id would name a completely unrelated type.
     */
    private static function names(): array
    {
        return [
            CONTACT_TABLE         => [CONTACT_TYPE_TABLE, 'Contact_Type_ID', 'Description',  'Contact_Type_ID'],
            MEMBER_GROUP_TABLE    => [GROUP_TABLE,        'Group_ID',        'Name',         'Group_ID'],
            MEMBER_INTEREST_TABLE => [INTEREST_TABLE,     'Interest_ID',     'Name',         'Interest_ID'],
            MEMBER_SKILL_TABLE    => [SKILL_TABLE,        'Skill_ID',        'Name',         'Skill_ID'],
            GROUP_TABLE           => [GROUP_TABLE,        'Group_ID',        'Name',         'Group_ID'],
            INTEREST_TABLE        => [INTEREST_TABLE,     'Interest_ID',     'Name',         'Interest_ID'],
            SKILL_TABLE           => [SKILL_TABLE,        'Skill_ID',        'Name',         'Skill_ID'],
            CATEGORY_TABLE        => [CATEGORY_TABLE,     'Category_ID',     'Name',         'Category_ID'],
            CONTACT_TYPE_TABLE    => [CONTACT_TYPE_TABLE, 'Contact_Type_ID', 'Description',  'Contact_Type_ID'],
            LABEL_TABLE           => [LABEL_TABLE,        'Label_ID',        'Name',         'Label_ID'],
        ];
    }


    /**
     * The name of the thing a change was filed under, or null.
     *
     * Looked up live, so a renamed group reads under its current name; the
     * snapshot is what says what it was called at the time.  A thing since
     * deleted has no name to find and comes back null — which is the whole
     * point of having kept a snapshot.
     *
     * $snapshot is preferred over $entityId for finding the id to look up,
     * because it is the row as it stood and carries the right column.
     */
    public static function entityName(string $table, ?int $entityId, array $snapshot = []): ?string
    {
        if (!isset(self::names()[$table])) {
            return null;
        }
        [$lookup, $key, $column, $source] = self::names()[$table];

        $id = $snapshot[$source] ?? $entityId;
        if ($id === null || !is_numeric($id)) {
            return null;
        }

        $name = Database::fetchColumn(
            'SELECT `' . $column . '` FROM `' . $lookup . '` WHERE `' . $key . '` = ?', [(int) $id]
        );
        return is_string($name) && $name !== '' ? $name : null;
    }


    /**
     * Columns not worth showing as a change on the page.
     *
     * The stamps say who and when, which the log row itself already says,
     * better.  Leaving them in means every amendment reads "modification date
     * changed" before it says what actually changed.
     */
    public const UNINTERESTING = [
        'Creation_Date', 'Created_By', 'Created_IP',
        'Modification_Date', 'Modified_By', 'Modified_IP',
    ];


    /**
     * A whole-row snapshot reduced to what a person would read out.
     *
     * For an addition or a removal there is no diff, so the row itself is the
     * change — but not the stamps, not the empty columns, and not the raw
     * ids: "Group_ID 5" says nothing that "group membership — Volunteer" at
     * the head of the line has not already said better.
     */
    public static function readable(array $snapshot): array
    {
        $out = [];
        foreach ($snapshot as $column => $value) {
            if (in_array($column, self::UNINTERESTING, true) || str_ends_with($column, '_ID')) {
                continue;
            }
            if ($value === null || $value === '' || $value === 0 || $value === '0') {
                continue;
            }
            $out[$column] = self::readableBy($column) ? $value : self::WITHHELD;
        }
        return $out;
    }


    /** What stands in for a value this reader may not see. */
    public const WITHHELD = '(not shown)';


    /** May the logged-in member read this column's value? */
    public static function readableBy(string $column): bool
    {
        return !in_array($column, self::ADMIN_ONLY, true) || Auth::can('admin');
    }


    /**
     * The changed columns worth reading, stamps dropped.  Falls back to the
     * stamps if they are all there was, so a row never renders as an empty
     * change.
     */
    public static function interesting(array $before, array $after): array
    {
        $changed = self::fieldsChanged($before, $after);
        $worth   = array_diff_key($changed, array_flip(self::UNINTERESTING));

        return $worth ?: $changed;
    }
}
