<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * What the event log means, in words.
 *
 * `Auth::audit()` writes one row per thing a person DID -- logged in, printed
 * labels, downloaded a backup.  This class is to that log what ChangeLog is to
 * the change history: the description of it, kept in one place so that the
 * page reading it holds no vocabulary of its own.  The two logs stay apart;
 * see "The change history" in CLAUDE.md for why they must not be merged.
 *
 * **An event this class has never heard of must still appear.**  Event names
 * are literals passed to Auth::audit() from a dozen pages, with no registry
 * forcing them through here, so the map below will fall behind -- the live log
 * already holds a `change_history_cleared` that no current code writes.
 * label() therefore tidies an unknown name rather than discarding the row, and
 * the page's filter list is built from `SELECT DISTINCT Event` rather than
 * from LABELS.  The data decides what exists; this only makes it readable.
 */
class Activity
{
    /** Event name => how it reads on the page. */
    private const LABELS = [
        'login'                  => 'signed in',
        'logout'                 => 'signed out',
        'logout_all'             => 'signed out everywhere',
        'login_failed'           => 'sign-in failed',
        'login_locked'           => 'locked out',
        'login_ip_locked'        => 'address locked out',
        'login_blocked'          => 'sign-in blocked',
        'login_denied'           => 'sign-in refused',
        'password_change_failed' => 'password change refused',
        'session_revoked'        => 'browser signed out',

        'member_added'           => 'member added',
        'member_changed'         => 'member changed',
        'member_deleted'         => 'member deleted',
        'payment_added'          => 'payment recorded',
        'payment_deleted'        => 'payment removed',

        'email_list'             => 'email list taken',
        'labels_printed'         => 'labels printed',
        'backup_downloaded'      => 'backup downloaded',

        'password_set'           => 'password set',
        'login_changed'          => 'login changed',
        'login_removed'          => 'login removed',
        'admin_created'          => 'administrator created',
        'group_added'            => 'group added',
        'group_changed'          => 'group changed',
        'group_deleted'          => 'group deleted',

        'category_added'         => 'category added',
        'category_changed'       => 'category changed',
        'category_deleted'       => 'category deleted',
        'contact_type_added'     => 'contact type added',
        'contact_type_changed'   => 'contact type changed',
        'contact_type_deleted'   => 'contact type deleted',
        'interest_added'         => 'interest added',
        'interest_changed'       => 'interest changed',
        'interest_deleted'       => 'interest deleted',
        'skill_added'            => 'skill added',
        'skill_changed'          => 'skill changed',
        'skill_deleted'          => 'skill deleted',
        'label_added'            => 'stationery added',
        'label_changed'          => 'stationery changed',
        'label_deleted'          => 'stationery deleted',
        'label_default'          => 'default stationery set',

        'register_imported'      => 'register imported',
        'change_log_suspended'   => 'change history suspended',
        'change_history_cleared' => 'change history cleared',
        'activity_log_trimmed'   => 'event log trimmed',

        'theme_set'              => 'appearance set',
    ];

    /**
     * Families, for the one filter that answers a question somebody actually
     * has.  Thirty-odd events in a dropdown is a list nobody reads; "who has
     * taken member details out of here" is what a committee gets asked.
     *
     * Order is meaning, not the alphabet, because these are not a list to find
     * a name in -- they run from the most pointed question to the least.
     */
    private const FAMILIES = [
        'taken'   => ['Member details taken out',
                      ['email_list', 'labels_printed', 'backup_downloaded',
                       'register_imported']],
        'refused' => ['Refused sign-ins',
                      ['login_failed', 'login_locked', 'login_ip_locked',
                       'login_blocked', 'login_denied', 'password_change_failed']],
        'access'  => ['Access and passwords',
                      ['password_set', 'login_changed', 'login_removed',
                       'admin_created', 'group_added', 'group_changed',
                       'group_deleted', 'session_revoked']],
        'signin'  => ['Signing in and out',
                      ['login', 'logout', 'logout_all']],
        'records' => ['Member records',
                      ['member_added', 'member_changed', 'member_deleted',
                       'payment_added', 'payment_deleted']],
        'lists'   => ['Setup lists',
                      ['category_added', 'category_changed', 'category_deleted',
                       'contact_type_added', 'contact_type_changed',
                       'contact_type_deleted', 'interest_added',
                       'interest_changed', 'interest_deleted', 'skill_added',
                       'skill_changed', 'skill_deleted', 'label_added',
                       'label_changed', 'label_deleted', 'label_default']],
        'history' => ['The logs themselves',
                      ['change_log_suspended', 'change_history_cleared',
                       'activity_log_trimmed']],
    ];

    /**
     * Events worth a mark in the margin: somebody was refused, or somebody
     * took a copy of member details away.  Not a judgement that anything is
     * wrong -- an administrator downloading a backup is the system working --
     * but these are the lines to read first on a page of five hundred.
     */
    private const NOTABLE = [
        'login_failed'           => 'refused',
        'login_locked'           => 'refused',
        'login_ip_locked'        => 'refused',
        'login_blocked'          => 'refused',
        'login_denied'           => 'refused',
        'password_change_failed' => 'refused',
        'email_list'             => 'taken',
        'labels_printed'         => 'taken',
        'backup_downloaded'      => 'taken',
        'register_imported'      => 'taken',
    ];


    /** How an event reads.  Never empty, and never hides an unknown event. */
    public static function label(string $event): string
    {
        if (isset(self::LABELS[$event])) {
            return self::LABELS[$event];
        }
        // An event added since this map was written.  Showing "widget_frobbed"
        // as "widget frobbed" is worse than a proper label and far better than
        // dropping the row, which would make the log quietly incomplete.
        return trim(str_replace('_', ' ', $event));
    }


    /** 'refused', 'taken', or '' -- for the margin mark and nothing else. */
    public static function notable(string $event): string
    {
        return self::NOTABLE[$event] ?? '';
    }


    /** Family key => label, for the filter. */
    public static function families(): array
    {
        $out = [];
        foreach (self::FAMILIES as $key => [$label, $events]) {
            $out[$key] = $label;
        }
        return $out;
    }


    /** The event names in a family, or [] for a key that is not one. */
    public static function eventsIn(string $family): array
    {
        return self::FAMILIES[$family][1] ?? [];
    }


    // -----------------------------------------------------------------
    // Which member an entry is about
    // -----------------------------------------------------------------
    //
    // `Member_ID` on an event-log row is who **acted**.  Who it was **about**
    // is in the detail, because this log has no column for it -- unlike the
    // change history, which has `member_id` for exactly this question.
    //
    // Every writer spells it `member <id>`: see the `Auth::audit()` calls in
    // member.php and Auth.php.  That convention is held in one place here and
    // used for two things -- naming the member on the page, and filtering by
    // them -- so the two cannot disagree about what a detail refers to.
    //
    // **The convention is self-policing, which is why reading the text is
    // acceptable.** A writer that spelled it differently would fail visibly:
    // the name would stop resolving in the Detail column, on screen, in the
    // same release that broke the filter. A silent filter is the thing to
    // fear, and this is not one.

    /** The pattern: the whole phrase, then the id inside it. */
    public const MENTIONS = '/\b(member\s+(\d+))\b/i';


    /** Every member id a detail refers to, in the order written. */
    public static function mentionedIds(?string $detail): array
    {
        if (!preg_match_all(self::MENTIONS, (string) $detail, $m)) {
            return [];
        }
        return array_map('intval', $m[2]);
    }


    /**
     * "This entry is about member N": the SQL and its parameters.
     *
     * Two patterns rather than one, because the id is followed by a colon in
     * some details and ends the sentence in others.  Both are bounded, so
     * member 21 does not match member 210 -- which a bare `LIKE '%member 21%'`
     * would, and would be the silently-widened selection warned about in
     * CLAUDE.md.
     */
    public static function aboutSql(int $memberId): array
    {
        return [
            '(`Detail` LIKE ? OR `Detail` LIKE ?)',
            ['%member ' . $memberId . ':%', '%member ' . $memberId],
        ];
    }
}
