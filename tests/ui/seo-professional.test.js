// Offline regression for explicit writes, ownership context, previews and mobile layouts.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require('playwright');
const script = fs.readFileSync(path.join(__dirname, '../../public_html/assets/js/seo-professional.js'), 'utf8');
const styles = fs.readFileSync(path.join(__dirname, '../../public_html/assets/css/seo-expert.css'), 'utf8');

(async () => {
 const browser = await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE_PATH || (fs.existsSync('/usr/bin/chromium')?'/usr/bin/chromium':undefined)});
 try {
  for (const language of ['ar','en']) {
   const page=await browser.newPage({viewport:language==='ar'?{width:390,height:844}:{width:1280,height:900}});
   const errors=[];page.on('pageerror',e=>errors.push(e.message));
   await page.route('**/*',r=>r.fulfill({contentType:'text/html',body:`<!doctype html><html lang="${language}" dir="${language==='ar'?'rtl':'ltr'}"><body><select id="seWebsite"><option value="1">Site 1</option><option value="2">Site 2</option></select><section id="seoProfessionalRoot"></section></body></html>`}));
   await page.goto('https://seo.test/seo-expert');
   await page.evaluate(()=>{
    window.__requests=[];
    const overview=id=>({website_id:id,csrf_token:'offline-csrf',outcomes:{source:null,totals:[],state:'disabled'},locales:{configuration:null},
     technical:{graph:{audited:1,rows:[{url:`https://site${id}.test/trip`,indexability:'no_restriction_observed',issues:[]}],changes:[]},answer_quality:[]},health:{pipelines:{crawl:{state:'observed',last_success_at:'2026-11-08',failed_jobs:0,alert:false}}},
     work:{geo:[{id:11,title:'Current recommendation <script>bad()</script>',instructions:'Review facts'}],refresh:[],workflows:[],tasks:[{id:31,page_url:`https://site${id}.test/trip`,kind:'metadata',title:'Title clarity',status:'pending'}]}});
    window.__data={1:overview(1),2:overview(2)};
    window.Panel={esc:v=>String(v??'').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[c]),fetchJSON:async(url,options)=>{
     const id=Number(url.match(/sites\/(\d+)/)[1]);const body=options?JSON.parse(options.body):null;window.__requests.push({url,body});
     if(window.__hold&&id===1&&!body)await new Promise(resolve=>{window.__release=resolve;});
     const d=window.__data[id];
     if(body&&url.endsWith('/outcomes')){d.outcomes={source:{version:1,enabled:true},totals:[],state:'awaiting_first_event'};return {success:true,data:{...d.outcomes,credentials_once:{key_id:'once-key',secret:'private-signing-secret'}}};}
     if(body&&url.endsWith('/workflow')){
      if(body.operation==='prepare')d.work.workflows=[{id:21,version:1,source_kind:'geo',state:'needs_client',target_url:`https://site${id}.test/trip`,draft:{},evidence:{}}];
      if(body.operation==='link'){d.work.workflows[0].state='ready_for_execution';d.work.workflows[0].version++;d.work.workflows[0].task_id=31;}
      if(body.operation==='apply'){d.work.workflows[0].state='awaiting_verification';d.work.workflows[0].version++;}
      return {success:true,data:{work:structuredClone(d.work)}};
     }
     if(body&&url.endsWith('/locales')){d.locales={configuration:{version:1,state:'draft',map:body.map,verification:[]}};return {success:true,data:structuredClone(d.locales)};}
     return {success:true,data:structuredClone(d)};
    }};
   });
   await page.addStyleTag({content:styles});await page.addScriptTag({content:script});
   await page.waitForSelector('[data-pro-action="prepare"]');
   assert.equal((await page.evaluate(()=>window.__requests)).filter(r=>r.body).length,0,'opening starts only saved evidence read');
   assert.equal(await page.locator('#seoProfessionalRoot script').count(),0,'evidence is escaped');
   await page.locator('[data-pro-action="prepare"]').click();await page.waitForSelector('[data-workflow="21"]');
   assert.equal(await page.locator('[data-pro-action="verify"]').isDisabled(),true,'unapplied recommendation cannot verify');
   await page.locator('[data-reviewed]').check();await page.locator('[data-pro-action="link"]').click();await page.waitForFunction(()=>!document.querySelector('[data-pro-action="apply"]').disabled);
   await page.locator('[data-reviewed]').check();await page.locator('[data-pro-action="apply"]').click();await page.waitForFunction(()=>!document.querySelector('[data-pro-action="verify"]').disabled);
   const writes=await page.evaluate(()=>window.__requests.filter(r=>r.body));
   assert.ok(writes.every(r=>r.body.csrf_token==='offline-csrf'));
   assert.equal(writes.at(-1).body.publish_content,false,'metadata approval is not automatic content-publication consent');
   assert.equal(writes.at(-1).body.reviewed,true);
   await page.locator('details').first().locator('summary').click();
   await page.locator('[data-pro-form="outcomes"] [name="enabled"]').check();await page.locator('[data-pro-form="outcomes"] [name="confirmed"]').check();await page.locator('[data-pro-form="outcomes"] button').click();
   await page.waitForFunction(()=>!document.querySelector('[data-outcome-secret]').hidden);
   assert.match(await page.locator('[data-outcome-secret]').innerText(),/private-signing-secret/);
   await page.locator('[data-pro-action="reload"]').click();await page.waitForSelector('[data-pro-form="locale"]',{state:'attached'});
   assert.equal(await page.locator('[data-outcome-secret]').isHidden(),true,'refresh does not reveal old signing secret');
   const localeDetails=page.locator('details').filter({has:page.locator('[data-pro-form="locale"]')});await localeDetails.locator('summary').first().click();
   await page.locator('[data-pro-form="locale"] [name="map"]').fill(JSON.stringify({'en-GB':'https://site1.test/uk','en-US':'https://site1.test/us'}));
   await page.locator('[data-pro-form="locale"] button').click();await page.waitForFunction(()=>window.__data[1].locales.configuration?.state==='draft');
   assert.deepEqual((await page.evaluate(()=>window.__requests)).at(-1).body.map,{'en-GB':'https://site1.test/uk','en-US':'https://site1.test/us'});
   assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'no horizontal overflow');
   await page.evaluate(()=>{window.__hold=true;});await page.locator('[data-pro-action="reload"]').click();await page.waitForFunction(()=>typeof window.__release==='function');
   await page.locator('#seWebsite').selectOption('2');await page.waitForFunction(()=>document.querySelector('#seoProfessionalRoot').textContent.includes('site2.test'));
   await page.evaluate(()=>window.__release());await page.waitForTimeout(40);
   assert.doesNotMatch(await page.locator('#seoProfessionalRoot').innerText(),/site1\.test|private-signing-secret/,'late old-site response cannot overwrite current site');
   assert.deepEqual(errors,[]);await page.close();
  }
  console.log('SEO professional UI: Arabic/mobile and English, explicit writes, CSRF, one-time credentials and site isolation passed.');
 } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
