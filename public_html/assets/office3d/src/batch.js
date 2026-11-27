// Geometry batcher: collects transformed primitives per material and merges them into one mesh per material
// (so hundreds of boxes/cylinders become a handful of draw calls). Also tracks solid rectangles for walk-mode collision.
import * as T from 'three';
import { mergeGeometries } from 'three/addons/utils/BufferGeometryUtils.js';
import { RoundedBoxGeometry } from 'three/addons/geometries/RoundedBoxGeometry.js';

const _v = new T.Vector3(), _q = new T.Quaternion(), _e = new T.Euler(), _one = new T.Vector3(1, 1, 1);

export function worldUV(g, tile) {
  const p = g.attributes.position, n = g.attributes.normal, uv = g.attributes.uv;
  for (let i = 0; i < p.count; i++) {
    const nx = Math.abs(n.getX(i)), ny = Math.abs(n.getY(i)), nz = Math.abs(n.getZ(i));
    const x = p.getX(i), y = p.getY(i), z = p.getZ(i);
    if (ny >= nx && ny >= nz) uv.setXY(i, x / tile, z / tile);
    else if (nx >= nz) uv.setXY(i, z / tile, y / tile);
    else uv.setXY(i, x / tile, y / tile);
  }
  uv.needsUpdate = true;
}

export function createBatcher() {
  const lists = new Map();
  const stack = [new T.Matrix4()];
  const solids = [];
  const cur = () => stack[stack.length - 1];
  const B = {
    solids,
    push(x = 0, y = 0, z = 0, ry = 0) {
      const m = new T.Matrix4().compose(_v.set(x, y, z), _q.setFromEuler(_e.set(0, ry, 0)), _one);
      stack.push(cur().clone().multiply(m));
    },
    pop() { stack.pop(); },
    add(geo, mat, x = 0, y = 0, z = 0, rx = 0, ry = 0, rz = 0, noUV) {
      const m = new T.Matrix4().compose(_v.set(x, y, z), _q.setFromEuler(_e.set(rx, ry, rz)), _one);
      geo.applyMatrix4(m); geo.applyMatrix4(cur());
      if (mat.userData && mat.userData.tile && !noUV) worldUV(geo, mat.userData.tile);
      if (!lists.has(mat)) lists.set(mat, []);
      lists.get(mat).push(geo);
      return geo;
    },
    box(w, h, d, mat, x, y, z, ry = 0, rx = 0, rz = 0) { return B.add(new T.BoxGeometry(w, h, d), mat, x, y, z, rx, ry, rz); },
    rbox(w, h, d, r, mat, x, y, z, ry = 0, rx = 0, rz = 0) { return B.add(new RoundedBoxGeometry(w, h, d, 2, r), mat, x, y, z, rx, ry, rz); },
    cyl(rt, rb, h, mat, x, y, z, seg = 18, rx = 0, ry = 0, rz = 0, open = false) { return B.add(new T.CylinderGeometry(rt, rb, h, seg, 1, open), mat, x, y, z, rx, ry, rz); },
    sph(r, mat, x, y, z, sx = 1, sy = 1, sz = 1, seg = 14) { const g = new T.SphereGeometry(r, seg, Math.max(6, seg * .7 | 0)); g.scale(sx, sy, sz); return B.add(g, mat, x, y, z); },
    plane(w, h, mat, x, y, z, rx = 0, ry = 0, rz = 0) { return B.add(new T.PlaneGeometry(w, h), mat, x, y, z, rx, ry, rz); },
    /** solid rect in the *current* transform's world space (axis-aligned bound of the box) */
    solid(w, d, x = 0, z = 0) {
      const c = new T.Vector3(x, 0, z).applyMatrix4(cur());
      const e = new T.Euler().setFromRotationMatrix(cur()); const ry = e.y;
      const ca = Math.abs(Math.cos(ry)), sa = Math.abs(Math.sin(ry));
      const hw = (w * ca + d * sa) / 2, hd = (w * sa + d * ca) / 2;
      solids.push([c.x - hw, c.z - hd, c.x + hw, c.z + hd]);
    },
    flush(parent, opts = {}) {
      const meshes = [];
      for (const [mat, geos] of lists) {
        if (!geos.length) continue;
        geos.forEach(x => { if (!x.index) { const n = x.attributes.position.count; const a = new (n > 65535 ? Uint32Array : Uint16Array)(n); for (let i = 0; i < n; i++) a[i] = i; x.setIndex(new T.BufferAttribute(a, 1)); } });
        const g = mergeGeometries(geos, false);
        if (!g) continue;
        const me = new T.Mesh(g, mat);
        const noCast = mat.transparent || mat.userData.noCast || mat.isMeshBasicMaterial;
        me.castShadow = !noCast; me.receiveShadow = !mat.isMeshBasicMaterial;
        me.matrixAutoUpdate = false; me.updateMatrix();
        parent.add(me); meshes.push(me);
        geos.forEach(x => x.dispose());
      }
      lists.clear();
      return meshes;
    },
  };
  return B;
}
