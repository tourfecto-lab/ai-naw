<?php

/**
 * Billing extras: tax invoice page, referral program (customer), and the admin page for company details,
 * referral reward, coupon usage report, referral review and ledger CSV export.
 */
class BillingExtrasController extends Controller
{
    private function adminOnly(bool $csrf = false): ?array
    {
        if (!$this->isAuthenticated() || !in_array($this->user['role'] ?? '', ['admin', 'super_admin'], true)) {
            return $this->error('غير مصرح', 403);
        }
        return $csrf ? $this->verifyCsrf() : null;
    }

    private function ip(): string
    {
        return function_exists('get_client_ip') ? (string) get_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    // ------------------------------------------------------------ tax invoice

    /** GET /invoice/{id}/tax[?download=1] */
    public function taxInvoice(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            header('Location: /login?redirect=' . urlencode('/invoice/' . (int) ($params['id'] ?? 0) . '/tax'));
            exit;
        }
        $inv = TaxInvoiceService::findForUser((int) ($params['id'] ?? 0), $this->user, $this->db ?? null);
        if (!$inv) {
            http_response_code(404);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'الفاتورة غير موجودة';
            exit;
        }
        $doc = TaxInvoiceService::document($inv, TaxInvoiceService::buyerProfile((int) $inv['user_id']));
        $html = TaxInvoiceService::renderHtml($doc, TaxInvoiceService::companyDetails());
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        if ($this->get('download') === '1') {
            header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9_-]/', '_', $doc['number']) . '.html"');
        }
        echo $html;
        exit;
    }

    // ------------------------------------------------------------ referral (customer)

    /** GET /ref/{code}: remember the code for the signup that follows */
    public function referralLanding(array $params = []): array
    {
        $code = ReferralService::normalizeCode((string) ($params['code'] ?? ''));
        if ($code !== '' && strlen($code) <= 16) {
            setcookie('tf_ref', $code, ['expires' => time() + 30 * 86400, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax', 'secure' => !empty($_SERVER['HTTPS'])]);
        }
        header('Location: /register');
        exit;
    }

    /** GET /api/referral */
    public function referralInfo(array $params = []): array
    {
        if (!$this->isAuthenticated()) {
            return $this->error('Unauthorized', 401);
        }
        try {
            $svc = new ReferralService();
            $uid = !empty($this->user['owner_user_id']) ? (int) $this->user['owner_user_id'] : (int) $this->user['id'];
            $code = $svc->codeFor($uid, $this->ip());
            $base = rtrim(defined('APP_URL') ? (string) APP_URL : '', '/');
            $reward = $svc->rewardCents();
            return $this->success(['code' => $code, 'link' => $base . '/ref/' . $code, 'reward' => BillingMoney::format($reward), 'enabled' => $reward > 0, 'stats' => $svc->statsFor($uid)]);
        } catch (Throwable $e) {
            Logger::error('referralInfo failed', ['error' => $e->getMessage()]);
            return $this->error('الإحالات مش متاحة دلوقتي', 503);
        }
    }

    // ------------------------------------------------------------ admin

    /** GET /admin/billing-extras */
    public function adminPage(array $params = []): array
    {
        if ($e = $this->adminOnly()) {
            return $e;
        }
        $js = htmlspecialchars(asset_v('/assets/js/billing-extras-admin.js'), ENT_QUOTES, 'UTF-8');
        $body = '<div id="beAdmin" dir="rtl"><p>جاري التحميل…</p></div><script src="' . $js . '"></script>';
        header('Content-Type: text/html; charset=utf-8');
        echo $this->renderPanelPage('plans-studio', 'الفواتير والإحالات والسجل المالي', 'بيانات الشركة على الفاتورة، مكافأة الإحالة، تقرير الكوبونات، تصدير CSV', $body, 'window.BillingExtrasAdmin&&window.BillingExtrasAdmin.init(window.Panel);');
        exit;
    }

    /** GET /api/admin/billing-extras[?coupon_id=] */
    public function adminData(array $params = []): array
    {
        if ($e = $this->adminOnly()) {
            return $e;
        }
        header('Cache-Control: private, no-store');
        $svc = new ReferralService();
        $cid = (int) $this->get('coupon_id', 0);
        return $this->success([
            'company' => TaxInvoiceService::companyDetails(),
            'referral_reward_cents' => $svc->rewardCents(),
            'referrals' => $svc->adminList(100),
            'coupon_report' => (new CouponService())->usageReport($cid ?: null),
            'tax_rules' => (new TaxService())->listAll(),
            'csrf_token' => Csrf::token(),
        ]);
    }

    /** POST /api/admin/billing-extras/settings {company_*, referral_reward_cents} */
    public function adminSaveSettings(array $params = []): array
    {
        if ($e = $this->adminOnly(true)) {
            return $e;
        }
        $wallet = new WalletService();
        foreach (TaxInvoiceService::COMPANY_KEYS as $k) {
            if ($this->get($k) !== null) {
                $wallet->updatePaymentSetting($k, mb_substr(trim((string) $this->get($k)), 0, 500));
            }
        }
        $r = $this->get('referral_reward_cents');
        if ($r !== null) {
            if (!is_numeric($r) || (int) $r < 0 || (int) $r > 1000000) {
                return $this->error('مبلغ المكافأة غير صحيح', 422);
            }
            $wallet->updatePaymentSetting(ReferralService::SETTING_REWARD, (string) (int) $r);
        }
        $this->log('Admin saved billing extras settings', []);
        return $this->success([], 'اتحفظ');
    }

    /** POST /api/admin/billing-extras/referral/{id}/{action} (approve|reject) */
    public function adminReferralAction(array $params = []): array
    {
        if ($e = $this->adminOnly(true)) {
            return $e;
        }
        $svc = new ReferralService();
        $id = (int) ($params['id'] ?? 0);
        if (($params['action'] ?? '') === 'reject') {
            $svc->adminReject($id);
            return $this->success([], 'اتقفل');
        }
        $granted = $svc->adminApprove($id, true);
        return $this->success(['granted_cents' => $granted], 'اتوافق عليها');
    }

    /** GET /admin/export/ledger?kind=wallet|invoices&from=YYYY-MM-DD&to=YYYY-MM-DD */
    public function exportLedger(array $params = []): array
    {
        if (!$this->isAuthenticated() || !in_array($this->user['role'] ?? '', ['admin', 'super_admin'], true)) {
            http_response_code(403);
            header('Content-Type: text/plain; charset=utf-8');
            echo 'غير مصرح';
            exit;
        }
        $kind = $this->get('kind') === 'invoices' ? 'invoices' : 'wallet';
        $csv = LedgerExport::build($kind, $this->get('from'), $this->get('to'));
        $this->log('Admin exported ledger', ['kind' => $kind]);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="tourfecto-ledger-' . $kind . '-' . date('Y-m-d') . '.csv"');
        header('Content-Length: ' . strlen($csv));
        echo $csv;
        exit;
    }
}
