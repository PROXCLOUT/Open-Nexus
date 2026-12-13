#!/bin/bash
# OpenNexus OS image build driver. Needs ROOT (mkosi) and network; run only on a build machine or in CI.
#
#   build.sh check            static checks, no root, no network (also: make check)
#   build.sh stage            build nexusd/nexus-relay, verify + stage the signed edge Caddy into build/stage
#   build.sh build            stage + mkosi build (reproducible: pinned snapshot, SOURCE_DATE_EPOCH)
#   build.sh publish CHANNEL  sort the build outputs into build/publish/CHANNEL, SHA256SUMS, gpg signature
#
# Keys are NEVER in the repository. Provide at build time (files or PKCS#11 URIs, mkosi syntax):
#   OPENNEXUS_SB_KEY / OPENNEXUS_SB_CERT          Secure Boot (db) key + certificate for the UKI / systemd-boot
#   OPENNEXUS_VERITY_KEY / OPENNEXUS_VERITY_CERT  dm-verity root hash signing key + certificate
#   NEXUS_STORE_PUBKEY                            public key of the edge Caddy store entry (and NEXUS_STORE_SIGNING_KEY for edge-caddy build)
#   OPENNEXUS_GPG_KEY                             gpg key id for publish (sysupdate verifies SHA256SUMS.gpg)
set -euo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO="$(cd "$HERE/../.." && pwd)"
PINS="$HERE/pins.json"
OUT="$HERE/build/out"
STAGE="$HERE/build/stage"
die() { echo "build.sh: $*" >&2; exit 1; }

pin() { jq -er "$1" "$PINS"; }

check() {
  command -v go >/dev/null || die "go missing"
  (cd "$HERE" && go vet ./... && go test ./...)
}

prefetch_cloudflare_key() {
  local fpr dir tmp
  fpr="$(pin .cloudflared.keyFingerprint)"
  dir="$HERE/mkosi.pkgmngr/etc/apt/keyrings"
  mkdir -p "$dir"
  tmp="$(mktemp)"
  curl -fsSL --proto '=https' --tlsv1.2 -o "$tmp" https://pkg.cloudflare.com/cloudflare-main.gpg
  if ! gpg --show-keys --with-colons "$tmp" | awk -F: '$1=="fpr"{print $10}' | grep -qx "$fpr"; then
    rm -f "$tmp"; die "fingerprint of the Cloudflare key differs from pins.json ($fpr): not building"
  fi
  install -m 0644 "$tmp" "$dir/cloudflare-main.gpg"; rm -f "$tmp"
}

stage() {
  command -v go >/dev/null || die "go missing"
  rm -rf "$STAGE"; mkdir -p "$STAGE/usr/libexec/opennexus" "$STAGE/usr/lib/opennexus/edge-caddy" "$STAGE/usr/share/doc/opennexus"
  (cd "$REPO/components/nexusd" && CGO_ENABLED=0 go build -trimpath -buildvcs=false -ldflags="-s -w -buildid= -X main.version=${OPENNEXUS_VERSION:-dev}" -o "$STAGE/usr/libexec/opennexus/nexusd" ./cmd/nexusd \
    && CGO_ENABLED=0 go build -trimpath -buildvcs=false -ldflags="-s -w -buildid= -X main.version=${OPENNEXUS_VERSION:-dev}" -o "$STAGE/usr/libexec/opennexus/nexus-relay" ./cmd/nexus-relay)
  # Edge Caddy: only as a signed artifact. A missing artifact or signature stops the build.
  local caddy="${OPENNEXUS_EDGE_CADDY_DIR:-$REPO/components/edge-caddy/out}"
  [ -f "$caddy/caddy" ] && [ -f "$caddy/caddy.entry.json.sig" ] || die "signed edge Caddy missing in $caddy (components/edge-caddy: make build sign)"
  [ -n "${NEXUS_STORE_PUBKEY:-}" ] || die "NEXUS_STORE_PUBKEY (public key, PEM file) required"
  "$REPO/components/edge-caddy/build.sh" verify "$caddy"
  install -m 0755 "$caddy/caddy" "$STAGE/usr/lib/opennexus/edge-caddy/caddy"
  install -m 0644 "$caddy/caddy.entry.json" "$caddy/caddy.entry.json.sig" "$STAGE/usr/lib/opennexus/edge-caddy/"
  install -m 0644 "$NEXUS_STORE_PUBKEY" "$STAGE/usr/lib/opennexus/edge-caddy/store-pubkey.pem"
  grep -q 'PRIVATE KEY' "$STAGE/usr/lib/opennexus/edge-caddy/store-pubkey.pem" && die "NEXUS_STORE_PUBKEY is a private key"
  # Betriebsbefehl `opennexus` (+ Selbstpruefung, Vervollstaendigung); Voreinstellungen fuer das Image liegen in rootfs/usr/lib/opennexus/opennexus.env
  install -d "$STAGE/usr/sbin" "$STAGE/usr/share/bash-completion/completions"
  install -m 0755 "$REPO/scripts/opennexus.sh" "$STAGE/usr/sbin/opennexus"
  install -d "$STAGE/usr/lib/opennexus"
  install -m 0644 "$REPO/scripts/lib/sshpw.sh" "$STAGE/usr/lib/opennexus/sshpw.sh"
  install -m 0755 "$REPO/scripts/opennexus-status.sh" "$STAGE/usr/sbin/opennexus-status"
  install -m 0644 "$REPO/scripts/opennexus.bash-completion" "$STAGE/usr/share/bash-completion/completions/opennexus"
  install -m 0644 "$REPO/docs/architecture/os-image.md" "$STAGE/usr/share/doc/opennexus/os-image.md"
  ( cd "$STAGE" && find . -type f -print0 | sort -z | xargs -0 sha256sum ) >"$HERE/build/stage.sha256"
  echo "build.sh: staged, manifest build/stage.sha256"
}

build() {
  [ "$(id -u)" = 0 ] || die "mkosi needs root"
  command -v mkosi >/dev/null || die "mkosi missing (>= 25)"
  for v in OPENNEXUS_SB_KEY OPENNEXUS_SB_CERT OPENNEXUS_VERITY_KEY OPENNEXUS_VERITY_CERT; do
    [ -n "${!v:-}" ] || die "$v not set (signing keys come from the build environment, never from the repo)"
  done
  export SOURCE_DATE_EPOCH="$(pin .sourceDateEpoch)"
  export LC_ALL=C.UTF-8 TZ=UTC
  prefetch_cloudflare_key
  stage
  mkdir -p "$OUT"
  cd "$HERE"
  mkosi --force build \
    --source-date-epoch "$SOURCE_DATE_EPOCH" \
    --image-version "${OPENNEXUS_VERSION:?OPENNEXUS_VERSION (semver, e.g. 0.3.0) required}" \
    --extra-tree "$STAGE:/" \
    --secure-boot-key "$OPENNEXUS_SB_KEY" --secure-boot-certificate "$OPENNEXUS_SB_CERT" \
    --verity-key "$OPENNEXUS_VERITY_KEY" --verity-certificate "$OPENNEXUS_VERITY_CERT"
  ( cd "$OUT" && sha256sum -- * >SHA256SUMS.build )
  echo "build.sh: outputs in $OUT"
}

publish() {
  local ch="${1:-}"; case "$ch" in stable|candidate|edge) ;; *) die "channel: stable|candidate|edge" ;; esac
  local ver="${OPENNEXUS_VERSION:?OPENNEXUS_VERSION required}" pub="$HERE/build/publish/$ch"
  [ -n "${OPENNEXUS_GPG_KEY:-}" ] || die "OPENNEXUS_GPG_KEY not set"
  mkdir -p "$pub"; local rh; rh="$(cat "$OUT/opennexus-os.roothash" 2>/dev/null)" || die "roothash missing in $OUT"
  # repart derives the partition UUIDs from the root hash: data = first 128 bit, hash = last 128 bit.
  local u1="${rh:0:8}-${rh:8:4}-${rh:12:4}-${rh:16:4}-${rh:20:12}" u2="${rh:32:8}-${rh:40:4}-${rh:44:4}-${rh:48:4}-${rh:52:12}"
  zstd -q -f -o "$pub/opennexus-os_$ver.usr-x86-64.$u1.raw.zst" "$OUT/opennexus-os.usr-x86-64.raw"
  zstd -q -f -o "$pub/opennexus-os_$ver.usr-x86-64-verity.$u2.raw.zst" "$OUT/opennexus-os.usr-x86-64-verity.raw"
  zstd -q -f -o "$pub/opennexus-os_$ver.usr-x86-64-verity-sig.$u1.raw.zst" "$OUT/opennexus-os.usr-x86-64-verity-sig.raw"
  install -m 0644 "$OUT/opennexus-os.efi" "$pub/opennexus-os_$ver.efi"
  ( cd "$pub" && rm -f SHA256SUMS SHA256SUMS.gpg && sha256sum -- opennexus-os_* >SHA256SUMS \
    && gpg --batch --yes --local-user "$OPENNEXUS_GPG_KEY" --detach-sign -o SHA256SUMS.gpg SHA256SUMS )
  echo "build.sh: $pub ready (upload to the channel path, then sign the update-feed entry, contracts/update-feed.md)"
}

case "${1:-}" in
  check) check ;;
  stage) stage ;;
  build) build ;;
  publish) shift; publish "${1:-}" ;;
  *) echo "usage: build.sh check|stage|build|publish CHANNEL" >&2; exit 2 ;;
esac
