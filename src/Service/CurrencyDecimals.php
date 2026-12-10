<?php
/**
 * Money as PaymentHood's merchant API v2 writes it: a decimal string of the decimals its currency has, ISO 4217's minor
 * unit ("1234" yen, "12.50" dollars, "1.500" Kuwaiti dinars). PaymentHood refuses an amount written with more decimals
 * than its currency has, so "1234.00" yen is refused though its value is whole.
 *
 * The table mirrors PaymentHood's own (CurrencyMinorUnits): a currency it does not name has two decimals.
 *
 * Pure: no I/O, no globals. So tests/webhook-order-check.php checks it without Joomla.
 */

declare(strict_types=1);

namespace J2Commerce\Plugin\J2Commerce\PaymentPaymenthood\Service;

\defined('_JEXEC') or die;

final class CurrencyDecimals
{
    /** ISO 4217's currencies whose minor unit is not two decimals; every other currency has two. */
    private const NOT_TWO = [
        'BIF' => 0, 'CLP' => 0, 'DJF' => 0, 'GNF' => 0, 'ISK' => 0, 'JPY' => 0, 'KMF' => 0, 'KRW' => 0, 'PYG' => 0,
        'RWF' => 0, 'UGX' => 0, 'UYI' => 0, 'VND' => 0, 'VUV' => 0, 'XAF' => 0, 'XOF' => 0, 'XPF' => 0,
        'BHD' => 3, 'IQD' => 3, 'JOD' => 3, 'KWD' => 3, 'LYD' => 3, 'OMR' => 3, 'TND' => 3,
        'CLF' => 4, 'UYW' => 4,
    ];

    /** The decimals of a currency's ISO 4217 code, in any case ("jpy" too). */
    public static function of(string $currency): int
    {
        return self::NOT_TWO[strtoupper(trim($currency))] ?? 2;
    }

    /**
     * An amount of the shop's (a number, or the text its database holds, as "1234.00000") as v2 writes money: rounded once,
     * half up, to its currency's decimals, as J2Commerce shows the buyer the total ("1234", "12.50"; 1234.5 yen is "1235",
     * 12.345 dollars "12.35", as two decimals were before yen). Text is rounded as it is written, a number at its 15
     * significant digits, so a float's noise (1233.9999999999998) is none. No number is "0".
     */
    public static function format(float|int|string $amount, string $currency): string
    {
        return self::rounded(self::decimalText($amount) ?? '0', self::of($currency));
    }

    /**
     * An amount of the store's base currency in the currency given, at the rate given (any not more than 0 is taken as 1),
     * as v2 writes money: the product rounded once, half up, to that currency's decimals, as the store shows it to the
     * buyer (10.00 at 150 is "1500" yen, at 0.9234 "9.23" euros).
     */
    public static function converted(float|int|string $amount, float $rate, string $currency): string
    {
        if ($rate <= 0 || $rate === 1.0) {
            return self::format($amount, $currency);
        }

        $text = self::decimalText($amount);

        return self::format($text !== null ? (float) $text * $rate : 0.0, $currency);
    }

    /**
     * An amount in its currency's minor unit (1234 yen is 1234, 12.50 dollars 1250), from the text of a decimal ("1234",
     * the shop's "1234.00000") or a number: null where it is none, below zero, has a fraction its currency has no room
     * for, or passes PHP_INT_MAX in minor units. $exact (v2's money): written with no more decimals than its currency has,
     * as PaymentHood writes it, so "1234.00" of JPY is none.
     */
    public static function minorUnits(mixed $amount, string $currency, bool $exact = false): ?int
    {
        if ($exact && (!is_string($amount) || preg_match('/\A[0-9]+(?:\.[0-9]+)?\z/D', $amount) !== 1)) {
            return null;
        }

        $text = is_int($amount) || is_float($amount) || is_string($amount) ? self::decimalText($amount) : null;

        if ($text === null || $text[0] === '-') {
            return null;
        }

        $decimals           = self::of($currency);
        [$whole, $fraction] = explode('.', $text) + [1 => ''];

        if (strlen($exact ? $fraction : rtrim($fraction, '0')) > $decimals) {
            return null;
        }

        $digits = ltrim($whole . str_pad(substr($fraction, 0, $decimals), $decimals, '0'), '0');
        $max    = (string) PHP_INT_MAX;

        if (strlen($digits) > strlen($max) || (strlen($digits) === strlen($max) && strcmp($digits, $max) > 0)) {
            return null;
        }

        return (int) $digits;
    }

    /** An amount as a buyer reads it: format()'s, its thousands grouped ("1,234", "1,234.50"). */
    public static function display(float|int|string $amount, string $currency): string
    {
        $text               = self::format($amount, $currency);
        $sign               = $text[0] === '-' ? '-' : '';
        [$whole, $fraction] = explode('.', ltrim($text, '-')) + [1 => ''];
        $grouped            = strrev(rtrim(chunk_split(strrev($whole), 3, ','), ','));

        return $sign . $grouped . ($fraction !== '' ? '.' . $fraction : '');
    }

    /**
     * An amount as the text of a decimal: text of digits as it is ("1234.00000", "-2.5"), any other number at its 15
     * significant digits, which a double holds exactly (23.084999999999997 is "23.085"); null where it is no finite number.
     */
    private static function decimalText(float|int|string $amount): ?string
    {
        if (is_string($amount)) {
            $amount = trim($amount);

            if (preg_match('/\A-?[0-9]+(?:\.[0-9]+)?\z/D', $amount) === 1) {
                return $amount;
            }

            if (!is_numeric($amount)) {
                return null;
            }

            $amount = (float) $amount;
        }

        if (is_int($amount)) {
            return (string) $amount;
        }

        if (!is_finite($amount)) {
            return null;
        }

        $text = sprintf('%.15G', $amount);

        // Past 15 digits, or below 0.0001, a double writes an exponent: its fixed form, to more decimals than any currency has.
        return stripos($text, 'E') === false ? $text : rtrim(rtrim(sprintf('%.10F', $amount), '0'), '.');
    }

    /** A decimal's text rounded half up (away from zero) to $decimals, written with exactly that many. */
    private static function rounded(string $text, int $decimals): string
    {
        $negative           = $text[0] === '-';
        [$whole, $fraction] = explode('.', ltrim($text, '-')) + [1 => ''];
        $digits             = $whole . str_pad(substr($fraction, 0, $decimals), $decimals, '0');

        if (strlen($fraction) > $decimals && $fraction[$decimals] >= '5') {
            $i = strlen($digits) - 1;

            while ($i >= 0 && $digits[$i] === '9') {
                $digits[$i] = '0';
                $i--;
            }

            $digits = $i < 0 ? '1' . $digits : substr_replace($digits, (string) ((int) $digits[$i] + 1), $i, 1);
        }

        $digits = str_pad(ltrim($digits, '0'), $decimals + 1, '0', STR_PAD_LEFT);
        $text   = $decimals === 0 ? $digits : substr($digits, 0, -$decimals) . '.' . substr($digits, -$decimals);

        return $negative && trim($digits, '0') !== '' ? '-' . $text : $text;
    }
}
