# Tourfecto connector for Django and Wagtail

This package applies **already approved** Tourfecto SEO/AEO/GEO rules inside
Django's server response. It also serves approved virtual guides under the
customer's own domain when the site developer explicitly enables that feature.
It does not edit Wagtail's database, replace its editor, proxy bookings, expose a
publishing API, or execute remotely supplied Python/JavaScript.

Production baseline: Python 3.10+ and Django 5.2 LTS. Wagtail is optional; the
integration uses Django middleware, templates and an explicit URL include.
Use versions of Django/Wagtail supported by your site's dependency policy.

## Install on the customer website

1. Install the downloaded source in the website's existing virtual environment:

   ```sh
   python -m pip install /path/to/tourfecto-django-connector
   ```

2. Add `tourfecto_connector` to `INSTALLED_APPS`.
3. Copy the **site-specific** settings from the private download, keeping the
   read token in server-only configuration. Never publish it in HTML, a static
   JSON file, a screenshot, browser JavaScript or a public repository.
4. Add a shared cache and configure the adapter:

   ```python
   CACHES["tourfecto"] = {
       "BACKEND": "django.core.cache.backends.filebased.FileBasedCache",
       "LOCATION": "/var/lib/my-site/tourfecto-cache",
   }
   TOURFECTO_SEO = {
       "SITE_URL": "https://www.your-site.example",
       "RULES_URL": "https://your-platform.example/index.php?__tf_api=%2Fapi%2Fedge%2Frules",
       "TOKEN": "SITE-SPECIFIC-READ-TOKEN-FROM-THE-PRIVATE-DOWNLOAD",
       "CACHE_ALIAS": "tourfecto",
       "MAX_STALE_SECONDS": 900,
       "GUIDES_ENABLED": False,
       "ARTICLE_TEMPLATE": "",
       "INDEX_TEMPLATE": "",
       "ALLOWED_HOST_ALIASES": [],
   }
   ```

   Use Redis, Memcached, or a private shared FileBasedCache directory writable
   only by the website's service account. The file cache must be outside the
   public document/static/media roots. Never use an untrusted/shared-writable
   directory. The scheduler and every web worker need the same cache.
   `LocMemCache` and `DummyCache` deliberately fail deployment checks because a
   separate refresh process cannot update a worker's in-memory cache.

   Configure only the exact public website origin. If both `www.example.com`
   and `example.com` legitimately serve this same site, list the additional
   hostname in `ALLOWED_HOST_ALIASES` explicitly. This must agree with your
   redirect/canonical policy; other customer domains must never be aliases.

5. Add `tourfecto_connector.middleware.TourfectoSeoMiddleware` **before** Django's
   SessionMiddleware, CsrfViewMiddleware and AuthenticationMiddleware. Its guard
   runs after the view and sees their final cookies/session state as the response
   unwinds. If present, SecurityMiddleware, GZipMiddleware and
   ConditionalGetMiddleware must appear **before** the Tourfecto middleware so
   compression/validators are applied after HTML modifications:

   ```python
   MIDDLEWARE = [
       "django.middleware.security.SecurityMiddleware",
       # Existing GZipMiddleware / ConditionalGetMiddleware, if used, go here.
       "tourfecto_connector.middleware.TourfectoSeoMiddleware",
       "django.contrib.sessions.middleware.SessionMiddleware",
       "django.middleware.common.CommonMiddleware",
       "django.middleware.csrf.CsrfViewMiddleware",
       "django.contrib.auth.middleware.AuthenticationMiddleware",
       # Keep your other existing middleware.
   ]
   ```

   Keep the site's existing trusted-proxy and HTTPS settings. The adapter only
   works when `request.is_secure()` is true. Never blindly trust a browser's
   forwarded headers to satisfy this requirement.

6. Run `python manage.py check`, then `python manage.py tourfecto_refresh` under
   the website's service account. Schedule that same management command every
   minute in the website's existing scheduler/Cron, with its production settings
   and virtual environment. No API request runs in a visitor's request path.
   Monitor nonzero refresh exits. Initial cache absence causes existing website
   pages to remain untouched; it does not trigger a request-time download.

7. Check the raw public HTML for these non-secret markers:

   ```html
   <meta name="tourfecto-connector" content="4">
   <meta name="tourfecto-connector-platform" content="django">
   <meta name="tourfecto-connector-features" content="body links">
   ```

   Test an anonymous HTTPS page without private/no-store/noindex policy. Pages
   carrying only Django's CSRF cookie are supported and their form/token/cookie
   bytes remain untouched. Session/auth/unknown-cookie pages and operational
   paths retain the website's original response. Do not weaken those guards to
   force a marker onto a private or booking page.

## Optional themed guide publication

Keep `GUIDES_ENABLED=False` until the site's developer completes these steps:

1. Confirm the website does not already own `/guides/`. This package does not
   detect or replace a native Wagtail/Django namespace. An existing native route
   must stay in place; choose manual content application instead until a separate
   publication namespace is supported by both ends.
2. Mount the adapter **before Wagtail's catch-all** in the project's URLconf:

   ```python
   from django.urls import include, path
   urlpatterns = [
       # Keep existing precise native URLs in their existing order.
       path("guides/", include("tourfecto_connector.urls")),
       # ... your existing Wagtail catch-all remains last.
   ]
   ```

3. Copy the example article/index templates into the customer's project. Adapt
   their `{% extends %}` target and block names to the website's **real** base
   template. Preserve its header, footer, language, styles, CSP and navigation.
   The examples are starting points, not a universal theme installer.
   Article context is `tourfecto_article` (`title`, `description`, `url`,
   `published_at`, `body_html`, `related_links`); index context is
   `tourfecto_articles`. Keep a `data-tourfecto-guide` wrapper around the content.
   `body_html` is the adapter's escaped Markdown subset; do not render raw remote
   article strings with Django's `safe` filter.
4. Set `ARTICLE_TEMPLATE` and `INDEX_TEMPLATE` to those custom template paths,
   then `GUIDES_ENABLED=True`. Run `manage.py check` and refresh again.
5. In a staging copy, publish one factual approved guide and inspect its raw
   HTML: native theme, visible text/headings, canonical, description,
   Article/approved FAQ structured data, internal links and HTTP status.
   Test `/guides/`, `/guides/your-slug`, and `/guides/sitemap.xml`.
   Add `/guides/sitemap.xml` to the site's existing sitemap index or its normal
   search-engine submission process; the adapter also exposes a discovery link
   in eligible public HTML. It never overwrites the native sitemap.
6. Withdraw and restore that guide, refresh the cache, and check the live result
   before enabling routine publishing. Fresh withdrawals/unknown slugs return
   404. Missing, expired or unavailable cache returns 503 with noindex/no-store;
   an outage must not be reported as proof of content removal.

Only configured guide support advertises the `guides` capability and
`tourfecto-guide-layout=configured`. A generated guide also checks the actual
rendered document before claiming the configured layout. The platform separately
verifies published HTML; installing the package alone is not publication proof.

## Application and rollback boundaries

- Exact path rules can change approved title, description, viewport, language,
  canonical, Open Graph, JSON-LD, related links and repaired links. Global rules
  apply only to the homepage. Slash-equivalent page rule entries merge per field.
- Existing third-party JSON-LD/scripts are preserved. Only this adapter's owned
  schema/marker blocks are replaced. Article text is escaped and only a small
  Markdown subset becomes HTML. Forms and their links/tokens are never rewritten.
- POST/other unsafe methods, authentication, sessions, unknown cookies, private
  or no-store pages, noindex content, streaming/compressed/non-HTML/non-200
  responses and operational paths are skipped. Add application-specific routes
  to `EXCLUDED_PATHS`; never remove core operational exclusions casually.
- Native response cookies, CSRF, redirects, statuses and cache policy are
  retained. Content-Length is recalculated only if the body changes. Existing
  view-generated ETag/Last-Modified responses are left alone; use outer
  ConditionalGetMiddleware when validators should cover transformed content.
- The package does not edit robots.txt, redirects, HSTS, native sitemaps,
  Wagtail model fields, booking flows or checkout. Such work stays with the site
  developer and its existing review/deployment process.
- A fresh empty rules inventory removes overlays and virtual publications.
  Failed downloads do not overwrite a good cache; the last valid rules are
  usable only up to `MAX_STALE_SECONDS` (60–3600 seconds; default 900). Changes
  and rollback become observable after the next successful scheduled refresh,
  not immediately when a dashboard button is clicked.
- TLS verification is mandatory. Redirects, non-JSON, malformed, oversized,
  cross-site, non-success or invalid rules are rejected. Deployment settings are
  trusted server configuration; never expose an endpoint that lets visitors edit
  RULES_URL, SITE_URL or TOKEN. Do not print the full settings or upstream URLs.

## Development checks

```sh
DJANGO_SETTINGS_MODULE=tests.settings PYTHONPATH=. python -m unittest discover -s tests -t .
DJANGO_SETTINGS_MODULE=tests.wagtail_settings PYTHONPATH=. python -m django test tests.wagtail_smoke -v2
```

The first suite uses real Django middleware/client requests with a test-only
in-process cache. The separate Wagtail suite uses a real Page, native theme,
SQLite and catch-all routing. Tests must not contact a customer website or a
production Tourfecto API.

## International versions (1.1.0)

The `international` feature applies explicit, source-verified and approved
per-page hreflang maps from Tourfecto. It does not generate translated URLs or
change canonicals. Native alternate conflicts are retained unless the exact
map was approved for replacement. After `tourfecto_refresh`, verify the public
pages from the Tourfecto locale panel. Approval alone is not delivery evidence.
Removing the map removes connector-owned alternate tags on fresh responses;
clear any upstream full-page cache as part of rollback.

## Optional backend outcome receipts (1.1.0)

This is a separate, default-off server integration for your booking application.
The site developer must wire confirmed business events into a **durable outbox**
inside the same database transaction as the inquiry/booking/payment. The package
does not create that outbox or hook checkout automatically. Send asynchronously
after commit, in booking/payment order, retaining the immutable event until
acknowledged. Retry with backoff, the same event ID and body, and a fresh request
timestamp. Never put the signing secret in visitor HTML or JavaScript.

```python
import os

TOURFECTO_OUTCOMES = {
    "ENABLED": False,  # Set True after server integration and staging verification.
    "WEBSITE_ID": 123,
    "ENDPOINT": "https://your-platform.example/api/seo-professional/outcomes/123",
    "KEY_ID": os.environ.get("TOURFECTO_OUTCOME_KEY_ID", ""),
    "SECRET": os.environ.get("TOURFECTO_OUTCOME_SECRET", ""),
}
```

Generate credentials once in the selected site's outcome panel. These are
separate from the SEO read token. In your outbox worker:

```python
from tourfecto_connector.outcomes import OutcomeDeliveryError, send_event

# This payload must already be durably stored, with opaque IDs and a real UTC time.
# USD 125.00 uses 12500 integer minor units. Preserve the same payload on retry.
try:
    acknowledgement = send_event(stored_event_payload)
except OutcomeDeliveryError:
    # Leave the outbox row pending, retry with backoff, and alert after repeated failures.
    pass
else:
    if acknowledgement["received"]:
        mark_outbox_row_delivered()
```

Allowed event types are `inquiry`, `booking`, `payment`, `refund`, `cancel`.
Only payment/refund events carry `payment_id`, `amount_minor`, `currency`.
Use opaque identifiers of 8–100 ASCII letters/digits/underscore/hyphen; do not
send names, phone numbers, email addresses, or raw customer data. Event times
use `YYYY-MM-DDTHH:MM:SSZ`. Refunds must reference the same payment, object and
currency and cannot exceed the paid amount. A cancellation does not refund money.

Page/channel attribution is optional and requires explicit first-party consent:
`tracking_consent=True`, a same-site `page_url` without query data, and a
`channel` of `organic`, `direct`, `referral`, or `unknown`. The platform validates
the website identity again. Channels are reported by your backend; they are not
independent proof of organic traffic or SEO causality. Silence does not prove
zero bookings or complete tracking. No external traffic is sent from middleware.
