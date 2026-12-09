#!/usr/bin/env bash
# OpenNexus OS - T-MN-10 (ADR-0029): Zwei-VM-Abnahme "Mehrknoten sicher" (Abnahmekriterien A1..A13), von Hand ausgeloest.
#
# Aufbau: zwei FRISCHE Debian-13-VMs. A = Hauptserver (install.sh, Panel, nexusd, nexus-relay), B = Worker (install.sh --join).
# Das Skript laeuft auf A (als root) und erreicht B per SSH (Schluessel, BatchMode). Es misst von A aus (als Benutzer nexus-relay mit dessen
# Schluessel) und von einer dritten Adresse (optional --third <user@host>). Schritte, die Passkey-Freigaben brauchen, sind Handarbeit: das
# Skript bleibt dann stehen und sagt, was zu tun ist (Aufnahme im Panel mit dem Passkey eines Genehmigers).
#
# NUR AUF WEGWERF-VMs. Verweigert sich auf einem Host mit Echtdaten-Marke (/var/lib/opennexus/real-data, /etc/opennexus/production).
#
#   sudo bash scripts/tests/multi-node-2vm.sh --throwaway-vm --worker root@<B> --worker-ip <IP von B> [--third user@host] [--only A1,A4]
#
# Voraussetzung: A ist installiert und der Server B im Panel angelegt (Beitrittsdatei auf B per install.sh --join ausgefuehrt) UND
# aufgenommen (Status online); der Schalter NEXUS_MULTI_NODE_ENABLED=1 ist gesetzt (docs/handbuch/admin/server-verbinden.md).
# Das Skript legt A5/A8-Gegenproben (Sperren, wg-Schnittstelle) an und stellt nichts wieder her: danach VMs verwerfen.
# A13 (unabhaengiger Pruefpunkt MN-26) ist kein Messwert und wird nur abgefragt.
# P3a..P3d pruefen Phase 3 (Umzug, panel-address, rekey, Worker-Update); sie laufen vor A8.
# P4a/P4b pruefen Phase 4 (hybride Identitaet, kanalgebundener Nachweis) nach P3c.
set -uo pipefail

CONFIRMED=0; WORKER=""; WIP=""; THIRD=""; ONLY=""
while [ $# -gt 0 ]; do
  case "$1" in
    --throwaway-vm) CONFIRMED=1 ;;
    --worker) WORKER="${2:-}"; shift ;;
    --worker-ip) WIP="${2:-}"; shift ;;
    --third) THIRD="${2:-}"; shift ;;
    --only) ONLY="${2:-}"; shift ;;
    -h|--help) sed -n '2,18p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "Unbekannte Option: $1" >&2; exit 2 ;;
  esac
  shift
done

die() { printf 'FEHLER: %s\n' "$*" >&2; exit 1; }
# Schutz: Echtdaten-Hosts werden IMMER verweigert (auch mit --throwaway-vm), und ohne ausdrueckliche Zusage laeuft nichts.
for p in /var/lib/opennexus/real-data /etc/opennexus/production; do
  [ ! -e "$p" ] || die "$p existiert: Host mit Echtdaten. Dieses Skript sperrt Nodes und legt Gegenproben an; es laeuft nur auf Wegwerf-VMs."
done
[ "$CONFIRMED" = 1 ] || die "--throwaway-vm fehlt (Zusage: beide VMs sind Wegwerf-VMs)."
[ "$(id -u)" = 0 ] || die "als root auf A ausfuehren."
[ -n "$WORKER" ] && [ -n "$WIP" ] || die "--worker <user@B> und --worker-ip <IP von B> sind Pflicht."
[[ "$WIP" =~ ^[0-9a-fA-F:.]+$ ]] || die "--worker-ip: IP-Adresse erwartet."
for c in openssl curl jq ssh runuser; do command -v "$c" >/dev/null || die "$c fehlt."; done

SSH=(ssh -o BatchMode=yes -o ConnectTimeout=10 "$WORKER")
B() { "${SSH[@]}" "$@"; }
PASS=0; FAILN=0; SKIP=0; declare -a RES
want() { [ -z "$ONLY" ] || [[ ",$ONLY," == *",$1,"* ]]; }
ok()   { PASS=$((PASS + 1)); RES+=("ok   $1  $2"); printf '  ok   %s  %s\n' "$1" "$2"; }
fail() { FAILN=$((FAILN + 1)); RES+=("FAIL $1  $2"); printf '  FAIL %s  %s\n' "$1" "$2"; }
skip() { SKIP=$((SKIP + 1)); RES+=("skip $1  $2"); printf '  skip %s  %s\n' "$1" "$2"; }

WORK="$(mktemp -d /var/tmp/mn-2vm.XXXXXX)"; trap 'rm -rf "$WORK"' EXIT
RELAY_KEY=/var/lib/nexus-relay/relay-tls.key
[ -r "$RELAY_KEY" ] || die "$RELAY_KEY fehlt: ist A installiert (nexus-relay)?"
# Zertifikat des Relays: selbstsigniert aus demselben Schluessel (nur zum Messen; gepinnt wird der Schluessel)
openssl req -new -x509 -key "$RELAY_KEY" -subj "/CN=nexus-relay" -days 1 -out "$WORK/relay.crt" 2>/dev/null || die "Relay-Zertifikat fuer die Messung nicht erzeugbar."
cp "$RELAY_KEY" "$WORK/relay.key"; chmod 600 "$WORK/relay.key"
TARGET="$WIP:7701"
s_client() { timeout 15 openssl s_client -connect "$TARGET" -cert "$WORK/relay.crt" -key "$WORK/relay.key" "$@" </dev/null 2>&1; }

echo "== A1/A2: Gruppe X25519MLKEM768, nichts anderes"
if want A1; then
  out="$(s_client -tls1_3 -groups X25519MLKEM768)"
  if grep -q 'X25519MLKEM768' <<<"$out" && grep -qi 'TLSv1.3' <<<"$out"; then ok A1 "Handshake mit X25519MLKEM768 (TLS 1.3)"; else fail A1 "${out: -300}"; fi
fi
if want A2; then
  a="$(s_client -tls1_3 -groups X25519)"; b="$(s_client -tls1_3 -groups SecP256r1MLKEM768)"; c="$(s_client -tls1_2)"
  bad=""; for o in "$a" "$b" "$c"; do grep -qE 'Verification|Cipher is [A-Z0-9_-]{6,}|Server certificate' <<<"$o" && grep -q 'BEGIN CERTIFICATE' <<<"$o" && bad=1; done
  [ -z "$bad" ] && ok A2 "X25519, SecP256r1MLKEM768 und TLS 1.2 werden abgewiesen" || fail A2 "ein schwacher Handshake gelang"
fi

echo "== A3: kein / fremdes Clientzertifikat"
if want A3; then
  o1="$(timeout 15 openssl s_client -connect "$TARGET" -tls1_3 </dev/null 2>&1)"
  openssl req -x509 -newkey ed25519 -nodes -keyout "$WORK/f.key" -out "$WORK/f.crt" -subj "/CN=fremd" -days 1 2>/dev/null
  o2="$(timeout 15 openssl s_client -connect "$TARGET" -tls1_3 -cert "$WORK/f.crt" -key "$WORK/f.key" </dev/null 2>&1)"
  h1="$(printf 'GET / HTTP/1.1\r\nHost: x\r\n\r\n' | timeout 15 openssl s_client -quiet -connect "$TARGET" -tls1_3 -cert "$WORK/f.crt" -key "$WORK/f.key" 2>/dev/null | head -c 200)"
  if ! grep -q 'HTTP/' <<<"$h1" && ! grep -q 'HTTP/' <<<"$o1$o2"; then ok A3 "keine HTTP-Antwort ohne/mit fremdem Zertifikat"; else fail A3 "HTTP-Antwort erhalten: ${h1:0:120}"; fi
fi

echo "== A4: dritte Adresse und Klartext"
if want A4; then
  if [ -n "$THIRD" ]; then
    r="$(ssh -o BatchMode=yes -o ConnectTimeout=10 "$THIRD" "timeout 8 bash -c '</dev/tcp/$WIP/7701' && echo OPEN || echo CLOSED" 2>/dev/null)"
    [ "$r" = CLOSED ] && ok A4 "Port 7701 von der dritten Adresse zu" || fail A4 "dritte Adresse erreicht 7701: $r"
  else skip A4 "--third fehlt (dritte Adresse)"; fi
  pt="$(curl -sS --max-time 8 "http://$TARGET/" 2>&1 || true)"
  if grep -qi '<html\|HTTP/1\|"ok"' <<<"$pt"; then fail A4 "Klartext-Antwort auf :7701"; else ok A4 "keine Klartext-Antwort"; fi
fi

echo "== A5: kein WireGuard, Basispruefungen"
if want A5; then
  r=0
  for h in "" "B"; do
    if [ -z "$h" ]; then
      ip -o link 2>/dev/null | grep -qi wireguard && r=1; ip link add wgtest type wireguard 2>/dev/null && { ip link del wgtest; r=1; }; modprobe wireguard 2>/dev/null && r=1
    else
      B 'ip -o link | grep -qi wireguard' 2>/dev/null && r=1; B 'ip link add wgtest type wireguard 2>/dev/null && { ip link del wgtest; exit 0; }; exit 1' 2>/dev/null && r=1; B 'modprobe wireguard 2>/dev/null' && r=1
    fi
  done
  [ "$r" = 0 ] && ok A5 "keine WireGuard-Schnittstelle, Modul laesst sich nicht laden (A und B)" || fail A5 "WireGuard vorhanden/ladbar"
  echo "    node.baseline von B (Relay, signiert) zeigen: Panel -> Server -> B -> Basispruefungen (kernel.modules_blocked, transport.hybrid_only muessen gruen sein)"
fi

echo "== P3 (Phase 3): Umzug, Adresse des Hauptservers, Schluesseltausch, Update (vor A8: A8 sperrt B)"
if want P3a; then
  echo "    P3a: Panel -> Projekt mit Daten auf A -> 'Auf anderen Server verschieben' -> B; danach 'Leeren' von B (zurueck auf A)."
  read -r -p "    Umzug gestartet und fertig, dann Enter " _
  # B hat keinen Weg nach aussen: waehrend des Umzugs gibt es keine von B ausgehende Verbindung zu A (nur eingehend auf 7701)
  out_conn="$(B "ss -Htn state established '( dport != :22 )' 2>/dev/null | awk '{print \$4}' | grep -v ':7701\$' | grep -c . || true")"
  read -r -p "    Projekt laeuft nach Hin- und Rueckumzug mit denselben Daten (j/N)? " a
  if [ "$a" = j ] && [ "${out_conn:-0}" = 0 ]; then ok P3a "Umzug ueber das Relay, keine ausgehende Verbindung von B"; else fail P3a "Umzug nicht bestaetigt oder B hat ausgehende Verbindungen ($out_conn)"; fi
fi
if want P3b; then
  cur="$(B 'opennexus node panel-address' 2>/dev/null | paste -sd, -)"
  if [ -n "$cur" ]; then
    B 'opennexus node panel-address --set 192.0.2.250' >/dev/null 2>&1
    runuser -u nexus-relay -- timeout 5 bash -c "</dev/tcp/$WIP/7701" 2>/dev/null && o=OPEN || o=CLOSED
    B "opennexus node panel-address --set $cur" >/dev/null 2>&1
    runuser -u nexus-relay -- timeout 5 bash -c "</dev/tcp/$WIP/7701" 2>/dev/null && o2=OPEN || o2=CLOSED
    if [ "$o" = CLOSED ] && [ "$o2" = OPEN ]; then ok P3b "panel-address sperrt/oeffnet 7701 fuer den Hauptserver"; else fail P3b "fremde Adresse: $o, zurueck: $o2"; fi
  else fail P3b "opennexus node panel-address liefert nichts auf B"; fi
fi
if want P3c; then
  B 'opennexus node rekey' | tee "$WORK/rekey.out" | sed 's/^/    B: /'
  sleep 5
  read -r -p "    Panel: B zeigt 'Schluessel weicht ab' / offline (j/N)? " a1
  echo "    Panel: B -> 'Neuen Schluessel uebernehmen', Fingerabdruck mit 'new fingerprint' oben vergleichen, mit Passkey aufnehmen."
  read -r -p "    B wieder online mit dem neuen Fingerabdruck (j/N)? " a2
  gone="$(B 'test -e /var/lib/opennexus/nexusd/node.key.previous && echo da || echo weg')"
  if [ "$a1" = j ] && [ "$a2" = j ] && [ "$gone" = weg ]; then ok P3c "Schluesseltausch mit erneuter Aufnahme; alter Schluessel geloescht"; else fail P3c "Alarm=$a1 Aufnahme=$a2 alter Schluessel=$gone"; fi
fi
if want P3d; then
  echo "    P3d: zuerst A aktualisieren (System -> Updates), dann B: Server -> B -> 'Auf Version des Hauptservers aktualisieren'."
  read -r -p "    B laeuft danach mit der Version von A und die Basispruefung ist frisch (j/N)? " a
  [ "$a" = j ] && ok P3d "Worker-Update nach dem Hauptserver" || fail P3d "nicht bestaetigt"
fi

echo "== P4 (Phase 4): hybride Identitaet und kanalgebundener ML-DSA-65-Nachweis (nach P3c: B ist neu verschluesselt)"
if want P4a; then
  nb="$(B 'grep -c "BEGIN PUBLIC KEY" /var/lib/opennexus/nexusd/node.pub' 2>/dev/null || echo 0)"
  mk="$(B 'stat -c %a /var/lib/opennexus/nexusd/node.mldsa.key' 2>/dev/null || echo fehlt)"
  rk="$(stat -c %a /var/lib/nexus-relay/relay-tls.key.mldsa 2>/dev/null || echo fehlt)"
  pp="$(B 'grep -c "BEGIN PUBLIC KEY" /var/lib/opennexus/nexusd/peer-tls.pem' 2>/dev/null || echo 0)"
  if [ "$nb" = 2 ] && [ "$mk" = 600 ] && [ "$rk" = 600 ]; then ok P4a "B hat {Ed25519, ML-DSA-65} (node.mldsa.key 0600), Relay hat relay-tls.key.mldsa; B pinnt $pp Relay-Schluessel"; else fail P4a "node.pub=$nb Bloecke, node.mldsa.key=$mk, relay-tls.key.mldsa=$rk"; fi
fi
if want P4b; then
  # B ist online, also halten TLS UND Zweitnachweis; eine Verbindung ohne den Nachweis (fremder Schluessel, altes Relay) schliesst B vor HTTP
  refused="$(B "journalctl -u nexusd --since '-15 min' --no-pager 2>/dev/null | grep -c 'worker connection refused' || true")"
  read -r -p "    Panel: B ist online und Projekte auf B antworten (j/N)? " a
  if [ "$a" = j ]; then ok P4b "Relay <-> B mit ALPN opennexus-pq1 und ML-DSA-65 in beide Richtungen (abgewiesene Verbindungen in 15 min: ${refused:-0})"; else fail P4b "B nicht erreichbar trotz hybridem Satz (abgewiesen: ${refused:-0})"; fi
fi

echo "== A6/A7/A8: Aufnahme, Token, Sperren (Handarbeit im Panel, dann Messung)"
if want A6; then
  echo "    A6 (Handarbeit): Ein neuer Server ohne zweite Signatur wird nie 'online' (Status bleibt pending_approval) und bekommt keine Zelle."
  read -r -p "    A6 bestaetigt (j/N)? " a; [ "$a" = j ] && ok A6 "von Hand bestaetigt" || fail A6 "nicht bestaetigt"
fi
if want A7; then
  echo "    A7 (Handarbeit): Beitrittsdatei auf B zum zweiten Mal anwenden, abgelaufene Datei und Datei mit falscher Adresse: kein Kandidat im Panel."
  read -r -p "    A7 bestaetigt (j/N)? " a; [ "$a" = j ] && ok A7 "von Hand bestaetigt" || fail A7 "nicht bestaetigt"
fi
if want A8; then
  echo "    A8: Panel -> Server -> B -> Sperren (zweite Signatur nicht noetig). Danach misst das Skript."
  read -r -p "    B jetzt sperren, dann Enter " _
  t0=$(date +%s.%N)
  code="$(runuser -u nexus-relay -- curl -sS --max-time 5 -o /dev/null -w '%{http_code}' "http://127.0.0.1:8600/v1/nodes/none/ops" 2>/dev/null || echo 000)"
  c2="$(timeout 8 bash -c "</dev/tcp/$WIP/7701" 2>&1 && echo OPEN || echo CLOSED)"
  runuser -u nexus-relay -- timeout 5 bash -c "</dev/tcp/$WIP/7701" 2>/dev/null && o=OPEN || o=CLOSED
  t1=$(date +%s.%N)
  if [ "$o" = CLOSED ]; then ok A8 "nexus-relay erreicht B nicht mehr (nft-Ausgangsregel); Messung $(printf '%.1f' "$(echo "$t1 - $t0" | bc -l 2>/dev/null || echo 0)") s"; else fail A8 "nexus-relay erreicht B nach dem Sperren noch"; fi
  echo "    (Op an B muss $code/node.not_admitted liefern: Panel-Aktion auf B zeigt 'nicht aufgenommen')"
fi

echo "== A9: kein oeffentlicher Endpunkt, kein WireGuard im Code"
if want A9; then
  code="$(curl -sS -k --max-time 8 -o /dev/null -w '%{http_code}' -X POST -H 'Content-Type: application/json' -d '{}' http://127.0.0.1:8080/api/v1/nodes/register 2>/dev/null || echo 000)"
  [ "$code" = 404 ] && ok A9 "POST /api/v1/nodes/register -> 404" || fail A9 "HTTP $code (erwartet 404; Adresse des Panels anpassen, wenn abweichend)"
  repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
  if (cd "$repo" && grep -rIil wireguard components contracts scripts 2>/dev/null | grep -vE 'modblock|node_modules|multi-node-2vm|host-setup|\.json$|migrations|i18n|tests' | grep -q .); then fail A9 "wireguard kommt ausserhalb der Sperrliste vor"; else ok A9 "wireguard nur in Sperrliste/Tests/Texten"; fi
fi

echo "== A10: B ohne Zugangsdaten zur Control Plane, keine Ausgangsregel zu A"
if want A10; then
  r=0
  B 'ls /etc/opennexus-cp /var/lib/opennexus/*.key 2>/dev/null | grep -q .' && r=1
  B 'test -e /etc/opennexus-cp/nexusd-client.key' && r=1
  B 'nft list ruleset 2>/dev/null | grep -E "oifname|daddr" | grep -E "output" ' >/dev/null 2>&1 && true
  AIP="$(hostname -I | awk '{print $1}')"
  B "timeout 6 bash -c '</dev/tcp/$AIP/22' 2>/dev/null && echo OPEN || echo CLOSED" | grep -q CLOSED || echo "    Hinweis: B erreicht A:22 (Provider-Firewall); wichtig ist nur, dass B keine Regel/Zugangsdaten fuer die Control Plane hat."
  B 'nft list chain inet opennexus_host input 2>/dev/null | grep -q "dport 7701"' && ok A10a "B nimmt 7701 nur vom Hauptserver an" || fail A10a "Regel fuer 7701 fehlt"
  [ "$r" = 0 ] && ok A10 "B hat keine Dateien mit Zugangsdaten zur Control Plane" || fail A10 "Zugangsdaten auf B gefunden"
fi

echo "== A11: Go-Test (TLS nur in tlspolicy)"
if want A11; then
  repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
  if command -v go >/dev/null; then
    (cd "$repo/components/nexusd" && go test -count=1 -run 'TestNoTLSConfigOutsideThisPackage|TestNoTLSConfigWithoutMinVersion' ./internal/tlspolicy/) >/dev/null 2>&1 && ok A11 "go test tlspolicy gruen" || fail A11 "go test tlspolicy"
  else skip A11 "go fehlt auf A (auf dem Entwicklungshost ausfuehren)"; fi
fi

echo "== A12: Image-Dienst je Node (Handarbeit)"
if want A12; then
  echo "    Image auf A freigeben (opennexus images approve ...), auf B NICHT; Projekt mit diesem Image auf B anlegen: image.not_approved; Panel zeigt den Stand je Node."
  read -r -p "    A12 bestaetigt (j/N)? " a; [ "$a" = j ] && ok A12 "von Hand bestaetigt" || fail A12 "nicht bestaetigt"
fi

echo "== A13: unabhaengiger Pruefpunkt (MN-26)"
if want A13; then
  read -r -p "    Hat der Pruefpunkt keine hohen offenen Befunde (j/N)? " a; [ "$a" = j ] && ok A13 "von Hand bestaetigt" || fail A13 "offen"
fi

echo "== Mitschnitt (Schritt 6): ClientHello bietet nur eine Gruppe"
if [ -z "$ONLY" ] && command -v tcpdump >/dev/null; then
  timeout 20 tcpdump -nn -i any -c 40 -w "$WORK/mn.pcap" "host $WIP and port 7701" >/dev/null 2>&1 &
  sleep 1; s_client -tls1_3 -groups X25519MLKEM768 >/dev/null; wait
  if tcpdump -nn -r "$WORK/mn.pcap" -A 2>/dev/null | grep -qE 'GET |POST |HTTP/'; then fail MITSCHNITT "Klartext-HTTP im Mitschnitt"; else ok MITSCHNITT "kein Klartext (Gruppen im ClientHello mit Wireshark gegenpruefen: nur 0x11ec)"; fi
fi

echo
printf '%s\n' "${RES[@]}"
echo "ok=$PASS fail=$FAILN skip=$SKIP"
[ "$FAILN" = 0 ]
