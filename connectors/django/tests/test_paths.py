from tests import bootstrap  # Configure Django before importing connector modules.
import time
from types import SimpleNamespace
from urllib.parse import quote

from django.core.cache import cache
from django.http import HttpResponse
from django.test import RequestFactory, SimpleTestCase, override_settings

from tourfecto_connector.conf import get_config
from tourfecto_connector.middleware import TourfectoSeoMiddleware
from tourfecto_connector.rules import RulesError, cache_key, validate_rules
from tests.constants import BASE_CONFIG
from tests.urls import HTML


@override_settings(TOURFECTO_SEO=BASE_CONFIG)
class InternationalPathTests(SimpleTestCase):
    def setUp(self):
        cache.clear()
        self.config = get_config()
        self.factory = RequestFactory()

    def install(self, raw):
        rules = validate_rules(raw, self.config)
        cache.set(cache_key(self.config), {
            "rules": rules, "site_url": self.config["SITE_URL"], "fetched_at": time.time(),
        }, timeout=None)
        return rules

    def request(self, raw_url):
        request = self.factory.get(raw_url, secure=True, HTTP_HOST="example.test")
        request.user = SimpleNamespace(is_authenticated=False)
        return request

    def apply(self, request):
        return TourfectoSeoMiddleware(lambda req: HttpResponse(HTML))(request)

    def test_percent_encoded_arabic_and_accented_rule_keys_apply_to_decoded_django_paths(self):
        for plain in ("/رحلات-الغوص", "/café-plongée"):
            encoded = quote(plain, safe="/")
            with self.subTest(path=plain):
                self.install({"page_rules": {encoded: {
                    "title": "Approved international diving title",
                    "description": "Approved factual description for international diving visitors.",
                }}, "articles": {}})
                request = self.request(encoded + "/")
                self.assertEqual(request.path.rstrip("/"), plain)
                response = self.apply(request)
                self.assertIn(b"Approved international diving title", response.content)
                self.assertIn(b"Approved factual description for international diving visitors.", response.content)
                self.assertIn(b'value="UNCHANGED_CSRF"', response.content)

    def test_encoded_plain_and_trailing_slash_equivalents_merge_without_losing_fields(self):
        for plain in ("/رحلات-الغوص", "/café-plongée"):
            encoded = quote(plain, safe="/")
            with self.subTest(path=plain):
                rules = validate_rules({"page_rules": {
                    plain: {"title": "Approved international diving title"},
                    encoded: {"description": "Approved factual description for international diving visitors."},
                    encoded + "/": {"canonical": "https://example.test" + encoded},
                }}, self.config)
                self.assertEqual(len(rules["page_rules"]), 1)
                merged = rules["page_rules"][plain]
                self.assertEqual(merged["title"], "Approved international diving title")
                self.assertEqual(merged["description"], "Approved factual description for international diving visitors.")
                self.assertEqual(merged["canonical"], "https://example.test" + encoded)

    def test_ambiguous_encoded_delimiters_controls_and_invalid_utf8_rule_keys_are_rejected(self):
        paths = (
            "/foo%2fadmin", "/foo%2Fadmin", "/foo%5cadmin", "/foo%5Cadmin",
            "/%2e%2e/admin", "/foo%2Ebar", "/foo%00bar", "/foo%0abar", "/foo%0Dbar",
            "/%252fadmin", "/%252e%252e/admin", "/foo%255cadmin",
            "/foo%ZZ", "/foo%", "/foo%2", "/%FF", "/%C3%28", "/%C0%AF",
        )
        for path in paths:
            with self.subTest(path=path), self.assertRaises(RulesError):
                validate_rules({"page_rules": {path: {"title": "Unwanted ambiguous path change"}}}, self.config)

    def test_double_encoded_requests_do_not_borrow_a_decoded_page_rule(self):
        for plain in ("/رحلات-الغوص", "/café-plongée"):
            encoded = quote(plain, safe="/")
            doubly_encoded = quote(encoded, safe="/")
            with self.subTest(path=plain):
                self.install({"page_rules": {encoded: {"title": "Unwanted decoded route change"}}, "articles": {}})
                request = self.request(doubly_encoded)
                self.assertIn("%", request.path)
                response = self.apply(request)
                self.assertEqual(response.status_code, 200)
                self.assertEqual(response.content.decode(), HTML)
        self.install({"page_rules": {"/public": {"title": "Unwanted decoded route change"}}, "articles": {}})
        self.assertEqual(self.apply(self.request("/pub%256cic")).content.decode(), HTML)

    def test_malformed_or_double_encoded_request_paths_leave_native_html_unchanged(self):
        self.install({"title": "Approved homepage title", "articles": {}})
        for path in ("/%252fadmin", "/%252e%252e/admin", "/foo%255cadmin", "/foo%ZZ", "/%FF"):
            with self.subTest(path=path):
                response = self.apply(self.request(path))
                self.assertEqual(response.status_code, 200)
                self.assertEqual(response.content.decode(), HTML)
