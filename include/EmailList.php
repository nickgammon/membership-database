<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Building an email list from a set of members.
 *
 * The job is less trivial than it looks, because of three things a naive
 * "SELECT the email addresses" misses:
 *
 *  - Two members in one household often share an address. Sending to it twice
 *    is rude, so addresses are de-duplicated — but which members shared one is
 *    worth reporting, because it explains why the count is lower than the
 *    number of members selected.
 *  - A member may have several addresses. Usually a mailing wants one each,
 *    the preferred one; occasionally it wants all of them.
 *  - Members with no address at all must be named, not silently dropped. The
 *    whole point of a mailing list is that everybody gets the newsletter, and
 *    the gaps are what the secretary needs to chase.
 */
class EmailList
{
    /**
     * How many addresses go in one batch, from the config file.  Mail
     * providers cap recipients per hour, so a long list has to be sent in
     * instalments.
     */
    public static function batchSize(): int
    {
        return max(1, (int) config('email_batch_size', 90));
    }


    /**
     * Turn member rows into a de-duplicated list of addresses.
     *
     * Each member row needs Member_ID, Given_Name, Family_Name, Organisation
     * and Emails (an array of their addresses, preferred first).
     *
     * @param  string $scope 'preferred' for one address each, 'all' for every one
     * @return array{entries: array, noEmail: array, shared: array}
     */
    public static function build(array $members, string $scope = 'preferred'): array
    {
        $entries = [];
        $noEmail = [];
        $seen    = [];       // lower-cased address => index into $entries
        $shared  = [];       // lower-cased address => list of member names

        foreach ($members as $m) {
            $emails = $m['Emails'] ?? [];

            if (!$emails) {
                $noEmail[] = $m;
                continue;
            }

            if ($scope !== 'all') {
                $emails = [reset($emails)];     // the preferred one is first
            }

            foreach ($emails as $email) {
                $key = strtolower(trim($email));
                if ($key === '') {
                    continue;
                }

                if (isset($seen[$key])) {
                    // Somebody already has this address. Record the sharing so
                    // it can be explained, and do not send twice.
                    $shared[$key][] = self::nameOf($m);
                    continue;
                }

                $seen[$key] = count($entries);
                $entries[]  = [
                    'email'  => trim($email),
                    'name'   => self::nameOf($m),
                    'member' => (int) $m['Member_ID'],
                ];
            }
        }

        // A shared address needs the first holder named too, or the report
        // reads as though only the second member had it.
        foreach ($shared as $key => $names) {
            $first = $entries[$seen[$key]]['name'] ?? '';
            if ($first !== '') {
                $shared[$key] = array_merge([$first], $names);
            }
        }

        return ['entries' => $entries, 'noEmail' => $noEmail, 'shared' => $shared];
    }


    /**
     * The list as it should be pasted into a mail program.
     *
     * $withNames produces "Marjorie Haldane" <m@example.com>, which most mail
     * programs understand and which makes a mis-addressed message easier to
     * spot. A bare address list is the safer default, because a few older
     * programs mangle the quoted form.
     */
    public static function format(array $entries, string $separator = ',', bool $withNames = false): string
    {
        $parts = [];
        foreach ($entries as $e) {
            if ($withNames && $e['name'] !== '') {
                // Strip anything that would break the quoted form.
                $name = str_replace(['"', '\\', ',', ';', '<', '>'], '', $e['name']);
                $parts[] = '"' . $name . '" <' . $e['email'] . '>';
            } else {
                $parts[] = $e['email'];
            }
        }

        // One per line, so a long batch can be read and checked. Mail programs
        // accept newlines after the separator.
        return implode($separator . "\n", $parts);
    }


    /**
     * A mailto: link for one batch, or null if it would be too long.
     *
     * Browsers and mail programs truncate very long URLs without warning,
     * which would silently drop recipients, so anything approaching the limit
     * is better copied and pasted by hand.
     */
    public static function mailtoLink(array $entries, string $societyEmail = ''): ?string
    {
        $bcc = implode(',', array_column($entries, 'email'));
        $url = 'mailto:' . rawurlencode($societyEmail) . '?bcc=' . rawurlencode($bcc);

        return strlen($url) <= 1800 ? $url : null;
    }


    /**
     * The display name for an address, as "Dr Keith Mortlake".
     *
     * Same rule as a mailing label: the salutation goes in front of a personal
     * name only, so an institutional member — which has no personal name at
     * all — is addressed by its own name and not "Ms State Library".
     */
    private static function nameOf(array $m): string
    {
        $name = trim(($m['Given_Name'] ?? '') . ' ' . ($m['Family_Name'] ?? ''));

        if ($name === '') {
            return trim((string) ($m['Organisation'] ?? ''));
        }

        $salutation = trim((string) ($m['Salutation'] ?? ''));
        return $salutation !== '' ? $salutation . ' ' . $name : $name;
    }
}
