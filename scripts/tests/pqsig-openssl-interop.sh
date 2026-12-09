#!/usr/bin/env bash
# ML-DSA-65 zwischen Go (internal/pqsig) und der openssl-CLI, beide Richtungen.
# nexusd startet keine Prozesse, auch nicht in Tests (N4, internal/nosh): darum ruft dieses Skript openssl auf und der
# Go-Test TestInteropOpenSSLLive liest und schreibt nur Dateien in PQSIG_OPENSSL_DIR.
# Ohne openssl mit ML-DSA: Hinweis und Ende mit 0.
set -euo pipefail
ROOT=$(cd "$(dirname "$0")/../.." && pwd)
command -v openssl >/dev/null || { echo "openssl fehlt: uebersprungen"; exit 0; }
command -v go >/dev/null || { echo "go fehlt: uebersprungen"; exit 0; }
DIR=$(mktemp -d)
trap 'rm -rf "$DIR"' EXIT

if ! openssl genpkey -algorithm ML-DSA-65 -out "$DIR/full.pem" 2>/dev/null; then
  echo "openssl ohne ML-DSA: uebersprungen"; exit 0
fi
openssl genpkey -provparam ml-dsa.output_formats=seed-only -algorithm ML-DSA-65 -out "$DIR/k.pem"

(cd "$ROOT/components/nexusd" && PQSIG_OPENSSL_DIR="$DIR" go test -count=1 -run '^TestInteropOpenSSLLive$' ./internal/pqsig/)

for f in pub.pem m s; do
  [ -s "$DIR/$f" ] || { echo "FAIL: Go-Test hat $f nicht geschrieben"; exit 1; }
done
if openssl pkeyutl -verify -pubin -inkey "$DIR/pub.pem" -rawin -in "$DIR/m" -sigfile "$DIR/s" >/dev/null; then
  echo "ok: OpenSSL-Schluessel in Go gelesen, Go-Signatur von openssl bestaetigt"
else
  echo "FAIL: openssl verwirft die Go-Signatur"; exit 1
fi
