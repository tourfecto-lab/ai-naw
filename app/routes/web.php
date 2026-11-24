<?php

/**
 * Tourfecto - Web Routes
 * تعريف مسارات الويب الخاصة بواجهة المستخدم
 * @version 1.0.0
 * @author Tourfecto Team
 * @copyright 2026 Tourfecto
 */

// ============================================
// الصفحة الرئيسية
// ============================================
$router->get('/', 'HomeController', 'index');
$router->get('/sitemap.xml', 'HomeController', 'sitemap');
// Phase 21 (Auto SEO): سكربت الحقن العام - بيتحمّل من متصفح زوار موقع العميل
// فمينفعش يتحط عليه AuthMiddleware. التحقق بيتم عبر embed_token نفسه.
$router->get('/embed.js', 'AutoSeoController', 'embedScript');
$router->get('/r/{token}', 'SeoReportShareController', 'show');
// ويدجت التقييمات على موقع العميل (عام - التحقق بتوكن HMAC لكل موقع)
$router->get('/widget/reviews', 'ReviewWidgetController', 'script');
// فقاعة شات الموقع (عامة - التحقق بتوكن HMAC لكل موقع)
// من غير .js: nginx على السيرفر بيعامل أي مسار .js كملف ثابت ويرجّع 404 (والمتصفح مش بيشغّل سكربت 404)
$router->get('/widget/chat', 'WebChatController', 'script');
// المدونة المستضافة لعملاء Wix وغيره (عامة)
$router->get('/stories/{handle}', 'HostedBlogController', 'index');
$router->get('/stories/{handle}/feed', 'HostedBlogController', 'feed');
$router->get('/stories/{handle}/sitemap', 'HostedBlogController', 'sitemap');
$router->get('/stories/{handle}/{slug}', 'HostedBlogController', 'show');
$router->get('/admin/hosted-blogs', 'HostedBlogController', 'adminPage', ['AuthMiddleware','AdminMiddleware']);
$router->get('/widget/chat.js', 'WebChatController', 'script');
$router->get('/services/{slug}', 'ServicesController', 'show');

// ============================================
// صفحات الموقع العام (MarketingController + PublicLayout)
// ============================================
$router->get('/features', 'MarketingController', 'features');
$router->get('/features/{slug}', 'MarketingController', 'feature');
$router->get('/about', 'MarketingController', 'about');
$router->get('/contact', 'MarketingController', 'contact');
$router->get('/demo', 'MarketingController', 'demo');
$router->post('/contact/send', 'MarketingController', 'send');
$router->get('/refund-policy', 'MarketingController', 'refund');
$router->get('/blog', 'MarketingController', 'blog');
$router->get('/blog/{slug}', 'MarketingController', 'blogPost');

// ============================================
// صفحات المصادقة
// ============================================
$router->get('/login', 'AuthController', 'showLoginForm');
$router->post('/login', 'AuthController', 'login');
$router->get('/login/2fa', 'AuthController', 'showTwoFactorChallenge');
$router->post('/login/2fa/verify', 'AuthController', 'verifyTwoFactor');
$router->get('/profile/international','InternationalSettingsController','page',['AuthMiddleware']);
$router->get('/register', 'AuthController', 'showRegisterForm');
$router->post('/register', 'AuthController', 'register');
$router->get('/workspace/accept-invite', 'WorkspaceController', 'showAcceptInvitePage');
$router->get('/logout', 'AuthController', 'logout');
$router->get('/impersonate/enter', 'AuthController', 'enterImpersonation');
$router->get('/forgot-password', 'AuthController', 'showForgotForm');
$router->post('/forgot-password', 'AuthController', 'forgotPassword');
$router->get('/reset-password/{token}', 'AuthController', 'showResetForm');
$router->post('/reset-password', 'AuthController', 'resetPassword');
$router->get('/verify-email', 'AuthController', 'verifyNotice');
$router->get('/agency/accept', 'AgencyController', 'acceptPage', ['AuthMiddleware']);
$router->get('/bookings', 'BookingController', 'page', ['AuthMiddleware']);
// صفحة دفع العربون/الحجز للعميل (عامة، بالتوكن)
$router->get('/pay/{token}', 'PaymentLinkController', 'page');
// عروض أسعار CRM - صفحة العميل العامة (رابط موقّع)
$router->get('/q/{token}', 'CrmExtrasController', 'publicQuote');
$router->post('/q/{token}', 'CrmExtrasController', 'publicQuote');
$router->post('/pay/{token}/checkout', 'PaymentLinkController', 'checkout');
$router->post('/pay/{token}/paid', 'PaymentLinkController', 'paid');
// رابط طلب التقييم المتتبَّع (عام)
$router->get('/rr/{token}', 'ReviewRequestController', 'trackClick');
$router->get('/review-us/{code}', 'ReviewRequestController', 'reviewUs');
$router->get('/survey/{code}', 'GuestSurveyController', 'show');
$router->post('/survey/{code}', 'GuestSurveyController', 'submit');
$router->get('/reputation/surveys', 'GuestSurveyController', 'page', ['AuthMiddleware']);
$router->get('/reputation/plans', 'ReputationPlansController', 'page', ['AuthMiddleware']);
$router->get('/verify-email/{token}', 'AuthController', 'verifyEmail');

// تسجيل الدخول الاجتماعي (Google/Facebook)
$router->get('/auth/{provider}', 'AuthController', 'socialRedirect');
$router->get('/auth/{provider}/callback', 'AuthController', 'socialCallback');

// ============================================
// Onboarding Wizard (Phase 18) - معالج إعداد الحساب خطوة بخطوة
// ============================================
$router->get('/onboarding', 'OnboardingController', 'showWizard', ['AuthMiddleware']);
// نوع النشاط (أول شاشة بعد التسجيل) + دخول بالرابط السحري + إلغاء إيميلات التفعيل
$router->get('/welcome/business-type', 'ActivationController', 'showBusinessType', ['AuthMiddleware']);
$router->get('/login/magic', 'MagicLinkController', 'showForm');
$router->post('/login/magic', 'MagicLinkController', 'request');
$router->get('/login/magic/{token}', 'MagicLinkController', 'confirm');
$router->post('/login/magic/{token}', 'MagicLinkController', 'consume');
$router->get('/activation/unsubscribe/{token}', 'ActivationController', 'unsubscribe');
$router->post('/activation/unsubscribe/{token}', 'ActivationController', 'unsubscribe');

// ============================================
// لوحة التحكم (Dashboard)
// ============================================
$router->group('/dashboard', function ($router) {
    $router->get('', 'DashboardController', 'index', ['AuthMiddleware']);
    $router->get('/overview', 'DashboardController', 'overview', ['AuthMiddleware']);
    $router->get('/analytics', 'DashboardController', 'analytics', ['AuthMiddleware']);
    $router->get('/activity', 'DashboardController', 'activity', ['AuthMiddleware']);
    $router->get('/executive', 'DashboardController', 'executive', ['AuthMiddleware']);
    $router->get('/growth', 'DashboardController', 'growth', ['AuthMiddleware']);
});

$router->get('/revenue', 'RevenueController', 'index', ['AuthMiddleware']);
$router->get('/business-center', 'BusinessCenterController', 'index', ['AuthMiddleware']);
$router->get('/revenue/intelligence', 'RevenueIntelligenceController', 'index', ['AuthMiddleware']);
$router->get('/website-optimizer', 'WebsiteOptimizerController', 'index', ['AuthMiddleware']);
$router->get('/auto-seo', 'AutoSeoController', 'index', ['AuthMiddleware']);
$router->get('/seo-content', 'SeoContentController', 'index', ['AuthMiddleware']);
$router->get('/content-calendar', 'ContentCalendarController', 'index', ['AuthMiddleware']);
$router->get('/content-plus', 'ContentPlusController', 'index', ['AuthMiddleware']);
$router->get('/competitor-monitoring', 'CompetitorMonitoringController', 'index', ['AuthMiddleware']);

// ============================================
// Competitor Intelligence (موديول موحّد جديد - لا يستبدل competitor-monitoring القديم)
// ============================================
$router->get('/competitor-intelligence', 'CompetitorIntelligenceController', 'index', ['AuthMiddleware']);
$router->get('/competitor-intelligence/reports/{id}/export', 'CompetitorIntelligenceController', 'exportReportPrintable', ['AuthMiddleware']);

// ============================================
// صفحات الذكاء الاصطناعي
// ============================================
$router->get('/ai-visibility','AiVisibilityController','index',['AuthMiddleware']);
$router->get('/visibility','VisibilityController','index',['AuthMiddleware']);
$router->get('/geo-insights','GeoInsightsController','index',['AuthMiddleware']);
$router->get('/seo-schema','SeoSchemaController','index',['AuthMiddleware']);
$router->get('/seo-growth','SeoGrowthController','index',['AuthMiddleware']);
$router->get('/aeo','AeoController','index',['AuthMiddleware']);
$router->group('/ai', function ($router) {
    $router->get('/analyze', 'AIController', 'showAnalyze', ['AuthMiddleware']);
    $router->get('/reports', 'AIController', 'showReports', ['AuthMiddleware']);
    $router->get('/report/{id}', 'AIController', 'showReport', ['AuthMiddleware']);
    $router->get('/competitors', 'AIController', 'showCompetitors', ['AuthMiddleware']);
    $router->get('/keywords', 'SeoDataController', 'index', ['AuthMiddleware']);
    $router->get('/articles', 'AIController', 'showArticles', ['AuthMiddleware']);
    $router->get('/article/{id}', 'AIController', 'showArticle', ['AuthMiddleware']);
}, ['AuthMiddleware']);

// ============================================
// دمج الموديولات (2026-07-14): السوشيال ميديا، Creative Studio،
// مساعد التسويق الذكي، White-Label، الإعلانات، CRM
// ============================================
$router->get('/social', 'SocialMediaController', 'index', ['AuthMiddleware']);
$router->get('/social-plan', 'SocialPlanController', 'index', ['AuthMiddleware']);
$router->get('/social/connect/tiktok', 'SocialMediaController', 'connectTikTok', ['AuthMiddleware']);
$router->get('/social/connect/tiktok/callback', 'SocialMediaController', 'tikTokOAuthCallback', ['AuthMiddleware']);
$router->get('/social/connect/youtube', 'SocialMediaController', 'connectYouTube', ['AuthMiddleware']);
$router->get('/social/connect/youtube/callback', 'SocialMediaController', 'youTubeOAuthCallback', ['AuthMiddleware']);
$router->get('/social/report', 'SocialMediaController', 'report', ['AuthMiddleware']);
$router->get('/social/connect/threads', 'SocialMediaController', 'connectThreads', ['AuthMiddleware']);
$router->get('/social/connect/threads/callback', 'SocialMediaController', 'threadsCallback', ['AuthMiddleware']);
$router->get('/social/connect/linkedin', 'SocialMediaController', 'connectLinkedIn', ['AuthMiddleware']);
$router->get('/social/connect/linkedin/callback', 'SocialMediaController', 'linkedInCallback', ['AuthMiddleware']);
$router->get('/creative-studio', 'CreativeStudioController', 'index', ['AuthMiddleware']);
$router->get('/marketing-assistant', 'MarketingAssistantController', 'index', ['AuthMiddleware']);
$router->get('/monthly-report', 'MonthlyReportController', 'show', ['AuthMiddleware']);
$router->get('/monthly-report/print', 'MonthlyReportController', 'printPage', ['AuthMiddleware']);
$router->get('/agency', 'AgencyController', 'index', ['AuthMiddleware']);
$router->get('/agency/hub', 'AgencyHubController', 'page', ['AuthMiddleware']);
$router->get('/agency/hub/invoice/{id}', 'AgencyHubController', 'invoicePage', ['AuthMiddleware']);
$router->get('/agency/hub/report', 'AgencyHubController', 'reportPage', ['AuthMiddleware']);
$router->get('/ads', 'AdsController', 'index', ['AuthMiddleware']);
$router->get('/ads/reports', 'AdsController', 'showReportsPage', ['AuthMiddleware']);
$router->get('/ads/budget', 'AdsController', 'showBudgetPage', ['AuthMiddleware']);
$router->get('/ads/competitors', 'AdsController', 'showCompetitorsPage', ['AuthMiddleware']);
$router->get('/ads/connections', 'AdsController', 'showConnectionsPage', ['AuthMiddleware']);
$router->get('/ads/autopilot', 'AdsController', 'showAutopilotPage', ['AuthMiddleware']);
$router->get('/ads/copilot', 'AdsController', 'showCopilotPage', ['AuthMiddleware']);
$router->get('/ads/alerts', 'AdsController', 'showAlertsPage', ['AuthMiddleware']);
$router->get('/ads/market-research', 'AdsController', 'showMarketResearchPage', ['AuthMiddleware']);
$router->get('/ads/team', 'AdsController', 'showTeamPage', ['AuthMiddleware']);
$router->get('/ads/campaigns/{id}', 'AdsController', 'showCampaignDetailsPage', ['AuthMiddleware']);
// Email Marketing (منافس Brevo) - موديول تسويق البريد
$router->get('/email-marketing', 'EmailMarketingController', 'index', ['AuthMiddleware']);
$router->get('/email-marketing/lists', 'EmailMarketingController', 'showListsPage', ['AuthMiddleware']);
$router->get('/email-marketing/contacts', 'EmailMarketingController', 'showContactsPage', ['AuthMiddleware']);
$router->get('/email-marketing/contacts/{id}', 'EmailMarketingController', 'showSubscriberDetailPage', ['AuthMiddleware']);
$router->get('/email-marketing/templates', 'EmailMarketingController', 'showTemplatesPage', ['AuthMiddleware']);
$router->get('/email-marketing/templates/builder', 'EmailMarketingController', 'showTemplateBuilderPage', ['AuthMiddleware']);
$router->get('/email-marketing/templates/shared/{token}', 'EmailMarketingController', 'showSharedTemplatePage', []);
$router->get('/email-marketing/campaigns', 'EmailMarketingController', 'showCampaignsPage', ['AuthMiddleware']);
$router->get('/email-marketing/campaigns/{id}', 'EmailMarketingController', 'showCampaignDetailsPage', ['AuthMiddleware']);
$router->get('/email-marketing/reports', 'EmailMarketingController', 'showReportsPage', ['AuthMiddleware']);
$router->get('/email-marketing/automations', 'EmailMarketingController', 'showAutomationsPage', ['AuthMiddleware']);
$router->get('/email-marketing/growth', 'EmailMarketingController', 'showGrowthPage', ['AuthMiddleware']);
$router->get('/email-marketing/settings', 'EmailMarketingController', 'showEmailSettingsPage', ['AuthMiddleware']);
$router->get('/email-marketing/transactional', 'EmailMarketingController', 'showTransactionalPage', ['AuthMiddleware']);
$router->get('/email-marketing/ab-tests', 'EmailMarketingController', 'showAbTestsPage', ['AuthMiddleware']);
$router->get('/email-marketing/ab-tests/{id}', 'EmailMarketingController', 'showAbTestDetailsPage', ['AuthMiddleware']);
$router->get('/chat/connect/meta', 'ChatMetaConnectController', 'start', ['AuthMiddleware']);
$router->get('/chat/connect/meta/callback', 'ChatMetaConnectController', 'callback', ['AuthMiddleware']);
$router->get('/ads/connect/tiktok', 'TikTokAdsController', 'connect', ['AuthMiddleware']);
$router->get('/ads/connect/tiktok/callback', 'TikTokAdsController', 'callback', ['AuthMiddleware']);
$router->get('/ads/connect/meta', 'AdsController', 'connectMeta', ['AuthMiddleware']);
$router->get('/ads/connect/meta/callback', 'AdsController', 'metaOAuthCallback', ['AuthMiddleware']);
$router->get('/ads/connect/meta/choose', 'AdsController', 'showMetaAdAccountPicker', ['AuthMiddleware']);
$router->get('/ads/connect/google-ads', 'AdsController', 'connectGoogleAds', ['AuthMiddleware']);
$router->get('/ads/connect/google-ads/callback', 'AdsController', 'googleAdsOAuthCallback', ['AuthMiddleware']);
$router->get('/ads/connect/google-ads/choose', 'AdsController', 'showGoogleAdsAccountPicker', ['AuthMiddleware']);
$router->get('/ads/connect/google', 'AdsController', 'connectGoogleAds', ['AuthMiddleware']);
$router->get('/ads/connect/google/callback', 'AdsController', 'googleAdsOAuthCallback', ['AuthMiddleware']);
$router->get('/ads/connect/google/choose', 'AdsController', 'showGoogleAdsAccountPicker', ['AuthMiddleware']);
$router->get('/r/{code}', 'AdsController', 'redirectUtmClick');
$router->get('/go/{code}', 'SocialLinkController', 'go');
$router->get('/review/{token}', 'SocialReviewController', 'show');
$router->get('/review/{token}/media/{item}', 'SocialReviewController', 'media');
$router->post('/review/{token}/feedback', 'SocialReviewController', 'feedback');
$router->get('/crm', 'CrmController', 'index', ['AuthMiddleware']);
$router->get('/crm/leads', 'CrmController', 'showLeads', ['AuthMiddleware']);
$router->get('/crm/deals', 'CrmController', 'showDeals', ['AuthMiddleware']);
$router->get('/crm/contacts', 'CrmController', 'showContacts', ['AuthMiddleware']);
$router->get('/crm/contacts/{id}', 'CrmController', 'showContactProfile', ['AuthMiddleware']);
$router->get('/crm/companies', 'CrmController', 'showCompanies', ['AuthMiddleware']);
$router->get('/crm/tasks', 'CrmController', 'showTasks', ['AuthMiddleware']);
$router->get('/crm/today', 'CrmExtrasController', 'todayPage', ['AuthMiddleware']);
$router->get('/crm/import', 'CrmExtrasController', 'importPage', ['AuthMiddleware']);
$router->get('/crm/quotes', 'CrmExtrasController', 'quotesPage', ['AuthMiddleware']);
$router->get('/crm/appointments', 'CrmController', 'showAppointments', ['AuthMiddleware']);
$router->get('/crm/automation', 'CrmController', 'showAutomation', ['AuthMiddleware']);
$router->get('/crm/team', 'CrmController', 'showTeam', ['AuthMiddleware']);
$router->get('/crm/reports', 'CrmController', 'showReports', ['AuthMiddleware']);
$router->get('/crm/templates', 'CrmController', 'showTemplates', ['AuthMiddleware']);
$router->get('/crm/custom-fields', 'CrmController', 'showCustomFields', ['AuthMiddleware']);
$router->get('/gbp-content', 'GoogleBusinessContentController', 'index', ['AuthMiddleware']);
$router->get('/review-requests', 'ReviewRequestController', 'index', ['AuthMiddleware']);
// مركز الأتمتة: أوضاع الخدمات + صندوق الموافقات الموحّد
$router->get('/automation', 'AutomationController', 'index', ['AuthMiddleware']);
$router->get('/automation/recipes', 'AutomationRecipesController', 'recipesPage', ['AuthMiddleware']);
$router->get('/automation/runs', 'AutomationRecipesController', 'runsPage', ['AuthMiddleware']);
$router->get('/ai-assistant', 'AiAssistantController', 'index', ['AuthMiddleware']);
$router->get('/brain', 'BrainController', 'index', ['AuthMiddleware']);
$router->get('/website-builder', 'WebsiteBuilderController', 'index', ['AuthMiddleware']);
$router->get('/dashboard/sites/{id}', 'SiteDashboardController', 'index', ['AuthMiddleware']);
// دخول مدير الموقع (يوزر وباسورد خاصين بموقع واحد، من غير حساب Tourfecto)
$router->get('/site-admin/login', 'SiteManagerController', 'loginPage');
$router->get('/site-admin/invite/{token}', 'SiteManagerController', 'invitePage');
$router->get('/site-admin', 'SiteManagerController', 'page');
$router->get('/sites/{slug}/sitemap.xml', 'WebsiteBuilderController', 'siteSitemap');
$router->get('/sites/{slug}/robots.txt', 'WebsiteBuilderController', 'siteRobots');
$router->get('/sites/{slug}/{language}/tours/{tourSlug}', 'WebsiteBuilderController', 'showTourDetail');
$router->get('/sites/{slug}/{language}/rooms/{roomSlug}', 'WebsiteBuilderController', 'showRoomDetail');
$router->get('/sites/{slug}', 'WebsiteBuilderController', 'showPublicSite');
$router->get('/sites/{slug}/tours/{tourSlug}', 'WebsiteBuilderController', 'showTourDetail');
$router->get('/sites/{slug}/rooms/{roomSlug}', 'WebsiteBuilderController', 'showRoomDetail');
$router->post('/sites/{slug}/lead', 'WebsiteBuilderController', 'submitLead');
$router->post('/sites/{slug}/review', 'WebsiteBuilderController', 'submitReview');
$router->post('/sites/{slug}/tours/{tourSlug}/book', 'WebsiteBuilderController', 'bookSiteTour');
$router->post('/sites/{slug}/rooms/{roomSlug}/book', 'WebsiteBuilderController', 'bookSiteRoom');
$router->get('/sites/{slug}/booking/{reference}', 'WebsiteBuilderController', 'showBookingConfirmation');

// ============================================
// صفحات إدارة السمعة
// ============================================
$router->group('/reputation', function ($router) {
    $router->get('/overview', 'ReputationController', 'showOverview', ['AuthMiddleware']);
    $router->get('/reviews', 'ReputationController', 'showReviews', ['AuthMiddleware']);
    $router->get('/review/{id}', 'ReputationController', 'showReview', ['AuthMiddleware']);
    $router->get('/stats', 'ReputationController', 'showStats', ['AuthMiddleware']);
    $router->get('/report', 'ReputationController', 'report', ['AuthMiddleware']);
    $router->get('/platforms', 'ReputationController', 'showPlatforms', ['AuthMiddleware']);
    $router->get('/intelligence', 'GbpProfileController', 'showReputationIntelligence', ['AuthMiddleware']);
    $router->get('/connect/google/callback', 'ReputationController', 'googleOAuthCallback', ['AuthMiddleware']);
    $router->get('/connect/google/choose', 'ReputationController', 'showGoogleLocationPicker', ['AuthMiddleware']);
    $router->get('/connect/google/{website_id}', 'ReputationController', 'connectGoogleBusiness', ['AuthMiddleware']);
    $router->get('/connect/tripadvisor/{website_id}', 'ReputationController', 'connectTripAdvisor', ['AuthMiddleware']);
}, ['AuthMiddleware']);

// ============================================
// صفحات ربط Google Search Console
// ============================================
$router->group('/search-console', function ($router) {
    $router->get('/callback', 'SearchConsoleController', 'callback', ['AuthMiddleware']);
    $router->get('/choose', 'SearchConsoleController', 'showSitePicker', ['AuthMiddleware']);
    $router->get('/connect/{website_id}', 'SearchConsoleController', 'connect', ['AuthMiddleware']);
}, ['AuthMiddleware']);

// ============================================
// صفحات ربط Google Analytics 4
// ============================================
$router->group('/google-analytics', function ($router) {
    $router->get('/callback', 'GoogleAnalyticsController', 'callback', ['AuthMiddleware']);
    $router->get('/choose', 'GoogleAnalyticsController', 'showPropertyPicker', ['AuthMiddleware']);
    $router->get('/connect/{website_id}', 'GoogleAnalyticsController', 'connect', ['AuthMiddleware']);
}, ['AuthMiddleware']);

// ============================================
// صفحة الربط والتكاملات الموحّدة
// ============================================
$router->get('/integrations', 'IntegrationsController', 'showIntegrationsPage', ['AuthMiddleware']);

// ============================================
// صفحات الشات
// ============================================
$router->group('/chat', function ($router) {
    $router->get('', 'ChatController', 'index', ['AuthMiddleware']);
    $router->get('/conversation/{id}', 'ChatController', 'showConversation', ['AuthMiddleware']);
    $router->get('/pending', 'ChatController', 'showPending', ['AuthMiddleware']);
    $router->get('/settings', 'ChatController', 'showSettings', ['AuthMiddleware']);
    $router->get('/knowledge-base', 'ChatController', 'showKnowledgeBase', ['AuthMiddleware']);
    $router->get('/learning', 'ChatController', 'showLearning', ['AuthMiddleware']);
    $router->get('/followup-settings', 'ChatController', 'showFollowupSettings', ['AuthMiddleware']);
    $router->get('/analytics', 'ChatController', 'showAnalytics', ['AuthMiddleware']);
    $router->get('/leads', 'ChatController', 'showLeads', ['AuthMiddleware']);
}, ['AuthMiddleware']);

// ============================================
// صفحات الاشتراكات
// ============================================
$router->get('/pricing', 'MarketingController', 'pricing');
$router->get('/pricing/{service}', 'MarketingController', 'pricing');
$router->get('/social-check', 'MarketingController', 'socialCheck');
$router->get('/subscription', 'SubscriptionController', 'showSubscription', ['AuthMiddleware']);
$router->get('/support', 'SupportController', 'page', ['AuthMiddleware']);
$router->get('/admin/support', 'AdminSupportController', 'page', ['AuthMiddleware','AdminMiddleware']);
$router->get('/plans', 'SubscriptionController', 'showPlans');
$router->get('/invoice/{id}', 'SubscriptionController', 'showInvoice', ['AuthMiddleware']);
$router->get('/invoice/{id}/tax', 'BillingExtrasController', 'taxInvoice', ['AuthMiddleware']);
$router->get('/ref/{code}', 'BillingExtrasController', 'referralLanding', []);
$router->get('/admin/billing-extras', 'BillingExtrasController', 'adminPage', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/export/ledger', 'BillingExtrasController', 'exportLedger', ['AuthMiddleware','AdminMiddleware']);

// ============================================
// صفحات الملف الشخصي
// ============================================
$router->group('/profile', function ($router) {
    $router->get('', 'UserController', 'showProfile', ['AuthMiddleware']);
    $router->get('/edit', 'UserController', 'showEditProfile', ['AuthMiddleware']);
    $router->post('/update', 'UserController', 'updateProfile', ['AuthMiddleware']);
    $router->get('/settings', 'UserController', 'showSettings', ['AuthMiddleware']);
    $router->post('/settings', 'UserController', 'updateSettings', ['AuthMiddleware']);
    $router->get('/security', 'UserController', 'showSecurity', ['AuthMiddleware']);
    $router->post('/security', 'UserController', 'updateSecurity', ['AuthMiddleware']);
    $router->get('/api', 'UserController', 'showAPI', ['AuthMiddleware']);
    $router->get('/data-export/download/{id}', 'UserController', 'downloadDataExport', ['AuthMiddleware']);
}, ['AuthMiddleware']);

// ============================================
// صفحات المواقع
// ============================================
// WordPress بيرجّع العميل هنا بعد ما يوافق على الربط (شاشة Application Passwords الرسمية)
$router->get('/wordpress/callback', 'WordPressConnectController', 'callback', ['AuthMiddleware']);

$router->group('/websites', function ($router) {
    $router->get('', 'WebsiteController', 'index', ['AuthMiddleware']);
    $router->get('/create', 'WebsiteController', 'create', ['AuthMiddleware']);
    $router->post('/store', 'WebsiteController', 'store', ['AuthMiddleware']);
    $router->get('/{id}', 'WebsiteController', 'show', ['AuthMiddleware']);
    $router->get('/{id}/edit', 'WebsiteController', 'edit', ['AuthMiddleware']);
    $router->put('/{id}', 'WebsiteController', 'update', ['AuthMiddleware']);
    $router->delete('/{id}', 'WebsiteController', 'destroy', ['AuthMiddleware']);
}, ['AuthMiddleware']);

// ============================================
// صفحات التقارير
// ============================================
$router->group('/reports', function ($router) {
    $router->get('', 'ReportController', 'index', ['AuthMiddleware']);
    $router->get('/export', 'ReportController', 'export', ['AuthMiddleware']);
    $router->get('/scheduled', 'ReportController', 'scheduled', ['AuthMiddleware']);
}, ['AuthMiddleware']);

// ============================================
// صفحات المساعدة والدعم
// ============================================
$router->get('/help', 'HelpController', 'index');
$router->get('/help/faq', 'HelpController', 'faq');
$router->get('/help/center', 'HelpCenterController', 'index');
$router->get('/help/center/{slug}', 'HelpCenterController', 'article');
$router->get('/help/contact', 'HelpController', 'contact');
$router->post('/help/contact', 'HelpController', 'sendContact');
$router->get('/docs', 'DocumentationController', 'index');
$router->get('/docs/api', 'DocumentationController', 'api');
$router->get('/docs/guide', 'DocumentationController', 'guide');

// ============================================
// الصفحات القانونية
// ============================================
$router->get('/terms', 'LegalController', 'terms');
$router->get('/privacy', 'LegalController', 'privacy');
$router->get('/media/out/{name}', 'OutboundMediaController', 'show');
$router->get('/cookies', 'LegalController', 'cookies');
$router->get('/gdpr', 'LegalController', 'gdpr');
$router->get('/data-deletion', 'LegalController', 'dataDeletion');
$router->get('/meta/data-deletion-status', 'MetaDataCallbackController', 'status');

// ============================================
// مسارات إدارية (Admin Web)
// ============================================
$router->group('/admin', function ($router) {
    $router->get('', 'AdminController', 'index', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/platform', 'AdminController', 'platform', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/users', 'AdminController', 'users', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/users/{id}', 'AdminController', 'userDetail', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/subscriptions', 'AdminController', 'subscriptions', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/contact-messages', 'AdminController', 'contactMessages', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/export/users', 'AdminController', 'exportUsers', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/export/subscriptions', 'AdminController', 'exportSubscriptions', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/plans', 'AdminController', 'plans', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/system', 'AdminController', 'system', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/logs', 'AdminController', 'logs', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/settings', 'AdminController', 'settings', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/integrations', 'AdminController', 'integrations', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/login-history', 'AdminController', 'loginHistory', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/onboarding-funnel', 'AdminController', 'onboardingFunnelPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/visitors', 'AdminController', 'visitorStatsPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/team', 'AdminController', 'team', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/audit', 'AdminController', 'audit', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/ai-usage', 'AdminController', 'aiUsage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/seo-data-costs', 'AdminController', 'seoDataCosts', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/jobs', 'AdminController', 'jobs', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/security', 'AdminController', 'security', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/finance', 'AdminController', 'finance', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/api-keys', 'AdminController', 'apiKeys', ['AuthMiddleware', 'AdminMiddleware']);
    // لوحة الأدمن الاحترافية
    $router->get('/health', 'AdminController', 'healthPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/emails', 'AdminController', 'emailsPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/metrics', 'AdminController', 'metricsPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/customers-health', 'AdminController', 'customersHealthPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/adoption', 'AdminController', 'adoptionPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/trials', 'AdminController', 'trialsPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/errors', 'AdminController', 'errorsPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/billing-ops', 'AdminController', 'billingOpsPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/alerts', 'AdminController', 'alertsPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/admin-security', 'AdminController', 'adminSecurityPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/status-page', 'AdminController', 'statusPageAdmin', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/blog', 'AdminController', 'blogAdminPage', ['AuthMiddleware', 'AdminMiddleware']);
    // حوكمة الأدمن (سجل النشاط + مراجعة الأدوار)
    $router->get('/activity-log', 'AdminGovernanceController', 'activityPage', ['AuthMiddleware', 'AdminMiddleware']);
    $router->get('/role-review', 'AdminGovernanceController', 'rolesPage', ['AuthMiddleware', 'AdminMiddleware']);
    // المكتب: موظفين افتراضيين بمهام حقيقية
    $router->get('/office', 'AdminOfficeController', 'page', ['AuthMiddleware', 'AdminMiddleware']);
}, ['AuthMiddleware', 'AdminMiddleware']);

// صفحة حالة الخدمة وسجل التحديثات (عامة)
$router->get('/status', 'AdminInsightsController', 'statusPage');
$router->get('/changelog', 'AdminInsightsController', 'changelogPage');

// ============================================
// معالجة الأخطاء
// ============================================
$router->any('/404', 'ErrorController', 'notFound');
$router->any('/403', 'ErrorController', 'forbidden');
$router->any('/500', 'ErrorController', 'serverError');

// ============================================
// ملفات ثابتة
// ============================================
$router->get('/assets/{path}', 'AssetController', 'serve');
$router->get('/favicon.ico', 'AssetController', 'favicon');
$router->get('/i18n-dict', 'AssetController', 'i18nDict');
$router->get('/robots.txt', 'AssetController', 'robots');
// إثبات دومين الوكالة لازم يتسجل قبل المسار العام لـ .well-known وإلا عمره ما بيتنفّذ
$router->get('/.well-known/tourfecto-agency','ServiceCenterController','domainProof');
$router->get('/.well-known/{path}', 'AssetController', 'wellKnown');

// ============================================
// مسارات الحالة الصحية (للمراقبة)
// ============================================
$router->get('/health', 'HealthController', 'webCheck');
$router->get('/ping', 'HealthController', 'ping');

// Workspace operations and capability-scoped public ticket.
$router->get('/operations', 'OperationsController', 'page', ['AuthMiddleware']);
$router->get('/ticket/{token}', 'BookingTicketController', 'show');
$router->post('/ticket/{token}/check-in', 'BookingTicketController', 'checkIn');
$router->get('/sites/{slug}/tours/{tourSlug}/quote', 'WebsiteBuilderController', 'quoteSiteTour');
$router->get('/sites/{slug}/rooms/{roomSlug}/quote', 'WebsiteBuilderController', 'quoteSiteRoom');
$router->get('/sites/{slug}/tours/{tourSlug}/availability', 'EmbedBookingController', 'availability');
$router->get('/embed/{slug}/tours/{tourSlug}', 'EmbedBookingController', 'frame');
$router->get('/availability', 'TripAvailabilityController', 'page', ['AuthMiddleware']);
$router->get('/trips-today', 'TripAvailabilityController', 'todayPage', ['AuthMiddleware']);

$router->get('/admin/creative-studio', 'CreativeAdminController', 'index', ['AuthMiddleware','AdminMiddleware']);

$router->get('/admin/ai-routing', 'AiRoutingAdminController', 'index', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/brain', 'BrainAdminController', 'index', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/ai-ceo', 'AiCeoController', 'index', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/meta-review', 'MetaReviewController', 'index', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/growth', 'PlatformOutreachController', 'index', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/outreach-desk', 'PlatformOutreachController', 'desk', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/outreach-sent', 'PlatformOutreachController', 'sentPage', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/site-scan', 'PlatformOutreachController', 'siteScanPage', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/plans-studio', 'PlansStudioController', 'adminPage', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/email-reputation', 'AdminEmailReputationController', 'page', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/reputation-limits', 'AdminReputationLimitsController', 'page', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/platform-cost', 'AdminCostController', 'page', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/press', 'PressDeskController', 'adminPage', ['AuthMiddleware','AdminMiddleware']);
$router->get('/press/{token}', 'PressDeskController', 'show');
$router->get('/press/{token}/code/{n}', 'PressDeskController', 'code');
$router->post('/press/{token}/save', 'PressDeskController', 'save');
$router->get('/admin/phone-otp', 'OtpController', 'adminPage', ['AuthMiddleware','AdminMiddleware']);
$router->get('/admin/whatsapp-marketing', 'AdminWhatsAppMarketingController', 'page', ['AuthMiddleware','AdminMiddleware']);
$router->get('/wallet/xpay/return', 'XPayController', 'returnPage', []);

$router->get('/admin/usage-reservations', 'UsageReservationAdminController', 'index', ['AuthMiddleware','BillingAdminMiddleware']);

$router->get('/crm/sequences','CrmController','sequences',['AuthMiddleware']);

$router->get('/ota/connections','OtaSupplierController','page',['AuthMiddleware']);

$router->get('/whatsapp-marketing','WhatsAppMarketingController','page',['AuthMiddleware']);

$router->get('/wa/signup/{token}','WhatsAppStudioController','signup');
$router->post('/wa/signup/{token}','WhatsAppStudioController','submitSignup');
$router->get('/wa/go/{token}','WhatsAppStudioController','redirect');

// Service completion: existing services with explicit readiness and safe recovery.
$router->get('/service-center','ServiceCenterController','index',['AuthMiddleware']);
$router->get('/customer-demo','ServiceCenterController','demo',['AuthMiddleware']);
// استلام فلوس الحجوزات: ربط Stripe بتسجيل الدخول (من غير نسخ مفاتيح)
$router->get('/payments/stripe/connect','OperatorPaymentsController','connectStripe',['AuthMiddleware']);
$router->get('/payments/stripe/callback','OperatorPaymentsController','stripeCallback',['AuthMiddleware']);

$router->get('/outreach','OutreachController','index',['AuthMiddleware']);

$router->post('/ota/connect/{platform}','OtaSupplierController','customerConnect',['AuthMiddleware']);
$router->get('/ota/bokun/callback','OtaSupplierController','bokunCallback',['AuthMiddleware']);

// Integrated SEO Expert workspace and owner-scoped API.
require_once __DIR__.'/../Controllers/SeoExpertController.php';
$router->get('/seo-expert', 'SeoExpertController', 'index', ['AuthMiddleware']);

require_once __DIR__.'/../Controllers/BusinessHubController.php';
$router->get('/business-hub','BusinessHubController','index',['AuthMiddleware']);

$router->get('/admin/seo-markets', 'SeoDataController', 'index', ['AuthMiddleware','AdminMiddleware']);

$router->get('/local-seo','LocalSeoController','index',['AuthMiddleware']);

$router->get('/sites/{slug}/{language}', 'WebsiteBuilderController', 'showPublicSite');
// صفحات موقع الرحلات بلغة معيّنة: /sites/{slug}/{lang}/{page} (about, contact, faq ...)
$router->get('/sites/{slug}/{language}/{page}', 'WebsiteBuilderController', 'showPublicSite');

$router->post('/search-console/allow-sitemap-submit/{website_id}','SearchConsoleController','allowSitemapSubmit',['AuthMiddleware']);

$router->get('/international-seo','InternationalSeoController','index',['AuthMiddleware']);

$router->get('/app', 'OwnerAppController', 'page', ['AuthMiddleware']);
// قوالب المواقع الجاهزة
$router->get("/website-templates", "SiteTemplatesController", "page", ["AuthMiddleware"]);
$router->get("/website-templates/kit/{id}", "SiteTemplatesController", "kitPage", ["AuthMiddleware"]);
// أسعار المنافسين + اقتراحات الأسعار + المقارنة
$router->get('/pricing-intel', 'PricingIntelController', 'page', ['AuthMiddleware']);
$router->get('/creative-studio/kit', 'CreativeStudioController', 'kitPage', ['AuthMiddleware']);
