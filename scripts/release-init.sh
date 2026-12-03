#!/usr/bin/env bash
# Richtet die Release-Signatur einmalig ein (docs/betrieb/release-signieren.md, Schritte 1-3) / one-time release signing setup.
#
#   bash scripts/release-init.sh <github-org>/<github-repo> [--keys <verzeichnis>]
#
# 1. Erzeugt Release-Schluessel (OpenSSH Ed25519), Store-Schluessel und Feed-Schluessel (Ed25519-PEM, update-feed-key.pem:
#    signiert stable.json und vulnerabilities.json) in <verzeichnis> (Standard ~/.opennexus-release-keys, 0700),
#    NUR wenn sie dort noch fehlen. Vorhandene Schluessel werden nie ersetzt.
# 2. Traegt GH_ORG, GH_REPO und den oeffentlichen Release-Schluessel in scripts/install.sh ein.
# 3. Setzt die GitHub-Secrets mit `gh secret set` und die oeffentliche Variable OPENNEXUS_UPDATE_FEED_PUBKEY (oeffentlicher Teil des
#    Feed-Schluessels, `gh variable set`, idempotent) - falls gh angemeldet ist, sonst zeigt es, was zu tun ist.
#    Der Inhalt der privaten Schluessel wird nie ausgegeben. Der Release-Lauf bekommt den privaten Feed-Schluessel NICHT;
#    nur feeds.yml braucht ihn.
set -euo pipefail

die() { echo "Fehler: $*" >&2; exit 1; }
REPO="${1:-}"
REPO="${REPO%.git}"   # "org/repo.git" (aus der Clone-Adresse kopiert) -> "org/repo"
[[ "$REPO" =~ ^[A-Za-z0-9-]+/[A-Za-z0-9._-]+$ ]] || die "Aufruf: bash scripts/release-init.sh <github-org>/<github-repo> [--keys <verzeichnis>]"
shift
KEYS="$HOME/.opennexus-release-keys"
while [ $# -gt 0 ]; do
  case "$1" in
    --keys) KEYS="${2:?--keys <verzeichnis>}"; shift ;;
    *) die "unbekannte Option: $1" ;;
  esac
  shift
done

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
INSTALL="$ROOT/scripts/install.sh"
[ -f "$INSTALL" ] || die "$INSTALL fehlt"
case "$(cd "$KEYS" 2>/dev/null && pwd || echo "$KEYS")/" in "$ROOT"/*) die "Die Schluessel gehoeren NICHT ins Repository: anderes --keys waehlen" ;; esac
command -v ssh-keygen >/dev/null || die "ssh-keygen fehlt (apt install openssh-client)"
command -v openssl >/dev/null || die "openssl fehlt"

umask 077
mkdir -p "$KEYS"; chmod 700 "$KEYS"
if [ ! -f "$KEYS/release-key" ]; then
  ssh-keygen -q -t ed25519 -N '' -C release@opennexus -f "$KEYS/release-key"
  echo "Release-Schluessel erzeugt: $KEYS/release-key"
else
  echo "Release-Schluessel vorhanden: $KEYS/release-key (bleibt)"
fi
if [ ! -f "$KEYS/store-key.pem" ]; then
  openssl genpkey -algorithm ed25519 -out "$KEYS/store-key.pem" 2>/dev/null
  echo "Store-Schluessel erzeugt: $KEYS/store-key.pem"
else
  echo "Store-Schluessel vorhanden: $KEYS/store-key.pem (bleibt)"
fi

if [ ! -f "$KEYS/update-feed-key.pem" ]; then
  openssl genpkey -algorithm ed25519 -out "$KEYS/update-feed-key.pem" 2>/dev/null
  echo "Feed-Schluessel erzeugt: $KEYS/update-feed-key.pem"
else
  echo "Feed-Schluessel vorhanden: $KEYS/update-feed-key.pem (bleibt)"
fi
chmod 600 "$KEYS/update-feed-key.pem"

PUB="$(awk '{print $1" "$2}' "$KEYS/release-key.pub")"
[[ "$PUB" =~ ^ssh-ed25519\ [A-Za-z0-9+/=]+$ ]] || die "oeffentlicher Schluessel unlesbar: $KEYS/release-key.pub"
sed -i \
  -e "s|^GH_ORG=\"[^\"]*\"|GH_ORG=\"${REPO%%/*}\"|" \
  -e "s|^GH_REPO=\"[^\"]*\"|GH_REPO=\"${REPO#*/}\"|" \
  -e "s|^RELEASE_PUBKEY=\"[^\"]*\"|RELEASE_PUBKEY=\"$PUB\"|" \
  "$INSTALL"
grep -q "^RELEASE_PUBKEY=\"$PUB\"" "$INSTALL" && grep -q "^GH_ORG=\"${REPO%%/*}\"" "$INSTALL" || die "install.sh konnte nicht angepasst werden"
echo "scripts/install.sh: GH_ORG/GH_REPO = $REPO, RELEASE_PUBKEY gesetzt"
echo "Fingerabdruck (auf einem zweiten Weg veroeffentlichen, z. B. README): $(ssh-keygen -lf "$KEYS/release-key.pub" | awk '{print $2}')"

if command -v gh >/dev/null && gh auth status >/dev/null 2>&1; then
  gh secret set OPENNEXUS_RELEASE_SIGNING_KEY --repo "$REPO" <"$KEYS/release-key"
  gh secret set NEXUS_STORE_SIGNING_KEY --repo "$REPO" <"$KEYS/store-key.pem"
  gh secret set OPENNEXUS_UPDATE_FEED_SIGNING_KEY --repo "$REPO" <"$KEYS/update-feed-key.pem"
  # oeffentlicher Teil: Variable, kein Secret; `gh variable set` ueberschreibt, also idempotent
  openssl pkey -in "$KEYS/update-feed-key.pem" -pubout | gh variable set OPENNEXUS_UPDATE_FEED_PUBKEY --repo "$REPO"
  echo "GitHub-Secrets gesetzt (OPENNEXUS_RELEASE_SIGNING_KEY, NEXUS_STORE_SIGNING_KEY, OPENNEXUS_UPDATE_FEED_SIGNING_KEY) und Variable OPENNEXUS_UPDATE_FEED_PUBKEY."
else
  cat <<EOF

GitHub-Secrets noch setzen (github.com/$REPO > Settings > Secrets and variables > Actions > New repository secret):
  OPENNEXUS_RELEASE_SIGNING_KEY = ganzer Inhalt von $KEYS/release-key
  NEXUS_STORE_SIGNING_KEY       = ganzer Inhalt von $KEYS/store-key.pem
  OPENNEXUS_UPDATE_FEED_SIGNING_KEY = ganzer Inhalt von $KEYS/update-feed-key.pem
Oder mit der GitHub-CLI (gh auth login), ohne die Schluessel anzuzeigen:
  gh secret set OPENNEXUS_RELEASE_SIGNING_KEY --repo $REPO < $KEYS/release-key
  gh secret set NEXUS_STORE_SIGNING_KEY --repo $REPO < $KEYS/store-key.pem
  gh secret set OPENNEXUS_UPDATE_FEED_SIGNING_KEY --repo $REPO < $KEYS/update-feed-key.pem
Dazu die oeffentliche VARIABLE (Settings > Secrets and variables > Actions > Variables), Inhalt = Ausgabe von
  openssl pkey -in $KEYS/update-feed-key.pem -pubout
oder: openssl pkey -in $KEYS/update-feed-key.pem -pubout | gh variable set OPENNEXUS_UPDATE_FEED_PUBKEY --repo $REPO
Optional: Environment "release" (Settings > Environments) mit Pflicht-Reviewern und Tag-Regel v* (der Workflow laeuft auch ohne).
EOF
fi
cat <<EOF

Wichtig: $KEYS sichern (Passwortmanager/Offline-Kopie). Ohne den Release-Schluessel akzeptieren vorhandene
Installationen keine neuen Releases. Nie ins Repository, nie in einen Chat.
Danach: git commit scripts/install.sh, git push, git tag v<version> && git push origin v<version>.
EOF
