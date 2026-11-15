<?php

namespace App\Services\Products\Drawings;

/**
 * SVG building blocks of the auto-drawn roll images (S11b spec §2): 1200 × 1200 canvas, stroke lettering (no fonts),
 * dimension lines with filled arrowheads, zigzag break edges. Coordinates are rounded to 2 decimals (half away from
 * zero) so the same inputs always give byte-identical files. Ported from the approved mockup's MLDraw script.
 */
final class Svg
{
    public const SIZE = 1200;

    public const MARGIN = 90;

    public const BOX = 1020;

    /** Lettering: cap height px, stroke px, glyph spacing (glyph units). */
    public const CAP = 52;

    public const TEXT_STROKE = 6.5;

    public const GLYPH_SPACING = 1.8;

    public const DIM = '#4A4E55';

    public const DIM_WIDTH = 3;

    public const EXT_GAP = 12;

    public const EXT_OVER = 14;

    public const ARROW_LENGTH = 22;

    public const ARROW_HALF = 8;

    public const TEXT_GAP = 16;

    public const SHADOW = '#E3E0D8';

    /**
     * Stroke glyphs on a 10-unit cap height (y 0 = cap line, y 10 = baseline): [advance, path]. Verbatim from the spec.
     *
     * @var array<string, array{0: float|int, 1: string}>
     */
    public const GLYPHS = [
        '0' => [6, 'M3 0C1 0 0 1.8 0 5C0 8.2 1 10 3 10C5 10 6 8.2 6 5C6 1.8 5 0 3 0Z'],
        '1' => [6, 'M1.4 2.2L3.8 0L3.8 10'],
        '2' => [6, 'M0.3 2.3C0.6 0.8 1.6 0 3 0C4.6 0 5.7 1 5.7 2.6C5.7 4.1 4.8 5.1 3.3 6.4L0.1 10L6 10'],
        '3' => [6, 'M0.4 1.3C1 0.4 1.9 0 3 0C4.6 0 5.6 1 5.6 2.5C5.6 4 4.4 4.8 2.7 4.8C4.6 4.8 6 5.8 6 7.4C6 9 4.7 10 3 10C1.8 10 0.8 9.6 0.1 8.7'],
        '4' => [6, 'M4.6 10L4.6 0L0 7L6 7'],
        '5' => [6, 'M5.6 0L1 0L0.5 4.6C1.2 4.1 2 3.8 3 3.8C4.9 3.8 6 5 6 6.9C6 8.8 4.8 10 3 10C1.8 10 0.8 9.5 0.2 8.6'],
        '6' => [6, 'M5.2 0.8C4.6 0.3 3.9 0 3.1 0C1.1 0 0 2.1 0 5.4C0 8.4 1.2 10 3.1 10C4.9 10 6 8.7 6 6.9C6 5.1 4.9 3.9 3.2 3.9C1.7 3.9 0.5 4.8 0 6.2'],
        '7' => [6, 'M0 0L6 0L2.2 10'],
        '8' => [6, 'M3 4.7C1.5 4.7 0.5 3.8 0.5 2.4C0.5 1 1.5 0 3 0C4.5 0 5.5 1 5.5 2.4C5.5 3.8 4.5 4.7 3 4.7C1.2 4.7 0 5.7 0 7.3C0 8.9 1.2 10 3 10C4.8 10 6 8.9 6 7.3C6 5.7 4.8 4.7 3 4.7Z'],
        '9' => [6, 'M0.8 9.2C1.4 9.7 2.1 10 2.9 10C4.9 10 6 7.9 6 4.6C6 1.6 4.8 0 2.9 0C1.1 0 0 1.3 0 3.1C0 4.9 1.1 6.1 2.8 6.1C4.3 6.1 5.5 5.2 6 3.8'],
        ',' => [2, 'M1.3 9.3L0.6 11.8'],
        '.' => [2, 'M1 9.6L1 9.7'],
        ' ' => [3, ''],
        '≈' => [6, 'M0 3.4C1 2.4 2 2.4 3 3.4C4 4.4 5 4.4 6 3.4M0 6.8C1 5.8 2 5.8 3 6.8C4 7.8 5 7.8 6 6.8'],
        'Ø' => [8, 'M4 0.6C1.8 0.6 0 2.6 0 5.3C0 8 1.8 10 4 10C6.2 10 8 8 8 5.3C8 2.6 6.2 0.6 4 0.6ZM0.3 10.6L7.7 0'],
        'I' => [1, 'M0.5 0L0.5 10'],
        'N' => [5.6, 'M0 10L0 0L5.6 10L5.6 0'],
        'O' => [7, 'M3.5 0C1.4 0 0 2 0 5C0 8 1.4 10 3.5 10C5.6 10 7 8 7 5C7 2 5.6 0 3.5 0Z'],
        'U' => [5.8, 'M0 0L0 6.6C0 8.8 1.1 10 2.9 10C4.7 10 5.8 8.8 5.8 6.6L5.8 0'],
        'T' => [6, 'M0 0L6 0M3 0L3 10'],
    ];

    /**
     * A coordinate: rounded to 2 decimals, no trailing zeros, never "-0".
     */
    public static function n(float|int $value): string
    {
        $rounded = round((float) $value, 2);

        if ($rounded == 0.0) {
            return '0';
        }

        return rtrim(rtrim(number_format($rounded, 2, '.', ''), '0'), '.');
    }

    /**
     * A caption number: up to 1 decimal, trailing ",0" dropped, decimal comma (58 · 25,4).
     */
    public static function caption(float|int $value): string
    {
        $rounded = round((float) $value, 1);

        if ($rounded == 0.0) {
            return '0';
        }

        return str_replace('.', ',', rtrim(rtrim(number_format($rounded, 1, '.', ''), '0'), '.'));
    }

    private static function unit(): float
    {
        return self::CAP / 10;
    }

    /**
     * Width in px of a caption drawn with the glyph table.
     */
    public static function textWidth(string $text): float
    {
        $width = 0.0;

        foreach (mb_str_split($text) as $index => $char) {
            $width += self::GLYPHS[$char][0] + ($index > 0 ? self::GLYPH_SPACING : 0);
        }

        return $width * self::unit();
    }

    /**
     * A caption as stroked glyph paths. $y is the baseline; $anchor start | middle | end; $rotate -90 for vertical dims.
     */
    public static function text(string $text, float $x, float $y, string $anchor = 'middle', int $rotate = 0, string $colour = self::DIM): string
    {
        $width = self::textWidth($text);
        $x0 = match ($anchor) {
            'middle' => -$width / 2,
            'end' => -$width,
            default => 0.0,
        };
        $paths = '';
        $cursor = 0.0;

        foreach (mb_str_split($text) as $char) {
            [$advance, $path] = self::GLYPHS[$char];

            if ($path !== '') {
                $paths .= '<path transform="translate('.self::n($cursor).' 0)" d="'.$path.'"/>';
            }

            $cursor += $advance + self::GLYPH_SPACING;
        }

        return '<g transform="translate('.self::n($x).' '.self::n($y).')'.($rotate !== 0 ? ' rotate('.$rotate.')' : '')
            .' translate('.self::n($x0).' '.self::n(-self::CAP).') scale('.self::n(self::unit()).')"'
            .' fill="none" stroke="'.$colour.'" stroke-width="'.self::n(self::TEXT_STROKE / self::unit()).'" stroke-linecap="round" stroke-linejoin="round">'
            .$paths.'</g>';
    }

    /**
     * A filled arrowhead with its tip at ($x, $y), pointing l | r | u | d.
     */
    public static function arrow(float $x, float $y, string $direction): string
    {
        $l = self::ARROW_LENGTH;
        $h = self::ARROW_HALF;
        $points = match ($direction) {
            'l' => [$x, $y, $x + $l, $y - $h, $x + $l, $y + $h],
            'r' => [$x, $y, $x - $l, $y - $h, $x - $l, $y + $h],
            'u' => [$x, $y, $x - $h, $y + $l, $x + $h, $y + $l],
            default => [$x, $y, $x - $h, $y - $l, $x + $h, $y - $l],
        };
        $p = array_map(fn (float|int $value): string => self::n($value), $points);

        return '<path d="M'.$p[0].' '.$p[1].'L'.$p[2].' '.$p[3].'L'.$p[4].' '.$p[5].'Z" fill="'.self::DIM.'"/>';
    }

    public static function line(float $x1, float $y1, float $x2, float $y2, float|int $width = self::DIM_WIDTH): string
    {
        return '<line x1="'.self::n($x1).'" y1="'.self::n($y1).'" x2="'.self::n($x2).'" y2="'.self::n($y2).'" stroke="'.self::DIM.'" stroke-width="'.self::n($width).'" stroke-linecap="butt"/>';
    }

    /**
     * A horizontal dimension from $x1 to $x2: extension lines from the object edge $yObject (null = none), the line at
     * $yLine, the caption above ('up') or below ('down'). Under 60 px the arrows sit outside, pointing in.
     */
    public static function dimH(float $x1, float $x2, ?float $yObject, float $yLine, string $label, string $side): string
    {
        $sign = $side === 'down' ? 1 : -1;
        $out = '';

        if ($yObject !== null) {
            $out .= self::line($x1, $yObject + $sign * self::EXT_GAP, $x1, $yLine + $sign * self::EXT_OVER, 2)
                .self::line($x2, $yObject + $sign * self::EXT_GAP, $x2, $yLine + $sign * self::EXT_OVER, 2);
        }

        if ($x2 - $x1 >= 2 * self::ARROW_LENGTH + 16) {
            $out .= self::line($x1, $yLine, $x2, $yLine).self::arrow($x1, $yLine, 'l').self::arrow($x2, $yLine, 'r');
        } else {
            $out .= self::line($x1 - self::ARROW_LENGTH - 30, $yLine, $x2 + self::ARROW_LENGTH + 30, $yLine)
                .self::arrow($x1, $yLine, 'r').self::arrow($x2, $yLine, 'l');
        }

        $baseline = $side === 'down' ? $yLine + self::TEXT_GAP + self::CAP : $yLine - self::TEXT_GAP;

        return $out.self::text($label, ($x1 + $x2) / 2, $baseline);
    }

    /**
     * A vertical dimension from $y1 to $y2 left of an object ($xObject = its edge, $xLine = the line).
     */
    public static function dimV(float $y1, float $y2, float $xObject, float $xLine, string $label): string
    {
        $out = self::line($xObject - self::EXT_GAP, $y1, $xLine - self::EXT_OVER, $y1, 2)
            .self::line($xObject - self::EXT_GAP, $y2, $xLine - self::EXT_OVER, $y2, 2);

        if ($y2 - $y1 >= 2 * self::ARROW_LENGTH + 16) {
            $out .= self::line($xLine, $y1, $xLine, $y2).self::arrow($xLine, $y1, 'u').self::arrow($xLine, $y2, 'd');
        } else {
            $out .= self::line($xLine, $y1 - self::ARROW_LENGTH - 30, $xLine, $y2 + self::ARROW_LENGTH + 30)
                .self::arrow($xLine, $y1, 'd').self::arrow($xLine, $y2, 'u');
        }

        return $out.self::text($label, $xLine - self::TEXT_GAP, ($y1 + $y2) / 2, 'middle', -90);
    }

    /**
     * Zigzag break-edge points from $x0 to $x1 at $y (12 px step, amplitude $amp, up or down).
     *
     * @return list<string>
     */
    public static function zig(float $x0, float $x1, float $y, float $amp, bool $up): array
    {
        $points = [];
        $x = $x0;
        $k = 0;

        while ($x < $x1) {
            $points[] = self::n($x).' '.self::n($y + ($k % 2 === 1 ? ($up ? -$amp : $amp) : 0));
            $x += 12;
            $k++;
        }

        $points[] = self::n($x1).' '.self::n($y);

        return $points;
    }

    /**
     * A rectangle with zigzag top and bottom edges (a strip that continues).
     */
    public static function stripPath(float $x, float $y, float $width, float $height, float $amp): string
    {
        $top = self::zig($x, $x + $width, $y, $amp, true);
        $bottom = array_reverse(self::zig($x, $x + $width, $y + $height, $amp, false));

        return 'M'.implode('L', $top).'L'.implode('L', $bottom).'Z';
    }

    /**
     * The whole document: shared checker pattern + $defs, a white background, then $body.
     */
    public static function document(string $body, string $defs = ''): string
    {
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1200 1200" width="1200" height="1200">'
            .'<defs><pattern id="chk" width="40" height="40" patternUnits="userSpaceOnUse">'
            .'<rect width="40" height="40" fill="#FFFFFF"/><rect width="20" height="20" fill="#E4E4E4"/><rect x="20" y="20" width="20" height="20" fill="#E4E4E4"/></pattern>'
            .$defs.'</defs><rect width="1200" height="1200" fill="#FFFFFF"/>'.$body.'</svg>';
    }
}
