from tests import bootstrap  # Configure Django before importing connector modules.
import time
from types import SimpleNamespace
from unittest.mock import patch

from django.conf import settings
from django.core.cache import cache
from django.http import HttpResponse, HttpResponseRedirect, StreamingHttpResponse
from django.middleware.http import ConditionalGetMiddleware
from django.test import Client, RequestFactory, SimpleTestCase, override_settings

from tourfecto_connector.conf import get_config
from tourfecto_connector.middleware import TourfectoSeoMiddleware
from tourfecto_connector.rules import cache_key
from tests.urls import HTML


from tests.constants import BASE_CONFIG


@override_settings(TOURFECTO_SEO=BASE_CONFIG)
class MiddlewareTests(SimpleTestCase):
    def setUp(self):
        cache.clear()
        self.factory = RequestFactory()
        self.install({"page_rules": {"/public": {"title": "Approved public page title"}}, "title": "Approved homepage title", "articles": {}})

    def install(self, rules, age=0):
        cache.set(cache_key(get_config()), {"rules": rules, "site_url": BASE_CONFIG["SITE_URL"], "fetched_at": time.time() - age}, timeout=None)

    def request(self, path="/public/", method="get", **kwargs):
        request = getattr(self.factory, method)(path, secure=True, HTTP_HOST="example.test", **kwargs)
        request.user = SimpleNamespace(is_authenticated=False)
        return request

    def apply(self, request=None, response=None):
        response = HttpResponse(HTML) if response is None else response
        return TourfectoSeoMiddleware(lambda req: response)(request or self.request())

    def test_anonymous_public_response_changes_without_network_or_form_mutation(self):
        response = HttpResponse(HTML, headers={"Cache-Control": "public, max-age=60", "Vary": "Accept-Language"})
        with patch("urllib.request.OpenerDirector.open", side_effect=AssertionError("visitor path attempted network")):
            result = self.apply(response=response)
        self.assertIn(b"Approved public page title", result.content)
        self.assertIn(b'value="UNCHANGED_CSRF"', result.content)
        self.assertIn(b'action="/submit/"', result.content)
        self.assertEqual(result["Cache-Control"], "public, max-age=60")
        self.assertEqual(result["Vary"], "Accept-Language")

    def test_request_methods_and_authenticated_users_are_untouched(self):
        for method in ["post", "put", "patch", "delete", "options"]:
            with self.subTest(method=method):
                self.assertEqual(self.apply(self.request(method=method)).content.decode(), HTML)
        request = self.request()
        request.user = SimpleNamespace(is_authenticated=True)
        self.assertEqual(self.apply(request).content.decode(), HTML)

    def test_session_or_unknown_cookie_skips_but_csrf_cookie_is_preserved(self):
        for name in [settings.SESSION_COOKIE_NAME, "shopping_cart", "unknown_personalization"]:
            with self.subTest(cookie=name):
                request = self.request()
                request.COOKIES[name] = "private-value"
                self.assertEqual(self.apply(request).content.decode(), HTML)
        request = self.request()
        request.COOKIES[settings.CSRF_COOKIE_NAME] = "a" * 32
        result = self.apply(request)
        self.assertIn(b"Approved public page title", result.content)
        self.assertEqual(request.COOKIES[settings.CSRF_COOKIE_NAME], "a" * 32)

    def test_response_cookies_are_not_lost_or_rewritten(self):
        response = HttpResponse(HTML)
        response.set_cookie("cart", "existing-private-value", httponly=True)
        result = self.apply(response=response)
        self.assertEqual(result.content.decode(), HTML)
        self.assertEqual(result.cookies["cart"].value, "existing-private-value")
        self.assertTrue(result.cookies["cart"]["httponly"])
        csrf_response = HttpResponse(HTML)
        csrf_response.set_cookie(settings.CSRF_COOKIE_NAME, "a" * 32)
        csrf_result = self.apply(response=csrf_response)
        self.assertEqual(csrf_result.cookies[settings.CSRF_COOKIE_NAME].value, "a" * 32)

    def test_private_no_store_noindex_and_wrong_content_type_are_untouched(self):
        responses = [
            HttpResponse(HTML, headers={"Cache-Control": "private, max-age=60"}),
            HttpResponse(HTML, headers={"Cache-Control": "no-store"}),
            HttpResponse(HTML, headers={"X-Robots-Tag": "noindex, nofollow"}),
            HttpResponse(HTML.replace("</head>", '<meta name="robots" content="noindex"></head>')),
            HttpResponse(HTML, content_type="application/json"),
            HttpResponse(HTML, headers={"Content-Encoding": "gzip"}),
            HttpResponse(HTML, headers={"ETag": '"native-etag"'}),
            HttpResponse(HTML, headers={"Last-Modified": "Sat, 07 Nov 2026 00:00:00 GMT"}),
            HttpResponse(HTML, status=404),
        ]
        for response in responses:
            with self.subTest(headers=dict(response.headers), status=response.status_code):
                original = response.content
                self.assertEqual(self.apply(response=response).content, original)

    def test_operational_paths_and_parameter_specific_pages_are_untouched(self):
        for path in ["/admin/", "/accounts/login/", "/checkout/", "/bookings/", "/public/?currency=eur"]:
            with self.subTest(path=path):
                self.install({"page_rules": {path.rstrip("/"): {"title": "Unwanted operational change"}}, "articles": {}})
                self.assertEqual(self.apply(self.request(path)).content.decode(), HTML)

    def test_other_host_stream_and_redirect_are_untouched(self):
        request = self.factory.get("/public/", secure=True, HTTP_HOST="other.example.test")
        request.user = SimpleNamespace(is_authenticated=False)
        self.assertEqual(self.apply(request).content.decode(), HTML)
        streamed = StreamingHttpResponse([HTML], content_type="text/html")
        self.assertIs(self.apply(response=streamed), streamed)
        redirect = HttpResponseRedirect("/booking-confirmation/")
        result = self.apply(response=redirect)
        self.assertEqual(result.status_code, 302)
        self.assertEqual(result["Location"], "/booking-confirmation/")

    def test_absent_or_expired_snapshot_is_fail_open_for_native_pages(self):
        cache.clear()
        self.assertEqual(self.apply().content.decode(), HTML)
        self.install({"page_rules": {"/public": {"title": "Expired approved title"}}, "articles": {}}, age=901)
        self.assertEqual(self.apply().content.decode(), HTML)

    def test_fresh_empty_snapshot_rolls_back_previous_modification(self):
        self.assertIn(b"Approved public page title", self.apply().content)
        self.install({"articles": {}})
        result = self.apply()
        self.assertIn(b"Original page title", result.content)
        self.assertNotIn(b"Approved public page title", result.content)

    def test_real_csrf_form_submission_still_validates_and_rejects_missing_token(self):
        client = Client(enforce_csrf_checks=True, HTTP_HOST="example.test")
        response = client.get("/contact/", secure=True)
        self.assertEqual(response.status_code, 200)
        csrf_cookie = client.cookies[settings.CSRF_COOKIE_NAME].value
        accepted = client.post("/contact/", {"name": "Alice", "csrfmiddlewaretoken": csrf_cookie}, secure=True, HTTP_ORIGIN="https://example.test")
        self.assertEqual(accepted.status_code, 200)
        self.assertEqual(accepted.content, b"submitted:Alice")
        rejected = client.post("/contact/", {"name": "Alice"}, secure=True, HTTP_ORIGIN="https://example.test")
        self.assertEqual(rejected.status_code, 403)

    def test_head_does_not_gain_a_body(self):
        response = Client(HTTP_HOST="example.test").head("/public/", secure=True)
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.content, b"")

    def test_conditional_get_validators_describe_the_transformed_response(self):
        chain = ConditionalGetMiddleware(TourfectoSeoMiddleware(lambda request: HttpResponse(HTML)))
        first = chain(self.request())
        self.assertEqual(first.status_code, 200)
        self.assertIn(b"Approved public page title", first.content)
        approved_etag = first["ETag"]
        unchanged = chain(self.request(HTTP_IF_NONE_MATCH=approved_etag))
        self.assertEqual(unchanged.status_code, 304)
        self.assertEqual(unchanged.content, b"")
        native = ConditionalGetMiddleware(lambda request: HttpResponse(HTML))(self.request())
        changed = chain(self.request(HTTP_IF_NONE_MATCH=native["ETag"]))
        self.assertEqual(changed.status_code, 200)
        self.assertIn(b"Approved public page title", changed.content)
        self.assertNotEqual(changed["ETag"], native["ETag"])

    def test_cache_backend_failure_does_not_break_native_pages(self):
        with patch("django.core.cache.backends.locmem.LocMemCache.get", side_effect=RuntimeError("secret backend connection details")):
            response = self.apply()
        self.assertEqual(response.status_code, 200)
        self.assertEqual(response.content.decode(), HTML)
