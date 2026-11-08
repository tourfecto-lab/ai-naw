<?php

require_once __DIR__.'/../SeoImpact/SeoImpactRules.php';
require_once __DIR__.'/SeoOutcomeRules.php';
final class SeoExternalOutcomes
{
    public function __construct(private Database $db)
    {
    }
    private function q(string $sql, array $args = []): PDOStatement
    {
        $s = $this->db->getConnection()->prepare($sql);
        $s->execute($args);
        return $s;
    }
    public function site(int $uid, int $wid): array
    {
        $row = $this->q('SELECT id,main_url FROM websites WHERE id=? AND user_id=?', [$wid,$uid])->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('Website unavailable.');
        }$url = (string)$row['main_url'];
        if (!str_contains($url, '://')) {
            $url = 'https://'.$url;
        }
        if (!HreflangService::url(rtrim($url, '/'))) {
            throw new InvalidArgumentException('Configure a valid HTTPS website first.');
        }return ['id' => $wid,'url' => rtrim($url, '/')];
    }
    public function setup(int $uid, int $wid, array $in): array
    {
        $site = $this->site($uid, $wid);
        if (($in['confirmed'] ?? false) !== true) {
            throw new InvalidArgumentException('Confirm the anonymous server event setup.');
        }
        return $this->db->transaction(function () use ($uid, $wid, $in, $site) {
            $old = $this->q('SELECT * FROM seo_outcome_sources WHERE website_id=? FOR UPDATE', [$wid])->fetch(PDO::FETCH_ASSOC);
            if ($old && (int)$old['user_id'] !== $uid) {
                throw new InvalidArgumentException('Outcome source owner changed; configure a new website record.');
            }
            $version = (int)($old['version'] ?? 0);
            if ((int)($in['version'] ?? 0) !== $version) {
                throw new InvalidArgumentException('Outcome configuration changed; reload.');
            }
            $enabled = ($in['enabled'] ?? false) === true;
            $newKey = !$old || ($in['rotate'] ?? false) === true || ($enabled && empty($old['enabled']));
            $secret = $newKey ? bin2hex(random_bytes(32)) : (new Encryption())->decrypt($old['secret_enc']);
            $key = $newKey ? bin2hex(random_bytes(8)) : $old['key_id'];
            $this->q('INSERT INTO seo_outcome_sources(website_id,user_id,key_id,secret_enc,enabled,version,site_url,started_at,created_at,updated_at) VALUES(?,?,?,?,?,1,?,UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE key_id=VALUES(key_id),secret_enc=VALUES(secret_enc),enabled=VALUES(enabled),site_url=VALUES(site_url),version=version+1,updated_at=UTC_TIMESTAMP()', [$wid,$uid,$key,(new Encryption())->encrypt($secret),(int)$enabled,$site['url']]);
            $result = $this->overview($uid, $wid);
            if ($newKey && $enabled) {
                $result['credentials_once'] = ['key_id' => $key,'secret' => $secret,'website_id' => $wid];
            }return $result;
        });
    }
    public function overview(int $uid, int $wid): array
    {
        $this->site($uid, $wid);
        $s = $this->q('SELECT key_id,enabled,version,started_at,last_received_at FROM seo_outcome_sources WHERE website_id=? AND user_id=?', [$wid,$uid])->fetch(PDO::FETCH_ASSOC);
        $rows = $this->q('SELECT event_type,currency,COUNT(*) events,SUM(amount_minor) amount_minor FROM seo_outcome_receipts WHERE website_id=? AND user_id=? GROUP BY event_type,currency', [$wid,$uid])->fetchAll(PDO::FETCH_ASSOC);
        $byPage = $this->q('SELECT page_path,channel,event_type,currency,COUNT(*) events,SUM(amount_minor) amount_minor FROM seo_outcome_receipts WHERE website_id=? AND user_id=? GROUP BY page_path,channel,event_type,currency ORDER BY page_path LIMIT 100', [$wid,$uid])->fetchAll(PDO::FETCH_ASSOC);
        $money = $this->q("SELECT currency,SUM(CASE WHEN event_type='payment' THEN amount_minor ELSE 0 END) paid_minor,SUM(CASE WHEN event_type='refund' THEN amount_minor ELSE 0 END) refunded_minor,SUM(CASE WHEN event_type='payment' THEN amount_minor ELSE -amount_minor END) net_minor FROM seo_outcome_receipts WHERE website_id=? AND user_id=? AND event_type IN ('payment','refund') GROUP BY currency", [$wid,$uid])->fetchAll(PDO::FETCH_ASSOC);
        return ['source' => $s ?: null,'totals' => $rows,'by_page' => $byPage,'money' => $money,'state' => !$s || !$s['enabled'] ? 'disabled' : ($s['last_received_at'] ? 'receiving' : 'awaiting_first_event'),'basis' => 'signed_backend_receipts','causality_proven' => false,'note' => 'Currencies and event types are separate. Cancellation does not erase payment; refund events reduce net receipts. Acquisition channels are reported by the customer backend, not independently proven.'];
    }
    public function receive(int $wid, string $key, string $stamp, string $signature, string $body, ?int $now = null): array
    {
        $now = $now ?? time();
        if (strlen($body) > 20000 || !preg_match('/^\d{10}$/D', $stamp) || abs($now - (int)$stamp) > 300 || !preg_match('/^[a-f0-9]{64}$/D', $signature) || !preg_match('/^[a-f0-9]{16}$/D', $key)) {
            throw new InvalidArgumentException('Invalid receipt authentication.');
        }
        $in = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        if (!is_array($in) || array_is_list($in)) {
            throw new InvalidArgumentException('Invalid receipt.');
        }
        return $this->db->transaction(function () use ($wid, $key, $stamp, $signature, $body, $in, $now) {
            $s = $this->q('SELECT * FROM seo_outcome_sources WHERE website_id=? FOR UPDATE', [$wid])->fetch(PDO::FETCH_ASSOC);
            if (!$s || !$s['enabled'] || !hash_equals($s['key_id'], $key) || !hash_equals(SeoOutcomeRules::signature($wid, $key, (int)$stamp, $body, (new Encryption())->decrypt($s['secret_enc'])), $signature)) {
                throw new InvalidArgumentException('Invalid receipt authentication.');
            }
            $site = $this->site((int)$s['user_id'], $wid);
            if ($site['url'] !== $s['site_url']) {
                throw new InvalidArgumentException('Outcome source identity changed.');
            }$event = SeoOutcomeRules::event($in, $site['url'], $now);
            $hash = hash('sha256', $body);
            $old = $this->q('SELECT payload_hash FROM seo_outcome_receipts WHERE website_id=? AND event_key=?', [$wid,$event['event_key']])->fetchColumn();
            if ($old) {
                if (!hash_equals($old, $hash)) {
                    throw new InvalidArgumentException('Event identifier was already used with different data.');
                }return ['received' => true,'duplicate' => true];
            }
            if (in_array($event['event_type'], ['inquiry','booking','cancel'], true) && $this->q('SELECT id FROM seo_outcome_receipts WHERE website_id=? AND object_key=? AND event_type=?', [$wid,$event['object_key'],$event['event_type']])->fetchColumn()) {
                throw new InvalidArgumentException('This object milestone was already received.');
            }
            if ($event['event_type'] === 'cancel' && !$this->q("SELECT id FROM seo_outcome_receipts WHERE website_id=? AND object_key=? AND event_type='booking'", [$wid,$event['object_key']])->fetchColumn()) {
                throw new InvalidArgumentException('Cancellation requires a matching booking.');
            }
            if ($event['event_type'] === 'payment') {
                if ($this->q("SELECT id FROM seo_outcome_receipts WHERE website_id=? AND payment_key=? AND event_type='payment'", [$wid,$event['payment_key']])->fetchColumn()) {
                    throw new InvalidArgumentException('Payment reference already exists.');
                }
            }
            if ($event['event_type'] === 'refund') {
                $paid = $this->q("SELECT object_key,currency,amount_minor FROM seo_outcome_receipts WHERE website_id=? AND payment_key=? AND event_type='payment'", [$wid,$event['payment_key']])->fetch(PDO::FETCH_ASSOC);
                $refunded = (int)$this->q("SELECT COALESCE(SUM(amount_minor),0) FROM seo_outcome_receipts WHERE website_id=? AND payment_key=? AND event_type='refund'", [$wid,$event['payment_key']])->fetchColumn();
                if (!$paid || $paid['object_key'] !== $event['object_key'] || $paid['currency'] !== $event['currency'] || $refunded + $event['amount_minor'] > (int)$paid['amount_minor']) {
                    throw new InvalidArgumentException('Refund exceeds its matching confirmed payment.');
                }
            }
            $this->q('INSERT INTO seo_outcome_receipts(website_id,user_id,event_key,object_key,event_type,payment_key,amount_minor,currency,page_path,channel,occurred_at,received_at,payload_hash) VALUES(?,?,?,?,?,?,?,?,?,?,?,UTC_TIMESTAMP(),?)', [$wid,$s['user_id'],$event['event_key'],$event['object_key'],$event['event_type'],$event['payment_key'],$event['amount_minor'],$event['currency'],$event['page_path'],$event['channel'],$event['occurred_at'],$hash]);
            $this->q('UPDATE seo_outcome_sources SET last_received_at=UTC_TIMESTAMP() WHERE website_id=?', [$wid]);
            return ['received' => true,'duplicate' => false];
        });
    }
    public function period(int $uid, int $wid, string $path, string $start, string $end): array
    {
        $this->site($uid, $wid);
        $rows = $this->q('SELECT event_type,currency,channel,COUNT(*) events,SUM(amount_minor) amount_minor FROM seo_outcome_receipts WHERE user_id=? AND website_id=? AND page_path=? AND occurred_at BETWEEN ? AND ? GROUP BY event_type,currency,channel', [$uid,$wid,$path,$start.' 00:00:00',$end.' 23:59:59'])->fetchAll(PDO::FETCH_ASSOC);
        return ['state' => $rows ? 'received_events_only' : 'no_received_events','rows' => $rows,'tracking_coverage_proven' => false,'causality_proven' => false];
    }
}
