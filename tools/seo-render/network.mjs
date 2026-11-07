import dns from 'node:dns/promises';
import { isIP } from 'node:net';
import { spawn } from 'node:child_process';

export function publicAddress(address) {
  if (isIP(address) === 4) {
    const [a,b,c] = address.split('.').map(Number);
    return !(a === 0 || a === 10 || a === 127 || a >= 224
      || (a === 100 && b >= 64 && b <= 127) || (a === 169 && b === 254)
      || (a === 172 && b >= 16 && b <= 31)
      || (a === 192 && (b === 168 || b === 0 || (b === 88 && c === 99)))
      || (a === 198 && (b === 18 || b === 19 || (b === 51 && c === 100)))
      || (a === 203 && b === 0 && c === 113));
  }
  if (isIP(address) !== 6) return false;
  const lower = address.toLowerCase();
  const first = parseInt(lower.split(':')[0], 16);
  return first >= 0x2000 && first <= 0x3fff && !lower.startsWith('2002:')
    && !(first===0x2001 && (parseInt(lower.split(':')[1]||'0',16)<0x200 || lower.startsWith('2001:db8:')));
}

export function publicUrl(value) {
  const url = new URL(value);
  if (!['http:','https:'].includes(url.protocol) || url.username || url.password
    || (url.port && !['80','443'].includes(url.port)) || value.length > 1800
    || /(?:^|\.)(?:localhost|local|internal)$/.test(url.hostname)
    || url.hostname.includes('%')) throw new Error('unsafe_url');
  const literal = url.hostname.replace(/^\[|\]$/g,'');
  if (isIP(literal) && !publicAddress(literal)) throw new Error('private_address');
  return url;
}

export async function resolvePublic(value, lookup = dns.lookup) {
  const url = publicUrl(value);
  const host = url.hostname.replace(/^\[|\]$/g,'');
  const records = isIP(host) ? [{address:host,family:isIP(host)}] : await lookup(host,{all:true,verbatim:true});
  if (!records.length || records.some(row => !publicAddress(row.address))) throw new Error('private_or_unresolved_host');
  return {url, address:(records.find(row=>row.family===4)||records[0]).address};
}

/** Browser networking never fetches directly: curl connects to the validated, pinned IP.
 * --connect-to preserves the original TLS server name and also pins proxy CONNECT.
 * Inherited proxy and CA configuration is retained; redirects are handled by the browser
 * and intercepted/validated again before the next request.
 */
export async function fetchPublic(value, budget, requestHeaders = {}) {
  if (++budget.requests > 40 || Date.now() > budget.deadline) throw new Error('render_budget');
  const {url,address} = await resolvePublic(value);
  const port = url.port || (url.protocol === 'https:' ? '443':'80');
  const destination = isIP(address) === 6 ? `[${address}]` : address;
  const args = ['--disable','--silent','--show-error','--include','--suppress-connect-headers',
    '--proto','=http,https','--max-time','4','--connect-timeout','2',
    '--max-filesize','2097152','--compressed','--connect-to',`${url.hostname}:${port}:${destination}:${port}`,
    '--user-agent','TourfectoSeoRenderer/1.0'];
  for (const key of ['accept','accept-language','origin']) {
    const value = requestHeaders[key];
    if (typeof value === 'string' && value.length < 1000 && !/[\r\n]/.test(value)) args.push('--header',`${key}: ${value}`);
  }
  args.push('--url',url.href);
  const bytes = await new Promise((resolve,reject)=>{
    const child = spawn('curl',args,{stdio:['ignore','pipe','pipe']});
    const chunks=[]; let size=0; let settled=false;
    const fail=reason=>{if(settled)return;settled=true;child.kill('SIGKILL');reject(new Error(reason));};
    const timer=setTimeout(()=>fail('fetch_timeout'),Math.max(1,Math.min(4500,budget.deadline-Date.now())));
    child.stdout.on('data',chunk=>{size+=chunk.length;budget.bytes+=chunk.length;if(size>2200000||budget.bytes>16000000)fail('response_too_large');else chunks.push(chunk);});
    child.stderr.resume(); // Provider output may contain URLs; do not expose it.
    child.on('error',()=>{clearTimeout(timer);fail('curl_unavailable');});
    child.on('close',code=>{clearTimeout(timer);if(settled)return;settled=true;code===0?resolve(Buffer.concat(chunks)):reject(new Error('fetch_failed'));});
  });
  const boundary=bytes.indexOf('\r\n\r\n');
  if(boundary<0)throw new Error('invalid_http_response');
  const lines=bytes.subarray(0,boundary).toString('latin1').split('\r\n');
  const status=Number(lines.shift()?.match(/^HTTP\/\S+\s+(\d+)/)?.[1]||0);
  if(status<200||status>599)throw new Error('invalid_http_status');
  const headers={};
  for(const line of lines){const p=line.indexOf(':');if(p<1)continue;const key=line.slice(0,p).toLowerCase();const val=line.slice(p+1).trim();if(['content-encoding','content-length','transfer-encoding','connection','set-cookie'].includes(key))continue;headers[key]=headers[key]?headers[key]+(key==='x-robots-tag'?'\n':', ')+val:val;}
  if(status>=300&&status<400&&headers.location)await resolvePublic(new URL(headers.location,url).href);
  return {status,headers,body:bytes.subarray(boundary+4)};
}
