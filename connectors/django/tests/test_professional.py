from tests import bootstrap
import hashlib
import hmac
import io
import json
import time
from datetime import datetime, timezone
from unittest.mock import patch
from urllib.error import HTTPError

from django.test import SimpleTestCase, override_settings
from tourfecto_connector.conf import get_config
from tourfecto_connector.html import transform_html
from tourfecto_connector.outcomes import OutcomeDeliveryError, send_event, signed_request
from tourfecto_connector.rules import RulesError, validate_rules
from tests.constants import BASE_CONFIG

OUTCOMES = {"ENABLED": True, "WEBSITE_ID": 12, "KEY_ID": "b" * 16, "SECRET": "c" * 64,
            "ENDPOINT": "https://platform.example/api/seo-professional/outcomes/12"}


def event(**change):
    return {"event_id": "event_1234", "object_id": "booking_1234", "type": "inquiry",
            "occurred_at": datetime.now(timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ"), **change}


@override_settings(TOURFECTO_OUTCOMES=OUTCOMES)
class OutcomeSigningTests(SimpleTestCase):
    def test_request_is_private_post_with_site_body_and_time_binding(self):
        now = int(time.time())
        request = signed_request(event(), now=now)
        self.assertEqual(request.method, "POST")
        self.assertEqual(request.full_url, OUTCOMES["ENDPOINT"])
        message = "v1\n12\n" + "b" * 16 + "\n" + str(now) + "\n" + hashlib.sha256(request.data).hexdigest()
        self.assertEqual(request.get_header("X-tourfecto-signature"), hmac.new(("c" * 64).encode(), message.encode(), hashlib.sha256).hexdigest())
        self.assertNotIn(b"cccccccc", request.data)
        self.assertEqual(json.loads(request.data)["event_id"], "event_1234")
        self.assertNotEqual(request.get_header("X-tourfecto-signature"), signed_request(event(type="booking"), now=now).get_header("X-tourfecto-signature"))

    def test_pii_float_money_and_missing_consent_are_rejected_before_network(self):
        bad = [event(email="person@example.test"), event(page_url="https://example.test/trip"),
               event(type="payment", payment_id="payment_123", currency="USD", amount_minor=1.5),
               event(type="payment", payment_id="payment_123", currency="usd", amount_minor=100),
               event(type="payment", payment_id="payment_123", currency="USD", amount_minor=True),
               event(currency="USD"), event(occurred_at="2026-02-30T00:00:00Z"),
               event(page_url="https://example.test/trip?email=private", tracking_consent=True)]
        for value in bad:
            with self.subTest(value=value), self.assertRaises(OutcomeDeliveryError):
                signed_request(value)
        for change in [{"ENABLED": False}, {"ENDPOINT": "https://platform.example/api/seo-professional/outcomes/13"}]:
            with override_settings(TOURFECTO_OUTCOMES={**OUTCOMES, **change}), self.assertRaises(OutcomeDeliveryError):
                signed_request(event())

    def test_acknowledgements_and_redirects_never_silently_drop_outbox_events(self):
        for body in [{"success": True, "data": {"received": True, "duplicate": True}},
                     {"success": False}, [], {"success": True, "data": []}, {"success": True, "data": {"received": False}}]:
            response = io.BytesIO(json.dumps(body).encode())
            response.status = 200
            with patch("tourfecto_connector.outcomes.build_opener") as opener:
                opener.return_value.open.return_value = response
                if isinstance(body, dict) and body.get("data", {}) == {"received": True, "duplicate": True}:
                    self.assertEqual(send_event(event()), {"received": True, "duplicate": True})
                else:
                    with self.assertRaises(OutcomeDeliveryError):
                        send_event(event())
                self.assertEqual(opener.return_value.open.call_count, 1)
        with patch("tourfecto_connector.outcomes.build_opener") as opener:
            opener.return_value.open.side_effect = HTTPError(OUTCOMES["ENDPOINT"], 302, "redirect", {}, None)
            with self.assertRaises(OutcomeDeliveryError):
                send_event(event())
            self.assertEqual(opener.return_value.open.call_count, 1)


@override_settings(TOURFECTO_SEO=BASE_CONFIG)
class InternationalDeliveryTests(SimpleTestCase):
    def rules(self, mapping=None, replace=False):
        value = {"hreflang": mapping or {"en-GB": "https://example.test/uk", "en-US": "https://example.test/us"}, "hreflang_replace": replace}
        return validate_rules({"page_rules": {"/uk": value}}, get_config())["page_rules"]["/uk"]

    def test_only_explicit_distinct_same_site_versions_are_accepted(self):
        self.assertEqual(len(self.rules()["hreflang"]), 2)
        invalid = [
            {"en-US": "https://example.test/us", "de": "https://other.example/de"},
            {"en-US": "https://example.test/us", "en-us": "https://example.test/uk"},
            {"en": "https://example.test/shared", "de": "https://example.test/shared"},
            {"en": "https://example.test/en", "x-default": "https://example.test/"},
            {"en_US": "https://example.test/us", "de": "https://example.test/de"},
            {"en": "https://example.test/en?person=private", "de": "https://example.test/de"},
        ]
        for mapping in invalid:
            with self.subTest(mapping=mapping), self.assertRaises(RulesError):
                self.rules(mapping)

    def test_native_conflicts_need_approval_and_withdrawal_removes_only_owned_tags(self):
        source = '<html><head><link rel="canonical" href="https://example.test/uk"><link rel="alternate" hreflang="en-GB" href="https://example.test/old"><link rel="alternate" hreflang="fr" href="https://example.test/fr"></head><body>Native content</body></html>'
        safe = transform_html(source, self.rules(), site_url="https://example.test")
        self.assertIn('href="https://example.test/old"', safe)
        self.assertNotIn('data-tourfecto-alternate', safe)
        applied = transform_html(source, self.rules(replace=True), site_url="https://example.test")
        self.assertNotIn('href="https://example.test/old"', applied)
        self.assertEqual(applied.count('data-tourfecto-alternate="1"'), 2)
        self.assertIn('hreflang="fr"', applied)
        self.assertIn('rel="canonical"', applied)
        twice = transform_html(applied, self.rules(replace=True), site_url="https://example.test")
        self.assertEqual(twice.count('data-tourfecto-alternate="1"'), 2)
        withdrawn = transform_html(twice, {}, site_url="https://example.test")
        self.assertNotIn('data-tourfecto-alternate', withdrawn)
        self.assertIn('hreflang="fr"', withdrawn)
        self.assertIn('Native content', withdrawn)

    def test_commented_script_and_style_link_examples_are_preserved(self):
        example = '<link rel="alternate" hreflang="en-GB" href="https://example.test/example">'
        source = '<html><head><!--' + example + '--><script type="text/plain">' + example + '</script><style>/*' + example + '*/</style></head><body>Native</body></html>'
        result = transform_html(source, self.rules(replace=True), site_url="https://example.test")
        self.assertEqual(result.count(example), 3)
        self.assertEqual(result.count('data-tourfecto-alternate="1"'), 2)
