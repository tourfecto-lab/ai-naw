import { chromium } from 'playwright';
import { publicUrl, fetchPublic } from './network.mjs';

/** A fresh context has no account cookies, credentials, persistent storage or downloads. */
export async function renderPage(browser, url, fetcher = fetchPublic) {
  publicUrl(url);
  const context=await browser.newContext({serviceWorkers:'block',acceptDownloads:false,javaScriptEnabled:true});
  const budget={requests:0,bytes:0,deadline:Date.now()+14000};
  let blocked=0; let main=null;
  try {
    await context.addInitScript(()=>{
      for(const name of ['WebSocket','RTCPeerConnection','webkitRTCPeerConnection','Worker','SharedWorker']){
        Object.defineProperty(globalThis,name,{value:undefined,configurable:false,writable:false});
      }
    });
    if(context.routeWebSocket)await context.routeWebSocket('**/*',socket=>socket.close());
    await context.route('**/*',async route=>{
      const request=route.request();
      if(request.method()!=='GET'||['image','media','font'].includes(request.resourceType())||Date.now()>budget.deadline){blocked++;await route.abort();return;}
      try {
        const result=await fetcher(request.url(),budget,request.headers());
        if(request.isNavigationRequest()&&request.frame()===request.frame().page().mainFrame())main={http:result.status,headers:result.headers};
        const safeHeaders=Object.fromEntries(Object.entries(result.headers).map(([key,value])=>[key,String(value).replace(/\n/g,', ')]));
        await route.fulfill({status:result.status,headers:safeHeaders,body:result.body});
      } catch {blocked++;await route.abort();}
    });
    const page=await context.newPage();
    page.setDefaultTimeout(11000);
    await page.goto(url,{waitUntil:'domcontentloaded',timeout:11000});
    await page.waitForLoadState('networkidle',{timeout:1800}).catch(()=>{});
    const final=publicUrl(page.url());
    if(final.origin!==new URL(url).origin)throw new Error('cross_origin_navigation');
    const html=await page.content();
    if(Buffer.byteLength(html)>1400000)throw new Error('rendered_html_too_large');
    return {ok:main?.http>=200&&main?.http<300,http:main?.http||0,html,
      headers:main?.headers||{},final_url:final.href,blocked_requests:blocked,error:null};
  } finally {await context.close();}
}

let activeBrowser=null;
async function stop() {
  const force=setTimeout(()=>process.exit(2),300);
  try {await activeBrowser?.close();} finally {clearTimeout(force);process.exit(2);}
}
async function cli() {
  let input='';
  for await(const chunk of process.stdin){input+=chunk;if(input.length>4096)throw new Error('input_too_large');}
  const request=JSON.parse(input);
  publicUrl(request.url);
  const browser=await chromium.launch({headless:true,executablePath:process.env.SEO_RENDER_CHROMIUM_PATH||undefined,args:['--disable-background-networking','--disable-quic','--dns-prefetch-disable','--host-resolver-rules=MAP * ~NOTFOUND','--force-webrtc-ip-handling-policy=disable_non_proxied_udp']});
  activeBrowser=browser;
  try {process.stdout.write(JSON.stringify(await renderPage(browser,request.url)));}
  finally {await browser.close();}
}
if(import.meta.url===new URL(process.argv[1],'file://').href){
  const timer=setTimeout(()=>void stop(),17000);
  process.once('SIGTERM',()=>void stop());
  cli().catch(()=>{process.stdout.write(JSON.stringify({ok:false,error:'render_unavailable',http:0,html:''}));process.exitCode=1;}).finally(()=>clearTimeout(timer));
}
