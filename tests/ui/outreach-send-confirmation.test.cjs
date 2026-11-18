const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const source = fs.readFileSync(require('node:path').join(__dirname, '../../public_html/assets/js/admin-outreach-desk.js'), 'utf8');
const start = source.indexOf('    const claimAndOpen =');
const end = source.indexOf('\n    };', start) + 7;
function fixture(blocked = false, conflict = false) {
    const calls = [], notifications = [];
    const openedWindow = { location: {}, close() { this.closed = true; } };
    const ctx = {
        rows: [{ id: 1, desk: {} }], state: {view:'todo'},
        window: {open: () => blocked ? null : openedWindow},
        api: async (url, payload) => { calls.push({url,payload}); if(conflict) throw Error('الشركة اتبعتلها موظف تاني'); },
        mark: () => { throw Error('Opening must never confirm a send'); },
        toast: x => notifications.push(x), dropRows: () => {},
    };
    vm.createContext(ctx);
    vm.runInContext(source.slice(start,end) + '\nthis.openLead = claimAndOpen;',ctx);
    return {ctx,calls,notifications,openedWindow};
}
test('opening WhatsApp only claims the lead, without recording contact', async () => {
    const f=fixture();
    await f.ctx.openLead({closest:()=>({dataset:{id:'1'}}),href:'https://wa.me/123'}, {preventDefault(){}});
    assert.equal(f.calls.length,1);
    assert.equal(f.calls[0].payload.action,'opened');
    assert.equal(f.openedWindow.location.href,'https://wa.me/123');
    assert.ok(f.notifications.some(x=>x.includes('أؤكد')));
});
test('blocked popup does not record send', async () => {
    const f=fixture(true);
    await f.ctx.openLead({closest:()=>({dataset:{id:'1'}}),href:'https://wa.me/123'}, {preventDefault(){}});
    assert.equal(f.calls[0].payload.action,'opened');
    assert.ok(f.notifications.some(x=>x.includes('منع')));
});
test('conflicting claim closes window before navigating', async () => {
    const f=fixture(false,true);
    await f.ctx.openLead({closest:()=>({dataset:{id:'1'}}),href:'https://wa.me/123'}, {preventDefault(){}});
    assert.equal(f.openedWindow.closed,true);
    assert.equal(f.openedWindow.location.href,undefined);
});
