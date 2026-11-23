<?php

/** مدير المحتوى: مسودات المدونة، فجوات النشر، ومنشورات السوشيال الفاشلة (قراءة فقط: مفيش أي ربط أو نشر من المكتب). */
class OfficeContentManager extends OfficeEmployee
{
    public function generate(): array
    {
        $out = [];
        $drafts = OfficeStore::rows(
            "SELECT id, title, lang, updated_at FROM blog_posts WHERE status = 'draft' AND updated_at < DATE_SUB(NOW(), INTERVAL 3 DAY) ORDER BY updated_at ASC LIMIT 10"
        );
        foreach ($drafts as $d) {
            $out[] = [
                'key' => 'draft:' . (int) $d['id'],
                'title' => 'مسودة مقال محتاجة مراجعة: ' . mb_substr((string) $d['title'], 0, 80),
                'why' => 'المقال واقف كمسودة من ' . (string) $d['updated_at'] . '. راجعه وانشره أو احذفه عشان المدونة تفضل نشطة.',
                'evidence' => ['العنوان' => (string) $d['title'], 'اللغة' => (string) $d['lang'], 'آخر تعديل' => (string) $d['updated_at']],
                'action' => null,
                'link' => '/admin/blog',
                'priority' => 3,
                'due_hours' => 72,
            ];
        }

        if (OfficeStore::tableExists('blog_posts')) {
            $recent = (int) OfficeStore::value("SELECT COUNT(*) FROM blog_posts WHERE status = 'published' AND published_at >= DATE_SUB(NOW(), INTERVAL 14 DAY)");
            $ever = (int) OfficeStore::value("SELECT COUNT(*) FROM blog_posts WHERE status = 'published'");
            if ($recent === 0) {
                $out[] = [
                    'key' => 'blog-gap:' . $this->bucket('week'),
                    'title' => $ever > 0 ? 'مفيش أي مقال اتنشر في المدونة من أسبوعين' : 'المدونة لسه من غير ولا مقال منشور',
                    'why' => 'النشر المنتظم أساس ظهور المنصة في جوجل وإجابات الـ AI. جهّز موضوع واحد على الأقل هذا الأسبوع.',
                    'evidence' => ['منشور آخر 14 يوم' => 0, 'إجمالي المنشور' => $ever],
                    'action' => null,
                    'link' => '/admin/blog',
                    'priority' => 2,
                    'due_hours' => 72,
                ];
            }
        }

        $failed = (int) OfficeStore::value("SELECT COUNT(*) FROM social_posts WHERE status = 'failed' AND updated_at >= DATE_SUB(NOW(), INTERVAL 3 DAY)");
        if ($failed > 0) {
            $out[] = [
                'key' => 'social-failed:' . $this->bucket('day'),
                'title' => $failed . ' منشور سوشيال فشل نشره آخر 3 أيام',
                'why' => 'ده فشل في نشر عملاء المنصة. المكتب بيقرا العدد بس ومابيلمسش شاشات الربط والنشر؛ شوف سجل الأخطاء لو العدد بيزيد.',
                'evidence' => ['منشورات فاشلة' => $failed],
                'action' => null,
                'link' => '/admin/errors',
                'priority' => $failed >= 10 ? 1 : 3,
                'due_hours' => 48,
            ];
        }
        return $out;
    }
}
