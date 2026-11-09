<?php

/**
 * Referral program: every customer has a code/link; when a referred account makes its FIRST paid plan purchase the
 * referrer's wallet is credited (amount in setting referral_reward_cents, default 0 = program off).
 *
 * Fraud guards: no self-referral, one referral row (and one reward) per referred account (UNIQUE + idempotent wallet
 * key), signup-IP shared with the referrer and same non-public e-mail domain flag the referral for admin review
 * (flagged referrals are never rewarded automatically).
 */
final class ReferralService
{
    public const SETTING_REWARD = 'referral_reward_cents';
    private const PUBLIC_DOMAINS = ['gmail.com', 'googlemail.com', 'yahoo.com', 'hotmail.com', 'outlook.com', 'live.com', 'icloud.com', 'msn.com', 'aol.com', 'proton.me', 'protonmail.com', 'yandex.com', 'mail.com'];

    private Database $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    public function rewardCents(): int
    {
        try {
            $r = $this->db->query('SELECT setting_value FROM wallet_payment_settings WHERE setting_key = ? LIMIT 1', [self::SETTING_REWARD]);
            return max(0, min(1000000, (int) ($r[0]['setting_value'] ?? 0)));
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function normalizeCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', trim($code)));
    }

    /** the customer's own code (created on first use) */
    public function codeFor(int $userId, string $ip = ''): string
    {
        $r = $this->db->query('SELECT code FROM referral_codes WHERE user_id = ? LIMIT 1', [$userId]);
        if ($r) {
            return (string) $r[0]['code'];
        }
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        for ($try = 0; $try < 8; $try++) {
            $code = '';
            for ($i = 0; $i < 8; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            try {
                $this->db->exec('INSERT INTO referral_codes (user_id, code, created_ip) VALUES (?, ?, ?)', [$userId, $code, $ip !== '' ? substr($ip, 0, 45) : null]);
                return $code;
            } catch (Throwable $e) {
                $again = $this->db->query('SELECT code FROM referral_codes WHERE user_id = ? LIMIT 1', [$userId]);
                if ($again) {
                    return (string) $again[0]['code'];
                }
            }
        }
        throw new RuntimeException('تعذر إنشاء كود الإحالة');
    }

    public function referrerForCode(string $code): ?int
    {
        $code = self::normalizeCode($code);
        if ($code === '') {
            return null;
        }
        $r = $this->db->query('SELECT user_id FROM referral_codes WHERE code = ? LIMIT 1', [$code]);
        return $r ? (int) $r[0]['user_id'] : null;
    }

    /** @return array{ok:bool, status?:string, flags?:string[], error?:string} */
    public function attach(int $referredUserId, string $code, string $ip, string $email): array
    {
        $referrer = $this->referrerForCode($code);
        if (!$referrer) {
            return ['ok' => false, 'error' => 'كود إحالة غير صحيح'];
        }
        if ($referrer === $referredUserId) {
            return ['ok' => false, 'error' => 'مينفعش تحيل نفسك'];
        }
        $flags = [];
        $ip = substr($ip, 0, 45);
        if ($ip !== '') {
            try {
                $same = $this->db->query(
                    'SELECT 1 FROM referral_codes WHERE user_id = ? AND created_ip = ? LIMIT 1',
                    [$referrer, $ip]
                ) ?: $this->db->query(
                    'SELECT 1 FROM referrals WHERE (referred_user_id = ? OR referrer_user_id = ?) AND signup_ip = ? LIMIT 1',
                    [$referrer, $referrer, $ip]
                ) ?: $this->db->query(
                    'SELECT 1 FROM login_history WHERE user_id = ? AND ip_address = ? LIMIT 1',
                    [$referrer, $ip]
                );
            } catch (Throwable $e) {
                $same = [];
            }
            if ($same) {
                $flags[] = 'same_ip';
            }
        }
        $dom = fn(string $e): string => strtolower(substr(strrchr($e, '@') ?: '', 1));
        $refEmail = (string) ($this->db->query('SELECT email FROM users WHERE id = ? LIMIT 1', [$referrer])[0]['email'] ?? '');
        $d1 = $dom($email);
        if ($d1 !== '' && $d1 === $dom($refEmail) && !in_array($d1, self::PUBLIC_DOMAINS, true)) {
            $flags[] = 'same_email_domain';
        }
        $status = $flags ? 'flagged' : 'pending';
        try {
            $saved = $this->db->exec(
                'INSERT INTO referrals (referrer_user_id, referred_user_id, code, status, flags, signup_ip) VALUES (?, ?, ?, ?, ?, ?)',
                [$referrer, $referredUserId, self::normalizeCode($code), $status, $flags ? implode(',', $flags) : null, $ip !== '' ? $ip : null]
            );
            if (!$saved) {
                throw new RuntimeException('duplicate referral');
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'الحساب ده مرتبط بإحالة قبل كده']; // UNIQUE(referred_user_id)
        }
        return ['ok' => true, 'status' => $status, 'flags' => $flags];
    }

    /**
     * Called after a successful paid purchase (charge > 0). Rewards the referrer once per referred account,
     * only for the referred account's first paid plan. Returns reward cents granted (0 = nothing).
     */
    public function onPaidPlan(int $userId, int $chargedCents, string $planKey = ''): int
    {
        $reward = $this->rewardCents();
        if ($reward <= 0 || $chargedCents <= 0) {
            return 0;
        }
        $ref = $this->db->query("SELECT * FROM referrals WHERE referred_user_id = ? AND status = 'pending' LIMIT 1", [$userId])[0] ?? null;
        if (!$ref) {
            return 0;
        }
        $paid = (int) ($this->db->query("SELECT COUNT(*) v FROM wallet_transactions WHERE user_id = ? AND type = 'subscription_charge' AND status = 'completed' AND amount < 0", [$userId])[0]['v'] ?? 0);
        if ($paid > 1) {
            return 0; // not the first paid plan
        }
        return $this->grant((int) $ref['id'], $reward);
    }

    /** Admin approval of a flagged referral: it becomes rewardable only through a later (or immediate) grant. */
    public function adminApprove(int $referralId, bool $grantNow): int
    {
        $this->db->exec("UPDATE referrals SET status = 'pending', flags = CONCAT(COALESCE(flags,''), ',admin_approved') WHERE id = ? AND status = 'flagged'", [$referralId]);
        $reward = $this->rewardCents();
        if (!$grantNow || $reward <= 0) {
            return 0;
        }
        $ref = $this->db->query('SELECT referred_user_id FROM referrals WHERE id = ? LIMIT 1', [$referralId])[0] ?? null;
        $paid = $ref ? (int) ($this->db->query("SELECT COUNT(*) v FROM wallet_transactions WHERE user_id = ? AND type = 'subscription_charge' AND status = 'completed' AND amount < 0", [(int) $ref['referred_user_id']])[0]['v'] ?? 0) : 0;
        return $paid >= 1 ? $this->grant($referralId, $reward) : 0;
    }

    public function adminReject(int $referralId): bool
    {
        return $this->db->exec("UPDATE referrals SET status = 'rejected' WHERE id = ? AND status IN ('pending','flagged')", [$referralId]);
    }

    private function grant(int $referralId, int $rewardCents): int
    {
        return (int) $this->db->transaction(function () use ($referralId, $rewardCents) {
            $row = $this->db->query("SELECT * FROM referrals WHERE id = ? AND status = 'pending' FOR UPDATE", [$referralId])[0] ?? null;
            if (!$row) {
                return 0; // already rewarded / rejected / flagged: idempotent
            }
            $this->db->query('SELECT id FROM users WHERE id = ? FOR UPDATE', [(int) $row['referrer_user_id']]);
            $tx = new WalletTransaction();
            $tx->fill([
                'user_id' => (int) $row['referrer_user_id'],
                'type' => 'subscription_credit',
                'amount' => BillingMoney::fromCents($rewardCents),
                'currency' => 'USD',
                'status' => 'completed',
                'reference_note' => 'referral reward #' . $referralId,
                'approved_at' => date('Y-m-d H:i:s'),
                'idempotency_key' => 'referral_reward_' . (int) $row['referred_user_id'],
            ]);
            if (!$tx->save()) {
                throw new RuntimeException('referral reward not saved');
            }
            $this->db->exec("UPDATE referrals SET status = 'rewarded', reward_cents = ?, reward_tx_id = ?, rewarded_at = NOW() WHERE id = ?", [$rewardCents, (int) $tx->getAttribute('id'), $referralId]);
            return $rewardCents;
        });
    }

    public function statsFor(int $userId): array
    {
        $r = $this->db->query("SELECT COUNT(*) total, SUM(status = 'rewarded') rewarded, COALESCE(SUM(reward_cents), 0) earned FROM referrals WHERE referrer_user_id = ?", [$userId])[0] ?? [];
        return ['total' => (int) ($r['total'] ?? 0), 'rewarded' => (int) ($r['rewarded'] ?? 0), 'earned_cents' => (int) ($r['earned'] ?? 0)];
    }

    public function adminList(int $limit = 200): array
    {
        return $this->db->query(
            'SELECT r.*, a.email referrer_email, b.email referred_email FROM referrals r LEFT JOIN users a ON a.id = r.referrer_user_id LEFT JOIN users b ON b.id = r.referred_user_id ORDER BY r.id DESC LIMIT ' . (int) $limit
        );
    }
}
