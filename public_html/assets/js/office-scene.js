/* Tourfecto - مشهد المكتب: 3D كلاسيكي (Three.js r128 من cdnjs، بيتحمّل بس في الصفحة دي) + مخطط 2D (SVG) احتياطي لو WebGL مش متاح أو الجهاز ضعيف.
   نفس التخطيط للاتنين: غرف أقسام فيها مكتب لكل موظف، استقبال، غرفة المالك، غرفة اجتماعات زجاج بطاولة وكراسي، ركن راحة، نباتات. */
(() => {
    'use strict';
    const THREE_URL = 'https://cdnjs.cloudflare.com/ajax/libs/three.js/r128/three.min.js';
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

    // ------------------------------------------------------------------ 3D
    function loadThree() {
        if (window.THREE) return Promise.resolve(window.THREE);
        return new Promise((res, rej) => {
            const s = document.createElement('script');
            s.src = THREE_URL; s.async = true; s.crossOrigin = 'anonymous';
            s.onload = () => (window.THREE ? res(window.THREE) : rej(new Error('three')));
            s.onerror = () => rej(new Error('three load failed'));
            document.head.appendChild(s);
            setTimeout(() => rej(new Error('three timeout')), 12000);
        });
    }

    function mount3D(THREE, host, data, cb, opts) {
        const L = layout(data.floor, data.depts);
        const cx = L.width / 2, cz = L.depth / 2;
        const renderer = new THREE.WebGLRenderer({ antialias: !opts.low, alpha: false, powerPreference: 'low-power' });
        let dpr = opts.low ? 1 : Math.min(window.devicePixelRatio || 1, 2);
        renderer.setPixelRatio(dpr);
        renderer.shadowMap.enabled = false;
        const scene = new THREE.Scene();
        scene.background = new THREE.Color(0xf3e9d6);
        const cam = new THREE.PerspectiveCamera(50, 1, 0.1, 400);
        host.innerHTML = ''; host.appendChild(renderer.domElement);
        renderer.domElement.style.cssText = 'width:100%;height:100%;display:block;touch-action:none;cursor:grab';
        const disposables = [];
        const geo = (g) => { disposables.push(g); return g; };
        const mat = (c, o) => { const m = new THREE.MeshLambertMaterial(Object.assign({ color: c }, o || {})); disposables.push(m); return m; };
        // إضاءة دافية كلاسيكية
        scene.add(new THREE.AmbientLight(0xfff1d6, 0.75));
        const sun = new THREE.DirectionalLight(0xffe2b0, 0.6); sun.position.set(cx - 10, 30, cz + 15); scene.add(sun);
        [[cx * 0.5, cz * 0.5], [cx * 1.5, cz * 0.5], [cx, cz * 1.4]].forEach(([x, z]) => { const p = new THREE.PointLight(0xffd9a0, 0.45, 40); p.position.set(x, 6, z); scene.add(p); });
        // أرضية
        const floorM = new THREE.Mesh(geo(new THREE.PlaneGeometry(L.width + 6, L.depth + 6)), mat(0xd9c3a0));
        floorM.rotation.x = -Math.PI / 2; floorM.position.set(cx, -0.01, cz); scene.add(floorM);
        const wood = mat(0x9a6b3f), dark = mat(0x1f2937), wall = mat(0xe9dcc3), plant = mat(0x2f8f4e), pot = mat(0x8a5a3a);
        const box = (w, h, d, m, x, y, z, parent) => { const b = new THREE.Mesh(geo(new THREE.BoxGeometry(w, h, d)), m); b.position.set(x, y, z); (parent || scene).add(b); return b; };
        const room = (r, color, glass) => {
            const fl = box(r.w, 0.06, r.d, mat(color), r.x + r.w / 2, 0.03, r.z + r.d / 2);
            const wm = glass ? mat(0x9fd8f0, { transparent: true, opacity: 0.28 }) : wall, h = glass ? 2.6 : 1.1;
            box(r.w, h, 0.12, wm, r.x + r.w / 2, h / 2, r.z); box(0.12, h, r.d, wm, r.x, h / 2, r.z + r.d / 2); box(0.12, h, r.d, wm, r.x + r.w, h / 2, r.z + r.d / 2);
            if (glass) box(r.w, h, 0.12, wm, r.x + r.w / 2, h / 2, r.z + r.d);
            label(r.label, r.x + r.w / 2, 1.9, r.z + 0.4, 3.4, 0.7);
            return fl;
        };
        const tex = (draw, w, h) => { const c = document.createElement('canvas'); c.width = w; c.height = h; draw(c.getContext('2d'), w, h); const t = new THREE.CanvasTexture(c); disposables.push(t); return t; };
        function label(text, x, y, z, w, h) {
            const t = tex((g, W, H) => { g.fillStyle = 'rgba(255,248,235,.92)'; g.fillRect(0, 0, W, H); g.fillStyle = '#4a3420'; g.font = 'bold 34px Tahoma,Arial'; g.textAlign = 'center'; g.textBaseline = 'middle'; g.fillText(text, W / 2, H / 2); }, 256, 52);
            const m = new THREE.Mesh(geo(new THREE.PlaneGeometry(w, h)), new THREE.MeshBasicMaterial({ map: t, transparent: true })); disposables.push(m.material);
            m.position.set(x, y, z); m.userData.billboard = true; scene.add(m); return m;
        }
        const palette = [0xe8c4a0, 0xd6a67a, 0xf1d3b3, 0xb98660];
        L.rooms.forEach((r, i) => room(r, [0xe8d6b0, 0xe3cfa6, 0xeadcb9][i % 3]));
        room(L.special.reception, 0xe2c9a0); room(L.special.owner, 0xdcc096); room(L.special.break, 0xe8d6b0); room(L.special.meeting, 0xd5e8f0, true);
        // طاولة الاجتماعات والكراسي
        const mt = L.special.meeting;
        box(7, 0.12, 1.5, wood, mt.x + 4.4, 0.8, mt.z + mt.d / 2); box(0.3, 0.8, 0.3, wood, mt.x + 2, 0.4, mt.z + mt.d / 2); box(0.3, 0.8, 0.3, wood, mt.x + 6.8, 0.4, mt.z + mt.d / 2);
        L.seats.forEach(s => box(0.6, 0.5, 0.6, mat(0x5b3b24), s.x, 0.3, s.z));
        // الاستقبال والمالك وركن الراحة
        const rc = L.special.reception; box(3.2, 1, 1, wood, rc.x + 3.5, 0.5, rc.z + 2.2);
        const ow = L.special.owner; box(2.4, 0.9, 1.1, mat(0x6b4423), ow.x + 3, 0.45, ow.z + 2); box(0.9, 0.5, 0.1, dark, ow.x + 3, 1.2, ow.z + 1.6);
        const br = L.special.break; box(2, 0.8, 1, wood, br.x + 3, 0.4, br.z + 2.5); box(0.4, 0.5, 0.4, mat(0xffffff), br.x + 2.5, 1.05, br.z + 2.5);
        const addPlant = (x, z) => { box(0.5, 0.45, 0.5, pot, x, 0.25, z); const s = new THREE.Mesh(geo(new THREE.ConeGeometry(0.5, 1.1, 6)), plant); s.position.set(x, 1, z); scene.add(s); };
        [[rc.x + 0.8, rc.z + 0.8], [ow.x + 0.8, ow.z + 4], [br.x + 0.8, br.z + 0.8], [mt.x + 0.7, mt.z + 0.7], [mt.x + mt.w - 0.7, mt.z + 0.7], [1, L.depth - 0.5], [L.width - 1, L.depth - 0.5]].forEach(p => addPlant(p[0], p[1]));
        // موظفين
        const people = [], picks = [];
        const bodyG = geo(new THREE.CylinderGeometry(0.28, 0.34, 0.7, 8)), headG = geo(new THREE.SphereGeometry(0.24, 10, 8)), ringG = geo(new THREE.SphereGeometry(0.11, 8, 6)), chairG = geo(new THREE.BoxGeometry(0.7, 0.5, 0.7));
        L.desks.forEach((d, i) => {
            const e = d.e, st = empState(e), g = new THREE.Group();
            g.position.set(d.x, 0, d.z); scene.add(g);
            box(2.2, 0.1, 1.2, wood, 0, 0.8, 0, g); box(0.12, 0.8, 1.1, wood, -1, 0.4, 0, g); box(0.12, 0.8, 1.1, wood, 1, 0.4, 0, g);
            box(0.8, 0.5, 0.06, dark, 0, 1.2, -0.3, g);
            const scr = box(0.7, 0.4, 0.02, new THREE.MeshBasicMaterial({ color: st === 'working' ? 0x7dd3fc : 0x334155 }), 0, 1.2, -0.26, g); disposables.push(scr.material);
            const chair = new THREE.Mesh(chairG, mat(0x4b2e1c)); chair.position.set(0, 0.3, 0.95); g.add(chair);
            const person = new THREE.Group(); person.position.set(0, 0, 0.95);
            const body = new THREE.Mesh(bodyG, mat([0x3b82f6, 0x10b981, 0xa855f7, 0xf97316, 0x14b8a6, 0xe11d48][i % 6])); body.position.y = 0.85; person.add(body);
            const head = new THREE.Mesh(headG, mat(palette[i % 4])); head.position.y = 1.4; person.add(head);
            const ring = new THREE.Mesh(ringG, new THREE.MeshBasicMaterial({ color: STATUS_COLOR[st] })); disposables.push(ring.material); ring.position.set(0, 1.85, 0); person.add(ring);
            g.add(person);
            const badge = e.open ? label(String(e.open > 99 ? '99+' : e.open), 0.55, 2.0, 0.95, 0.5, 0.3) : null; if (badge) { scene.remove(badge); person.add(badge); badge.position.set(0.5, 1.95, 0); }
            const np = label(e.name, 0, 0.95, -0.55, 1.6, 0.32); scene.remove(np); g.add(np); np.position.set(0, 0.92, -0.62); np.userData.billboard = false;
            [body, head, chair].forEach(m => { m.userData.key = e.key; picks.push(m); });
            people.push({ key: e.key, person, home: new THREE.Vector3(0, 0, 0.95), g, ringMat: ring.material });
        });
        // كاميرا: orbit + zoom (ماوس ولمس)
        const st = { th: -0.6, ph: 0.95, r: Math.max(L.width, L.depth) * 0.95, tx: cx, tz: cz * 0.9 };
        const upd = () => { cam.position.set(st.tx + st.r * Math.sin(st.ph) * Math.sin(st.th), st.r * Math.cos(st.ph), st.tz + st.r * Math.sin(st.ph) * Math.cos(st.th)); cam.lookAt(st.tx, 0, st.tz); dirty = true; };
        let dirty = true, drag = null, moved = 0; const ptrs = new Map(); let pinch = 0;
        const el = renderer.domElement;
        const onDown = e => { el.setPointerCapture(e.pointerId); ptrs.set(e.pointerId, { x: e.clientX, y: e.clientY }); drag = { x: e.clientX, y: e.clientY }; moved = 0; el.style.cursor = 'grabbing'; if (ptrs.size === 2) pinch = dist(); };
        const dist = () => { const a = [...ptrs.values()]; return Math.hypot(a[0].x - a[1].x, a[0].y - a[1].y); };
        const onMove = e => {
            if (!ptrs.has(e.pointerId)) return; ptrs.set(e.pointerId, { x: e.clientX, y: e.clientY });
            if (ptrs.size === 2) { const d = dist(); st.r = Math.min(80, Math.max(8, st.r * (pinch / d))); pinch = d; upd(); return; }
            if (!drag) return; const dx = e.clientX - drag.x, dy = e.clientY - drag.y; moved += Math.abs(dx) + Math.abs(dy); drag = { x: e.clientX, y: e.clientY };
            if (e.shiftKey || e.button === 2) { st.tx -= dx * 0.03 * Math.cos(st.th); st.tz += dx * 0.03 * Math.sin(st.th); } else { st.th -= dx * 0.006; st.ph = Math.min(1.45, Math.max(0.25, st.ph - dy * 0.006)); }
            upd();
        };
        const ray = new THREE.Raycaster(), v2 = new THREE.Vector2();
        const onUp = e => {
            ptrs.delete(e.pointerId); el.style.cursor = 'grab'; if (ptrs.size < 2) pinch = 0; drag = ptrs.size ? drag : null;
            if (moved < 6 && e.type === 'pointerup') {
                const r = el.getBoundingClientRect(); v2.set(((e.clientX - r.left) / r.width) * 2 - 1, -((e.clientY - r.top) / r.height) * 2 + 1); ray.setFromCamera(v2, cam);
                const hit = ray.intersectObjects(picks, false)[0]; if (hit) cb(hit.object.userData.key);
            }
        };
        const onWheel = e => { e.preventDefault(); st.r = Math.min(80, Math.max(8, st.r * (1 + Math.sign(e.deltaY) * 0.08))); upd(); };
        el.addEventListener('pointerdown', onDown); el.addEventListener('pointermove', onMove); el.addEventListener('pointerup', onUp); el.addEventListener('pointercancel', onUp); el.addEventListener('wheel', onWheel, { passive: false }); el.addEventListener('contextmenu', e => e.preventDefault());
        const resize = () => { const w = host.clientWidth || 600, h = host.clientHeight || 420; renderer.setSize(w, h, false); cam.aspect = w / h; cam.updateProjectionMatrix(); dirty = true; };
        const ro = typeof ResizeObserver !== 'undefined' ? new ResizeObserver(resize) : null; ro && ro.observe(host); window.addEventListener('resize', resize); resize(); upd();
        // اجتماع: الموظفين بيتحركوا لغرفة الاجتماعات
        const targets = new Map();
        const tmp = new THREE.Vector3();
        let raf = 0, alive = true, last = 0;
        const loop = t => {
            if (!alive) return; raf = requestAnimationFrame(loop);
            if (t - last < (opts.low ? 50 : 16)) return; last = t;
            let moving = false;
            people.forEach(p => {
                const tgt = targets.get(p.key) || p.home;
                // الهدف بنحسبه في إحداثيات العالم ونحوّله لمحلي للـ group
                tmp.copy(tgt); if (targets.has(p.key)) { tmp.x -= p.g.position.x; tmp.z -= p.g.position.z; }
                if (p.person.position.distanceTo(tmp) > 0.02) { p.person.position.lerp(tmp, 0.12); moving = true; }
            });
            if (moving || dirty) { renderer.render(scene, cam); dirty = false; if (moving) dirty = true; }
            scene.children.forEach(c => { if (c.userData.billboard) c.quaternion.copy(cam.quaternion); });
        };
        raf = requestAnimationFrame(loop);
        return {
            mode: '3d',
            setMeeting(keys) {
                targets.clear();
                (keys || []).forEach((k, i) => { const s = L.seats[i % L.seats.length]; targets.set(k, new THREE.Vector3(s.x, 0, s.z)); });
                dirty = true;
            },
            dispose() {
                alive = false; cancelAnimationFrame(raf); ro && ro.disconnect(); window.removeEventListener('resize', resize);
                el.removeEventListener('pointerdown', onDown); el.removeEventListener('pointermove', onMove); el.removeEventListener('pointerup', onUp); el.removeEventListener('pointercancel', onUp); el.removeEventListener('wheel', onWheel);
                disposables.forEach(d => d.dispose && d.dispose()); renderer.dispose(); if (renderer.forceContextLoss) renderer.forceContextLoss();
                host.innerHTML = '';
            },
        };
    }

    function webglOk() { try { const c = document.createElement('canvas'); return !!(window.WebGLRenderingContext && (c.getContext('webgl') || c.getContext('experimental-webgl'))); } catch (e) { return false; } }
    const weak = () => (navigator.hardwareConcurrency && navigator.hardwareConcurrency <= 2) || (navigator.connection && navigator.connection.saveData) || (navigator.deviceMemory && navigator.deviceMemory <= 2);

    /** @returns {Promise<{mode:string,setMeeting:Function,dispose:Function}>} */
    async function mount(host, data, onSelect, opts = {}) {
        const want3d = opts.mode ? opts.mode === '3d' : !weak();
        if (want3d && webglOk()) {
            try { const THREE = await loadThree(); return mount3D(THREE, host, data, onSelect, { low: !!opts.low }); } catch (e) { /* fallback 2D */ }
        }
        return mount2D(host, data, onSelect);
    }

    window.OfficeScene = { mount, layout, empState, STATUS_LABEL, STATUS_COLOR };
})();
