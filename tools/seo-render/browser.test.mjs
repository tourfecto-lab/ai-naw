import test from 'node:test';
import assert from 'node:assert/strict';
import {chromium} from 'playwright';
import {renderPage} from './render.mjs';

test('real Chromium renders a script-built page using only intercepted fixture responses',async()=>{
  const browser=await chromium.launch({headless:true,executablePath:process.env.SEO_RENDER_CHROMIUM_PATH||undefined});
  const requests=[];
  try {
    const result=await renderPage(browser,'https://example.com/',async url=>{
      requests.push(url);
      if(url.endsWith('/app.js'))return {status:200,headers:{'content-type':'application/javascript'},body:Buffer.from("document.title='Rendered title';document.body.innerHTML='<h1>Rendered tour</h1><a href=\"/booking\">Book</a>';fetch('/data.json').then(r=>r.json()).then(d=>document.body.append(d.price));")};
      if(url.endsWith('/data.json'))return {status:200,headers:{'content-type':'application/json'},body:Buffer.from('{"price":"USD 60"}')};
      return {status:200,headers:{'content-type':'text/html','x-robots-tag':'noindex'},body:Buffer.from('<html><head></head><body><script src="/app.js"></script></body></html>')};
    });
    assert.equal(result.ok,true);
    assert.match(result.html,/<h1>Rendered tour<\/h1>/);
    assert.match(result.html,/USD 60/);
    assert.equal(result.headers['x-robots-tag'],'noindex');
    assert.equal(requests.includes('https://example.com/data.json'),true);
  } finally {await browser.close();}
});
