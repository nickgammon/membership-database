<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Logging in, staying logged in, and deciding who may do what.
 *
 * A member may log in only if all of these hold:
 *
 *   - they have a Username and a Password_Hash (most members have neither)
 *   - they are not Blocked and have no Date_Left
 *   - they belong to at least one group whose Grants_Login flag is set
 *
 * That last condition is re-checked on every request, not just at login, so
 * taking somebody out of the Administrator group logs them out everywhere the
 * next time they click something.
 *
 * Being let in is separate from being allowed to do anything.  Three further
 * flags on the group row say what its members may do — Grants_Viewing,
 * Grants_Editing and Grants_Administration — and Auth::can() is the single
 * definition of how they are read.  Like eligibility they are re-read on every
 * request and never cached in the session, so withdrawing a power takes effect
 * on the holder's next click rather than at their next login.
 *
 * Staying logged in uses the split-token pattern.  The cookie holds
 * "selector:verifier".  The selector is an indexed lookup key; the database
 * stores only the SHA-256 of the verifier.  A leaked copy of the session table
 * therefore cannot be replayed as a login, and because each browser gets its
 * own row an administrator can work from several machines and revoke any one
 * of them.
 */
class Auth
{
    /** The logged-in member's row, or null. */
    private static ?array $member = null;

    /** The session row backing this request, or null. */
    private static ?array $session = null;

    /** Cached group names for the logged-in member. */
    private static ?array $groups = null;

    /** Cached powers for the logged-in member, for this request only. */
    private static ?array $powers = null;


    // -----------------------------------------------------------------
    // Set-up
    // -----------------------------------------------------------------

    /**
     * Restore the login from the browser's cookie, if it has a valid one.
     * Called once from bootstrap.php.
     */
    public static function init(): void
    {
        $cookie = $_COOKIE[self::cookieName()] ?? '';
        if (!is_string($cookie) || !str_contains($cookie, ':')) {
            return;
        }

        [$selector, $verifier] = explode(':', $cookie, 2);
        if (!preg_match('/^[0-9a-f]{32}$/', $selector) || !preg_match('/^[0-9a-f]{64}$/', $verifier)) {
            return;
        }

        $row = Database::fetchOne(
            'SELECT * FROM `' . SESSION_TABLE . '` WHERE `Selector` = ?',
            [$selector]
        );

        // Compare in constant time, so a wrong verifier teaches nothing.
        if (!$row || !hash_equals($row['Token_Hash'], hash('sha256', $verifier))) {
            self::clearCookie();
            return;
        }

        if (strtotime($row['Expires']) < time()) {
            Database::execute('DELETE FROM `' . SESSION_TABLE . '` WHERE `Session_ID` = ?',
                              [$row['Session_ID']]);
            self::clearCookie();
            return;
        }

        $member = self::eligibleMember((int) $row['Member_ID']);
        if (!$member) {
            // Credentials removed, member blocked, resigned, or dropped from
            // the administrator group since this cookie was issued.
            self::revokeAll((int) $row['Member_ID']);
            self::clearCookie();
            return;
        }

        self::$member  = $member;
        self::$session = $row;

        self::touch($row);
    }


    /**
     * Move the expiry forward so an active user is not logged out mid-task,
     * but write at most once an hour to avoid a query on every page view.
     */
    private static function touch(array $row): void
    {
        $lastSeen = $row['Last_Seen'] ? strtotime($row['Last_Seen']) : 0;
        if (time() - $lastSeen < 3600) {
            return;
        }

        $expires = date('Y-m-d H:i:s', time() + self::sessionSeconds());
        Database::update(SESSION_TABLE, [
            'Last_Seen' => nowSql(),
            'Expires'   => $expires,
            'Remote_IP' => clientIp(),
        ], '`Session_ID` = ?', [$row['Session_ID']]);

        self::setCookie($_COOKIE[self::cookieName()], $expires);
    }


    // -----------------------------------------------------------------
    // Asking who this is
    // -----------------------------------------------------------------

    public static function isLoggedIn(): bool
    {
        return self::$member !== null;
    }


    public static function member(): ?array
    {
        return self::$member;
    }


    public static function memberId(): ?int
    {
        return self::$member ? (int) self::$member['Member_ID'] : null;
    }


    /**
     * The logged-in member's display name, for the page header.
     */
    public static function name(): string
    {
        if (!self::$member) {
            return '';
        }
        $name = trim(self::$member['Given_Name'] . ' ' . self::$member['Family_Name']);
        return $name !== '' ? $name : (string) self::$member['Username'];
    }


    /**
     * The logged-in member's chosen appearance: 'light', 'dark', or null to
     * follow whatever the device prefers.
     *
     * Anything else stored — an older value, or a hand-edited row — is
     * treated as null rather than written into the page, so a bad value can
     * never put an attribute the stylesheet does not understand on <html>.
     */
    public static function theme(): ?string
    {
        $value = self::$member['Theme'] ?? null;
        return in_array($value, self::THEMES, true) ? $value : null;
    }


    /** The appearances a member may choose, besides following the device. */
    public const THEMES = ['light', 'dark'];


    public static function sessionId(): ?int
    {
        return self::$session ? (int) self::$session['Session_ID'] : null;
    }


    /**
     * Group names the logged-in member belongs to.
     */
    public static function groups(): array
    {
        if (self::$groups === null) {
            self::$groups = self::$member
                ? self::groupsOf((int) self::$member['Member_ID'])
                : [];
        }
        return self::$groups;
    }


    public static function inGroup(string $name): bool
    {
        foreach (self::groups() as $g) {
            if (strcasecmp($g, $name) === 0) {
                return true;
            }
        }
        return false;
    }


    /**
     * Group names for any member.
     */
    public static function groupsOf(int $memberId): array
    {
        return Database::fetchList(
            'SELECT g.`Name`
               FROM `' . MEMBER_GROUP_TABLE . '` mg
               JOIN `' . GROUP_TABLE . '` g ON g.`Group_ID` = mg.`Group_ID`
              WHERE mg.`Member_ID` = ?
              ORDER BY g.`Sort_Order`, g.`Name`',
            [$memberId]
        );
    }


    /**
     * Gate a page on being logged in at all.  Most pages want requireCan()
     * as well, or instead.
     */
    public static function requireLogin(): void
    {
        if (!self::isLoggedIn()) {
            $wanted = $_SERVER['REQUEST_URI'] ?? '';
            redirect('login.php' . ($wanted !== '' ? '?next=' . urlencode($wanted) : ''));
        }
    }


    // -----------------------------------------------------------------
    // What this person may do
    // -----------------------------------------------------------------

    /**
     * The powers a group may grant, and the column holding each.  The keys are
     * the names used everywhere else, as in Auth::can('edit').
     */
    public const POWERS = [
        'view'  => 'Grants_Viewing',
        'edit'  => 'Grants_Editing',
        'admin' => 'Grants_Administration',
    ];

    /** How to name a power in a sentence. */
    public const POWER_NAMES = [
        'view'  => 'look at the member register',
        'edit'  => 'change member records',
        'admin' => 'administer this system',
    ];


    /**
     * May the logged-in member do this?  'view', 'edit' or 'admin'.
     *
     * The higher powers imply the lower ones, and that is resolved here rather
     * than on the groups page.  Four flags make sixteen combinations and most
     * of them are nonsense — editing without viewing, administering without
     * either — so a group ticked for editing alone is a working editor instead
     * of a broken account, and nobody has to tick three boxes to mean one
     * thing.
     */
    public static function can(string $power): bool
    {
        if (!self::isLoggedIn()) {
            return false;
        }
        if (self::$powers === null) {
            self::$powers = self::powersOf((int) self::$member['Member_ID']);
        }
        return self::$powers[$power] ?? false;
    }


    /**
     * The powers any member holds, OR'd across their groups, with the higher
     * ones implying the lower.  A member in no group holds nothing.
     */
    public static function powersOf(int $memberId): array
    {
        $columns = [];
        foreach (self::POWERS as $column) {
            $columns[] = 'MAX(g.`' . $column . '`) AS `' . $column . '`';
        }

        $row = Database::fetchOne(
            'SELECT ' . implode(', ', $columns) . '
               FROM `' . MEMBER_GROUP_TABLE . '` mg
               JOIN `' . GROUP_TABLE . '` g ON g.`Group_ID` = mg.`Group_ID`
              WHERE mg.`Member_ID` = ?',
            [$memberId]
        ) ?: [];

        $admin = (int) ($row['Grants_Administration'] ?? 0) === 1;
        $edit  = $admin || (int) ($row['Grants_Editing'] ?? 0) === 1;
        $view  = $edit  || (int) ($row['Grants_Viewing'] ?? 0) === 1;

        return ['view' => $view, 'edit' => $edit, 'admin' => $admin];
    }


    /**
     * Gate a page or an action.  Refuses with a page rather than a redirect,
     * because somebody who is logged in and simply not allowed has not got a
     * login problem and sending them to the login form says the wrong thing.
     *
     * Every write action calls this before writing.  Hiding a button is a
     * courtesy to the person, not access control.
     */
    public static function requireCan(string $power): void
    {
        self::requireLogin();

        if (self::can($power)) {
            return;
        }

        http_response_code(403);
        Page::top('Not allowed');
        Page::notice('Your groups do not let you '
            . (self::POWER_NAMES[$power] ?? 'do that') . '.', 'error');
        echo '<p class="hint">If you need to, ask an administrator to adjust '
           , 'your groups.</p>', "\n";
        echo '<p><a href="', self::can('view') ? 'members.php' : 'account.php'
           , '">Back to somewhere you can go</a></p>', "\n";
        Page::bottom();
        exit;
    }


    /**
     * Where to send somebody who has just logged in, or clicked the society
     * name in the header.
     *
     * The member list is the application for anybody who can see it.  An
     * account that may log in and nothing else — which is what member
     * self-service would need — gets its own page instead of a refusal.
     */
    public static function landingPage(): string
    {
        return self::can('view') ? 'members.php' : 'account.php';
    }


    /**
     * The powers a group row grants, as power names, Grants_Login included.
     */
    public static function groupGrants(array $group): array
    {
        $grants = (int) ($group['Grants_Login'] ?? 0) === 1 ? ['login'] : [];
        foreach (self::POWERS as $power => $column) {
            if ((int) ($group[$column] ?? 0) === 1) {
                $grants[] = $power;
            }
        }
        return $grants;
    }


    /**
     * The same thing shortened for display: what to put on a group as badges.
     *
     * groupGrants() is exact because the assignment rule needs every flag, but
     * four badges reading "login, view, edit, admin" on one group say the same
     * thing four times — the powers include one another.  So: whether it lets
     * people in, and the most it lets them do.
     */
    public static function groupBadges(array $group): array
    {
        $badges = (int) ($group['Grants_Login'] ?? 0) === 1 ? ['grants login'] : [];

        foreach (['admin' => 'administers', 'edit' => 'edits', 'view' => 'looks'] as $power => $label) {
            if ((int) ($group[self::POWERS[$power]] ?? 0) === 1) {
                $badges[] = $label;
                break;
            }
        }
        return $badges;
    }


    /**
     * May the logged-in member put somebody into this group, or take them out?
     *
     * You cannot hand out a power you do not hold yourself, which is what stops
     * an editor adding themselves — or a friend — to the Administrator group.
     * Access itself is an administrator's gift whatever else the editor holds:
     * handing somebody the keys is not an editing job.
     *
     * Stated the other way round, an ordinary mailing group is assignable by
     * anybody who can edit, and a group that grants anything at all is not.
     */
    public static function mayAssignGroup(array $group): bool
    {
        if (!self::can('edit')) {
            return false;
        }

        foreach (self::groupGrants($group) as $power) {
            if ($power === 'login' ? !self::can('admin') : !self::can($power)) {
                return false;
            }
        }
        return true;
    }


    /**
     * Is there an administrator other than this one, or ignoring this group?
     *
     * The system must never reach nought administrators: the Setup pages would
     * be unreachable and the only way back in would be bin/make_admin.php,
     * which on the society's shared hosting means no shell and a trip through
     * phpMyAdmin.  Every action that could take the last one away asks this
     * first.
     *
     * Counted as eligibility is counted — a locked-out or departed member with
     * the Administrator group is not an administrator who can rescue anybody.
     */
    public static function otherAdministratorsExist(?int $exceptMemberId = null,
                                                    ?int $ignoringGroupId = null): bool
    {
        $params = [];
        $sql = 'SELECT COUNT(DISTINCT m.`Member_ID`)
                  FROM `' . MEMBER_TABLE . '` m
                  JOIN `' . MEMBER_GROUP_TABLE . '` mg ON mg.`Member_ID` = m.`Member_ID`
                  JOIN `' . GROUP_TABLE . '` g ON g.`Group_ID` = mg.`Group_ID`
                 WHERE m.`Username` IS NOT NULL
                   AND m.`Password_Hash` IS NOT NULL
                   AND m.`Blocked` = 0
                   AND m.`Date_Left` IS NULL
                   AND g.`Grants_Administration` = 1';

        if ($ignoringGroupId !== null) {
            $sql .= ' AND g.`Group_ID` <> ?';
            $params[] = $ignoringGroupId;
        }
        if ($exceptMemberId !== null) {
            $sql .= ' AND m.`Member_ID` <> ?';
            $params[] = $exceptMemberId;
        }

        // An administrator still needs a way in, so a group that grants
        // administration but not login does not count on its own.
        $sql .= ' AND EXISTS (SELECT 1
                                FROM `' . MEMBER_GROUP_TABLE . '` lg
                                JOIN `' . GROUP_TABLE . '` l ON l.`Group_ID` = lg.`Group_ID`
                               WHERE lg.`Member_ID` = m.`Member_ID`
                                 AND l.`Grants_Login` = 1)';

        return (int) Database::fetchColumn($sql, $params) > 0;
    }


    // -----------------------------------------------------------------
    // Logging in and out
    // -----------------------------------------------------------------

    /**
     * A bcrypt hash of a random string nobody has, used to spend the same
     * time on an unknown username as on a real one.
     *
     * Without it the vague message below is undone by the clock: an unknown
     * username returns before password_verify() and so answers in about two
     * milliseconds where a real one takes forty, which is a username oracle
     * anybody can read with a stopwatch.
     *
     * Its cost must match what password_hash(PASSWORD_DEFAULT) produces here,
     * or the timings diverge again in the other direction.  Both are bcrypt
     * cost 10, which has been PHP's default since 5.5; if that ever changes,
     * regenerate this with password_hash() on the new version.
     */
    private const NO_SUCH_HASH = '$2y$10$xoEYEYEeBURBypkZHMdoxu8KKG.o33Xt3InDD8Pm7jC9LTdg9DfRi';


    /**
     * Try to log in.  On success sets the cookie and returns true; on failure
     * puts a message in $error and returns false.
     *
     * The message is deliberately the same for an unknown username and a wrong
     * password, so the form cannot be used to find out who holds an account.
     */
    public static function login(string $username, string $password, ?string &$error = null): bool
    {
        $vague = 'That username and password combination was not recognised.';

        // Both ends: hash() tidies on the way in, so verifying must tidy too.
        $password = self::tidyPassword($password);

        if ($username === '' || $password === '') {
            $error = 'Please give both a username and a password.';
            return false;
        }

        // Too many recent failures from this address, whatever usernames they
        // were aimed at.  Checked before the username is even looked up, so a
        // spray costs one indexed count and nothing else.
        if (self::addressLockedOut(clientIp())) {
            self::audit('login_ip_locked', 'Too many failures from this address', null, $username);
            $minutes = self::lockoutMinutes();
            $error = "Too many failed attempts from this connection. "
                   . "Please wait {$minutes} minutes and try again.";
            return false;
        }

        $member = Database::fetchOne(
            'SELECT * FROM `' . MEMBER_TABLE . '` WHERE `Username` = ?',
            [$username]
        );

        if (!$member || $member['Password_Hash'] === null || $member['Password_Hash'] === '') {
            password_verify($password, self::NO_SUCH_HASH);   // see NO_SUCH_HASH
            self::audit('login_failed', 'No such login', null, $username);
            $error = $vague;
            return false;
        }

        $memberId = (int) $member['Member_ID'];

        // Too many recent failures: refuse without even checking the password,
        // so guessing cannot be sped up by trying.
        if (self::lockedOut($member)) {
            self::audit('login_locked', 'Locked out after repeated failures', $memberId, $username);
            $minutes = self::lockoutMinutes();
            $error = "Too many failed attempts. Please wait {$minutes} minutes and try again.";
            return false;
        }

        if (!password_verify($password, $member['Password_Hash'])) {
            Database::update(MEMBER_TABLE, [
                'Failed_Logins'          => ((int) $member['Failed_Logins']) + 1,
                'Date_Last_Failed_Login' => nowSql(),
            ], '`Member_ID` = ?', [$memberId]);
            self::audit('login_failed', 'Wrong password', $memberId, $username);
            $error = $vague;
            return false;
        }

        // Password was right; now check they are actually allowed in.
        if ((int) $member['Blocked'] === 1) {
            self::audit('login_blocked', 'Account blocked', $memberId, $username);
            $error = 'That account has been suspended. Please contact the secretary.';
            return false;
        }

        if ($member['Date_Left'] !== null) {
            self::audit('login_blocked', 'Member has left', $memberId, $username);
            $error = 'That account is no longer active. Please contact the secretary.';
            return false;
        }

        if (!self::grantsLogin($memberId)) {
            self::audit('login_denied', 'Not in a group that grants login', $memberId, $username);
            $error = 'That account does not have permission to use this system.';
            return false;
        }

        // Success.
        Database::update(MEMBER_TABLE, [
            'Failed_Logins'   => 0,
            'Date_Last_Login' => nowSql(),
        ], '`Member_ID` = ?', [$memberId]);

        self::startSession($memberId);
        self::$member = Database::fetchOne(
            'SELECT * FROM `' . MEMBER_TABLE . '` WHERE `Member_ID` = ?', [$memberId]
        );
        self::$groups = null;

        self::audit('login', 'Logged in', $memberId, $username);
        return true;
    }


    /**
     * Log out this browser only, leaving other machines alone.
     */
    public static function logout(): void
    {
        if (self::$session) {
            Database::execute('DELETE FROM `' . SESSION_TABLE . '` WHERE `Session_ID` = ?',
                              [self::$session['Session_ID']]);
            self::audit('logout', 'Logged out', (int) self::$session['Member_ID']);
        }
        self::clearCookie();
        self::$member  = null;
        self::$session = null;
        self::$groups  = null;
    }


    /**
     * Log out every browser this member has used.
     */
    public static function logoutEverywhere(): void
    {
        if (self::$member) {
            $id = (int) self::$member['Member_ID'];
            self::revokeAll($id);
            self::audit('logout_all', 'Logged out of all browsers', $id);
        }
        self::clearCookie();
        self::$member  = null;
        self::$session = null;
        self::$groups  = null;
    }


    /**
     * Create the session row and hand the browser its cookie.
     */
    private static function startSession(int $memberId): void
    {
        $selector = bin2hex(random_bytes(16));   // 32 hex characters
        $verifier = bin2hex(random_bytes(32));   // 64 hex characters
        $expires  = date('Y-m-d H:i:s', time() + self::sessionSeconds());

        Database::insert(SESSION_TABLE, [
            'Member_ID'     => $memberId,
            'Selector'      => $selector,
            'Token_Hash'    => hash('sha256', $verifier),
            'Creation_Date' => nowSql(),
            'Expires'       => $expires,
            'Last_Seen'     => nowSql(),
            'Remote_IP'     => clientIp(),
            'User_Agent'    => substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 255),
        ]);

        self::setCookie($selector . ':' . $verifier, $expires);
        self::gc();
    }


    // -----------------------------------------------------------------
    // Browsers this member is logged in on
    // -----------------------------------------------------------------

    public static function sessionsOf(int $memberId): array
    {
        return Database::fetchAll(
            'SELECT * FROM `' . SESSION_TABLE . '`
              WHERE `Member_ID` = ? AND `Expires` > NOW()
              ORDER BY `Last_Seen` DESC, `Creation_Date` DESC',
            [$memberId]
        );
    }


    /**
     * Revoke one browser.  Scoped to the member so nobody can revoke another
     * person's session by guessing an id.
     */
    public static function revokeSession(int $sessionId, int $memberId): bool
    {
        $n = Database::execute(
            'DELETE FROM `' . SESSION_TABLE . '` WHERE `Session_ID` = ? AND `Member_ID` = ?',
            [$sessionId, $memberId]
        );
        if ($n) {
            self::audit('session_revoked', 'Revoked browser session ' . $sessionId, $memberId);
        }
        return $n > 0;
    }


    public static function revokeAll(int $memberId): void
    {
        Database::execute('DELETE FROM `' . SESSION_TABLE . '` WHERE `Member_ID` = ?', [$memberId]);
    }


    /**
     * Clear out sessions that have expired.  Cheap, so just do it at login.
     */
    public static function gc(): void
    {
        Database::execute('DELETE FROM `' . SESSION_TABLE . '` WHERE `Expires` < NOW()');
    }


    // -----------------------------------------------------------------
    // Credentials
    // -----------------------------------------------------------------

    /**
     * Reject passwords that are too easy.  Length is the only rule that
     * genuinely helps, so that is the only rule.
     */
    /**
     * Tidy a password as typed.  Leading and trailing spaces are dropped,
     * everywhere a password is read — both when setting one and when logging
     * in — so the two cannot disagree.
     *
     * A space on the end is invisible, and arrives by accident: a trailing
     * space in a pasted value, or the space bar caught on the way to Enter.
     * Keeping it means a password that looks right is rejected with no way to
     * see why, which is exactly the complaint that prompted this.  Spaces in
     * the middle are left alone, since those were plainly meant.
     *
     * Deliberately not a plain trim(): trim() works on bytes, so adding the
     * non-breaking space to its character list would chop the second byte off
     * a password ending in an accented letter.  The pattern is UTF-8 aware;
     * for the rare input that is not valid UTF-8 the match fails and the plain
     * trim is the fallback, where there is no multi-byte character to damage.
     */
    public static function tidyPassword(string $password): string
    {
        $tidied = preg_replace('/^[\s\x{00A0}]+|[\s\x{00A0}]+$/u', '', $password);

        return $tidied === null ? trim($password) : $tidied;
    }


    public static function passwordProblem(string $password): ?string
    {
        if (strlen($password) < 10) {
            return 'Please use at least 10 characters.';
        }
        if (preg_match('/^(.)\1*$/u', $password)) {
            return 'Please use something less repetitive.';
        }
        return null;
    }


    public static function hash(string $password): string
    {
        return password_hash(self::tidyPassword($password), PASSWORD_DEFAULT);
    }


    /**
     * Set or change a member's password.  Logs every browser out of that
     * account, here and elsewhere, which is what you want after a reset.
     */
    public static function setPassword(int $memberId, string $password): void
    {
        Database::update(MEMBER_TABLE, [
            'Password_Hash'     => self::hash($password),
            'Failed_Logins'     => 0,
            'Modification_Date' => nowSql(),
            'Modified_By'       => self::memberId(),
            'Modified_IP'       => clientIp(),
        ], '`Member_ID` = ?', [$memberId]);

        self::revokeAll($memberId);
        self::audit('password_set', 'Password changed for member ' . $memberId, self::memberId());
    }


    /**
     * Take away a member's ability to log in, without deleting the member.
     */
    public static function clearLogin(int $memberId): void
    {
        Database::update(MEMBER_TABLE, [
            'Username'          => null,
            'Password_Hash'     => null,
            'Failed_Logins'     => 0,
            'Modification_Date' => nowSql(),
            'Modified_By'       => self::memberId(),
            'Modified_IP'       => clientIp(),
        ], '`Member_ID` = ?', [$memberId]);

        self::revokeAll($memberId);
        self::audit('login_removed', 'Login removed from member ' . $memberId, self::memberId());
    }


    /**
     * Is this member in any group that grants access to this system?
     */
    public static function grantsLogin(int $memberId): bool
    {
        return (int) Database::fetchColumn(
            'SELECT COUNT(*)
               FROM `' . MEMBER_GROUP_TABLE . '` mg
               JOIN `' . GROUP_TABLE . '` g ON g.`Group_ID` = mg.`Group_ID`
              WHERE mg.`Member_ID` = ? AND g.`Grants_Login` = 1',
            [$memberId]
        ) > 0;
    }


    /**
     * The member row if this member is currently allowed to be logged in,
     * otherwise null.  This is the single definition of eligibility, used both
     * at login and on every subsequent request.
     */
    private static function eligibleMember(int $memberId): ?array
    {
        $member = Database::fetchOne(
            'SELECT * FROM `' . MEMBER_TABLE . '`
              WHERE `Member_ID` = ?
                AND `Blocked` = 0
                AND `Date_Left` IS NULL
                AND `Username` IS NOT NULL
                AND `Password_Hash` IS NOT NULL',
            [$memberId]
        );

        if (!$member || !self::grantsLogin($memberId)) {
            return null;
        }
        return $member;
    }


    private static function lockoutMinutes(): int
    {
        return max(1, (int) config('lockout_minutes', 15));
    }


    private static function lockedOut(array $member): bool
    {
        $max = (int) config('max_failed_logins', 5);
        if ($max <= 0 || (int) $member['Failed_Logins'] < $max) {
            return false;
        }
        $last = $member['Date_Last_Failed_Login'] ? strtotime($member['Date_Last_Failed_Login']) : 0;
        return (time() - $last) < (self::lockoutMinutes() * 60);
    }


    /**
     * Whether this address has guessed wrong too often lately.
     *
     * The per-account counter cannot see a spray — one likely password tried
     * against every username — because each attempt lands on a different
     * member's counter and none of them reaches five.  This one is keyed on
     * the address instead, and is deliberately far looser: a committee behind
     * one office or mobile-network address must be able to fumble several
     * passwords between them without shutting the room out.
     *
     * It counts the event log rather than keeping a tally of its own.  The
     * rows are written there on every failure already, so a second store
     * would be a second place for the same truth to live and to drift.
     *
     * Only `login_failed` is counted, never the `login_ip_locked` rows this
     * produces.  Counting those would make every refusal extend the block and
     * the address would never be let back in — the same reason lockedOut()
     * measures from the last counted failure rather than the last attempt.
     */
    private static function addressLockedOut(?string $ip): bool
    {
        $max = (int) config('max_failed_logins_address', 20);
        if ($max <= 0 || $ip === null || $ip === '' || $ip === 'cli') {
            return false;
        }

        $since = date('Y-m-d H:i:s', time() - self::lockoutMinutes() * 60);
        $recent = (int) Database::fetchColumn(
            'SELECT COUNT(*) FROM `' . AUDIT_TABLE . '`
              WHERE `Remote_IP` = ? AND `Event` = ? AND `Audit_Date` >= ?',
            [$ip, 'login_failed', $since]
        );
        return $recent >= $max;
    }


    // -----------------------------------------------------------------
    // Audit trail
    // -----------------------------------------------------------------

    public static function audit(string $event, ?string $detail = null,
                                 ?int $memberId = null, ?string $username = null): void
    {
        Database::insert(AUDIT_TABLE, [
            'Audit_Date' => nowSql(),
            'Member_ID'  => $memberId ?? self::memberId(),
            'Username'   => $username !== null ? substr($username, 0, 60) : null,
            'Event'      => $event,
            'Detail'     => $detail,
            'Remote_IP'  => clientIp(),
        ]);
    }


    // -----------------------------------------------------------------
    // Cookie mechanics
    // -----------------------------------------------------------------

    private static function cookieName(): string
    {
        return (string) config('cookie_name', 'esa_login');
    }


    private static function sessionSeconds(): int
    {
        return max(1, (int) config('session_days', 60)) * 86400;
    }


    /**
     * The path the cookie is scoped to.  Derived from where the application is
     * installed, so it works both at the root of a subdomain and in a
     * subdirectory during development.
     */
    /** Public because bootstrap.php gives PHP's own session cookie the same
     *  path and the same Secure rule: two cookies on one page disagreeing
     *  about either would be a bug waiting to be found by somebody else. */
    public static function cookiePath(): string
    {
        $configured = config('cookie_path');
        if (is_string($configured) && $configured !== '') {
            return $configured;
        }
        $dir = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
        return rtrim(str_replace('\\', '/', $dir), '/') . '/';
    }


    public static function secure(): bool
    {
        if (!empty($_SERVER['HTTPS']) && strtolower($_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        return !empty(config('trust_proxy'))
            && strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }


    private static function setCookie(string $value, string $expiresSql): void
    {
        if (headers_sent()) {
            return;
        }
        setcookie(self::cookieName(), $value, [
            'expires'  => strtotime($expiresSql),
            'path'     => self::cookiePath(),
            'secure'   => self::secure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }


    private static function clearCookie(): void
    {
        unset($_COOKIE[self::cookieName()]);
        if (headers_sent()) {
            return;
        }
        setcookie(self::cookieName(), '', [
            'expires'  => time() - 86400,
            'path'     => self::cookiePath(),
            'secure'   => self::secure(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
}
