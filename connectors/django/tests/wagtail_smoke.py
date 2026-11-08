"""Run separately: DJANGO_SETTINGS_MODULE=tests.wagtail_settings python -m django test tests.wagtail_smoke."""
import time
from django.conf import settings
from django.core.cache import cache
from django.test import Client, TestCase
from wagtail.models import Page, Site
from tests.wagtail_app.models import DivingPage
from tourfecto_connector.conf import get_config
from tourfecto_connector.rules import cache_key, validate_rules


class WagtailCompatibilityTests(TestCase):
    @classmethod
    def setUpTestData(cls):
        root = Page.get_first_root_node()
        cls.home = root.add_child(instance=DivingPage(title="Native diving holidays", slug="connector-home", body="Real native Wagtail page content."))
        cls.home.save_revision().publish()
        cls.diving = cls.home.add_child(instance=DivingPage(title="Native diving details", slug="diving", body="Unchanged native child page."))
        cls.diving.save_revision().publish()
        Site.objects.all().delete()
        Site.objects.create(hostname="example.test", port=443, root_page=cls.home, is_default_site=True)

    def setUp(self):
        cache.clear()
        self.client = Client(enforce_csrf_checks=True, HTTP_HOST="example.test")
        self.rules = {
            "title": "Approved Wagtail diving title",
            "articles": {"wreck-diving": {
                "url": "https://example.test/guides/wreck-diving", "title": "Approved wreck diving guide",
                "description": "A factual approved diving guide.",
                "body": "## Diving facts\n\nOnly approved facts appear here.\n\n<script>alert('unsafe')</script>",
                "published_at": "2026-11-07",
                "related_links": [{"url": "https://example.test/diving/", "title": "Native diving details"}],
            }},
        }
        self.install(self.rules)

    def install(self, rules):
        config = get_config()
        cache.set(cache_key(config), {"rules": validate_rules(rules, config), "site_url": config["SITE_URL"], "fetched_at": time.time()}, timeout=None)

    def test_actual_wagtail_page_renders_with_native_theme_and_csrf(self):
        response = self.client.get("/", secure=True)
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "Real native Wagtail page content.")
        self.assertContains(response, "Native Wagtail header")
        self.assertContains(response, "Native Wagtail footer")
        self.assertContains(response, 'name="csrfmiddlewaretoken"')
        self.assertContains(response, "Approved Wagtail diving title")
        csrf = self.client.cookies[settings.CSRF_COOKIE_NAME].value
        submitted = self.client.post("/contact/", {"name": "Diver", "csrfmiddlewaretoken": csrf}, secure=True, HTTP_ORIGIN="https://example.test")
        self.assertEqual(submitted.status_code, 200)
        self.assertEqual(submitted.content, b"submitted:Diver")
        self.assertEqual(self.client.post("/contact/", {"name": "Diver"}, secure=True, HTTP_ORIGIN="https://example.test").status_code, 403)

    def test_native_wagtail_child_route_remains_native(self):
        response = self.client.get("/diving/", secure=True)
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "Unchanged native child page.")
        self.assertNotContains(response, "Only approved facts appear here.")

    def test_opt_in_guide_precedes_wagtail_catchall_and_inherits_site_theme(self):
        response = self.client.get("/guides/wreck-diving", secure=True)
        self.assertEqual(response.status_code, 200)
        self.assertContains(response, "Approved wreck diving guide")
        self.assertContains(response, "Only approved facts appear here.")
        self.assertContains(response, "Native Wagtail header")
        self.assertContains(response, "Native Wagtail footer")
        self.assertContains(response, 'data-tourfecto-guide')
        self.assertNotContains(response, "<script>alert('unsafe')</script>")
        self.assertContains(response, 'https://example.test/diving/')
        self.assertContains(response, 'application/ld+json')
        sitemap = self.client.get("/guides/sitemap.xml", secure=True)
        self.assertEqual(sitemap.status_code, 200)
        self.assertContains(sitemap, "https://example.test/guides/wreck-diving")

    def test_withdrawal_removes_article_and_sitemap_without_touching_native_page(self):
        self.install({"articles": {}, "withdrawn_articles": ["wreck-diving"]})
        self.assertEqual(self.client.get("/guides/wreck-diving", secure=True).status_code, 404)
        sitemap = self.client.get("/guides/sitemap.xml", secure=True)
        self.assertNotContains(sitemap, "https://example.test/guides/wreck-diving")
        native = self.client.get("/diving/", secure=True)
        self.assertEqual(native.status_code, 200)
        self.assertContains(native, "Unchanged native child page.")
