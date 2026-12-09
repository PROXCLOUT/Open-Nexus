#!/usr/bin/env bash
# Reproducible build of the OpenNexus edge Caddy (Caddy + Coraza/OWASP CRS 4 + Cloudflare DNS module).
#
#   build.sh check          static checks only (no network, no compile): pins.json against go.mod, go.sum, main.go
#   build.sh build [DIR]    check, `go mod verify`, compile into DIR (default ./out) and write DIR/caddy.entry.json
#   build.sh entry [DIR]   write DIR/caddy.entry.json for an existing DIR/caddy (build does this itself)
#   build.sh sign  [DIR]    sign DIR/caddy.entry.json with the Ed25519 key in $NEXUS_STORE_SIGNING_KEY (PEM file)
#                           -> DIR/caddy.entry.json.sig  (Base64(Ed25519 over the raw bytes), as in contracts/update-feed.md)
#   build.sh verify [DIR]   verify the signature with the public key in $NEXUS_STORE_PUBKEY (PEM file) and the binary hash
#
# Everything that decides the result is pinned: the Go toolchain version, every module version and hash (go.sum), the
# build flags, and the three source files (SHA-256 in pins.json). Compiling is heavy (several GB of RAM for the linker):
# run it on a build machine or in CI, never on a small development VM. The hash of the binary is only
# meaningful when the same toolchain builds it again; the entry therefore records the toolchain.
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PINS="$HERE/pins.json"
cmd="${1:-check}"
out="${2:-$HERE/out}"

need() { command -v "$1" >/dev/null 2>&1 || { echo "build.sh: '$1' is missing" >&2; exit 2; }; }
pin() { jq -er "$1" "$PINS"; }
die() { echo "build.sh: $*" >&2; exit 1; }

check() {
  need jq; need sha256sum
  [ "$(pin .schema)" = "1" ] || { echo "build.sh: unknown pins.json schema" >&2; exit 1; }
  for f in go.mod go.sum main.go; do
    want="$(pin ".sources[\"$f\"]")"
    got="$(sha256sum "$HERE/$f" | cut -d' ' -f1)"
    [ "$want" = "$got" ] || { echo "build.sh: $f differs from pins.json (want $want, got $got)" >&2; exit 1; }
  done
  # every pinned module must be required with exactly that version in go.mod
  for k in caddy waf dnsCloudflare; do
    p="$(pin ".modules.$k.path")"; v="$(pin ".modules.$k.version")"
    grep -Eq "^[[:space:]]*${p//./\\.}[[:space:]]+${v//./\\.}([[:space:]]|\$)" "$HERE/go.mod" ||
      { echo "build.sh: go.mod does not require $p $v" >&2; exit 1; }
  done
  for k in coraza coreRuleSet; do
    p="$(pin ".embedded.$k.path")"; v="$(pin ".embedded.$k.version")"
    grep -Eq "^[[:space:]]*${p//./\\.}[[:space:]]+${v//./\\.}([[:space:]]|\$)" "$HERE/go.mod" ||
      { echo "build.sh: go.mod does not require $p $v" >&2; exit 1; }
  done
}

build() {
  check
  need go
  want="go$(pin .toolchain.go)"
  have="$(go env GOVERSION)"
  [ "$want" = "$have" ] || { echo "build.sh: toolchain is $have, pins.json wants $want" >&2; exit 1; }
  mkdir -p "$out"
  export CGO_ENABLED=0 GOOS="$(pin .artifact.goos)" GOARCH="$(pin .artifact.goarch)" GOTOOLCHAIN=local
  export GOFLAGS=-mod=readonly GOPROXY="$(pin .toolchain.goproxy)" GOSUMDB="$(pin .toolchain.gosumdb)"
  (cd "$HERE" && go mod verify)
  mapfile -t flags < <(jq -r '.toolchain.buildFlags[]' "$PINS")
  (cd "$HERE" && go build "${flags[@]}" -o "$out/caddy" .)
  # the modules must really be in the binary (runs only when the target is this machine)
  if [ "$GOOS/$GOARCH" = "$(go env GOHOSTOS)/$(go env GOHOSTARCH)" ]; then
    mods="$("$out/caddy" list-modules)"
    for m in $(jq -r '.requiredModules[]' "$PINS"); do
      grep -qx "$m" <<<"$mods" || { echo "build.sh: module $m is missing from the binary" >&2; exit 1; }
    done
  fi
  entry "$out"
}

# entry writes the store/feed entry for the binary in DIR. No timestamps: the same inputs give the same bytes.
entry() {
  need jq; need sha256sum
  d="$1"
  sum="$(sha256sum "$d/caddy" | cut -d' ' -f1)"
  size="$(stat -c %s "$d/caddy")"
  jq -S -n --arg sha "$sum" --argjson size "$size" --slurpfile pins "$PINS" '
    {schema: 1, kind: "platform-binary", name: $pins[0].artifact.name, role: $pins[0].artifact.role,
     installPath: $pins[0].artifact.installPath, goos: $pins[0].artifact.goos, goarch: $pins[0].artifact.goarch,
     sha256: $sha, size: $size,
     caddy: $pins[0].modules.caddy.version, waf: $pins[0].modules.waf.version, dnsCloudflare: $pins[0].modules.dnsCloudflare.version,
     coraza: $pins[0].embedded.coraza.version, crs: $pins[0].embedded.coreRuleSet.crsVersion,
     toolchain: $pins[0].toolchain.go, sources: $pins[0].sources, modules: $pins[0].requiredModules}' >"$d/caddy.entry.json"
  echo "build.sh: $d/caddy.entry.json (sha256 $sum)"
}

# shellcheck source=../../scripts/lib/pqsig.sh
. "$(dirname "${BASH_SOURCE[0]}")/../../scripts/lib/pqsig.sh"

sign() {
  need openssl
  : "${NEXUS_STORE_SIGNING_KEY:?set NEXUS_STORE_SIGNING_KEY to the Ed25519 private key (PEM)}"
  openssl pkeyutl -sign -inkey "$NEXUS_STORE_SIGNING_KEY" -rawin -in "$out/caddy.entry.json" | base64 -w0 >"$out/caddy.entry.json.sig"
  echo >>"$out/caddy.entry.json.sig"
  # HP-08: zweite Signatur ML-DSA-65 (Base64 wie .sig) mit NEXUS_STORE_PQ_SIGNING_KEY; der Schluesselsatz (store-pubkey.pem) nennt dann beide
  if [ -n "${NEXUS_STORE_PQ_SIGNING_KEY:-}" ]; then
    local pqbin; pqbin="$(mktemp)"
    pq_sign "$NEXUS_STORE_PQ_SIGNING_KEY" "$out/caddy.entry.json" "$pqbin" || { rm -f "$pqbin"; die "ML-DSA-65 signature failed"; }
    base64 -w0 "$pqbin" >"$out/caddy.entry.json.mldsa.sig"; echo >>"$out/caddy.entry.json.mldsa.sig"; rm -f "$pqbin"
  else
    rm -f "$out/caddy.entry.json.mldsa.sig"
  fi
  echo "build.sh: signed $out/caddy.entry.json"
}

verify() {
  need openssl; need jq; need sha256sum
  : "${NEXUS_STORE_PUBKEY:?set NEXUS_STORE_PUBKEY to the Ed25519 public key (PEM)}"
  base64 -d "$out/caddy.entry.json.sig" >"$out/.sig.bin"
  trap 'rm -f "$out/.sig.bin"' EXIT
  # HP-08: NEXUS_STORE_PUBKEY ist ein Schluesselsatz (Ed25519 [+ ML-DSA-65]); mit ML-DSA-Schluessel ist $out/caddy.entry.json.mldsa.sig Pflicht
  kd=""; rc=0; kd="$(mktemp -d)"
  pq_split_keyset "$NEXUS_STORE_PUBKEY" "$kd/ed.pem" "$kd/pq.pem" || rc=$?
  [ "$rc" = 0 ] || [ "$rc" = 2 ] || { rm -rf "$kd"; die "store key file is not one Ed25519 key plus at most one ML-DSA-65 key"; }
  if ! openssl pkeyutl -verify -pubin -inkey "$kd/ed.pem" -rawin -in "$out/caddy.entry.json" -sigfile "$out/.sig.bin" >/dev/null 2>&1; then rm -rf "$kd"; die "signature of $out/caddy.entry.json does not verify"; fi
  if [ "$rc" = 0 ]; then
    [ -f "$out/caddy.entry.json.mldsa.sig" ] || { rm -rf "$kd"; die "the store key requires the ML-DSA-65 signature $out/caddy.entry.json.mldsa.sig"; }
    base64 -d "$out/caddy.entry.json.mldsa.sig" >"$kd/pq.sig" 2>/dev/null || { rm -rf "$kd"; die "ML-DSA-65 signature is not Base64"; }
    pq_verify "$kd/pq.pem" "$out/caddy.entry.json" "$kd/pq.sig" || { rm -rf "$kd"; die "ML-DSA-65 signature of $out/caddy.entry.json does not verify"; }
  fi
  rm -rf "$kd"
  want="$(jq -er .sha256 "$out/caddy.entry.json")"
  got="$(sha256sum "$out/caddy" | cut -d' ' -f1)"
  [ "$want" = "$got" ] || { echo "build.sh: binary does not match the signed entry" >&2; exit 1; }
  echo "build.sh: signature and binary hash ok"
}

case "$cmd" in
  check) check; echo "build.sh: pins ok" ;;
  build) build ;;
  entry) entry "$out" ;;
  sign) sign ;;
  verify) verify ;;
  *) echo "usage: build.sh check|build|entry|sign|verify [DIR]" >&2; exit 2 ;;
esac
