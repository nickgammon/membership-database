<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * The page chrome: everything outside the content of a page.
 *
 * Page::top() ... content ... Page::bottom() wraps every page, so the
 * navigation, the society name and the stylesheet are defined in one place.
 */
class Page
{
    private static bool $opened = false;

    /** codeVersion()'s answer, including a cached "cannot tell". */
    private static bool $versionRead = false;
    private static ?array $version = null;


    /**
     * Open a page.  $title is the browser tab title and the main heading;
     * pass $heading separately when they should differ.
     *
     * $bodyClass goes on the <body> element.  "wide" widens the whole frame,
     * header and footer included, for pages showing a table rather than a
     * form; the stylesheet does it by overriding one custom property, so the
     * header stays aligned with the content.
     */
    public static function top(string $title, ?string $heading = null, string $bodyClass = ''): void
    {
        self::$opened = true;

        header('Content-Type: text/html; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');

        $society = (string) config('society.name', 'Membership database');
        $short   = (string) config('society.short_name', '');

        // The member's chosen appearance goes on <html>, so the page is
        // rendered in the right colours from the first paint.  Reading a
        // preference with JavaScript afterwards shows a flash of the wrong
        // one.  Absent means follow the device, which is everybody's
        // default and what a logged-out visitor gets.
        $theme = Auth::theme();

        echo '<!doctype html>', "\n";
        echo '<html lang="en"',
             $theme === null ? '' : ' data-theme="' . he($theme) . '"',
             ">\n<head>\n";
        echo '<meta charset="utf-8">', "\n";
        echo '<meta name="viewport" content="width=device-width, initial-scale=1">', "\n";
        echo '<title>', he($title), ' — ', he($short !== '' ? $short : $society), '</title>', "\n";
        echo '<link rel="stylesheet" href="esa.css?v=28">', "\n";
        echo "</head>\n";
        echo '<body', $bodyClass !== '' ? ' class="' . he($bodyClass) . '"' : '', ">\n";

        echo '<header class="site">', "\n";
        echo '  <div class="site-inner">', "\n";
        echo '    <div class="brand">';
        if (Auth::isLoggedIn()) {
            echo '<a href="', Auth::can('view') ? 'members.php' : 'account.php', '">',
                 he($society), '</a>';
        } else {
            echo he($society);
        }
        echo '<span class="brand-sub">Membership database</span></div>', "\n";

        if (Auth::isLoggedIn()) {
            // Only what this person can actually reach.  The gate itself is
            // Auth::requireCan() on each page; leaving a link here that leads
            // to a refusal would just be rude.
            echo '    <nav>', "\n";
            if (Auth::can('view')) {
                self::navLink('members.php', 'Members');
            }
            if (Auth::can('edit')) {
                self::navLink('member.php?new=1', 'Add member');
            }
            if (Auth::can('view')) {
                self::navLink('emails.php', 'Email list');
                self::navLink('labels.php', 'Labels');
                self::navLink('summary.php', 'Summary');
            }
            if (Auth::can('edit')) {
                self::navLink('audit.php', 'Audit');
            }
            if (Auth::can('admin')) {
                self::navLink('setup.php', 'Setup');
            }
            self::navLink('account.php', 'My account');
            echo '      <form method="post" action="logout.php" class="inline-form">',
                 csrfField(),
                 '<button type="submit" class="link-button">Log out</button></form>', "\n";
            echo '    </nav>', "\n";
            echo '    <div class="whoami">', he(Auth::name()), '</div>', "\n";
        }

        echo '  </div>', "\n";
        echo "</header>\n";

        echo '<main>', "\n";

        if ($heading !== '' ) {
            echo '<h1>', he($heading ?? $title), '</h1>', "\n";
        }

        $flash = takeFlash();
        if ($flash) {
            self::notice($flash['message'], $flash['kind']);
        }
    }


    private static function navLink(string $href, string $label): void
    {
        $here = basename($_SERVER['SCRIPT_NAME'] ?? '');
        $target = strtok($href, '?');
        $class = ($target === $here && !str_contains($href, 'new=1')) ? ' class="current"' : '';
        echo '      <a href="', he($href), '"', $class, '>', he($label), '</a>', "\n";
    }


    /**
     * A coloured message box.  $kind is ok, warn or error.
     */
    public static function notice(string $message, string $kind = 'ok'): void
    {
        $allowed = ['ok', 'warn', 'error'];
        $kind = in_array($kind, $allowed, true) ? $kind : 'ok';
        echo '<p class="notice notice-', $kind, '">', he($message), '</p>', "\n";
    }


    /**
     * Two or more views of one thing, as a row of tabs.
     *
     * For a heading that has more than one page behind it -- the two logs --
     * so the menu stays one item long while both are reachable.  $views maps
     * a URL to its label; the caller leaves out any view this person may not
     * open, since a tab that answers with 403 is worse than no tab.
     *
     * The current one is marked `aria-current` and rendered as a span rather
     * than a link, so it cannot be clicked back onto itself and a screen
     * reader is told which it is.  With fewer than two views there is nothing
     * to choose between and nothing is emitted.
     */
    public static function views(array $views, string $current): void
    {
        if (count($views) < 2) {
            return;
        }

        echo '<nav class="views">', "\n";
        foreach ($views as $url => $label) {
            if ($url === $current) {
                echo '  <span class="views-here" aria-current="page">',
                     he($label), '</span>', "\n";
            } else {
                echo '  <a href="', he($url), '">', he($label), '</a>', "\n";
            }
        }
        echo '</nav>', "\n";
    }


    public static function bottom(): void
    {
        if (!self::$opened) {
            return;
        }
        $email = (string) config('society.email', '');
        echo "</main>\n";
        echo '<footer class="site">', "\n";
        echo '  <div class="site-inner">';
        echo 'In-house membership database';
        if ($email !== '') {
            echo ' · <a href="mailto:', he($email), '">', he($email), '</a>';
        }
        // 2026 is when this was written, and that is what the line is for.
        // Deliberately not date('Y'): a credit line is not a clock, and
        // anybody wanting today's year has a calendar.  .site-inner is
        // already a wrapping flex row, so this segment needs no stylesheet
        // change.
        echo ' · Designed by Nick Gammon and coded by Claude, 2026';

        // Which code this is, for a bug report that has to name a version.
        // Nothing is printed when neither source can say, rather than a date
        // that might be wrong: a footer nobody can trust is worse than a
        // footer that admits it does not know.
        $v = self::codeVersion();
        if ($v !== null) {
            echo ' · Code last updated ', he(showDate($v['date'])),
                 ' with commit ', he($v['commit']);
            if (!empty($v['local'])) {
                echo ' plus uncommitted changes';
            }
        }
        echo '</div>', "\n";
        echo "</footer>\n";
        echo "</body>\n</html>\n";
    }

    /**
     * Which code this copy is: the short commit id and the date, or null when
     * neither source can say.
     *
     * Deliberately NOT `git log`: the live host is shared cPanel hosting with
     * no shell, where exec() is normally disabled, and a version line that
     * worked here and not there would be worse than none.  So both sources
     * are plain file reads.
     *
     * There are two of them because the two ways this gets deployed each
     * leave exactly one behind:
     *
     *   - `.git` itself, read as files.  This development machine and a
     *     cPanel Git deployment both have it.  It cannot go stale, so it
     *     decides the commit id.
     *   - `include/version.php`, written by bin/stamp_version.php from its
     *     post-commit hook.  This is the only thing that survives an upload
     *     of the files alone, which leaves no .git behind at all.
     *
     * Where both exist they are combined rather than ranked, and that is the
     * point of the pairing: .git gives the id, and the stamp -- but only if
     * it names that same commit -- gives the real commit date, which .git
     * cannot without decompressing an object that may be inside a pack.  A
     * stamp naming any other commit is stale and ignored, so a forgotten
     * hook cannot put a wrong date in the footer.
     *
     * The fallback date is the modification time of the ref, which is when
     * that commit arrived in this copy of the tree.  On a deployment that is
     * the deployment date, which is what "code last updated" means to
     * somebody reading the footer anyway.
     */
    public static function codeVersion(): ?array
    {
        if (self::$versionRead) {
            return self::$version;
        }
        self::$versionRead = true;

        $root  = dirname(__DIR__);
        $git   = self::gitVersion($root);
        $stamp = self::stampVersion($root);

        if ($git === null) {
            return self::$version = $stamp;
        }
        if ($stamp !== null && $stamp['commit'] === $git['commit']) {
            return self::$version = $stamp;
        }
        return self::$version = $git;
    }


    /** The generated stamp, or null if it is absent or does not parse. */
    private static function stampVersion(string $root): ?array
    {
        $file = $root . '/include/version.php';
        if (!is_readable($file)) {
            return null;
        }

        // A generated file is not a trusted one: it is read for two strings
        // and a flag, and anything else in it is ignored.
        $v = require $file;
        if (!is_array($v) || !preg_match('/^[0-9a-f]{7,40}$/', (string) ($v['commit'] ?? ''))
            || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) ($v['date'] ?? ''))) {
            return null;
        }
        return ['commit' => (string) $v['commit'], 'date' => (string) $v['date'],
                'local'  => !empty($v['local'])];
    }


    /** What .git says, read as plain files, or null if there is no .git. */
    private static function gitVersion(string $root): ?array
    {
        $dir  = $root . '/.git';
        $head = $dir . '/HEAD';
        if (!is_readable($head)) {
            return null;
        }

        $ref = trim((string) file_get_contents($head));
        if (!str_starts_with($ref, 'ref: ')) {
            // A detached HEAD holds the commit id itself.
            return self::shaAnd($ref, $head);
        }

        $path = substr($ref, 5);
        $loose = $dir . '/' . $path;
        if (is_readable($loose)) {
            return self::shaAnd(trim((string) file_get_contents($loose)), $loose);
        }

        // `git gc` moves the loose refs into one file, so a tree that has
        // ever been packed -- which a clone has -- has no refs/heads/master.
        $packed = $dir . '/packed-refs';
        if (!is_readable($packed)) {
            return null;
        }
        foreach (explode("\n", (string) file_get_contents($packed)) as $line) {
            if (str_ends_with(trim($line), ' ' . $path)) {
                return self::shaAnd(strtok(trim($line), ' '), $packed);
            }
        }
        return null;
    }


    /** A commit id and the date of the file that supplied it, checked. */
    private static function shaAnd(string $sha, string $from): ?array
    {
        if (!preg_match('/^[0-9a-f]{40}$/', $sha)) {
            return null;
        }
        $when = filemtime($from);
        return ['commit' => substr($sha, 0, 7),
                'date'   => date('Y-m-d', $when === false ? time() : $when)];
    }
}
