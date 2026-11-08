"""Exercise real PHP edge payloads through the Django adapter, without network or a live site."""
import io
import json
import os
from email.message import Message
from pathlib import Path
import sys
from unittest.mock import patch

ROOT = Path(__file__).resolve().parent.parent
sys.path.insert(0, str(ROOT / "connectors" / "django"))
os.environ.setdefault("DJANGO_SETTINGS_MODULE", "tests.settings")
import django
django.setup()

from django.conf import settings
from django.core.cache import cache
from django.http import HttpResponse
from django.test import Client, override_settings
from django.urls import include, path
from tourfecto_connector.rules import refresh_rules

FORM = '<form method="post" action="/booking/"><input name="csrfmiddlewaretoken" value="KEEP-THIS-TOKEN"><button>Inquire</button></form>'
HTML = ('<!doctype html><html lang="en"><head><title>Native trip page</title>'
        '<script type="application/ld+json">{"@context":"https://schema.org","@type":"Organization","name":"Native company"}</script>'
        '</head><body><header>Native site header</header><main>' + FORM
        + '<a href="https://trips.example/old-trip/">Trip information</a>'
        '</main><footer>Native site footer</footer></body></html>')

urlpatterns = [
    path("trips/red-sea/", lambda request: HttpResponse(HTML)),
    path("guides/", include("tourfecto_connector.urls")),
]


class RulesResponse(io.BytesIO):
    def __init__(self, payload):
        super().__init__(json.dumps(payload).encode())
        self.status = 200
        self.headers = Message()
        self.headers["Content-Type"] = "application/json"


def pull(payload):
    with patch("tourfecto_connector.rules.build_opener") as factory:
        factory.return_value.open.return_value = RulesResponse(payload)
        refresh_rules()
        assert factory.return_value.open.call_count == 1


def main():
    if len(sys.argv) != 3:
        raise SystemExit("Usage: check_django_connector_contract.py ACTIVE_JSON WITHDRAWN_JSON")
    active, withdrawn = [json.loads(Path(p).read_text()) for p in sys.argv[1:]]
    configured = {**settings.TOURFECTO_SEO, "SITE_URL": "https://trips.example", "GUIDES_ENABLED": True,
                  "ARTICLE_TEMPLATE": "guide-article.html", "INDEX_TEMPLATE": "guide-index.html"}
    with override_settings(TOURFECTO_SEO=configured, ALLOWED_HOSTS=["trips.example"], ROOT_URLCONF=__name__):
        cache.clear()
        pull(active)
        client = Client(HTTP_HOST="trips.example")
        page = client.get("/trips/red-sea/", secure=True)
        assert page.status_code == 200
        source = page.content.decode()
        assert "Red Sea Diving Trips | Example Liveaboards" in source
        assert 'hreflang="en-GB" href="https://trips.example/trips/red-sea/"' in source
        assert 'hreflang="de-DE" href="https://trips.example/de/rotes-meer/"' in source
        assert FORM in source, "A real PHP rule must preserve the native form bytes"
        assert '"name":"Native company"' in source
        assert 'href="https://trips.example/old-trip/"' not in source
        assert 'href="https://trips.example/trips/red-sea/"' in source
        assert 'href="https://trips.example/guides/red-sea-diving-guide"' in source, "Slash-equivalent page rules must merge"

        client.cookies["_ga"] = "analytics-cookie"
        guide = client.get("/guides/red-sea-diving-guide", secure=True)
        assert guide.status_code == 200, "Published public guides must work with ordinary visitor cookies"
        article = guide.content.decode()
        assert "Planning a Red Sea diving trip" in article
        assert "Native Wagtail header" in article and "Native Wagtail footer" in article
        assert 'href="https://trips.example/trips/red-sea/"' in article
        assert 'tourfecto-guide-layout' in article
        assert 'application/ld+json' in article and '"mainEntityOfPage":"https://trips.example/guides/red-sea-diving-guide"' in article
        sitemap = client.get("/guides/sitemap.xml", secure=True)
        assert sitemap.status_code == 200 and b"red-sea-diving-guide" in sitemap.content
        assert client.get("/guides/withdrawn-guide", secure=True).status_code == 404

        pull(withdrawn)
        assert client.get("/guides/red-sea-diving-guide", secure=True).status_code == 404
        assert b"red-sea-diving-guide" not in client.get("/guides/sitemap.xml", secure=True).content
        del client.cookies["_ga"]
        original = client.get("/trips/red-sea/", secure=True).content.decode()
        assert "<title>Native trip page</title>" in original, "Fresh removed rules must restore native metadata"
        assert "data-tourfecto-alternate" not in original
        assert FORM in original and '"name":"Native company"' in original
        assert "https://trips.example/guides/red-sea-diving-guide" not in original
    print("PHP/Django contract passed: metadata, forms, merged page rules, themed publication, sitemap, withdrawal and rollback")


if __name__ == "__main__":
    main()
