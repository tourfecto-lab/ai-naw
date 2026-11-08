from tests import bootstrap  # Configure Django before importing connector modules.
import io
import json
import ssl
import time
from email.message import Message
from urllib.error import HTTPError, URLError
from urllib.parse import parse_qs, urlsplit
from unittest.mock import patch

from django.core.cache import cache
from django.core.exceptions import ImproperlyConfigured
from django.test import SimpleTestCase, override_settings

from tourfecto_connector.conf import get_config
from tourfecto_connector.rules import (NoRedirects, RulesError, cache_key, read_snapshot, refresh_rules, validate_rules)
from tests.constants import BASE_CONFIG


class Response(io.BytesIO):
    def __init__(self, body, status=200, content_type="application/json"):
        super().__init__(body)
        self.status = status
        self.headers = Message()
        self.headers["Content-Type"] = content_type


def response_for(rules):
    return Response(json.dumps({"success": True, "data": {"rules": rules}}, ensure_ascii=False).encode())


@override_settings(TOURFECTO_SEO=BASE_CONFIG)
class ConfigurationTests(SimpleTestCase):
    def test_fixed_https_origin_and_token_are_required(self):
        for field, value in [
            ("SITE_URL", "http://example.test"), ("SITE_URL", "https://127.0.0.1"),
            ("SITE_URL", "https://example.test/path"), ("SITE_URL", "https://example.test?site=another"),
            ("RULES_URL", "https://user:secret@platform.example/rules"),
            ("RULES_URL", "http://platform.example/rules"), ("RULES_URL", "https://platform.example/rules#fragment"),
            ("RULES_URL", "https://localhost/rules"), ("TOKEN", "not-a-site-token"),
        ]:
            with self.subTest(field=field, value=value), override_settings(TOURFECTO_SEO={**BASE_CONFIG, field: value}):
                with self.assertRaises(ImproperlyConfigured):
                    get_config()

    def test_cache_keys_are_isolated_by_site_token_and_endpoint(self):
        original = cache_key(get_config())
        for delta in [{"SITE_URL": "https://other.example.test"}, {"TOKEN": "2." + "b" * 32}, {"RULES_URL": "https://other-platform.example/rules"}]:
            with self.subTest(delta=delta), override_settings(TOURFECTO_SEO={**BASE_CONFIG, **delta}):
                self.assertNotEqual(cache_key(get_config()), original)


@override_settings(TOURFECTO_SEO=BASE_CONFIG)
class RulesValidationTests(SimpleTestCase):
    def setUp(self):
        self.config = get_config()

    def test_php_empty_arrays_and_paths_normalize_to_empty_inventories(self):
        result = validate_rules({"page_rules": [], "articles": []}, self.config)
        self.assertEqual(result["page_rules"], {})
        self.assertEqual(result["articles"], {})
        result = validate_rules({"page_rules": {"/public/": {"title": "Approved public page title"}}}, self.config)
        self.assertIn("/public", result["page_rules"])

    def test_external_urls_path_ambiguity_and_oversized_values_are_rejected(self):
        bad_rules = [
            {"canonical": "https://evil.example/path"},
            {"related_links": [{"url": "javascript:alert(1)", "title": "Unsafe link"}]},
            {"link_fix": [{"from": "https://example.test/a", "to": "https://evil.example/b"}]},
            {"page_rules": {"/a?currency=eur": {"title": "Bad parameter page"}}},
            {"page_rules": {"/a/../admin": {"title": "Bad traversal page"}}},
            {"page_rules": {"//evil.example": {"title": "Bad absolute page"}}},
            {"page_rules": {"/a%2fadmin": {"title": "Bad encoded page"}}},
            {"title": "x" * 121},
            {"jsonld": '{"@context":"https://evil.example","@type":"Organization"}'},
        ]
        for value in bad_rules:
            with self.subTest(value=value), self.assertRaises(RulesError):
                validate_rules(value, self.config)

    def test_approved_article_has_fixed_same_origin_guides_url_and_withdrawal_wins(self):
        article = {"url": "https://example.test/guides/wreck-diving", "title": "Wreck diving facts", "description": "A factual description", "body": "Only approved factual article body.", "published_at": "2026-11-07"}
        result = validate_rules({"articles": {"wreck-diving": article}}, self.config)
        self.assertIn("wreck-diving", result["articles"])
        removed = validate_rules({"articles": {"wreck-diving": article}, "withdrawn_articles": ["wreck-diving"]}, self.config)
        self.assertEqual(removed["articles"], {})
        for bad_url in ["https://evil.example/guides/wreck-diving", "https://example.test/admin/wreck-diving", "https://example.test/guides/wreck-diving?preview=1"]:
            with self.subTest(url=bad_url), self.assertRaises(RulesError):
                validate_rules({"articles": {"wreck-diving": {**article, "url": bad_url}}}, self.config)


@override_settings(TOURFECTO_SEO=BASE_CONFIG)
class TransportAndCacheTests(SimpleTestCase):
    def setUp(self):
        cache.clear()
        self.config = get_config()

    def seed(self, rules=None, age=0):
        snapshot = {"site_url": BASE_CONFIG["SITE_URL"], "fetched_at": time.time() - age,
                    "rules": rules or {"title": "Existing approved homepage title", "articles": {}}}
        cache.set(cache_key(self.config), snapshot, timeout=None)
        return snapshot

    def test_fetch_uses_verified_https_timeout_and_fixed_site_bound_query(self):
        with patch("tourfecto_connector.rules.build_opener") as factory:
            factory.return_value.open.return_value = response_for({"title": "Approved diving holiday title", "articles": {}})
            snapshot = refresh_rules()
        args = factory.call_args.args
        https = next(handler for handler in args if handler.__class__.__name__ == "HTTPSHandler")
        self.assertTrue(https._context.check_hostname)
        self.assertEqual(https._context.verify_mode, ssl.CERT_REQUIRED)
        request = factory.return_value.open.call_args.args[0]
        query = parse_qs(urlsplit(request.full_url).query)
        self.assertEqual(query["site"], ["https://example.test"])
        self.assertEqual(query["token"], [BASE_CONFIG["TOKEN"]])
        self.assertEqual(query["cv"], ["4"])
        self.assertEqual(factory.return_value.open.call_args.kwargs["timeout"], 5)
        self.assertEqual(read_snapshot()["rules"], snapshot["rules"])
        self.assertIsNone(NoRedirects().redirect_request(request, None, 302, "redirect", {}, "https://evil.example/"))

    def test_failed_fetch_keeps_last_good_without_extending_freshness(self):
        before = self.seed(age=30)
        for error in [URLError("contains secret URL"), HTTPError("https://secret.example", 302, "Redirect", {}, None)]:
            with self.subTest(error=type(error).__name__), patch("tourfecto_connector.rules.build_opener") as factory:
                factory.return_value.open.side_effect = error
                with self.assertRaises(RulesError) as failure:
                    refresh_rules()
                self.assertNotIn("secret", str(failure.exception))
            self.assertEqual(read_snapshot()["fetched_at"], before["fetched_at"])
            self.assertEqual(read_snapshot()["rules"], before["rules"])

    def test_invalid_json_html_oversize_and_bad_rules_do_not_replace_last_good(self):
        before = self.seed()
        cases = [
            Response(b"not JSON"), Response(b"{}", content_type="text/html"),
            Response(b"x" * 2000001), response_for({"canonical": "https://evil.example"}),
            Response(b'{"success":true,"data":{"rules":{"title":NaN}}}'),
            Response(b'{"success":true,"data":{}}'), Response(b"{}", status=503),
        ]
        for response in cases:
            with self.subTest(status=response.status, content_type=response.headers["Content-Type"]), patch("tourfecto_connector.rules.build_opener") as factory:
                factory.return_value.open.return_value = response
                with self.assertRaises(RulesError):
                    refresh_rules()
            self.assertEqual(read_snapshot()["fetched_at"], before["fetched_at"])
            self.assertEqual(read_snapshot()["rules"], before["rules"])

    def test_expiry_future_timestamps_and_other_site_snapshots_are_rejected(self):
        self.seed(age=901)
        self.assertIsNone(read_snapshot())
        self.seed(age=-5)
        self.assertIsNone(read_snapshot())
        snapshot = self.seed()
        snapshot["site_url"] = "https://other.example.test"
        cache.set(cache_key(self.config), snapshot, timeout=None)
        self.assertIsNone(read_snapshot())

    def test_fresh_explicit_empty_rules_remove_previous_approved_inventory(self):
        self.seed({"title": "Old approved title", "articles": {"old": {"title": "Old"}}})
        with patch("tourfecto_connector.rules.build_opener") as factory:
            factory.return_value.open.return_value = response_for([])
            refresh_rules()
        result = read_snapshot()["rules"]
        self.assertNotIn("title", result)
        self.assertEqual(result["articles"], {})
        self.assertEqual(result["page_rules"], {})
