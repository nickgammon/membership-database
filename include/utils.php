<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Small helpers used everywhere.
 *
 * he() is the important one: the universal HTML-escape shorthand.  Every piece
 * of member-supplied or database-supplied text must pass through it on the way
 * to the browser.
 */


/**
 * HTML-escape for output.  Short name because it appears constantly.
 */
function he(?string $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}


/**
 * Escape and convert newlines to <br> — for multi-line values such as
 * postal addresses.  Escaping happens first, so this is still safe.
 */
function hebr(?string $s): string
{
    return nl2br(he($s), false);
}


/**
 * Read a trimmed string from POST.
 */
/**
 * Line endings as LF, however the browser sent them.
 *
 * A browser submits a textarea as CRLF whatever the value it was given held,
 * because that is what the form-encoding rules say.  The database holds LF.
 * So a multi-line value loaded from a row and posted straight back compares
 * unequal to the row it came from, and the first editor to amend an address
 * was told somebody else had changed it -- which nobody had.  Pressing Save
 * again then stored the CRLF, so the row healed itself and the fault looked
 * intermittent.
 *
 * Normalising on the way in, at every reader, is what keeps a stored value
 * and a posted baseline comparable.  CR on its own is included for the sake
 * of completeness; nothing emits it any more.
 */
function lf(string $value): string
{
    return str_replace(["\r\n", "\r"], "\n", $value);
}


function postStr(string $name, string $default = ''): string
{
    $v = $_POST[$name] ?? $default;
    return is_string($v) ? trim(lf($v)) : $default;
}


/**
 * Read an integer from POST or GET, or null if absent/blank/non-numeric.
 */
function reqInt(string $name): ?int
{
    $v = $_POST[$name] ?? $_GET[$name] ?? null;
    if ($v === null || $v === '' || !is_scalar($v) || !preg_match('/^-?\d+$/', (string) $v)) {
        return null;
    }
    return (int) $v;
}


/**
 * Read a trimmed string from GET.
 */
function getStr(string $name, string $default = ''): string
{
    $v = $_GET[$name] ?? $default;
    return is_string($v) ? trim($v) : $default;
}


/**
 * A date from POST as YYYY-MM-DD, or null if blank.  Returns false if the text
 * is present but not a real date, so callers can tell "empty" from "wrong".
 */
function postDate(string $name): string|false|null
{
    $v = postStr($name);
    if ($v === '') {
        return null;
    }
    $d = DateTime::createFromFormat('Y-m-d', $v);
    if (!$d || $d->format('Y-m-d') !== $v) {
        return false;
    }
    return $v;
}


/**
 * The client's IP address, for the audit trail.  Shared hosting usually sits
 * behind a proxy, so trust an X-Forwarded-For only when the config says to.
 */
function clientIp(): string
{
    if (!empty(config('trust_proxy')) && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
        $parts = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
        return substr(trim($parts[0]), 0, 45);
    }
    return substr($_SERVER['REMOTE_ADDR'] ?? 'cli', 0, 45);
}


/**
 * Current local time formatted for a DATETIME column.
 */
function nowSql(): string
{
    return date('Y-m-d H:i:s');
}


/**
 * A configuration value by dotted path, e.g. config('society.name').
 */
function config(string $path, mixed $default = null): mixed
{
    global $config;
    $node = $config;
    foreach (explode('.', $path) as $key) {
        if (!is_array($node) || !array_key_exists($key, $node)) {
            return $default;
        }
        $node = $node[$key];
    }
    return $node;
}


/**
 * Redirect and stop.  Relative to the application root.
 */
function redirect(string $where): never
{
    header('Location: ' . $where);
    exit;
}


/**
 * The per-session CSRF token, created on first use.
 */
function csrfToken(): string
{
    if (empty($_SESSION['csrf'])) {
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf'];
}


/**
 * A hidden input carrying the CSRF token, for inclusion in every POST form.
 */
function csrfField(): string
{
    return '<input type="hidden" name="csrf" value="' . he(csrfToken()) . '">';
}


/**
 * Abort unless this POST carried a matching CSRF token.
 */
function requireCsrf(): void
{
    $sent = $_POST['csrf'] ?? '';
    if (!is_string($sent) || !hash_equals(csrfToken(), $sent)) {
        http_response_code(400);
        exit('Your form submission could not be verified. Please go back, reload the page and try again.');
    }
}


/**
 * Remember a one-off message to show after a redirect.
 */
function setFlash(string $message, string $kind = 'ok'): void
{
    $_SESSION['flash'] = ['message' => $message, 'kind' => $kind];
}


/**
 * Collect and clear the pending flash message, if any.
 */
function takeFlash(): ?array
{
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    return $f;
}


/**
 * Format a YYYY-MM-DD database date for display; blank for null.
 */
function showDate(?string $date): string
{
    if (!$date || $date === '0000-00-00') {
        return '';
    }
    $t = strtotime($date);
    return $t ? date('j M Y', $t) : $date;
}
