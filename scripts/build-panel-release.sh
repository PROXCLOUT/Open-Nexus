#!/usr/bin/env bash
# Reproducible release of the control plane + UI (ADR-0022): ONE signed tarball that scripts/install-panel.sh and
# scripts/update-panel.sh put into the platform cell p-panel. Same pattern as components/edge-caddy/build.sh:
# pins, SHA-256, Ed25519 signature over the entry.
#
#   build-panel-release.sh check                         static checks only (no network, no build): pins.json against the lock files,
#                                                        required files, `bash -n` of every shell script of the release
#   build-panel-release.sh build [DIR] [--version V]     check, composer install --no-dev --classmap-authoritative, UI build, tarball,
#                                                        DIR/opennexus-panel-V.tar.gz and DIR/opennexus-panel-V.entry.json
#                                                        (default DIR: ./out/panel; default V: VERSION file or 0.0.0-dev+<commit>)
#        --skip-ui-build                                 use the existing components/ui/dist (CI built it already)
#        --no-smoke                                      skip the prod boot of the finished tree (`bin/console about` with dummy environment)
#   build-panel-release.sh entry FILE.tar.gz             write FILE's .entry.json for an existing tarball
#   build-panel-release.sh sign FILE.tar.gz              sign the entry with the Ed25519 key in $NEXUS_STORE_SIGNING_KEY (PEM file)
#                                                        -> FILE.entry.json.sig  (Base64(Ed25519 over the raw bytes), as contracts/update-feed.md)
#   build-panel-release.sh verify FILE.tar.gz            verify signature (public key in $NEXUS_STORE_PUBKEY, PEM file), tarball hash and contents
#   build-panel-release.sh refresh-pins                  write the SHA-256 of the lock files into deploy/pins.json
#
# What decides the result is pinned: the lock files (composer.lock, package-lock.json: SHA-256 in pins.json), the build flags, and the
# tarball itself is deterministic (sorted, fixed owner and times from the last commit). The tarball contains no secrets and no
# environment-specific values: .env.local, the APP_SECRET and the keys are written on the target by install-panel.sh.
# Building needs PHP 8.4 with composer, Node 20 and some GB of RAM: run it on a build machine or in CI, not on a small VM.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CP="$ROOT/components/control-plane"
UI="$ROOT/components/ui"
PINS="$CP/deploy/pins.json"

need() { command -v "$1" >/dev/null 2>&1 || { echo "build-panel-release: '$1' is missing" >&2; exit 2; }; }
die() { echo "build-panel-release: $*" >&2; exit 1; }
pin() { jq -er "$1" "$PINS"; }
sha() { sha256sum "$1" | cut -d' ' -f1; }

check() {
  need jq; need sha256sum
  [ "$(pin .schema)" = "1" ] || die "unknown pins.json schema"
  [ "$(pin .artifact.role)" = "panel" ] || die "pins.json: artifact.role must be panel"
  local f want got
  while read -r f; do
    want="$(pin ".sources[\"$f\"]")"
    got="$(sha "$ROOT/$f")"
    [ "$want" = "$got" ] || die "$f differs from pins.json (want $want, got $got); run: build-panel-release.sh refresh-pins"
  done < <(jq -r '.sources | keys[]' "$PINS")
  # every shell script that ships with the release must parse
  local s
  for s in "$CP"/deploy/*.sh "$CP/deploy/nexus-console" "$ROOT/scripts/install-panel.sh" "$ROOT/scripts/update-panel.sh" "$ROOT/scripts/build-panel-release.sh"; do
    [ -f "$s" ] || die "missing: $s"
    bash -n "$s" || die "syntax error in $s"
  done
  # the units name only files and users that exist; the Caddyfile carries no secret
  grep -q 'EnvironmentFile=/etc/opennexus-panel/panel.env' "$CP/deploy/systemd/opennexus-worker.service" || die "worker unit lacks the environment file"
  ! grep -rqE 'APP_SECRET=[^ ]' "$CP/deploy" || die "deploy/ must not contain a secret"
}

# the version of the release: --version, else the VERSION file next to the repository root, else a development version
version_of() {
  local v="${1:-}"
  [ -n "$v" ] || { [ -f "$ROOT/VERSION" ] && v="$(tr -d '[:space:]' <"$ROOT/VERSION")"; } || true
  [ -n "$v" ] || v="0.0.0-dev+$(git -C "$ROOT" rev-parse --short=12 HEAD 2>/dev/null || echo nogit)"
  [[ "$v" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?(\+[0-9A-Za-z.]+)?$ ]] || die "invalid version: $v"
  printf '%s' "$v"
}

epoch() { git -C "$ROOT" log -1 --format=%ct 2>/dev/null || echo "${SOURCE_DATE_EPOCH:-0}"; }

build() {
  local out="$ROOT/out/panel" ver="" skip_ui=0 smoke=1
  while [ $# -gt 0 ]; do
    case "$1" in
      --version) ver="${2:?--version needs a value}"; shift ;;
      --skip-ui-build) skip_ui=1 ;;
      --no-smoke) smoke=0 ;;
      -*) die "unknown option $1" ;;
      *) out="$1" ;;
    esac
    shift
  done
  check
  need php; need composer; need tar; need gzip; need openssl
  ver="$(version_of "$ver")"
  mkdir -p "$out"
  local stage name tarball
  stage="$(mktemp -d)"
  # expanded now: `stage` is local and gone when the EXIT trap runs (set -u: "unbound variable", v0.1.2 release run)
  # shellcheck disable=SC2064
  trap "rm -rf '$stage'" EXIT
  name="opennexus-panel-$ver"
  tarball="$out/$name.tar.gz"
  local tree="$stage/$name"
  mkdir -p "$tree/components/control-plane" "$tree/components/ui" "$tree/components/default-pages" "$tree/contracts"

  # 1. control plane without development files, then production dependencies only
  tar -C "$CP" --exclude=./vendor --exclude=./var --exclude=./tests --exclude=./fixtures --exclude=./deploy --exclude=./.phpunit.cache \
      --exclude=./phpunit.dist.xml --exclude=./phpunit.xml --exclude='./.env.local*' --exclude=./.env.dev --exclude=./.env.test \
      --exclude=./bin/phpunit --exclude=./README.md -cf - . | tar -C "$tree/components/control-plane" -xf -
  cp "$CP/composer.json" "$CP/composer.lock" "$tree/components/control-plane/"
  mapfile -t cflags < <(jq -r '.toolchain.composer[]' "$PINS")
  (cd "$tree/components/control-plane" && composer "${cflags[@]}")
  mkdir -p "$tree/components/control-plane/var"

  # 2. the UI: the built, static files only (no node_modules, no sources)
  if [ "$skip_ui" = 0 ]; then
    need node; need npm
    mapfile -t uflags < <(jq -r '.toolchain.ui[]' "$PINS")
    (cd "$UI" && npm "${uflags[@]}" && npm run build)
  fi
  [ -f "$UI/dist/index.html" ] || die "components/ui/dist/index.html is missing (build the UI or pass --skip-ui-build after building it)"
  cp -a "$UI/dist" "$tree/components/ui/dist"
  cp -a "$ROOT/components/default-pages/dist" "$tree/components/default-pages/dist"
  cp "$ROOT/contracts/openapi.yaml" "$tree/contracts/openapi.yaml"
  cp -a "$CP/deploy" "$tree/deploy"
  rm -f "$tree/deploy/pins.json"

  # 3. what the release is (no timestamps of the build: the same inputs give the same bytes)
  jq -S -n --arg v "$ver" --arg commit "$(git -C "$ROOT" rev-parse HEAD 2>/dev/null || echo unknown)" \
     --arg cl "$(sha "$CP/composer.lock")" --arg ul "$(sha "$UI/package-lock.json")" --arg php "$(pin .toolchain.php)" \
     '{schema: 1, name: "opennexus-panel", version: $v, commit: $commit, php: $php, composerLockSha256: $cl, uiLockSha256: $ul}' >"$tree/RELEASE.json"

  local r
  while read -r r; do
    [ -e "$tree/$r" ] || die "release lacks $r"
  done < <(jq -r '.required[]' "$PINS")

  # 4. nothing from development may be inside
  # grep -c reads everything: `grep -q` ends early, the writer dies by SIGPIPE and pipefail turns the hit into a miss
  if [ "$(find "$tree" -name '.env.local*' -o -name 'data.db' -o -name '*.key' -o -name 'phpunit*' | grep -c . || true)" != 0 ]; then
    die "the release tree contains a development or secret file"
  fi

  # 5. boot the tree as production would: a generated secret, no database connection needed
  if [ "$smoke" = 1 ]; then
    (cd "$tree/components/control-plane" && APP_ENV=prod APP_DEBUG=0 APP_SECRET="$(openssl rand -base64 48)" \
      DATABASE_URL='postgresql://nexus-cp@localhost/nexus?host=/var/run/postgresql&serverVersion=17&charset=utf8' \
      NEXUS_UPDATE_PUBKEY=/nonexistent php bin/console cache:warmup --no-interaction >/dev/null) || die "the release tree does not boot in prod (cache:warmup)"
    rm -rf "$tree/components/control-plane/var" && mkdir -p "$tree/components/control-plane/var"
  fi

  # 6. deterministic tarball
  local ts; ts="$(epoch)"
  tar -C "$stage" --sort=name --mtime="@$ts" --owner=0 --group=0 --numeric-owner --mode=u+rwX,go+rX,go-w --format=gnu -cf - "$name" | gzip -n -9 >"$tarball"
  entry "$tarball"
}

# entry writes FILE.entry.json for a tarball (same inputs, same bytes)
entry() {
  need jq; need sha256sum; need tar
  local t="$1" e
  [ -f "$t" ] || die "no such file: $t"
  e="${t%.tar.gz}.entry.json"
  local top ver sum size
  top="$(tar -tzf "$t" | sed -n 1p | cut -d/ -f1)"   # not head: tar would die by SIGPIPE ("write error") under pipefail
  ver="$(tar -xzOf "$t" "$top/RELEASE.json" | jq -er .version)"
  sum="$(sha "$t")"; size="$(stat -c %s "$t")"
  jq -S -n --arg sha "$sum" --argjson size "$size" --arg ver "$ver" --arg dir "$top" \
     --slurpfile rel <(tar -xzOf "$t" "$top/RELEASE.json") --slurpfile pins "$PINS" '
    {schema: 1, kind: "platform-release", name: $pins[0].artifact.name, role: $pins[0].artifact.role, version: $ver,
     installPath: $pins[0].artifact.installPath, directory: $dir, sha256: $sha, size: $size,
     php: $pins[0].toolchain.php, commit: $rel[0].commit, composerLockSha256: $rel[0].composerLockSha256, uiLockSha256: $rel[0].uiLockSha256}' >"$e"
  echo "build-panel-release: $e (sha256 $sum)"
}

# shellcheck source=lib/pqsig.sh
. "$(dirname "${BASH_SOURCE[0]}")/lib/pqsig.sh"

sign() {
  need openssl
  : "${NEXUS_STORE_SIGNING_KEY:?set NEXUS_STORE_SIGNING_KEY to the Ed25519 private key (PEM)}"
  local e="${1%.tar.gz}.entry.json"
  [ -f "$e" ] || die "no entry: $e (run entry first)"
  openssl pkeyutl -sign -inkey "$NEXUS_STORE_SIGNING_KEY" -rawin -in "$e" | base64 -w0 >"$e.sig"
  echo >>"$e.sig"
  # HP-08: zweite Signatur ML-DSA-65 (Base64 wie .sig) mit NEXUS_STORE_PQ_SIGNING_KEY; der Schluesselsatz (store-pubkey.pem) nennt dann beide
  if [ -n "${NEXUS_STORE_PQ_SIGNING_KEY:-}" ]; then
    local pqbin; pqbin="$(mktemp)"
    pq_sign "$NEXUS_STORE_PQ_SIGNING_KEY" "$e" "$pqbin" || { rm -f "$pqbin"; die "ML-DSA-65 signature failed"; }
    base64 -w0 "$pqbin" >"$e.mldsa.sig"; echo >>"$e.mldsa.sig"; rm -f "$pqbin"
  else
    rm -f "$e.mldsa.sig"
  fi
  echo "build-panel-release: signed $e"
}

verify() {
  need openssl; need jq; need sha256sum; need tar
  : "${NEXUS_STORE_PUBKEY:?set NEXUS_STORE_PUBKEY to the Ed25519 public key (PEM)}"
  local t="$1" e sigbin
  e="${t%.tar.gz}.entry.json"
  [ -f "$t" ] && [ -f "$e" ] && [ -f "$e.sig" ] || die "tarball, entry or signature is missing next to $t"
  sigbin="$(mktemp)"
  trap 'rm -f "$sigbin"' RETURN
  base64 -d "$e.sig" >"$sigbin" || die "signature is not Base64"
  # HP-08: NEXUS_STORE_PUBKEY ist ein Schluesselsatz (Ed25519 [+ ML-DSA-65]); mit ML-DSA-Schluessel ist $e.mldsa.sig Pflicht
  local kd rc=0; kd="$(mktemp -d)"
  pq_split_keyset "$NEXUS_STORE_PUBKEY" "$kd/ed.pem" "$kd/pq.pem" || rc=$?
  [ "$rc" = 0 ] || [ "$rc" = 2 ] || { rm -rf "$kd"; die "store key file is not one Ed25519 key plus at most one ML-DSA-65 key"; }
  if ! openssl pkeyutl -verify -pubin -inkey "$kd/ed.pem" -rawin -in "$e" -sigfile "$sigbin" >/dev/null 2>&1; then rm -rf "$kd"; die "signature of $e does not verify"; fi
  if [ "$rc" = 0 ]; then
    [ -f "$e.mldsa.sig" ] || { rm -rf "$kd"; die "the store key requires the ML-DSA-65 signature $e.mldsa.sig"; }
    base64 -d "$e.mldsa.sig" >"$kd/pq.sig" 2>/dev/null || { rm -rf "$kd"; die "ML-DSA-65 signature is not Base64"; }
    pq_verify "$kd/pq.pem" "$e" "$kd/pq.sig" || { rm -rf "$kd"; die "ML-DSA-65 signature of $e does not verify"; }
  fi
  rm -rf "$kd"
  [ "$(jq -er .kind "$e")" = "platform-release" ] && [ "$(jq -er .role "$e")" = "panel" ] || die "entry is not a panel release"
  [ "$(jq -er .sha256 "$e")" = "$(sha "$t")" ] || die "tarball does not match the signed entry (sha256)"
  [ "$(jq -er .size "$e")" = "$(stat -c %s "$t")" ] || die "tarball does not match the signed entry (size)"
  # one top-level directory, no absolute or parent paths, no special files (device nodes, fifos)
  local top; top="$(jq -er .directory "$e")"
  [[ "$top" =~ ^opennexus-panel-[0-9A-Za-z.+-]+$ ]] || die "entry names an unexpected directory"
  tar -tzf "$t" | awk -v top="$top" '
    $0 ~ /^\// || $0 ~ /(^|\/)\.\.(\/|$)/ { bad = 1 }
    index($0, top "/") != 1 && $0 != top "/" { bad = 1 }
    END { exit bad }' || die "tarball contains paths outside $top/"
  if [ "$(tar -tvzf "$t" | cut -c1 | grep -cv '[-dlh]' || true)" != 0 ]; then die "tarball contains special files"; fi
  # every entry readable for the user nexus-cp (a build under umask 077 made v0.1.9 root-only: "Could not open input file: bin/console")
  if [ "$(tar -tvzf "$t" | cut -c1-10 | grep -cv '^[-dlh]......r' || true)" != 0 ]; then die "tarball contains entries others cannot read (umask of the build?)"; fi
  echo "build-panel-release: signature, hash and contents ok ($(jq -er .version "$e"))"
}

refresh_pins() {
  need jq; need sha256sum
  local f tmp
  tmp="$(mktemp)"
  cp "$PINS" "$tmp"
  while read -r f; do
    jq --arg f "$f" --arg h "$(sha "$ROOT/$f")" '.sources[$f] = $h' "$tmp" >"$tmp.n" && mv "$tmp.n" "$tmp"
  done < <(jq -r '.sources | keys[]' "$PINS")
  cp "$tmp" "$PINS"; rm -f "$tmp"
  echo "build-panel-release: pins refreshed"
}

cmd="${1:-check}"; [ $# -eq 0 ] || shift
case "$cmd" in
  check) check; echo "build-panel-release: pins and scripts ok" ;;
  build) build "$@" ;;
  entry) entry "${1:?usage: entry FILE.tar.gz}" ;;
  sign) sign "${1:?usage: sign FILE.tar.gz}" ;;
  verify) verify "${1:?usage: verify FILE.tar.gz}" ;;
  refresh-pins) refresh_pins ;;
  *) echo "usage: build-panel-release.sh check|build|entry|sign|verify|refresh-pins" >&2; exit 2 ;;
esac
