# SEO reliability upgrade — 7 November 2026

This change repairs the audited SEO execution and measurement paths. It also adds
reviewed article withdrawal/restoration and an optional local JavaScript crawl.
It does not deploy to production or change Meta/Google OAuth scopes, callbacks,
redirect URIs, webhook verification, app-review pages, or provider credentials.

## Repairs

- SEO proxy uses SafeHttp without fetching redirects, preserves origin status,
  MIME type, indexing headers, query strings and bytes, and rewrites successful HTML only. Legacy
  homepage metadata no longer overwrites unrelated pages.
- A/B measurements request dated GSC rows for the experiment interval. Each
  page/day is attributed once to observed stable exposure, excluding mixed days
  and three transition days. A suggested winner needs positive CTR lift and a
  reliable significant comparison. Missing data no longer selects the most-served
  title. Winner IDs must belong to the owned running experiment at write and read.
- Failed AI measurements release their own linked quota event or refund their
  linked wallet debit once. Successful measurements remain settled. A rejected
  provider no longer prevents healthy providers from completing the market.
- AI aliases no longer automatically strip a name down to a common place name.
  Visibility alerts compare complete matching question/model/version cohorts;
  incomplete citation evidence cannot assert citation loss.
- AEO prices follow the selected trip/product's own offers and linked entities.
  Unrelated recommendation-card offers cannot supply the primary trip's price.
- Shared robots, URL resolution and indexability helpers handle relative paths,
  wildcard bot rules, repeated HTTP directives and meta attribute order. Critical
  audit failures cap the score below 50 and are returned explicitly.
- Planning crawl uses the bounded full link inventory, keeping the short display
  list separate. Original server HTML remains the publication-verification source.
- Legacy AutoSEO adapts executable optimizer fixes instead of passing finding
  descriptions as instructions. Applications serialize on the website, retain
  exact revision IDs and do not roll back newer changes through an older log.
- A failed monthly email attempt releases its delivery slot for retry; a reported
  successful send retains the claim even if the schedule timestamp update fails.
- Specialized Google Indexing API requests require publicly verified eligible
  JobPosting or VideoObject/BroadcastEvent content. Ordinary tourism pages use
  existing sitemaps/URL Inspection. Baidu errors/malformed replies are rejected.

## Article review and recovery

New articles wait for explicit editorial approval. Approval is bound to the exact
title/body and customer; changing the text invalidates it. The execution guard
also stops previously queued unreviewed articles before contacting a publisher.

The SEO task UI can withdraw an active article owned by the PHP connector and
restore the same article after review. Text, URL, revision history and visibility
events are retained. Restoration requires current confirmed company facts and
rejects a conflicting active revision. WordPress articles remain managed in the
WordPress editor; this feature does not alter its authorization or publish screens.

Withdrawal is initially marked pending. Public 404/410 verification confirms
removal; unavailable or redirected observations do not claim success. Connector
rules remove the article and its generated links and expose a removal tombstone.
The updated PHP connector serves a withdrawn guide as 410/noindex and distinguishes
an authoritative empty article inventory from a transport outage.

**Deployment prerequisite:** existing PHP sites must download/reinstall the
updated `tourfecto-connect.php` to get the 410 tombstone and empty-inventory
handling. Connector/page caches must refresh before public verification completes.
No live connector installation is performed by this change.

## Optional JavaScript crawl

Disabled by default (`SEO_JS_RENDER_ENABLED=0`). On a Linux worker with Node20+,
curl and an unprivileged Chromium installation:

```sh
cd tools/seo-render
npm ci --ignore-scripts
npx playwright install chromium
```

Then configure the worker process environment:

```dotenv
SEO_JS_RENDER_ENABLED=1
SEO_JS_RENDER_NODE=node
# Optional when using a system Chromium instead of the Playwright installation:
SEO_RENDER_CHROMIUM_PATH=/usr/bin/chromium
```

PHP needs `proc_open`. Its argv-based child protocol passes only the URL and a
small allowlist of runtime/proxy/CA variables, excluding application credentials.
The browser gets a fresh context. All HTTP requests are intercepted and fetched
through curl with a validated public IP pinned using `--connect-to`; redirects
are checked again. Private/reserved addresses, credentials in URLs, nonstandard
ports, non-GET requests, service workers and WebSockets are blocked. Proxy and
TLS trust settings are preserved, and curl's personal config is disabled.

Limits: 18-second PHP process budget, 17-second worker deadline, 40 requests,
16MB total fetched bytes, 2MB per resource and 1.4MB rendered HTML. Run the worker
with normal OS/container CPU and memory limits. Images/fonts/media are omitted;
POST-based application APIs and authenticated pages are outside this crawl.

If rendering is disabled or unavailable, planning uses the original HTML and
records that state. Crawl results show rendered pages and HTML fallback counts.
Rendering does not change OAuth, add a paid provider, or verify server-side fixes
from a browser-only result.

## Validation

- New regressions exercise proxy semantics, exact repair rollback, experiment
  attribution/ownership, AI quota/wallet settlement and provider isolation,
  robots/indexability, AEO entity association, report retries, editorial approval,
  article visibility transitions and the renderer child protocol.
- A real Chromium fixture renders an external script and JSON fetch without
  public network calls; network-policy unit tests cover private/reserved targets.
- The existing standalone `tools/test_seo_expert.php` now asserts filtered unsafe
  proposals while retaining valid changes, matching the current validator contract.
- Full baseline: 4,045 tests, 4 failures. Upgrade comparison: 4,217 tests, the same
  4 failures. The two failing cases each run twice: the legacy SSRF script expects
  a port-specific reason before unavailable DNS, and a social caption test's
  unstubbed fallback cannot resolve a provider inside the isolated test network.
  Those Meta/social paths were deliberately left unchanged during app review.
- After rebasing onto `08c71f2`, the full run contains 4,373 tests and 5 failures.
  The additional `OutreachDeskTest` failure was reproduced on unmodified upstream
  `main` (1 failure in its 2 repeated cases). No outreach/WhatsApp implementation
  was changed by this upgrade.
- SEO regression selection: 648 tests / 2,576 assertions passed; real Chromium
  tests: 4 passed; PHPStan on changed supported app files reports no errors.
  Changed PHP files pass syntax checks and npm audit reports no vulnerabilities.
  Final rebased check results are recorded in the pull request.

The first GitHub CI run also exposed an existing shared article-publication URL
initialization warning and an order-dependent CustomerJourney test (the outreach
table is created lazily). The follow-up initializes the existing URL before the
platform branch and makes that test prepare its own schema. WordPress publishing
behavior and Meta/Google authorization/review surfaces are unchanged. The GitHub
renderer and basic lint/static checks passed; final complete CI results are
recorded on the pull request.

No paid provider calls, production database changes, OAuth changes or live email
deliveries are required for these tests. No new SQL migration is required.
Historical unlinked AI charges and ambiguous old email claims are not changed
automatically; they require reconciliation against real provider/delivery records.
