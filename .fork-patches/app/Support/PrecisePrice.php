<?php

namespace App\Support;

/**
 * Fork: unit prices and costs with up to four decimals (e.g. 0.0125 a unit).
 *
 * Money elsewhere is whole cents. A unit price keeps its exactness in a "cents with
 * fractions" sidecar column (1.25 cents = 0.0125), set only when the price really has
 * sub-cent places; the ordinary whole-cents column still holds the rounded figure, so
 * everything that reads it keeps working. Line totals are still whole cents.
 */
final class PrecisePrice
{
    /** Decimal places a typed unit price may have. */
    public const PLACES = 4;

    /**
     * Parse a typed unit price ("0.0125", "1,234.5", ".05") to a plain decimal string
     * with exactly four places, or null when it is not one (more than four places, text).
     */
    public static function tryParse(string $value): ?string
    {
        $clean = preg_replace('/[\s,]/', '', trim($value));

        if ($clean === null || ! preg_match('/^-?(\d+(\.\d{1,4})?|\.\d{1,4})$/', $clean)) {
            return null;
        }

        $negative = str_starts_with($clean, '-');
        $clean = ltrim($clean, '-');
        [$whole, $fraction] = str_contains($clean, '.') ? explode('.', $clean, 2) : [$clean, ''];
        $whole = $whole === '' ? '0' : $whole;
        $out = $whole.'.'.substr(str_pad($fraction, 4, '0'), 0, 4);

        return $negative ? '-'.$out : $out;
    }

    /**
     * Whole cents of a typed price, rounded half away from zero (0.0125 -> 1).
     */
    public static function toCents(string $parsed): int
    {
        return self::roundHalfAway(bcmul($parsed, '100', 4));
    }

    /**
     * The sidecar value for a typed price: its cents with fractions ("1.2500"), or null
     * when the price is a whole number of cents and needs no sidecar.
     */
    public static function sidecar(string $parsed): ?string
    {
        $cents = bcmul($parsed, '100', 4);

        return bccomp($cents, bcadd((string) self::roundHalfAway($cents), '0', 4), 4) === 0 ? null : $cents;
    }

    /**
     * quantity × a unit price held as cents with fractions, in whole cents.
     */
    public static function lineCents(string $quantity, string $unitCentsPrecise): int
    {
        return self::roundHalfAway(bcmul($quantity, $unitCentsPrecise, 8));
    }

    /**
     * The decimal string to show in an input again: 0.0125, 12.50 (never fewer than two places).
     */
    public static function display(int $cents, ?string $centsPrecise): string
    {
        $units = $centsPrecise !== null ? bcdiv($centsPrecise, '100', 6) : bcdiv((string) $cents, '100', 2);
        [$whole, $fraction] = array_pad(explode('.', $units, 2), 2, '');
        $fraction = rtrim($fraction, '0');

        return $whole.'.'.str_pad(substr($fraction, 0, 4), 2, '0');
    }

    /**
     * A per-unit cost in cents that has a fraction of a cent, as the sidecar string
     * ("1.250000"); null when it is a whole number of cents (no sidecar needed).
     */
    public static function fractionOrNull(float $cents): ?string
    {
        return abs($cents - round($cents)) < 0.0000005 ? null : number_format($cents, 6, '.', '');
    }

    private static function roundHalfAway(string $value): int
    {
        $negative = str_starts_with($value, '-');
        $abs = ltrim($value, '-');
        $rounded = (int) bcadd($abs, '0.5', 0);

        return $negative ? -$rounded : $rounded;
    }
}
