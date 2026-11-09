-- العقل الاستراتيجي: ربط الرحلات بالمواقع (للحسابات اللي فيها أكتر من موقع).
-- crm_products.website_id بيشاور على generated_websites (منشئ المواقع) مش websites، فمفيش ربط موثوق بينهم.
-- الجدول ده بيخلّي صاحب الحساب يحدد الرحلة بتاعة أنهي موقع. رحلة من غير ربط بتتحسب لكل المواقع.
-- BrainSchema::ensureTripSites بيعمل نفس الجدول وقت التشغيل لو الملف ده ما اتطبقش على السيرفر.
-- إضافة بس (جدول جديد): مفيش تعديل على جداول موجودة.
CREATE TABLE IF NOT EXISTS brain_trip_sites (
 user_id BIGINT UNSIGNED NOT NULL,
 product_id BIGINT UNSIGNED NOT NULL,
 website_id BIGINT UNSIGNED NOT NULL,
 created_at DATETIME NOT NULL,
 PRIMARY KEY (user_id, product_id, website_id),
 KEY ix_brain_trip_site (user_id, website_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
