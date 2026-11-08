from tests import bootstrap  # Configure Django before importing connector modules.
import time
from django.core.cache import cache
from django.test import Client, RequestFactory, SimpleTestCase, override_settings
from types import SimpleNamespace
from unittest.mock import patch
from tourfecto_connector import views
from tourfecto_connector.conf import get_config
from tourfecto_connector.rules import cache_key, validate_rules
from tests.constants import BASE_CONFIG


GUIDE_CONFIG = {**BASE_CONFIG, "GUIDES_ENABLED": True, "ARTICLE_TEMPLATE": "guide-article.html", "INDEX_TEMPLATE": "guide-index.html"}
ARTICLE = {
    "url": "https://example.test/guides/wreck-diving", "title": "Approved wreck diving guide",
    "description": "A factual diving guide reviewed by the business owner.",
    "body": "## Diving facts\n\nOnly approved factual content appears here.\n\n<script>alert('unsafe')</script>\n\n[Native diving page](https://example.test/diving)",
    "published_at": "2026-11-07", "related_links": [{"url": "https://example.test/diving", "title": "Native diving page"}],
}


@override_settings(TOURFECTO_SEO=GUIDE_CONFIG)
class GuidePublicationTests(SimpleTestCase):
    def setUp(self):
        cache.clear()
        self.client = Client(HTTP_HOST="example.test")
        self.install({"articles": {"wreck-diving": ARTICLE}})

    def install(self, rules, age=0):
        config = get_config()
        cache.set(cache_key(config), {"rules": validate_rules(rules, config), "site_url": config["SITE_URL"], "fetched_at": time.time() - age}, timeout=None)

    def test_approved_article_uses_native_template_and_escapes_untrusted_body(self):
        response = self.client.get("/guides/wreck-diving", secure=True)
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "Native Wagtail header")
        self.assertContains(response, "Native Wagtail footer")
        self.assertContains(response, "Approved wreck diving guide")
        self.assertContains(response, "Only approved factual content appears here.")
        self.assertContains(response, "<h2>Diving facts</h2>", html=True)
        self.assertNotContains(response, "<script>alert('unsafe')</script>")
        self.assertContains(response, "&lt;script&gt;")
        self.assertContains(response, 'href="https://example.test/guides/wreck-diving"')
        self.assertContains(response, "application/ld+json")
        self.assertContains(response, 'name="tourfecto-connector-platform" content="django"')
        self.assertContains(response, "data-tourfecto-guide")

    def test_index_and_xml_sitemap_discover_only_current_approved_articles(self):
        index = self.client.get("/guides/", secure=True)
        self.assertEqual(index.status_code, 200)
        self.assertContains(index, ARTICLE["url"])
        sitemap = self.client.get("/guides/sitemap.xml", secure=True)
        self.assertEqual(sitemap.status_code, 200)
        self.assertTrue(sitemap["Content-Type"].startswith("application/xml"))
        self.assertContains(sitemap, ARTICLE["url"])
        home = self.client.get("/", secure=True)
        self.assertContains(home, "https://example.test/guides/sitemap.xml")
        self.assertContains(home, 'name="tourfecto-guide-layout"')
        self.assertContains(home, "guides")

    def test_unknown_withdrawn_and_empty_inventory_articles_return_404(self):
        self.assertEqual(self.client.get("/guides/not-published", secure=True).status_code, 404)
        self.install({"articles": {"wreck-diving": ARTICLE}, "withdrawn_articles": ["wreck-diving"]})
        self.assertEqual(self.client.get("/guides/wreck-diving", secure=True).status_code, 404)
        self.assertNotContains(self.client.get("/guides/sitemap.xml", secure=True), ARTICLE["url"])
        self.install({"articles": {}})
        self.assertEqual(self.client.get("/guides/wreck-diving", secure=True).status_code, 404)

    def test_stale_or_absent_inventory_never_invents_a_published_article(self):
        cache.clear()
        self.assertNotEqual(self.client.get("/guides/wreck-diving", secure=True).status_code, 200)
        self.install({"articles": {"wreck-diving": ARTICLE}}, age=901)
        self.assertNotEqual(self.client.get("/guides/wreck-diving", secure=True).status_code, 200)

    def test_revision_reuses_same_url_and_fresh_rollback_restores_previous_text(self):
        revised = {**ARTICLE, "body": "## Revised facts\n\nReviewed corrected content."}
        self.install({"articles": {"wreck-diving": revised}})
        response = self.client.get("/guides/wreck-diving", secure=True)
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "Reviewed corrected content.")
        self.assertNotContains(response, "Only approved factual content appears here.")
        self.install({"articles": {"wreck-diving": ARTICLE}})
        response = self.client.get("/guides/wreck-diving", secure=True)
        self.assertContains(response, "Only approved factual content appears here.")
        self.assertNotContains(response, "Reviewed corrected content.")

    def test_opt_out_or_missing_theme_never_claims_guide_publication(self):
        for delta in [{"GUIDES_ENABLED": False}, {"ARTICLE_TEMPLATE": "missing-theme.html"}, {"INDEX_TEMPLATE": "missing-index.html"}]:
            with self.subTest(delta=delta), override_settings(TOURFECTO_SEO={**GUIDE_CONFIG, **delta}):
                response = self.client.get("/guides/wreck-diving", secure=True)
                self.assertNotEqual(response.status_code, 200)
                home = self.client.get("/", secure=True)
                self.assertNotContains(home, 'href="https://example.test/guides/sitemap.xml"')

    def test_post_to_article_is_never_an_implicit_publishing_api(self):
        response = self.client.post("/guides/wreck-diving", {"body": "Unapproved content"}, secure=True)
        self.assertEqual(response.status_code, 405)
        self.assertNotContains(response, "Unapproved content", status_code=405)

    def test_public_guides_remain_available_with_analytics_consent_and_session_cookies(self):
        for cookie in ("_ga", "consent", "sessionid"):
            with self.subTest(cookie=cookie):
                client = Client(HTTP_HOST="example.test")
                client.cookies[cookie] = "existing-browser-value"
                response = client.get("/guides/wreck-diving", secure=True)
                self.assertEqual(response.status_code, 200)
                self.assertContains(response, "Only approved factual content appears here.")
                self.assertEqual(client.cookies[cookie].value, "existing-browser-value")
        request = RequestFactory().get("/guides/wreck-diving", secure=True, HTTP_HOST="example.test")
        request.user = SimpleNamespace(is_authenticated=True)
        request.COOKIES["sessionid"] = "existing-signed-session"
        response = views.article(request, "wreck-diving")
        self.assertEqual(response.status_code, 200)
        self.assertIn(b"Only approved factual content appears here.", response.content)

    def test_cache_backend_failure_never_turns_into_a_fake_published_guide(self):
        with patch("django.core.cache.backends.locmem.LocMemCache.get", side_effect=RuntimeError("secret backend connection details")):
            response = self.client.get("/guides/wreck-diving", secure=True)
        self.assertEqual(response.status_code, 503)
        self.assertEqual(response["Retry-After"], "60")

    @override_settings(ROOT_URLCONF="tests.catchall_urls")
    def test_catchall_before_guides_does_not_advertise_unreachable_publications(self):
        from tourfecto_connector.checks import connector_checks
        self.assertFalse(views.guides_ready(get_config()))
        self.assertIn("tourfecto.E007", {problem.id for problem in connector_checks(None)})
        response = self.client.get("/", secure=True)
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, 'name="tourfecto-connector-features" content="body links international"')
        self.assertNotContains(response, 'content="body links guides"')
        self.assertNotContains(response, 'href="https://example.test/guides/sitemap.xml"')
        self.assertNotContains(response, 'name="tourfecto-guide-layout"')
