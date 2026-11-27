import * as T from 'three';

export const BRAND = { navy: 0x14365A, navyDark: 0x0A1A2E, gold: 0xDDB255, goldLight: 0xF7E2A1 };

export function createLibrary(base, renderer, low) {
  const loader = new T.TextureLoader();
  const aniso = Math.min(renderer.capabilities.getMaxAnisotropy(), low ? 2 : 8);
  const cache = new Map();
  const tex = (url, srgb) => {
    const k = url + srgb; if (cache.has(k)) return cache.get(k);
    const t = loader.load(base + url);
    t.wrapS = t.wrapT = T.RepeatWrapping; t.anisotropy = aniso;
    t.colorSpace = srgb ? T.SRGBColorSpace : T.NoColorSpace;
    cache.set(k, t); return t;
  };
  /** Poly Haven PBR set (diff / nor_gl / arm = AO,rough,metal). tile = meters per texture repeat (used by batch world-UVs). */
  function pbr(id, o = {}) {
    const f = `assets/textures/${id}/`;
    const props = {
      map: tex(f + 'diff.jpg', true), normalMap: tex(f + 'nor.jpg', false),
      roughnessMap: tex(f + 'arm.jpg', false), aoMap: low ? null : tex(f + 'arm.jpg', false),
      roughness: 1, metalness: 0, color: o.color ?? 0xffffff, envMapIntensity: o.env ?? .6,
    };
    if (o.rough !== undefined) { props.roughnessMap = null; props.roughness = o.rough; }
    const m = o.physical ? new T.MeshPhysicalMaterial(Object.assign(props, o.physical)) : new T.MeshStandardMaterial(props);
    if (o.metal !== undefined) m.metalness = o.metal;
    if (o.normal) m.normalScale.set(o.normal, o.normal);
    m.userData.tile = o.tile || 1.5;
    return m;
  }
  const canvasTex = (w, h, fn, srgb = true) => { const c = document.createElement('canvas'); c.width = w; c.height = h; fn(c.getContext('2d'), w, h); const t = new T.CanvasTexture(c); t.anisotropy = aniso; t.wrapS = t.wrapT = T.RepeatWrapping; t.colorSpace = srgb ? T.SRGBColorSpace : T.NoColorSpace; return t; };

  const M = {};
  M.parquet = pbr('herringbone_parquet', { tile: 2.2, color: 0xf3e6d6, normal: .8, physical: { clearcoat: .25, clearcoatRoughness: .35 }, env: .5 });
  M.wall = pbr('painted_plaster_wall', { tile: 3, color: 0xf6efe4, normal: .35, rough: .92, env: .45 });
  M.wallInner = M.wall;
  M.marble = pbr('marble_01', { tile: 1.8, color: 0xfaf6ee, normal: .3, rough: .16, physical: { clearcoat: 1, clearcoatRoughness: .06 }, env: 1.0 });
  M.walnutDark = pbr('wood_table_001', { tile: 1.4, color: 0xa87a5a, normal: .6, physical: { clearcoat: .15, clearcoatRoughness: .5 }, env: .7 });
  M.walnutDesk = pbr('black_walnut_veneer_02', { tile: 1.3, color: 0xcf9c74, normal: .6, physical: { clearcoat: .2, clearcoatRoughness: .45 }, env: .6 });
  M.oak = pbr('black_walnut_veneer_02', { tile: 1.3, color: 0xe4c9a6, normal: .6, env: .5 });
  M.leatherBrown = pbr('brown_leather', { tile: .8, color: 0xd9a77a, normal: .8, physical: { clearcoat: .15, clearcoatRoughness: .5 }, env: .8 });
  M.leatherNavy = pbr('leather_white', { tile: .8, color: 0x2c4a73, normal: .8, env: .8 });
  M.leatherBlack = pbr('leather_white', { tile: .8, color: 0x2a2a2d, normal: .8, env: .8 });
  M.fabricGray = pbr('fabric_pattern_05', { tile: .5, color: 0x6c7480, env: .3 });
  M.fabricNavy = new T.MeshStandardMaterial({ color: 0x1a3556, roughness: .95, envMapIntensity: .3 });
  M.fabricChar = new T.MeshStandardMaterial({ color: 0x33383f, roughness: .95, envMapIntensity: .3 });

  const std = (c, o) => new T.MeshStandardMaterial(Object.assign({ color: c, roughness: .6, metalness: 0, envMapIntensity: .6 }, o || {}));
  M.gold = std(BRAND.gold, { roughness: .2, metalness: 1, envMapIntensity: 1.5 });
  M.goldSoft = std(BRAND.gold, { roughness: .38, metalness: .9, envMapIntensity: 1.2 });
  M.chrome = std(0xdadde2, { roughness: .12, metalness: 1, envMapIntensity: 1.3 });
  M.steel = std(0xb9bec6, { roughness: .35, metalness: .9 });
  M.black = std(0x15171a, { roughness: .45, metalness: .3 });
  M.blackPlastic = std(0x1b1d21, { roughness: .4 });
  M.white = std(0xf2f0ea, { roughness: .45 });
  M.whiteGloss = std(0xf6f6f4, { roughness: .2 });
  M.navy = std(BRAND.navy, { roughness: .5 });
  M.navyDark = std(BRAND.navyDark, { roughness: .4 });
  M.trim = std(0xfbf8f1, { roughness: .5 });
  M.stone = std(0xc9c6bf, { roughness: .9 });
  M.concrete = std(0x9ea3a8, { roughness: .95 });
  M.ceramic = std(0xf4f1ea, { roughness: .3 });
  M.cork = std(0xb98e62, { roughness: .9 });
  M.pot = std(0xe9e3d8, { roughness: .5 });
  M.leaf = std(0x2f7d46, { roughness: .8 });
  M.leaf2 = std(0x3f9a58, { roughness: .8 });
  M.sky = new T.MeshBasicMaterial({ color: 0xcfe6f7 });
  M.panelLight = new T.MeshBasicMaterial({ color: 0xfff3da });
  M.warmGlow = new T.MeshBasicMaterial({ color: 0xffd9a0 });
  M.warmGlowSoft = new T.MeshBasicMaterial({ color: 0xffe9c4 });
  M.glass = new T.MeshPhysicalMaterial({ color: 0xcfe6ef, roughness: .04, metalness: 0, transparent: true, opacity: .12, envMapIntensity: .9, clearcoat: 1, clearcoatRoughness: .02, depthWrite: false, side: T.DoubleSide });
  M.glassWin = new T.MeshPhysicalMaterial({ color: 0xdff0fa, roughness: .03, transparent: true, opacity: .12, envMapIntensity: 1.8, clearcoat: 1, depthWrite: false, side: T.DoubleSide });
  M.glassBlue = new T.MeshPhysicalMaterial({ color: 0x9ec7e0, roughness: .05, transparent: true, opacity: .2, envMapIntensity: 1.6, clearcoat: 1, depthWrite: false, side: T.DoubleSide });
  M.frosted = new T.MeshStandardMaterial({ color: 0xffffff, roughness: .35, transparent: true, opacity: .55, depthWrite: false });
  M.water = std(0xbfe3f5, { roughness: .1, transparent: true, opacity: .6 });
  M.mirror = std(0xffffff, { roughness: .03, metalness: 1, envMapIntensity: 1.5 });
  M.book = [0x7f1d1d, 0x14365A, 0x14532d, 0xb98a30, 0xe5e0d2, 0x3b2a18, 0x1d4e89, 0x5a2d4a, 0x2f3b2b, 0xa05a2c].map(c => std(c, { roughness: .6 }));

  // carpet: noise texture, dark navy / grey variants
  const noiseT = canvasTex(256, 256, (g, w, h) => {
    g.fillStyle = '#808080'; g.fillRect(0, 0, w, h);
    for (let i = 0; i < 9000; i++) { const v = 90 + Math.random() * 100 | 0; g.fillStyle = `rgb(${v},${v},${v})`; g.fillRect(Math.random() * w, Math.random() * h, 2, 2); }
  }, false);
  noiseT.repeat.set(1, 1);
  const carpet = (c) => { const m = std(0xffffff, { roughness: 1, envMapIntensity: .2 }); m.bumpMap = noiseT; m.bumpScale = 1.2; m.userData.tile = 1.0; m.map = canvasTex(256, 256, (g, w, h) => { g.fillStyle = '#' + new T.Color(c).getHexString(); g.fillRect(0, 0, w, h); for (let i = 0; i < 7000; i++) { const a = Math.random() * .12; g.fillStyle = Math.random() > .5 ? `rgba(255,255,255,${a})` : `rgba(0,0,0,${a * 1.4})`; g.fillRect(Math.random() * w, Math.random() * h, 2, 1); } }, true); return m; };
  M.carpetNavy = carpet(0x1d3a5c); M.carpetBlue = carpet(0x264a6e); M.carpetSlate = carpet(0x2f3f52); M.carpetSand = carpet(0xcfc3ad); M.carpetBrown = carpet(0x4b3b2b);
  M.carpetNavyRich = carpet(0x14365A);

  // ceiling tile (acoustic tiles with grid)
  M.ceiling = (() => { const t = canvasTex(512, 512, (g, w, h) => { g.fillStyle = '#f4f2ee'; g.fillRect(0, 0, w, h); for (let i = 0; i < 6000; i++) { g.fillStyle = `rgba(0,0,0,${Math.random() * .05})`; g.fillRect(Math.random() * w, Math.random() * h, 2, 2); } g.strokeStyle = '#c9c6c0'; g.lineWidth = 4; g.strokeRect(0, 0, w, h); g.strokeStyle = 'rgba(255,255,255,.7)'; g.lineWidth = 2; g.strokeRect(4, 4, w - 8, h - 8); }, true); t.userData = {}; const m = std(0xf0f0f0, { map: t, roughness: .95, envMapIntensity: 1.0 }); m.userData.tile = 1.2; return m; })();

  // contact shadow blob texture (multiply-looking dark gradient)
  M.blobTex = canvasTex(128, 128, (g, w, h) => { const r = g.createRadialGradient(w / 2, h / 2, 4, w / 2, h / 2, w / 2); r.addColorStop(0, 'rgba(0,0,0,.55)'); r.addColorStop(.55, 'rgba(0,0,0,.25)'); r.addColorStop(1, 'rgba(0,0,0,0)'); g.fillStyle = r; g.fillRect(0, 0, w, h); }, true);
  M.blobTex.wrapS = M.blobTex.wrapT = T.ClampToEdgeWrapping;
  M.blob = new T.MeshBasicMaterial({ map: M.blobTex, transparent: true, depthWrite: false, polygonOffset: true, polygonOffsetFactor: -2 });

  // screens
  M.screens = [0, 1, 2, 3].map(k => {
    const t = canvasTex(256, 144, (g, w, h) => {
      g.fillStyle = ['#0f1b2d', '#f4f6fa', '#101826', '#eef2f7'][k]; g.fillRect(0, 0, w, h);
      const dark = k % 2 === 0;
      g.fillStyle = dark ? '#14365A' : '#14365A'; g.fillRect(0, 0, w, 14);
      g.fillStyle = '#DDB255'; g.fillRect(6, 4, 30, 6);
      for (let r = 0; r < 6; r++) { g.fillStyle = dark ? 'rgba(255,255,255,.16)' : 'rgba(20,54,90,.18)'; g.fillRect(8, 24 + r * 17, 60 + (r * 37 % 90), 8); g.fillStyle = dark ? 'rgba(221,178,85,.5)' : 'rgba(221,178,85,.8)'; g.fillRect(190, 24 + r * 17, 40, 8); }
      if (k === 1 || k === 3) { g.fillStyle = 'rgba(20,54,90,.7)'; for (let b = 0; b < 8; b++) g.fillRect(100 + b * 14, 120 - (b * 29 % 60) - 10, 9, (b * 29 % 60) + 10); }
    }, true);
    t.wrapS = t.wrapT = T.ClampToEdgeWrapping;
    return new T.MeshBasicMaterial({ map: t, toneMapped: true });
  });

  M._canvasTex = canvasTex;
  M._tex = tex;
  M._std = std;
  return M;
}
