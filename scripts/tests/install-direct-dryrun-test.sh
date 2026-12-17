#!/usr/bin/env bash
# Trockenlauf von scripts/install.sh im Direktbetrieb (kein root, nichts wird geladen oder veraendert): die Schritte, die das Panel
# ohne weiteren Handgriff erreichbar machen (ACME, Weiterleitung, Panel-Port).
#   bash scripts/tests/install-direct-dryrun-test.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INST="$HERE/../install.sh"
IP="$HERE/../install-panel.sh"
FAIL=0; N=0
ok()   { N=$((N + 1)); printf '  ok   %s\n' "$1"; }
fail() { N=$((N + 1)); FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }
expect_out() { # name, muster, befehl...
  local name="$1" pat="$2"; shift 2
  local out; out="$("$@" 2>&1)"
  if grep -Eq -- "$pat" <<<"$out"; then ok "$name"; else fail "$name (Ausgabe: ${out:0:400})"; fi
}
reject_out() { # name, muster, befehl...
  local name="$1" pat="$2"; shift 2
  local out; out="$("$@" 2>&1)"
  if grep -Eq -- "$pat" <<<"$out"; then fail "$name (Muster darf nicht vorkommen: $pat)"; else ok "$name"; fi
}
expect_fail() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then fail "$name (sollte scheitern)"; else ok "$name"; fi; }

# keine Tunnel-Altlast des Testhosts: eigene cloudflared-Pfade und eine systemctl-Attrappe (is-enabled -> nein)
TSTUB="$(mktemp -d)"; trap 'rm -rf "$TSTUB"' EXIT
printf '#!/bin/sh\nexit 1\n' >"$TSTUB/systemctl"; chmod +x "$TSTUB/systemctl"
mkdir -p "$TSTUB/cf"
export PATH="$TSTUB:$PATH" OPENNEXUS_CF_DIR="$TSTUB/cf"
bash -n "$INST" && ok "bash -n install.sh" || fail "bash -n install.sh"
bash -n "$IP" && ok "bash -n install-panel.sh" || fail "bash -n install-panel.sh"
D=(bash "$INST" --domain example.com --email admin@example.com --ingress direct --yes --dry-run --lang de)

echo "== direct: Plan"
expect_out "Anmelde-Herkunft mit Panel-Port"   'host-setup.sh .*--login-origin https://panel\.example\.com:4200'  "${D[@]}"
reject_out "keine Host-Eingangsregel noetig"   '--allow-tcp'                                                      "${D[@]}"
expect_out "install-panel mit Panel-Port"      'install-panel.sh .*--ingress direct .*--panel-port 4200 --acme-email admin@example.com' "${D[@]}"
expect_out "ACME vor der Route"                'edge\.acme\.set \{email:admin@example\.com, staging:false\} -> route\.set panel\.example\.com' "${D[@]}"
expect_out "Weiterleitung 80/443/Panel-Port"   'node\.ports\.set tcp 80, tcp 443 -> p-edge und tcp 4200 -> p-edge:4200 \(HTTP/3 aus; bestehende' "${D[@]}"
expect_out "Panel nicht auf 443"               'auf 443 und im Klartext auf 80 abgewiesen'                       "${D[@]}"
expect_out "eigener Port"                      'https://panel\.example\.com:8443'                                "${D[@]}" --panel-port 8443
expect_out "Staging"                           'staging:true'                                                    "${D[@]}" --acme-staging

echo "== Update-Feed im Panel (panel.env)"
expect_out "Feed-Schluessel wird mitgeladen"   'store-pubkey\.pem, update-feed-pubkey\.pem'                         "${D[@]}"
expect_out "install-panel mit Update-Feed"     'install-panel.sh .*--update-feed https://github\.com/[^ ]+/releases/latest/download --update-pubkey [^ ]*/panel/update-feed-pubkey\.pem' "${D[@]}"
expect_out "eigene Feed-Quelle per Umgebung"   '--update-feed https://feeds\.example\.org/opennexus '              env OPENNEXUS_UPDATE_FEED=https://feeds.example.org/opennexus "${D[@]}"
reject_out "eigener Release-Host ohne Feed-Angabe: kein Feed" '--update-feed'                                    env OPENNEXUS_RELEASE_URL=https://dl.example.org/x "${D[@]}"
expect_out "eigener Release-Host: Hinweis"     'Kein Update-Feed'                                                 env OPENNEXUS_RELEASE_URL=https://dl.example.org/x "${D[@]}"
PEM="$(mktemp)"; printf -- '-----BEGIN PUBLIC KEY-----\nAAAA\n-----END PUBLIC KEY-----\n' >"$PEM"
expect_out "ensure-env (Trockenlauf)"          'fehlende Zeilen NEXUS_UPDATE_FEED/NEXUS_UPDATE_PUBKEY .* ergaenzen'  bash "$IP" ensure-env --dry-run --update-feed https://feeds.example.org/x --update-pubkey "$PEM"
expect_fail "ensure-env braucht beide Angaben" bash "$IP" ensure-env --dry-run --update-feed https://feeds.example.org/x
expect_fail "ensure-env lehnt http ab"         bash "$IP" ensure-env --dry-run --update-feed http://feeds.example.org/x --update-pubkey "$PEM"
rm -f "$PEM"
for pat in 'env_has NEXUS_UPDATE_FEED' 'env_has NEXUS_UPDATE_PUBKEY' 'ensure-env "\$\{FEED_ARGS\[@\]\}"'; do
  if grep -qE -- "$pat" "$IP" "$INST"; then ok "nur fehlende Zeilen / Update-Aufruf: $pat"; else fail "Muster fehlt: $pat"; fi
done
a="$(grep -n 'ensure-env "${FEED_ARGS' "$INST" | cut -d: -f1)"; u="$(grep -n 'run bash "$SC/update-panel.sh"' "$INST" | cut -d: -f1)"
if [ -n "$a" ] && [ -n "$u" ] && [ "$a" -lt "$u" ]; then ok "Feed-Zeilen vor update-panel.sh (dessen Neustart gilt)"; else fail "ensure-env muss vor update-panel.sh laufen"; fi

echo "== HP-01/HP-02: Standard ist direct, Edge-Caddy Pflicht"
DEF=(bash "$INST" --domain example.com --email admin@example.com --yes --dry-run --lang de)
expect_out "ohne --ingress: direct (Panel-Port)"   'install-panel.sh .*--ingress direct .*--panel-port 4200'      "${DEF[@]}"
expect_out "host-setup bekommt --ingress direct"   'host-setup.sh .*--ingress direct'                              "${DEF[@]}"
reject_out "Standard: kein Tunnel-Schritt"         'ingress\.tunnel\.set|Cloudflare tunnel|Cloudflare Tunnel'      "${DEF[@]}"
expect_out "host-setup bekommt den Edge-Caddy"     'host-setup.sh .*--edge-caddy [^ ]*/edge/caddy --edge-caddy-pubkey [^ ]*/edge/store-pubkey\.pem' "${DEF[@]}"
expect_out "Plan: Edge-Caddy wird geladen (Pflicht)" 'opennexus-edge-caddy-<version>-linux-amd64'                  "${DEF[@]}"
reject_out "kein --no-nexusd-tcp mehr noetig"      '--no-nexusd-tcp'                                               "${DEF[@]}"
for pat in 'Dieses Release enthaelt keinen signierten Edge-Caddy' 'kein Rueckfall auf Debians Caddy'; do
  if grep -qF -- "$pat" "$INST"; then ok "Pflicht-Meldung vorhanden: $pat"; else fail "Meldung fehlt: $pat"; fi
done
if grep -qF 'fatal_or_warn "Fuer $ARCH gibt es keinen signierten Edge-Caddy' "$INST"; then ok "arm64: Abbruch (kein signierter Edge-Caddy)"; else fail "arm64-Pruefung fehlt"; fi

echo "== Tunnel nur ausdruecklich"
T=(bash "$INST" --domain example.com --email admin@example.com --ingress tunnel --yes --dry-run --lang de)
reject_out "Tunnel: kein Panel-Port"           'panel-port|node\.ports\.set'                                     "${T[@]}"
expect_out "Tunnel: Herkunft ohne Port"        '--login-origin https://panel\.example\.com --ingress tunnel'      "${T[@]}"
expect_out "Tunnel: Token-Schritt"             'ingress\.tunnel\.set'                                           "${T[@]}" --tunnel-token-file /etc/hostname
expect_fail "Token-Datei nur mit tunnel"       "${D[@]}" --tunnel-token-file /etc/hostname

echo "== Eingaben"
expect_fail "Panel-Port nur mit direct"        "${T[@]}" --panel-port 4200
expect_fail "Panel-Port 443 verboten"          "${D[@]}" --panel-port 443
expect_fail "Panel-Port keine Zahl"            "${D[@]}" --panel-port abc
expect_fail "--acme-staging nur mit direct"    "${T[@]}" --acme-staging

echo "== install-panel.sh: Schritt 8 (Muster im Skript)"
for pat in 'nexusd_call edge\.acme\.set' 'nexusd_call node\.ports\.set' "ports\.json" 'select\(\(\.role == "edge"\) \| not\)' 'ON CONFLICT \(name\) DO NOTHING' 'envline NEXUS_ORIGIN "\$PANEL_ORIGIN"'; do
  if grep -qE -- "$pat" "$IP"; then ok "install-panel.sh: $pat"; else fail "install-panel.sh: Muster fehlt: $pat"; fi
done
# die Reihenfolge: ACME-Konto VOR route.set (sonst bestellt route.set kein Zertifikat)
a="$(grep -n 'nexusd_call edge.acme.set' "$IP" | head -1 | cut -d: -f1)"; r="$(grep -n 'nexusd_call route.set' "$IP" | head -1 | cut -d: -f1)"
if [ -n "$a" ] && [ -n "$r" ] && [ "$a" -lt "$r" ]; then ok "edge.acme.set vor route.set"; else fail "edge.acme.set muss vor route.set stehen"; fi
# edge.acme.set ohne dns01: ein spaeter gesetzter DNS-01-Anbieter ueberlebt jeden Installer-Lauf
if grep -n "acme_args=" "$IP" | grep -q 'dns01'; then fail "edge.acme.set darf dns01 nicht senden (loescht den DNS-01-Anbieter)"; else ok "edge.acme.set ohne dns01"; fi

echo "== Zusammenfuehren der Weiterleitungen (jq wie im Skript)"
if command -v jq >/dev/null; then
  cur='[{"role":"mail","proto":"tcp","hostPort":25,"cellPort":25},{"role":"edge","proto":"tcp","hostPort":80,"cellPort":80},{"role":"edge","proto":"tcp","hostPort":9000,"cellPort":4200}]'
  out="$(jq -cn --argjson cur "$cur" --argjson pp 4200 '{forwards: ([$cur[] | select((.role == "edge") | not)] + [
        {role: "edge", proto: "tcp", hostPort: 80, cellPort: 80}, {role: "edge", proto: "tcp", hostPort: 443, cellPort: 443},
        {role: "edge", proto: "tcp", hostPort: $pp, cellPort: 4200}])}')"
  if [ "$(jq '.forwards | length' <<<"$out")" = 4 ] && [ "$(jq '[.forwards[] | select(.role == "mail")] | length' <<<"$out")" = 1 ]; then ok "Mail-Weiterleitung bleibt, Edge-Eintraege ersetzt (4, kein udp 443)"; else fail "Zusammenfuehren: $out"; fi
else ok "(jq fehlt: uebersprungen)"; fi

echo "== Tunnel-Altlast (read-only, auch im Trockenlauf)"
touch "$TSTUB/cf/token"
expect_out "Altlast: Token + --ingress direct bricht den Trockenlauf ab" 'cloudflared is set up on this host' "${D[@]}" --lang en
expect_fail "Altlast: Exit-Code != 0"                                    "${D[@]}"
expect_out "Altlast: --ingress tunnel laeuft weiter"                      'Plan' bash "$INST" --domain example.com --email admin@example.com --ingress tunnel --yes --dry-run --lang en
rm -f "$TSTUB/cf/token"
printf '#!/bin/sh\n[ "$1" = is-enabled ] && [ "$2" = cloudflared.service ] && exit 0\nexit 1\n' >"$TSTUB/systemctl"
expect_out "Altlast: aktivierte cloudflared.service bricht ab"            'cloudflared is set up on this host \(cloudflared\.service\)' "${D[@]}" --lang en
printf '#!/bin/sh\nexit 1\n' >"$TSTUB/systemctl"
expect_out "ohne Altlast: Hinweis 'keine'"                                'Tunnel-Altlast: keine' "${D[@]}"
chmod 000 "$TSTUB/cf"
if [ "$(id -u)" != 0 ]; then expect_out "nicht lesbar: sagt, dass nicht geprueft wurde"   'nicht lesbar \(kein root\)' "${D[@]}"; fi
chmod 755 "$TSTUB/cf"

echo "== Preflight vor dem Umschalten, Rueckfall von current"
pre="$(grep -n 'host-setup.sh" --check-only' "$INST" | head -1 | cut -d: -f1)"
sw="$(grep -n 'run mv -T "\$INSTALL_ROOT/current.new" "\$INSTALL_ROOT/current"' "$INST" | head -1 | cut -d: -f1)"
hs="$(grep -n '^run "\${HS\[@\]}"' "$INST" | head -1 | cut -d: -f1)"
if [ -n "$pre" ] && [ -n "$sw" ] && [ -n "$hs" ] && [ "$pre" -lt "$sw" ] && [ "$sw" -lt "$hs" ]; then ok "Reihenfolge: Preflight -> Umschalten -> host-setup.sh"; else fail "Reihenfolge Preflight/Umschalten/host-setup ($pre/$sw/$hs)"; fi
grep -q 'PREV_TARGET="\$(readlink "\$INSTALL_ROOT/current"' "$INST" && grep -q '^  SWITCHED=1' "$INST" && grep -q 'trap on_exit EXIT' "$INST" && ok "Rueckfall: vorheriges Ziel gemerkt, EXIT-Trap stellt es wieder her" || fail "Rueckfall von current fehlt"
# Funktionsprobe der Wiederherstellung: on_exit nach einem Fehlschlag legt current auf das vorherige Ziel zurueck
RT="$(mktemp -d)"; mkdir -p "$RT/releases/v1" "$RT/releases/v2"; ln -s "$RT/releases/v2" "$RT/current"
(
  INSTALL_ROOT="$RT"; PREV_TARGET="$RT/releases/v1"; SWITCHED=1; WORK=""
  t() { printf '%s' "$2"; }
  eval "$(sed -n '/^on_exit() {/,/^}/p' "$INST")"
  false; on_exit
) >"$RT/out" 2>&1
if [ "$(readlink "$RT/current")" = "$RT/releases/v1" ] && grep -q 'RESTORED' "$RT/out"; then ok "on_exit: current zurueck auf das vorherige Release + Meldung"; else fail "on_exit: $(readlink "$RT/current") / $(cat "$RT/out")"; fi
rm -rf "$RT"

echo "== Standard-Server-Domain (--server-domain-token-file)"
SDT="$(mktemp -d)"; install -m 600 /dev/null "$SDT/cf-token"; printf 'cf-geheim-1234\n' >"$SDT/cf-token"
expect_out "Plan: Bootstrap mit apps.<domain>, Token ueber die Standardeingabe" 'nexus:server-domain:bootstrap apps\.example\.com --token-stdin +< '"$SDT"'/cf-token' "${D[@]}" --server-domain-token-file "$SDT/cf-token"
expect_out "eigener Name per --server-domain"   'bootstrap dienste\.example\.com --token-stdin'                  "${D[@]}" --server-domain-token-file "$SDT/cf-token" --server-domain dienste.example.com
reject_out "Token steht nie im Plan"            'cf-geheim-1234'                                                  "${D[@]}" --server-domain-token-file "$SDT/cf-token"
reject_out "ohne die Option: kein Bootstrap"    'server-domain'                                                   "${D[@]}"
expect_fail "--server-domain braucht die Datei" "${D[@]}" --server-domain apps.example.com
expect_fail "Token als Argument verboten"       "${D[@]}" --server-domain-token abc
expect_fail "Name muss gueltig sein"            "${D[@]}" --server-domain-token-file "$SDT/cf-token" --server-domain 'Apps_X'
expect_fail "--join kennt die Option nicht"     bash "$INST" --join /nonexistent --server-domain-token-file "$SDT/cf-token" --dry-run
chmod 644 "$SDT/cf-token"
expect_out "Modus 644: abgelehnt (deutsche Meldung)" 'Modus 0600 oder strenger'                                    "${D[@]}" --server-domain-token-file "$SDT/cf-token"
chmod 640 "$SDT/cf-token"
expect_fail "Modus 640: abgelehnt"              "${D[@]}" --server-domain-token-file "$SDT/cf-token"
chmod 400 "$SDT/cf-token"
expect_out "Modus 400 ist streng genug"        'bootstrap apps\.example\.com'                                    "${D[@]}" --server-domain-token-file "$SDT/cf-token"
ln -s "$SDT/cf-token" "$SDT/link"
expect_out "Link statt Datei: abgelehnt"        'keine normale Datei'                                              "${D[@]}" --server-domain-token-file "$SDT/link"
: >"$SDT/leer"; chmod 600 "$SDT/leer"
expect_fail "leere Datei: abgelehnt"            "${D[@]}" --server-domain-token-file "$SDT/leer"
# Reihenfolge und Weitergabe im Skript: nach der Gesundheitspruefung, Eingabe per Umleitung, nie als Argument
for pat in 'nexus:server-domain:bootstrap "\$SD_HOST" --token-stdin --no-interaction <"\$SD_TOKEN_FILE"' 'stat -c %a "\$SD_TOKEN_FILE"' 'stat -c %u "\$SD_TOKEN_FILE"'; do
  if grep -qE -- "$pat" "$INST"; then ok "install.sh: $pat"; else fail "install.sh: Muster fehlt: $pat"; fi
done
h="$(grep -n '^step "Gesundheitspruefung"' "$INST" | cut -d: -f1)"; b="$(grep -n 'incus exec p-panel -- nexus-console nexus:server-domain:bootstrap "\$SD_HOST"' "$INST" | cut -d: -f1)"
if [ -n "$h" ] && [ -n "$b" ] && [ "$h" -lt "$b" ]; then ok "Bootstrap nach der Gesundheitspruefung"; else fail "Bootstrap muss nach der Gesundheitspruefung laufen ($h/$b)"; fi
rm -rf "$SDT"

echo
if [ "$FAIL" = 0 ]; then echo "ALLE $N PRUEFUNGEN GRUEN"; else echo "$FAIL von $N FEHLGESCHLAGEN"; exit 1; fi
