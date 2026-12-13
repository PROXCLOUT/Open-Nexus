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
elif systemctl is-enabled cloudflared.service >/dev/null 2>&1; then unit_check cloudflared.service 0 "cloudflared ($(tr_ 'noch kein Token: ingress.tunnel.set' 'no token yet: ingress.tunnel.set'))"
else ok "cloudflared: $(tr_ 'nicht eingerichtet (Direktbetrieb)' 'not set up (direct ingress)')"; fi
# Dev-Stack bedient den oeffentlichen Panel-Hostnamen (Pruefpunkt 2, R-22): Vite-Dev-Server + Symfony dev hinter dem Tunnel/der Edge.
# Kriterium: opennexus-dev.service laeuft UND ein Zugang von aussen ist eingerichtet (cloudflared mit Token).
if [ "$(systemctl is-active opennexus-dev.service 2>/dev/null || true)" = active ]; then
  pub=""
  [ -s /etc/cloudflared/token ] && [ "$(systemctl is-active cloudflared.service 2>/dev/null || true)" = active ] && pub="cloudflared"
  if [ -n "$pub" ]; then warn "$(tr_ "Der DEV-STACK (opennexus-dev.service) bedient den oeffentlichen Panel-Hostnamen (${pub# }): KEINE echten Kundendaten, bis das Panel in p-panel laeuft (docs/betrieb/umstieg-dev-auf-produktion.md)" "the DEV STACK (opennexus-dev.service) serves the public panel hostname (${pub# }): NO real customer data until the panel runs in p-panel (docs/betrieb/umstieg-dev-auf-produktion.md)")"; fi
fi
if systemctl is-enabled opennexus-dev.service >/dev/null 2>&1; then warn "opennexus-dev.service $(tr_ 'ist aktiv geschaltet (nur Test-VM, nicht fuer Produktion)' 'is enabled (test VM only, not for production)')"; fi

head_ "$(tr_ '== Betrieb (Kernel, Speicher, Haertung) ==' '== Operations (kernel, memory, hardening) ==')"
# SSH-Kex: Standard ist PQ-only (host-setup.sh, HP-06). Klassisch erlaubt = bewusste Ausnahme (opennexus ssh kex classic-on), nur eine Warnung, kein Fehler.
if [ -x /usr/sbin/sshd ]; then
  _kex="$(/usr/sbin/sshd -T 2>/dev/null | sed -n 's/^kexalgorithms //p' | head -1)"
  if [ -z "$_kex" ]; then ok "SSH-Kex: $(tr_ 'nicht lesbar (sshd -T)' 'unreadable (sshd -T)')"
  elif tr ',' '\n' <<<"$_kex" | grep -qvE '^(mlkem|sntrup)'; then warn "$(tr_ 'SSH: klassischer Kex ist erlaubt (kein reines PQ). Reines PQ: sudo opennexus ssh kex classic-off (Windows-OpenSSH 9.5 hat keinen PQ-Kex)' 'SSH: classic key exchange is allowed (not PQ-only). PQ-only: sudo opennexus ssh kex classic-off (Windows OpenSSH 9.5 has no PQ kex)')"
  else ok "SSH-Kex: $(tr_ 'nur PQ-Hybrid' 'PQ hybrid only')"; fi
fi
# sysctl-Werte fuer Incus (scripts/host-setup.sh schreibt /etc/sysctl.d/90-opennexus.conf)
sysctl_min() { # schluessel minimum
  local v; v="$(sysctl -n "$1" 2>/dev/null || true)"
  if [ -z "$v" ]; then warn "sysctl $1: $(tr_ 'nicht lesbar' 'unreadable')"
  elif [ "$v" -ge "$2" ] 2>/dev/null; then ok "sysctl $1 = $v"
  else bad "sysctl $1 = $v ($(tr_ "erwartet >= $2: host-setup.sh erneut ausfuehren" "expected >= $2: re-run host-setup.sh"))"; fi
}
sysctl_min fs.inotify.max_user_instances 1024
sysctl_min fs.inotify.max_user_watches 524288
sysctl_min vm.max_map_count 262144
# Swap: ohne Swap toetet der OOM-Killer bei Spitzen sofort (Hinweis, kein Fehler)
swap_kb="$(awk '/^SwapTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 0)"
mem_kb="$(awk '/^MemTotal:/ {print $2}' /proc/meminfo 2>/dev/null || echo 0)"
if [ "${swap_kb:-0}" -gt 0 ]; then ok "Swap $((swap_kb / 1024)) MB, vm.swappiness=$(sysctl -n vm.swappiness 2>/dev/null)"
elif [ "${mem_kb:-0}" -le 17000000 ]; then warn "$(tr_ "kein Swap bei $((mem_kb / 1024)) MB RAM (empfohlen: host-setup.sh --swap-gb 4)" "no swap with $((mem_kb / 1024)) MB RAM (recommended: host-setup.sh --swap-gb 4)")"
else ok "$(tr_ 'kein Swap (genug RAM)' 'no swap (enough RAM)')"; fi
# nexusd muss gehaertet bleiben und vor dem OOM-Killer geschuetzt sein 
if systemctl cat nexusd.service >/dev/null 2>&1; then
  if [ "$(systemctl show -p ProtectSystem --value nexusd.service 2>/dev/null)" = strict ]; then ok "nexusd systemd-Haertung (ProtectSystem=strict)"
  else bad "nexusd: $(tr_ 'systemd-Haertung fehlt (ProtectSystem != strict): host-setup.sh erneut ausfuehren, alte Drop-ins unter nexusd.service.d entfernen' 'systemd hardening missing (ProtectSystem != strict): re-run host-setup.sh, remove old drop-ins in nexusd.service.d')"; fi
  oom="$(systemctl show -p OOMScoreAdjust --value nexusd.service 2>/dev/null || true)"
  if [ "${oom:-0}" -le -500 ] 2>/dev/null; then ok "nexusd OOMScoreAdjust=$oom"; else warn "nexusd OOMScoreAdjust=${oom:-0} ($(tr_ 'erwartet <= -500: host-setup.sh erneut ausfuehren' 'expected <= -500: re-run host-setup.sh'))"; fi
  # Altlast des entfernten System-Terminals: seine Einheit darf nicht mehr da sein
  if systemctl cat opennexus-hostshell.socket >/dev/null 2>&1; then bad "$(tr_ 'veraltete Einheit opennexus-hostshell.socket (System-Terminal entfernt): host-setup.sh erneut ausfuehren' 'obsolete unit opennexus-hostshell.socket (system terminal removed): re-run host-setup.sh')"; fi
  [ ! -e /etc/systemd/system/nexusd.service.d/host-shell.conf ] || bad "$(tr_ 'veraltetes Drop-in nexusd.service.d/host-shell.conf schaltet die Haertung ab: entfernen (host-setup.sh erneut ausfuehren)' 'obsolete drop-in nexusd.service.d/host-shell.conf disables hardening: remove it (re-run host-setup.sh)')"
fi
# Platten: Wurzel, Incus-Pool-Datei und Journal duerfen nicht volllaufen
root_use="$(df -P / 2>/dev/null | awk 'NR==2 {gsub("%",""); print $5}')"
if [ -n "${root_use:-}" ]; then
  if [ "$root_use" -ge 95 ]; then bad "$(tr_ "Wurzel-Dateisystem zu ${root_use}% voll" "root filesystem ${root_use}% full")"
  elif [ "$root_use" -ge 85 ]; then warn "$(tr_ "Wurzel-Dateisystem zu ${root_use}% voll" "root filesystem ${root_use}% full")"
  else ok "$(tr_ "Wurzel-Dateisystem ${root_use}% belegt" "root filesystem ${root_use}% used")"; fi
fi
if have journalctl; then
  j="$(journalctl --disk-usage 2>/dev/null | grep -oE '[0-9.]+[KMGT]' | tail -1 || true)"
  [ -n "$j" ] && ok "Journal $j ($(tr_ 'Grenze: /etc/systemd/journald.conf.d/10-opennexus.conf' 'limit: /etc/systemd/journald.conf.d/10-opennexus.conf'))"
  [ -f /etc/systemd/journald.conf.d/10-opennexus.conf ] || warn "$(tr_ 'keine journald-Grenze (host-setup.sh erneut ausfuehren)' 'no journald size limit (re-run host-setup.sh)')"
fi
if have incus && incus storage show default >/dev/null 2>&1; then
  pool_line="$(incus storage info default 2>/dev/null | awk '/space used:|total space:/ {print $NF}' | paste -sd' ' || true)"
  [ -z "$pool_line" ] || ok "Incus-Pool default: $(tr_ 'belegt/gesamt' 'used/total') $pool_line"
fi
# OCI-Images: nexusd laedt nur in ein Volume MIT Quota (storage.images_volume, BC-06; host-setup.sh legt es an)
if have incus; then
  iv="$(incus config show 2>/dev/null | sed -n "s/^[[:space:]]*storage\.images_volume:[[:space:]]*//p" | tr -d "'\"" | sed -n 1p)"
  if [ -z "$iv" ]; then
    bad "$(tr_ 'Container-Images koennen nicht geladen werden: storage.images_volume ist nicht gesetzt (host-setup.sh erneut ausfuehren)' 'container images cannot be pulled: storage.images_volume is not set (re-run host-setup.sh)')"
  else
    iq="$(incus storage volume get "${iv%%/*}" "${iv#*/}" size 2>/dev/null || true)"
    case "$iq" in
      ''|0|0B*) bad "$(tr_ "Container-Images koennen nicht geladen werden: Image-Volume $iv hat kein Quota (incus storage volume set ${iv%%/*} ${iv#*/} size=<n>GiB)" "container images cannot be pulled: images volume $iv has no quota (incus storage volume set ${iv%%/*} ${iv#*/} size=<n>GiB)")" ;;
      *) ok "$(tr_ "Image-Volume $iv, Quota $iq" "images volume $iv, quota $iq")" ;;
    esac
  fi
fi

head_ "$(tr_ '== nexusd ==' '== nexusd ==')"
# Unix-Socket ist der Weg (HP-05); TCP 127.0.0.1:7710 gibt es nur mit host-setup.sh --nexusd-tcp (Dev-Stack) und wird dann zusaetzlich gemeldet
if have curl && [ -S /run/nexusd/nexusd.sock ] && curl -fsS --max-time 5 --unix-socket /run/nexusd/nexusd.sock http://localhost/v1/health >/dev/null 2>&1; then ok "nexusd /v1/health (Unix-Socket)"
  if curl -fsS --max-time 2 http://127.0.0.1:7710/v1/health >/dev/null 2>&1; then warn "$(tr_ 'nexusd lauscht zusaetzlich auf TCP 127.0.0.1:7710 (--nexusd-tcp, nur fuer den Dev-Stack gedacht)' 'nexusd also listens on TCP 127.0.0.1:7710 (--nexusd-tcp, meant for the dev stack only)')"; fi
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
