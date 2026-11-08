from tests import bootstrap  # Configure Django before importing connector modules.
import tempfile
from django.test import SimpleTestCase, override_settings
from tourfecto_connector.checks import connector_checks
from tests.constants import BASE_CONFIG


OWN = "tourfecto_connector.middleware.TourfectoSeoMiddleware"
CSRF = "django.middleware.csrf.CsrfViewMiddleware"
GZIP = "django.middleware.gzip.GZipMiddleware"
CONDITIONAL = "django.middleware.http.ConditionalGetMiddleware"


@override_settings(TOURFECTO_SEO=BASE_CONFIG)
class DeploymentCheckTests(SimpleTestCase):
    def ids(self):
        return {problem.id for problem in connector_checks(None)}

    def test_management_refresh_requires_a_shared_cache(self):
        self.assertIn("tourfecto.E003", self.ids())
        for backend in ("django.core.cache.backends.locmem.LocMemCache", "django.core.cache.backends.dummy.DummyCache"):
            with self.subTest(backend=backend), override_settings(CACHES={"default": {"BACKEND": backend}}):
                self.assertIn("tourfecto.E003", self.ids())
        with tempfile.TemporaryDirectory() as directory, override_settings(CACHES={"default": {"BACKEND": "django.core.cache.backends.filebased.FileBasedCache", "LOCATION": directory}}):
            self.assertNotIn("tourfecto.E003", self.ids())

    def test_response_guard_and_compression_validator_order_is_checked(self):
        cases = [([], "tourfecto.E002"), ([CSRF, OWN], "tourfecto.E004"),
                 ([OWN, GZIP], "tourfecto.E005"), ([OWN, CONDITIONAL], "tourfecto.E005")]
        for chain, error in cases:
            with self.subTest(chain=chain), override_settings(MIDDLEWARE=chain):
                self.assertIn(error, self.ids())
        with override_settings(MIDDLEWARE=[GZIP, CONDITIONAL, OWN, CSRF]):
            self.assertNotIn("tourfecto.E004", self.ids())
            self.assertNotIn("tourfecto.E005", self.ids())

    def test_enabled_guides_require_mount_and_native_templates(self):
        with override_settings(TOURFECTO_SEO={**BASE_CONFIG, "GUIDES_ENABLED": True}):
            self.assertIn("tourfecto.E007", self.ids())

    def test_bad_configuration_or_missing_cache_has_actionable_check(self):
        with override_settings(TOURFECTO_SEO={**BASE_CONFIG, "TOKEN": "invalid"}):
            self.assertIn("tourfecto.E001", self.ids())
        with override_settings(TOURFECTO_SEO={**BASE_CONFIG, "CACHE_ALIAS": "missing"}):
            self.assertIn("tourfecto.E006", self.ids())
