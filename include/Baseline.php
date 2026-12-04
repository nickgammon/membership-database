<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * What the edit form loaded, so a save can write only what this editor
 * actually changed.
 *
 * The problem this solves: the member form posts every field, so saving it
 * wrote every column, including the ones the editor never looked at. Two
 * people with the same record open meant the second save quietly undid the
 * first — the secretary saving a phone number would put back the paid-until
 * date as it stood when her page loaded, and the amendment stamp would then
 * name her as the author of a change she knew nothing about.
 *
 * The fix is to carry what the form loaded and compare against that. Note
 * that comparing against the *current* row instead does not work: the
 * secretary's form posts the stale paid-until date, which differs from the
 * row as it now stands, so it would still be written. Only the value the
 * form started with can tell whether this editor touched the field.
 *
 * With that in hand there are three distinguishable states per field, and
 * they want different treatment:
 *
 *   - I did not change it          — leave it alone, whatever anybody else did
 *   - I changed it, nobody else    — write it
 *   - I changed it, so did they    — a real conflict; say so rather than pick
 *
 * Only the last needs a human, and it is now a narrow case rather than the
 * whole record.
 *
 * The baseline travels in hidden fields rather than the session, so it
 * survives a form left open across a session timeout and works in two tabs
 * at once. Tampering with it gains nothing: the worst it can do is make the
 * save skip a field, and the editor could have submitted any value anyway.
 */

class Baseline
{
    /**
     * The member columns this form owns. Anything outside this list — the
     * password, the login, the audit stamps — is written by its own action
     * and must not be touched by a details save.
     */
    public const MEMBER_COLUMNS = [
        'Given_Name', 'Family_Name', 'Organisation', 'Date_Joined', 'Date_Left',
        'Paid_Until', 'Welcome_Pack_Sent', 'Category_ID', 'Notes',
    ];

    /** How to name a column in a message, matching the form's own labels. */
    public const LABELS = [
        'Given_Name'        => 'given name',
        'Family_Name'       => 'family name',
        'Organisation'      => 'organisation',
        'Date_Joined'       => 'date joined',
        'Date_Left'         => 'date left',
        'Paid_Until'        => 'paid-until date',
        'Welcome_Pack_Sent' => 'welcome pack date',
        'Category_ID'       => 'member category',
        'Notes'             => 'notes',
    ];


    /**
     * The baseline for a record as loaded from the database.
     */
    public static function ofMember(array $row): array
    {
        $was = [];
        foreach (self::MEMBER_COLUMNS as $column) {
            $was[$column] = $row[$column] ?? null;
        }
        return $was;
    }


    /**
     * The baseline the browser sent back, or null if it sent none — a form
     * rendered before this existed, or a request made by hand. Falling back
     * to null leaves the old write-everything behaviour rather than treating
     * an absent baseline as "everything is unchanged", which would silently
     * discard the save.
     */
    public static function posted(): ?array
    {
        if (!isset($_POST['was']) || !is_array($_POST['was'])) {
            return null;
        }

        $was = [];
        foreach (self::MEMBER_COLUMNS as $column) {
            $v = $_POST['was'][$column] ?? null;
            if (is_string($v)) {
                $v = lf($v);                 // or a multi-line field never matches
            }
            $was[$column] = is_scalar($v) && (string) $v !== '' ? (string) $v : null;
        }
        return $was;
    }


    /**
     * Are these two the same value, as far as the database is concerned?
     *
     * Null and empty are one thing, because the form sends '' where the
     * column holds NULL. Integers arrive from the database as integers and
     * from the form as text. Line endings are normalised because a textarea
     * posts CRLF whatever it was given, so a note saved once and posted back
     * untouched would otherwise look edited on every save.
     */
    public static function same(mixed $a, mixed $b): bool
    {
        $flat = static fn(mixed $v): string => $v === null
            ? ''
            : trim(str_replace("\r\n", "\n", (string) $v));

        return $flat($a) === $flat($b);
    }


    /**
     * The subset of $now that differs from the baseline: what this editor
     * actually changed.
     */
    public static function changes(array $was, array $now): array
    {
        $changed = [];
        foreach ($now as $column => $value) {
            if (!array_key_exists($column, $was) || !self::same($was[$column], $value)) {
                $changed[$column] = $value;
            }
        }
        return $changed;
    }


    /**
     * Of the columns this editor changed, those somebody else has also moved
     * since the form was loaded. Keyed by column, with both values, so the
     * message can show what is about to be overwritten.
     */
    public static function conflicts(array $was, array $changes, array $current): array
    {
        $clashes = [];
        foreach (array_keys($changes) as $column) {
            if (!array_key_exists($column, $current)) {
                continue;
            }
            if (!self::same($was[$column] ?? null, $current[$column])) {
                $clashes[$column] = [
                    'was'     => $was[$column] ?? null,
                    'theirs'  => $current[$column],
                    'mine'    => $changes[$column],
                ];
            }
        }
        return $clashes;
    }


    /**
     * The hidden inputs that carry a baseline through the form, including the
     * ticked-list baselines under their own names.
     *
     * $sets maps a field name to a list of ids, for the group and tag ticks:
     * those merge as two sets of deltas rather than column by column.
     *
     * $details maps a field name to [id => note], for the free-text note an
     * interest may carry on its link row. Without it a second editor's note
     * would be overwritten by whatever was on the page when this form loaded,
     * which is the very bug the baseline exists to prevent — the ticks were
     * protected and the words beside them would not have been.
     */
    public static function hidden(array $was, array $sets = [], array $details = []): string
    {
        $html = '';
        foreach (self::MEMBER_COLUMNS as $column) {
            $html .= '<input type="hidden" name="was[' . he($column) . ']" value="'
                   . he((string) ($was[$column] ?? '')) . '">' . "\n";
        }
        foreach ($sets as $field => $ids) {
            $html .= '<input type="hidden" name="was_' . he($field) . '" value="'
                   . he(implode(',', array_map('intval', $ids))) . '">' . "\n";
        }
        foreach ($details as $field => $notes) {
            foreach ($notes as $id => $note) {
                $html .= '<input type="hidden" name="was_' . he($field) . '_detail['
                       . (int) $id . ']" value="' . he((string) $note) . '">' . "\n";
            }
        }
        return $html;
    }


    /**
     * A ticked-list baseline as it came back from the form, or null if the
     * form carried none — again so an absent baseline does not read as "they
     * had nothing ticked", which would delete every group on the record.
     */
    public static function postedIds(string $field): ?array
    {
        $raw = $_POST['was_' . $field] ?? null;
        if (!is_string($raw)) {
            return null;
        }
        if (trim($raw) === '') {
            return [];
        }

        $ids = [];
        foreach (explode(',', $raw) as $v) {
            if (preg_match('/^\d+$/', trim($v))) {
                $ids[] = (int) trim($v);
            }
        }
        return $ids;
    }


    /**
     * The free-text notes a ticked list arrived with, keyed by id, or null if
     * the form carried no baseline for that list at all.
     *
     * Presence is judged on the ids baseline, not on the notes themselves: a
     * member with ticks but nothing written against any of them posts no note
     * fields whatever, and reading that as "no baseline" would hand every
     * save the write-everything fallback and lose the protection.
     */
    public static function postedDetails(string $field): ?array
    {
        if (!is_string($_POST['was_' . $field] ?? null)) {
            return null;
        }

        $raw = $_POST['was_' . $field . '_detail'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $notes = [];
        foreach ($raw as $id => $note) {
            if (preg_match('/^\d+$/', (string) $id) && is_string($note)) {
                $notes[(int) $id] = lf($note);
            }
        }
        return $notes;
    }
}
