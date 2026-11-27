// Tourfecto Office — REALISTIC 3D scene (preview).
// API (same shape as the old public_html/assets/js/office-scene.js):
//   OfficeScene.mount(host, {floor:[{key,name,title,dept,avatar,open,waiting,status}], depts:{key:label}}, onSelect, {mode,low,base})
//     -> Promise<{setMeeting(keys), dispose(), mode, setView(name), setWalk(bool), setQuality('high'|'low')}>
import * as T from 'three';
import { GLTFLoader } from 'three/addons/loaders/GLTFLoader.js';
import { MeshoptDecoder } from 'three/addons/libs/meshopt_decoder.module.js';
import { RGBELoader } from 'three/addons/loaders/RGBELoader.js';
import { EffectComposer } from 'three/addons/postprocessing/EffectComposer.js';
import { RenderPass } from 'three/addons/postprocessing/RenderPass.js';
import { GTAOPass } from 'three/addons/postprocessing/GTAOPass.js';
import { UnrealBloomPass } from 'three/addons/postprocessing/UnrealBloomPass.js';
import { OutputPass } from 'three/addons/postprocessing/OutputPass.js';
import { SMAAPass } from 'three/addons/postprocessing/SMAAPass.js';
import { createLibrary, BRAND } from './materials.js';
import { createBatcher } from './batch.js';
import { makePerson } from './people.js';

const K = .65, W = 64 * K, D = 42 * K, WH = 3.9;       // layout scale (baseline units * K = meters)
const u = v => v * K;
const hash = (s) => { let h = 2166136261; for (const c of String(s)) { h ^= c.charCodeAt(0); h = Math.imul(h, 16777619); } return h >>> 0; };

let ZONES = [];
const DEFAULT_LABELS = { growth: 'قسم النمو والمبيعات', support: 'خدمة العملاء', finance: 'الحسابات والفواتير', eng: 'الهندسة', qa: 'جودة الخدمات' };
const OWNER = { x: u(41), z: u(21), w: u(20), d: u(11) };
const MEET = { x: u(3), z: u(34), w: u(20), d: u(8) };
const PANTRY = { x: u(47), z: u(34), w: W - u(47) - .4, d: D - u(34) - .4 };
const RECEP = { cx: u(33), z0: u(34) };
const FEM_WORDS = /مديرة|كاتبة|أخصائية|مسؤولة|مطوّرة|مطورة|مختبِرة|مراجعة|سكرتيرة|محاسبة|متابعة|مهندسة|رئيسة/;

const CSS = `
.os3-bar{position:absolute;top:8px;left:8px;right:8px;display:flex;flex-wrap:wrap;gap:6px;z-index:3;direction:rtl;pointer-events:none}
.os3-bar button{pointer-events:auto;background:rgba(20,54,90,.92);color:#F7E2A1;border:1px solid #DDB255;border-radius:9px;padding:5px 10px;font:12px Tahoma,Arial,sans-serif;cursor:pointer}
.os3-bar button.gold{background:#DDB255;color:#14365A;font-weight:700}
.os3-tip{position:absolute;bottom:8px;right:10px;color:#14365A;font-size:11px;background:rgba(255,252,246,.8);border-radius:8px;padding:2px 8px;pointer-events:none}
.os3{position:relative;width:100%;height:100%;overflow:hidden;background:#cdd6e0;font-family:Tahoma,Arial,sans-serif}
.os3 canvas{position:absolute;inset:0;width:100%;height:100%;display:block;touch-action:none}
.os3-tags{position:absolute;inset:0;pointer-events:none;overflow:hidden}
.os3-tag{position:absolute;transform:translate(-50%,-100%);background:rgba(255,252,246,.96);color:#2a2118;border-radius:9px;padding:3px 9px;font-size:12px;line-height:1.25;text-align:center;box-shadow:0 2px 8px rgba(0,0,0,.35);white-space:nowrap;pointer-events:auto;cursor:pointer;border-right:4px solid var(--c,#22c55e);border-top:2px solid #DDB255}
.os3-tag.far i{display:none}.os3-tag.far{padding:1px 6px}.os3-tag b{display:block;font-size:13px}.os3-tag i{font-style:normal;opacity:.75;font-size:11px}
.os3-tag u{position:absolute;top:-8px;left:-6px;background:#e11d48;color:#fff;border-radius:10px;font-size:10px;padding:1px 6px;text-decoration:none}
.os3-room{background:linear-gradient(135deg,#14365A,#0A1A2E);color:#F7E2A1;font-weight:bold;font-size:12px;pointer-events:none;border:0;padding:3px 10px}
.os3-load{position:absolute;inset:0;display:flex;flex-direction:column;gap:10px;align-items:center;justify-content:center;background:#0f2238;color:#F7E2A1;z-index:5;transition:opacity .5s}
.os3-load i{display:block;width:240px;height:6px;background:rgba(255,255,255,.15);border-radius:4px;overflow:hidden}.os3-load i b{display:block;height:100%;width:0;background:#DDB255;transition:width .2s}
.os3-joy{position:absolute;left:18px;bottom:70px;width:110px;height:110px;border-radius:50%;background:rgba(255,248,235,.18);border:2px solid rgba(247,226,161,.6);display:none;touch-action:none;z-index:4}
.os3-joy div{position:absolute;left:35px;top:35px;width:40px;height:40px;border-radius:50%;background:rgba(247,226,161,.85)}
`;

function injectCss() {
  if (document.getElementById('os3-css')) return;
  const s = document.createElement('style'); s.id = 'os3-css'; s.textContent = CSS; document.head.appendChild(s);
}

export async function mount(host, data, onSelect, opts = {}) {
  injectCss();
  const base = opts.base ?? new URL('../', import.meta.url).href;
  let low = !!opts.low;
  host.innerHTML = '';
  const root = document.createElement('div'); root.className = 'os3'; host.appendChild(root);
  const cv = document.createElement('canvas'); root.appendChild(cv);
  const tagsEl = document.createElement('div'); tagsEl.className = 'os3-tags'; root.appendChild(tagsEl);
  const loadEl = document.createElement('div'); loadEl.className = 'os3-load'; loadEl.innerHTML = '<div>جاري تجهيز المكتب…</div><i><b></b></i>'; root.appendChild(loadEl);
  const progress = loadEl.querySelector('b');

  let renderer;
  try {
    renderer = new T.WebGLRenderer({ canvas: cv, antialias: low, powerPreference: 'high-performance' });
  } catch (e) { root.innerHTML = '<div style="padding:20px;color:#fff">WebGL غير متاح — استخدم الوضع ثنائي الأبعاد.</div>'; throw e; }
  renderer.outputColorSpace = T.SRGBColorSpace;
  renderer.toneMapping = T.ACESFilmicToneMapping; renderer.toneMappingExposure = 1.25;
  renderer.shadowMap.enabled = true; renderer.shadowMap.autoUpdate = false; renderer.shadowMap.type = T.PCFSoftShadowMap;
  const DPR = () => Math.min(window.devicePixelRatio || 1, low ? 1 : 1.5);
  renderer.setPixelRatio(DPR());

  const scene = new T.Scene();
  scene.background = new T.Color(0xcfd9e4);
  const cam = new T.PerspectiveCamera(45, 1, .1, 400);

  const M = createLibrary(base, renderer, low);
  const world = new T.Group(); scene.add(world);
  const disposables = [];

  // ---------- load assets
  const MODELS = ['Sofa_01', 'sofa_02', 'sofa_03', 'ArmChair_01', 'modern_arm_chair_01', 'mid_century_lounge_chair', 'coffee_table_round_01', 'modern_coffee_table_01', 'desk_lamp_arm_01',
    'Chandelier_01', 'Chandelier_02', 'Chandelier_03', 'fancy_picture_frame_01', 'fancy_picture_frame_02', 'hanging_picture_frame_01', 'hanging_picture_frame_02', 'hanging_picture_frame_03',
    'potted_plant_01', 'potted_plant_02', 'potted_plant_04', 'wall_clock', 'modern_wooden_cabinet', 'drawer_cabinet', 'vintage_grandfather_clock_01', 'stationery_supplies', 'standing_picture_frame_01',
    'standing_picture_frame_02', 'modern_ceiling_lamp_01', 'side_table_01', 'ornate_mirror_01', 'marble_bust_01', 'brass_vase_01', 'ceramic_vase_01', 'tea_set_01', 'office_notepads', 'calathea_orbifolia_01',
    'ClassicConsole_01', 'Ottoman_01', 'mantel_clock_01', 'ceramic_vase_02', 'wooden_bookshelf_worn', 'book_encyclopedia_set_01'];
  const gltf = new GLTFLoader(); gltf.setMeshoptDecoder(MeshoptDecoder); const models = {};
  let done = 0; const total = MODELS.length + 3;
  const tick = () => { done++; progress.style.width = (done / total * 100) + '%'; };
  const envP = new RGBELoader().loadAsync(base + 'assets/hdri/photo_studio_loft_hall_1k.hdr').then(h => { tick(); return h; });
  const logoP = new Promise(res => new T.TextureLoader().load(opts.logo || (base + 'logo.png'), t => { t.colorSpace = T.SRGBColorSpace; t.anisotropy = 8; tick(); res(t); }, undefined, () => { tick(); res(null); }));
  await Promise.all([
    ...MODELS.map(n => gltf.loadAsync(base + `assets/models/${n}.glb`).then(g => { models[n] = g.scene; tick(); }).catch(() => { tick(); })),
  ]);
  const hdr = await envP; const logoTex = await logoP;
  const pm = new T.PMREMGenerator(renderer); pm.compileEquirectangularShader();
  hdr.mapping = T.EquirectangularReflectionMapping;
  const envRT = pm.fromEquirectangular(hdr); scene.environment = envRT.texture; hdr.dispose();

  // ---------- helpers
  const Bt = createBatcher();
  const { box, rbox, cyl, sph, plane } = Bt;
  const solids = Bt.solids;
  const tagList = [];
  const lightsBudget = low ? 3 : 5;
  const pointLights = [];
  function pointLight(x, y, z, color, intensity, dist) { if (pointLights.length >= lightsBudget) return; const l = new T.PointLight(color, intensity, dist, 1.6); l.position.set(x, y, z); scene.add(l); pointLights.push(l); }

  /** place a loaded glTF model: scale to target h / w / d (meters) or s, sit on y */
  function place(name, o = {}) {
    const src = models[name]; if (!src) return null;
    const m = src.clone(true);
    const bb = new T.Box3().setFromObject(m), sz = bb.getSize(new T.Vector3());
    let s = o.s ?? 1;
    if (o.h) s = o.h / sz.y; else if (o.w) s = o.w / sz.x; else if (o.d) s = o.d / sz.z;
    const g = new T.Group(); g.add(m); m.scale.setScalar(s);
    const bb2 = new T.Box3().setFromObject(m); const c = bb2.getCenter(new T.Vector3());
    m.position.set(-c.x, -bb2.min.y, -c.z);
    g.position.set(o.x || 0, o.y || 0, o.z || 0); g.rotation.y = o.ry || 0;
    m.traverse(n => { if (n.isMesh) { n.castShadow = o.cast !== false; n.receiveShadow = true; if (n.material && !n.material.userData.t) { n.material.userData.t = 1; n.material.envMapIntensity = o.env ?? .7; } } });
    world.add(g);
    if (o.solid) { const e = new T.Box3().setFromObject(g); solids.push([e.min.x - .05, e.min.z - .05, e.max.x + .05, e.max.z + .05]); }
    return g;
  }
  const blob = (x, z, w, d, op = 1) => { const g = new T.PlaneGeometry(w, d); Bt.add(g, M.blob, x, .014, z, -Math.PI / 2, 0, 0, true); };

  // ---------- SHELL: floor, walls, windows, ceiling
  // exterior context
  Bt.box(W + 14, .3, D + 14, M.stone, W / 2, -.2, D / 2);
  Bt.box(W + 1.2, .2, D + 1.2, M.concrete, W / 2, -.12, D / 2);
  { const g = new T.PlaneGeometry(W, D); const m = M.parquet; Bt.add(g, m, W / 2, .0, D / 2, -Math.PI / 2, 0, 0); }

  // wall helper along X (z fixed) or Z (x fixed); gaps: {a,b,y0,y1}
  function wall(axis, fixed, a0, a1, h, th, mat, gaps = [], solid = true) {
    gaps = gaps.slice().sort((p, q) => p.a - q.a);
    const seg = (s, e, y0, y1, isSolid) => {
      if (e - s < .01 || y1 - y0 < .01) return;
      const len = e - s, mid = (s + e) / 2, hh = y1 - y0, my = (y0 + y1) / 2;
      if (axis === 'x') { Bt.box(len, hh, th, mat, mid, my, fixed); if (isSolid && solid) solids.push([s, fixed - th / 2, e, fixed + th / 2]); }
      else { Bt.box(th, hh, len, mat, fixed, my, mid); if (isSolid && solid) solids.push([fixed - th / 2, s, fixed + th / 2, e]); }
    };
    let cur = a0;
    for (const g of gaps) {
      seg(cur, g.a, 0, h, true);
      if (g.y0 > 0) { seg(g.a, g.b, 0, g.y0, true); }
      if (g.y1 < h) seg(g.a, g.b, g.y1, h, false);
      cur = g.b;
    }
    seg(cur, a1, 0, h, true);
  }
  const TH = .3;
  // north wall with 8 window bays
  const bay = W / 8, winGaps = [];
  for (let i = 0; i < 8; i++) winGaps.push({ a: i * bay + .9, b: (i + 1) * bay - .9, y0: .9, y1: 3.35 });
  wall('x', 0, 0, W, WH, TH, M.wall, winGaps);
  // south wall: low (cut-away for orbit), upper part toggled in walk mode; entrance gap
  const southGaps = [{ a: RECEP.cx - 1.6, b: RECEP.cx + 1.6, y0: 0, y1: 2.6 }];
  wall('x', D, 0, W, 1.0, TH, M.wall, southGaps);
  // west + east walls full height (east has windows near owner/pantry)
  wall('z', 0, 0, D, WH, TH, M.wall);
  const eastGaps = [{ a: OWNER.z + 1.3, b: OWNER.z + 3.1, y0: .9, y1: 3.2 }, { a: OWNER.z + 4.1, b: OWNER.z + 5.9, y0: .9, y1: 3.2 },
    { a: u(8), b: u(8) + 2.6, y0: .9, y1: 3.2 }, { a: u(26), b: u(26) + 2.6, y0: .9, y1: 3.2 }, { a: u(35), b: u(35) + 2.2, y0: .9, y1: 3.2 }, { a: u(39), b: u(39) + 2.2, y0: .9, y1: 3.2 }];
  wall('z', W, 0, D, WH, TH, M.wall, eastGaps);

  // upper south wall (walk mode only)
  const southUpper = new T.Group(); southUpper.visible = false; world.add(southUpper);
  {
    const b2 = createBatcher();
    const gA = RECEP.cx - 1.6, gB = RECEP.cx + 1.6;
    b2.box(gA, WH - 1, TH, M.wall, gA / 2, 1 + (WH - 1) / 2, D);
    b2.box(W - gB, WH - 1, TH, M.wall, gB + (W - gB) / 2, 1 + (WH - 1) / 2, D);
    b2.box(gB - gA, WH - 2.6, TH, M.wall, (gA + gB) / 2, 2.6 + (WH - 2.6) / 2, D);
    // windows in the south wall too (daylight in walk mode)
    b2.flush(southUpper);
  }
  // glass entrance doors
  Bt.box(.06, 2.5, 3.2, M.glassBlue, RECEP.cx, 1.25, D, Math.PI / 2); // along x -> rotate
  // (rotate: box(w=.06,h,d=3.2) rotated by PI/2 gives 3.2 along x)
  Bt.box(3.3, .08, .12, M.gold, RECEP.cx, 2.55, D); Bt.box(.06, 2.5, .14, M.gold, RECEP.cx, 1.25, D); Bt.box(.06, 2.5, .14, M.gold, RECEP.cx - 1.6, 1.25, D); Bt.box(.06, 2.5, .14, M.gold, RECEP.cx + 1.6, 1.25, D);
  Bt.box(.08, .9, .06, M.gold, RECEP.cx - .12, 1.1, D + .1); Bt.box(.08, .9, .06, M.gold, RECEP.cx + .12, 1.1, D + .1);

  // windows: glass + dark-bronze frames (north wall)
  for (let i = 0; i < 8; i++) {
    const x0 = i * bay + .9, x1 = (i + 1) * bay - .9, cx = (x0 + x1) / 2, ww = x1 - x0, wh = 3.35 - .9, cy = .9 + wh / 2;
    Bt.box(ww, wh, .04, M.glassWin, cx, cy, -.02);
    Bt.box(ww + .1, .09, .22, M.trim, cx, .9, .06); // sill
    Bt.box(ww, .05, .1, M.black, cx, .9 + wh * .66, -.02); Bt.box(.05, wh, .1, M.black, cx, cy, -.02);
    Bt.box(.05, wh, .1, M.black, x0, cy, -.02); Bt.box(.05, wh, .1, M.black, x1, cy, -.02); Bt.box(ww, .05, .1, M.black, cx, 3.35, -.02); Bt.box(ww, .05, .1, M.black, cx, .92, -.02);
    // roller blinds half pulled (cream)
    Bt.box(ww - .1, .5 + (i % 3) * .25, .03, M.fabricGray === null ? M.white : M.white, cx, 3.33 - (.25 + (i % 3) * .125), .1);
  }
  // east wall windows
  eastGaps.forEach(g => { const len = g.b - g.a, cz = (g.a + g.b) / 2, wh = g.y1 - g.y0; Bt.box(.04, wh, len, M.glassWin, W + .02, g.y0 + wh / 2, cz); Bt.box(.1, .05, len, M.black, W, g.y0 + wh / 2, cz); Bt.box(.1, wh, .05, M.black, W, g.y0 + wh / 2, cz); Bt.box(.2, .08, len + .1, M.trim, W - .05, g.y0, cz); });

  // baseboards, wainscot (side walls), crown
  Bt.box(W, .14, .05, M.trim, W / 2, .07, .17); Bt.box(W, .14, .05, M.trim, W / 2, .07, D - .17); Bt.box(.05, .14, D, M.trim, .17, .07, D / 2); Bt.box(.05, .14, D, M.trim, W - .17, .07, D / 2);
  Bt.box(W, .12, .12, M.trim, W / 2, WH - .06, .1); Bt.box(.12, .12, D, M.trim, .1, WH - .06, D / 2); Bt.box(.12, .12, D, M.trim, W - .1, WH - .06, D / 2);
  // wood wainscot on the west wall + gold line
  Bt.box(.06, 1.1, D - .4, M.walnutDark, .18, .6, D / 2); Bt.box(.07, .03, D - .4, M.gold, .2, 1.17, D / 2);

  const Bc = createBatcher(); const ceilingG = new T.Group(); ceilingG.visible = false; world.add(ceilingG);
  // ceiling (single-sided: invisible from above) + LED panels + AC slots
  {
    const g = new T.PlaneGeometry(W, D); g.rotateX(Math.PI / 2); // facing down
    Bc.add(g, M.ceiling, W / 2, WH, D / 2, 0, 0, 0);
    // downlight-style LED panels in a grid
    for (let x = 2.4; x < W - 1; x += 3.2) for (let z = 2.2; z < D - 1; z += 3.2) {
      const inOwner = x > OWNER.x - .2 && z > OWNER.z - .2 && z < OWNER.z + OWNER.d;
      if (inOwner) continue;
      Bc.box(1.2, .03, .6, M.panelLight, x, WH - .015, z);
      Bc.box(1.28, .02, .68, M.trim, x, WH - .005, z);
    }
  }
  Bc.flush(ceilingG);

  // ---------- department zones
  const floorData = (data && data.floor) || [];
  const depts = Object.assign({}, DEFAULT_LABELS, (data && data.depts) || {});
  const isSec = (e) => e.key === 'secretary' || e.key === 'sec' || e.name === 'هالة';
  const isCoo = (e) => e.key === 'coo' || e.dept === 'exec';
  const secEmp = floorData.find(isSec), cooEmp = floorData.find(isCoo);
  const deskEmps = floorData.filter(e => e !== secEmp && e !== cooEmp);
  {
    const order = Object.keys(depts); const cnt = {};
    deskEmps.forEach(e => { const k = e.dept || 'mgmt'; cnt[k] = (cnt[k] || 0) + 1; if (!order.includes(k)) order.push(k); });
    const keys = order.filter(k => cnt[k]);
    const n = keys.length, nB = n > 4 ? Math.min(Math.floor(n / 2), 5) : 0, nA = n - nB;
    const mk = (ks, x0, x1, z, d) => { const tot = ks.reduce((a, k) => a + Math.max(cnt[k], 3), 0); let x = x0; return ks.map(k => { const w = (x1 - x0) * Math.max(cnt[k], 3) / tot; const r = { key: k, x, z, w, d, rug: ['carpetNavy', 'carpetBlue', 'carpetSlate'][ZONES.length % 3] }; x += w; ZONES.push(r); return r; }); };
    mk(keys.slice(0, nA), u(3), u(61), u(6), u(12)); mk(keys.slice(nA), u(3), u(39), u(21), u(11));
  }
  const zoneOf = (e) => (e.dept || 'mgmt');
  const people = [];
  const chairsByPerson = [];
  const deskSpots = [];

  function carpetRect(cx, cz, w, d, mat, border) {
    plane(w, d, mat, cx, .012, cz, -Math.PI / 2);
    if (border) { const t = .06; [[0, -d / 2], [0, d / 2]].forEach(p => box(w, .004, t, M.goldSoft, cx, .014, cz + p[1])); [-w / 2, w / 2].forEach(x => box(t, .004, d, M.goldSoft, cx + x, .014, cz)); }
  }
  function officeChair(x, z, ry, mat) {
    Bt.push(x, 0, z, ry);
    const fab = mat || M.fabricChar;
    cyl(.025, .025, .28, M.chrome, 0, .28, 0, 10);
    cyl(.05, .04, .16, M.blackPlastic, 0, .14, 0, 12);
    for (let i = 0; i < 5; i++) { const a = i / 5 * Math.PI * 2; box(.3, .025, .045, M.blackPlastic, Math.sin(a) * .15, .06, Math.cos(a) * .15, a + Math.PI / 2); cyl(.025, .025, .03, M.blackPlastic, Math.sin(a) * .29, .035, Math.cos(a) * .29, 8); }
    rbox(.5, .09, .48, .035, fab, 0, .46, 0);
    rbox(.46, .52, .07, .03, fab, 0, .8, -.25, 0, -.12);
    rbox(.36, .12, .06, .03, M.blackPlastic, 0, 1.12, -.29, 0, -.12);
    [-1, 1].forEach(s => { box(.03, .22, .03, M.blackPlastic, s * .27, .6, -.05); rbox(.06, .035, .26, .015, M.blackPlastic, s * .27, .72, .02); });
    Bt.pop();
  }
  function monitor(x, z, ry, k) {
    Bt.push(x, .75, z, ry);
    rbox(.62, .37, .02, .008, M.blackPlastic, 0, .3, 0);
    plane(.6, .335, M.screens[k % 4], 0, .3, .0125);
    box(.04, .24, .02, M.black, 0, .12, -.03); box(.2, .012, .14, M.black, 0, .006, -.03);
    Bt.pop();
  }
  function desk(x, z, i) {
    // desk faces -z (monitor toward the back); person sits at +z
    Bt.push(x, 0, z, 0);
    rbox(1.7, .035, .8, .012, M.walnutDesk, 0, .74, 0);
    box(.04, .72, .72, M.white, -.78, .36, 0); box(.04, .72, .72, M.white, .78, .36, 0);
    box(1.52, .32, .02, M.white, 0, .55, -.34); // modesty panel
    box(.4, .5, .62, M.white, .52, .5, .0); // drawer pedestal
    box(.36, .12, .02, M.walnutDesk, .52, .66, .31); box(.36, .12, .02, M.walnutDesk, .52, .5, .31); box(.36, .12, .02, M.walnutDesk, .52, .34, .31);
    [.66, .5, .34].forEach(y => box(.12, .012, .012, M.chrome, .52, y + .02, .322));
    Bt.pop();
    monitor(x, z - .22, 0, i);
    if (i % 3 === 0) monitor(x - .5, z - .2, .35, i + 1);
    // keyboard + mouse + pad
    Bt.push(x, .758, z, 0);
    rbox(.42, .012, .14, .005, M.whiteGloss, -.02, 0, .17); rbox(.065, .02, .1, .01, M.whiteGloss, .3, .004, .18);
    box(.44, .002, .02, M.black, -.02, .008, .13);
    Bt.pop();
    // mug, notebook, pen cup, plant etc varied
    Bt.push(x, .758, z, 0);
    const v = i % 4;
    if (v === 0) { cyl(.04, .035, .09, M.ceramic, -.68, .045, .08, 14); }
    if (v === 1) { rbox(.2, .014, .27, .004, M.navy, -.6, .007, .15, .3); box(.19, .004, .26, M.white, -.6, .017, .15, .3); }
    if (v === 2) { cyl(.04, .04, .1, M.navy, .65, .05, -.1, 14); cyl(.04, .04, .1, M.gold, .72, .05, -.18, 14); }
    if (v === 3) { cyl(.04, .035, .09, M.white, .66, .045, .2, 14); rbox(.2, .014, .27, .004, M.cork, -.62, .007, .16, -.2); }
    Bt.pop();
    blob(x, z + .05, 2.1, 1.3);
    Bt.solid(1.8, .9, 0, 0); solids.pop(); solids.push([x - .95, z - .5, x + .95, z + .45]);
    if (i % 4 === 1) place('desk_lamp_arm_01', { x: x - .72, y: .758, z: z - .15, ry: .6, h: .5 });
    if (i % 5 === 2) place('potted_plant_04', { x: x + .7, y: .758, z: z - .2, h: .22 });
    if (i % 6 === 4) place('stationery_supplies', { x: x - .7, y: .758, z: z + .1, ry: .5, w: .26 });
    if (i % 7 === 3) place('standing_picture_frame_01', { x: x + .74, y: .758, z: z + .1, ry: -.4, h: .2 });
  }

  function zoneEmployees(key) { return deskEmps.filter(e => zoneOf(e) === key); }
  const seatForKey = {};
  let deskIdx = 0;
  const personMeta = (e, idx) => {
    const h = hash(e.key || e.name);
    const av = e.avatar || '';
    let female = e.gender ? e.gender === 'f' : (/👩/.test(av) ? true : /👨|🧑|🧔/.test(av) ? (FEM_WORDS.test(e.title || '') ? true : false) : FEM_WORDS.test(e.title || ''));
    const hijab = e.hijab !== undefined ? e.hijab : (female && h % 3 === 0);
    return { female, hijab, suit: e.suit ?? (/مدير|المحاسب|مالك/.test(e.title || '') && !female) };
  };

  ZONES.forEach(zn => {
    const list = zoneEmployees(zn.key);
    const cols = Math.max(1, Math.min(3, Math.floor((zn.w - 1.0) / 1.9), Math.ceil(list.length / 2)));
    const rows = Math.max(1, Math.ceil(list.length / cols));
    const px = Math.min(3.0, (zn.w - 1.6) / cols), pz = Math.min(2.7, (zn.d - 1.4) / rows);
    const startX = zn.x + zn.w / 2 - px * (cols - 1) / 2, startZ = zn.z + (zn.d - pz * (rows - 1)) / 2 - .35;
    carpetRect(zn.x + zn.w / 2, zn.z + zn.d / 2, zn.w - .8, zn.d - .6, M[zn.rug], true);
    tagList.push({ room: true, text: depts[zn.key] || zn.key, p: new T.Vector3(zn.x + zn.w / 2, WH + .25, zn.z + .9) });
    list.forEach((e, k) => {
      const c = k % cols, r = Math.floor(k / cols);
      const dx = startX + c * px, dz = startZ + r * pz;
      desk(dx, dz, deskIdx++);
      const cz = dz + .78 + (k % 2) * .06;
      const ry = Math.PI + ((hash(e.key) % 7) - 3) * .08;
      officeChair(dx, cz, ry, [M.fabricChar, M.fabricNavy, M.leatherBlack][k % 3]);
      deskSpots.push({ e, x: dx, z: cz, ry: Math.PI, zone: zn });
    });
    // glass partitions between desk columns (low screens)
    for (let c = 1; c < cols; c++) for (let r = 0; r < rows; r++) {
      const sx = startX + (c - .5) * px, sz = startZ + r * pz - .05;
      Bt.box(.03, .5, .9, M.glassBlue, sx, 1.0, sz); Bt.box(.035, .03, .92, M.chrome, sx, 1.26, sz);
    }
    // pendant lights above zone (two linear pendants)
    for (let k = 0; k < 2; k++) {
      const x = zn.x + zn.w * (.3 + .4 * k), z = zn.z + zn.d / 2;
      cyl(.012, .012, WH - 3, M.black, x, (WH + 3) / 2, z, 6);
      const lg = new T.LatheGeometry([new T.Vector2(.12, .22), new T.Vector2(.42, .0), new T.Vector2(.43, .02), new T.Vector2(.16, .24)], 24); lg.translate(0, 0, 0);
      Bt.add(lg, M.navyDark, x, 2.8, z, 0, 0, 0, true);
      cyl(.2, .2, .02, M.gold, x, 2.8 + .03, z, 18);
      cyl(.17, .17, .012, M.warmGlow, x, 2.82, z, 18);
    }
  });
  // zone dividers: glass + frames between zones
  const gw = (x, z, len, axis) => { // axis 'z' = wall along z at fixed x
    if (axis === 'z') { Bt.box(.05, 2.5, len, M.glass, x, 1.25, z); Bt.box(.06, .06, len, M.chrome, x, 2.5, z); Bt.box(.06, .06, len, M.chrome, x, .03, z); solids.push([x - .04, z - len / 2, x + .04, z + len / 2]); }
    else { Bt.box(len, 2.5, .05, M.glass, x, 1.25, z); Bt.box(len, .06, .06, M.chrome, x, 2.5, z); Bt.box(len, .06, .06, M.chrome, x, .03, z); solids.push([x - len / 2, z - .04, x + len / 2, z + .04]); }
  };
  ZONES.forEach((zn, k) => { const nx = ZONES[k + 1]; if (nx && nx.z === zn.z) gw(zn.x + zn.w, zn.z + zn.d / 2, zn.d - .6, 'z'); });
  // frosted band + logo etching on the divider facing the corridor
  

  // ---------- Reception
  {
    const cx = RECEP.cx, z0 = RECEP.z0;
    carpetRect(cx, z0 + 2.6, 8, 4.4, M.carpetSand, true);
    carpetRect(cx, z0 + 1.7, 3.8, 1.6, M.carpetNavyRich, true);
    tagList.push({ room: true, text: 'الاستقبال', p: new T.Vector3(cx, WH + .25, z0 + .6) });
    // feature wall (navy fluted panel + gold frame + logo) facing south
    const fz = z0 + .15;
    box(6.4, 3.3, .22, M.navy, cx, 1.65, fz); solids.push([cx - 3.2, fz - .11, cx + 3.2, fz + .11]);
    for (let i = 0; i < 40; i++) box(.05, 3.0, .06, M.navyDark, cx - 3.0 + i * .155, 1.65, fz + .14);
    box(6.6, .08, .26, M.gold, cx, 3.34, fz); box(6.6, .08, .26, M.gold, cx, .45, fz); box(.08, 2.97, .26, M.gold, cx - 3.3, 1.9, fz); box(.08, 2.97, .26, M.gold, cx + 3.3, 1.9, fz);
    box(2.0, 2.0, .04, M.navyDark, cx, 2.15, fz + .19);
    // lit brand panel
    if (logoTex) { const lm = new T.Mesh(new T.PlaneGeometry(1.5, 1.5 * (logoTex.image ? logoTex.image.height / logoTex.image.width : 1)), new T.MeshBasicMaterial({ map: logoTex, transparent: true })); lm.position.set(cx, 2.35, fz + .215); world.add(lm); }
    const txt = M._canvasTex(1024, 192, (c, w, h) => { c.clearRect(0, 0, w, h); const gr = c.createLinearGradient(0, 0, 0, h); gr.addColorStop(0, '#fbe9ad'); gr.addColorStop(.5, '#DDB255'); gr.addColorStop(1, '#a8802c'); c.fillStyle = gr; c.font = 'bold 120px Georgia,serif'; c.textAlign = 'center'; c.textBaseline = 'middle'; c.fillText('TOURFECTO', w / 2, h / 2); });
    const tm = new T.Mesh(new T.PlaneGeometry(3.6, .68), new T.MeshBasicMaterial({ map: txt, transparent: true })); tm.position.set(cx, 1.3, fz + .215); world.add(tm);
    // under-glow strip
    box(6.0, .03, .05, M.warmGlow, cx, .6, fz + .17);
    // reception desk (curved-look: three segments) walnut + marble top + LED
    const dz = z0 + 2.4;
    box(4.4, 1.05, .8, M.walnutDark, cx, .525, dz); box(4.55, .06, .95, M.marble, cx, 1.08, dz);
    for (let i = 0; i < 22; i++) box(.05, 1.0, .03, M.walnutDesk, cx - 2.1 + i * .2, .52, dz + .42);
    box(4.2, .03, .04, M.warmGlow, cx, .12, dz + .43);
    box(.9, .75, .7, M.walnutDark, cx - 2.55, .38, dz + .0); // return
    solids.push([cx - 2.3, dz - .5, cx + 2.3, dz + .5]);
    box(1.5, .06, .3, M.gold, cx, 1.14, dz + .35); // nameplate
    monitor(cx - 1.2, dz - .15, Math.PI, 2); // staff-side monitor facing receptionist? keeps desk lived-in
    blob(cx, dz, 5.2, 1.6);
    // lounge seating
    place('sofa_02', { x: cx - 3.7, y: 0, z: z0 + 3.9, ry: Math.PI / 2 + .0, w: 2.1, solid: true });
    place('sofa_03', { x: cx + 3.6, y: 0, z: z0 + 3.9, ry: -Math.PI / 2, w: 2.5, solid: true });
    place('coffee_table_round_01', { x: cx - 1.7, y: 0, z: z0 + 4.0, w: 1.0, solid: true });
    place('ArmChair_01', { x: cx + 1.7, y: 0, z: z0 + 4.2, ry: Math.PI * .75, h: .95, solid: true });
    place('side_table_01', { x: cx - 3.6, y: 0, z: z0 + 5.1, h: .5 });
    place('potted_plant_01', { x: cx - 4.0, y: 0, z: z0 + .8, h: 1.7, solid: true }); place('potted_plant_01', { x: cx + 4.0, y: 0, z: z0 + .8, h: 1.7, solid: true });
    place('Chandelier_02', { x: cx, y: WH - 1.9, z: z0 + 3.3, s: 2.2, env: 1 });
    cyl(.01, .01, 1.0, M.gold, cx, WH - .5, z0 + 3.3, 6);
    place('wall_clock', { x: cx + 4.8, y: 2.3, z: z0 + .26, ry: 0, w: .5, cast: false });
    pointLight(cx, WH - 1.2, z0 + 3.3, 0xffd9a0, 6, 12);
  }

  // ---------- Owner's office
  const ownerPersonSpot = {};
  {
    const { x: x0, z: z0, w, d } = OWNER;
    const cx = x0 + w / 2;
    // marble floor + gold inlay
    plane(w - .2, d - .1, M.marble, cx, .008, z0 + d / 2, -Math.PI / 2);
    plane(w - .5, .05, M.goldSoft, cx, .01, z0 + d - .25, -Math.PI / 2);
    tagList.push({ room: true, text: 'مكتب عمر — المالك', p: new T.Vector3(cx, WH + .25, z0 + .9) });
    // walnut paneling on north wall, south wall, east wall (inside face) + gold trim
    const pan = (x, z, len, axis, ry) => {
      Bt.push(x, 0, z, ry || 0);
      const n = Math.floor(len / 1.3);
      box(len, 3.4, .05, M.walnutDark, 0, 1.7, 0);
      for (let i = 0; i < n; i++) { const px = -len / 2 + .65 + i * (len - 1.3) / Math.max(1, n - 1); rbox(1.12, 2.35, .035, .006, M.walnutDesk, px, 1.55, .04); box(1.14, .025, .04, M.gold, px, 2.76, .05); box(1.14, .025, .04, M.gold, px, .35, .05); }
      box(len, .08, .1, M.gold, 0, 3.4, .06); box(len, .12, .08, M.walnutDark, 0, .06, .05);
      box(len - .1, .03, .04, M.warmGlowSoft, 0, 3.32, .1); // cove light
      Bt.pop();
    };
    pan(cx, z0 + .2, w - .3, 'x', 0);           // north (faces +z)
    // lintel ring around windows on east wall -> use panel segments between windows
    Bt.push(x0 + w - .2, 0, z0 + d / 2, -Math.PI / 2);
    for (const seg of [[-d / 2 + .6, .3], [d / 2 - .8, .3]]) { }
    Bt.pop();
    // west glass wall w/ door gap near the south end (z0+d-2 .. +1)
    const dg = z0 + d - 2.2;
    Bt.box(.05, 3.0, dg - z0 - .1, M.glass, x0, 1.5, (z0 + dg) / 2); solids.push([x0 - .05, z0, x0 + .05, dg]);
    Bt.box(.05, .5, 2.0, M.frosted, x0, 1.1, (z0 + dg) / 2 - 1);
    Bt.box(.06, .06, dg - z0, M.gold, x0, 3.0, (z0 + dg) / 2); Bt.box(.07, 3.0, .08, M.gold, x0, 1.5, z0); Bt.box(.07, 3.0, .08, M.gold, x0, 1.5, dg);
    Bt.box(.05, .6, z0 + d - dg - .05, M.glass, x0, 2.7, (dg + z0 + d) / 2); Bt.box(.07, .07, z0 + d - dg, M.gold, x0, 2.4, (dg + z0 + d) / 2);
    Bt.box(.06, 3.0, .08, M.gold, x0, 1.5, z0 + d - .05);
    // north wall door from secretary side
    const door = { a: x0 + 5.2, b: x0 + 6.4 };
    // logo wall behind desk (north)
    box(4.4, 2.4, .08, M.navy, cx, 1.9, z0 + .3 + .08); box(4.6, .08, .12, M.gold, cx, 3.14, z0 + .4); box(4.6, .08, .12, M.gold, cx, .66, z0 + .4); box(.08, 2.5, .12, M.gold, cx - 2.3, 1.9, z0 + .4); box(.08, 2.5, .12, M.gold, cx + 2.3, 1.9, z0 + .4);
    if (logoTex) { const lm = new T.Mesh(new T.PlaneGeometry(1.4, 1.4 * (logoTex.image ? logoTex.image.height / logoTex.image.width : 1)), new T.MeshBasicMaterial({ map: logoTex, transparent: true })); lm.position.set(cx, 2.3, z0 + .46); world.add(lm); }
    const lt = M._canvasTex(1024, 160, (c, ww, hh) => { c.clearRect(0, 0, ww, hh); const gr = c.createLinearGradient(0, 0, 0, hh); gr.addColorStop(0, '#fbe9ad'); gr.addColorStop(.5, '#DDB255'); gr.addColorStop(1, '#a8802c'); c.fillStyle = gr; c.font = 'bold 100px Georgia,serif'; c.textAlign = 'center'; c.textBaseline = 'middle'; c.fillText('TOURFECTO', ww / 2, hh / 2); });
    const ltm = new T.Mesh(new T.PlaneGeometry(2.6, .4), new T.MeshBasicMaterial({ map: lt, transparent: true })); ltm.position.set(cx, 1.3, z0 + .46); world.add(ltm);
    // executive desk
    const dz = z0 + 2.5;
    box(2.5, .08, 1.15, M.walnutDark, cx, .74, dz); box(2.56, .02, 1.2, M.gold, cx, .785, dz);
    rbox(1.9, .012, .85, .01, M.leatherBrown, cx, .795, dz + .02);
    box(.1, .72, 1.05, M.walnutDark, cx - 1.1, .36, dz); box(.1, .72, 1.05, M.walnutDark, cx + 1.1, .36, dz);
    box(2.2, .5, .04, M.walnutDark, cx, .5, dz - .45);
    for (let i = 0; i < 5; i++) box(.4, .62, .03, M.walnutDesk, cx - .95 + i * .475, .35, dz + .46, 0), 0;
    box(.9, .5, .9, M.walnutDark, cx + .7, .4, dz); // pedestal
    [.55, .38, .22].forEach(y => { box(.8, .14, .02, M.walnutDesk, cx + .7, y, dz + .46); box(.14, .012, .012, M.gold, cx + .7, y, dz + .48); });
    monitor(cx - .1, dz - .25, 0, 1); monitor(cx + .55, dz - .22, -.35, 3);
    Bt.push(cx, .8, dz, 0); rbox(.45, .012, .15, .005, M.whiteGloss, -.1, 0, .25); rbox(.06, .02, .1, .01, M.whiteGloss, .25, .004, .26); box(.5, .04, .16, M.gold, -.1, .02, .5); Bt.pop();
    place('desk_lamp_arm_01', { x: cx - 1.0, y: .8, z: dz - .2, ry: .5, h: .55, env: 1 });
    place('standing_picture_frame_02', { x: cx + 1.0, y: .8, z: dz + .1, ry: -.5, h: .2 });
    place('office_notepads', { x: cx - .7, y: .8, z: dz + .3, ry: .1, w: .4 });
    solids.push([cx - 1.4, dz - .65, cx + 1.4, dz + .65]);
    blob(cx, dz + .2, 3.6, 2.2);
    // leather executive chair (owner side, north)
    {
      Bt.push(cx, 0, z0 + 1.35, 0); // faces +z
      cyl(.03, .03, .3, M.chrome, 0, .3, 0, 10); for (let i = 0; i < 5; i++) { const a = i / 5 * Math.PI * 2; box(.34, .03, .05, M.chrome, Math.sin(a) * .17, .06, Math.cos(a) * .17, a + Math.PI / 2); }
      rbox(.62, .12, .58, .05, M.leatherBrown, 0, .48, 0); rbox(.58, .9, .13, .06, M.leatherBrown, 0, 1.0, -.3, 0, .08); rbox(.34, .22, .12, .06, M.leatherBrown, 0, 1.55, -.33, 0, .08);
      [-1, 1].forEach(s => { rbox(.07, .05, .4, .02, M.leatherBrown, s * .36, .7, 0); box(.04, .22, .04, M.gold, s * .36, .6, .1); });
      Bt.pop();
    }
    // guest chairs
    place('modern_arm_chair_01', { x: cx - 1.0, y: 0, z: dz + 1.5, ry: Math.PI + .3, h: .9, solid: true });
    place('modern_arm_chair_01', { x: cx + 1.0, y: 0, z: dz + 1.5, ry: Math.PI - .3, h: .9, solid: true });
    // credenza behind desk
    place('modern_wooden_cabinet', { x: cx - 4.2, y: 0, z: z0 + .75, w: 2.4, solid: true });
    place('modern_wooden_cabinet', { x: cx + 4.2, y: 0, z: z0 + .75, w: 2.4, solid: true });
    // built-in bookcases flanking
    const book = (bx, bz, ry) => {
      Bt.push(bx, 0, bz, ry);
      box(2.4, 3.2, .42, M.walnutDark, 0, 1.6, 0); box(2.25, 3.05, .3, M.black, 0, 1.6, .06);
      for (let r = 0; r < 5; r++) { box(2.3, .04, .34, M.walnutDark, 0, .18 + r * .62, .04); let px = -1.08; let k = 0; while (px < 1.0) { const bw = .035 + ((hash('b' + bx + r + k) % 5) * .008), bh = .3 + ((hash('h' + r + k + bx) % 6) * .02); const mm = M.book[(k + r * 3) % M.book.length]; box(bw, bh, .24, mm, px + bw / 2, .2 + r * .62 + bh / 2 + .02, .06); px += bw + .004; k++; if (k % 9 === 0) px += .12; } }
      box(2.5, .06, .5, M.gold, 0, 3.22, .0);
      Bt.pop(); solids.push([bx - 1.3, bz - .3, bx + 1.3, bz + .3]);
    };
    // Lounge area (south-west)
    const lx = x0 + 3.0, lz = z0 + d - 1.6;
    carpetRect(lx + .5, lz - 1.3, 5.6, 3.8, M.carpetNavyRich, true);
    place('Sofa_01', { x: lx, y: 0, z: lz, ry: Math.PI, w: 2.5, solid: true, env: .9 });
    place('coffee_table_round_01', { x: lx + .2, y: 0, z: lz - 1.5, w: 1.2, solid: true, env: 1 });
    place('mid_century_lounge_chair', { x: lx - 1.9, y: 0, z: lz - 1.4, ry: Math.PI / 2 + .4, h: .85, solid: true });
    place('ArmChair_01', { x: lx + 2.3, y: 0, z: lz - 1.4, ry: -Math.PI / 2 - .4, h: .95, solid: true });
    place('side_table_01', { x: lx - 1.7, y: 0, z: lz + .1, h: .5 });
    place('tea_set_01', { x: lx + .2, y: .5, z: lz - 1.5, w: .5 });
    // right side (east): console + bust + grandfather clock
    place('ClassicConsole_01', { x: x0 + w - .6, y: 0, z: z0 + d - 2.0, ry: -Math.PI / 2, w: 1.5, solid: true });
    place('marble_bust_01', { x: x0 + w - .6, y: .95, z: z0 + d - 2.0, h: .45 });
    place('brass_vase_01', { x: x0 + w - .6, y: .95, z: z0 + d - 1.5, h: .5 });
    place('vintage_grandfather_clock_01', { x: x0 + w - .5, y: 0, z: z0 + d - .6, ry: -Math.PI / 2, h: 2.2, solid: true });
    place('ornate_mirror_01', { x: x0 + w - .15, y: 1.7, z: z0 + d - 2.0, ry: -Math.PI / 2, h: 1.1, cast: false });
    // west side bookcases & plants
    book(x0 + 1.6, z0 + .45, 0); book(x0 + w - 1.6, z0 + .45, 0);
    place('potted_plant_01', { x: x0 + .8, y: 0, z: z0 + 1.2, h: 1.9, solid: true }); place('potted_plant_01', { x: x0 + w - .8, y: 0, z: z0 + 5.9, h: 1.7, solid: true });
    // art
    // chandelier
    place('Chandelier_03', { x: cx, y: WH - 1.9, z: z0 + 4.3, s: 2.0, env: 1.2 });
    cyl(.012, .012, 1.0, M.gold, cx, WH - .5, z0 + 4.3, 6);
    pointLight(cx, WH - 1.5, z0 + 3.5, 0xffdca8, 8, 11);
    // recessed warm spots over desk area
    for (let k = -2; k <= 2; k++) { cyl(.09, .09, .02, M.warmGlow, cx + k * 1.6, WH - .01, z0 + 2.2, 16); cyl(.12, .12, .01, M.gold, cx + k * 1.6, WH - .005, z0 + 2.2, 16); cyl(.09, .09, .02, M.warmGlow, cx + k * 1.6, WH - .01, z0 + 5.4, 16); cyl(.12, .12, .01, M.gold, cx + k * 1.6, WH - .005, z0 + 5.4, 16); }
    ownerPersonSpot.owner = { x: cx, z: z0 + 1.42, ry: 0 };
    // secretary desk outside the owner's room (north), faces the door
    const sx = door.a + .6 - 1.0, sz = z0 - 1.4;
    Bt.push(sx, 0, sz, 0);
    box(1.9, .06, .85, M.walnutDark, 0, .74, 0); box(1.96, .015, .9, M.goldSoft, 0, .775, 0); box(.06, .72, .8, M.walnutDark, -.9, .36, 0); box(.06, .72, .8, M.walnutDark, .9, .36, 0); box(1.7, .5, .03, M.walnutDark, 0, .5, -.38);
    box(1.0, .05, .28, M.gold, 0, .8, .4);
    Bt.pop();
    monitor(sx, sz - .2, 0, 0); solids.push([sx - 1, sz - .45, sx + 1, sz + .45]);
    carpetRect(sx, sz + .5, 3.6, 2.6, M.carpetNavyRich, true);
    blob(sx, sz + .1, 2.4, 1.4);
    officeChair(sx, sz + .85, Math.PI, M.leatherNavy);
    ownerPersonSpot.sec = { x: sx, z: sz + .85, ry: Math.PI };
    place('potted_plant_02', { x: sx + 1.5, y: 0, z: sz - .2, h: 1.0, solid: true });
    // owner north wall doorway frame
    const wallN = [door.a, door.b];
    // remove the north wall collision at the door by carving: add walls
    wall('x', z0, x0, x0 + w, WH, .22, M.wall, [{ a: door.a, b: door.b, y0: 0, y1: 2.5 }]);
    Bt.box(1.4, .1, .24, M.gold, (door.a + door.b) / 2, 2.55, z0);
    wall('x', z0 + d, x0, x0 + w, 1.0, .22, M.wall, [{ a: x0 + 2.0, b: x0 + 3.4, y0: 0, y1: 0 }].slice(1));
    Bt.box(w, 2.4, .05, M.glass, x0 + w / 2, 2.2, z0 + d); Bt.box(w, .06, .08, M.gold, x0 + w / 2, 3.4, z0 + d); Bt.box(w, .05, .26, M.walnutDark, x0 + w / 2, 1.02, z0 + d);
    for (let i = 0; i <= 5; i++) Bt.box(.05, 2.4, .08, M.gold, x0 + i * w / 5, 2.2, z0 + d);
  }

  // ---------- Meeting room
  const seats = [];
  const meetCenter = new T.Vector3();
  {
    const { x: x0, z: z0, w, d } = MEET;
    const cx = x0 + w / 2, cz = z0 + d / 2 + .1; meetCenter.set(cx, 0, cz);
    carpetRect(cx, cz, w - 1.6, d - 1.0, M.carpetSlate, true);
    tagList.push({ room: true, text: 'غرفة الاجتماعات', p: new T.Vector3(cx, WH + .25, z0 + .6) });
    // glass walls: north (with door) and east
    const doorX = x0 + 3.4;
    const glassX = (xa, xb) => { if (xb - xa < .05) return; Bt.box(xb - xa, 2.9, .05, M.glass, (xa + xb) / 2, 1.45, z0); Bt.box(xb - xa, .5, .055, M.frosted, (xa + xb) / 2, 1.0, z0); Bt.box(xb - xa, .05, .08, M.chrome, (xa + xb) / 2, 2.9, z0); solids.push([xa, z0 - .05, xb, z0 + .05]); };
    glassX(x0, doorX - .6); glassX(doorX + .6, x0 + w);
    Bt.box(1.2, .05, .08, M.chrome, doorX, 2.4, z0);
    // vertical mullions
    for (let x = x0; x <= x0 + w + .01; x += 2.6) Bt.box(.05, 2.9, .08, M.chrome, x, 1.45, z0);
    Bt.box(.05, 2.9, d, M.glass, x0 + w, 1.45, z0 + d / 2); Bt.box(.055, .5, d, M.frosted, x0 + w, 1.0, z0 + d / 2); solids.push([x0 + w - .05, z0, x0 + w + .05, z0 + d]);
    for (let z = z0; z <= z0 + d + .01; z += 2.6) Bt.box(.08, 2.9, .05, M.chrome, x0 + w, 1.45, z);
    // table (elliptical)
    const rx = 3.2, rz = 1.15;
    const tg = new T.CylinderGeometry(1, 1, .07, 40); tg.scale(rx, 1, rz);
    Bt.add(tg, M.walnutDark, cx, .74, cz, 0, 0, 0, true); // keep default cylinder UV (grain around)
    const tg2 = new T.CylinderGeometry(1, 1, .02, 40); tg2.scale(rx + .02, 1, rz + .02); Bt.add(tg2, M.gold, cx, .715, cz, 0, 0, 0, true);
    for (const s of [-1, 1]) { cyl(.35, .5, .72, M.black, cx + s * 1.6, .36, cz, 14); }
    box(1.8, .1, .3, M.black, cx, .5, cz);
    solids.push([cx - rx, cz - rz, cx + rx, cz + rz]);
    for (let i = 0; i < 12; i++) {
      const a = i / 12 * Math.PI * 2; const sx = cx + Math.cos(a) * (rx + .5), sz = cz + Math.sin(a) * (rz + .55);
      const ry = Math.atan2(cx - sx, cz - sz) + Math.PI; // chair back faces away from table
      officeChair(sx, sz, ry, M.leatherNavy);
      seats.push({ x: sx, z: sz, ry: Math.atan2(cx - sx, cz - sz) + Math.PI, a });
    }
    // screen on west wall + credenza
    box(.08, 1.8, 3.4, M.black, x0 + .25, 1.8, cz); plane(3.2, 1.65, M.screens[1], x0 + .3, 1.8, cz, 0, Math.PI / 2);
    box(.6, .7, 3.6, M.walnutDark, x0 + .45, .4, cz);
    place('potted_plant_01', { x: x0 + .8, y: 0, z: z0 + d - .6, h: 1.6, solid: true }); place('potted_plant_02', { x: x0 + w - .6, y: 0, z: z0 + d - .6, h: 1.0, solid: true });
    // wall frames + clock
    // pendant line light
    box(5.6, .08, .22, M.black, cx, WH - .6, cz); box(5.5, .02, .18, M.warmGlowSoft, cx, WH - .65, cz);
    cyl(.008, .008, .6, M.black, cx - 2.5, WH - .3, cz, 4); cyl(.008, .008, .6, M.black, cx + 2.5, WH - .3, cz, 4);
    pointLight(cx, WH - 1, cz, 0xfff0d8, 5, 9);
    place('Chandelier_01', { x: cx, y: WH - 1.25, z: cz, s: 1.0, env: 1 }); // small crystal fixture over table centre (hidden by line light in plan)
  }

  // ---------- Pantry / coffee corner
  {
    const { x: x0, z: z0, w, d } = PANTRY;
    carpetRect(x0 + w / 2, z0 + d / 2, w - 1, d - 1, M.carpetBrown, false);
    tagList.push({ room: true, text: 'ركن القهوة', p: new T.Vector3(x0 + w / 2, WH + .25, z0 + .6) });
    // counter along east wall
    const ex = W - .55;
    box(.7, .9, 4.4, M.walnutDark, ex, .45, z0 + 2.2); box(.78, .05, 4.5, M.marble, ex, .93, z0 + 2.2);
    for (let i = 0; i < 6; i++) box(.02, .78, .66, M.walnutDesk, ex - .36, .45, z0 + .5 + i * .72);
    box(.7, .6, 4.4, M.walnutDark, ex, 2.4, z0 + 2.2); for (let i = 0; i < 6; i++) { box(.02, .54, .68, M.oak, ex - .36, 2.4, z0 + .5 + i * .72); box(.02, .1, .02, M.gold, ex - .38, 2.2, z0 + .5 + i * .72 + .28); }
    solids.push([ex - .4, z0, ex + .4, z0 + 4.5]);
    // coffee machine + kettle
    box(.3, .4, .4, M.steel, ex, 1.18, z0 + 1.2); box(.34, .05, .44, M.black, ex, 1.4, z0 + 1.2); cyl(.05, .04, .1, M.white, ex - .1, 1.02, z0 + 1.3, 12);
    cyl(.1, .1, .28, M.steel, ex, 1.07, z0 + 2.2, 14); cyl(.12, .12, .02, M.black, ex, .96, z0 + 2.2, 14);
    place('tea_set_01', { x: ex, y: .96, z: z0 + 3.2, ry: Math.PI / 2, w: .55 });
    place('ceramic_vase_02', { x: ex, y: .96, z: z0 + 3.9, h: .3 });
    // fridge
    box(.7, 1.8, .75, M.steel, ex, .9, z0 + 4.95); box(.02, 1.2, .03, M.chrome, ex - .36, 1.0, z0 + 4.7); solids.push([ex - .4, z0 + 4.55, ex + .4, z0 + 5.35]);
    // round tables + stools
    [[x0 + 3.2, z0 + 3.0], [x0 + 6.3, z0 + 3.4]].forEach(([tx, tz], k) => {
      cyl(.55, .55, .04, M.whiteGloss, tx, .74, tz, 28); cyl(.05, .05, .72, M.chrome, tx, .36, tz, 10); cyl(.3, .3, .02, M.chrome, tx, .01, tz, 20);
      solids.push([tx - .6, tz - .6, tx + .6, tz + .6]);
      for (let s = 0; s < 3; s++) { const a = s * 2.1 + k; const sx = tx + Math.cos(a) * .85, sz = tz + Math.sin(a) * .85; cyl(.19, .19, .05, M.leatherBrown, sx, .5, sz, 18); cyl(.025, .025, .5, M.chrome, sx, .25, sz, 6); cyl(.17, .17, .02, M.chrome, sx, .01, sz, 14); }
      cyl(.35, .35, .03, M.warmGlowSoft, tx, 2.8, tz, 20); cyl(.36, .5, .06, M.navy, tx, 2.9, tz, 20, 0, 0, 0, false); cyl(.01, .01, WH - 2.9, M.black, tx, (WH + 2.9) / 2, tz, 4);
    });
    place('potted_plant_01', { x: x0 + .8, y: 0, z: z0 + .8, h: 1.6, solid: true }); place('calathea_orbifolia_01', { x: x0 + 1.0, y: 0, z: z0 + 4.0, h: .8 });
    pointLight(x0 + w / 2, WH - 1, z0 + 2.6, 0xffe4b8, 4, 9);
  }

  // ---------- general decor
  place('potted_plant_01', { x: 1.2, y: 0, z: 1.2, h: 1.9, solid: true }); place('potted_plant_01', { x: W - 1.3, y: 0, z: 1.2, h: 1.9, solid: true });
  place('potted_plant_01', { x: u(24) + .6, y: 0, z: u(20), h: 1.6, solid: true }); place('potted_plant_02', { x: u(40) - .6, y: 0, z: u(20), h: 1.0, solid: true });
  place('potted_plant_01', { x: 1.2, y: 0, z: D - 1.2, h: 1.8, solid: true });
  place('hanging_picture_frame_01', { x: u(10), y: 2.0, z: .2, w: 1.2, cast: false }); place('fancy_picture_frame_01', { x: u(30), y: 2.0, z: .2, w: 1.5, cast: false }); place('hanging_picture_frame_02', { x: u(50), y: 2.0, z: .2, w: 1.6, cast: false });
  place('wall_clock', { x: u(32), y: 3.0, z: .2, w: .6, cast: false }); place('wall_clock', { x: u(14), y: 3.0, z: .2, w: .6, cast: false });
  [u(5), u(11), u(46), u(52)].forEach((x, i) => place(i % 2 ? 'modern_wooden_cabinet' : 'drawer_cabinet', { x: x, y: 0, z: .55, w: i % 2 ? 2.2 : undefined, h: i % 2 ? undefined : 1.5, solid: true }));
  place('drawer_cabinet', { x: u(24) - .5, y: 0, z: u(5.5), ry: Math.PI / 2, h: 1.4, solid: true }); place('drawer_cabinet', { x: u(24) - .5, y: 0, z: u(7.5), ry: Math.PI / 2, h: 1.4, solid: true });
  // whiteboards, printer stations, water coolers
  const board = (x, z, ry) => { Bt.push(x, 0, z, ry); box(2.2, 1.2, .04, M.white, 0, 1.6, 0); box(2.26, .04, .06, M.steel, 0, 1.0, 0); box(2.26, .04, .06, M.steel, 0, 2.2, 0); box(2.24, .06, .1, M.steel, 0, .98, .03); Bt.pop(); };
  board(.3, u(12), Math.PI / 2); board(.3, u(27), Math.PI / 2);
  const printer = (x, z) => { box(.7, .5, .55, M.whiteGloss, x, .95, z); box(.8, .7, .6, M.steel, x, .35, z); box(.5, .02, .35, M.blackPlastic, x, 1.21, z + .05); solids.push([x - .45, z - .35, x + .45, z + .35]); };
  printer(u(23.7), u(13)); printer(u(37), u(33.5));
  const cooler = (x, z) => { box(.38, .9, .38, M.white, x, .45, z); cyl(.17, .17, .45, M.water, x, 1.15, z, 14); box(.3, .06, .3, M.steel, x, .78, z); solids.push([x - .25, z - .25, x + .25, z + .25]); };
  cooler(u(38), u(19.6)); cooler(W - .9, D - 1.3);
  // wall trash & fire extinguisher
  cyl(.15, .13, .4, M.red = M.red || M._std(0xb91c1c, { roughness: .4 }), u(4), .2, .9, 12);
  // corridor runner (long carpet strip)
  plane(W - 4, 1.6, M.carpetSand, W / 2, .011, u(19.9), -Math.PI / 2);

  // blobs under lounge furnishings etc.
  blob(RECEP.cx - 1.7, RECEP.z0 + 4.0, 2.0, 2.0); blob(RECEP.cx - 3.7, RECEP.z0 + 3.9, 1.5, 2.6); blob(RECEP.cx + 3.6, RECEP.z0 + 3.9, 1.5, 3.0);
  blob(OWNER.x + 3.2, OWNER.z + OWNER.d - 1.7, 3.2, 1.5); blob(MEET.x + MEET.w / 2, MEET.z + MEET.d / 2 + .1, 8.4, 3.6);

  // ---------- COO glass office (below the owner's room)
  const cooSpot = { x: u(43.2), z: u(37.4) + .55, ry: Math.PI };
  if (cooEmp) {
    const cx = u(43.2), cz = u(37.4), w = 4.2, d = 3.6;
    carpetRect(cx, cz, w - .2, d - .2, M.carpetNavyRich, true);
    [[0, -d / 2, w, 'x'], [0, d / 2, w, 'x'], [-w / 2, 0, d, 'z'], [w / 2, 0, d, 'z']].forEach(([ox, oz, len, ax]) => {
      if (ax === 'x') { if (oz > 0) { Bt.box(1.2, 2.5, .05, M.glass, cx - w / 2 + .6, 1.25, cz + oz); Bt.box(1.2, 2.5, .05, M.glass, cx + w / 2 - .6, 1.25, cz + oz); } else Bt.box(len, 2.5, .05, M.glass, cx + ox, 1.25, cz + oz); Bt.box(len, .06, .06, M.gold, cx + ox, 2.52, cz + oz); }
      else { Bt.box(.05, 2.5, len, M.glass, cx + ox, 1.25, cz + oz); Bt.box(.06, .06, len, M.gold, cx + ox, 2.52, cz + oz); }
    });
    solids.push([cx - w / 2, cz - d / 2 - .05, cx + w / 2, cz - d / 2 + .05], [cx - w / 2 - .05, cz - d / 2, cx - w / 2 + .05, cz + d / 2], [cx + w / 2 - .05, cz - d / 2, cx + w / 2 + .05, cz + d / 2]);
    Bt.push(cx, 0, cz - .5, 0);
    box(1.9, .06, .85, M.walnutDark, 0, .74, 0); box(1.96, .015, .9, M.goldSoft, 0, .775, 0); box(.06, .72, .8, M.walnutDark, -.9, .36, 0); box(.06, .72, .8, M.walnutDark, .9, .36, 0); box(1.7, .5, .03, M.walnutDark, 0, .5, -.38);
    Bt.pop();
    monitor(cx, cz - .7, 0, 1); solids.push([cx - 1, cz - .95, cx + 1, cz - .05]);
    officeChair(cx, cz + .55, Math.PI, M.leatherBlack);
    tagList.push({ room: true, text: 'المدير التنفيذي', p: new T.Vector3(cx, WH + .25, cz - d / 2) });
    place('potted_plant_02', { x: cx + w / 2 - .5, y: 0, z: cz - d / 2 + .5, h: .9, solid: true });
  }

  Bt.flush(world);
  // floors listed as transparent etc handled by material flags

  // ---------- sky / skyline outside the north windows
  {
    const sk = M._canvasTex(2048, 256, (c, w, h) => {
      const g = c.createLinearGradient(0, 0, 0, h); g.addColorStop(0, '#9fc6e8'); g.addColorStop(.7, '#e9f3fb'); g.addColorStop(1, '#f6f9fc'); c.fillStyle = g; c.fillRect(0, 0, w, h);
      c.fillStyle = 'rgba(255,255,255,.7)'; for (let i = 0; i < 14; i++) { c.beginPath(); c.ellipse(Math.random() * w, 30 + Math.random() * 80, 70 + Math.random() * 90, 14 + Math.random() * 12, 0, 0, 7); c.fill(); }
      let x = 0; while (x < w) { const bw = 40 + Math.random() * 90, bh = 40 + Math.random() * 120; const tone = 150 + Math.random() * 40 | 0; c.fillStyle = `rgba(${tone - 20},${tone - 5},${tone + 15},.85)`; c.fillRect(x, h - bh, bw, bh); c.fillStyle = 'rgba(255,255,255,.35)'; for (let yy = h - bh + 8; yy < h - 6; yy += 12) for (let xx = x + 6; xx < x + bw - 8; xx += 12) if (Math.random() > .35) c.fillRect(xx, yy, 5, 6); x += bw + 2; }
    }, true);
    sk.wrapS = T.ClampToEdgeWrapping; sk.repeat.set(1, 1);
    const bb = new T.Mesh(new T.PlaneGeometry(260, 40), new T.MeshBasicMaterial({ map: sk, toneMapped: false, fog: false }));
    bb.position.set(W / 2, 14, -55); world.add(bb);
    const bb2 = bb.clone(); bb2.position.set(W / 2, 14, -54.9); bb2.visible = false;
  }

  // ---------- lights
  const hemi = new T.HemisphereLight(0xeaf2ff, 0xb8a58c, low ? .85 : .35); scene.add(hemi);
  const sun = new T.DirectionalLight(0xfff1dc, low ? 1.5 : 2.4);
  sun.position.set(W * .55 - 22, 28, -26); sun.target.position.set(W * .5, 0, D * .45);
  scene.add(sun, sun.target);
  sun.castShadow = true; const SM = low ? 2048 : 4096; sun.shadow.mapSize.set(SM, SM);
  Object.assign(sun.shadow.camera, { left: -W * .62, right: W * .62, top: D * .75, bottom: -D * .75, near: 1, far: 110 });
  sun.shadow.bias = -.0003; sun.shadow.normalBias = .035; sun.shadow.radius = 3;

  // ---------- people
  const tagsDom = [];
  function makeTag(e, idx) {
    const d = document.createElement('div'); d.className = 'os3-tag';
    const st = e.status === 'off' ? '#94a3b8' : (e.waiting > 0 ? '#f59e0b' : ((e.open || 0) > 0 ? '#22c55e' : '#94a3b8'));
    d.style.setProperty('--c', st);
    d.innerHTML = ((e.open || 0) ? `<u>${e.open}</u>` : '') + `<b>${e.name}</b><i>${e.title || ''}</i>`;
    d.onclick = (ev) => { ev.stopPropagation(); onSelect && e.key !== undefined && !e.fixed && onSelect(e.key); };
    tagsEl.appendChild(d); return d;
  }
  function spawn(e, spot, i, extra = {}) {
    const meta = Object.assign(personMeta(e, i), extra);
    const P = makePerson({ i, female: meta.female, hijab: meta.hijab, suit: meta.suit });
    P.root.position.set(spot.x, 0, spot.z); P.root.rotation.y = spot.ry;
    P.root.userData.key = e.key; world.add(P.root);
    const o = { e, P, i, home: new T.Vector3(spot.x, 0, spot.z), homeRot: spot.ry, state: 'seated', path: null, phase: Math.random() * 6, tag: makeTag(e, i), seatIdx: -1, mouse: i % 3 !== 0 };
    people.push(o); return o;
  }
  deskSpots.forEach((s, i) => spawn(s.e, s, i));
  spawn({ key: 'owner', fixed: true, name: 'عمر', title: 'المالك والمدير العام', open: 0, waiting: 0 }, ownerPersonSpot.owner, 40, { suit: true, female: false });
  spawn(secEmp ? Object.assign({}, secEmp) : { key: 'sec', fixed: true, name: 'هالة', title: 'سكرتيرة المالك', open: 0, waiting: 0 }, ownerPersonSpot.sec, 41, { suit: false, female: true });
  if (cooEmp) spawn(cooEmp, cooSpot, 42, { suit: true, female: false });
  // chair under people is part of the desk set; for the owner chair is built too

  // ---------- post-processing
  let composer = null, gtao = null, bloom = null;
  function setupComposer() {
    if (composer) { composer.dispose && composer.dispose(); composer = null; }
    if (low) return;
    const rt = new T.WebGLRenderTarget(2, 2, { type: T.HalfFloatType, samples: 0 });
    composer = new EffectComposer(renderer, rt);
    composer.addPass(new RenderPass(scene, cam));
    try {
      gtao = new GTAOPass(scene, cam, innerWidth, innerHeight);
      gtao.output = GTAOPass.OUTPUT.Default;
      gtao.updateGtaoMaterial({ radius: .6, distanceExponent: 1.4, thickness: 1.2, scale: 1.2, samples: 8, distanceFallOff: 1 });
      gtao.updatePdMaterial({ lumaPhi: 10, depthPhi: 2, normalPhi: 3, radius: 5, radiusExponent: 1, rings: 1, samples: 8 });
      composer.addPass(gtao);
    } catch (err) { console.warn('GTAO unavailable', err); gtao = null; }
    bloom = new UnrealBloomPass(new T.Vector2(innerWidth, innerHeight), .16, .55, .92);
    composer.addPass(bloom);
    composer.addPass(new OutputPass());
    composer.addPass(new SMAAPass(innerWidth, innerHeight));
  }
  setupComposer();

  // ---------- camera / controls
  let az = .3, el = 1.1, dist = 40, tgt = new T.Vector3(W / 2, 0, D / 2 + 1), goal = null;
  const views = {
    ov: { az: .28, el: 1.08, dist: 40, t: [W / 2, 0, D / 2 + 1] }, mt: { az: .55, el: .62, dist: 13, t: [MEET.x + MEET.w / 2, 0, MEET.z + 2.4] },
    gr: { az: .3, el: .65, dist: 15, t: [u(13), 0, u(12)] }, en: { az: .3, el: .65, dist: 15, t: [u(13), 0, u(26)] },
    ow: { az: .65, el: .85, dist: 12, t: [OWNER.x + OWNER.w / 2, 0, OWNER.z + 3.8] }, rc: { az: -.25, el: .5, dist: 11, t: [RECEP.cx, 0, RECEP.z0 + 2.4] },
    pa: { az: -.5, el: .6, dist: 10, t: [PANTRY.x + PANTRY.w / 2, 0, PANTRY.z + 2.3] },
  };
  ZONES.forEach(zn => { views['d:' + zn.key] = { az: .3, el: .65, dist: Math.max(11, zn.w * 1.25), t: [zn.x + zn.w / 2, 0, zn.z + zn.d / 2] }; });
  if (cooEmp) views.coo = { az: .5, el: .75, dist: 9, t: [cooSpot.x, 0, cooSpot.z - .4] };
  const setView = (k) => { const v = views[k]; if (!v) return; const asp = Math.max(.6, Math.min(2.2, cam.aspect)); const fit = k === 'ov' ? Math.max(1, 1.7 / asp) : 1; if (walk.on) setWalk(false); goal = { az: v.az, el: v.el, dist: v.dist * fit, t: new T.Vector3(...v.t) }; };
  const walk = { on: false, x: RECEP.cx, z: D - 1.4, yaw: 0, pitch: -.04, keys: {}, jx: 0, jy: 0 };
  let drag = null, moved = 0;
  cv.addEventListener('pointerdown', e => { drag = { x: e.clientX, y: e.clientY }; moved = 0; cv.setPointerCapture(e.pointerId); goal = null; });
  cv.addEventListener('pointermove', e => {
    if (!drag) return; const dx = e.clientX - drag.x, dy = e.clientY - drag.y; moved += Math.abs(dx) + Math.abs(dy);
    if (walk.on) { walk.yaw -= dx * .005; walk.pitch = Math.max(-.9, Math.min(.9, walk.pitch - dy * .004)); }
    else { az -= dx * .006; el = Math.max(.25, Math.min(1.45, el + dy * .005)); }
    drag = { x: e.clientX, y: e.clientY };
  });
  cv.addEventListener('pointerup', e => { drag = null; if (moved < 5) pickAt(e.clientX, e.clientY); });
  cv.addEventListener('wheel', e => { e.preventDefault(); if (walk.on) { walk.pitch = Math.max(-.9, Math.min(.9, walk.pitch)); return; } dist = Math.max(5, Math.min(80, dist * (1 + e.deltaY * .001))); goal = null; }, { passive: false });
  const ray = new T.Raycaster(), ndc = new T.Vector2();
  function pickAt(cx, cy) {
    const r = cv.getBoundingClientRect(); ndc.set(((cx - r.left) / r.width) * 2 - 1, -((cy - r.top) / r.height) * 2 + 1); ray.setFromCamera(ndc, cam);
    const hits = ray.intersectObjects(people.map(p => p.P.root), true);
    if (hits.length) { let o = hits[0].object; while (o && !o.userData.person) o = o.parent; const key = o && o.userData.key; if (key && key !== 'owner' && key !== 'sec' && onSelect) onSelect(key); }
  }
  const onKey = (e) => { walk.keys[e.key.toLowerCase()] = true; }, onKeyUp = (e) => { walk.keys[e.key.toLowerCase()] = false; };
  window.addEventListener('keydown', onKey); window.addEventListener('keyup', onKeyUp);
  const bar = document.createElement('div'); bar.className = 'os3-bar'; root.appendChild(bar);
  const mkBtn = (label, fn, cls) => { const b = document.createElement('button'); b.type = 'button'; b.textContent = label; if (cls) b.className = cls; b.addEventListener('click', ev => { ev.stopPropagation(); fn(b); }); bar.appendChild(b); return b; };
  mkBtn('نظرة عامة', () => setView('ov')); mkBtn('الاستقبال', () => setView('rc')); mkBtn('مكتب عمر — المالك', () => setView('ow')); mkBtn('الاجتماعات', () => setView('mt')); mkBtn('الاستراحة', () => setView('pa')); if (cooEmp) mkBtn('المدير التنفيذي', () => setView('coo'));
  ZONES.forEach(zn => mkBtn(depts[zn.key] || zn.key, () => setView('d:' + zn.key)));
  const walkBtn = mkBtn('🚶 تمشّى في المكتب', () => { setWalk(!walk.on); walkBtn.textContent = walk.on ? '⬅ ارجع للنظرة العامة' : '🚶 تمشّى في المكتب'; }, 'gold');
  const joy = document.createElement('div'); joy.className = 'os3-joy'; const knob = document.createElement('div'); joy.appendChild(knob); root.appendChild(joy);
  let jd = false;
  const jm = e => { const r = joy.getBoundingClientRect(), x = (e.clientX - r.left - 55) / 45, y = (e.clientY - r.top - 55) / 45, l = Math.hypot(x, y) || 1, k = Math.min(1, l); walk.jx = x / l * k; walk.jy = y / l * k; knob.style.left = (35 + walk.jx * 35) + 'px'; knob.style.top = (35 + walk.jy * 35) + 'px'; };
  joy.addEventListener('pointerdown', e => { jd = true; joy.setPointerCapture(e.pointerId); jm(e); e.stopPropagation(); });
  joy.addEventListener('pointermove', e => { if (jd) jm(e); }); joy.addEventListener('pointerup', () => { jd = false; walk.jx = walk.jy = 0; knob.style.left = '35px'; knob.style.top = '35px'; });

  function collide(x, z) { const R = .3; for (const s of solids) { if (x > s[0] - R && x < s[2] + R && z > s[1] - R && z < s[3] + R) return true; } return false; }
  function walkStep(dt) {
    const k = walk.keys; const f = (k['w'] || k['arrowup'] ? 1 : 0) - (k['s'] || k['arrowdown'] ? 1 : 0) - walk.jy; const r = (k['d'] || k['arrowright'] ? 1 : 0) - (k['a'] || k['arrowleft'] ? 1 : 0) + walk.jx;
    if (k['q']) walk.yaw += dt * 1.8; if (k['e']) walk.yaw -= dt * 1.8;
    const sp = (k['shift'] ? 4.5 : 1.9) * dt;
    const fx = -Math.sin(walk.yaw), fz = -Math.cos(walk.yaw), rx = Math.cos(walk.yaw), rz = -Math.sin(walk.yaw);
    let nx = walk.x + (fx * f + rx * r) * sp, nz = walk.z + (fz * f + rz * r) * sp;
    nx = Math.max(.6, Math.min(W - .6, nx)); nz = Math.max(.6, Math.min(D - .6, nz));
    if (!collide(nx, walk.z)) walk.x = nx; if (!collide(walk.x, nz)) walk.z = nz;
    cam.position.set(walk.x, 1.62, walk.z); cam.rotation.order = 'YXZ'; cam.rotation.set(walk.pitch, walk.yaw, 0);
  }
  function setWalk(on) {
    walk.on = on; goal = null; southUpper.visible = on; ceilingG.visible = on;
    joy.style.display = on && matchMedia('(pointer:coarse)').matches ? 'block' : 'none';
    if (on) { walk.x = RECEP.cx; walk.z = D - 1.2; walk.yaw = 0; walk.pitch = -.03; cam.fov = 72; cam.near = .05; }
    else { cam.fov = 45; cam.near = .1; cam.rotation.set(0, 0, 0); if (!goal) setView('ov'); }
    cam.updateProjectionMatrix(); api.mode3 = on ? 'walk' : 'orbit';
  }

  // ---------- meeting logic
  let meetingKeys = [];
  function routeTo(o, seatIdx) {
    const s = seats[seatIdx]; const home = o.home;
    const pts = [];
    const pitch = 1.5, aisleX = home.x + 1.5;
    pts.push(new T.Vector3(home.x, 0, home.z + .85)); // push chair back, step out
    pts.push(new T.Vector3(aisleX, 0, home.z + .85));
    const zc = MEET.z - .9; pts.push(new T.Vector3(aisleX, 0, zc));
    const doorX = MEET.x + 3.4; pts.push(new T.Vector3(doorX, 0, zc)); pts.push(new T.Vector3(doorX, 0, MEET.z + .9));
    // around table ellipse from door angle to seat angle
    const rx = 3.2 + 1.1, rz = 1.15 + 1.2; let a0 = Math.atan2((MEET.z + .9 - meetCenter.z) / rz, (doorX - meetCenter.x) / rx), a1 = s.a;
    let da = ((a1 - a0 + Math.PI * 3) % (Math.PI * 2)) - Math.PI; const steps = Math.max(1, Math.ceil(Math.abs(da) / .35));
    for (let i = 1; i <= steps; i++) { const a = a0 + da * i / steps; pts.push(new T.Vector3(meetCenter.x + Math.cos(a) * rx, 0, meetCenter.z + Math.sin(a) * rz)); }
    pts.push(new T.Vector3(s.x, 0, s.z));
    return pts;
  }
  function routeHome(o) {
    const home = o.home; const pts = []; const aisleX = home.x + 1.5; const zc = MEET.z - .9; const doorX = MEET.x + 3.4;
    const p = o.P.root.position; const rx = 3.2 + 1.1, rz = 1.15 + 1.2;
    const a1 = Math.atan2((MEET.z + .9 - meetCenter.z) / rz, (doorX - meetCenter.x) / rx); const s = seats[o.seatIdx] || { a: a1 }; let a0 = s.a;
    let da = ((a1 - a0 + Math.PI * 3) % (Math.PI * 2)) - Math.PI; const steps = Math.max(1, Math.ceil(Math.abs(da) / .35));
    for (let i = 1; i <= steps; i++) { const a = a0 + da * i / steps; pts.push(new T.Vector3(meetCenter.x + Math.cos(a) * rx, 0, meetCenter.z + Math.sin(a) * rz)); }
    pts.push(new T.Vector3(doorX, 0, MEET.z + .9), new T.Vector3(doorX, 0, zc), new T.Vector3(aisleX, 0, zc), new T.Vector3(aisleX, 0, home.z + .85), new T.Vector3(home.x, 0, home.z + .85), home.clone());
    return pts;
  }
  function setMeeting(keys) {
    meetingKeys = (keys || []).slice(0, seats.length);
    people.forEach(o => {
      if (o.e.fixed) return;
      const idx = meetingKeys.indexOf(o.e.key);
      if (idx >= 0) { if (o.seatIdx !== idx || o.state === 'seated' || o.state === 'toHome') { o.seatIdx = idx; o.path = routeTo(o, idx); o.state = 'toMeeting'; } }
      else if (o.state === 'meeting' || o.state === 'toMeeting') { o.path = routeHome(o); o.state = 'toHome'; }
    });
    if (meetingKeys.length) setView('mt');
  }

  // ---------- resize + loop
  function resize() {
    const w = host.clientWidth || innerWidth || 800, h = host.clientHeight || innerHeight || 600;
    renderer.setPixelRatio(DPR()); renderer.setSize(w, h, false); cam.aspect = w / h; cam.updateProjectionMatrix();
    if (composer) { composer.setPixelRatio(DPR()); composer.setSize(w, h); }
  }
  const ro = new ResizeObserver(resize); ro.observe(host); resize();
  const v3 = new T.Vector3();
  let frameN = 0, t0 = 0, raf = 0, last = 0, fpsAcc = 0, fpsN = 0, disposed = false;
  const stats = { fps: 0 }; let shadowTick = 0, tPeople = 0;
  function step(t) {
    if (disposed) return;
    if ((frameN++ & 31) === 0 && host.clientWidth && Math.abs(renderer.domElement.width - Math.round(host.clientWidth * DPR())) > 2) resize();
    raf = requestAnimationFrame(step);
    t *= .001; const dt = Math.min(.1, t - t0); t0 = t;
    if (low && t - last < 1 / 30) return; last = t;
    fpsAcc += dt; fpsN++; if (fpsAcc > 1) { stats.fps = Math.round(fpsN / fpsAcc); fpsAcc = 0; fpsN = 0; }
    if (goal) { const k = 1 - Math.exp(-dt * 3.5); az += (goal.az - az) * k; el += (goal.el - el) * k; dist += (goal.dist - dist) * k; tgt.lerp(goal.t, k); }
    if (walk.on) walkStep(dt); else { cam.position.set(tgt.x + Math.sin(az) * Math.cos(el) * dist, tgt.y + Math.sin(el) * dist, tgt.z + Math.cos(az) * Math.cos(el) * dist); cam.lookAt(tgt); }
    // people
    tPeople = performance.now();
    people.forEach(o => {
      const P = o.P, pos = P.root.position;
      if (o.path && o.path.length) {
        const dest = o.path[0]; const dx = dest.x - pos.x, dz = dest.z - pos.z, dd = Math.hypot(dx, dz);
        const sp = 1.35 * dt;
        if (dd > sp) { pos.x += dx / dd * sp; pos.z += dz / dd * sp; const ty = Math.atan2(dx, dz); let d = ty - P.root.rotation.y; d = Math.atan2(Math.sin(d), Math.cos(d)); P.root.rotation.y += d * Math.min(1, dt * 8); o.phase += dt * 7.5; P.pose({ t, seated: false, walk: 1, phase: o.phase, i: o.i }); }
        else { pos.x = dest.x; pos.z = dest.z; o.path.shift(); if (!o.path.length) { o.path = null; if (o.state === 'toMeeting') { o.state = 'meeting'; P.root.rotation.y = seats[o.seatIdx].ry; } else { o.state = 'seated'; o.seatIdx = -1; P.root.rotation.y = o.homeRot; } } }
        if (o.path && o.path.length === 0) o.path = null;
        return;
      }
      if (o.state === 'meeting') { P.pose({ t, seated: true, i: o.i, mouse: false }); const sy = seats[o.seatIdx]; }
      else P.pose({ t, seated: o.state === 'seated', walk: 0, i: o.i, mouse: o.mouse });
    });
    stats.people = +(performance.now() - tPeople).toFixed(1);
    // tags
    const far = !walk.on && dist > 24, w = root.clientWidth, h = root.clientHeight;
    people.forEach(o => {
      v3.set(o.P.root.position.x, o.state === 'meeting' || o.state === 'seated' ? 1.75 : 2.0, o.P.root.position.z).project(cam);
      const vis = v3.z < 1 && Math.abs(v3.x) < 1.1 && Math.abs(v3.y) < 1.1;
      const dd = cam.position.distanceTo(o.P.root.position);
      o.tag.style.display = vis && (!walk.on || dd < 6) ? 'block' : 'none';
      if (vis) { o.tag.style.left = (v3.x * .5 + .5) * w + 'px'; o.tag.style.top = (-v3.y * .5 + .5) * h + 'px'; o.tag.classList.toggle('far', far); o.tag.style.fontSize = (far ? 10 : Math.max(10, Math.min(13, 130 / Math.max(6, dd)))) + 'px'; }
    });
    roomTags.forEach(rt => { v3.copy(rt.p).project(cam); const vis = v3.z < 1 && Math.abs(v3.x) < 1.1 && Math.abs(v3.y) < 1.1 && !walk.on; rt.d.style.display = vis ? 'block' : 'none'; if (vis) { rt.d.style.left = (v3.x * .5 + .5) * w + 'px'; rt.d.style.top = (-v3.y * .5 + .5) * h + 'px'; } });
    shadowTick++; renderer.shadowMap.needsUpdate = shadowTick < 4 || (people.some(o => o.path) ? shadowTick % 2 === 0 : shadowTick % 15 === 0);
    const tr0 = performance.now();
    if (composer) composer.render(dt); else renderer.render(scene, cam);
    stats.render = +(performance.now() - tr0).toFixed(1);
  }
  const roomTags = tagList.filter(x => x.room).map(x => { const d = document.createElement('div'); d.className = 'os3-tag os3-room'; d.textContent = x.text; tagsEl.appendChild(d); return { d, p: x.p }; });
  // initial camera
  const v0 = views.ov; az = v0.az; el = v0.el; dist = v0.dist * Math.max(1, 1.7 / Math.max(.6, Math.min(2.2, cam.aspect))); tgt.set(...v0.t);
  // compile once so first frame is not a hitch
  loadEl.style.opacity = 0; setTimeout(() => loadEl.remove(), 600);
  raf = requestAnimationFrame(step);

  const api = {
    mode: '3d', mode3: 'orbit', stats,
    setMeeting, setView, setWalk,
    isWalking: () => walk.on,
    setQuality(q) { if (opts.onQuality) return opts.onQuality(q); low = q === 'low'; location.hash = low ? '#low' : '#high'; location.reload(); },
    zones: ZONES.map(z => ({ key: z.key, label: depts[z.key] || z.key })),
    dispose() {
      disposed = true; cancelAnimationFrame(raf); ro.disconnect();
      window.removeEventListener('keydown', onKey); window.removeEventListener('keyup', onKeyUp);
      scene.traverse(o => { if (o.geometry) o.geometry.dispose(); });
      Object.values(M).forEach(m => { if (m && m.dispose) m.dispose(); });
      pointLights.forEach(l => scene.remove(l));
      renderer.dispose(); if (renderer.forceContextLoss) renderer.forceContextLoss(); host.innerHTML = '';
    },
    _debug: { cam, scene, renderer, people, walk, seats, get composer() { return composer; } },
  };
  return api;
}

if (typeof window !== 'undefined') window.OfficeScene = { mount };
