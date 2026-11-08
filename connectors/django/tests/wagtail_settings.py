from .settings import *

INSTALLED_APPS = [
    "tourfecto_connector", "tests.wagtail_app.apps.ConnectorTestPagesConfig",
    "wagtail.contrib.forms", "wagtail.contrib.redirects", "wagtail.embeds", "wagtail.sites",
    "wagtail.users", "wagtail.snippets", "wagtail.documents", "wagtail.images", "wagtail.search",
    "wagtail.admin", "wagtail", "modelcluster", "taggit", "django.contrib.auth",
    "django.contrib.contenttypes", "django.contrib.sessions", "django.contrib.messages", "django.contrib.staticfiles",
]
MIDDLEWARE = [
    "tourfecto_connector.middleware.TourfectoSeoMiddleware",
    "django.contrib.sessions.middleware.SessionMiddleware", "django.middleware.csrf.CsrfViewMiddleware",
    "django.contrib.auth.middleware.AuthenticationMiddleware", "django.contrib.messages.middleware.MessageMiddleware",
    "wagtail.contrib.redirects.middleware.RedirectMiddleware",
]
ROOT_URLCONF = "tests.wagtail_urls"
WAGTAIL_SITE_NAME = "Connector compatibility test"
WAGTAILADMIN_BASE_URL = "https://example.test"
WAGTAILSEARCH_BACKENDS = {"default": {"BACKEND": "wagtail.search.backends.database"}}
STATIC_URL = "/static/"
TOURFECTO_SEO = {
    **TOURFECTO_SEO,
    "GUIDES_ENABLED": True,
    "ARTICLE_TEMPLATE": "guide-article.html",
    "INDEX_TEMPLATE": "guide-index.html",
}
