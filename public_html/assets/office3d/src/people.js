// Procedural, properly-proportioned people (no CC0 realistic rigged humanoid set was available to download
// programmatically with a clear license, so these are built from shaped primitives + two-bone IK for arms/legs).
import * as T from 'three';
import { mergeGeometries } from 'three/addons/utils/BufferGeometryUtils.js';

const std = (c, o) => new T.MeshStandardMaterial(Object.assign({ color: c, roughness: .8, metalness: 0 }, o || {}));
const matCache = new Map();
const mat = (c, o) => { const k = c + JSON.stringify(o || {}); if (!matCache.has(k)) matCache.set(k, std(c, o)); return matCache.get(k); };

// ---- shared geometries (unit-ish, scaled per person)
const G = {};
function geos() {
  if (G.ready) return G;
  G.ready = true;
  // torso: lathe silhouette (radius by height) -> elliptical via scale z
  const pts = [[.00, 0], [.15, 0], [.17, .08], [.165, .22], [.15, .30], [.165, .40], [.20, .46], [.205, .50], [.17, .54], [.07, .56], [.0, .57]]
    .map(p => new T.Vector2(p[0], p[1]));
  G.torso = new T.LatheGeometry(pts, 20); G.torso.scale(1, 1, .62);
  G.pelvis = new T.SphereGeometry(.17, 16, 12); G.pelvis.scale(1.02, .72, .74);
  G.neck = new T.CylinderGeometry(.045, .052, .12, 10);
  G.head = new T.SphereGeometry(.105, 22, 16); G.head.scale(.88, 1.12, .98);
  G.nose = new T.SphereGeometry(.012, 8, 6); G.nose.scale(.9, 1.2, 1.3);
  G.ear = new T.SphereGeometry(.02, 8, 6); G.ear.scale(.45, 1.1, .8);
  G.eye = new T.SphereGeometry(.008, 8, 6);
  G.brow = new T.BoxGeometry(.03, .004, .006);
  G.shoe = new T.BoxGeometry(.09, .06, .25); // reshaped below
  G.hand = new T.SphereGeometry(.045, 10, 8); G.hand.scale(.85, 1.15, .45);
  G.thumb = new T.CapsuleGeometry(.011, .03, 3, 6);
  G.hairShort = new T.SphereGeometry(.112, 20, 14, 0, Math.PI * 2, 0, Math.PI * .56); G.hairShort.scale(.9, 1.15, 1.02); G.hairShort.rotateX(-.55);
  G.hairLongBack = new T.CapsuleGeometry(.1, .2, 6, 12); G.hairLongBack.scale(.95, 1, .7);
  G.hijabHead = new T.SphereGeometry(.122, 20, 16); G.hijabHead.scale(.9, 1.18, 1.05);
  const hp = [[.0, .0], [.085, .0], [.15, -.03], [.2, -.1], [.21, -.2], [.17, -.26], [.12, -.3], [.0, -.3]].map(p => new T.Vector2(p[0], p[1]));
  G.hijabDrape = new T.LatheGeometry([[.12, .12], [.13, .06], [.15, 0], [.2, -.1], [.235, -.2], [.22, -.28], [.16, -.34], [.09, -.34]].map(p => new T.Vector2(p[0], p[1])), 20); G.hijabDrape.scale(1, 1, .78);
  return G;
}
const limb = (r, len) => { const g = new T.CapsuleGeometry(r, Math.max(.001, len - 2 * r), 4, 10); g.translate(0, -len / 2, 0); return g; };

const SKIN = [0xf1ccaa, 0xe3b48d, 0xcf9a72, 0xb27c55, 0x8a5a3c];
const HAIR = [0x17120f, 0x2a1b10, 0x4a3220, 0x0e0e0e, 0x6a4a2c, 0x201a14];
const SHIRT = [0xf3f1ec, 0xa9c7e6, 0xb8dcc9, 0xf0dca4, 0xe7b3ae, 0xcdbde6, 0xdfe2e7, 0xb7cfa7, 0x5d7ea8, 0xd9c9b0];
const PANTS = [0x2d3748, 0x1f2937, 0x3b3f46, 0x4a4036, 0x25303f, 0x333a44];
const SCARF = [0xe7e2d8, 0x6f7a8a, 0xf0cfd6, 0x1e3a5f, 0x8a6f58, 0x2f4a3f];

/** make a person. opts: {i, female, hijab, suit, seated:boolean} */
export function makePerson(o) {
  const g = geos();
  const i = o.i || 0, f = !!o.female, h = o.suit ? 1 : 0;
  const sc = f ? .955 : 1;
  const skin = mat(SKIN[(i * 3 + (f ? 1 : 0)) % 5], { roughness: .55 });
  const hairC = HAIR[(i + (f ? 2 : 0)) % HAIR.length];
  const cloth = o.suit ? 0x1b2433 : SHIRT[(i * 2 + 1) % SHIRT.length];
  const topM = mat(cloth, { roughness: .85 });
  const pantM = mat(o.suit ? 0x1b2433 : PANTS[i % PANTS.length], { roughness: .8 });
  const shoeM = mat(f && i % 2 ? 0x2b1d17 : 0x14110f, { roughness: .45 });
  const hairM = mat(hairC, { roughness: .55 });
  const longSleeve = o.suit || i % 3 !== 0;
  const root = new T.Group(); root.userData.person = true;
  const body = new T.Group(); root.add(body); // scaled body
  body.scale.setScalar(sc);
  const ms = [];
  const add = (geo, m, parent, x = 0, y = 0, z = 0) => { const me = new T.Mesh(geo, m); me.position.set(x, y, z); me.castShadow = true; me.receiveShadow = true; parent.add(me); ms.push(me); return me; };

  const pelvis = new T.Group(); body.add(pelvis);
  add(g.pelvis, o.suit ? pantM : pantM, pelvis, 0, 0, 0);
  const chest = new T.Group(); chest.position.set(0, .04, 0); pelvis.add(chest);
  const torsoG = g.torso.clone();
  if (f) { torsoG.scale(.9, 1, .98); }
  add(torsoG, topM, chest, 0, 0, 0);
  if (o.suit) {
    // shirt V + tie
    const shirt = new T.Mesh(new T.PlaneGeometry(.09, .22), mat(0xf4f4f2, { roughness: .7 })); shirt.position.set(0, .45, .108); chest.add(shirt);
    if (!f) { const tie = new T.Mesh(new T.PlaneGeometry(.035, .22), mat(i % 2 ? 0x14365a : 0x7f1d1d, { roughness: .5 })); tie.position.set(0, .43, .11); chest.add(tie); }
    // lapels
    [-1, 1].forEach(s => { const l = new T.Mesh(new T.PlaneGeometry(.05, .24), topM); l.position.set(s * .06, .44, .109); l.rotation.z = -s * .35; chest.add(l); });
  }
  add(g.neck, skin, chest, 0, .6, 0);
  const head = new T.Group(); head.position.set(0, .73, .0); chest.add(head);
  // head parts merged into 2 meshes: skin + dark features
  const hs = [g.head.clone()];
  const nose = g.nose.clone(); nose.translate(0, -.012, .1); hs.push(nose);
  [-1, 1].forEach(s => { const e = g.ear.clone(); e.translate(s * .092, -.005, -.005); hs.push(e); });
  add(mergeGeometries(hs), skin, head);
  const fs = [];
  [-1, 1].forEach(s => {
    const e = g.eye.clone(); e.translate(s * .036, .012, .1); fs.push(e);
    const b = g.brow.clone(); b.rotateZ(s * -.1); b.translate(s * .037, .034, .101); fs.push(b);
  });
  
  add(mergeGeometries(fs), mat(0x2a1d16, { roughness: .6 }), head);
  // hair / hijab
  if (o.hijab) {
    const sm = mat(SCARF[i % SCARF.length], { roughness: .9 });
    add(g.hijabHead, sm, head, 0, .012, -.005);
    add(g.hijabDrape, sm, head, 0, -.02, -.015);
    // face opening (skin disc slightly in front)
    const face = new T.Mesh(new T.CircleGeometry(.07, 20), skin); face.scale.set(1, 1.15, 1); face.position.set(0, -.005, .118); head.add(face);
    [-1, 1].forEach(s => { const e = g.eye.clone(); const m = new T.Mesh(e, mat(0x1c1410)); m.position.set(s * .033, .018, .121); head.add(m); });
    const nn = new T.Mesh(g.nose, skin); nn.position.set(0, -.012, .123); head.add(nn);
  } else if (f) {
    add(g.hairShort, hairM, head, 0, .008, -.005);
    const back = add(g.hairLongBack, hairM, head, 0, -.1, -.06);
    if (i % 2) { back.scale.set(.8, 1.1, .8); back.position.y = -.12; }
  } else {
    add(g.hairShort, hairM, head, 0, .004, -.012);
    if (i % 4 === 1) { const b = new T.Mesh(new T.SphereGeometry(.07, 10, 8), hairM); b.scale.set(1, .5, .6); b.position.set(0, -.07, .075); head.add(b); } // beard
  }

  // arms
  const arms = [];
  [-1, 1].forEach(s => {
    const sh = new T.Group(); sh.position.set(s * .205, 1.38 - .04 - .0, 0); // relative to body (floor) – set later with pelvis
    body.add(sh);
    const up = add(limb(.05, .3), longSleeve || true ? topM : skin, sh);
    const el = new T.Group(); el.position.set(0, -.3, 0); sh.add(el);
    const fore = add(limb(.042, .27), longSleeve ? topM : skin, el);
    const hand = new T.Group(); hand.position.set(0, -.27, 0); el.add(hand);
    const hg = g.hand.clone(); hg.translate(0, -.045, 0); const tg = g.thumb.clone(); tg.rotateZ(s * .5); tg.translate(s * -.03, -.03, .01);
    const hm = add(mergeGeometries([hg, tg]), skin, hand); hm.castShadow = false;
    arms.push({ sh, el, hand, s });
  });
  // legs
  const legs = [];
  [-1, 1].forEach(s => {
    const hip = new T.Group(); body.add(hip);
    add(limb(.082, .43), pantM, hip);
    const kn = new T.Group(); kn.position.set(0, -.43, 0); hip.add(kn);
    add(limb(.062, .43), pantM, kn);
    const ft = new T.Group(); ft.position.set(0, -.43, 0); kn.add(ft);
    const sg = new T.BoxGeometry(.095, .07, .27); sg.translate(0, -.03, .07);
    add(sg, shoeM, ft).castShadow = false;
    legs.push({ hip, kn, ft, s });
  });

  const P = { root, body, pelvis, chest, head, arms, legs, sc, f };
  P.pose = (st) => poseFn(P, st);
  P.meshes = ms;
  return P;
}

const _a = new T.Vector3(), _b = new T.Vector3(), _c = new T.Vector3(), _d = new T.Vector3(), _e = new T.Vector3(), _q = new T.Quaternion(), _q2 = new T.Quaternion();
const DOWN = new T.Vector3(0, -1, 0);
function ik(top, mid, shoulder, target, l1, l2, pole) {
  // shoulder/target are in body space. Bones: top.quaternion (parent = body), mid.quaternion (parent = top)
  _a.copy(target).sub(shoulder);
  let c = _a.length(); const max = (l1 + l2) * .999; if (c > max) c = max; if (c < .05) c = .05;
  _a.normalize();
  const cosA = Math.max(-1, Math.min(1, (l1 * l1 + c * c - l2 * l2) / (2 * l1 * c)));
  const al = Math.acos(cosA);
  _b.copy(pole).addScaledVector(_a, -pole.dot(_a)); if (_b.lengthSq() < 1e-6) _b.set(0, 0, 1); _b.normalize();
  _c.copy(_a).multiplyScalar(Math.cos(al)).addScaledVector(_b, Math.sin(al)).multiplyScalar(l1); // elbow offset
  _d.copy(_c).normalize();
  top.position.copy(shoulder);
  top.quaternion.setFromUnitVectors(DOWN, _d);
  _e.copy(_a).multiplyScalar(c).sub(_c).normalize(); // forearm dir in body space
  _q.copy(top.quaternion).invert();
  _e.applyQuaternion(_q);
  mid.quaternion.setFromUnitVectors(DOWN, _e);
}

const SHOULDER = new T.Vector3(), TGT = new T.Vector3(), POLE = new T.Vector3();
/** st: {t, seated, typing, walk (0..1 speed), phase, i} */
function poseFn(P, st) {
  const { t, seated, walk = 0, phase = 0, i = 0 } = st;
  const hipY = seated ? .5 : .93 + Math.abs(Math.sin(phase)) * .012 * walk;
  const lean = seated ? .06 : 0;
  P.pelvis.position.set(0, hipY, 0);
  P.chest.rotation.x = lean + Math.sin(t * 1.3 + i) * .008;
  P.chest.position.y = .04;
  P.head.rotation.set(seated ? .05 : 0, Math.sin(t * .45 + i * 2) * .22 * (walk ? .2 : 1), Math.sin(t * .31 + i) * .03);
  // shoulders sit on chest; compute in body space
  P.arms.forEach(a => {
    const s = a.s;
    SHOULDER.set(s * .205, hipY + .04 + .5 - Math.sin(lean) * 0, Math.sin(lean) * .5);
    if (seated) {
      const k = Math.sin(t * (7 + (i % 5)) + s * 1.7) * .012;
      TGT.set(s * .13, .76 + k, .5 + Math.sin(t * 5 + i + s) * .008);
      if (st.mouse && s > 0) TGT.set(.38, .76, .5 + Math.sin(t * 1.1 + i) * .02);
      POLE.set(s * .5, -1, -.25);
    } else {
      const sw = Math.sin(phase) * .28 * walk * -s;
      TGT.set(s * .26, hipY + .04 + .5 - .55, sw + .02);
      TGT.y += Math.abs(sw) * .08;
      POLE.set(s * .4, -.3, -1);
    }
    ik(a.sh, a.el, SHOULDER, TGT, .3, .27, POLE);
    // hand roughly continues forearm; flatten when typing
    a.hand.rotation.set(seated ? -.55 : -.1, 0, 0);
  });
  P.legs.forEach(l => {
    const s = l.s;
    const hip = _a.set(s * .09, hipY, 0).clone();
    if (seated) {
      TGT.set(s * .11, .06, .47 + (i % 3) * .03);
      POLE.set(0, .3, 1);
    } else {
      const ph = phase + (s > 0 ? Math.PI : 0), sw = Math.sin(ph) * .27 * walk, lift = Math.max(0, Math.cos(ph)) * .1 * walk;
      TGT.set(s * .09, .05 + lift, sw);
      POLE.set(0, .2, 1);
    }
    ik(l.hip, l.kn, hip.clone(), TGT.clone(), .43, .43, POLE);
    l.ft.rotation.set(seated ? 0 : 0, 0, 0);
    // keep foot flat on floor: counter parent rotations
    _q.copy(l.hip.quaternion).multiply(l.kn.quaternion).invert();
    l.ft.quaternion.copy(_q);
  });
}

export const PEOPLE_INFO = 'procedural humans (shaped primitives + IK)';
