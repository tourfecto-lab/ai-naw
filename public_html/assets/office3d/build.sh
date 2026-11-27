#!/bin/sh
# Rebuilds office3d.js (single ESM bundle; three.js r160 + loaders inlined, no CDN, no importmap).
# Assets under assets/ come from the generator tools (download_assets.py + build_production_assets.py); all CC0 Poly Haven, see ATTRIBUTION.md.
set -e
cd "$(dirname "$0")"
T=$(mktemp -d); (cd "$T" && npm i --no-audit --no-fund three@0.160.0 esbuild >/dev/null)
"$T/node_modules/.bin/esbuild" src/office-scene.js --bundle --format=esm --minify --target=es2020 --outfile=office3d.js \
  --alias:three="$T/node_modules/three/build/three.module.js" --alias:three/addons="$T/node_modules/three/examples/jsm"
