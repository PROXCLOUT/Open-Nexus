#!/usr/bin/env bash
# Richtet die Release-Signatur einmalig ein (docs/betrieb/release-signieren.md, Schritte 1-3) / one-time release signing setup.
#
#   bash scripts/release-init.sh <github-org>/<github-repo> [--keys <verzeichnis>]
#
# 1. Erzeugt Release-Schluessel (OpenSSH Ed25519), Store-Schluessel und Feed-Schluessel (Ed25519-PEM, update-feed-key.pem:
#    signiert stable.json und vulnerabilities.json) in <verzeichnis> (Standard ~/.opennexus-release-keys, 0700),
#    NUR wenn sie dort noch fehlen. Vorhandene Schluessel werden nie ersetzt.
# 2. Traegt GH_ORG, GH_REPO und den oeffentlichen Release-Schluessel in scripts/install.sh ein.
# 3. Schreibt den oeffentlichen Feed-Schluessel nach release/update-feed-pubkey.pem (wird committet; der Signier-Job liest ihn von dort).
# 4. Legt per `gh api` die GitHub-Environments an (idempotent): "release" (nur Tags v*) und "feeds" (Standard-Branch und Tags v*),
#    setzt die Secrets mit `gh secret set --env` und loescht erst danach die alten Repository-Secrets. Ohne angemeldetes gh zeigt es, was zu tun ist.
#    Der Inhalt der privaten Schluessel wird nie ausgegeben. Der Release-Lauf bekommt den privaten Feed-Schluessel NICHT; nur feeds.yml braucht ihn.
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

# Oeffentlicher Feed-Schluessel als COMMITTETE Datei (kein veraenderlicher Repository-Wert): der Signier-Job liest ihn aus dem Tag-Stand.
mkdir -p "$ROOT/release"
openssl pkey -in "$KEYS/update-feed-key.pem" -pubout -out "$ROOT/release/update-feed-pubkey.pem" || die "Feed-Schluessel unlesbar"
echo "release/update-feed-pubkey.pem geschrieben (oeffentlich; mit install.sh committen)"

# GitHub-Environments: release (Release- und Store-Schluessel, nur Tags v*) und feeds (Feed-Schluessel, Standard-Branch und Tags v*).
# Die Schluessel liegen NUR in Environment-Secrets, nie als Repository-Secrets.
gh_env() { # <name> <typ:muster>...: Environment anlegen (idempotent) und Bereitstellungsregeln setzen
  local env="$1"; shift
  printf '{"deployment_branch_policy":{"protected_branches":false,"custom_branch_policies":true}}' \
    | gh api -X PUT "repos/$REPO/environments/$env" --input - >/dev/null || return 1
  local rule type name existing
  existing="$(gh api "repos/$REPO/environments/$env/deployment-branch-policies" --jq '.branch_policies[] | .type + ":" + .name' 2>/dev/null || true)"
  for rule in "$@"; do
    type="${rule%%:*}"; name="${rule#*:}"
    grep -qxF "$rule" <<<"$existing" && continue
    printf '{"name":"%s","type":"%s"}' "$name" "$type" | gh api -X POST "repos/$REPO/environments/$env/deployment-branch-policies" --input - >/dev/null || return 1
  done
}

if command -v gh >/dev/null && gh auth status >/dev/null 2>&1; then
  DEFAULT_BRANCH="$(gh api "repos/$REPO" --jq .default_branch 2>/dev/null || true)"; DEFAULT_BRANCH="${DEFAULT_BRANCH:-main}"
  POLICY_FAILED=0
  gh_env release "tag:v*" || { POLICY_FAILED=1; echo "WARNUNG: Environment release/Bereitstellungsregel konnte nicht gesetzt werden (siehe unten)"; }
  gh_env feeds "branch:$DEFAULT_BRANCH" "tag:v*" || { POLICY_FAILED=1; echo "WARNUNG: Environment feeds/Bereitstellungsregel konnte nicht gesetzt werden (siehe unten)"; }
  gh secret set OPENNEXUS_RELEASE_SIGNING_KEY --env release --repo "$REPO" <"$KEYS/release-key"
  gh secret set NEXUS_STORE_SIGNING_KEY --env release --repo "$REPO" <"$KEYS/store-key.pem"
  gh secret set OPENNEXUS_UPDATE_FEED_SIGNING_KEY --env feeds --repo "$REPO" <"$KEYS/update-feed-key.pem"
  echo "Environment-Secrets gesetzt: release (OPENNEXUS_RELEASE_SIGNING_KEY, NEXUS_STORE_SIGNING_KEY), feeds (OPENNEXUS_UPDATE_FEED_SIGNING_KEY)."
  # alte Repository-Secrets erst jetzt loeschen, nachdem die Environment-Secrets da sind (Fehler = gab es nicht)
  for s in OPENNEXUS_RELEASE_SIGNING_KEY NEXUS_STORE_SIGNING_KEY OPENNEXUS_UPDATE_FEED_SIGNING_KEY; do
    if gh secret delete "$s" --repo "$REPO" >/dev/null 2>&1; then echo "altes Repository-Secret geloescht: $s"; fi
  done
  # die fruehere, veraenderliche Variable ist nicht mehr noetig
  if gh variable delete OPENNEXUS_UPDATE_FEED_PUBKEY --repo "$REPO" >/dev/null 2>&1; then echo "alte Repository-Variable OPENNEXUS_UPDATE_FEED_PUBKEY geloescht"; fi
  if [ "$POLICY_FAILED" = 1 ]; then
    cat <<EOF

Bereitstellungsregeln von Hand (github.com/$REPO > Settings > Environments):
  release: Deployment branches and tags > "Selected branches and tags" > Add rule > Tag "v*"
  feeds:   Deployment branches and tags > "Selected branches and tags" > Branch "$DEFAULT_BRANCH" und Tag "v*"
EOF
  fi
else
  cat <<EOF

Environments und Secrets noch setzen (github.com/$REPO > Settings > Environments > New environment: "release" und "feeds";
je Environment unter "Deployment branches and tags": release = nur Tag "v*"; feeds = Standard-Branch und Tag "v*"):
  Environment release, Environment secret OPENNEXUS_RELEASE_SIGNING_KEY = ganzer Inhalt von $KEYS/release-key
  Environment release, Environment secret NEXUS_STORE_SIGNING_KEY       = ganzer Inhalt von $KEYS/store-key.pem
  Environment feeds,   Environment secret OPENNEXUS_UPDATE_FEED_SIGNING_KEY = ganzer Inhalt von $KEYS/update-feed-key.pem
Oder mit der GitHub-CLI (gh auth login) erneut: bash scripts/release-init.sh $REPO   (erledigt alles, ohne die Schluessel anzuzeigen)
Keine Repository-Secrets verwenden (alte, falls vorhanden, danach loeschen).
EOF
fi
cat <<EOF

Wichtig: $KEYS sichern (Passwortmanager/Offline-Kopie). Ohne den Release-Schluessel akzeptieren vorhandene
Installationen keine neuen Releases. Nie ins Repository, nie in einen Chat.
Danach: git add scripts/install.sh release/update-feed-pubkey.pem && git commit, git push, git tag v<version> && git push origin v<version>.
EOF
