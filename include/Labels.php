<?php
// Membership database.  Copyright (c) 2026 Nick Gammon.
// BSD 3-Clause licence: see LICENSE in the project root.
// SPDX-License-Identifier: BSD-3-Clause

/**
 * Label sheets.
 *
 * The geometry lives in the label stationery table, one row per kind of sheet,
 * every measurement in millimetres.  That idea is borrowed from the Heidelberg
 * Historical Society's label table, so that printing onto a new brand of
 * stationery is data entry rather than a code change.  Nothing is shared with
 * that system.
 *
 * Where this differs: HHS renders SVG, converts it with Inkscape and merges
 * with qpdf.  That is fine on a machine you administer, but this application
 * is going onto shared cPanel hosting where neither binary exists and exec()
 * is usually disabled.  So a sheet here is an HTML page of absolutely
 * positioned millimetre boxes, printed by the browser.  Nothing needs
 * installing on the server, and "Save as PDF" in the print dialogue still
 * produces a PDF for anyone who wants one.
 *
 * The one cost is that the browser's print settings matter: margins must be
 * None and scale exactly 100%, or every measurement here is multiplied by
 * whatever the browser decided.  The sheet page says so, and the outline
 * option exists so a test page on plain paper can be held up against a real
 * sheet of labels before committing a sheet of stickers to it.
 */
class Labels
{
    /** All stationery definitions, the default first. */
    public static function all(): array
    {
        return Database::fetchAll(
            'SELECT * FROM `' . LABEL_TABLE . '` ORDER BY `Is_Default` DESC, `Description`'
        );
    }


    public static function find(?int $labelId): ?array
    {
        if ($labelId === null) {
            return null;
        }
        return Database::fetchOne(
            'SELECT * FROM `' . LABEL_TABLE . '` WHERE `Label_ID` = ?', [$labelId]
        );
    }


    /** The stationery to offer first: the one flagged default, else any. */
    public static function preferred(): ?array
    {
        return Database::fetchOne(
            'SELECT * FROM `' . LABEL_TABLE . '`
              ORDER BY `Is_Default` DESC, `Label_ID` LIMIT 1'
        );
    }


    public static function perSheet(array $row): int
    {
        return max(1, (int) $row['Label_Count_Across'] * (int) $row['Label_Count_Down']);
    }


    /**
     * Only one row may be the default.
     */
    public static function setDefault(int $labelId): void
    {
        Database::transaction(function () use ($labelId) {
            Database::execute('UPDATE `' . LABEL_TABLE . '` SET `Is_Default` = 0');
            Database::update(LABEL_TABLE, ['Is_Default' => 1], '`Label_ID` = ?', [$labelId]);
        });
    }


    /**
     * Check a stationery definition for measurements that cannot work, and
     * return the complaints.  Catching these here saves a wasted sheet.
     */
    public static function problems(array $f): array
    {
        $bad = [];

        $across = (int) $f['Label_Count_Across'];
        $down   = (int) $f['Label_Count_Down'];

        if ($f['Description'] === '') {
            $bad[] = 'Please give the stationery a description.';
        }
        if ($across < 1 || $down < 1) {
            $bad[] = 'There must be at least one label across and one down.';
        }
        if ((float) $f['Label_Width'] <= 0 || (float) $f['Label_Height'] <= 0) {
            $bad[] = 'A label must have a width and a height.';
        }
        if ((float) $f['Font_Size'] <= 0) {
            $bad[] = 'The font size must be greater than zero.';
        }

        // Does the grid actually fit on the sheet?
        $neededWidth = (float) $f['X_Offset']
                     + $across * (float) $f['Label_Width']
                     + max(0, $across - 1) * (float) $f['Horizontal_Gap'];
        $neededHeight = (float) $f['Y_Offset']
                      + $down * (float) $f['Label_Height']
                      + max(0, $down - 1) * (float) $f['Vertical_Gap'];

        if ($neededWidth > (float) $f['Page_Width'] + 0.5) {
            $bad[] = sprintf(
                'The labels do not fit across the page: %.1f mm needed, %.1f mm available.',
                $neededWidth, (float) $f['Page_Width']
            );
        }
        if ($neededHeight > (float) $f['Page_Height'] + 0.5) {
            $bad[] = sprintf(
                'The labels do not fit down the page: %.1f mm needed, %.1f mm available.',
                $neededHeight, (float) $f['Page_Height']
            );
        }

        if ((float) $f['Text_Inset_X'] * 2 >= (float) $f['Label_Width']) {
            $bad[] = 'The horizontal text inset leaves no room for any text.';
        }
        if ((float) $f['Text_Inset_Y'] >= (float) $f['Label_Height']) {
            $bad[] = 'The vertical text inset is taller than the label.';
        }

        return $bad;
    }


    /**
     * How many lines of the configured size fit in one label, so the caller
     * can warn that an address will be clipped rather than silently losing the
     * last line of somebody's street address.
     */
    public static function linesPerLabel(array $row): int
    {
        $usableMm = (float) $row['Label_Height'] - (float) $row['Text_Inset_Y'] * 2;
        $lineMm   = (float) $row['Font_Size'] * (float) $row['Line_Height'] * 25.4 / 72;
        return $lineMm > 0 ? max(1, (int) floor($usableMm / $lineMm)) : 1;
    }


    /**
     * The whole printable page.
     *
     * @param array $row     a stationery row
     * @param array $blocks  ordered label contents; each an array of text
     *                       lines.  An empty array leaves that position blank,
     *                       which is how a part-used sheet is skipped over.
     * @param array $opts    'outlines' => bool  draw the label edges
     *                       'heading'  => string  what this sheet is
     */
    public static function renderSheet(array $row, array $blocks, array $opts = []): string
    {
        $outlines = !empty($opts['outlines']);
        $heading  = (string) ($opts['heading'] ?? 'Labels');

        $pageW = (float) $row['Page_Width'];
        $pageH = (float) $row['Page_Height'];
        $perSheet = self::perSheet($row);
        $sheets   = max(1, (int) ceil(count($blocks) / $perSheet));

        $mm = fn(float $v): string => rtrim(rtrim(number_format($v, 2, '.', ''), '0'), '.') . 'mm';

        $out = [];
        $out[] = '<!doctype html>';
        $out[] = '<html lang="en"><head><meta charset="utf-8">';
        $out[] = '<meta name="viewport" content="width=device-width, initial-scale=1">';
        $out[] = '<title>' . he($heading) . '</title>';
        $out[] = '<style>';

        // @page must match the stationery, and the margin must be zero: the
        // offsets in the table are measured from the paper edge.
        $out[] = sprintf('@page { size: %s %s; margin: 0; }', $mm($pageW), $mm($pageH));
        $out[] = 'html, body { margin: 0; padding: 0; background: #e9e9e7; }';
        $out[] = sprintf(
            '.sheet { position: relative; box-sizing: border-box; width: %s; height: %s;'
            . ' background: #fff; overflow: hidden; margin: 0 auto 8mm; }',
            $mm($pageW), $mm($pageH)
        );
        $out[] = '.label { position: absolute; overflow: hidden; box-sizing: border-box; }';
        $out[] = sprintf(
            '.label { font-family: %s; font-size: %spt; line-height: %s; color: #000; }',
            $row['Font_Family'],
            rtrim(rtrim((string) $row['Font_Size'], '0'), '.'),
            rtrim(rtrim((string) $row['Line_Height'], '0'), '.')
        );
        $out[] = '.label div { white-space: pre-wrap; word-wrap: break-word; }';
        if ($outlines) {
            $out[] = '.label { outline: 0.2mm dashed #b00; outline-offset: -0.1mm; }';
        }

        // The instructions and the button must never appear on the paper.
        $out[] = '.controls { max-width: ' . $mm($pageW) . '; margin: 0 auto; padding: 8mm 0;'
               . ' font: 15px/1.5 system-ui, sans-serif; color: #222; }';
        $out[] = '.controls h1 { font-size: 1.15rem; margin: 0 0 .5rem; }';
        $out[] = '.controls ol { margin: .5rem 0 1rem; padding-left: 1.4rem; }';
        $out[] = '.controls li { margin: .2rem 0; }';
        $out[] = '.controls .warn { background: #fdf3dd; border: 1px solid #ecd79c; color: #7a5405;'
               . ' padding: .6rem .9rem; border-radius: 6px; margin: 0 0 1rem; }';
        $out[] = '.controls button, .controls a.btn { font: inherit; padding: .5rem 1.1rem;'
               . ' border-radius: 6px; border: 1px solid #8a4b2a; background: #8a4b2a; color: #fff;'
               . ' cursor: pointer; text-decoration: none; display: inline-block; }';
        $out[] = '.controls a.plain { background: none; color: #8a4b2a; border-color: #ccc; }';
        $out[] = '@media print {';
        $out[] = '  html, body { background: #fff; }';
        $out[] = '  .controls { display: none !important; }';
        $out[] = '  .sheet { margin: 0; box-shadow: none; page-break-after: always; }';
        $out[] = '  .sheet:last-of-type { page-break-after: auto; }';
        $out[] = '}';
        $out[] = '@media screen { .sheet { box-shadow: 0 1px 6px rgba(0,0,0,.25); } }';
        $out[] = '</style></head><body>';

        // ---- On-screen instructions -------------------------------------
        $out[] = '<div class="controls">';
        $out[] = '<h1>' . he($heading) . '</h1>';
        $out[] = '<p>' . count($blocks) . ' label position'
               . (count($blocks) === 1 ? '' : 's') . ' on ' . $sheets . ' sheet'
               . ($sheets === 1 ? '' : 's') . ' of <strong>'
               . he($row['Description']) . '</strong>.</p>';
        $out[] = '<p class="warn"><strong>Before you print:</strong> in the print dialogue set '
               . 'margins to <strong>None</strong> and scale to <strong>100%</strong>. '
               . 'If the browser is left to "fit to page" it will shrink everything and '
               . 'nothing will line up.</p>';
        $out[] = '<ol>';
        $out[] = '<li>Choose paper size A4 and portrait.</li>';
        $out[] = '<li>Turn off headers and footers.</li>';
        $out[] = '<li>Print a test page on plain paper first and hold it against a sheet '
               . 'of labels. If it is out, adjust the top and left offsets on the '
               . 'stationery page by the difference.</li>';
        $out[] = '</ol>';
        $out[] = '<p><button type="button" onclick="window.print()">Print</button> '
               . '<a class="btn plain" href="#" onclick="window.close(); return false;">Close</a></p>';
        $out[] = '</div>';

        // ---- The sheets --------------------------------------------------
        $index  = 0;
        $across = (int) $row['Label_Count_Across'];
        $down   = (int) $row['Label_Count_Down'];

        for ($sheet = 0; $sheet < $sheets; $sheet++) {
            $out[] = '<div class="sheet">';

            for ($y = 0; $y < $down; $y++) {
                for ($x = 0; $x < $across; $x++) {
                    $block = $blocks[$index] ?? null;
                    $index++;

                    // Past the end of the data.  Normally that means stop
                    // drawing, but a test print wants the whole grid: the
                    // point of it is to hold the paper against a real sheet of
                    // labels and check every position, not just the ones that
                    // happen to have an address in them today.
                    if ($block === null && !$outlines) {
                        continue;
                    }

                    $lines = $block === null ? [] : array_values(array_filter(
                        array_map('trim', $block),
                        fn($l) => $l !== ''
                    ));
                    if (!$lines && !$outlines) {
                        continue;                       // deliberately blank position
                    }

                    $left = (float) $row['X_Offset']
                          + ((float) $row['Label_Width'] + (float) $row['Horizontal_Gap']) * $x;
                    $top  = (float) $row['Y_Offset']
                          + ((float) $row['Label_Height'] + (float) $row['Vertical_Gap']) * $y;

                    $out[] = sprintf(
                        '<div class="label" style="left:%s;top:%s;width:%s;height:%s;padding:%s %s;">',
                        $mm($left), $mm($top),
                        $mm((float) $row['Label_Width']), $mm((float) $row['Label_Height']),
                        $mm((float) $row['Text_Inset_Y']), $mm((float) $row['Text_Inset_X'])
                    );
                    foreach ($lines as $line) {
                        $out[] = '<div>' . he($line) . '</div>';
                    }
                    $out[] = '</div>';
                }
            }

            $out[] = '</div>';
        }

        $out[] = '</body></html>';
        return implode("\n", $out) . "\n";
    }
}
