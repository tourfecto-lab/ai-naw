<?php

/** Money helpers: all new billing math runs on integer minor units (cents). */
final class BillingMoney
{
    public static function toCents($amount): int
    {
        return (int) round(((float) $amount) * 100);
    }

    public static function fromCents(int $cents): float
    {
        return round($cents / 100, 2);
    }

    public static function format(int $cents): string
    {
        return number_format($cents / 100, 2, '.', '');
    }

    /** round-half-up of ($cents * $num / $den) with integers only */
    public static function mulDiv(int $cents, int $num, int $den): int
    {
        if ($den <= 0 || $num <= 0 || $cents <= 0) {
            return 0;
        }
        return intdiv($cents * $num * 2 + $den, $den * 2);
    }
}
