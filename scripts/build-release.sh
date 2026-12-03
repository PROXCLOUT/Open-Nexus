#!/usr/bin/env bash
# OpenNexus OS - komplettes, signiertes Release bauen (Host-Bundle + Panel + Installer) -> dist/
#
#   OPENNEXUS_RELEASE_SIGNING_KEY=<ssh-privater-schluessel>  NEXUS_STORE_SIGNING_KEY=<ed25519.pem> \
#     bash scripts/build-release.sh [--version X.Y.Z] [--out dist] [--skip-ui-build] [--no-smoke] [--skip-panel] [--arch amd64,arm64]
#
# Erzeugt in dist/ (genau das haengt man an ein GitHub-Release oder legt es auf einen Webserver):
#   install.sh, install.sh.sha256              der Bootstrap (scripts/install.sh) mit eingebettetem oeffentlichem Schluessel
#   opennexus-host-<version>-linux-<arch>.tar.gz   scripts/, nexusd, nexus-relay, nexus (CLI)  (je Architektur)
#   opennexus-panel-<version>.tar.gz/.entry.json/.entry.json.sig   Control Plane + UI (scripts/build-panel-release.sh, Ed25519)
#   store-pubkey.pem                           oeffentlicher Schluessel zum .entry.json.sig
#   update-feed-pubkey.pem                     oeffentlicher Feed-Schluessel (optional: nur mit OPENNEXUS_UPDATE_FEED_SIGNING_KEY)
#   VERSION
#   SHA256SUMS, SHA256SUMS.sig                 Pruefsummen ueber ALLES oben, Signatur mit ssh-keygen -Y sign (Namespace opennexus-release)
#
# Zwei Schluessel, beide NUR als Datei/Secret, nie im Repository:
#   OPENNEXUS_RELEASE_SIGNING_KEY  OpenSSH-Ed25519-Schluessel (ssh-keygen -t ed25519). Sein oeffentlicher Teil steht in scripts/install.sh
#                                  (RELEASE_PUBKEY); dieses Skript bricht ab, wenn beides nicht zusammenpasst.
#   NEXUS_STORE_SIGNING_KEY        Ed25519-PEM wie bei scripts/build-panel-release.sh (nur fuer das Panel; nicht mit --skip-panel)
# Anleitung: docs/betrieb/release-signieren.md
# Das Panel zu bauen braucht PHP 8.4 + composer + Node 20 und einige GB RAM: auf einer Build-Maschine oder in CI (release.yml).
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
OUT="$ROOT/dist"
VERSION_ARG=""
SKIP_PANEL=0
PANEL_ARGS=()
ARCHES="amd64,arm64"
NS=opennexus-release

die()  { echo "build-release: $*" >&2; exit 1; }
need() { command -v "$1" >/dev/null 2>&1 || die "'$1' fehlt"; }

while [ $# -gt 0 ]; do
  case "$1" in
    --version) VERSION_ARG="${2:?--version braucht einen Wert}"; shift ;;
    --out) OUT="${2:?--out braucht ein Verzeichnis}"; shift ;;
    --arch) ARCHES="${2:?--arch braucht amd64 und/oder arm64}"; shift ;;
    --skip-panel) SKIP_PANEL=1 ;;
    --skip-ui-build) PANEL_ARGS+=(--skip-ui-build) ;;
    --no-smoke) PANEL_ARGS+=(--no-smoke) ;;
    -h|--help) sed -n '2,24p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) die "unbekannte Option: $1" ;;
  esac
  shift
done

for t in go tar gzip sha256sum ssh-keygen jq; do need "$t"; done
[ -n "${OPENNEXUS_RELEASE_SIGNING_KEY:-}" ] && [ -f "$OPENNEXUS_RELEASE_SIGNING_KEY" ] || die "OPENNEXUS_RELEASE_SIGNING_KEY (Datei mit dem privaten OpenSSH-Schluessel) fehlt: docs/betrieb/release-signieren.md"
if [ "$SKIP_PANEL" = 0 ]; then
  [ -n "${NEXUS_STORE_SIGNING_KEY:-}" ] && [ -f "$NEXUS_STORE_SIGNING_KEY" ] || die "NEXUS_STORE_SIGNING_KEY (Ed25519-PEM) fehlt (oder --skip-panel)"
  need openssl
fi

# Version: --version, sonst Datei VERSION, sonst Git-Tag
VERSION="$VERSION_ARG"
[ -n "$VERSION" ] || { [ -f "$ROOT/VERSION" ] && VERSION="$(tr -d '[:space:]' <"$ROOT/VERSION")"; } || true
[ -n "$VERSION" ] || VERSION="$(git -C "$ROOT" describe --tags --exact-match 2>/dev/null | sed 's/^v//')" || true
[ -n "$VERSION" ] || die "keine Version: --version X.Y.Z angeben"
VERSION="${VERSION#v}"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?(\+[0-9A-Za-z.]+)?$ ]] || die "ungueltige Version: $VERSION"

# Der eingebettete Schluessel in install.sh muss der oeffentliche Teil des Signierschluessels sein
INSTALL_SRC="$ROOT/scripts/install.sh"
PUB="$(ssh-keygen -y -f "$OPENNEXUS_RELEASE_SIGNING_KEY" | awk '{print $1" "$2}')"
EMBEDDED="$(sed -n 's/^RELEASE_PUBKEY="\(ssh-ed25519 [^"]*\)".*/\1/p' "$INSTALL_SRC" | head -1)"
[ -n "$EMBEDDED" ] || die "scripts/install.sh enthaelt noch keinen RELEASE_PUBKEY (Platzhalter): docs/betrieb/release-signieren.md, Schritt 2"
[ "$EMBEDDED" = "$PUB" ] || die "der in scripts/install.sh eingebettete Schluessel passt NICHT zum Signierschluessel (Installer wuerde jedes Release ablehnen)"
case "$(ssh-keygen -y -f "$OPENNEXUS_RELEASE_SIGNING_KEY" 2>/dev/null)" in ssh-ed25519\ *) ;; *) die "der Signierschluessel muss Ed25519 sein" ;; esac

echo "==> OpenNexus OS $VERSION nach $OUT"
rm -rf "$OUT"; mkdir -p "$OUT"
TS="$(git -C "$ROOT" log -1 --format=%ct 2>/dev/null || echo "${SOURCE_DATE_EPOCH:-0}")"

# 1. Host-Bundle je Architektur (Skripte + Go-Binaries). Der Aufbau spiegelt das Repository: host-setup.sh findet
#    components/nexusd/bin/nexusd relativ zu scripts/.
echo "==> Go-Binaries (nexusd, nexus-relay, nexus)"
IFS=, read -r -a arch_list <<<"$ARCHES"
for arch in "${arch_list[@]}"; do
  case "$arch" in amd64|arm64) ;; *) die "--arch: amd64 oder arm64" ;; esac
  stage="$(mktemp -d)"; top="opennexus-host-$VERSION-linux-$arch"
  mkdir -p "$stage/$top/scripts" "$stage/$top/components/nexusd/bin" "$stage/$top/components/cli/bin" "$stage/$top/docs"
  ( cd "$ROOT/components/nexusd" && GOOS=linux GOARCH="$arch" CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.version=$VERSION" -o "$stage/$top/components/nexusd/bin/nexusd" ./cmd/nexusd \
    && GOOS=linux GOARCH="$arch" CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.version=$VERSION" -o "$stage/$top/components/nexusd/bin/nexus-relay" ./cmd/nexus-relay )
  ( cd "$ROOT/components/cli" && GOOS=linux GOARCH="$arch" CGO_ENABLED=0 go build -trimpath -ldflags "-s -w" -o "$stage/$top/components/cli/bin/nexus" ./cmd/nexus )
  cp -a "$ROOT/scripts/." "$stage/$top/scripts/"
  rm -rf "$stage/$top/scripts/dev-autostart"   # nur fuer die Test-VM, gehoert nicht in ein Release
  cp "$ROOT/LICENSE.md" "$stage/$top/" 2>/dev/null || true
  cp -a "$ROOT/docs/betrieb" "$stage/$top/docs/betrieb"
  echo "$VERSION" >"$stage/$top/VERSION"
  tar -C "$stage" --sort=name --mtime="@$TS" --owner=0 --group=0 --numeric-owner --mode=u+rwX,go+rX,go-w --format=gnu -cf - "$top" | gzip -n -9 >"$OUT/$top.tar.gz"
  rm -rf "$stage"
  echo "    $top.tar.gz"
done

# 2. Panel (signiert mit dem Store-Schluessel)
if [ "$SKIP_PANEL" = 0 ]; then
  echo "==> Control Plane + UI (scripts/build-panel-release.sh)"
  bash "$ROOT/scripts/build-panel-release.sh" build "$OUT" --version "$VERSION" "${PANEL_ARGS[@]}"
  bash "$ROOT/scripts/build-panel-release.sh" sign "$OUT/opennexus-panel-$VERSION.tar.gz"
  openssl pkey -in "$NEXUS_STORE_SIGNING_KEY" -pubout -out "$OUT/store-pubkey.pem"
  NEXUS_STORE_PUBKEY="$OUT/store-pubkey.pem" bash "$ROOT/scripts/build-panel-release.sh" verify "$OUT/opennexus-panel-$VERSION.tar.gz"
else
  echo "==> Panel uebersprungen (--skip-panel): das Release ist NICHT installierbar, nur zum Testen"
fi

# 2b. Oeffentlicher Feed-Schluessel (signiert stable.json/vulnerabilities.json, scripts/build-update-feeds.mjs): als Release-Datei,
# damit die Pruefsummen-Signatur ihn deckt und der Installer ihn darueber verifiziert. Optional bei Handbuilds, Pflicht in CI.
if [ -n "${OPENNEXUS_UPDATE_FEED_SIGNING_KEY:-}" ]; then
  openssl pkey -in "$OPENNEXUS_UPDATE_FEED_SIGNING_KEY" -pubout -out "$OUT/update-feed-pubkey.pem" || die "Feed-Schluessel unlesbar: $OPENNEXUS_UPDATE_FEED_SIGNING_KEY"
else
  echo "==> OPENNEXUS_UPDATE_FEED_SIGNING_KEY nicht gesetzt: kein update-feed-pubkey.pem im Release (Installationen bekommen keinen Update-Feed)"
fi

# 3. Installer + Pruefsumme
cp "$INSTALL_SRC" "$OUT/install.sh"
echo "$VERSION" >"$OUT/VERSION"
( cd "$OUT" && sha256sum install.sh >install.sh.sha256 )

# 4. SHA256SUMS ueber alles (ausser den Summen selbst) und Signatur
( cd "$OUT" && find . -maxdepth 1 -type f ! -name SHA256SUMS ! -name 'SHA256SUMS.sig' -printf '%f\n' | LC_ALL=C sort | xargs sha256sum >SHA256SUMS )
ssh-keygen -Y sign -q -f "$OPENNEXUS_RELEASE_SIGNING_KEY" -n "$NS" "$OUT/SHA256SUMS"

# 5. Selbstpruefung wie beim Installer
allowed="$(mktemp)"; trap 'rm -f "$allowed"' EXIT
printf 'release@opennexus namespaces="%s" %s\n' "$NS" "$PUB" >"$allowed"
ssh-keygen -Y verify -f "$allowed" -I release@opennexus -n "$NS" -s "$OUT/SHA256SUMS.sig" <"$OUT/SHA256SUMS" >/dev/null || die "Selbstpruefung der Signatur fehlgeschlagen"
( cd "$OUT" && sha256sum -c --quiet SHA256SUMS ) || die "Selbstpruefung der Pruefsummen fehlgeschlagen"
echo "==> fertig: $(find "$OUT" -maxdepth 1 -type f | wc -l) Dateien in $OUT, Signatur und Pruefsummen geprueft"
ls -l "$OUT"
