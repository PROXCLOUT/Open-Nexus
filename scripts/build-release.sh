#!/usr/bin/env bash
# OpenNexus OS - komplettes, signiertes Release bauen (Host-Bundle + Panel + Installer) -> dist/
#
#   OPENNEXUS_RELEASE_SIGNING_KEY=<ssh-privater-schluessel>  NEXUS_STORE_SIGNING_KEY=<ed25519.pem> \
#     bash scripts/build-release.sh [--version X.Y.Z] [--out dist] [--skip-ui-build] [--no-smoke] [--skip-panel] [--skip-edge] [--arch amd64,arm64]
#
# CI trennt Bauen und Signieren (release.yml): Das Bauen laeuft ohne jedes Geheimnis, nur das Signieren sieht die Schluessel.
#   bash scripts/build-release.sh --unsigned [--panel-only] [...]   nur bauen: ohne Schluessel; dist/ enthaelt KEINE Signatur, keinen
#                                                       oeffentlichen Schluessel und kein SHA256SUMS (nicht installierbar).
#                                                       --panel-only: kein Host-Bundle (CI: das baut der Signier-Job selbst neu)
#   OPENNEXUS_RELEASE_SIGNING_KEY=... NEXUS_STORE_SIGNING_KEY=... OPENNEXUS_UPDATE_FEED_PUBKEY_FILE=<pem> \
#     bash scripts/build-release.sh --sign-only --version X.Y.Z [--from <artefakt-dir>] --out dist
#   Signiert ein mit --unsigned gebautes Panel. Vom Artefakt wird NUR der Panel-Tarball uebernommen (Dateinamen exakt auf eine
#   Erlaubnisliste geprueft, VERSION muss --version entsprechen); Host-Bundle (nur Go: nexusd, CLI, scripts/), install.sh, VERSION,
#   Panel-.entry.json (gegen deploy/pins.json festgenagelt) entstehen aus diesem Checkout neu. --version kommt in CI aus dem Tag.
#   Der Feed-Schluessel (privat) wird hier nie gebraucht: nur sein oeffentlicher Teil (OPENNEXUS_UPDATE_FEED_PUBKEY_FILE).
#
# Erzeugt in dist/ (genau das haengt man an ein GitHub-Release oder legt es auf einen Webserver):
#   install.sh, install.sh.sha256              der Bootstrap (scripts/install.sh) mit eingebettetem oeffentlichem Schluessel
#   opennexus-host-<version>-linux-<arch>.tar.gz   scripts/, nexusd, nexus-relay, nexus (CLI)  (je Architektur)
#   opennexus-panel-<version>.tar.gz/.entry.json/.entry.json.sig   Control Plane + UI (scripts/build-panel-release.sh, Ed25519)
#   opennexus-edge-caddy-<version>-linux-amd64 (+ .entry.json/.entry.json.sig)   signierter Edge-Caddy fuer p-edge (components/edge-caddy,
#                                              Caddy 2.11.x + Coraza + Cloudflare-DNS; Pflicht fuer die Installation, HP-01; nur amd64).
#                                              Bauen braucht Go laut components/edge-caddy/pins.json und mehrere GB RAM; --skip-edge nur zum Testen
#   store-pubkey.pem                           oeffentlicher Schluessel zum .entry.json.sig
#   update-feed-pubkey.pem                     oeffentlicher Feed-Schluessel (optional: OPENNEXUS_UPDATE_FEED_PUBKEY_FILE oder ..._SIGNING_KEY)
#   VERSION
#   SHA256SUMS, SHA256SUMS.sig                 Pruefsummen ueber ALLES oben, Signatur mit ssh-keygen -Y sign (Namespace opennexus-release)
#   SHA256SUMS.mldsa.sig                       zweite Signatur ML-DSA-65 (openssl pkeyutl -rawin), sobald install.sh RELEASE_PQ_PUBKEY hat (HP-08)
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
SKIP_HOST=0
SKIP_EDGE=0
FROM_DIR=""
MODE=all   # all | build (--unsigned) | sign (--sign-only)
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
    --panel-only) SKIP_HOST=1 ;;
    --skip-edge) SKIP_EDGE=1 ;;
    --from) FROM_DIR="${2:?--from braucht ein Verzeichnis}"; shift ;;
    --unsigned) MODE=build ;;
    --sign-only) MODE=sign ;;
    --skip-ui-build) PANEL_ARGS+=(--skip-ui-build) ;;
    --no-smoke) PANEL_ARGS+=(--no-smoke) ;;
    -h|--help) sed -n '2,32p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) die "unbekannte Option: $1" ;;
  esac
  shift
done

for t in tar gzip sha256sum jq; do need "$t"; done
[ "$SKIP_HOST" = 1 ] && [ "$MODE" != sign ] || need go
[ "$MODE" = build ] || need ssh-keygen
[ "$MODE" = build ] || { [ -n "${OPENNEXUS_RELEASE_SIGNING_KEY:-}" ] && [ -f "$OPENNEXUS_RELEASE_SIGNING_KEY" ] || die "OPENNEXUS_RELEASE_SIGNING_KEY (Datei mit dem privaten OpenSSH-Schluessel) fehlt: docs/betrieb/release-signieren.md"; }
if { [ "$SKIP_PANEL" = 0 ] || [ "$SKIP_EDGE" = 0 ]; } && [ "$MODE" != build ]; then
  [ -n "${NEXUS_STORE_SIGNING_KEY:-}" ] && [ -f "$NEXUS_STORE_SIGNING_KEY" ] || die "NEXUS_STORE_SIGNING_KEY (Ed25519-PEM) fehlt (oder --skip-panel --skip-edge)"
  need openssl
fi

# Version: --version, sonst Datei VERSION, sonst Git-Tag
VERSION="$VERSION_ARG"
[ "$MODE" != sign ] || [ -n "$VERSION" ] || die "--sign-only: --version X.Y.Z noetig (die Version kommt aus dem Tag, nie aus dem Artefakt)"
[ -n "$VERSION" ] || { [ -f "$ROOT/VERSION" ] && VERSION="$(tr -d '[:space:]' <"$ROOT/VERSION")"; } || true
[ -n "$VERSION" ] || VERSION="$(git -C "$ROOT" describe --tags --exact-match 2>/dev/null | sed 's/^v//')" || true
[ -n "$VERSION" ] || die "keine Version: --version X.Y.Z angeben"
VERSION="${VERSION#v}"
[[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-[0-9A-Za-z.]+)?(\+[0-9A-Za-z.]+)?$ ]] || die "ungueltige Version: $VERSION"
[ "$MODE" != sign ] || [[ "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || die "--sign-only: nur Versionen der Form n.n.n werden signiert (nicht $VERSION)"

# Der eingebettete Schluessel in install.sh muss der oeffentliche Teil des Signierschluessels sein
INSTALL_SRC="$ROOT/scripts/install.sh"
if [ "$MODE" != build ]; then
PUB="$(ssh-keygen -y -f "$OPENNEXUS_RELEASE_SIGNING_KEY" | awk '{print $1" "$2}')"
EMBEDDED="$(sed -n 's/^RELEASE_PUBKEY="\(ssh-ed25519 [^"]*\)".*/\1/p' "$INSTALL_SRC" | head -1)"
[ -n "$EMBEDDED" ] || die "scripts/install.sh enthaelt noch keinen RELEASE_PUBKEY (Platzhalter): docs/betrieb/release-signieren.md, Schritt 2"
[ "$EMBEDDED" = "$PUB" ] || die "der in scripts/install.sh eingebettete Schluessel passt NICHT zum Signierschluessel (Installer wuerde jedes Release ablehnen)"
case "$(ssh-keygen -y -f "$OPENNEXUS_RELEASE_SIGNING_KEY" 2>/dev/null)" in ssh-ed25519\ *) ;; *) die "der Signierschluessel muss Ed25519 sein" ;; esac
# HP-08: zweite Signatur ML-DSA-65. Enthaelt install.sh RELEASE_PQ_PUBKEY, ist OPENNEXUS_RELEASE_PQ_SIGNING_KEY Pflicht und muss dazu passen
# (sonst lehnte jeder Installer das Release ab); ohne eingebetteten Schluessel wird keine zweite Signatur erzeugt (der Installer verlangte sie nicht).
# shellcheck source=lib/pqsig.sh
. "$ROOT/scripts/lib/pqsig.sh"
EMBEDDED_PQ="$(sed -n 's/^RELEASE_PQ_PUBKEY="\([^"]*\)".*/\1/p' "$INSTALL_SRC" | head -1)"
if [ -n "$EMBEDDED_PQ" ]; then
  [ -n "${OPENNEXUS_RELEASE_PQ_SIGNING_KEY:-}" ] && [ -f "$OPENNEXUS_RELEASE_PQ_SIGNING_KEY" ] || die "scripts/install.sh enthaelt RELEASE_PQ_PUBKEY: OPENNEXUS_RELEASE_PQ_SIGNING_KEY (ML-DSA-65-PEM) fehlt"
  PQ_PUB="$(pq_pub "$OPENNEXUS_RELEASE_PQ_SIGNING_KEY" 2>/dev/null | grep -v -- ----- | tr -d '\n')"
  [ "$PQ_PUB" = "$EMBEDDED_PQ" ] || die "RELEASE_PQ_PUBKEY in scripts/install.sh passt NICHT zu OPENNEXUS_RELEASE_PQ_SIGNING_KEY"
elif [ -n "${OPENNEXUS_RELEASE_PQ_SIGNING_KEY:-}" ]; then
  die "OPENNEXUS_RELEASE_PQ_SIGNING_KEY gesetzt, aber scripts/install.sh hat keinen RELEASE_PQ_PUBKEY: erst den oeffentlichen Teil einbetten (docs/betrieb/release-signieren.md)"
else
  echo "==> WARNUNG: Release nur mit Ed25519 signiert (scripts/install.sh ohne RELEASE_PQ_PUBKEY, HP-08/E-7: vor dem ersten oeffentlichen Release setzen)"
fi
fi

echo "==> OpenNexus OS $VERSION nach $OUT ($MODE)"
if [ "$MODE" != sign ]; then rm -rf "$OUT"; mkdir -p "$OUT"; fi
TS="$(git -C "$ROOT" log -1 --format=%ct 2>/dev/null || echo "${SOURCE_DATE_EPOCH:-0}")"

if [ "$MODE" = sign ]; then
  # Vom Artefakt der Build-Phase (nicht vertrauenswuerdig: dort liefen npm/composer) wird nur der Panel-Tarball genommen.
  # Zuerst: exakte Erlaubnisliste der Dateinamen (nichts Zusaetzliches, keine Punktdateien, keine Unterverzeichnisse, nur regulaere Dateien).
  SRC="${FROM_DIR:-$OUT}"
  [ -d "$SRC" ] || die "--sign-only: $SRC fehlt (dist/ aus --unsigned?)"
  allow=" install.sh install.sh.sha256 VERSION opennexus-host-$VERSION-linux-amd64.tar.gz opennexus-host-$VERSION-linux-arm64.tar.gz"
  [ "$SKIP_PANEL" = 1 ] || allow="$allow opennexus-panel-$VERSION.tar.gz opennexus-panel-$VERSION.entry.json"
  [ "$SKIP_EDGE" = 1 ] || allow="$allow opennexus-edge-caddy-$VERSION-linux-amd64"
  while IFS= read -r -d '' ent; do
    typ="${ent%% *}"; name="${ent#* }"
    [ "$typ" = f ] || die "--sign-only: '$name' im Artefakt ist keine regulaere Datei (Typ $typ)"
    case "$allow " in *" $name "*) ;; *) die "--sign-only: unerwartete Datei im Artefakt: '$name' (Erlaubnisliste:$allow)" ;; esac
  done < <(find "$SRC" -mindepth 1 -printf '%y %P\0')
  [ -f "$SRC/VERSION" ] || die "--sign-only: $SRC/VERSION fehlt"
  [ "$(tr -d '[:space:]' <"$SRC/VERSION")" = "$VERSION" ] || die "--sign-only: VERSION im Artefakt ($(tr -d '[:space:]' <"$SRC/VERSION")) entspricht nicht dem Tag ($VERSION)"
  PANEL_STASH=""
  if [ "$SKIP_PANEL" = 0 ]; then
    [ -f "$SRC/opennexus-panel-$VERSION.tar.gz" ] || die "--sign-only: opennexus-panel-$VERSION.tar.gz fehlt im Artefakt"
    PANEL_STASH="$(mktemp -d)"; cp "$SRC/opennexus-panel-$VERSION.tar.gz" "$PANEL_STASH/"
  fi
  EDGE_NAME="opennexus-edge-caddy-$VERSION-linux-amd64"
  if [ "$SKIP_EDGE" = 0 ]; then
    [ -f "$SRC/$EDGE_NAME" ] || die "--sign-only: $EDGE_NAME fehlt im Artefakt (Edge-Caddy ist Pflicht; --skip-edge nur zum Testen)"
    [ -z "$PANEL_STASH" ] && PANEL_STASH="$(mktemp -d)"
    cp "$SRC/$EDGE_NAME" "$PANEL_STASH/"
  fi
  rm -rf "$OUT"; mkdir -p "$OUT"
  if [ -n "$PANEL_STASH" ]; then
    [ "$SKIP_PANEL" = 1 ] || mv "$PANEL_STASH/opennexus-panel-$VERSION.tar.gz" "$OUT/"
    [ "$SKIP_EDGE" = 1 ] || mv "$PANEL_STASH/$EDGE_NAME" "$OUT/"
    rmdir "$PANEL_STASH"
  fi
fi

# 1. Host-Bundle je Architektur (Skripte + Go-Binaries). Der Aufbau spiegelt das Repository: host-setup.sh findet
#    components/nexusd/bin/nexusd relativ zu scripts/.
echo "==> Go-Binaries (nexusd, nexus-relay, nexus)"
IFS=, read -r -a arch_list <<<"$ARCHES"
[ "$SKIP_HOST" = 0 ] || [ "$MODE" = sign ] || arch_list=()
if [ "${#arch_list[@]}" -gt 0 ]; then
  # go.mod verlangt Go 1.27 (ADR-0029); ein aelteres Werkzeug darf nexusd nicht bauen (kein stilles Nachladen)
  gv="$(GOTOOLCHAIN=local go env GOVERSION 2>/dev/null | sed 's/^go//')"
  gmin="${gv#*.}"; gmin="${gmin%%.*}"
  { [ "${gv%%.*}" = 1 ] && [ "${gmin:-0}" -ge 27 ] 2>/dev/null; } || die "nexusd braucht Go 1.27 oder neuer (gefunden: ${gv:-keins})"
fi
for arch in "${arch_list[@]}"; do
  case "$arch" in amd64|arm64) ;; *) die "--arch: amd64 oder arm64" ;; esac
  stage="$(mktemp -d)"; top="opennexus-host-$VERSION-linux-$arch"
  mkdir -p "$stage/$top/scripts" "$stage/$top/components/nexusd/bin" "$stage/$top/components/cli/bin" "$stage/$top/docs"
  ( cd "$ROOT/components/nexusd" && GOOS=linux GOARCH="$arch" CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.version=$VERSION" -o "$stage/$top/components/nexusd/bin/nexusd" ./cmd/nexusd \
    && GOOS=linux GOARCH="$arch" CGO_ENABLED=0 go build -trimpath -ldflags "-s -w -X main.version=$VERSION" -o "$stage/$top/components/nexusd/bin/nexus-relay" ./cmd/nexus-relay )
  ( cd "$ROOT/components/cli" && GOOS=linux GOARCH="$arch" CGO_ENABLED=0 go build -trimpath -ldflags "-s -w" -o "$stage/$top/components/cli/bin/nexus" ./cmd/nexus )
  cp -a "$ROOT/scripts/." "$stage/$top/scripts/"
  # host-setup.sh reads the kernel module blocklist from the same path as in the repo (one source for nexusd and the host)
  mkdir -p "$stage/$top/components/nexusd/internal/modblock"
  cp "$ROOT/components/nexusd/internal/modblock/blocklist.txt" "$stage/$top/components/nexusd/internal/modblock/"
  # host-setup.sh verifies the signed edge Caddy with components/edge-caddy/build.sh verify (sources scripts/lib/pqsig.sh)
  mkdir -p "$stage/$top/components/edge-caddy"
  cp "$ROOT/components/edge-caddy/build.sh" "$ROOT/components/edge-caddy/pins.json" "$stage/$top/components/edge-caddy/"
  rm -rf "$stage/$top/scripts/dev-autostart"   # nur fuer die Test-VM, gehoert nicht in ein Release
  # every repo file the host scripts read at run time must be in the bundle (v0.1.23 shipped without the module blocklist)
  for f in components/nexusd/internal/modblock/blocklist.txt components/edge-caddy/build.sh components/edge-caddy/pins.json scripts/lib/pqsig.sh components/nexusd/bin/nexusd components/nexusd/bin/nexus-relay \
    scripts/lib/install-record.sh scripts/lib/nexusd-call.sh scripts/lib/sshpw.sh scripts/lib/sshkex.sh scripts/opennexus.sh scripts/opennexus-status.sh \
    scripts/opennexus.bash-completion scripts/host-setup.sh; do
    [ -f "$stage/$top/$f" ] || die "Host-Bundle unvollstaendig: $f fehlt"
  done
  cp "$ROOT/LICENSE.md" "$stage/$top/" 2>/dev/null || true
  cp -a "$ROOT/docs/betrieb" "$stage/$top/docs/betrieb"
  echo "$VERSION" >"$stage/$top/VERSION"
  tar -C "$stage" --sort=name --mtime="@$TS" --owner=0 --group=0 --numeric-owner --mode=u+rwX,go+rX,go-w --format=gnu -cf - "$top" | gzip -n -9 >"$OUT/$top.tar.gz"
  rm -rf "$stage"
  echo "    $top.tar.gz"
done

# store_keyset <out>: oeffentlicher Store-Schluesselsatz = Ed25519 und, mit NEXUS_STORE_PQ_SIGNING_KEY (HP-08), ML-DSA-65. Mit dem
# zweiten Block verlangen nexusd (Edge-Eintrag), build-panel-release.sh verify und edge-caddy/build.sh verify beide Signaturen.
store_keyset() {
  openssl pkey -in "$NEXUS_STORE_SIGNING_KEY" -pubout -out "$1"
  if [ -n "${NEXUS_STORE_PQ_SIGNING_KEY:-}" ]; then pq_pub "$NEXUS_STORE_PQ_SIGNING_KEY" >>"$1" || die "NEXUS_STORE_PQ_SIGNING_KEY unlesbar"
  else echo "==> WARNUNG: Store-Eintraege nur mit Ed25519 signiert (NEXUS_STORE_PQ_SIGNING_KEY fehlt, HP-08)"; fi
}
# shellcheck source=lib/pqsig.sh
. "$ROOT/scripts/lib/pqsig.sh"

# 2. Panel (signiert mit dem Store-Schluessel)
if [ "$SKIP_PANEL" = 0 ]; then
  if [ "$MODE" != sign ]; then
    echo "==> Control Plane + UI (scripts/build-panel-release.sh)"
    bash "$ROOT/scripts/build-panel-release.sh" build "$OUT" --version "$VERSION" "${PANEL_ARGS[@]}"
  fi
  [ "$MODE" != build ] || echo "==> Panel nicht signiert (--unsigned)"
fi
if [ "$SKIP_PANEL" = 0 ] && [ "$MODE" != build ]; then
  echo "==> Panel-Eintrag neu erzeugen (nie den des Artefakts signieren) und gegen pins.json pruefen"
  PINS_FILE="$ROOT/components/control-plane/deploy/pins.json"
  rm -f "$OUT/opennexus-panel-$VERSION.entry.json"
  bash "$ROOT/scripts/build-panel-release.sh" entry "$OUT/opennexus-panel-$VERSION.tar.gz"
  ENTRY="$OUT/opennexus-panel-$VERSION.entry.json"
  pinned() { # <Eintrag-Feld> <erwarteter Wert>
    [ "$(jq -er ".$1" "$ENTRY")" = "$2" ] || die "Panel-Eintrag: Feld $1 ist '$(jq -r ".$1" "$ENTRY")', erwartet '$2'"
  }
  pinned kind platform-release
  pinned name "$(jq -er .artifact.name "$PINS_FILE")"
  pinned role "$(jq -er .artifact.role "$PINS_FILE")"
  pinned installPath "$(jq -er .artifact.installPath "$PINS_FILE")"
  pinned version "$VERSION"
  pinned directory "opennexus-panel-$VERSION"
  pinned sha256 "$(sha256sum "$OUT/opennexus-panel-$VERSION.tar.gz" | cut -d' ' -f1)"
  [ -z "${OPENNEXUS_EXPECT_COMMIT:-}" ] || pinned commit "$OPENNEXUS_EXPECT_COMMIT"
  echo "==> Panel signieren"
  bash "$ROOT/scripts/build-panel-release.sh" sign "$OUT/opennexus-panel-$VERSION.tar.gz"
  store_keyset "$OUT/store-pubkey.pem"
  NEXUS_STORE_PUBKEY="$OUT/store-pubkey.pem" bash "$ROOT/scripts/build-panel-release.sh" verify "$OUT/opennexus-panel-$VERSION.tar.gz"
elif [ "$SKIP_PANEL" = 1 ]; then
  echo "==> Panel uebersprungen (--skip-panel): das Release ist NICHT installierbar, nur zum Testen"
fi

# 2a. Edge-Caddy (HP-01): Pflicht-Bestandteil des Releases, nur linux/amd64 (components/edge-caddy/pins.json).
# Bauen (Build-Phase, ohne Geheimnis): reproduzierbar mit festgenagelter Go-Version; nur das Binary kommt ins dist/.
# Signieren (Sign-Phase/Handbau): der Eintrag entsteht NEU aus pins.json + Hash des Binaries (nie ein Eintrag aus dem Artefakt), wird
# mit dem Store-Schluessel signiert und mit dessen oeffentlichem Teil samt Hash des Binaries gegengeprueft (build.sh verify).
EDGE_NAME="opennexus-edge-caddy-$VERSION-linux-amd64"
EDGE_SH="$ROOT/components/edge-caddy/build.sh"
if [ "$SKIP_EDGE" = 1 ]; then
  echo "==> Edge-Caddy uebersprungen (--skip-edge): das Release ist NICHT installierbar, nur zum Testen"
else
  if [ "$MODE" != sign ]; then
    echo "==> Edge-Caddy bauen (components/edge-caddy/build.sh; mehrere GB RAM, Go laut pins.json)"
    edge_stage="$(mktemp -d)"
    bash "$EDGE_SH" build "$edge_stage" || die "Edge-Caddy-Bau fehlgeschlagen (Go-Version laut components/edge-caddy/pins.json, Netz fuer die gepinnten Module; --skip-edge nur zum Testen)"
    cp "$edge_stage/caddy" "$OUT/$EDGE_NAME"; rm -rf "$edge_stage"
  fi
  if [ "$MODE" != build ]; then
    echo "==> Edge-Caddy-Eintrag neu erzeugen, gegen pins.json pruefen und signieren"
    bash "$EDGE_SH" check
    edge_stage="$(mktemp -d)"; cp "$OUT/$EDGE_NAME" "$edge_stage/caddy"
    bash "$EDGE_SH" entry "$edge_stage" >/dev/null
    EP="$ROOT/components/edge-caddy/pins.json"
    for kv in "name:.artifact.name" "role:.artifact.role" "installPath:.artifact.installPath" "goos:.artifact.goos" "goarch:.artifact.goarch" "caddy:.modules.caddy.version"; do
      [ "$(jq -er ".${kv%%:*}" "$edge_stage/caddy.entry.json")" = "$(jq -er "${kv#*:}" "$EP")" ] || die "Edge-Caddy-Eintrag: Feld ${kv%%:*} passt nicht zu pins.json"
    done
    [ "$(jq -er .sha256 "$edge_stage/caddy.entry.json")" = "$(sha256sum "$OUT/$EDGE_NAME" | cut -d' ' -f1)" ] || die "Edge-Caddy-Eintrag: Hash des Binaries stimmt nicht"
    NEXUS_STORE_SIGNING_KEY="$NEXUS_STORE_SIGNING_KEY" bash "$EDGE_SH" sign "$edge_stage" >/dev/null
    store_keyset "$OUT/store-pubkey.pem"
    NEXUS_STORE_PUBKEY="$OUT/store-pubkey.pem" bash "$EDGE_SH" verify "$edge_stage"
    cp "$edge_stage/caddy.entry.json" "$OUT/$EDGE_NAME.entry.json"; cp "$edge_stage/caddy.entry.json.sig" "$OUT/$EDGE_NAME.entry.json.sig"
    [ ! -f "$edge_stage/caddy.entry.json.mldsa.sig" ] || cp "$edge_stage/caddy.entry.json.mldsa.sig" "$OUT/$EDGE_NAME.entry.json.mldsa.sig"
    rm -rf "$edge_stage"
  fi
fi

# 2b. Oeffentlicher Feed-Schluessel (signiert stable.json/vulnerabilities.json, scripts/build-update-feeds.mjs): als Release-Datei,
# damit die Pruefsummen-Signatur ihn deckt und der Installer ihn darueber verifiziert. Optional bei Handbuilds, Pflicht in CI.
# Release-Jobs in CI kennen nur den OEFFENTLICHEN Teil (OPENNEXUS_UPDATE_FEED_PUBKEY_FILE); der private Schluessel liegt nur in feeds.yml.
if [ "$MODE" != build ]; then
  if [ -n "${OPENNEXUS_UPDATE_FEED_PUBKEY_FILE:-}" ]; then
    [ -s "$OPENNEXUS_UPDATE_FEED_PUBKEY_FILE" ] || die "OPENNEXUS_UPDATE_FEED_PUBKEY_FILE ist leer oder fehlt"
    grep -q 'PRIVATE KEY' "$OPENNEXUS_UPDATE_FEED_PUBKEY_FILE" && die "OPENNEXUS_UPDATE_FEED_PUBKEY_FILE enthaelt einen PRIVATEN Schluessel: nur der oeffentliche Teil gehoert hierher"
    # HP-08: Schluesselsatz Ed25519 [+ ML-DSA-65]: genau ein Ed25519-Block, hoechstens ein ML-DSA-65-Block, sonst nichts
    fk="$(mktemp -d)"; frc=0
    pq_split_keyset "$OPENNEXUS_UPDATE_FEED_PUBKEY_FILE" "$fk/ed.pem" "$fk/pq.pem" || frc=$?
    [ "$frc" = 0 ] || [ "$frc" = 2 ] || die "oeffentlicher Feed-Schluessel: genau ein Ed25519-Schluessel und hoechstens ein ML-DSA-65-Schluessel erwartet"
    openssl pkey -pubin -in "$fk/ed.pem" -pubout -out "$OUT/update-feed-pubkey.pem" 2>/dev/null || die "oeffentlicher Feed-Schluessel unlesbar: $OPENNEXUS_UPDATE_FEED_PUBKEY_FILE"
    openssl pkey -pubin -in "$OUT/update-feed-pubkey.pem" -text -noout 2>/dev/null | grep -qi 'ED25519' || die "der Feed-Schluessel muss Ed25519 sein"
    [ "$frc" != 0 ] || cat "$fk/pq.pem" >>"$OUT/update-feed-pubkey.pem"
    rm -rf "$fk"
  elif [ -n "${OPENNEXUS_UPDATE_FEED_SIGNING_KEY:-}" ]; then
    openssl pkey -in "$OPENNEXUS_UPDATE_FEED_SIGNING_KEY" -pubout -out "$OUT/update-feed-pubkey.pem" || die "Feed-Schluessel unlesbar: $OPENNEXUS_UPDATE_FEED_SIGNING_KEY"
  else
    echo "==> weder OPENNEXUS_UPDATE_FEED_PUBKEY_FILE noch OPENNEXUS_UPDATE_FEED_SIGNING_KEY gesetzt: kein update-feed-pubkey.pem im Release (Installationen bekommen keinen Update-Feed)"
  fi
fi

# 3. Installer + Pruefsumme
# immer aus diesem Checkout (auch beim Signieren: nie ein install.sh oder VERSION aus dem Artefakt)
cp "$INSTALL_SRC" "$OUT/install.sh"
echo "$VERSION" >"$OUT/VERSION"
( cd "$OUT" && sha256sum install.sh >install.sh.sha256 )
if [ "$MODE" = build ]; then
  echo "==> --unsigned fertig: $(find "$OUT" -maxdepth 1 -type f | wc -l) Dateien in $OUT (ohne Signatur, ohne SHA256SUMS; mit --sign-only signieren)"
  exit 0
fi

# 4. SHA256SUMS ueber alles (ausser den Summen selbst) und Signatur
( cd "$OUT" && find . -maxdepth 1 -type f ! -name SHA256SUMS ! -name 'SHA256SUMS.sig' ! -name 'SHA256SUMS.mldsa.sig' -printf '%f\n' | LC_ALL=C sort | xargs sha256sum >SHA256SUMS )
ssh-keygen -Y sign -q -f "$OPENNEXUS_RELEASE_SIGNING_KEY" -n "$NS" "$OUT/SHA256SUMS"
if [ -n "${EMBEDDED_PQ:-}" ]; then
  pq_sign "$OPENNEXUS_RELEASE_PQ_SIGNING_KEY" "$OUT/SHA256SUMS" "$OUT/SHA256SUMS.mldsa.sig" || die "ML-DSA-65-Signatur fehlgeschlagen"
  pqpem="$(mktemp)"; { echo '-----BEGIN PUBLIC KEY-----'; fold -w 64 <<<"$EMBEDDED_PQ"; echo '-----END PUBLIC KEY-----'; } >"$pqpem"
  pq_verify "$pqpem" "$OUT/SHA256SUMS" "$OUT/SHA256SUMS.mldsa.sig" || die "Selbstpruefung der ML-DSA-65-Signatur fehlgeschlagen"
  rm -f "$pqpem"
fi

# 5. Selbstpruefung wie beim Installer
allowed="$(mktemp)"; trap 'rm -f "$allowed"' EXIT
printf 'release@opennexus namespaces="%s" %s\n' "$NS" "$PUB" >"$allowed"
ssh-keygen -Y verify -f "$allowed" -I release@opennexus -n "$NS" -s "$OUT/SHA256SUMS.sig" <"$OUT/SHA256SUMS" >/dev/null || die "Selbstpruefung der Signatur fehlgeschlagen"
( cd "$OUT" && sha256sum -c --quiet SHA256SUMS ) || die "Selbstpruefung der Pruefsummen fehlgeschlagen"
echo "==> fertig: $(find "$OUT" -maxdepth 1 -type f | wc -l) Dateien in $OUT, Signatur und Pruefsummen geprueft"
ls -l "$OUT"
