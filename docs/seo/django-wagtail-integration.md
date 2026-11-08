# Django and Wagtail integration

The Django connector applies reviewed SEO changes in the site's server-generated HTML. It also serves approved articles on an explicitly installed `/guides/` route, using templates supplied by the site developer. It does not create or edit Wagtail page records.

## Available functions

| Function | Integration |
| --- | --- |
| Public-page audit, research and recommendations | Existing SEO Expert; no customer connector required to read public pages |
| Approved titles, descriptions, language, viewport and structured data | Django response middleware, using locally cached platform rules |
| Approved related links and link repairs | Public HTML only; forms and operational pages are excluded |
| Approved articles, revisions and withdrawal | Explicit guides URL include and site templates; enable publishing after installation checks |
| Search and traffic measurement | Existing Search Console/Analytics integration and its actual permissions |
| AI answer visibility measurements | Existing configured providers and measured samples; not a guarantee of citations |

The connector keeps the protocol used by the existing PHP and WordPress connectors. A public connector marker indicates observed server-side integration. It does not prove CMS administrator authentication, completed publication, Google indexing or improved rankings. The platform checks public content after application and retains pending verification separately.

## Download and installation

1. Select the intended website in SEO Expert. Download the **Django / Wagtail** package from the editing connector card. The authenticated endpoint is `GET /api/website-optimizer/edge/django-connector?website_id=ID`; the signed-in user must own that website.
2. Give the private archive to the site's developer. It includes production package files, checksums, installation instructions and website-specific example settings. Its token reads only that site's edge rules. Keep the settings outside the public web root and out of browser scripts, templates, support logs and public repositories.
3. Follow the packaged README to install the package in the site's Python environment, configure Django middleware and a shared persistent cache, and run the Django deployment checks.
4. Run `python manage.py tourfecto_refresh` once, then schedule it every minute under the application's own environment. Web requests read the local cache; they do not contact Tourfecto. Configure monitoring for failed refresh jobs. A missing or expired snapshot leaves the site's original pages unchanged.
5. Start with metadata only. Approve one factual change, refresh the connector, read the public page source, and run **Check connection** and the task's verification in SEO Expert. Test a rollback in the same way.
6. For articles, first confirm `/guides/` is free. Install the documented URL include before Wagtail's catch-all router, create the article and index templates using the site's own layout, and explicitly enable guides. Do not replace an existing native guides section. Verify a reviewed article, internal discovery, its sitemap entry, a revision and withdrawal before enabling unattended approved work.

The generated archive starts with `GUIDES_ENABLED` set to `false`. A Django connector without the guides capability may edit eligible public metadata but cannot automatically publish articles. SEO Expert explains the missing setup instead of reporting publication as successful.

## Forms and customer sessions

This integration runs inside Django, rather than sending the whole site through a separate HTML proxy. Its middleware skips non-public responses, operational routes, authenticated sessions and state-changing requests. Anonymous CSRF cookies are preserved so a public contact page can keep its normal form behavior. It does not submit bookings, modify login, rewrite POST bodies or replace the site's access controls.

Test the actual site's contact forms, booking and checkout flow, sessions, cookies, redirects, caching, compression and native structured data on staging. Template blocks and cache configuration differ between sites; passing package tests does not establish that installation has been completed on a customer's live website.

## Updates and recovery

Deploy the PHP platform changes, generated classmap and connector package sources together. The Django adapter introduces no new database tables or Google/Meta OAuth configuration. Existing WordPress and PHP downloads remain available.

This release also fixes two schema prerequisites exposed by the current pricing catalog. Apply `database/migrations/2026_10_10_000001_subscription_plan_website_limit.sql` before the dependent pricing migrations: it adds the missing `subscription_plans.websites_limit` column only when absent, leaving an existing column and its configured values untouched. Its filename restores the missing dependency before the October catalog updates in fresh installations.

The old `subscriptions.plan_name` ENUM also rejects paid plan keys such as `content-lite`. Apply `database/migrations/2026_11_08_000003_pricing_v4_subscription_plan_names.sql` through the normal database deployment process before accepting those subscriptions. It widens the legacy column while retaining existing values, defaults, nullability, collation and indexes; existing wider VARCHAR columns are left intact. These schema repairs do not change catalog prices or enable the closed phase-two chat/ads plans. Tests apply migrations only to isolated test databases; production deployment remains a separate operator step.

Connector refresh validates bounded JSON over verified HTTPS and retains the last valid snapshot only for the configured stale interval. Fresh empty inventories remove old article publications and rules. Withdrawal and rollback become visible after refresh and any site/CDN cache invalidation; inspect the actual page rather than assuming a saved database task is already live.

To disable the customer adapter, remove its middleware and optional URL include through the site's normal deployment process. Existing Wagtail pages and records are not deleted by this connector.

## Validation

Run the Python test suite and the real Wagtail integration test as described in `connectors/django/README.md`. The dedicated GitHub workflow also generates a payload through the actual PHP `EdgeRules::rulesFor()` exporter and consumes it with Django, so changes to the shared protocol are checked across both languages.

The platform's PHPUnit suite checks website ownership, private archive contents, deterministic ZIP output and publishing capability gates. Production installation still requires the site's deployment access and a real end-to-end connection check.
