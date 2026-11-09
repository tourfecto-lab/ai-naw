<?php

/**
 * Tourfecto - نصوص مسار فلوس الحجز (مصري عربي + إنجليزي). دوال نقية بدون DB عشان تتختبر بسهولة.
 * النص مجرد نص عادي؛ اللي بيرسله (إيميل) هو اللي بيعمل escape للـ HTML.
 */
class BookingMoneyMessages
{
    /** @return array{subject:string,text:string} */
    public static function customer(string $type, array $c, string $lang): array
    {
        $ar = $lang === 'ar';
        $name = trim((string) ($c['name'] ?? ''));
        $ref = (string) ($c['reference'] ?? '');
        $trip = (string) ($c['trip'] ?? '');
        $date = (string) ($c['date'] ?? '');
        $hello = $ar ? 'أهلاً ' . $name . ' 👋' : 'Hi ' . $name . ' 👋';
        $tripLine = $ar ? 'الرحلة: ' . ($trip !== '' ? $trip : '—') . ' يوم ' . $date : 'Trip: ' . ($trip !== '' ? $trip : '—') . ' on ' . $date;
        $lines = [$hello];
        switch ($type) {
            case 'deposit_received':
                $subject = $ar ? 'استلمنا العربون - حجز ' . $ref : 'Deposit received - booking ' . $ref;
                $lines[] = $ar ? 'استلمنا دفعتك (' . $c['paid_now'] . ') وحجزك ' . $ref . ' محجوز.' : 'We received your payment (' . $c['paid_now'] . ') and your booking ' . $ref . ' is reserved.';
                $lines[] = $tripLine;
                $lines[] = $ar ? 'المتبقي: ' . $c['remaining'] . (!empty($c['due']) ? ' - يُدفع قبل ' . $c['due'] : '') : 'Remaining balance: ' . $c['remaining'] . (!empty($c['due']) ? ' - due by ' . $c['due'] : '');
                break;
            case 'paid_in_full':
                $subject = $ar ? 'الحجز اتدفع بالكامل - ' . $ref : 'Booking paid in full - ' . $ref;
                $lines[] = $ar ? 'استلمنا ' . $c['paid_now'] . ' وحجزك ' . $ref . ' اتدفع بالكامل ✓' : 'We received ' . $c['paid_now'] . ' and your booking ' . $ref . ' is paid in full ✓';
                $lines[] = $tripLine;
                if (!empty($c['ticket_url'])) { $lines[] = ($ar ? 'تذكرتك (QR) من هنا: ' : 'Your ticket (QR): ') . $c['ticket_url']; }
                break;
            case 'balance_reminder':
                $d = (int) ($c['days'] ?? 0);
                $subject = $ar ? 'تذكير بالمبلغ المتبقي - حجز ' . $ref : 'Balance reminder - booking ' . $ref;
                if ($d > 0) { $when = $ar ? 'ميعاد الدفع بعد ' . $d . ' يوم (' . $c['due'] . ')' : 'due in ' . $d . ' day(s) (' . $c['due'] . ')'; }
                elseif ($d === 0) { $when = $ar ? 'ميعاد الدفع النهارده' : 'due today'; }
                else { $when = $ar ? 'ميعاد الدفع عدّى (' . $c['due'] . ')' : 'past due (' . $c['due'] . ')'; }
                $lines[] = $ar ? 'تذكير بالمبلغ المتبقي على حجزك ' . $ref . ': ' . $c['remaining'] . ' - ' . $when : 'A reminder about the remaining balance on booking ' . $ref . ': ' . $c['remaining'] . ' - ' . $when;
                $lines[] = $tripLine;
                $lines[] = !empty($c['pay_url']) ? ($ar ? 'ادفع من هنا: ' : 'Pay here: ') . $c['pay_url'] : ($ar ? 'كلّمنا عشان نبعتلك طريقة الدفع.' : 'Please contact us for payment details.');
                break;
            case 'cancelled':
                $subject = $ar ? 'تم إلغاء الحجز ' . $ref : 'Booking cancelled - ' . $ref;
                $lines[] = $ar ? 'تم إلغاء حجزك ' . $ref . '.' : 'Your booking ' . $ref . ' has been cancelled.';
                if ((int) ($c['refund_minor'] ?? 0) > 0) {
                    $lines[] = $ar ? 'حسب سياسة الإلغاء (' . (int) $c['percent'] . '% من المدفوع ' . $c['paid'] . ') هيتم رد ' . $c['refund'] . '.' : 'Under the cancellation policy (' . (int) $c['percent'] . '% of ' . $c['paid'] . ' paid) you will be refunded ' . $c['refund'] . '.';
                    $lines[] = !empty($c['manual'])
                        ? ($ar ? 'هنرجّع المبلغ يدويًا وهنأكدلك لما يتحول.' : 'The refund will be sent manually; we will confirm once it is made.')
                        : ($ar ? 'الرد بيرجع لنفس وسيلة الدفع الأصلية وقد ياخد عدة أيام عمل.' : 'The refund goes back to your original payment method and may take a few business days.');
                } else {
                    $lines[] = $ar ? 'حسب سياسة الإلغاء مفيش مبلغ مسترد لهذا الميعاد.' : 'Under the cancellation policy no refund applies at this date.';
                }
                break;
            default:
                throw new InvalidArgumentException('unknown message type');
        }
        return ['subject' => $subject, 'text' => implode("\n", $lines)];
    }

    /** رسائل لصاحب الشركة (إشعارات داخل المنصة) */
    public static function operator(string $type, array $c, string $lang = 'ar'): string
    {
        $ar = $lang === 'ar';
        switch ($type) {
            case 'manual_send_title': return $ar ? '✉️ ابعت الرسالة دي للعميل بنفسك' : '✉️ Send this message to the customer yourself';
            case 'manual_send_body':
                return ($ar ? 'الحجز ' : 'Booking ') . $c['reference'] . ' (' . $c['name'] . ') - ' . ($ar ? 'ماقدرناش نبعتها أوتوماتيك (مفيش إيميل/الإرسال فشل). انسخها وابعتها واتساب:' : 'could not be sent automatically. Copy and send it on WhatsApp:') . "\n\n" . $c['text'];
            case 'refund_manual_title': return $ar ? '💸 رد فلوس يدوي مطلوب' : '💸 Manual refund needed';
            case 'refund_manual_body':
                return ($ar ? 'الحجز ' : 'Booking ') . $c['reference'] . ': ' . ($ar ? 'رجّع ' . $c['amount'] . ' للعميل بنفسك (البوابة مش متاحة أو الدفع كان كاش) وبعدين سجّل رقم الإيصال من الحجز.' : 'refund ' . $c['amount'] . ' to the customer yourself (gateway unavailable or paid in cash), then record the receipt on the booking.');
            case 'balance_due_title': return $ar ? '⏰ باقي حجز مستحق' : '⏰ Balance due';
            case 'balance_due_body':
                return ($ar ? 'الحجز ' : 'Booking ') . $c['reference'] . ' (' . $c['name'] . '): ' . ($ar ? 'متبقي ' : 'remaining ') . $c['amount'] . ($ar ? ' - ماقدرناش نبعت التذكير أوتوماتيك. ابعت له:' : ' - the reminder could not be sent automatically. Send:') . "\n\n" . $c['text'];
        }
        throw new InvalidArgumentException('unknown operator message');
    }
}
