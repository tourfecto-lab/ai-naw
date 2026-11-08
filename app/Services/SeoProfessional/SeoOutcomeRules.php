<?php

/** Immutable anonymous server events. Integer minor units avoid rounding money through floats. */
final class SeoOutcomeRules
{
    public static function signature(int $wid, string $key, int $timestamp, string $body, string $secret): string
    {
        return hash_hmac('sha256', "v1\n".$wid."\n".$key."\n".$timestamp."\n".hash('sha256', $body), $secret);
    }
    public static function event(array $in, string $site, ?int $now = null): array
    {
        $allowed = ['event_id','object_id','type','payment_id','amount_minor','currency','page_url','channel','tracking_consent','occurred_at'];
        if (array_diff(array_keys($in), $allowed)) {
            throw new InvalidArgumentException('Only anonymous outcome fields are accepted.');
        }
        $id = static function ($v): string {
            if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{8,100}$/D', $v)) {
                throw new InvalidArgumentException('Use opaque outcome identifiers.');
            }return $v;
        };
        $type = $in['type'] ?? '';
        if (!in_array($type, ['inquiry','booking','payment','refund','cancel'], true)) {
            throw new InvalidArgumentException('Invalid outcome type.');
        }
        $out = ['event_key' => $id($in['event_id'] ?? null),'object_key' => $id($in['object_id'] ?? null),'event_type' => $type,'payment_key' => null,'amount_minor' => 0,'currency' => null,'page_path' => null,'channel' => 'unknown'];
        if (in_array($type, ['payment','refund'], true)) {
            $amount = $in['amount_minor'] ?? null;
            if (!is_int($amount) || $amount < 1 || $amount > 1000000000000) {
                throw new InvalidArgumentException('Money must use positive integer minor units.');
            }
            $currency = $in['currency'] ?? '';
            if (!is_string($currency) || !preg_match('/^[A-Z]{3}$/D', $currency)) {
                throw new InvalidArgumentException('A three-letter currency is required.');
            }
            $out['payment_key'] = $id($in['payment_id'] ?? null);
            $out['amount_minor'] = $amount;
            $out['currency'] = $currency;
        } elseif (isset($in['payment_id']) || isset($in['currency']) || isset($in['amount_minor'])) {
            throw new InvalidArgumentException('Only payment and refund events carry money.');
        }
        $date = $in['occurred_at'] ?? '';
        $d = is_string($date) ? DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s\Z', $date, new DateTimeZone('UTC')) : false;
        if (!$d || $d->format('Y-m-d\TH:i:s\Z') !== $date || $d->getTimestamp() > ($now ?? time()) + 300 || $d->getTimestamp() < ($now ?? time()) - 366 * 86400) {
            throw new InvalidArgumentException('Use a real UTC outcome timestamp within the retained year.');
        }
        $out['occurred_at'] = $d->format('Y-m-d H:i:s');
        if (($in['tracking_consent'] ?? false) === true) {
            $page = SeoImpactRules::page((string)($in['page_url'] ?? ''), $site);
            if (!empty(parse_url($page['url'], PHP_URL_QUERY))) {
                throw new InvalidArgumentException('Tracking URLs must not contain personal or query data.');
            }
            $out['page_path'] = $page['path'];
            $channel = $in['channel'] ?? 'unknown';
            if (!in_array($channel, ['organic','direct','referral','unknown'], true)) {
                throw new InvalidArgumentException('Invalid reported acquisition channel.');
            }$out['channel'] = $channel;
        } elseif (isset($in['page_url']) || isset($in['channel'])) {
            throw new InvalidArgumentException('Page attribution requires explicit first-party tracking consent.');
        }
        return $out;
    }
}
