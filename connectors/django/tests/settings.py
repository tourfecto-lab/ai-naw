SECRET_KEY = "tourfecto-connector-test-only-key"
DEBUG = False
ALLOWED_HOSTS = ["example.test", "testserver"]
ROOT_URLCONF = "tests.urls"
INSTALLED_APPS = ["tourfecto_connector"]
MIDDLEWARE = [
    "tourfecto_connector.middleware.TourfectoSeoMiddleware",
    "django.contrib.sessions.middleware.SessionMiddleware",
    "django.middleware.csrf.CsrfViewMiddleware",
]
SESSION_ENGINE = "django.contrib.sessions.backends.signed_cookies"
CACHES = {"default": {"BACKEND": "django.core.cache.backends.locmem.LocMemCache"}}
TEMPLATES = [{"BACKEND": "django.template.backends.django.DjangoTemplates", "APP_DIRS": True,
              "DIRS": [__import__("pathlib").Path(__file__).parent / "templates"]}]
DATABASES = {"default": {"ENGINE": "django.db.backends.sqlite3", "NAME": ":memory:"}}
USE_TZ = True
DEFAULT_CHARSET = "utf-8"

TOURFECTO_SEO = {
    "SITE_URL": "https://example.test",
    "RULES_URL": "https://platform.example/index.php?__tf_api=%2Fapi%2Fedge%2Frules",
    "TOKEN": "1." + "a" * 32,
    "CACHE_ALIAS": "default",
    "MAX_STALE_SECONDS": 900,
    "GUIDES_ENABLED": False,
    "ARTICLE_TEMPLATE": "",
    "INDEX_TEMPLATE": "",
}

# Tests share one process; production requires a real shared cache backend.
SILENCED_SYSTEM_CHECKS = ["tourfecto.E003"]
