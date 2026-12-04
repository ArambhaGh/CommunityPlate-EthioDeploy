#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT/web"
npm ci
npm run build
rm -rf "$ROOT/public"
mkdir -p "$ROOT/public"
cp -R dist/. "$ROOT/public/"
