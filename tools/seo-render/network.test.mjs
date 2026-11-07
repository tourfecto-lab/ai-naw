import test from 'node:test';
import assert from 'node:assert/strict';
import {publicAddress,publicUrl,resolvePublic} from './network.mjs';

test('private, mapped, metadata and reserved addresses are rejected',()=>{
  for(const ip of ['127.0.0.1','10.0.0.1','169.254.169.254','100.64.0.1','172.20.0.1','192.168.0.1','198.18.0.1','203.0.113.1','::1','::ffff:127.0.0.1','fc00::1','fe80::1','2001:db8::1','2002:7f00:1::'])assert.equal(publicAddress(ip),false,ip);
  assert.equal(publicAddress('8.8.8.8'),true);
  assert.equal(publicAddress('2606:4700:4700::1111'),true);
});
test('only standard HTTP URLs without credentials are accepted',()=>{
  for(const url of ['file:///etc/passwd','http://127.1/','http://2130706433/','https://x:secret@example.com','http://example.com:3306','http://localhost/','http://metadata.google.internal/'])assert.throws(()=>publicUrl(url),undefined,url);
});
test('all DNS results must be public; the selected address is pinned',async()=>{
  await assert.rejects(resolvePublic('https://example.com',async()=>[{address:'8.8.8.8',family:4},{address:'10.0.0.1',family:4}]));
  const result=await resolvePublic('https://example.com/a',async()=>[{address:'8.8.8.8',family:4}]);
  assert.equal(result.address,'8.8.8.8');
});
