// Offline browser regression: all API responses are mocked; no customer accounts or downloads are used.
// Run: node tests/ui/seo-django-connector.test.js
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');

const script = fs.readFileSync(path.join(__dirname, '../../public_html/assets/js/seo-expert.js'), 'utf8');
const styles = fs.readFileSync(path.join(__dirname, '../../public_html/assets/css/seo-expert.css'), 'utf8');

async function fixture(browser, language) {
  const page = await browser.newPage({ viewport: language === 'ar' ? { width: 390, height: 844 } : { width: 1280, height: 900 } });
  const errors = [];
  page.on('pageerror', error => errors.push(error.message));
  await page.route('**/*', route => route.fulfill({
    contentType: 'text/html',
    body: `<!doctype html><html lang="${language}" dir="${language === 'ar' ? 'rtl' : 'ltr'}"><body><div id="seoExpertRoot"></div></body></html>`,
  }));
  await page.goto('https://seo.test/seo-expert');
  await page.evaluate(() => {
    window.__holdOverview = false;
    window.__failOverview = false;
    window.__probe = {
      1: { connector: { state: 'publicly_observed', platform: 'django', features: [], pull_stale: false }, publishing: { state: 'needs_configuration', platform: 'django', authenticated: false } },
      2: { connector: { state: 'not_observed', platform: 'unknown', features: [] }, publishing: { state: 'not_connected' } },
    };
    const overview = id => ({
      site: { id, url: `https://site${id}.test/` }, worker_ready: true, runs: [],
      connections: { wordpress: { saved: false } }, quote: { ok: true, source: 'plan' },
      config: {
        status: 'paused', budget_month: new Date().toISOString().slice(0, 7), cycles_used: 0,
        policy: { max_cycles: 4, max_pages: 100, max_cycle_price: 0 },
        brief: { business_name: 'Test company', business_facts: 'Confirmed facts', audience: 'Visitors', goal: 'Inquiries', language: 'en' },
      },
    });
    window.Panel = {
      esc: value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]),
      fetchJSON: async url => {
        let data;
        if (url.endsWith('/setup')) data = { installed: true, worker_ready: true, csrf_token: 'offline-test', websites: [{ id: 1, domain: 'Django test' }, { id: 2, domain: 'PHP test' }] };
        else if (/\/sites\/\d+\/probe$/.test(url)) {
          const id = Number(url.match(/\/sites\/(\d+)/)[1]);
          data = { ...window.__probe[id], metrics: { gsc: { state: 'measured' }, analytics: { state: 'measured' } } };
        } else if (/\/sites\/\d+$/.test(url)) {
          const id = Number(url.match(/\/sites\/(\d+)/)[1]);
          if (window.__holdOverview) await new Promise(resolve => { window.__releaseOverview = resolve; });
          if (window.__failOverview) return { success: false, error: 'Offline overview failure' };
          data = overview(id);
        } else throw new Error(`Unexpected API request: ${url}`);
        return { success: true, data };
      },
    };
  });
  await page.addStyleTag({ content: styles });
  await page.addScriptTag({ content: script });
  await page.waitForFunction(() => document.querySelector('#seDjangoConnector')?.getAttribute('aria-disabled') === 'false' && !document.querySelector('#seDjangoStatus').hidden);
  return { page, errors };
}

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || (fs.existsSync('/usr/bin/chromium') ? '/usr/bin/chromium' : undefined) });
  try {
    for (const language of ['en', 'ar']) {
      const { page, errors } = await fixture(browser, language);
      const download = page.locator('#seDjangoConnector');
      const href = new URL(await download.getAttribute('href'), page.url());
      assert.equal(href.origin, 'https://seo.test');
      assert.equal(href.searchParams.get('__tf_api'), '/api/website-optimizer/edge/django-connector');
      assert.equal(href.searchParams.get('website_id'), '1');
      assert.match(await download.innerText(), language === 'ar' ? /تنزيل حزمة Django/ : /Download Django/);
      assert.match(await page.locator('#seDjangoSetup').innerText(), /Django/);
      assert.match(await page.locator('#seDjangoSetup').textContent(), /python manage\.py tourfecto_refresh/);
      assert.match(await page.locator('#seDjangoSetup').textContent(), /ARTICLE_TEMPLATE.*INDEX_TEMPLATE/);
      assert.equal(await page.locator('#sePhpInstallSection').isVisible(), false);
      assert.equal(await page.locator('#sePlugin').isVisible(), false);
      assert.equal(await page.locator('#sePublishingCard').isVisible(), false);
      assert.equal(await page.locator('#seConnectorCard').isVisible(), true, 'metadata-only Django keeps article setup visible');
      assert.match(await page.locator('#seDjangoStatus').innerText(), language === 'ar' ? /نشر المقالات يحتاج إعداد/ : /Article publishing needs/);

      await page.evaluate(() => {
        window.__probe[1].connector.features = ['body', 'links', 'guides'];
        window.__probe[1].publishing.state = 'publicly_observed';
      });
      await page.locator('#seProbe').click();
      await page.waitForFunction(() => !document.querySelector('#seoExpertRoot').hasAttribute('aria-busy'));
      assert.equal(await page.locator('#seConnectionGrid').isVisible(), false);
      await page.locator('#seManageConnections').click();
      assert.match(await page.locator('#seDjangoStatus').innerText(), language === 'ar' ? /لا يؤكد نجاح نشر مقال/ : /does not confirm successful publication/);
      assert.equal(await page.locator('#sePublishingCard').isVisible(), false);
      await page.evaluate(() => { window.__probe[1].connector.pull_stale = true; });
      await page.locator('#seProbe').click();
      await page.waitForFunction(() => !document.querySelector('#seoExpertRoot').hasAttribute('aria-busy'));
      assert.match(await page.locator('#seConnector').innerText(), /tourfecto_refresh/);

      await page.evaluate(() => { window.__holdOverview = true; });
      await page.locator('#seWebsite').selectOption('2');
      await page.waitForFunction(() => typeof window.__releaseOverview === 'function');
      for (const id of ['sePlugin', 'sePhpConnector', 'seDjangoConnector']) {
        assert.equal(await page.locator('#' + id).getAttribute('href'), null, 'a pending site switch removes the previous site download');
        assert.equal(await page.locator('#' + id).getAttribute('aria-disabled'), 'true');
        assert.equal(await page.locator('#' + id).getAttribute('tabindex'), '-1');
      }
      await page.evaluate(() => { window.__holdOverview = false; window.__releaseOverview(); });
      await page.waitForFunction(() => document.querySelector('#seDjangoConnector').getAttribute('aria-disabled') === 'false');
      assert.equal(new URL(await download.getAttribute('href'), page.url()).searchParams.get('website_id'), '2');
      await page.waitForFunction(() => !document.querySelector('#sePhpInstallSection').hidden);
      assert.equal(await page.locator('#seAutoInstallOpen').isVisible(), true, 'the existing PHP installation action remains available');
      assert.equal(await page.locator('#sePlugin').isVisible(), true);

      await page.evaluate(() => { window.__failOverview = true; });
      await page.locator('#seWebsite').selectOption('1');
      await page.waitForFunction(() => !document.querySelector('#seoExpertRoot').hasAttribute('aria-busy'));
      assert.equal(await download.getAttribute('href'), null, 'failed overview cannot leave a previous website download active');
      assert.equal(await download.getAttribute('aria-disabled'), 'true');
      assert.deepEqual(errors, []);
      await page.close();
    }
    console.log('SEO Django connector UI OK: AR/EN setup, capability states, Django/PHP separation and site-scoped downloads');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exit(1); });
