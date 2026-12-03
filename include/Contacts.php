<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Checking and tidying contact details as they are entered.
 *
 * A contact type's Kind decides what its values mean, so Kind is also what
 * decides how they are checked.  Adding a new contact type on the contact
 * types page therefore gets the right validation for free, without any code
 * change, so long as it is given a sensible Kind.
 *
 * Everything here is deliberately forgiving about *format* and strict about
 * *sense*: "(03) 9876 5432" and "+61 3 9876 5432" are both accepted as typed,
 * because a membership register is a record of what the member told you, not a
 * normalised dataset.  Dates are the exception — they are stored as YYYY-MM-DD
 * so they can be compared and sorted, whatever was typed in.
 */
class Contacts
{
    /**
     * Date formats accepted on input, tried in this order.  Australian
     * day-first ordering comes before anything ambiguous, so 3/4/1950 is the
     * third of April and not the fourth of March.
     */
    private const DATE_FORMATS = [
        'Y-m-d', 'd/m/Y', 'j/n/Y', 'd-m-Y', 'j-n-Y', 'd.m.Y', 'j.n.Y',
        'j M Y', 'd M Y', 'j F Y', 'd F Y', 'Y/m/d',
    ];


    /**
     * Check and tidy one value for a given Kind.
     *
     * Returns the value to store, or null if it will not do, in which case
     * $error is set to something an editor can act on.
     */
    public static function clean(string $kind, string $value, ?string &$error = null): ?string
    {
        $error = null;
        $value = lf(trim($value));

        if ($value === '') {
            return '';                       // the caller treats empty as "remove this"
        }

        return match ($kind) {
            'email'   => self::cleanEmail($value, $error),
            'phone'   => self::cleanPhone($value, $error),
            'date'    => self::cleanDate($value, $error),
            'url'     => self::cleanUrl($value, $error),
            'handle'  => ltrim($value, '@'),
            default   => $value,             // address, other: as typed
        };
    }


    private static function cleanEmail(string $value, ?string &$error): ?string
    {
        // Collapse the stray spaces that come from copying out of a document,
        // which are the commonest reason a perfectly good address fails.
        $value = preg_replace('/\s+/', '', $value);

        if (!filter_var($value, FILTER_VALIDATE_EMAIL)) {
            $error = 'is not valid — check for a missing @ or a typing slip';
            return null;
        }
        if (!str_contains(substr($value, strrpos($value, '@')), '.')) {
            $error = 'has no domain after the @';
            return null;
        }
        return $value;
    }


    private static function cleanPhone(string $value, ?string &$error): ?string
    {
        // Letters in a phone number are almost always a note that belongs in
        // the member's Notes instead, or a wrong field.
        if (preg_match('/[A-Za-z]/', $value)) {
            $error = 'should be digits only — put any explanation in the member\'s notes';
            return null;
        }
        if (!preg_match('/^[0-9 ()+\-.]+$/', $value)) {
            $error = 'has characters that do not belong in a phone number';
            return null;
        }
        if (strlen(preg_replace('/\D/', '', $value)) < 6) {
            $error = 'is too short to be a phone number';
            return null;
        }
        return $value;
    }


    private static function cleanUrl(string $value, ?string &$error): ?string
    {
        // People type example.com, not https://example.com.
        if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $value)) {
            $value = 'https://' . $value;
        }
        if (!filter_var($value, FILTER_VALIDATE_URL)) {
            $error = 'does not look like a web address';
            return null;
        }
        return $value;
    }


    /**
     * Accept a date in any of the usual written forms and store it as
     * YYYY-MM-DD.
     */
    private static function cleanDate(string $value, ?string &$error): ?string
    {
        $value = preg_replace('/\s+/', ' ', trim($value));

        foreach (self::DATE_FORMATS as $format) {
            $d = DateTime::createFromFormat('!' . $format, $value);
            // createFromFormat happily turns 31/02/1950 into the 3rd of March,
            // so insist the result formats back to exactly what was given.
            if ($d !== false && strcasecmp($d->format($format), $value) === 0) {
                $year = (int) $d->format('Y');
                if ($year < 1850 || $year > (int) date('Y') + 10) {
                    $error = 'has a year of ' . $year . ', which looks like a typing slip';
                    return null;
                }
                return $d->format('Y-m-d');
            }
        }

        $error = 'is not a date I can read — try 3/4/1950, 3 Apr 1950 or 1950-04-03';
        return null;
    }


    /**
     * How a value of this Kind should be shown for display.  Dates are stored
     * unambiguously but read better written out.
     */
    public static function display(string $kind, ?string $value): string
    {
        if ($kind === 'date' && $value !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return showDate($value);
        }
        return (string) $value;
    }


    /**
     * The HTML input type to use for a Kind, so the browser offers a date
     * picker or an email keyboard.  The real checking is still done on the
     * server; this only makes the right thing easier to type.
     */
    public static function inputType(string $kind, ?string $currentValue = null): string
    {
        if ($kind === 'date') {
            // A date input can only show YYYY-MM-DD.  If what is stored is
            // something else — an odd value from an import, say — fall back to
            // a plain box so the editor can see and correct it rather than
            // being shown an empty field.
            if ($currentValue === null || $currentValue === ''
                || preg_match('/^\d{4}-\d{2}-\d{2}$/', $currentValue)) {
                return 'date';
            }
            return 'text';
        }

        return match ($kind) {
            'email' => 'email',
            'phone' => 'tel',
            'url'   => 'url',
            default => 'text',
        };
    }
}
