<?php

/**
 * Spreads "*\/N * * * *" cron jobs across the N-minute window so they don't all start on the same minute (:00, :15, :30...).
 * On the production box (2 CPU cores, 14 sites) nine PHP crons starting together pushed the load average to 40 and MySQL
 * dropped connections ("gone away"). Each job gets a stable offset from its key, so the schedule stays predictable.
 */
class CronStagger
{
    /** @return int|null N for "*\/N * * * *" with N in 2..59 (otherwise null = leave the expression alone) */
    public static function step(string $expr): ?int
    {
        if (preg_match('#^\*/(\d{1,2})\s+\*\s+\*\s+\*\s+\*$#', trim($expr), $m)) {
            $n = (int) $m[1];
            return $n >= 2 && $n <= 59 ? $n : null;
        }
        return null;
    }

    public static function offset(string $key, int $step): int
    {
        return (int) (sprintf('%u', crc32($key)) % $step);
    }

    /** true when a step job with this key should run at the given minute-of-hour */
    public static function isDue(string $key, int $step, int $minute): bool
    {
        return (($minute - self::offset($key, $step)) % $step + $step) % $step === 0;
    }
}
