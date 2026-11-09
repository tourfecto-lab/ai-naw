<?php

/**
 * Tourfecto - تطبيق تحديثات قاعدة البيانات بحماية
 *
 *  1) بياخد نسخة احتياطية جديدة (DatabaseBackupService) قبل أي تحديث.
 *  2) لو النسخة فشلت: بيرفض التطبيق برسالة واضحة. المالك (Super Admin) بس يقدر يتخطّى بتأكيد صريح (override).
 *  3) بيسجّل كل محاولة (اتطبقت / اترفضت) في سجل نشاط الأدمن مع اسم ملف النسخة.
 *  ملفات RUN_AFTER_REVIEW_* مابتتطبقش أبدًا من هنا (SchemaUpdater::isHeld).
 */
class SchemaApplyGuard
{
    /**
     * @param array $actor المستخدم المنفّذ
     * @param bool $override تخطّي فشل النسخة الاحتياطية (بعد تأكيد صريح من المالك)
     * @param callable|null $backup function(): array — بيرجّع نفس شكل DatabaseBackupService::run (ok,file,error). للاختبار.
     * @param callable|null $apply function(): array — بيرجّع تقرير SchemaUpdater::apply. للاختبار.
     * @return array{ok:bool,backup:array,report?:array,error?:string,backup_failed?:bool,code?:int}
     */
    public static function run(array $actor, bool $override = false, ?callable $backup = null, ?callable $apply = null): array
    {
        @set_time_limit(600);
        try {
            $b = $backup ? $backup() : self::runBackup();
        } catch (\Throwable $e) {
            $b = ['ok' => false, 'error' => 'استثناء أثناء النسخ الاحتياطي'];
        }
        $b = is_array($b) ? $b : ['ok' => false, 'error' => 'نتيجة نسخ غير مفهومة'];
        $backupInfo = ['ok' => !empty($b['ok']), 'file' => $b['file'] ?? null, 'size' => $b['size'] ?? null, 'error' => $b['error'] ?? null];

        $canOverride = ($actor['role'] ?? '') === 'super_admin';
        if (!$backupInfo['ok']) {
            if (!$override) {
                AdminActivityLog::record($actor, 'migrations.blocked', 'database', null, [], [], ['reason' => 'backup_failed', 'backup_error' => $backupInfo['error']]);
                return [
                    'ok' => false, 'backup' => $backupInfo, 'backup_failed' => true, 'code' => 409,
                    'error' => 'النسخة الاحتياطية فشلت (' . ($backupInfo['error'] ?: 'سبب غير معروف') . ') فمش هنطبّق التحديثات عشان ما نخاطرش بالبيانات. صلّح النسخ الاحتياطي الأول، أو لو متأكد وعندك نسخة تانية أكّد التطبيق بدون نسخة.',
                ];
            }
            if (!$canOverride) {
                AdminActivityLog::record($actor, 'migrations.blocked', 'database', null, [], [], ['reason' => 'override_not_allowed', 'backup_error' => $backupInfo['error']]);
                return ['ok' => false, 'backup' => $backupInfo, 'backup_failed' => true, 'code' => 403, 'error' => 'تخطّي النسخة الاحتياطية متاح للمالك (Super Admin) فقط'];
            }
        }

        try {
            $report = $apply ? $apply() : (new SchemaUpdater())->apply();
        } catch (\Throwable $e) {
            AdminActivityLog::record($actor, 'migrations.applied', 'database', null, [], [], ['failed' => true, 'backup_file' => $backupInfo['file'], 'override' => $override]);
            throw $e;
        }
        AdminActivityLog::record($actor, 'migrations.applied', 'database', null, [], [], [
            'files' => array_map(static fn ($f) => $f['file'] ?? '', $report['files'] ?? []),
            'errors' => (int) ($report['errors'] ?? 0),
            'backup_file' => $backupInfo['file'],
            'backup_ok' => $backupInfo['ok'],
            'override_without_backup' => !$backupInfo['ok'] && $override,
        ]);
        return ['ok' => true, 'backup' => $backupInfo, 'report' => $report];
    }

    /** نسخة جديدة بنفس إعدادات cron/backup_database.php */
    public static function runBackup(): array
    {
        $val = static function (string $k, string $d = ''): string {
            $v = getenv($k);
            return $v !== false ? (string) $v : (defined($k) ? (string) constant($k) : $d);
        };
        $cfg = ['host' => $val('DB_HOST', '127.0.0.1'), 'port' => $val('DB_PORT', '3306'), 'name' => $val('DB_NAME'), 'user' => $val('DB_USER'), 'pass' => $val('DB_PASS', $val('DB_PASSWORD'))];
        $root = defined('ROOT_PATH') ? ROOT_PATH : dirname(__DIR__, 3);
        return (new DatabaseBackupService($root))->run($cfg, max(1, (int) $val('BACKUP_KEEP_DAYS', '7')));
    }
}
