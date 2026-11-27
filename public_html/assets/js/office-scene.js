/* Tourfecto - مشهد المكتب: 3D كلاسيكي (Three.js r160 متجمّع محليًا في /assets/office3d/office3d.js (مفيش CDN)، بيتحمّل بس لما الصفحة تتفتح) + مخطط 2D (SVG) احتياطي لو WebGL مش متاح أو الجهاز ضعيف.
   نفس التخطيط للاتنين: غرف أقسام فيها مكتب لكل موظف، استقبال، غرفة المالك، غرفة اجتماعات زجاج بطاولة وكراسي، ركن راحة، نباتات. */
(() => {
    'use strict';
    const BUNDLE = '/assets/office3d/office3d.js?v=20261127', LOGO = '/assets/icons/icon-512.png';
    const STATUS_COLOR = { working: 0x22c55e, waiting: 0xf59e0b, idle: 0x94a3b8, off: 0x64748b, paused: 0xef4444 };
    const STATUS_LABEL = { working: 'شغّال', waiting: 'مستني قرارك', idle: 'فاضي', off: 'خارج الساعات', paused: 'موقوف' };
    const esc = s => String(s ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));

    const empState = e => e.status === 'paused' ? 'paused' : (e.waiting > 0 ? 'waiting' : (e.status === 'off' ? 'off' : (e.open === 0 ? 'idle' : 'working')));

    /** تخطيط مشترك: وحدات = متر تقريبًا. */
    function layout(floor, depts) {
        const groups = {};
        floor.forEach(e => { (groups[e.dept] = groups[e.dept] || []).push(e); });
        const order = Object.keys(depts).filter(k => groups[k]);
        const rooms = [], desks = [];
        const GAP = 1.5, DX = 3.2, DZ = 3.4, ROW = 3;
        let x0 = 0, z0 = 0, rowH = 0, rowW = 0, idx = 0;
        order.forEach(k => {
            const list = groups[k], cols = Math.min(3, Math.ceil(Math.sqrt(list.length))), rws = Math.ceil(list.length / cols);
            const w = cols * DX + 1.2, d = rws * DZ + 1.6;
            if (idx && idx % ROW === 0) { z0 += rowH + GAP; x0 = 0; rowH = 0; }
            rooms.push({ key: k, label: depts[k], x: x0, z: z0, w, d });
            list.forEach((e, i) => desks.push({ e, x: x0 + 0.6 + (i % cols) * DX + DX / 2, z: z0 + 1.2 + Math.floor(i / cols) * DZ + DZ / 2 }));
            x0 += w + GAP; rowH = Math.max(rowH, d); rowW = Math.max(rowW, x0); idx++;
        });
        const totalW = Math.max(rowW - GAP, 16), baseZ = z0 + rowH + GAP;
        const special = {
            reception: { x: 0, z: baseZ, w: 7, d: 5, label: 'الاستقبال' },
            owner: { x: 8, z: baseZ, w: 6, d: 5, label: 'غرفة المالك' },
            meeting: { x: 15, z: baseZ, w: 9, d: 6, label: 'غرفة الاجتماعات' },
            break: { x: 25, z: baseZ, w: 6, d: 5, label: 'ركن الراحة' },
        };
        const mt = special.meeting, seats = [];
        const n = 12;
        for (let i = 0; i < n; i++) { const side = i < n / 2 ? -1 : 1, j = i % (n / 2); seats.push({ x: mt.x + 1.5 + j * 1.2, z: mt.z + mt.d / 2 + side * 1.35 }); }
        return { rooms, desks, special, seats, width: Math.max(totalW, 31), depth: baseZ + 6 };
    }

    // ------------------------------------------------------------------ 2D (SVG)
    function mount2D(host, data, cb) {
        const L = layout(data.floor, data.depts), S = 22, pad = 12;
        const W = L.width * S + pad * 2, H = L.depth * S + pad * 2;
        const meet = new Set(), pos = {};
        const draw = () => {
            let svg = `<svg viewBox="0 0 ${W} ${H}" class="osc-svg" role="img" aria-label="مخطط المكتب"><rect width="${W}" height="${H}" fill="#f5efe3"/>`;
            const box = (r, fill, label, glass) => `<g><rect x="${pad + r.x * S}" y="${pad + r.z * S}" width="${r.w * S}" height="${r.d * S}" rx="8" fill="${fill}" stroke="${glass ? '#7cc4e8' : '#b99b6b'}" stroke-width="${glass ? 3 : 2}" ${glass ? 'fill-opacity=".45"' : ''}/><text x="${pad + r.x * S + 8}" y="${pad + r.z * S + 16}" font-size="12" font-weight="700" fill="#5b4630">${esc(label)}</text></g>`;
            L.rooms.forEach(r => { svg += box(r, '#ead9b8', r.label); });
            Object.entries(L.special).forEach(([k, r]) => { svg += box(r, k === 'meeting' ? '#cfe9f5' : '#e6d5b3', r.label, k === 'meeting'); });
            const m = L.special.meeting;
            svg += `<rect x="${pad + (m.x + 1.5) * S}" y="${pad + (m.z + m.d / 2 - 0.6) * S}" width="${6.4 * S}" height="${1.2 * S}" rx="6" fill="#8b5e34"/><text x="${pad + (m.x + 4.7) * S}" y="${pad + (m.z + m.d / 2 + 0.2) * S}" text-anchor="middle" font-size="11" fill="#fff">طاولة الاجتماعات</text>`;
            svg += `<text x="${pad + (L.special.break.x + 1) * S}" y="${pad + (L.special.break.z + 3) * S}" font-size="22">🪴☕</text><text x="${pad + (L.special.reception.x + 1) * S}" y="${pad + (L.special.reception.z + 3) * S}" font-size="22">🛎️🪴</text><text x="${pad + (L.special.owner.x + 1) * S}" y="${pad + (L.special.owner.z + 3) * S}" font-size="22">👑🖥️</text>`;
            L.desks.forEach((d, i) => {
                const e = d.e, st = empState(e), seat = meet.has(e.key) ? L.seats[[...meet].indexOf(e.key) % L.seats.length] : null;
                const x = pad + (seat ? seat.x : d.x) * S, y = pad + (seat ? seat.z : d.z) * S, col = '#' + STATUS_COLOR[st].toString(16).padStart(6, '0');
                if (!seat) svg += `<rect x="${x - 26}" y="${y - 6}" width="52" height="26" rx="4" fill="#a87b4f"/><rect x="${x - 9}" y="${y - 2}" width="18" height="11" rx="2" fill="#1f2937"/>`;
                svg += `<g class="osc-emp" data-key="${esc(e.key)}" tabindex="0" role="button" aria-label="${esc(e.name + ' - ' + e.title)}"><circle cx="${x}" cy="${y - 16}" r="15" fill="#fff" stroke="${col}" stroke-width="4"/><text x="${x}" y="${y - 10}" text-anchor="middle" font-size="17">${esc(e.avatar)}</text>`
                    + (e.open ? `<circle cx="${x + 14}" cy="${y - 30}" r="9" fill="#ef4444"/><text x="${x + 14}" y="${y - 26}" text-anchor="middle" font-size="10" fill="#fff" font-weight="700">${e.open > 99 ? '99+' : e.open}</text>` : '')
                    + `<text x="${x}" y="${y + 34}" text-anchor="middle" font-size="10" fill="#3b2a18" font-weight="700">${esc(e.name)}</text></g>`;
            });
            svg += '</svg>';
            host.innerHTML = svg;
        };
        host.addEventListener('click', ev => { const g = ev.target.closest('.osc-emp'); if (g) cb(g.dataset.key); });
        host.addEventListener('keydown', ev => { if (ev.key === 'Enter') { const g = ev.target.closest('.osc-emp'); if (g) cb(g.dataset.key); } });
        draw();
        return { setMeeting(keys) { meet.clear(); (keys || []).forEach(k => meet.add(k)); draw(); }, dispose() { host.innerHTML = ''; }, mode: '2d' };
    }
    // ------------------------------------------------------------------ 3D واقعي (تحميل كسول) + تراجع تلقائي: عالي -> خفيف -> 2D
    let bundleP = null;
    const loadBundle = () => bundleP || (bundleP = import(BUNDLE).catch(e => { bundleP = null; throw e; }));
    function webgl2Ok() { try { const c = document.createElement('canvas'); return !!c.getContext('webgl2'); } catch (e) { return false; } }
    const weak = () => (navigator.hardwareConcurrency && navigator.hardwareConcurrency <= 2) || (navigator.connection && navigator.connection.saveData) || (navigator.deviceMemory && navigator.deviceMemory <= 2);

    /** @returns {Promise<{mode:string,setMeeting:Function,dispose:Function}>} نفس العقد القديم + setView/setWalk/zones لو 3D */
    async function mount(host, data, onSelect, opts = {}) {
        const want3d = opts.mode ? opts.mode === '3d' : !weak();
        let cur = null, low = !!opts.low, watch = 0, dead = false, meetKeys = [];
        const note = (m) => { try { opts.onFallback && opts.onFallback(m); } catch (e) { /* ignore */ } };
        const to2D = () => { try { cur && cur.dispose(); } catch (e) { /* ignore */ } cur = mount2D(host, data, onSelect); cur.setMeeting(meetKeys); };
        async function start3D() {
            host.innerHTML = '<div style="display:flex;flex-direction:column;gap:10px;align-items:center;justify-content:center;height:100%;min-height:260px;background:#0f2238;color:#F7E2A1;font-family:Tahoma,Arial,sans-serif"><div>جاري تجهيز المكتب…</div><i style="display:block;width:240px;height:6px;background:rgba(255,255,255,.15);border-radius:4px;overflow:hidden"><b style="display:block;height:100%;width:35%;background:#DDB255"></b></i></div>';
            const mod = await loadBundle();
            if (dead) return;
            cur = await mod.mount(host, data, onSelect, { low, logo: LOGO, base: '/assets/office3d/', onQuality: q => { low = q === 'low'; remount(); } });
            if (meetKeys.length) cur.setMeeting(meetKeys);
            let slow = 0, skip = 4;
            clearInterval(watch);
            if (opts.watch === false) return;
            watch = setInterval(() => {
                if (!cur || cur.mode !== '3d' || document.hidden) return;
                if (skip-- > 0) return;
                slow = cur.stats && cur.stats.fps > 0 && cur.stats.fps < 20 ? slow + 1 : 0;
                if (slow >= 3) {
                    clearInterval(watch);
                    if (!low) { low = true; note('low'); remount(); } else { note('2d'); to2D(); }
                }
            }, 1000);
        }
        async function remount() {
            clearInterval(watch); const keep = cur; cur = null; try { keep && keep.dispose(); } catch (e) { /* ignore */ }
            try { await start3D(); } catch (e) { note('2d'); to2D(); }
        }
        if (want3d && webgl2Ok()) { try { await start3D(); } catch (e) { note('2d'); to2D(); } } else to2D();
        return {
            get mode() { return cur ? cur.mode : '2d'; },
            get low() { return low; },
            get stats() { return cur && cur.stats || {}; },
            setMeeting(keys) { meetKeys = keys || []; cur && cur.setMeeting(meetKeys); },
            setView(k) { cur && cur.setView && cur.setView(k); },
            setWalk(on) { cur && cur.setWalk && cur.setWalk(on); },
            dispose() { dead = true; clearInterval(watch); try { cur && cur.dispose(); } catch (e) { /* ignore */ } },
        };
    }

    window.OfficeScene = { mount, layout, empState, STATUS_LABEL, STATUS_COLOR };
})();
