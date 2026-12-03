<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * The membership year.
 *
 * Only enough of it to suggest sensible dates. Nothing here decides anything
 * on its own: how a payment maps to a period has not been settled with the
 * society, so these work out what to *offer* an editor, who can always type
 * something else.
 */
class Membership
{
    /**
     * The day the membership year ends, as MM-DD, from the config file.
     * The society's runs 1 July to 30 June; another society's will not.
     */
    public static function yearEndDay(): string
    {
        $value = (string) config('membership_year_end', '06-30');
        return preg_match('/^\d{2}-\d{2}$/', $value) ? $value : '06-30';
    }


    /**
     * The next end of the membership year on or after a given date.
     */
    public static function yearEndOnOrAfter(string $date): string
    {
        $year = (int) substr($date, 0, 4);
        $end  = $year . '-' . self::yearEndDay();

        // Already past this year's end, so the next one is a year later.
        return $end >= $date ? $end : ($year + 1) . '-' . self::yearEndDay();
    }


    /**
     * The period a payment taken today would most likely cover, given what
     * the member has already paid to.
     *
     * Paid up until some future date: the renewal runs to the following year
     * end, so their membership continues unbroken. Lapsed, or never recorded:
     * the next year end from today, because a payment now buys the current
     * year rather than retrospectively covering the gap.
     */
    public static function suggestedPeriodEnd(?string $paidUntil): string
    {
        $today = date('Y-m-d');

        if ($paidUntil !== null && $paidUntil >= $today) {
            // The first year end strictly after what they have already paid
            // for.  Taking "a year from their paid-until date" instead would
            // hand somebody paid to an odd date — 15 March, say, as an
            // imported register will certainly contain — fifteen months
            // rather than bringing them onto the society's own cycle.
            return self::yearEndOnOrAfter(date('Y-m-d', strtotime($paidUntil . ' +1 day')));
        }

        return self::yearEndOnOrAfter($today);
    }
}
