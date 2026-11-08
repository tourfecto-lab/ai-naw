<?php

use PHPUnit\Framework\TestCase;

/**
 * TrialFollowUpService (قائمة تجارب العملاء للأدمن) بتنادي TrialPlanService::adminProgress() وبتعرض
 * done/total/next/value في admin-insights.js. الدالة كانت ناقصة والاستثناء بيتبلع، فالعمود كان فاضي دايمًا.
 */
final class TrialPlanAdminProgressTest extends TestCase
{
    public function testAdminProgressReturnsTheShapeTheAdminUiExpects(): void
    {
        $service = new TrialPlanService();
        $p = $service->adminProgress(999777, date('Y-m-d H:i:s', strtotime('+2 days')));

        $this->assertSame(['done', 'total', 'next', 'value', 'day', 'days'], array_keys($p));
        $this->assertGreaterThan(0, $p['total'], 'خطة التجربة فيها مهام');
        $this->assertSame(0, $p['done'], 'مستخدم من غير أي نشاط = ولا مهمة اتعملت');
        $this->assertNotSame('', $p['next'], 'المهمة الجاية لازم تتحدد لما مفيش حاجة اتعملت');
        $this->assertIsArray($p['value']);
        $this->assertGreaterThanOrEqual(1, $p['day']);
    }

    public function testPlanIncludesLiveContentTaskAndMarksItDone(): void
    {
        $service = new TrialPlanService();
        $uid = 999778;
        $db = Database::getInstance();
        $db->query('DELETE FROM ai_articles WHERE user_id = ?', [$uid]);
        $ends = date('Y-m-d H:i:s', strtotime('+2 days'));
        $before = $service->adminProgress($uid, $ends);
        try {
            $db->query("INSERT INTO ai_articles (user_id, topic) VALUES (?, 'trial-article-test')", [$uid]);
            $after = $service->adminProgress($uid, $ends);
        } finally {
            $db->query('DELETE FROM ai_articles WHERE user_id = ?', [$uid]);
        }
        $this->assertSame($before['done'] + 1, $after['done'], 'توليد مقال بيعلّم مهمة المحتوى «خلصت»');
        $this->assertContains(1, array_map(fn ($v) => $v[0], $after['value']), 'المقال بيظهر في «اللي المنصة عملته لك»');
    }
}
