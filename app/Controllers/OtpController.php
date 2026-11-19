<?php

/**
 * Tourfecto - التحقق برقم الموبايل (OTP).
 *  عميل مسجّل دخول: GET /api/otp/status, POST /api/otp/send, POST /api/otp/verify  (كلها بترد "غير مفعّل" لو otp_enabled=0)
 *  أدمن: GET /admin/phone-otp, POST /api/admin/phone-otp/settings, POST /api/admin/phone-otp/test
 * كل POST عليه verifyCsrf(). بيانات الاعتماد مابترجعش للواجهة أبدًا (مجرد "مضبوط/مش مضبوط").
 */
class OtpController extends Controller
{
    private const SECRET_KEYS = ['otp_twilio_account_sid', 'otp_twilio_auth_token', 'otp_vonage_api_key', 'otp_vonage_api_secret'];
    private const PLAIN_KEYS = ['otp_twilio_verify_sid', 'otp_vonage_from'];

    private function isAdmin(): bool
    {
        return in_array($this->user['role'] ?? '', ['admin', 'super_admin'], true);
    }

    private static function e($v): string
    {
        return htmlspecialchars((string) $v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private function ip(): string
    {
        return function_exists('get_client_ip') ? (string) get_client_ip() : (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    }

    private function lang(): string
    {
        return ($this->user['language'] ?? 'ar') === 'en' ? 'en' : 'ar';
    }

    private function result(array $r): array
    {
        if (!empty($r['ok'])) {
            return $this->success(['code' => $r['code'], 'phone' => $r['phone'] ?? null, 'expires_in' => $r['expires_in'] ?? null], $r['message']);
        }
        $http = ['disabled' => 404, 'unavailable' => 503, 'cooldown' => 429, 'rate_limited_phone' => 429, 'rate_limited_ip' => 429, 'cost_blocked' => 503,
            'provider_not_configured' => 503, 'send_failed' => 502, 'error' => 500][$r['code']] ?? 422;
        $d = ['code' => $r['code']];
        foreach (['retry_after', 'attempts_left'] as $k) {
            if (isset($r[$k])) {
                $d[$k] = $r[$k];
            }
        }
        return $this->error($r['message'], $http, $d);
    }

    /** GET /api/otp/status */
    public function status(array $params = []): array
    {
        $uid = (int) ($this->user['id'] ?? 0);
        if ($uid <= 0) {
            return $this->error('غير مسجل دخول', 401);
        }
        return $this->success(OtpPolicy::userStatus($uid, (string) ($this->user['phone'] ?? '')));
    }

    /** POST /api/otp/send  {phone?}  (الافتراضي رقم الحساب) */
    public function send(array $params = []): array
    {
        $uid = (int) ($this->user['id'] ?? 0);
        if ($uid <= 0) {
            return $this->error('غير مسجل دخول', 401);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $phone = trim((string) $this->get('phone', ''));
        if ($phone === '') {
            $phone = (string) ($this->user['phone'] ?? '');
        }
        return $this->result(OtpService::issue($phone, $uid, $this->ip(), $this->lang()));
    }

    /** POST /api/otp/verify  {code, phone?} */
    public function verify(array $params = []): array
    {
        $uid = (int) ($this->user['id'] ?? 0);
        if ($uid <= 0) {
            return $this->error('غير مسجل دخول', 401);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $phone = trim((string) $this->get('phone', ''));
        if ($phone === '') {
            $phone = (string) ($this->user['phone'] ?? '');
        }
        $r = OtpService::verify($phone, (string) $this->get('code', ''), $uid);
        if (!empty($r['ok'])) {
            $this->log('phone_verified', ['user_id' => $uid]);
        }
        return $this->result($r);
    }

    // ------------------------------------------------------------------ أدمن

    /** GET /admin/phone-otp */
    public function adminPage(array $params = []): array
    {
        if (!$this->isAdmin()) {
            http_response_code(403);
            echo 'Forbidden';
            exit;
        }
        $csrf = class_exists('Csrf') ? Csrf::token() : '';
        $cur = OtpPolicy::providerName();
        $opts = '';
        foreach (OtpPolicy::PROVIDERS as $k => $p) {
            $opts .= '<option value="' . self::e($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . self::e($p[1]) . '</option>';
        }
        $set = fn (string $k) => OtpPolicy::setting($k, '') !== '';
        $badge = fn (bool $b) => $b ? '<span style="color:#16a34a">مضبوط</span>' : '<span style="color:#dc2626">مش مضبوط</span>';
        $body = '<div id="otp-root" data-csrf="' . self::e($csrf) . '" dir="rtl" style="display:grid;gap:16px;max-width:760px">';
        if (!OtpPolicy::available()) {
            $body .= '<div class="p-card" style="padding:12px;border-inline-start:4px solid #d97706">الجداول لسه ماتطبقتش (database/migrations/2026_11_19_000002_phone_otp.sql). الميزة هتفضل مقفولة لحد ما تتطبق.</div>';
        }
        $body .= '<div class="p-card" style="padding:16px;display:grid;gap:10px">'
            . '<label><input type="checkbox" id="otp-enabled"' . (OtpPolicy::enabled() ? ' checked' : '') . '> تفعيل التحقق برقم الموبايل (مقفول افتراضيًا)</label>'
            . '<label>المزوّد <select id="otp-provider">' . $opts . '</select></label>'
            . '<label>تكلفة الرسالة التقديرية ($) لحارس التكلفة <input type="number" step="0.001" min="0" id="otp-cost" dir="ltr" value="' . self::e(OtpPolicy::costPerSms()) . '"></label>'
            . '<h4 style="margin:6px 0 0">Twilio Verify</h4>'
            . '<div>Account SID: ' . $badge($set('otp_twilio_account_sid')) . ' · Auth Token: ' . $badge($set('otp_twilio_auth_token')) . '</div>'
            . '<input type="password" id="otp-twilio-sid" placeholder="Account SID (سيبه فاضي لو مش هتغيّره)" dir="ltr" autocomplete="off">'
            . '<input type="password" id="otp-twilio-token" placeholder="Auth Token (سيبه فاضي لو مش هتغيّره)" dir="ltr" autocomplete="off">'
            . '<input type="text" id="otp-twilio-verify" placeholder="Verify Service SID (VA...)" dir="ltr" value="' . self::e(OtpPolicy::setting('otp_twilio_verify_sid', '')) . '">'
            . '<h4 style="margin:6px 0 0">Vonage</h4>'
            . '<div>API Key: ' . $badge($set('otp_vonage_api_key')) . ' · API Secret: ' . $badge($set('otp_vonage_api_secret')) . '</div>'
            . '<input type="password" id="otp-vonage-key" placeholder="API Key (سيبه فاضي لو مش هتغيّره)" dir="ltr" autocomplete="off">'
            . '<input type="password" id="otp-vonage-secret" placeholder="API Secret (سيبه فاضي لو مش هتغيّره)" dir="ltr" autocomplete="off">'
            . '<input type="text" id="otp-vonage-from" placeholder="Sender ID" dir="ltr" value="' . self::e(OtpPolicy::setting('otp_vonage_from', '')) . '">'
            . '<div><button class="p-btn sm" id="otp-save">حفظ</button> <span id="otp-msg" style="margin-inline-start:8px"></span></div></div>'
            . '<div class="p-card" style="padding:16px;display:grid;gap:10px"><h4 style="margin:0">تجربة إرسال</h4>'
            . '<input type="tel" id="otp-test-phone" placeholder="01012345678" dir="ltr">'
            . '<div><button class="p-btn outline sm" id="otp-test">ابعت كود تجريبي</button> <span id="otp-test-msg" style="margin-inline-start:8px"></span></div>'
            . '<div style="color:#6b7280;font-size:13px">التجربة بتعدّي على نفس حدود المعدل وحارس التكلفة (مزوّد sms)، والمزوّد المحفوظ هو اللي بيتجرّب.</div></div></div>';
        echo $this->renderPanelPage('phone-otp', 'التحقق برقم الموبايل', 'مزوّد الرسائل والتفعيل وتجربة الإرسال', $body, $this->script());
        exit;
    }

    /** POST /api/admin/phone-otp/settings */
    public function saveSettings(array $params = []): array
    {
        if (!$this->isAdmin()) {
            return $this->error('Forbidden', 403);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $provider = (string) $this->get('provider', 'log');
        if (!isset(OtpPolicy::PROVIDERS[$provider])) {
            return $this->error('مزوّد غير معروف', 422);
        }
        $cost = (string) $this->get('cost_per_sms_usd', '0.05');
        if (!is_numeric($cost) || (float) $cost < 0 || (float) $cost > 5) {
            return $this->error('التكلفة غير صحيحة', 422);
        }
        $enabled = filter_var($this->get('enabled', false), FILTER_VALIDATE_BOOLEAN);
        $s = new SystemSettingsService();
        $s->set('otp_enabled', $enabled ? '1' : '0');
        $s->set('otp_provider', $provider);
        $s->set('otp_cost_per_sms_usd', (string) (float) $cost);
        $in = $this->get('credentials', []);
        $in = is_array($in) ? $in : [];
        foreach (array_merge(self::SECRET_KEYS, self::PLAIN_KEYS) as $k) {
            if (!isset($in[$k]) || !is_string($in[$k])) {
                continue;
            }
            $v = trim($in[$k]);
            // الأسرار الفاضية = بدون تغيير (مانمسحش بيانات اعتماد بالغلط)؛ الباقي ممكن يتفضّى
            if ($v === '' && in_array($k, self::SECRET_KEYS, true)) {
                continue;
            }
            if (strlen($v) > 200) {
                return $this->error('قيمة طويلة جدًا', 422);
            }
            $s->set($k, $v);
        }
        OtpPolicy::resetCache();
        $this->log('Admin Saved Phone OTP Settings', ['provider' => $provider, 'enabled' => $enabled]);
        return $this->success(['enabled' => $enabled, 'provider' => $provider], 'اتحفظت الإعدادات');
    }

    /** POST /api/admin/phone-otp/test {phone} - بيبعت كود تجريبي بالمزوّد المحفوظ (نفس الحدود وحارس التكلفة) */
    public function testSend(array $params = []): array
    {
        if (!$this->isAdmin()) {
            return $this->error('Forbidden', 403);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        $r = OtpService::issue((string) $this->get('phone', ''), (int) ($this->user['id'] ?? 0), $this->ip(), 'ar');
        if (!empty($r['ok'])) {
            $this->log('Admin Phone OTP Test Send', ['provider' => OtpPolicy::providerName()]);
        }
        return $this->result($r);
    }

    private function script(): string
    {
        return <<<'JS'
(function(){
  var root=document.getElementById('otp-root'); if(!root) return;
  var csrf=root.getAttribute('data-csrf')||'';
  function $(id){return document.getElementById(id);}
  function post(url,body){
    body.csrf_token=csrf;
    return fetch(url,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf,'Accept':'application/json'},body:JSON.stringify(body)}).then(function(r){return r.json();});
  }
  $('otp-save').addEventListener('click',function(){
    post('/api/admin/phone-otp/settings',{enabled:$('otp-enabled').checked,provider:$('otp-provider').value,cost_per_sms_usd:$('otp-cost').value,credentials:{
      otp_twilio_account_sid:$('otp-twilio-sid').value,otp_twilio_auth_token:$('otp-twilio-token').value,otp_twilio_verify_sid:$('otp-twilio-verify').value,
      otp_vonage_api_key:$('otp-vonage-key').value,otp_vonage_api_secret:$('otp-vonage-secret').value,otp_vonage_from:$('otp-vonage-from').value}})
    .then(function(j){$('otp-msg').textContent=(j&&j.message)||'فشل'; if(j&&j.success){setTimeout(function(){location.reload();},700);}}).catch(function(){$('otp-msg').textContent='فشل الاتصال';});
  });
  $('otp-test').addEventListener('click',function(){
    post('/api/admin/phone-otp/test',{phone:$('otp-test-phone').value}).then(function(j){$('otp-test-msg').textContent=(j&&j.message)||(j&&j.error)||'فشل';}).catch(function(){$('otp-test-msg').textContent='فشل الاتصال';});
  });
})();
JS;
    }
}
