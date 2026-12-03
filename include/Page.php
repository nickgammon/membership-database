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
        echo '<link rel="stylesheet" href="esa.css?v=17">', "\n";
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
        echo '</div>', "\n";
        echo "</footer>\n";
        echo "</body>\n</html>\n";
    }
}
