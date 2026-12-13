#!/usr/bin/env bash
# T-MN-9 (ADR-0029): Trockenlauf von `install.sh --join <datei>` und `host-setup.sh --worker` (kein root, nichts wird geladen oder veraendert).
#   bash scripts/tests/install-join-dryrun-test.sh
set -uo pipefail
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
INST="$HERE/../install.sh"
HS="$HERE/../host-setup.sh"
FAIL=0; N=0
ok()   { N=$((N + 1)); printf '  ok   %s\n' "$1"; }
fail() { N=$((N + 1)); FAIL=$((FAIL + 1)); printf '  FAIL %s\n' "$1"; }
expect_out() { local name="$1" pat="$2"; shift 2; local out; out="$("$@" 2>&1)"; if grep -Eq -- "$pat" <<<"$out"; then ok "$name"; else fail "$name (Ausgabe: ${out:0:500})"; fi; }
reject_out() { local name="$1" pat="$2"; shift 2; local out; out="$("$@" 2>&1)"; if grep -Eq -- "$pat" <<<"$out"; then fail "$name (Muster darf nicht vorkommen: $pat)"; else ok "$name"; fi; }
expect_fail() { local name="$1"; shift; if "$@" >/dev/null 2>&1; then fail "$name (sollte scheitern)"; else ok "$name"; fi; }

command -v python3 >/dev/null || { echo "python3 fehlt (Testdaten)"; exit 2; }
T="$(mktemp -d)"; trap 'rm -rf "$T"' EXIT
python3 - "$T" <<'PY'
import sys, json, base64, datetime, os
t = sys.argv[1]
exp = (datetime.datetime.now(datetime.timezone.utc) + datetime.timedelta(minutes=15)).strftime('%Y-%m-%dT%H:%M:%SZ')
def mk(name, **o):
    d = {"v": 1, "nodeId": "node_x1", "name": "w1", "roles": ["web"], "address": "203.0.113.7:7701", "token": "A" * 43, "expiresAt": exp,
         "controlPlaneKeys": ["k"], "relayKeys": ["k"], "panelAddresses": ["198.51.100.1", "198.51.100.2"]}
    d.update(o)
    s = base64.urlsafe_b64encode(json.dumps(d, separators=(',', ':')).encode()).decode().rstrip('=')
    p = f"{t}/{name}"
    open(p, "w").write("nxjoin1." + s + "\n"); os.chmod(p, 0o600)
mk("ok"); mk("expired", expiresAt="2020-01-01T00:00:00Z"); mk("v2", v=2); mk("badaddr", address="example.com:7701"); mk("badport", address="203.0.113.7:22")
mk("nopanel", panelAddresses=[])
open(f"{t}/junk", "w").write("hello\n"); open(f"{t}/b64", "w").write("nxjoin1.!!!!\n")
open(f"{t}/big", "w").write("nxjoin1." + "A" * 20000 + "\n")
PY
for f in "$T"/*; do chmod 600 "$f"; done
ln -s "$T/ok" "$T/link"

# keine Tunnel-Altlast des Testhosts: eigene cloudflared-Pfade und eine systemctl-Attrappe (is-enabled -> nein)
TSTUB="$(mktemp -d)"; trap 'rm -rf "$T" "$TSTUB"' EXIT
printf '#!/bin/sh\nexit 1\n' >"$TSTUB/systemctl"; chmod +x "$TSTUB/systemctl"
mkdir -p "$TSTUB/cf"
export PATH="$TSTUB:$PATH" OPENNEXUS_CF_DIR="$TSTUB/cf"
bash -n "$INST" && ok "bash -n install.sh" || fail "bash -n install.sh"
bash -n "$HS" && ok "bash -n host-setup.sh" || fail "bash -n host-setup.sh"
J=(bash "$INST" --yes --dry-run --lang de --join)

echo "== install.sh --join: Plan"
expect_out "Worker-Modus im Plan"               'Worker: diesen Server an eine Control Plane anschliessen'        "${J[@]}" "$T/ok"
expect_out "Name und Adresse"                    'w1  \(Adresse 203\.0\.113\.7:7701\)'                             "${J[@]}" "$T/ok"
expect_out "Adressen des Hauptservers"           '198\.51\.100\.1,198\.51\.100\.2'                                  "${J[@]}" "$T/ok"
expect_out "host-setup im Worker-Profil"         'host-setup\.sh --worker --worker-from 198\.51\.100\.1,198\.51\.100\.2 --ingress direct'  "${J[@]}" "$T/ok"
expect_out "Edge-Caddy wird mitgegeben"          'host-setup\.sh .*--edge-caddy [^ ]*/edge/caddy --edge-caddy-pubkey'  "${J[@]}" "$T/ok"
expect_out "nexusd join --file"                  'nexusd join --file '"$T"'/ok --state-dir /var/lib/opennexus/nexusd --trusted-keys [^ ]+ --peer-tls [^ ]+'  "${J[@]}" "$T/ok"
expect_out "nexusd startet erst danach"          'systemctl restart nexusd\.service.*mode worker.*7701'              "${J[@]}" "$T/ok"
reject_out "kein Schluessel der Control Plane von hier"  '--trust-key|--login-origin|install-panel\.sh'            "${J[@]}" "$T/ok"
reject_out "kein Relay, kein cloudflared, keine Domain"  'nexus-relay|cloudflared|--domain|panel\.example'         "${J[@]}" "$T/ok"
reject_out "das Token erscheint nirgends"        'AAAAAAAAAAAAAAAAAAAA'                                             "${J[@]}" "$T/ok"
expect_out "Englisch"                            'Mode +worker: join this server to a control plane'               bash "$INST" --yes --dry-run --lang en --join "$T/ok"

echo "== install.sh --join: Abbruch VOR jeder Aenderung"
expect_out "abgelaufen"                          'abgelaufen .*Nichts|Es wurde nichts veraendert'                   "${J[@]}" "$T/expired"
expect_out "beschaedigt (base64)"                'beschaedigt'                                                      "${J[@]}" "$T/b64"
expect_out "keine Beitrittsdatei"                'keine Beitrittsdatei'                                             "${J[@]}" "$T/junk"
expect_out "falsche Version"                     'Falsche Version'                                                  "${J[@]}" "$T/v2"
expect_out "Adresse ist ein Name"                'keine IP-Adresse mit Port 7701'                                   "${J[@]}" "$T/badaddr"
expect_out "Adresse mit anderem Port"            'keine IP-Adresse mit Port 7701'                                   "${J[@]}" "$T/badport"
expect_out "kein Hauptserver genannt"            'keine gueltige Adresse des Hauptservers'                          "${J[@]}" "$T/nopanel"
expect_out "zu gross"                            'zu gross'                                                         "${J[@]}" "$T/big"
expect_out "Link wird abgelehnt"                 'Link'                                                             "${J[@]}" "$T/link"
expect_out "Datei fehlt"                         'fehlt'                                                            "${J[@]}" "$T/gibt-es-nicht"
expect_fail "Abbruch hat Exit-Code != 0"                                                                            "${J[@]}" "$T/expired"
expect_out "Datei fuer andere lesbar: Warnung"   'fuer andere lesbar'                                               bash -c 'f=$(mktemp); cp "$1" "$f"; chmod 644 "$f"; bash "$2" --yes --dry-run --lang de --join "$f"; rm -f "$f"' _ "$T/ok" "$INST"

echo "== install.sh --join: schliesst Hauptserver-Optionen aus"
expect_out "kein --domain"                       'kennt weder --domain'                                             "${J[@]}" "$T/ok" --domain example.com
expect_out "kein --email"                        'kennt weder --domain'                                             "${J[@]}" "$T/ok" --email a@example.com
expect_out "kein Tunnel"                         'kennt weder --domain|nur den Direktbetrieb'                       "${J[@]}" "$T/ok" --ingress tunnel
expect_out "kein --uninstall"                    'schliessen sich aus'                                              bash "$INST" --lang de --yes --dry-run --uninstall --join "$T/ok"
expect_out "Token nie auf der Befehlszeile"      'nie auf die Befehlszeile'                                         bash "$INST" --lang de --yes --dry-run --join-token abc

echo "== host-setup.sh --worker (statisch: host-setup verlangt auch im Trockenlauf root)"
has()   { if grep -qE -- "$2" "$HS"; then ok "$1"; else fail "$1 (Muster fehlt: $2)"; fi; }
hasnt() { if grep -qE -- "$2" "$HS"; then fail "$1 (Muster darf nicht vorkommen: $2)"; else ok "$1"; fi; }
has   "Option --worker"                          '^    --worker\) WORKER=1'
has   "--worker verlangt --worker-from"          '--worker braucht --worker-from'
has   "kein --trust-key im Worker-Profil"        '--trust-key gibt es mit --worker nicht'
has   "nur direct"                               '--worker kennt nur --ingress direct'
has   "kein --panel-egress"                      '--panel-egress gehoert zur Control Plane'
has   "Worker: kein Relay"                       '^  RELAY=0'
has   "nexusd mit --mode worker"                 'NEXUSD_EXTRA="\$NEXUSD_EXTRA --mode worker"'
has   "--login-origin nur wenn angegeben"        'NEXUSD_LOGIN=""; \[ -z "\$LOGIN_ORIGIN" \]'
has   "Worker: Schluesseldatei kommt aus nexusd join" 'trusted-keys\.pem schreibt'
has   "Worker: nexusd startet erst nach dem Beitritt" 'nexusd wird hier NICHT gestartet'
has   "Port 7701 nur fuer den Hauptserver"       'tcp dport 7701 accept   # Worker: mTLS 1\.3 vom Hauptserver'
has   "7701: Adressen in Mengen (MN-31)"         'ip saddr @worker_panel4 tcp dport 7701 accept'
has   "7701: Mengen aus worker-panel.nft"        'ExecStartPost=-/usr/sbin/nft -f /etc/opennexus/worker-panel.nft'
has   "7701: nach dem Beitritt gilt node.json"   'node panel-address --state-dir'
has   "Worker: Liste der Nodes nicht beschreibbar" 'RELAY_RW@/\}'
has   "Hauptserver: Liste fuer den Relay beschreibbar" 'RELAY_RW@/ \$RELAY_DIR'
has   "Hauptserver: Relay mit Liste und Schluessel" '--admitted-dir \$RELAY_DIR --tls-key /var/lib/nexus-relay/relay-tls\.key'
has   "Hauptserver: Ausgang des Relays per nftables" 'opennexus-relay-firewall\.service'
has   "Relay-Tabelle: nur aufgenommene Adressen"  'ip daddr \. tcp dport @workers4 accept'
has   "Relay-Tabelle: sonst drop"                'drop$'
hasnt "Relay: keine feste Adressliste mehr"      '^IPAddressAllow=localhost 10\.0\.0\.0/8'
has   "Relay: eigener Zustandsordner fuer den Schluessel" '^StateDirectory=nexus-relay'

echo "== multi-node-2vm.sh: Schutz"
M2="$HERE/multi-node-2vm.sh"
bash -n "$M2" && ok "bash -n multi-node-2vm.sh" || fail "bash -n multi-node-2vm.sh"
if grep -q '/var/lib/opennexus/real-data /etc/opennexus/production' "$M2"; then ok "Echtdaten-Marken werden verweigert"; else fail "Echtdaten-Schutz fehlt"; fi
expect_out "ohne --throwaway-vm kein Lauf"      '--throwaway-vm fehlt'  bash "$M2"

echo
if [ "$FAIL" = 0 ]; then echo "alle $N Pruefungen bestanden"; else echo "$FAIL von $N Pruefungen FEHLGESCHLAGEN"; exit 1; fi
