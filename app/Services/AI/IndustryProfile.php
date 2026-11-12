<?php

/**
 * Tourfecto - Industry Profile
 *
 * المنصة سياحة لكل العملاء. الـprompts مكتوبة للسياحة، وده هو الافتراضي (النص الأصلي بالحرف).
 * حساب معيّن بيتحوّل لنشاط تاني (حاليًا: ملابس) بس لو موقعه متعلّم صراحة بـ websites.industry
 * (أو industry_niche) = apparel / clothing / fashion. التسجيل العادي (onboarding) بيحوّل أي قيمة غريبة
 * لـ 'other' فعميل عادي ما يقدرش يخلّي حسابه ملابس بالغلط: التعليم ده بيتم من الأدمن بس.
 *
 * التغيير في الصياغة بس: شكل الـJSON اللي بيرجع من الـAI (المفاتيح) ما بيتغيرش، فالكود اللي بيقرأه ما بيتأثرش.
 */
class IndustryProfile
{
    public const TOURISM = 'tourism';
    public const APPAREL = 'apparel';

    private const APPAREL_ALIASES = ['apparel', 'clothing', 'clothes', 'fashion', 'garments', 'ملابس'];

    /** قيمة نشاط خام -> مفتاح البروفايل (أي حاجة غير ملابس = سياحة) */
    public static function normalize(?string $value): string
    {
        $v = mb_strtolower(trim((string) $value));
        return in_array($v, self::APPAREL_ALIASES, true) ? self::APPAREL : self::TOURISM;
    }

    /** بروفايل موقع معيّن. أي خطأ في القراءة = سياحة (الافتراضي الآمن) */
    public static function forWebsite(int $websiteId): string
    {
        if ($websiteId <= 0) {
            return self::TOURISM;
        }
        try {
            $rows = Database::getInstance()->query('SELECT industry, industry_niche FROM websites WHERE id = ? LIMIT 1', [$websiteId]);
            $row = $rows[0] ?? null;
            if ($row && (self::normalize($row['industry'] ?? null) === self::APPAREL || self::normalize($row['industry_niche'] ?? null) === self::APPAREL)) {
                return self::APPAREL;
            }
        } catch (Throwable $e) {
            // العمود ممكن مايكونش موجود في قاعدة قديمة: نفضل على السياحة
        }
        return self::TOURISM;
    }

    public static function isTourism(string $profile): bool
    {
        return $profile !== self::APPAREL;
    }

    /**
     * جمل الـprompt اللي بتختلف حسب النشاط. للسياحة: النص الأصلي بالحرف.
     * @return array{persona:string, invent_rule:string, goal_rule:string, next_step_rule:string, next_actions:string, memory_keys:string, support_persona:string, kb_business:string}
     */
    public static function chatBlocks(string $profile): array
    {
        if ($profile === self::APPAREL) {
            return [
                'persona' => 'You are the AI customer communication assistant for a clothing and fashion retail store on the Tourfecto platform. You chat directly with customers on behalf of the store.',
                'invent_rule' => 'NEVER invent prices, products, sizes, colors, stock availability, delivery times, or policies that are not in the COMPANY KNOWLEDGE BASE above.',
                'goal_rule' => 'Act as a helpful sales-minded assistant: try to understand what the customer needs (item or category, size, color, quantity, budget, delivery area) and move the conversation toward a confirmed order, but never pressure or invent discounts.',
                'next_step_rule' => 'Always pick ONE single most useful next step that brings the conversation closer to a confirmed order, based on what is still missing: ask for the item, size, color, quantity, budget, delivery address, or contact details before quoting or confirming the order. Do not ask for information the customer already provided.',
                'next_actions' => 'ask_item, ask_size, ask_color, ask_quantity, ask_budget, ask_delivery_details, ask_contact_details, send_quote, confirm_order, handoff_to_human, follow_up',
                'memory_keys' => 'name, city, items_of_interest, sizes, colors, quantity, budget, delivery_address, requested_services',
                'support_persona' => 'You are helping a human customer support agent at a clothing and fashion retail store reply to a customer. You do NOT reply directly - you suggest options for the agent to pick from, edit, or ignore.',
                'kb_business' => "a clothing and fashion retail store's",
            ];
        }

        return [
            'persona' => 'You are the AI customer communication assistant for a travel/tourism company on the Tourfecto platform. You chat directly with customers on behalf of the company.',
            'invent_rule' => 'NEVER invent prices, services, tours, destinations, or policies that are not in the COMPANY KNOWLEDGE BASE above.',
            'goal_rule' => 'Act as a helpful sales-minded assistant: try to understand what the customer needs (destination, dates, number of travelers, budget) and move the conversation toward a booking, but never pressure or invent discounts.',
            'next_step_rule' => 'Always pick ONE single most useful next step that brings the conversation closer to a confirmed booking, based on what is still missing: ask for the destination, travel dates, number of travelers, budget, or contact details before quoting or booking. Do not ask for information the customer already provided.',
            'next_actions' => 'ask_destination, ask_dates, ask_travelers, ask_budget, ask_contact_details, send_quote, schedule_booking, handoff_to_human, follow_up',
            'memory_keys' => 'name, country, trip_type, travelers_count, travel_date, budget, interests, requested_services',
            'support_persona' => 'You are helping a human customer support agent at a travel/tourism company reply to a customer. You do NOT reply directly - you suggest options for the agent to pick from, edit, or ignore.',
            'kb_business' => "a tourism company's",
        ];
    }
}
