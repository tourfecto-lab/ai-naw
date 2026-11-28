<?php
require_once __DIR__ . '/../Services/PlatformGrowth/PlatformOutreachService.php';

/**
 * Tourfecto - لوحة "تسويق المنصة" (أدمن) + لينكات التتبع وإلغاء الاشتراك العامة
 */
class PlatformOutreachController extends Controller
{
    private function allowed(): bool
    {
        return $this->isAuthenticated() && in_array($this->user['role'] ?? '', ['admin', 'super_admin'], true);
    }

    /**
     * لينكات إيميل التجربة بتبدأ بـ pv- : بتفتح نفس الصفحات بس مابتتحسبش
     * على الشركة الحقيقية (ولا فتح ولا ضغطة ولا إلغاء اشتراك).
     * @return array{0:string,1:bool} [التوكن الحقيقي, يتحسب؟]
     */
    private function token(array $params): array
    {
        $t = (string) ($params['token'] ?? '');
        if (str_starts_with($t, 'pv-')) {
            return [substr($t, 3), false];
        }
        // روبوتات معاينة اللينك (واتساب بيفتح اللينك بنفسه أول ما الرسالة تتبعت) مابتتحسبش فتح من الشركة
        return [$t, !$this->allowed() && !PlatformOutreachService::isLinkBot((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''))];
    }

    private function guard(): ?array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        if ($e = $this->verifyCsrf()) {
            return $e;
        }
        return $this->rateLimitGuard('user', 'platform_outreach_admin', 60, 60);
    }

    private function service(): PlatformOutreachService
    {
        return new PlatformOutreachService();
    }

    /** GET /admin/growth */
    public function index(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        $css = htmlspecialchars(asset_v('/assets/css/admin-growth.css'), ENT_QUOTES, 'UTF-8');
        $js = htmlspecialchars(asset_v('/assets/js/admin-growth.js'), ENT_QUOTES, 'UTF-8');
        $body = '<link rel="stylesheet" href="' . $css . '"><section id="growthRoot" class="gr" dir="rtl"><p>جاري التحميل…</p></section><script src="' . htmlspecialchars(asset_v('/assets/js/admin-lead-detail.js'), ENT_QUOTES, 'UTF-8') . '"></script><script src="' . htmlspecialchars(asset_v('/assets/js/admin-section-tabs.js'), ENT_QUOTES, 'UTF-8') . '"></script><script src="' . $js . '"></script>';
        echo $this->renderPanelPage('platform-growth', 'تسويق المنصة', 'جيب شركات سياحة جديدة بالإيميل - بشكل احترافي وآمن', $body, 'window.AdminGrowth&&window.AdminGrowth.init(window.Panel);');
        exit;
    }

    /** اسم الموظفة في توقيع الرسالة: أول كلمة من اسمها (أو اسم الإيميل) */
    private function staffName(): string
    {
        // الاسم اللي الموظف كتبه لتوقيعه بيغلب اسم الحساب (اللي ممكن يبقى يوزرنيم)
        if ($sign = $this->service()->staffSignName((int) ($this->user['id'] ?? 0))) {
            return $sign;
        }
        return $this->accountName();
    }

    private function accountName(): string
    {
        // اسم حقيقي بس: لو الحساب من غير اسم، الرسالة بتتوقّع باسم المرسل المظبوط في إعدادات تسويق المنصة (مش جزء من الإيميل)
        foreach (['first_name', 'name'] as $k) {
            $n = trim((string) ($this->user[$k] ?? ''));
            if ($n !== '') {
                $first = trim((string) (preg_split('/\s+/u', $n)[0] ?? ''));
                // أسماء عامة (team, admin...) مش اسم شخص: الرسالة تتوقّع باسم المرسل المظبوط بدل «أنا team»
                if (preg_match('/^(team|admin|administrator|tourfecto|support|info|sales|test|user|owner|manager)$/i', $first)) {
                    continue;
                }
                return $first;
            }
        }
        return '';
    }

    /** اسم الموظفة في سجل التواصل: الاسم لو موجود، وإلا بداية إيميلها (للتعريف بس، مش في الرسالة) */
    private function staffLabel(): string
    {
        return $this->accountName() ?: ((string) strstr((string) ($this->user['email'] ?? ''), '@', true) ?: 'staff');
    }

    /** GET /admin/outreach-desk - مكتب التواصل: موظفة المبيعات بتبعت على واتساب من رسايل جاهزة */
    public function desk(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        $css = htmlspecialchars(asset_v('/assets/css/admin-outreach-desk.css'), ENT_QUOTES, 'UTF-8');
        $js = htmlspecialchars(asset_v('/assets/js/admin-outreach-desk.js'), ENT_QUOTES, 'UTF-8');
        $body = '<link rel="stylesheet" href="' . $css . '"><section id="deskRoot" class="dk" dir="rtl"><p>جاري التحميل…</p></section><script src="' . htmlspecialchars(asset_v('/assets/js/admin-lead-detail.js'), ENT_QUOTES, 'UTF-8') . '"></script><script src="' . $js . '"></script>';
        echo $this->renderPanelPage('outreach-desk', 'مكتب التواصل', 'اختيار الدولة وإرسال واتساب لكل شركة: بياناتها ورقمها والرسالة جاهزين للنسخ', $body, 'window.OutreachDesk&&window.OutreachDesk.init(window.Panel);');
        exit;
    }

    /** GET /api/admin/outreach-desk/leads?country=&view=&q=&page= */
    public function deskLeads(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            $r = $this->service()->deskLeads(['country' => strtoupper((string) $this->get('country', '')), 'view' => $this->get('view', 'todo'), 'tier' => $this->get('tier', ''), 'q' => $this->get('q', ''), 'page' => $this->get('page', 1)], ['name' => $this->staffName(), 'user_id' => (int) ($this->user['id'] ?? 0), 'all' => $this->canSeeTeam()]);
            return $this->success($r + ['csrf_token' => Csrf::token(), 'staff_name' => $this->staffName(), 'me' => $this->service()->staffMe((int) ($this->user['id'] ?? 0)), 'can_see_team' => $this->canSeeTeam()]);
        } catch (Throwable $e) {
            Logger::error('Outreach desk failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل الشركات', 503);
        }
    }

    /** GET /api/admin/outreach-desk/export?country=&view=&tier=&q= : نفس فلتر القايمة الحالية، CSV لكل الشركات المطابقة (مش صفحة واحدة بس) */
    public function deskExport(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        try {
            $csv = $this->service()->deskExportCsv(['country' => strtoupper((string) $this->get('country', '')), 'view' => $this->get('view', 'todo'), 'tier' => $this->get('tier', ''), 'q' => $this->get('q', '')], ['name' => $this->staffName(), 'user_id' => (int) ($this->user['id'] ?? 0), 'all' => $this->canSeeTeam()]);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="outreach-desk-' . date('Y-m-d_His') . '.csv"');
            header('Cache-Control: private, no-store');
            echo $csv;
            exit;
        } catch (Throwable $e) {
            Logger::error('Outreach desk export failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر التصدير', 503);
        }
    }

    private function canSeeTeam(): bool
    {
        return AdminAccess::can($this->user, 'team.view');
    }

    private function canManageTeam(): bool
    {
        return AdminAccess::can($this->user, 'team.manage');
    }

    /**
     * GET /api/admin/outreach-desk/staff-report?month=YYYY-MM&user_id=
     * الموظفة بتشوف كشفها هي بس؛ مين عنده صلاحية الفريق بيشوف أي موظفة وقايمة الموظفين وتعويض كل واحدة
     */
    public function staffReport(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        $me = (int) ($this->user['id'] ?? 0);
        $uid = (int) $this->get('user_id', 0) ?: $me;
        if ($uid !== $me && !$this->canSeeTeam()) {
            return $this->error('كل موظف يشوف كشفه فقط', 403);
        }
        try {
            $s = $this->service();
            $rate = (float) (new SystemSettingsService())->get('staff_usd_egp', '50');
            // الرقم القومي ورقم الحساب بيظهروا كاملين لصاحب الملف ولمالك المنصة بس؛ باقي مين يشوف الفريق بيشوف آخر 4 أرقام
            $own = $uid === $me;
            return $this->success(['report' => $s->staffReport($uid, (string) $this->get('month', date('Y-m')), $rate > 0 ? $rate : 50.0, $own || $this->canManageTeam(), $this->canManageTeam()),
                'staff' => $this->canSeeTeam() ? $s->staffList() : [], 'can_manage' => $this->canManageTeam(), 'is_self' => $own, 'pay_methods' => PlatformOutreachService::PAY_METHODS]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Staff report failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل الكشف', 503);
        }
    }

    /** POST /api/admin/outreach-desk/staff-profile {user_id?, ...الحقول}: الموظف بيعدّل بياناته هو، ومالك المنصة بيعدّل أي موظف (والمسمى والتعيين والحالة) */
    public function staffProfileSave(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        $me = (int) ($this->user['id'] ?? 0);
        $uid = (int) $this->get('user_id', 0) ?: $me;
        $owner = $this->canManageTeam();
        if ($uid !== $me && !$owner) {
            return $this->error('كل موظف يعدّل بياناته فقط', 403);
        }
        $in = [];
        foreach (['sign_name', 'full_name', 'phone', 'address', 'emergency_name', 'emergency_phone', 'national_id', 'pay_method', 'pay_account', 'job_title', 'start_date', 'status', 'internal_note', 'id_exempt'] as $k) {
            $v = $this->get($k, null);
            if ($v !== null) {
                $in[$k] = $v;
            }
        }
        try {
            return $this->success(['profile' => $this->service()->staffProfileSet($uid, $in, $owner, $this->staffLabel())]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Staff profile save failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر الحفظ', 503);
        }
    }

    /**
     * POST /api/admin/outreach-desk/staff-id-card (multipart: front و/أو back، consent=1، user_id?)
     * بيحفظ الصورة مشفّرة وبيقرا وش البطاقة بالذكاء الاصطناعي ويرجّع اقتراحات (مابتتحفظش في الملف غير لما الموظفة تأكّد)
     */
    public function staffIdCardUpload(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        $me = (int) ($this->user['id'] ?? 0);
        $uid = (int) $this->get('user_id', 0) ?: $me;
        if ($uid !== $me && !$this->canManageTeam()) {
            return $this->error('رفع الصور لصاحب الملف فقط', 403);
        }
        if ((string) $this->get('consent', '') !== '1') {
            return $this->error('لازم الموافقة الأول', 422);
        }
        $s = $this->service();
        $saved = [];
        $live = (string) $this->get('live', '') === '1'; // حفظ تدريجي للفيديو أثناء التسجيل
        try {
            foreach (['front', 'back', 'photo'] as $side) {
                $f = $_FILES[$side] ?? null;
                if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
                    continue;
                }
                if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                    return $this->error('الرفع فشل: يتجرّب بصورة أصغر', 422);
                }
                $s->staffIdCardSave($uid, $side, (string) file_get_contents((string) $f['tmp_name']));
                $saved[] = $side;
            }
            // مقطع فيديو قصير مع كل لقطة (اختياري): لو فشل مابيمنعش حفظ الصورة
            foreach (['front' => 'fclip', 'back' => 'bclip', 'photo' => 'pclip'] as $side => $clipSide) {
                $f = $_FILES[$side . '_clip'] ?? null;
                if ($f && ($f['error'] ?? 1) === UPLOAD_ERR_OK && is_uploaded_file((string) $f['tmp_name'])) {
                    try {
                        $s->staffIdCardClipSave($uid, $clipSide, (string) file_get_contents((string) $f['tmp_name']), !$live);
                        $saved[] = $clipSide;
                    } catch (InvalidArgumentException $e) {
                        Logger::info('Staff ID clip rejected', ['for' => $uid, 'side' => $clipSide, 'why' => $e->getMessage()]);
                    }
                }
            }
            // الصورة الشخصية لازم يبان فيها وش فعلًا (مش حيطة ولا باب اتصوّر غلط وهي لسه بتتوجّه): لو مفيهاش وش بنمسحها ونطلب إعادة
            if (in_array('photo', $saved, true) && !$s->staffSelfieHasFace($uid)) {
                $s->staffIdCardDelete($uid, 'photo');
                $s->staffIdCardDelete($uid, 'pclip');
                $saved = array_values(array_diff($saved, ['photo', 'pclip']));
                if (!$saved) {
                    return $this->error('مش واضح وش في الصورة: يتصوّر تاني والوش واضح قدام الكاميرا', 422);
                }
            }
            if (!$saved) {
                return $this->error('لازم صورة واحدة على الأقل', 422);
            }
            Logger::info('Staff ID card uploaded', ['by' => $me, 'for' => $uid, 'sides' => $saved]);
            $status = $s->staffIdCardStatus($uid);
            // رد الرفع بيوصل لمتصفح الموظف: مين عدا مالك المنصة ما يشوفش حتى في شبكة المتصفح إن فيديو اتسجّل
            if (!$this->canManageTeam()) {
                $status = array_intersect_key($status, array_flip(['front', 'back', 'photo']));
            }
            return $this->success(['id_card' => $status, 'extract' => in_array('front', $saved, true) ? $s->staffIdCardExtract($uid) : null]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Staff ID card upload failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر حفظ الصورة', 503);
        }
    }

    /** POST /api/admin/outreach-desk/staff-id-delete {user_id, side | history_id | all=1}: مالك المنصة بس، حذف نهائي من غير أثر */
    public function staffIdDelete(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        if (!$this->canManageTeam()) {
            return $this->error('غير مصرح', 403);
        }
        $uid = (int) $this->get('user_id', 0);
        if ($uid <= 0) {
            return $this->error('الموظف مش محدد', 422);
        }
        try {
            $n = $this->service()->staffIdCardDelete($uid, (string) $this->get('side', ''), (int) $this->get('history_id', 0), (string) $this->get('all', '') === '1');
            return $this->success(['deleted' => $n]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            return $this->error('تعذر الحذف', 503);
        }
    }

    /** POST /api/admin/outreach-desk/staff-recapture {user_id}: مالك المنصة بس بيطلب من موظف إعادة تصوير البطاقة والصورة (من غير مسح القديم) */
    public function staffRecapture(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        if (!$this->canManageTeam()) {
            return $this->error('غير مصرح', 403);
        }
        $uid = (int) $this->get('user_id', 0);
        try {
            $this->service()->staffRecaptureRequest($uid, $this->staffLabel());
            Logger::info('Staff ID recapture requested', ['by' => (int) ($this->user['id'] ?? 0), 'for' => $uid]);
            return $this->success(['requested' => true]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Staff recapture failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر الطلب', 503);
        }
    }

    /** GET /api/admin/outreach-desk/staff-id-card?side=front|back&user_id= : الصورة نفسها، لصاحبها ولمالك المنصة بس */
    public function staffIdCardView(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        $me = (int) ($this->user['id'] ?? 0);
        $uid = (int) $this->get('user_id', 0) ?: $me;
        // الصور (البطاقة والشخصية) لمالك المنصة بس: الموظف بيرفعها وبيعرف إنها اتسجّلت، مش بيعرضها
        if (!$this->canManageTeam()) {
            return $this->error('غير مصرح', 403);
        }
        $side = (string) $this->get('side', 'front');
        $historyId = (int) $this->get('history_id', 0);
        $card = $historyId > 0 ? $this->service()->staffIdCardHistoryGet($uid, $historyId) : (in_array($side, ['front', 'back', 'photo', 'fclip', 'bclip', 'pclip'], true) ? $this->service()->staffIdCardGet($uid, $side) : null);
        if (!$card) {
            return $this->error('مفيش صورة', 404);
        }
        Logger::info('Staff ID card viewed', ['by' => $me, 'for' => $uid, 'side' => $side]);
        $this->service()->staffDocViewLog($me, $uid, $side);
        header('Content-Type: ' . $card[0]);
        header('Content-Disposition: inline; filename="id-' . $side . (str_starts_with($card[0], 'video/') ? ($card[0] === 'video/mp4' ? '.mp4' : '.webm') : '.jpg') . '"');
        header('Content-Length: ' . strlen($card[1]));
        header('Cache-Control: private, no-store');
        header('X-Content-Type-Options: nosniff');
        echo $card[1];
        exit;
    }

    /** POST /api/admin/outreach-desk/staff-location {lat, lng, accuracy, consent=1}: الموظفة بس وبإذنها، مرة بتتسجّل كأساس */
    public function staffLocationSave(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        if ((string) $this->get('consent', '') !== '1') {
            return $this->error('لازم الموافقة على تسجيل الموقع', 422);
        }
        try {
            $acc = $this->get('accuracy', null);
            $r = $this->service()->staffLocationSave((int) ($this->user['id'] ?? 0), (float) $this->get('lat', 0), (float) $this->get('lng', 0), $acc !== null && $acc !== '' ? (int) round((float) $acc) : null);
            // الإحداثيات والمسافة من العنوان لمالك المنصة بس؛ الموظف بيتقاله إنه اتسجّل
            return $this->success($this->canManageTeam() ? ['recorded' => true, 'location' => $r] : ['recorded' => true]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Staff location save failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تسجيل الموقع', 503);
        }
    }

    /** POST /api/admin/outreach-desk/staff-comp {user_id, comp_type, commission_pct, monthly_salary, note}: بس لمن عنده صلاحية إدارة الفريق */
    public function staffCompSave(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        if (!$this->canManageTeam()) {
            return $this->error('تعديل النسب والمرتبات لمالك المنصة بس', 403);
        }
        try {
            $r = $this->service()->staffCompSet((int) $this->get('user_id', 0), (string) $this->get('comp_type', 'none'), (float) $this->get('commission_pct', 0), (float) $this->get('monthly_salary', 0), (string) $this->get('note', ''), $this->staffLabel());
            return $this->success(['comp' => $r]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Staff comp save failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر الحفظ', 503);
        }
    }

    /** GET /api/admin/outreach-desk/funnel?country= : نتايج التواصل (واتساب وإيميل) وأداء الموظفات آخر 7 أيام */
    public function deskFunnel(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            return $this->success($this->service()->deskFunnel(strtoupper((string) $this->get('country', ''))));
        } catch (Throwable $e) {
            Logger::error('Outreach desk funnel failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل النتايج', 503);
        }
    }

    /** POST /api/admin/outreach-desk/leads/{id}/social - {network: facebook|instagram, state: active|stale|empty|notfound|''} */
    public function deskSocial(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            return $this->success(['seen' => $this->service()->deskSetSocial((int) ($params['id'] ?? 0), (string) $this->get('network', ''), (string) $this->get('state', ''))]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    /** POST /api/admin/outreach-desk/leads/{id}/personalize - {force?}: رسالة واتساب مكتوبة خصيصًا للشركة دي من حالتها الفعلية */
    public function deskPersonalize(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            $r = $this->service()->deskPersonalize((int) ($params['id'] ?? 0), ['name' => $this->staffName()], (string) $this->get('force', '') === '1');
            return $r['ok'] ? $this->success($r) : $this->error((string) ($r['error'] ?? 'تعذر التخصيص'), 503);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Outreach personalize failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تخصيص الرسالة', 503);
        }
    }

    /** POST /api/admin/outreach-desk/leads/{id}/tag - {tag} فاضي = مسح */
    public function deskTag(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            return $this->success(['tag' => $this->service()->deskSetTag((int) ($params['id'] ?? 0), (string) $this->get('tag', ''))]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    /** POST /api/admin/outreach-desk/assistant (multipart: message?, image?): مساعد مبيعات بالذكاء الاصطناعي - بيقترح بس، مابيحفظش حاجة */
    public function deskAssistant(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        $image = null;
        $f = $_FILES['image'] ?? null;
        if ($f && ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if (($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file((string) $f['tmp_name'])) {
                return $this->error('رفع الصورة فشل: يتجرّب بصورة أصغر', 422);
            }
            $binary = (string) file_get_contents((string) $f['tmp_name']);
            $info = @getimagesizefromstring($binary);
            if (!$info || !in_array($info['mime'] ?? '', ['image/jpeg', 'image/png', 'image/webp'], true)) {
                return $this->error('الملف مش صورة (JPG أو PNG أو WebP)', 422);
            }
            $image = ['binary' => $binary, 'mime' => (string) $info['mime']];
        }
        $leadId = (int) $this->get('lead_id', 0);
        $userId = (int) ($this->user['id'] ?? 0);
        $message = (string) $this->get('message', '');
        // مشترك جديد: السياق (حالته وإيه اللي عمله) بيتبني هنا من السيرفر، مش من المتصفح. الموظف يشوف بس المشتركين المنسوبين له (إلا لو بيشوف الفريق)
        $signupContext = '';
        $signupUid = (int) $this->get('user_id', 0);
        if ($signupUid > 0) {
            $j = (new CustomerJourneyService())->forUser($signupUid);
            if (!$j) {
                return $this->error('العميل مش موجود', 404);
            }
            $owner = (int) ($j['source']['staff']['id'] ?? 0);
            if (!$this->canSeeTeam() && $owner !== $userId) {
                return $this->error('العميل ده مش منسوب ليك', 403);
            }
            $signupContext = (string) $j['assistant_context'];
            if ($leadId <= 0) {
                $leadId = (int) ($j['source']['lead_id'] ?? 0);
            }
        }
        // لو المحادثة مربوطة بشركة، السجل المحفوظ ليها هو المصدر (مشترك بين كل الموظفين وكل مرة تتفتح)، مش اللي الموظفة بعتته من المتصفح
        if ($leadId > 0) {
            $history = $this->service()->assistantChatHistory($leadId);
        } else {
            $history = [];
            $raw = json_decode((string) $this->get('history', '[]'), true);
            if (is_array($raw)) {
                foreach (array_slice($raw, -10) as $turn) {
                    if (is_array($turn) && isset($turn['role'], $turn['text'])) {
                        $history[] = ['role' => (string) $turn['role'] === 'assistant' ? 'assistant' : 'user', 'text' => (string) $turn['text']];
                    }
                }
            }
        }
        try {
            $r = $this->service()->assistantDraftReply($message, $image, $userId, null, $signupContext !== '' ? $signupContext : (string) $this->get('lead_context', ''), $history);
            if (!$r['ok']) {
                return $this->error($r['error'] ?? 'تعذر الرد', 422);
            }
            if ($leadId > 0) {
                $this->service()->assistantChatAppend($leadId, $userId, 'user', $message !== '' ? $message : '[سكرين مرفق]');
                $this->service()->assistantChatAppend($leadId, $userId, 'assistant', (string) ($r['suggested_reply'] ?? ''));
            }
            return $this->success($r);
        } catch (Throwable $e) {
            Logger::error('Outreach assistant failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل المساعد', 503);
        }
    }

    /**
     * GET /api/admin/outreach-desk/signups?all=1 : الشركات اللي سجّلت في المنصة بعد ما الموظف كلّمها (أو بعد ما فتحت تقرير بعتّه)،
     * كل واحدة بحالتها ورسالة واتساب جاهزة حسب مرحلتها. من يرى الفريق يقدر يطلب all=1 فيشوف الكل.
     */
    public function deskSignups(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        $this->service(); // بيتأكد إن عمود ربط التسجيل موجود قبل ما نستعلم بيه
        header('Cache-Control: private, no-store');
        try {
            $all = $this->canSeeTeam() && (string) $this->get('all', '') === '1';
            $list = (new CustomerJourneyService())->recentSignups(30, 30, null, $all ? null : (int) ($this->user['id'] ?? 0));
            return $this->success(['signups' => $list, 'all' => $all]);
        } catch (Throwable $e) {
            Logger::error('Desk signups failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل المشتركين', 503);
        }
    }

    /** GET /api/admin/outreach-desk/signups-alert?all=1 : تنبيه خفيف بأحدث المشتركين (المكتب بيسأل عليه كل دقيقة) */
    public function deskSignupsAlert(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        $this->service(); // بيتأكد إن عمود ربط التسجيل موجود قبل ما نستعلم بيه
        header('Cache-Control: private, no-store');
        try {
            $all = $this->canSeeTeam() && (string) $this->get('all', '') === '1';
            return $this->success(['items' => (new CustomerJourneyService())->newSignupAlerts($all ? null : (int) ($this->user['id'] ?? 0))]);
        } catch (Throwable $e) {
            Logger::error('Desk signup alert failed', ['error' => $e->getMessage()]);
            return $this->success(['items' => []]);
        }
    }

    /** GET /api/admin/outreach-desk/opens-alert?all=1 : تنبيه فوري بالشركات اللي فتحت التقرير في آخر 24 ساعة (المكتب بيسأل عليه كل دقيقة) */
    public function deskOpensAlert(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            $all = $this->canSeeTeam() && (string) $this->get('all', '') === '1';
            $staff = ['name' => $this->staffName(), 'user_id' => (int) ($this->user['id'] ?? 0), 'all' => $all];
            $svc = $this->service();
            $requests = [];
            try {
                $requests = $svc->connectRequestAlerts($staff);
            } catch (Throwable $e) {
                Logger::error('Connect requests alert failed', ['error' => $e->getMessage()]);
            }
            return $this->success(['items' => $svc->reportOpenAlerts($staff), 'connect' => $requests]);
        } catch (Throwable $e) {
            Logger::error('Desk opens alert failed', ['error' => $e->getMessage()]);
            return $this->success(['items' => []]);
        }
    }

    /** POST /api/admin/outreach-desk/connect-requests/{id}/handled : الموظفة خدت طلب الربط (بيختفي من تنبيهات الكل) */
    public function deskConnectHandled(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            return $this->success(['handled' => $this->service()->connectRequestHandled((int) ($params['id'] ?? 0), $this->staffLabel())]);
        } catch (Throwable $e) {
            Logger::error('Connect request handled failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر التحديث', 503);
        }
    }

    /** GET /api/admin/outreach-desk/viewers : مين فتح التقرير وكام مرة (الأكتر فتحًا الأول) */
    public function deskViewers(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            return $this->success(['viewers' => $this->service()->reportViewers(['name' => $this->staffName(), 'user_id' => (int) ($this->user['id'] ?? 0), 'all' => $this->canSeeTeam()])]);
        } catch (Throwable $e) {
            Logger::error('Outreach viewers failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل القائمة', 503);
        }
    }

    /** GET /api/admin/outreach-desk/leads/{id}/history : سجل كامل للشركة (إيميلات، تقرير، واتساب، مساعد، تسجيل) */
    public function deskHistory(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            $id = (int) ($params['id'] ?? 0);
            if (!$this->service()->leadVisibleTo($id, (int) ($this->user['id'] ?? 0), $this->canSeeTeam())) {
                return $this->error('الشركة دي مع موظف تاني', 403);
            }
            return $this->success(['events' => $this->service()->leadTimeline($id, !$this->canSeeTeam())]);
        } catch (Throwable $e) {
            Logger::error('Outreach history failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل السجل', 503);
        }
    }

    /** GET /api/admin/outreach-desk/leads/{id}/assistant-history : سجل محادثة المساعد المحفوظ لشركة معينة */
    public function deskAssistantHistory(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            $id = (int) ($params['id'] ?? 0);
            if (!$this->service()->leadVisibleTo($id, (int) ($this->user['id'] ?? 0), $this->canSeeTeam())) {
                return $this->error('الشركة دي مع موظف تاني', 403);
            }
            return $this->success(['history' => $this->service()->assistantChatHistory($id)]);
        } catch (Throwable $e) {
            Logger::error('Outreach assistant history failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل المحادثة', 503);
        }
    }

    /** POST /api/admin/outreach-desk/leads/{id}/action - {action, note} */
    public function deskAction(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            $r = $this->service()->deskAction((int) ($params['id'] ?? 0), (string) $this->get('action', ''), (string) $this->get('note', ''), (int) ($this->user['id'] ?? 0), $this->staffLabel(), $this->canSeeTeam(), (string) $this->get('reason', ''), $this->get('followup_at') !== null ? (string) $this->get('followup_at') : null);
            return $this->success($r);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), $e->getCode() === 409 ? 409 : 422); // 409 = الشركة اتبعتلها موظف تاني
        }
    }

    /** GET /api/admin/outreach-desk/claimed?ids=1,2,3 : أي من الشركات دي اتبعتلها موظف تاني دلوقتي (عشان تتشال من القايمة في لحظتها) */
    public function deskClaimed(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        $ids = array_map('intval', array_filter(explode(',', (string) $this->get('ids', '')), 'strlen'));
        try {
            return $this->success(['claimed' => $this->service()->deskClaimed($ids, (int) ($this->user['id'] ?? 0))]);
        } catch (Throwable $e) {
            Logger::error('Outreach desk claimed failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر التحديث', 503);
        }
    }

    /** GET /admin/outreach-sent - المرسول لهم حسب اليوم (الموظف: اللي بعتهم هو، ومالك المنصة: كل الموظفين وتفاصيلهم) */
    public function sentPage(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        $css = htmlspecialchars(asset_v('/assets/css/admin-outreach-desk.css'), ENT_QUOTES, 'UTF-8');
        $js = htmlspecialchars(asset_v('/assets/js/admin-outreach-sent.js'), ENT_QUOTES, 'UTF-8');
        $body = '<link rel="stylesheet" href="' . $css . '"><section id="sentRoot" class="dk" dir="rtl"><p>جاري التحميل…</p></section><script src="' . htmlspecialchars(asset_v('/assets/js/admin-lead-detail.js'), ENT_QUOTES, 'UTF-8') . '"></script><script src="' . $js . '"></script>';
        echo $this->renderPanelPage('outreach-sent', 'المرسول لهم', 'كل شركة اتبعتلها واتساب: مين بعت ومتى والنتيجة، حسب اليوم', $body, 'window.OutreachSent&&window.OutreachSent.init(window.Panel);');
        exit;
    }

    /** GET /admin/site-scan - فحص أي موقع: بيانات التواصل واحتياجات الموقع */
    public function siteScanPage(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        $css = htmlspecialchars(asset_v('/assets/css/admin-outreach-desk.css'), ENT_QUOTES, 'UTF-8');
        $js = htmlspecialchars(asset_v('/assets/js/admin-site-scan.js'), ENT_QUOTES, 'UTF-8');
        $body = '<link rel="stylesheet" href="' . $css . '"><section id="scanRoot" class="dk" dir="rtl"><p>جاري التحميل…</p></section><script src="' . $js . '"></script>';
        echo $this->renderPanelPage('site-scan', 'فحص موقع', 'اكتبي لينك أي موقع ويطلّعلك بيانات التواصل واحتياجات الموقع', $body, 'window.SiteScan&&window.SiteScan.init(window.Panel,' . json_encode(Csrf::token()) . ');');
        exit;
    }

    /** POST /api/admin/outreach-desk/site-scan {url} - بيفحص صفحات الموقع (لحد 6 صفحات) ويرجّع التواصل والاحتياجات */
    public function siteScan(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        if ($e = $this->rateLimitGuard('user', 'platform_site_scan', 20, 600)) {
            return $e;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        header('Cache-Control: private, no-store');
        try {
            $r = SiteContactScanner::scan((string) $this->get('url', ''), [PlatformOutreachService::class, 'httpFetch'], [PlatformOutreachService::class, 'siteStatus']);
            return $this->success($r);
        } catch (Throwable $e) {
            Logger::error('Site scan failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر فحص الموقع', 503);
        }
    }

    /** POST /api/admin/outreach-desk/site-scan/prepare {url,name,email?,phone?} - بيحفظ الموقع كشركة ويفحصها ويجهّز رسالة واتساب ورسالة إيميل (من غير إرسال) */
    public function siteScanPrepare(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        if ($e = $this->rateLimitGuard('user', 'platform_site_prepare', 20, 600)) {
            return $e;
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }
        header('Cache-Control: private, no-store');
        try {
            $r = $this->service()->scanLeadPrepare([
                'url' => (string) $this->get('url', ''), 'name' => (string) $this->get('name', ''),
                'email' => (string) $this->get('email', ''), 'phone' => (string) $this->get('phone', ''),
                'force_customer' => (string) $this->get('force_customer', '') === '1',
            ],['name' => $this->staffName()]);
            return $this->success($r);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Site scan prepare failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تجهيز الرسالة', 503);
        }
    }

    /** POST /api/admin/outreach-desk/site-scan/send-email {lead_id, subject?} - إرسال فوري لإيميل التسويق الأول للشركة */
    public function siteScanSendEmail(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        if ($e = $this->rateLimitGuard('user', 'platform_site_email', 30, 600)) {
            return $e;
        }
        header('Cache-Control: private, no-store');
        try {
            $r = $this->service()->sendLeadEmailNow((int) $this->get('lead_id', 0), (string) $this->get('subject', ''));
            Logger::info('Site scan email sent', ['lead' => (int) $this->get('lead_id', 0), 'by' => (int) ($this->user['id'] ?? 0)]);
            return $this->success($r);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Site scan email failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر إرسال الإيميل', 503);
        }
    }

    /** GET /api/admin/outreach-desk/sent?from=&to=&staff_id=&country=&q= */
    public function deskSent(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            $all = $this->canSeeTeam();
            $r = $this->service()->deskSent(['from' => $this->get('from', ''), 'to' => $this->get('to', ''), 'staff_id' => $this->get('staff_id', 0), 'country' => strtoupper((string) $this->get('country', '')), 'q' => $this->get('q', '')], (int) ($this->user['id'] ?? 0), $all);
            return $this->success($r + ['all' => $all, 'csrf_token' => Csrf::token(), 'can_manage' => $all]);
        } catch (Throwable $e) {
            Logger::error('Outreach desk sent failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل المرسول لهم', 503);
        }
    }

    /** GET /api/admin/outreach-desk/team-today : لوحة أداء يومية - لمين عنده صلاحية الفريق بس */
    public function deskTeamToday(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        if (!$this->canSeeTeam()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            return $this->success($this->service()->teamDailyStats());
        } catch (Throwable $e) {
            Logger::error('Outreach desk team-today failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل الأداء اليومي', 503);
        }
    }

    /** GET /api/admin/growth/segments - مقارنة أداء الفئات (جوجل، تريب أدفايزر، الحجم، الموقع) */
    public function segments(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            @set_time_limit(60);
            return $this->success($this->service()->segmentReport());
        } catch (Throwable $e) {
            Logger::error('Growth segments failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر حساب الفئات', 503);
        }
    }

    /** GET /api/admin/growth */
    public function overview(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            $s = $this->service();
            return $this->success(['stats' => $s->stats(), 'settings' => $s->getSettings(true), 'senders' => $s->listSenders(), 'csrf_token' => Csrf::token(), 'admin_email' => (string) ($this->user['email'] ?? '')]);
        } catch (Throwable $e) {
            Logger::error('Growth overview failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل البيانات: ' . $e->getMessage(), 503);
        }
    }

    /** GET /api/admin/growth/leads */
    public function leads(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        return $this->success($this->service()->leads(['status' => $this->get('status', ''), 'country' => $this->get('country', ''), 'city' => $this->get('city', ''), 'track' => $this->get('track', ''), 'approval' => $this->get('approval', ''), 'stage' => $this->get('stage', ''), 'q' => $this->get('q', ''), 'page' => $this->get('page', 1)]));
    }

    /** GET /api/admin/growth/campaigns - الحملات اللي اتبعتت بأرقامها */
    public function campaigns(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        return $this->success($this->service()->campaigns());
    }

    /** GET /api/admin/growth/messages - سجل الرسايل اللي اتبعتت */
    public function sentMessages(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        return $this->success($this->service()->sentMessages(['country' => $this->get('country', ''), 'track' => $this->get('track', ''), 'step' => $this->get('step', ''), 'status' => $this->get('status', ''), 'q' => $this->get('q', ''), 'page' => $this->get('page', 1)]));
    }

    /** GET /api/admin/growth/messages/{id} - تفاصيل رسالة واحدة (المستلم، الأحداث، النص) */
    public function messageDetail(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        $d = $this->service()->messageDetail((int) ($params['id'] ?? 0));
        return $d ? $this->success($d) : $this->error('الرسالة مش موجودة', 404);
    }

    /** POST /api/admin/growth/scan - افحص مواقع الشركات الجديدة وحدد احتياجها */
    public function scan(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        @set_time_limit(120);
        return $this->success(['scanned' => $this->service()->scan(20, 80)]);
    }

    /** أسباب رفض البوابة القانونية (SalesCompliance) بالعربي، لإظهارها للأدمن لما الموافقة الجماعية ترجع صفر */
    private const COMPLIANCE_REASON_TEXT_AR = [
        'no_email' => 'من غير إيميل', 'objected' => 'اعترضت أو طلبت التوقف', 'no_postal_address' => 'عنوان الشركة البريدي ناقص في إعدادات الإيميل',
        'casl_needs_opt_in' => 'كندا: محتاجة موافقة مسجّلة (CASL)', 'country_needs_opt_in' => 'ألمانيا/النمسا: محتاجة موافقة مسجّلة',
        'region_basis_not_confirmed' => 'الأساس القانوني لمنطقتها لسه مش مؤكد (AI CEO ← العملاء المحتملين والمبيعات)',
        'personal_email_needs_opt_in' => 'إيميل شخص مش إيميل عام للشركة (برّه أمريكا محتاج موافقة مسجّلة)',
    ];

    /** POST /api/admin/growth/approve - {ids:[..]} أو {all:true} */
    public function approve(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        $ids = $this->get('ids', []);
        $blocked = [];
        $n = $this->service()->approve(is_array($ids) ? $ids : [], (bool) $this->get('all', false), strtoupper((string) $this->get('country', '')), (bool) $this->get('tours_only', false), $blocked);
        $msg = 'اتوافق على ' . $n . ' شركة';
        if ($n === 0 && $blocked) {
            arsort($blocked);
            $texts = [];
            foreach (array_slice($blocked, 0, 3, true) as $reason => $count) {
                $texts[] = (self::COMPLIANCE_REASON_TEXT_AR[$reason] ?? $reason) . ' (' . $count . ')';
            }
            $msg = 'اتوافق على 0 شركة - كلها ممنوعة بالبوابة القانونية: ' . implode('، ', $texts) . '.';
        }
        return $this->success(['approved' => $n, 'blocked' => $blocked], $msg);
    }

    /** GET /api/admin/growth/leads/{id}/preview - الرسالة الجاية للشركة دي بالظبط */
    public function leadPreview(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        try {
            return $this->success($this->service()->previewLead((int) ($params['id'] ?? 0), null, (int) $this->get('step', 0)));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 404);
        }
    }

    /** GET /api/admin/growth/leads/{id} - كل بيانات الشركة (السحب، فحص الموقع، جوجل، المقارنة، الرسايل، السجل) */
    public function leadDetail(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            $id = (int) ($params['id'] ?? 0);
            if (!$this->service()->leadVisibleTo($id, (int) ($this->user['id'] ?? 0), $this->canSeeTeam())) {
                return $this->error('الشركة دي مع موظف تاني', 403);
            }
            $d = $this->service()->leadDetail($id);
            return $d ? $this->success($d) : $this->error('الشركة مش موجودة', 404);
        } catch (Throwable $e) {
            Logger::error('Outreach lead detail failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تحميل بيانات الشركة', 503);
        }
    }

    /** GET /api/admin/growth/leads/{id}/follow-up - رسالة المتابعة الجاهزة لشركة فتحت التقرير (واتساب/إيميل) */
    public function leadFollowUp(array $params = []): array
    {
        if (!$this->allowed()) {
            return $this->error('غير مصرح', 403);
        }
        header('Cache-Control: private, no-store');
        try {
            $id = (int) ($params['id'] ?? 0);
            if (!$this->service()->leadVisibleTo($id, (int) ($this->user['id'] ?? 0), $this->canSeeTeam())) {
                return $this->error('الشركة دي مع موظف تاني', 403);
            }
            $d = $this->service()->followUp($id, $this->staffName());
            return $d ? $this->success($d) : $this->error('الشركة مش موجودة', 404);
        } catch (Throwable $e) {
            Logger::error('Outreach follow-up failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر تجهيز الرسالة', 503);
        }
    }

    /** POST /api/admin/growth/leads/{id}/whatsapp-send - {message}: بيبعت رسالة المتابعة من واتساب المنصة الرسمي (Cloud API) */
    public function leadWhatsAppSend(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            $id = (int) ($params['id'] ?? 0);
            if (!$this->service()->leadVisibleTo($id, (int) ($this->user['id'] ?? 0), $this->canSeeTeam())) {
                return $this->error('الشركة دي مع موظف تاني', 403);
            }
            $r = $this->service()->sendFollowUpViaWhatsApp($id, (string) $this->get('message', ''), (int) ($this->user['id'] ?? 0), $this->staffLabel());
            return $this->success($r, 'اتبعتت من واتساب المنصة');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Outreach WhatsApp follow-up failed', ['error' => $e->getMessage()]);
            return $this->error('تعذر الإرسال دلوقتي', 503);
        }
    }

    /** POST /api/admin/growth/settings */
    public function saveSettings(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            $in = $this->get('settings', []);
            if (!is_array($in)) {
                throw new InvalidArgumentException('بيانات غير صالحة');
            }
            $s = $this->service();
            if (($in['enabled'] ?? '') === '1') {
                (new SystemSettingsService())->set('outreach_paused_reason', '');
            }
            return $this->success(['settings' => $s->saveSettings($in)], 'اتحفظ');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    /** POST /api/admin/growth/senders - إضافة صندوق إرسال إضافي أو تعديله (id موجود) */
    public function saveSender(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            $in = $this->get('sender', []);
            if (!is_array($in)) {
                throw new InvalidArgumentException('بيانات غير صالحة');
            }
            return $this->success(['senders' => $this->service()->saveSender($in)], 'اتحفظ');
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    /** POST /api/admin/growth/senders/{id}/delete */
    public function deleteSender(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        $s = $this->service();
        return $s->deleteSender((string) ($params['id'] ?? '')) ? $this->success(['senders' => $s->listSenders()], 'اتمسح') : $this->error('الصندوق مش موجود', 404);
    }

    /** POST /api/admin/growth/senders/{id}/check - اختبار اتصال وتسجيل دخول SMTP (id = main أو صندوق إضافي) من غير ما يتبعت إيميل */
    public function checkSender(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            $r = $this->service()->checkSenderConnection((string) ($params['id'] ?? ''));
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 404);
        } catch (Throwable $e) {
            return $this->error('تعذر اختبار الاتصال', 422);
        }
        // رسالة الخطأ من السيرفر بس (مفيش باسورد أو بيانات دخول فيها)
        return !empty($r['success']) ? $this->success([], 'الاتصال والدخول شغالين ✅') : $this->error('فشل الاتصال: ' . mb_substr((string) ($r['error'] ?? ''), 0, 250), 422);
    }

    /** POST /api/admin/growth/senders/{id}/test - رسالة تجربة لإيميلك من الصندوق ده */
    public function testSender(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        $to = trim((string) $this->get('email', $this->user['email'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return $this->error('اكتب إيميل صحيح', 422);
        }
        try {
            $r = $this->service()->testSender((string) ($params['id'] ?? ''), $to);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 404);
        } catch (Throwable $e) {
            if (class_exists('Logger')) {
                Logger::warning('Sender test failed', ['id' => $params['id'] ?? null, 'error' => $e->getMessage()]);
            }
            // status لازم يكون <500 وإلا CustomerError بيبدّل الرسالة برسالة عامة ويختفي سبب العطل الحقيقي
            return $this->error('تعذر اختبار الصندوق: ' . $e->getMessage(), 422);
        }
        // نفس السبب: 502 بيخلي CustomerError يمسح نص الخطأ الحقيقي (خادم/باسورد غلط) ويرجّع رسالة عامة
        return !empty($r['success']) ? $this->success([], 'اتبعتت لـ ' . $to . '، شوف الـ Inbox') : $this->error('الإرسال فشل: ' . ($r['error'] ?? 'اتأكد من الخادم والباسورد'), 422);
    }

    /** POST /api/admin/growth/import */
    public function import(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        @set_time_limit(180);
        try {
            $s = $this->service();
            $url = trim((string) $this->get('url', ''));
            $text = (string) $this->get('text', '');
            $r = $url !== '' ? $s->importFromUrl($url) : ($text !== '' ? $s->importText($text) : null);
            if ($r === null) {
                return $this->error('حط رابط البيانات أو الصق البيانات', 422);
            }
            return $this->success($r, 'تم الاستيراد');
        } catch (InvalidArgumentException | RuntimeException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (Throwable $e) {
            Logger::error('Growth import failed', ['error' => $e->getMessage()]);
            return $this->error('حصلت مشكلة في الاستيراد', 500);
        }
    }

    /** POST /api/admin/growth/leads/{id}/status */
    public function leadStatus(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        try {
            $id = (int) ($params['id'] ?? 0);
            if ($this->get('status') === 'delete') {
                $this->service()->deleteLead($id);
            } else {
                $note = $this->get('note');
                $this->service()->setLeadStatus($id, (string) $this->get('status', ''), is_string($note) && $note !== '' ? mb_substr($note, 0, 1000) : null);
            }
            return $this->success([]);
        } catch (InvalidArgumentException $e) {
            return $this->error($e->getMessage(), 422);
        }
    }

    /** POST /api/admin/growth/preview - شكل الرسالة لشركة حقيقية من القائمة */
    public function preview(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        $s = $this->service();
        $set = $s->getSettings();
        $tpl = $this->get('templates');
        if (is_array($tpl)) {
            $set['templates'] = array_replace_recursive($set['templates'], $tpl);
        }
        $lead = $s->sampleLead();
        $lang = in_array($this->get('lang'), ['ar', 'en'], true) ? $this->get('lang') : $lead['language'];
        $lead['language'] = $lang;
        $step = max(1, min(3, (int) $this->get('step', 1)));
        $m = $s->compose($lead, $step, $set);
        return $this->success(['subject' => $m['subject'], 'html' => $m['html'], 'lead' => ['company' => $lead['company'], 'city' => $lead['city'] ?? '', 'rating' => $lead['rating'] ?? null, 'reviews' => $lead['reviews'] ?? null]]);
    }

    /** POST /api/admin/growth/test - يبعت الرسالة لإيميلك انت */
    public function test(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        $to = trim((string) $this->get('email', $this->user['email'] ?? ''));
        if (!filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return $this->error('اكتب إيميل صحيح', 422);
        }
        $s = $this->service();
        $set = $s->getSettings();
        $lead = $s->sampleLead();
        // لينكات التجربة مابتتحسبش على الشركة الحقيقية اللي اتاخدت كعيّنة
        $lead['token'] = 'pv-' . $lead['token'];
        $step = max(1, min(3, (int) $this->get('step', 1)));
        $m = $s->compose($lead, $step, $set);
        $mailer = new Mailer();
        if ($set['smtp_host'] !== '') {
            $mailer->configure(['host' => $set['smtp_host'], 'port' => (int) $set['smtp_port'], 'username' => $set['smtp_username'], 'password' => $set['smtp_password'], 'encryption' => $set['smtp_encryption']]);
        }
        $mailer->configure(['from_email' => $set['from_email'], 'from_name' => $set['sender_name']]);
        $r = $mailer->send($to, 'Test', '[تجربة] ' . $m['subject'], $m['html'], $set['reply_to'] !== '' ? ['Reply-To' => $set['reply_to']] : []);
        return !empty($r['success']) ? $this->success([], 'اتبعتت لـ ' . $to) : $this->error('الإرسال فشل: ' . ($r['error'] ?? ''), 502);
    }

    /** POST /api/admin/growth/run - دفعة دلوقتي (بتحترم الحد اليومي) */
    public function runNow(array $params = []): array
    {
        if ($e = $this->guard()) {
            return $e;
        }
        @set_time_limit(120);
        $s = $this->service();
        $what = $this->get('what', 'send');
        if ($what === 'enrich') {
            return $this->success(['found' => $s->enrich(15, 50)]);
        }
        if ($what === 'bounces') {
            return $this->success($s->checkBounces());
        }
        if ($what === 'clean_queue') {
            @set_time_limit(150);
            return $this->success($s->proactiveCleanQueue(25));
        }
        $r = $s->run(null, null, true);
        (new SystemSettingsService())->set('outreach_last_run', date('Y-m-d H:i:s'));
        return $this->success($r);
    }

    // ------------------------------------------------------------ لينكات عامة (من غير تسجيل دخول)

    /** GET/POST /p/u/{token} - إلغاء الاشتراك */
    public function unsubscribe(array $params = []): array
    {
        $s = $this->service();
        [$token, $real] = $this->token($params);
        $lead = $s->leadByToken($token);
        $post = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
        // POST = ضغطة الزرار أو One-Click من مزوّد الإيميل (أحيانًا من غير يوزر-إيجنت): الإلغاء بيتنفّذ دايمًا إلا للتجربة والأدمن
        if ($post && $lead && !str_starts_with((string) ($params['token'] ?? ''), 'pv-') && !$this->allowed()) {
            $s->unsubscribe($token);
        }
        $ar = ($lead['language'] ?? 'ar') === 'ar';
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: no-store');
        $done = $post || ($lead && $lead['status'] === 'unsubscribed');
        $title = $done ? ($ar ? 'تم إلغاء الاشتراك' : 'You are unsubscribed') : ($ar ? 'إلغاء الاشتراك' : 'Unsubscribe');
        $msg = !$lead ? ($ar ? 'الرابط ده مش صالح.' : 'This link is not valid.')
            : ($done ? ($ar ? 'مش هنبعتلكم رسايل تاني. آسفين على الإزعاج.' : 'You will not receive any more emails from us. Sorry for the bother.')
                : ($ar ? 'متأكدين إنكم مش عاوزين رسايل تاني من Tourfecto؟' : 'Stop all emails from Tourfecto?'));
        $btn = ($lead && !$done) ? '<form method="post"><button style="background:#0E4D64;color:#fff;border:0;padding:12px 22px;border-radius:8px;font-size:15px;cursor:pointer">' . ($ar ? 'أيوه، ألغِ الاشتراك' : 'Yes, unsubscribe') . '</button></form>' : '';
        echo '<!doctype html><html lang="' . ($ar ? 'ar' : 'en') . '" dir="' . ($ar ? 'rtl' : 'ltr') . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex"><title>' . $title . '</title></head><body style="font-family:Arial,Tahoma,sans-serif;background:#f4f6f8;display:flex;align-items:center;justify-content:center;min-height:100vh;margin:0"><div style="background:#fff;padding:32px;border-radius:14px;max-width:420px;text-align:center;box-shadow:0 4px 20px #0001"><h1 style="font-size:22px">' . $title . '</h1><p style="color:#555;line-height:1.7">' . $msg . '</p>' . $btn . '</div></body></html>';
        exit;
    }

    /** GET /p/c/{token}/{step} - ضغطة على اللينك */
    public function click(array $params = []): array
    {
        $s = $this->service();
        $step = max(1, min(5, (int) ($params['step'] ?? 1)));
        [$token, $real] = $this->token($params);
        $lead = $s->track($token, $step, 'click', $real);
        if ($lead && $real && class_exists('FunnelEvents')) {
            // src=report: الضغطة جت من زرار صفحة التقرير نفسها (مش من لينك الإيميل)
            FunnelEvents::record(FunnelEvents::CTA_CLICK, (int) $lead['id'], null, ['step' => $step, 'src' => ($_GET['src'] ?? '') === 'report' ? 'report' : 'email']);
        }
        if ($lead && $real && !headers_sent()) {
            // بنفتكر الشركة اللي ضغطت لحد ما تسجّل (حتى لو بإيميل تاني): الربط بيتم أول ما الحساب يدخل المنصة
            setcookie('tf_lead_ref', (string) $token, ['expires' => time() + 30 * 86400, 'path' => '/', 'secure' => !empty($_SERVER['HTTPS']) || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https'), 'httponly' => true, 'samesite' => 'Lax']);
        }
        $url = $lead ? $s->signupLinkFor($lead, $step) : (defined('APP_URL') ? rtrim(APP_URL, '/') : '/') . '/register';
        header('Location: ' . $url, true, 302);
        exit;
    }

    /** GET /p/w/{token}/{step} - زرار الواتساب: الشركة هي اللي بتبدأ المحادثة */
    public function whatsapp(array $params = []): array
    {
        $step = max(1, min(5, (int) ($params['step'] ?? 1)));
        [$token, $real] = $this->token($params);
        $url = $this->service()->whatsappUrl($token, $step, $real);
        header('Location: ' . ($url ?: ((defined('APP_URL') ? rtrim(APP_URL, '/') : '') . '/register')), true, 302);
        exit;
    }

    /** GET /p/r/{token} - التقرير المجاني للشركة: احتياجاتها بأرقامها والخدمات اللي بتحلها */
    public function report(array $params = []): array
    {
        [$token, $real] = $this->token($params);
        $r = $this->service()->report($token, $real); // الأدمن وهو بيراجع مابيتحسبش
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header('X-Robots-Tag: noindex, nofollow');
        if (!$r) {
            http_response_code(404);
            echo '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><p style="font-family:Arial;padding:40px;text-align:center">This link is not valid.</p>';
            exit;
        }
        $lang = $r['lang'];
        $l = $r['lead'];
        if (str_starts_with((string) ($params['token'] ?? ''), 'pv-')) {
            $l['token'] = 'pv-' . $l['token']; // زراير التقرير في التجربة كمان مابتتحسبش
        }
        $step = max(1, min(5, (int) ($_GET['s'] ?? 1)));
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $T = [
            'ar' => ['title' => 'تقرير مجاني لـ', 'intro' => 'ده اللي لقيناه لما بصّينا على بيانات شركتكم الظاهرة على الإنترنت، وإزاي Tourfecto بيساعد في كل نقطة.', 'fix' => 'إزاي Tourfecto بيحلها', 'cta' => 'ابدأوا مجانًا', 'wa' => 'كلّمونا على واتساب', 'note' => 'التقرير معمول من بيانات عامة (التقييمات وموقعكم). مش عاوزين رسايل تاني؟', 'unsub' => 'إلغاء الاشتراك', 'rating' => 'التقييم', 'next' => ['في دقيقتين تشوفوا نتيجة موقعكم:', 'سجّلوا بالإيميل وباسورد بس (دقيقة)', 'بنفحص موقعكم ونوريكم مشاكله بالتفصيل', 'تقرروا إيه اللي يتصلّح'], 'sticky' => 'ابدأوا مجانًا'],
            'en' => ['title' => 'Free report for', 'intro' => 'Here is what we found looking at your public online presence, and how Tourfecto helps with each point.', 'fix' => 'How Tourfecto fixes it', 'cta' => 'Start free', 'wa' => 'Message us on WhatsApp', 'note' => 'This report is based on public data (your reviews and website). Prefer no more emails?', 'unsub' => 'Unsubscribe', 'rating' => 'Rating', 'next' => ['In two minutes you see your own site results:', 'Sign up with just an email and password (1 minute)', 'We scan your website and show each problem in detail', 'You decide what to fix'], 'sticky' => 'Start free'],
            'tr' => ['title' => 'Ücretsiz rapor:', 'intro' => 'İnternetteki herkese açık bilgilerinize baktığımızda bulduklarımız ve Tourfecto\'nun her konuda nasıl yardımcı olduğu.', 'fix' => 'Tourfecto nasıl çözer', 'cta' => 'Ücretsiz başlayın', 'wa' => "WhatsApp'tan yazın", 'note' => 'Bu rapor herkese açık verilere (yorumlarınız ve web siteniz) dayanır. Başka e-posta istemiyor musunuz?', 'unsub' => 'Abonelikten çıkın', 'next' => ['İki dakikada sitenizin sonucunu görün:', 'Yalnızca e-posta ve şifreyle kaydolun (1 dakika)', 'Web sitenizi tarar, her sorunu ayrıntılı gösteririz', 'Neyin düzeltileceğine siz karar verirsiniz'], 'sticky' => 'Ücretsiz başlayın'],
        ][$lang];
        $T += ['rating' => 'Puan'];
        $base = defined('APP_URL') ? rtrim(APP_URL, '/') : '';
        $cards = '';
        if (!empty($r['audit'])) {
            $cards = $this->auditSections($r['audit'], $l, $lang, $e);
            $r['items'] = [];
        }
        foreach ($r['items'] as $i => $it) {
            $cards .= '<section class="card"><div class="num">' . ($i + 1) . '</div><div><h2>' . $e($it['label']) . '</h2><p>' . $e($it['finding']) . '</p><h3>' . $e($T['fix']) . '</h3><ul>'
                . implode('', array_map(static fn ($s) => '<li>' . $e($s) . '</li>', $it['services'])) . '</ul></div></section>';
        }
        $meta = array_filter([$l['city'] ?? '', OutreachAudit::publicCategory((string) ($l['category'] ?? '')), $l['rating'] ? $T['rating'] . ' ' . rtrim(rtrim(number_format((float) $l['rating'], 1), '0'), '.') . ($l['reviews'] ? ' (' . number_format((int) $l['reviews']) . ')' : '') : '']);
        $dir = $lang === 'ar' ? 'rtl' : 'ltr';
        // زرار واحد واضح لكل الصفحة: «ابدأوا مجانًا» (مرتين + شريط ثابت على الموبايل، كلهم نفس الوجهة). الواتساب لينك صغير تحت مش زرار منافس.
        $ctaUrl = $base . '/p/c/' . $l['token'] . '/' . $step . '?src=report';
        $offer = PlatformOutreachService::trialOffer($lang);
        $nx = $T['next'];
        $steps = '<div class="next"><b>' . $e($nx[0]) . '</b><ol><li>' . $e($nx[1]) . '</li><li>' . $e($nx[2]) . '</li><li>' . $e($nx[3]) . '</li></ol></div>';
        $mkCta = static fn (string $extra) => '<div class="cta">' . ($offer !== '' ? '<p class="offer">' . $e($offer) . '</p>' : '') . '<a class="btn" href="' . $e($ctaUrl) . '">' . $e($T['cta']) . '</a>' . $extra . '</div>';
        $topCta = $mkCta($steps);
        $wa = $r['has_whatsapp'] ? '<p class="wa"><a href="' . $e($base . '/p/w/' . $l['token'] . '/' . $step) . '">' . $e($T['wa']) . '</a></p>' : '';
        $sticky = '<div class="sticky"><a class="btn" href="' . $e($ctaUrl) . '">' . $e($T['sticky']) . '</a></div>';
        echo '<!doctype html><html lang="' . $lang . '" dir="' . $dir . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . $e($T['title'] . ' ' . $l['company']) . '</title><style>'
            . 'body{margin:0;background:#f4f6f8;color:#1f2933;font-family:Tahoma,Arial,sans-serif;line-height:1.7}.wrap{max-width:760px;margin:0 auto;padding:28px 16px 48px}'
            . 'header{background:#0E4D64;color:#fff;border-radius:16px;padding:26px 24px;margin-bottom:18px}header h1{margin:0 0 6px;font-size:24px}header p{margin:0;opacity:.9}.meta{font-size:13px;opacity:.85;margin-top:8px}'
            . '.card{display:flex;gap:14px;background:#fff;border-radius:14px;padding:18px;margin:12px 0;box-shadow:0 2px 10px #0000000d}.num{flex:0 0 34px;height:34px;border-radius:50%;background:#e6f2f5;color:#0E4D64;font-weight:bold;display:flex;align-items:center;justify-content:center}'
            . '.card h2{margin:2px 0 6px;font-size:18px}.card h3{margin:12px 0 4px;font-size:14px;color:#0E4D64}.card ul{margin:0;padding-inline-start:20px}.card p{margin:0}'
            . '.score{display:flex;gap:18px;align-items:center;background:#fff;border-radius:16px;padding:20px;margin:12px 0;box-shadow:0 2px 10px #0000000d}.ring{flex:0 0 110px;height:110px;border-radius:50%;display:flex;align-items:center;justify-content:center}.ring b{background:#fff;width:86px;height:86px;border-radius:50%;display:flex;align-items:center;justify-content:center;font-size:30px}'
            . '.score h2{margin:0 0 4px;font-size:19px}.score p{margin:0;color:#555}.pillars{background:#fff;border-radius:16px;padding:18px 20px;margin:12px 0;box-shadow:0 2px 10px #0000000d}.pill{display:grid;grid-template-columns:130px 1fr 40px;gap:10px;align-items:center;margin:8px 0;font-size:14px}.bar{height:10px;background:#eef0f3;border-radius:99px;overflow:hidden}.bar i{display:block;height:100%;border-radius:99px}'
            . '.gap{display:flex;gap:12px;background:#fff;border-radius:14px;padding:14px 16px;margin:10px 0;box-shadow:0 2px 10px #0000000d;border-inline-start:5px solid #ccc}.gap .ic{font-size:22px}.gap small{color:#888;font-weight:bold}.gap p{margin:2px 0 6px}.fix{font-size:13px;color:#0E4D64;background:#eef6f8;border-radius:8px;padding:6px 10px;display:inline-block}'
            . '.chips{display:flex;flex-wrap:wrap;gap:8px;margin-top:8px}.chip{padding:5px 12px;border-radius:99px;font-size:13px;font-weight:bold}.chip.on{background:#e3f6ec;color:#1d7a4a}.chip.off{background:#fdecec;color:#b42318;text-decoration:line-through}'
            . 'table.cmp{width:100%;border-collapse:collapse;background:#fff;border-radius:14px;overflow:hidden;box-shadow:0 2px 10px #0000000d;font-size:14px}table.cmp th,table.cmp td{padding:10px 12px;border-bottom:1px solid #f0f2f5;text-align:start}table.cmp tr.me{background:#fff7e6;font-weight:bold}h2.sec{font-size:17px;margin:26px 0 6px}'
            . '@media(max-width:560px){.pill{grid-template-columns:100px 1fr 34px}.score{flex-direction:column;text-align:center}}'
            . '.plats{display:grid;gap:8px;margin:8px 0}.plat{display:flex;gap:12px;align-items:flex-start;background:#fff;border-radius:14px;padding:12px 16px;box-shadow:0 2px 10px #0000000d}.plat .pi{font-size:22px;line-height:1.4}.plat b{display:block}.plat .pt{display:block;color:#555;font-size:14px}.plat a{font-size:12px;color:#0E4D64}'
            . '.cta{margin:18px 0}.cta .offer{margin:0 0 10px;font-weight:bold;text-align:center}.btn{display:block;box-sizing:border-box;background:#0E4D64;color:#fff;text-decoration:none;padding:15px 22px;border-radius:12px;font-weight:bold;font-size:17px;text-align:center}'
            . '.next{background:#fff;border-radius:14px;padding:14px 18px;margin-top:12px;box-shadow:0 2px 10px #0000000d;font-size:14px}.next ol{margin:6px 0 0;padding-inline-start:22px}.wa{text-align:center;font-size:14px}.wa a{color:#0E4D64}'
            . '.sticky{display:none}@media(max-width:700px){.sticky{display:block;position:fixed;inset-inline:0;bottom:0;padding:10px 14px;background:#fffffff2;box-shadow:0 -2px 12px #0002}.wrap{padding-bottom:84px}}'
            . 'footer{font-size:12px;color:#777;margin-top:26px}footer a{color:#777}</style></head><body><div class="wrap">'
            . '<header><h1>' . $e($T['title'] . ' ' . $l['company']) . '</h1><p>' . $e($T['intro']) . '</p>' . ($meta ? '<div class="meta">' . $e(implode(' · ', $meta)) . '</div>' : '') . '</header>'
            . $topCta
            . $cards
            . $mkCta('') . $wa
            . '<footer>' . $e($T['note']) . ' <a href="' . $e($base . '/p/u/' . $l['token']) . '">' . $e($T['unsub']) . '</a></footer>'
            . '</div>' . $sticky . '</body></html>';
        exit;
    }

    /** أقسام التقرير الاحترافي: الدرجة، المحاور، النواقص، السوشيال، جوجل، المنافسين */
    private function auditSections(array $a, array $l, string $lang, callable $e): string
    {
        $L = [
            'ar' => ['score' => 'الدرجة الرقمية', 'of' => '{s} من 100', 'avg' => 'متوسط شركات {cat} في {city}: {avg}', 'pillars' => 'المحاور', 'gaps' => 'اللي لقيناه بالتفصيل', 'fix' => 'الحل في Tourfecto:', 'social' => 'السوشيال ميديا على موقعكم', 'google' => 'ملفكم على Google Maps', 'g_found' => 'التقييم {rating} من {reviews} تقييم', 'g_missing' => 'مالقيناش ملف لشركتكم على Google Maps بالاسم ده', 'cmp' => 'مقارنة بالمنافسين ({cat} في {city})', 'company' => 'الشركة', 'reviews' => 'التقييمات', 'rating' => 'التقييم', 'you' => 'انتم', 'median' => 'متوسط المدينة'],
            'en' => ['score' => 'Digital score', 'of' => '{s} out of 100', 'avg' => 'Average for {cat} companies in {city}: {avg}', 'pillars' => 'Pillars', 'gaps' => 'What we found, in detail', 'fix' => 'Tourfecto fix:', 'social' => 'Social media on your website', 'google' => 'Your Google Maps profile', 'g_found' => 'Rated {rating} from {reviews} reviews', 'g_missing' => "We couldn't find a Google Maps profile for your company under this name", 'cmp' => 'Compared with competitors ({cat} in {city})', 'company' => 'Company', 'reviews' => 'Reviews', 'rating' => 'Rating', 'you' => 'You', 'median' => 'City median'],
            'tr' => ['score' => 'Dijital puan', 'of' => '100 üzerinden {s}', 'avg' => '{city} içindeki {cat} şirketlerinin ortalaması: {avg}', 'pillars' => 'Alanlar', 'gaps' => 'Bulduklarımız (ayrıntılı)', 'fix' => 'Tourfecto çözümü:', 'social' => 'Web sitenizdeki sosyal medya', 'google' => 'Google Haritalar profiliniz', 'g_found' => '{reviews} yorumdan {rating} puan', 'g_missing' => 'Şirketiniz için bu isimle bir Google Haritalar profili bulamadık', 'cmp' => 'Rakiplerle karşılaştırma ({city} içinde {cat})', 'company' => 'Şirket', 'reviews' => 'Yorum', 'rating' => 'Puan', 'you' => 'Siz', 'median' => 'Şehir ortalaması'],
        ][$lang];
        $color = static fn (int $v) => $v >= 75 ? '#2f9e6a' : ($v >= 50 ? '#e0a100' : '#d1453b');
        $s = (int) $a['score'];
        $fr = static fn ($r) => is_numeric($r) && $r > 0 ? number_format((float) $r, 1) : '—';
        $avg = $a['peer_score'] !== null ? strtr($L['avg'], ['{cat}' => (string) ($a['category_label'] ?? $a['category']), '{city}' => (string) ($l['city'] ?? ''), '{avg}' => (string) $a['peer_score']]) : '';
        $html = '<section class="score"><div class="ring" style="background:conic-gradient(' . $color($s) . ' ' . ($s * 3.6) . 'deg,#eef0f3 0)"><b style="color:' . $color($s) . '">' . $s . '</b></div><div><h2>' . $e($L['score']) . ': ' . $e(strtr($L['of'], ['{s}' => (string) $s])) . '</h2><p>' . $e($avg) . '</p></div></section>';
        $html .= '<section class="pillars"><h2 class="sec" style="margin-top:0">' . $e($L['pillars']) . '</h2>';
        foreach ($a['pillars'] as $p) {
            $v = (int) $p['value'];
            $html .= '<div class="pill"><span>' . $e($p['label']) . '</span><div class="bar"><i style="width:' . $v . '%;background:' . $color($v) . '"></i></div><b style="color:' . $color($v) . '">' . $v . '</b></div>';
        }
        $html .= '</section>';
        $html .= $this->platformCard((array) ($a['scorecard'] ?? []), $lang, $e);
        if ($a['gaps']) {
            $html .= '<h2 class="sec">' . $e($L['gaps']) . '</h2>';
            foreach ($a['gaps'] as $g) {
                $c = $g['sev'] >= 7 ? '#d1453b' : ($g['sev'] >= 5 ? '#e0a100' : '#9aa3af');
                $fix = $g['fix'] ? '<span class="fix">' . $e($L['fix']) . ' <b>' . $e($g['fix'][0]) . '</b> · ' . $e($g['fix'][1]) . '</span>' : '';
                $html .= '<div class="gap" style="border-inline-start-color:' . $c . '"><div class="ic">' . $e($g['icon']) . '</div><div><small>' . $e($g['pillar_label']) . '</small><p>' . $e($g['text']) . '</p>' . $fix . '</div></div>';
            }
        }
        if (!empty($l['website'])) {
            $nets = ['facebook' => 'Facebook', 'instagram' => 'Instagram', 'tiktok' => 'TikTok', 'youtube' => 'YouTube', 'linkedin' => 'LinkedIn', 'x' => 'X'];
            $html .= '<h2 class="sec">' . $e($L['social']) . '</h2><div class="chips">' . implode('', array_map(static fn ($k, $n) => '<span class="chip ' . (in_array($k, $a['social'], true) ? 'on">✓ ' : 'off">') . $n . '</span>', array_keys($nets), $nets)) . '</div>';
        }
        if (!empty($a['google']['checked'])) {
            $html .= '<h2 class="sec">' . $e($L['google']) . '</h2><p>' . (!empty($a['google']['found'])
                ? '⭐ ' . $e(strtr($L['g_found'], ['{rating}' => (string) ($a['google']['rating'] ?? '—'), '{reviews}' => number_format((int) $a['google']['reviews'])]))
                : '⚠️ ' . $e($L['g_missing'])) . '</p>';
        }
        $b = $a['bench'];
        // لو الشركة أعلى من أقوى المنافسين في عدد التقييمات، الجدول بيبان إنها الأحسن وبيناقض باقي التقرير: مانعرضوش
        $topReviews = !empty($b['top']) ? max(array_map(static fn ($t) => (int) ($t['reviews'] ?? 0), (array) $b['top'])) : 0;
        if (!empty($b['top']) && (int) ($l['reviews'] ?? 0) < $topReviews) {
            $rows = '';
            foreach ($b['top'] as $t) {
                $rows .= '<tr><td>' . $e($t['company']) . '</td><td>' . number_format((int) $t['reviews']) . '</td><td>' . $e($fr($t['rating'] ?? null)) . '</td></tr>';
            }
            $rows .= '<tr class="me"><td>' . $e($L['you']) . ' (' . $e($l['company']) . ')</td><td>' . number_format((int) $l['reviews']) . '</td><td>' . $e($fr($l['rating'] ?? null)) . '</td></tr>';
            $rows .= '<tr><td>' . $e($L['median']) . '</td><td>' . number_format((int) $b['median_reviews']) . '</td><td>' . $e($fr($b['avg_rating'] ?? null)) . '</td></tr>';
            $html .= '<h2 class="sec">' . $e(strtr($L['cmp'], ['{cat}' => (string) ($b['category'] ?? ''), '{city}' => (string) ($l['city'] ?? '')])) . '</h2><table class="cmp"><tr><th>' . $e($L['company']) . '</th><th>' . $e($L['reviews']) . '</th><th>' . $e($L['rating']) . '</th></tr>' . $rows . '</table>';
        }
        return $html;
    }

    /** حضورهم على المنصات: جوجل ماب، TripAdvisor، فيسبوك، إنستجرام، الموقع. السطر اللي مش معروف بيتشال (مانخمّنش) */
    private function platformCard(array $sc, string $lang, callable $e): string
    {
        if (!$sc) {
            return '';
        }
        $T = [
            'ar' => ['title' => 'حضوركم على المنصات', 'reviews' => 'تقييم', 'g_missing' => 'مالقيناش ملف للشركة على Google Maps بالاسم ده', 'hours' => 'مواعيد العمل مش مكتوبة', 'linked' => 'مربوط بموقعكم', 'not_linked' => 'مش مربوط بموقعكم', 'ph' => 'الرابط على موقعكم مش بيودّي لصفحتكم', 'ok' => 'شغّال', 'http' => 'من غير HTTPS', 'mobile' => 'مش متوافق مع الموبايل', 'down' => 'مش بيفتح', 'none' => 'مفيش موقع', 'web' => 'الموقع', 'score' => 'الدرجة'],
            'en' => ['title' => 'Your presence on the platforms', 'reviews' => 'reviews', 'g_missing' => "We couldn't find a Google Maps profile for the company under this name", 'hours' => 'opening hours are missing', 'linked' => 'linked from your website', 'not_linked' => 'not linked from your website', 'ph' => 'the link on your website does not lead to your own page', 'ok' => 'online', 'http' => 'no HTTPS', 'mobile' => 'not mobile-friendly', 'down' => 'not loading', 'none' => 'no website', 'web' => 'Website', 'score' => 'Score'],
            'tr' => ['title' => 'Platformlardaki varlığınız', 'reviews' => 'yorum', 'g_missing' => 'Şirket için bu isimle bir Google Haritalar profili bulamadık', 'hours' => 'çalışma saatleri eksik', 'linked' => 'web sitenizde bağlı', 'not_linked' => 'web sitenizde bağlı değil', 'ph' => 'web sitenizdeki bağlantı sayfanıza gitmiyor', 'ok' => 'açık', 'http' => 'HTTPS yok', 'mobile' => 'mobil uyumlu değil', 'down' => 'açılmıyor', 'none' => 'web siteniz yok', 'web' => 'Web sitesi', 'score' => 'Puan'],
        ][$lang] ?? [];
        if (!$T) {
            return '';
        }
        $stars = static fn ($r, $n) => '⭐ ' . number_format((float) $r, 1) . ' · ' . number_format((int) $n) . ' ' . '%s';
        $rows = [];
        $g = (array) ($sc['google'] ?? []);
        if (($g['status'] ?? '') === 'found' && ($g['rating'] ?? null) !== null) {
            $t = sprintf($stars($g['rating'], $g['reviews'] ?? 0), $T['reviews']) . (($g['hours'] ?? null) === false ? ' · ' . $T['hours'] : '');
            $rows[] = ['🗺️', 'Google Maps', $t];
        } elseif (($g['status'] ?? '') === 'missing') {
            $rows[] = ['🗺️', 'Google Maps', $T['g_missing']];
        }
        $a = (array) ($sc['tripadvisor'] ?? []);
        if (($a['status'] ?? '') === 'found' && ($a['rating'] ?? null) !== null) {
            $rows[] = ['✈️', 'Tripadvisor', sprintf($stars($a['rating'], $a['reviews'] ?? 0), $T['reviews']) . (!empty($a['ranking']) ? ' · ' . $a['ranking'] : '') . (!empty($a['award']) ? ' 🏆' : '')];
        } elseif (($a['status'] ?? '') === 'linked') {
            $u = (string) ($a['url'] ?? '');
            $rows[] = ['✈️', 'Tripadvisor', '✅ ' . $T['linked'], preg_match('#^https://www\.tripadvisor\.com/#', $u) ? $u : ''];
        }
        foreach ([['facebook', '📘', 'Facebook'], ['instagram', '📸', 'Instagram']] as [$k, $icon, $name]) {
            $s = (string) ($sc[$k]['status'] ?? 'unknown');
            if ($s === 'unknown') {
                continue;
            }
            $url = (string) ($sc[$k]['url'] ?? '');
            $ok = $s === 'linked';
            $rows[] = [$icon, $name, $s === 'placeholder' ? '⚠️ ' . $T['ph'] : (($ok ? '✅ ' : '❌ ') . ($ok ? $T['linked'] : $T['not_linked'])), $ok && preg_match('#^https://www\.(facebook|instagram)\.com/#', $url) ? $url : ''];
        }
        $w = (array) ($sc['website'] ?? []);
        $ws = (string) ($w['status'] ?? 'unknown');
        if ($ws === 'ok') {
            $notes = array_filter([($w['https'] ?? true) === false ? $T['http'] : null, ($w['mobile'] ?? true) === false ? $T['mobile'] : null]);
            $rows[] = ['🌐', $T['web'], $T['ok'] . ($w['score'] !== null ? ' · ' . $T['score'] . ' ' . (int) $w['score'] . '/100' : '') . ($notes ? ' (' . implode('، ', $notes) . ')' : '')];
        } elseif ($ws === 'down' || $ws === 'none') {
            $rows[] = ['🌐', $T['web'], $T[$ws]];
        }
        if (!$rows) {
            return '';
        }
        $html = '<h2 class="sec">' . $e($T['title']) . '</h2><div class="plats">';
        foreach ($rows as $r) {
            $html .= '<div class="plat"><span class="pi">' . $r[0] . '</span><div><b>' . $e($r[1]) . '</b><span class="pt">' . $e($r[2]) . '</span>'
                . (!empty($r[3]) ? '<a href="' . $e($r[3]) . '" target="_blank" rel="noopener noreferrer nofollow">' . $e(preg_replace('#^https://www\.#', '', rtrim($r[3], '/'))) . '</a>' : '') . '</div></div>';
        }
        return $html . '</div>';
    }

    /** GET /p/o/{token}/{step} - فتح الرسالة (لو التتبع مفعّل) */
    public function open(array $params = []): array
    {
        try {
            [$token, $real] = $this->token($params);
            $this->service()->track($token, max(1, min(3, (int) ($params['step'] ?? 1))), 'open', $real);
        } catch (Throwable $e) {
        error_log('[PlatformOutreachController] ignored error: ' . $e->getMessage());
        }
        header('Content-Type: image/gif');
        header('Cache-Control: no-store');
        echo base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7');
        exit;
    }
}
