<?php

/**
 * Tourfecto - استيراد جهات الاتصال من CSV بخطوات: قراءة آمنة -> مطابقة الأعمدة -> معاينة -> استيراد.
 * - حد حجم وعدد صفوف.
 * - UTF-8 BOM وWindows-1256 العربي، وفاصل , ; tab يتعرف تلقائيًا.
 * - أي خلية بتبدأ بـ = + - @ (أو tab/CR) بتتعمّل Neutralise بعلامة ' عشان Excel ما ينفذهاش كمعادلة
 *   لو اتصدّرت تاني (التليفون الدولي بيتطبّع قبل كده فبيفضل رقم سليم).
 * - تكرار بالإيميل/التليفون بعد التطبيع، داخل الملف وضد جهات الحساب الحالية.
 * لا يكتب في القاعدة إلا commit().
 */
class CrmCsvImportService
{
    public const MAX_BYTES = 2097152;   // 2MB
    public const MAX_ROWS = 2000;
    public const FIELDS = ['name', 'email', 'phone', 'country', 'language', 'notes'];

    private const HEADER_ALIASES = [
        'name' => ['name', 'full name', 'fullname', 'customer', 'الاسم', 'اسم', 'اسم العميل', 'العميل'],
        'email' => ['email', 'e-mail', 'mail', 'البريد', 'الايميل', 'الإيميل', 'البريد الالكتروني', 'البريد الإلكتروني'],
        'phone' => ['phone', 'mobile', 'tel', 'whatsapp', 'telephone', 'الموبايل', 'الهاتف', 'التليفون', 'رقم الهاتف', 'رقم الموبايل', 'واتساب', 'رقم الواتساب'],
        'country' => ['country', 'الدولة', 'البلد'],
        'language' => ['language', 'lang', 'اللغة'],
        'notes' => ['notes', 'note', 'ملاحظات', 'ملاحظة'],
    ];

    /** @return array{headers:array,rows:array,suggested_mapping:array,delimiter:string} */
    public function parse(string $content): array
    {
        if (strlen($content) > self::MAX_BYTES) {
            throw new InvalidArgumentException('الملف أكبر من الحد المسموح (2MB)');
        }
        if (strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
            $content = substr($content, 3);
        }
        if (strncmp($content, "\xFF\xFE", 2) === 0 || strncmp($content, "\xFE\xFF", 2) === 0) {
            $content = mb_convert_encoding($content, 'UTF-8', 'UTF-16');
        } elseif (!mb_check_encoding($content, 'UTF-8')) {
            $content = mb_convert_encoding($content, 'UTF-8', 'Windows-1256');
        }
        $content = str_replace("\0", '', $content);
        if (trim($content) === '') {
            throw new InvalidArgumentException('الملف فاضي');
        }

        $delimiter = $this->detectDelimiter($content);
        $h = fopen('php://temp', 'r+');
        fwrite($h, $content);
        rewind($h);
        $all = [];
        while (($r = fgetcsv($h, 0, $delimiter, '"', '')) !== false) {
            if ($r === [null] || (count($r) === 1 && trim((string) $r[0]) === '')) {
                continue;
            }
            $all[] = array_map(fn ($v) => trim((string) $v), $r);
            if (count($all) > self::MAX_ROWS + 1) {
                fclose($h);
                throw new InvalidArgumentException('عدد الصفوف أكبر من الحد المسموح (' . self::MAX_ROWS . ')');
            }
        }
        fclose($h);
        if (count($all) < 2) {
            throw new InvalidArgumentException('الملف لازم يحتوي صف عناوين وصف بيانات على الأقل');
        }
        $headers = array_shift($all);
        return [
            'headers' => $headers,
            'rows' => $all,
            'suggested_mapping' => $this->suggestMapping($headers),
            'delimiter' => $delimiter,
        ];
    }

    /** @return array<string,int> field => column index */
    public function suggestMapping(array $headers): array
    {
        $map = [];
        foreach ($headers as $i => $head) {
            $key = $this->normHeader((string) $head);
            foreach (self::HEADER_ALIASES as $field => $aliases) {
                if (isset($map[$field])) {
                    continue;
                }
                foreach ($aliases as $a) {
                    if ($key === $this->normHeader($a)) {
                        $map[$field] = $i;
                        continue 3;
                    }
                }
            }
        }
        return $map;
    }

    /**
     * @param array<string,mixed> $mapping field => column index
     * @return array{total:int,valid:int,invalid:int,duplicates:int,rows:array,preview:array}
     */
    public function analyze(int $userId, array $parsed, array $mapping): array
    {
        $mapping = $this->cleanMapping($mapping, count($parsed['headers']));
        if (!isset($mapping['name'])) {
            throw new InvalidArgumentException('لازم تحدد عمود الاسم');
        }
        $existing = $this->existingKeys($userId);
        $seenEmail = [];
        $seenPhone = [];
        $out = [];
        foreach ($parsed['rows'] as $i => $raw) {
            $row = [];
            foreach ($mapping as $field => $idx) {
                $row[$field] = self::neutralize((string) ($raw[$idx] ?? ''));
            }
            $errors = [];
            if (($row['name'] ?? '') === '') {
                $errors[] = 'الاسم مطلوب';
            } elseif (mb_strlen($row['name']) > 190) {
                $errors[] = 'الاسم أطول من 190 حرف';
            }
            $email = self::normalizeEmail($row['email'] ?? '');
            if (($row['email'] ?? '') !== '' && $email === null) {
                $errors[] = 'بريد إلكتروني غير صالح';
            }
            $phone = self::normalizePhone($row['phone'] ?? '');
            if (($row['phone'] ?? '') !== '' && $phone === null) {
                $errors[] = 'رقم هاتف غير صالح';
            }
            if (($row['email'] ?? '') === '' && ($row['phone'] ?? '') === '' && !$errors) {
                $errors[] = 'لازم إيميل أو تليفون على الأقل';
            }
            $dup = null;
            if (!$errors) {
                if ($email !== null && isset($existing['email'][$email])) {
                    $dup = ['type' => 'existing', 'by' => 'email', 'contact_id' => $existing['email'][$email]];
                } elseif ($phone !== null && isset($existing['phone'][$phone])) {
                    $dup = ['type' => 'existing', 'by' => 'phone', 'contact_id' => $existing['phone'][$phone]];
                } elseif ($email !== null && isset($seenEmail[$email])) {
                    $dup = ['type' => 'in_file', 'by' => 'email', 'row' => $seenEmail[$email]];
                } elseif ($phone !== null && isset($seenPhone[$phone])) {
                    $dup = ['type' => 'in_file', 'by' => 'phone', 'row' => $seenPhone[$phone]];
                }
                $rowNo = $i + 2;
                if ($email !== null) {
                    $seenEmail[$email] = $seenEmail[$email] ?? $rowNo;
                }
                if ($phone !== null) {
                    $seenPhone[$phone] = $seenPhone[$phone] ?? $rowNo;
                }
            }
            $row['email'] = $email ?? '';
            $row['phone'] = $phone ?? '';
            $out[] = [
                'row_number' => $i + 2,
                'data' => $row,
                'valid' => !$errors,
                'errors' => $errors,
                'duplicate' => $dup,
            ];
        }
        $valid = count(array_filter($out, fn ($r) => $r['valid']));
        return [
            'total' => count($out),
            'valid' => $valid,
            'invalid' => count($out) - $valid,
            'duplicates' => count(array_filter($out, fn ($r) => $r['duplicate'] !== null)),
            'rows' => $out,
            'preview' => array_slice($out, 0, 10),
        ];
    }

    /** @return array{imported:int,skipped_duplicates:int,errors:array} */
    public function commit(int $userId, array $analysis, bool $skipDuplicates = true): array
    {
        $svc = new CrmContactService();
        $imported = 0;
        $dups = 0;
        $errors = [];
        foreach ($analysis['rows'] as $r) {
            if (!$r['valid']) {
                $errors[] = ['row_number' => $r['row_number'], 'errors' => $r['errors']];
                continue;
            }
            if ($r['duplicate'] !== null && $skipDuplicates) {
                $dups++;
                continue;
            }
            try {
                $d = $r['data'];
                $d['email'] = $d['email'] !== '' ? $d['email'] : null;
                $d['phone'] = $d['phone'] !== '' ? $d['phone'] : null;
                $d['source'] = 'import';
                $svc->create($userId, $d);
                $imported++;
            } catch (Throwable $e) {
                $errors[] = ['row_number' => $r['row_number'], 'errors' => ['فشل الحفظ']];
            }
        }
        ActivityLog::record('crm', 'contacts.csv_imported', [
            'user_id' => $userId, 'meta' => ['imported' => $imported, 'duplicates' => $dups, 'errors' => count($errors)],
        ]);
        return ['imported' => $imported, 'skipped_duplicates' => $dups, 'errors' => $errors];
    }

    /** CSV بتقرير الصفوف الغلطانة/المكررة (الخلايا معقمة من المعادلات) */
    public function errorReportCsv(array $analysis): string
    {
        $h = fopen('php://temp', 'r+');
        fwrite($h, "\xEF\xBB\xBF");
        fputcsv($h, ['row', 'name', 'email', 'phone', 'problem'], ',', '"', '');
        foreach ($analysis['rows'] as $r) {
            if ($r['valid'] && $r['duplicate'] === null) {
                continue;
            }
            $why = $r['errors'] ?: ['مكرر (' . ($r['duplicate']['by'] ?? '') . ')'];
            fputcsv($h, [
                $r['row_number'],
                self::neutralize((string) ($r['data']['name'] ?? '')),
                self::neutralize((string) ($r['data']['email'] ?? '')),
                self::neutralize((string) ($r['data']['phone'] ?? '')),
                implode(' | ', $why),
            ], ',', '"', '');
        }
        rewind($h);
        $csv = stream_get_contents($h);
        fclose($h);
        return $csv;
    }

    /** يمنع تنفيذ الخلية كمعادلة: أي قيمة تبدأ بـ = + - @ tab CR تتسبق بـ ' (إلا رقم تليفون/رقم صريح) */
    public static function neutralize(string $v): string
    {
        $v = trim(str_replace("\0", '', $v));
        if ($v !== '' && strpbrk($v[0], "=+-@\t\r") !== false) {
            if (!preg_match('/^[+-]?[0-9][0-9\s().-]{5,}$/', $v)) {
                return "'" . $v;
            }
        }
        return $v;
    }

    public static function normalizeEmail(string $v): ?string
    {
        $v = mb_strtolower(trim($v));
        return $v !== '' && filter_var($v, FILTER_VALIDATE_EMAIL) ? $v : null;
    }

    /** أرقام عربية/هندية -> لاتينية، يشيل المسافات والرموز، 00 -> +، يحتفظ بـ + في الأول */
    public static function normalizePhone(string $v): ?string
    {
        $v = strtr(trim($v), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
        ]);
        if ($v === '') {
            return null;
        }
        $plus = $v[0] === '+';
        $digits = preg_replace('/\D+/', '', $v);
        if (strncmp($digits, '00', 2) === 0) {
            $digits = substr($digits, 2);
            $plus = true;
        }
        if (strlen($digits) < 7 || strlen($digits) > 15) {
            return null;
        }
        return ($plus ? '+' : '') . $digits;
    }

    private function cleanMapping(array $mapping, int $cols): array
    {
        $out = [];
        foreach ($mapping as $field => $idx) {
            if (in_array($field, self::FIELDS, true) && $idx !== '' && $idx !== null && is_numeric($idx)
                && (int) $idx >= 0 && (int) $idx < $cols) {
                $out[$field] = (int) $idx;
            }
        }
        return $out;
    }

    private function existingKeys(int $userId): array
    {
        $emails = [];
        $phones = [];
        $rows = Database::getInstance()->query('SELECT id, email, phone FROM crm_contacts WHERE user_id = ?', [$userId]);
        foreach ($rows as $c) {
            if (($e = self::normalizeEmail((string) $c['email'])) !== null) {
                $emails[$e] = $emails[$e] ?? (int) $c['id'];
            }
            if (($p = self::normalizePhone((string) $c['phone'])) !== null) {
                $phones[$p] = $phones[$p] ?? (int) $c['id'];
            }
        }
        return ['email' => $emails, 'phone' => $phones];
    }

    private function normHeader(string $h): string
    {
        $h = mb_strtolower(trim($h));
        $h = strtr($h, ['أ' => 'ا', 'إ' => 'ا', 'آ' => 'ا', 'ة' => 'ه', 'ى' => 'ي']);
        return preg_replace('/[\s_\-]+/u', ' ', $h);
    }

    private function detectDelimiter(string $content): string
    {
        $first = strtok($content, "\n") ?: '';
        $best = ',';
        $max = 0;
        foreach ([',', ';', "\t"] as $d) {
            $n = substr_count($first, $d);
            if ($n > $max) {
                $max = $n;
                $best = $d;
            }
        }
        return $best;
    }
}
