#!/usr/bin/env bash
# OpenNexus OS - Selbstpruefung nach dem Start: jede Komponente gruen oder rot.
#
#   sudo opennexus-status            (host-setup.sh installiert es nach /usr/local/sbin/opennexus-status)
#   sudo bash scripts/opennexus-status.sh [--no-color] [--quiet]
#
# Prueft: Host-Dienste (aktiv UND fuer den Start aktiviert), Incus, die Plattformzellen und Projektzellen
# (laeuft; boot.autostart gesetzt; absichtlich gestoppte Zellen sind gelb, nicht rot), in p-panel PostgreSQL, PHP-FPM, Caddy,
# Messenger-Worker und die Timer, und die Gesundheit von nexusd und des Panels. Rueckgabewert 0 = alles gruen, 1 = mindestens
# ein rotes Ergebnis. Aendert nichts. Sprache: Deutsch, Englisch wenn LANG nicht mit "de" beginnt.
set -uo pipefail

COLOR=1; QUIET=0
for a in "$@"; do
  case "$a" in
    --no-color) COLOR=0 ;;
    --quiet) QUIET=1 ;;
    -h|--help) sed -n '2,10p' "$0" | sed 's/^# \{0,1\}//'; exit 0 ;;
    *) echo "unbekannte Option / unknown option: $a" >&2; exit 2 ;;
  esac
done
[ -t 1 ] || COLOR=0
case "${LC_ALL:-${LANG:-de}}" in de*|C|POSIX|"") DE=1 ;; *) DE=0 ;; esac
tr_() { if [ "$DE" = 1 ]; then printf '%s' "$1"; else printf '%s' "$2"; fi; }

if [ "$COLOR" = 1 ]; then G=$'\033[32m'; R=$'\033[31m'; Y=$'\033[33m'; N=$'\033[0m'; else G=; R=; Y=; N=; fi
RED=0; YELLOW=0
ok()   { [ "$QUIET" = 1 ] || printf '  %s[ OK ]%s %s\n' "$G" "$N" "$*"; }
warn() { YELLOW=$((YELLOW + 1)); printf '  %s[WARN]%s %s\n' "$Y" "$N" "$*"; }
bad()  { RED=$((RED + 1)); printf '  %s[FAIL]%s %s\n' "$R" "$N" "$*"; }
head_() { [ "$QUIET" = 1 ] || printf '\n%s\n' "$*"; }
have() { command -v "$1" >/dev/null 2>&1; }

[ "$(id -u)" = 0 ] || { echo "$(tr_ 'als root ausfuehren: sudo opennexus-status' 'run as root: sudo opennexus-status')" >&2; exit 2; }

# unit_check <einheit> <aktiv-erforderlich:1|0> [beschreibung]
unit_check() {
  local u="$1" need_active="$2" d="${3:-$1}" en act
  en="$(systemctl is-enabled "$u" 2>/dev/null || true)"
  act="$(systemctl is-active "$u" 2>/dev/null || true)"
  case "$en" in enabled|enabled-runtime|static|alias|indirect|generated) ;; *)
    bad "$d: $(tr_ 'startet nicht automatisch' 'not enabled at boot') (is-enabled: ${en:-?})"; return ;; esac
  if [ "$act" = active ] || { [ "$act" = inactive ] && [ "$need_active" = 0 ]; }; then ok "$d ($act, $en)"
  else bad "$d: $act"; fi
}

head_ "$(tr_ '== Host-Dienste ==' '== Host services ==')"
unit_check incus.socket 1 "Incus (Socket)"
systemctl cat incus-startup.service >/dev/null 2>&1 && unit_check incus-startup.service 1 "incus-startup ($(tr_ 'startet Zellen mit boot.autostart' 'starts cells with boot.autostart'))"
unit_check opennexus-host-firewall.service 1 "$(tr_ 'Host-Firewall' 'host firewall')"
unit_check opennexus-cell-firewall.service 1 "$(tr_ 'Zellen-Firewall (vor Incus)' 'cell firewall (before Incus)')"
unit_check nexusd.service 1 "nexusd"
if [ "$(systemctl show -p Restart --value nexusd.service 2>/dev/null)" = always ]; then ok "nexusd Restart=always"; else bad "nexusd: Restart=$(systemctl show -p Restart --value nexusd.service 2>/dev/null) ($(tr_ 'erwartet always: host-setup.sh erneut ausfuehren' 'expected always: re-run host-setup.sh'))"; fi
systemctl cat nexus-relay.service >/dev/null 2>&1 && unit_check nexus-relay.service 1 "nexus-relay"
if [ -s /etc/cloudflared/token ]; then unit_check cloudflared.service 1 "cloudflared (Tunnel)"
else unit_check cloudflared.service 0 "cloudflared ($(tr_ 'noch kein Token: ingress.tunnel.set' 'no token yet: ingress.tunnel.set'))"; fi
if systemctl is-enabled opennexus-dev.service >/dev/null 2>&1; then warn "opennexus-dev.service $(tr_ 'ist aktiv geschaltet (nur Test-VM, nicht fuer Produktion)' 'is enabled (test VM only, not for production)')"; fi

head_ "$(tr_ '== nexusd ==' '== nexusd ==')"
if have curl && curl -fsS --max-time 5 http://127.0.0.1:7710/v1/health >/dev/null 2>&1; then ok "nexusd /v1/health (127.0.0.1:7710)"
elif have curl && [ -S /run/nexusd/nexusd.sock ] && curl -fsS --max-time 5 --unix-socket /run/nexusd/nexusd.sock http://localhost/v1/health >/dev/null 2>&1; then ok "nexusd /v1/health (Unix-Socket)"
else bad "nexusd /v1/health $(tr_ 'antwortet nicht' 'does not answer')"; fi

head_ "$(tr_ '== Zellen (Incus) ==' '== Cells (Incus) ==')"
PANEL_UP=0
if ! have incus; then bad "incus $(tr_ 'fehlt' 'missing')"; else
  # name,status,boot.autostart,role,isolation
  rows="$(incus list --format csv -c n,s 2>/dev/null || true)"
  if [ -z "$rows" ]; then warn "$(tr_ 'keine Zellen' 'no cells')"; fi
  while IFS=, read -r name status; do
    [ -n "$name" ] || continue
    auto="$(incus config get "$name" boot.autostart 2>/dev/null || true)"
    prio="$(incus config get "$name" boot.autostart.priority 2>/dev/null || true)"
    case "$name" in p-*) kind="$(tr_ 'Plattformzelle' 'platform cell')" ;; *) kind="$(tr_ 'Projektzelle' 'project cell')" ;; esac
    if [ "$status" = RUNNING ]; then
      if [ "$auto" = true ]; then ok "$name $kind: $(tr_ 'laeuft, Autostart an' 'running, autostart on') (prio ${prio:-?})"
      else bad "$name $kind: $(tr_ 'laeuft, aber boot.autostart ist nicht true: kommt nach einem Neustart nicht wieder (nexusd neu starten gleicht es an)' 'running but boot.autostart is not true: will not return after a reboot (restart nexusd to reconcile)')"; fi
      [ "$name" = p-panel ] && PANEL_UP=1
    else
      if [ "$auto" = true ]; then bad "$name $kind: $status, $(tr_ 'soll aber laufen (boot.autostart=true)' 'but should run (boot.autostart=true)')"
      elif [ "$name" = p-ai ] || [ "$name" = p-dns ] || [ "$name" = p-mail ] || [ "$name" = p-scan ]; then warn "$name $kind: $status ($(tr_ 'absichtlich gestoppt oder nicht in Betrieb' 'stopped on purpose or not in use'))"
      else warn "$name $kind: $status ($(tr_ 'absichtlich gestoppt' 'stopped on purpose'))"; fi
    fi
  done <<<"$rows"
  grep -q "^p-edge," <<<"$rows" || bad "p-edge $(tr_ 'fehlt' 'missing')"
fi

if [ "$PANEL_UP" = 1 ]; then
  head_ "$(tr_ '== Control Plane in p-panel ==' '== Control plane in p-panel ==')"
  cell_unit() { # unit, beschreibung
    local en act
    en="$(incus exec p-panel -- systemctl is-enabled "$1" 2>/dev/null || true)"
    act="$(incus exec p-panel -- systemctl is-active "$1" 2>/dev/null || true)"
    case "$en" in enabled|enabled-runtime|static|alias|indirect|generated) ;; *) bad "$2: $(tr_ 'startet nicht automatisch' 'not enabled at boot') (${en:-?})"; return ;; esac
    if [ "$act" = active ] || [ "$act" = activating ]; then ok "$2 ($act)"; else bad "$2: $act"; fi
  }
  for u in postgresql php8.4-fpm caddy opennexus-worker.service; do cell_unit "$u" "p-panel $u"; done
  for t in opennexus-tick-fast opennexus-tick-slow opennexus-backup opennexus-digest opennexus-pgdump; do cell_unit "$t.timer" "p-panel $t.timer"; done
  for u in php8.4-fpm caddy; do
    r="$(incus exec p-panel -- systemctl show -p Restart --value "$u" 2>/dev/null || true)"
    case "$r" in on-failure|always) ;; *) bad "p-panel $u: Restart=${r:-no} ($(tr_ 'erwartet on-failure: scripts/update-panel.sh' 'expected on-failure: scripts/update-panel.sh'))" ;; esac
  done
  if [ "$(incus exec p-panel -- curl -fsS --max-time 5 http://127.0.0.1:8081/api/v1/health 2>/dev/null || true)" = '{"ok":true}' ]; then ok "Panel /api/v1/health"
  else bad "Panel /api/v1/health $(tr_ 'antwortet nicht' 'does not answer')"; fi
else
  head_ "$(tr_ '== Control Plane ==' '== Control plane ==')"
  if curl -fsS --max-time 3 http://127.0.0.1:8080/api/v1/health >/dev/null 2>&1; then warn "$(tr_ 'Panel antwortet auf 127.0.0.1:8080 (Dev-Stack?): startet nicht von selbst, siehe docs/betrieb/umstieg-dev-auf-produktion.md' 'panel answers on 127.0.0.1:8080 (dev stack?): it will not start by itself, see docs/betrieb/umstieg-dev-auf-produktion.md')"
  else bad "$(tr_ 'kein Panel: p-panel laeuft nicht' 'no panel: p-panel is not running')"; fi
fi

printf '\n'
if [ "$RED" = 0 ]; then printf '%s%s%s\n' "$G" "$(tr_ "ALLES GRUEN ($YELLOW Hinweis(e))" "ALL GREEN ($YELLOW note(s))")" "$N"; exit 0
else printf '%s%s%s\n' "$R" "$(tr_ "$RED Komponente(n) ROT" "$RED component(s) RED")" "$N"; exit 1; fi
