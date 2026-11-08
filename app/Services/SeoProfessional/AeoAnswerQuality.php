<?php

/** Evidence-based on-page answer checks, separate from schema presence or search outcomes. */
final class AeoAnswerQuality
{
    public static function text(string $s): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    }
    public static function inspect(array $page): array
    {
        $text = self::text((string)($page['text'] ?? ''));
        $partial = (int)($page['body_text_length'] ?? 0) > mb_strlen((string)($page['text'] ?? '')) + 30;
        $nodes = [];
        $walk = function ($v) use (&$walk, &$nodes) {
            if (!is_array($v)) {
                return;
            }if (in_array('FAQPage', (array)($v['@type'] ?? []), true)) {
                foreach ($v['mainEntity'] ?? [] as $q) {
                    if (is_array($q)) {
                        $nodes[] = $q;
                    }
                }
            }foreach ($v['@graph'] ?? [] as $n) {
                $walk($n);
            }if (array_is_list($v)) {
                foreach ($v as $n) {
                    $walk($n);
                }
            }
        };
        foreach ($page['schema'] ?? [] as $schema) {
            $walk($schema);
        }
        $checks = [];
        $complete = 0;
        foreach (array_slice($nodes, 0, 50) as $node) {
            $q = trim(strip_tags((string)($node['name'] ?? '')));
            $answer = $node['acceptedAnswer']['text'] ?? '';
            $a = is_string($answer) ? trim(strip_tags($answer)) : '';
            $qn = self::text($q);
            $an = self::text($a);
            $visible = $text !== '' && $qn !== '' && $an !== '' && str_contains($text, $qn) && str_contains($text, $an);
            $reasons = [];
            if (mb_strlen($q) < 8) {
                $reasons[] = 'question_too_short';
            }if (mb_strlen($a) < 15) {
                $reasons[] = 'answer_too_short';
            }if (mb_strlen($a) > 2000) {
                $reasons[] = 'review_answer_length';
            }if (!$visible) {
                $reasons[] = $partial ? 'not_observed_in_excerpt' : 'answer_not_visible';
            }if (preg_match('/lorem ipsum|your company|اسم الشركة|\[.*?\]/iu', $a)) {
                $reasons[] = 'placeholder_review';
            }if ($visible && !$reasons) {
                $complete++;
            }
            $checks[] = ['question' => $q,'answer' => $a,'visible' => $visible,'state' => $reasons ? 'needs_review' : 'observed_on_page','findings' => $reasons,'source_url' => $page['url'] ?? ''];
        }
        return ['language' => $page['lang'] ?? '','basis' => 'visible_text_and_FAQ_schema','schema_presence' => count($nodes) > 0,'reviewed_pairs' => count($checks),'on_page_complete_pairs' => $complete,'partial_text' => $partial,'answers' => $checks,'state' => !$nodes ? 'no_FAQ_observed' : ($complete === count($checks) ? 'on_page_answers_observed' : 'needs_review'),'search_performance' => 'not_measured','note' => 'Matching visible text is not a factual truth, intent or ranking guarantee. Review source facts and whether each answer satisfies the actual traveller question. Excerpt absence is not proof of absence from the full page.'];
    }
}
