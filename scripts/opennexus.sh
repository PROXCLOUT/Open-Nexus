#!/usr/bin/env bash
# OpenNexus OS - ein Befehl fuer den Betrieb des Hosts.   sudo opennexus help
#
#   opennexus status [--quiet]                      Selbstpruefung (wie opennexus-status)
#   opennexus logs [nexusd|relay|panel|cloudflared|incus|dev|cell <name>] [-f] [-n <zeilen>]
#   opennexus restart [nexusd|relay|cloudflared|panel|all]
#   opennexus update nexusd --from <datei|verzeichnis|tar.gz> [--sha256 <hex>] [--no-restart]
#   opennexus update nexusd --rollback              vorheriges nexusd wieder einspielen
#   opennexus update panel --release <tar.gz> --pubkey <pem> [--dry-run]
#   opennexus diag                                  Diagnose-Buendel nach /root/opennexus-diag-<zeit>.tar.gz (ohne Geheimnisse)
#   opennexus approver add|list|remove ...          Genehmiger (zweite Signatur) mit den richtigen Pfaden
#   opennexus images approve|revoke|list ...        freigegebene Container-Images dieses Servers (BC-04, ADR-0028)
#   opennexus stacks approve|revoke|list ...        freigegebene Compose-Stacks dieses Servers (ADR-0030)
#   opennexus node rekey | panel-address [--set IP,..] Worker: neuer Schluessel / neue Adresse des Hauptservers (ADR-0029)
#   opennexus cell exec <name> [-- befehl...]       Shell in einer Zelle
#   opennexus ssh password status|on|off            SSH-Passwort-Anmeldung (Standard AN; off nur mit authorized_keys)
#   opennexus ssh kex status|classic-on|classic-off SSH-Kex: Standard nur PQ-Hybrid; classic-on erlaubt zusaetzlich curve25519 (z. B. Windows-OpenSSH)
#   opennexus backup now                            Sicherung sofort starten (Control Plane in p-panel)
#   opennexus version
#   opennexus completion                            gibt die Bash-Vervollstaendigung aus
#
# Globale Option: --dry-run zeigt jeden Befehl nur an (kein root noetig). Privilegierte Unterbefehle verlangen root.
# Konfiguration: /etc/opennexus/opennexus.env (schreibt scripts/host-setup.sh). Doku: docs/betrieb/opennexus-befehl.md
set -uo pipefail

ENV_FILE="${OPENNEXUS_ENV:-/etc/opennexus/opennexus.env}"
# Voreinstellungen des OS-Images (/usr/lib/opennexus/opennexus.env), dann die Datei des Hosts (host-setup.sh schreibt sie)
# shellcheck disable=SC1091
[ -r /usr/lib/opennexus/opennexus.env ] && [ -z "${OPENNEXUS_ENV:-}" ] && . /usr/lib/opennexus/opennexus.env
# shellcheck disable=SC1090
[ -r "$ENV_FILE" ] && . "$ENV_FILE"
LIBEXEC="${OPENNEXUS_LIBEXEC:-/usr/local/libexec/opennexus}"
STATE_DIR="${OPENNEXUS_STATE_DIR:-/var/lib/opennexus/nexusd}"
APPROVERS="${OPENNEXUS_APPROVERS:-/etc/opennexus/approvers.json}"
APPROVED_IMAGES="${OPENNEXUS_APPROVED_IMAGES:-/etc/opennexus/approved-images}"
APPROVED_STACKS="${OPENNEXUS_APPROVED_STACKS:-/etc/opennexus/approved-stacks}"
LOGIN_ORIGIN="${OPENNEXUS_LOGIN_ORIGIN:-}"
NEXUSD_PORT="${OPENNEXUS_NEXUSD_PORT:-}"   # leer = nur Unix-Socket (HP-05); gesetzt nur mit host-setup.sh --nexusd-tcp
INSTALL_ROOT="${OPENNEXUS_INSTALL_ROOT:-/opt/opennexus-os}"
DIAG_DIR="${OPENNEXUS_DIAG_DIR:-/root}"
# Anmelde-Herkunft: sonst aus nexusd.env (OS-Image: opennexus-firstboot schreibt sie dorthin)
if [ -z "$LOGIN_ORIGIN" ] && [ -r /etc/opennexus/nexusd.env ]; then LOGIN_ORIGIN="$(sed -n 's/^NEXUSD_LOGIN_ORIGIN=//p' /etc/opennexus/nexusd.env | head -1)"; fi
SELF_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

DRY=0
die()  { printf 'opennexus: %s\n' "$*" >&2; exit 1; }
note() { printf '%s\n' "$*"; }
have() { command -v "$1" >/dev/null 2>&1; }
# run <befehl...>: zeigt den Befehl im Trockenlauf, sonst fuehrt er ihn aus (nie ueber eine Shell-Zeichenkette)
run() {
  if [ "$DRY" = 1 ]; then printf '+ %s\n' "$*"; return 0; fi
  "$@"
}
need_root() { [ "$DRY" = 1 ] || [ "$(id -u)" = 0 ] || die "als root ausfuehren: sudo opennexus $SUB ..."; }

# Zellen- und Einheitsnamen: nur Buchstaben, Ziffern, Bindestrich (kein Argument erreicht je eine Shell)
valid_name() { [[ "$1" =~ ^[A-Za-z0-9][A-Za-z0-9-]{0,62}$ ]]; }

repo_dir() {
  # Verzeichnis mit scripts/ (Release unter /opt/opennexus-os/current, sonst der bei host-setup erfasste Pfad, sonst dieses Repo)
  local d
  for d in "$INSTALL_ROOT/current" "${OPENNEXUS_REPO:-}" "$SELF_DIR/.."; do
    [ -n "$d" ] && [ -f "$d/scripts/opennexus-status.sh" ] && { (cd "$d" && pwd); return 0; }
  done
  return 1
}

usage() { sed -n '2,23p' "${BASH_SOURCE[0]}" | sed 's/^# \{0,1\}//'; }

# ---------------------------------------------------------------- version
cmd_version() {
  local repo ver="?" nx="-" relay="-" panel="-"
  if repo="$(repo_dir)"; then [ -f "$repo/VERSION" ] && ver="$(tr -d '[:space:]' <"$repo/VERSION")"; fi
  [ -x "$LIBEXEC/nexusd" ] && nx="$("$LIBEXEC/nexusd" version 2>/dev/null | awk '{print $2}') sha256:$(sha256sum "$LIBEXEC/nexusd" | cut -c1-12) ($(date -r "$LIBEXEC/nexusd" +%F 2>/dev/null))"
  [ -x "$LIBEXEC/nexus-relay" ] && relay="$(sha256sum "$LIBEXEC/nexus-relay" | cut -c1-12)"
  if have incus && [ "$DRY" = 0 ] && [ "$(id -u)" = 0 ]; then
    panel="$(incus exec p-panel -- readlink /opt/opennexus-panel/current 2>/dev/null | xargs -r basename || true)"; panel="${panel:--}"
  fi
  printf 'opennexus  %s\nnexusd     %s\nrelay      %s\npanel      %s\nincus      %s\n' "$ver" "$nx" "$relay" "$panel" "$(incus --version 2>/dev/null || echo -)"
}

# ---------------------------------------------------------------- status
cmd_status() {
  local s=""
  for s in /usr/local/sbin/opennexus-status "$(repo_dir 2>/dev/null)/scripts/opennexus-status.sh"; do [ -x "$s" ] || [ -f "$s" ] && break; s=""; done
  [ -n "$s" ] || die "opennexus-status nicht gefunden"
  run bash "$s" "$@"
}

# ---------------------------------------------------------------- logs
cmd_logs() {
  local target=nexusd follow=() lines=200 cell=""
  while [ $# -gt 0 ]; do
    case "$1" in
      -f|--follow) follow=(-f) ;;
      -n) lines="${2:?-n braucht eine Zahl}"; shift ;;
      nexusd|relay|panel|cloudflared|incus|dev) target="$1" ;;
      cell) target=cell; cell="${2:?cell braucht einen Namen}"; shift ;;
      *) die "logs: unbekanntes Ziel/Option: $1" ;;
    esac
    shift
  done
  case "$lines" in ''|*[!0-9]*) die "-n: Zahl erwartet" ;; esac
  case "$target" in
    nexusd) run journalctl -u nexusd -n "$lines" --no-pager "${follow[@]}" ;;
    relay) run journalctl -u nexus-relay -n "$lines" --no-pager "${follow[@]}" ;;
    cloudflared) run journalctl -u cloudflared -n "$lines" --no-pager "${follow[@]}" ;;
    incus) run journalctl -u incus -n "$lines" --no-pager "${follow[@]}" ;;
    dev) run journalctl -u opennexus-dev -n "$lines" --no-pager "${follow[@]}" ;;
    panel) run incus exec p-panel -- journalctl -u opennexus-worker -u php8.4-fpm -u caddy -n "$lines" --no-pager "${follow[@]}" ;;
    cell) valid_name "$cell" || die "ungueltiger Zellenname: $cell"
      run incus exec "$cell" -- journalctl -n "$lines" --no-pager "${follow[@]}" ;;
  esac
}

# ---------------------------------------------------------------- restart
cmd_restart() {
  local what="${1:-all}"
  case "$what" in
    nexusd) run systemctl restart nexusd.service ;;
    relay) run systemctl restart nexus-relay.service ;;
    cloudflared) run systemctl restart cloudflared.service ;;
    panel) run incus exec p-panel -- systemctl restart php8.4-fpm opennexus-worker.service ;;
    all) run systemctl restart nexusd.service
      systemctl cat nexus-relay.service >/dev/null 2>&1 && run systemctl restart nexus-relay.service
      [ -s /etc/cloudflared/token ] && run systemctl restart cloudflared.service
      run incus exec p-panel -- systemctl restart php8.4-fpm opennexus-worker.service || true ;;
    *) die "restart: nexusd | relay | cloudflared | panel | all" ;;
  esac
}

# ---------------------------------------------------------------- update
# expected_sha <datei> <ausdruck|""> -> druckt den erwarteten SHA-256 (Option, Seitendatei <datei>.sha256, SHA256SUMS im selben Verzeichnis)
expected_sha() {
  local f="$1" given="$2" dir base sum
  dir="$(dirname "$f")"; base="$(basename "$f")"
  if [ -n "$given" ]; then printf '%s' "$given"; return 0; fi
  if [ -f "$f.sha256" ]; then awk '{print $1; exit}' "$f.sha256"; return 0; fi
  if [ -f "$dir/SHA256SUMS" ]; then sum="$(awk -v b="$base" '$2==b || $2=="*"b {print $1; exit}' "$dir/SHA256SUMS")"; [ -n "$sum" ] && { printf '%s' "$sum"; return 0; }; fi
  return 1
}

verify_sha() { # datei erwartet
  local got; got="$(sha256sum "$1" | awk '{print $1}')"
  [ "$got" = "$2" ] || die "SHA-256 stimmt nicht: erwartet $2, gefunden $got ($1). Nichts installiert."
  note "SHA-256 ok: ${got:0:16}... ($(basename "$1"))"
}

is_elf() { [ "$(head -c4 "$1" 2>/dev/null | od -An -tx1 | tr -d ' \n')" = 7f454c46 ]; }

health_wait() {
  local i
  for i in $(seq 1 30); do
    [ -z "$NEXUSD_PORT" ] || ! curl -fsS --max-time 2 "http://127.0.0.1:$NEXUSD_PORT/v1/health" >/dev/null 2>&1 || return 0
    [ -S /run/nexusd/nexusd.sock ] && curl -fsS --max-time 2 --unix-socket /run/nexusd/nexusd.sock http://localhost/v1/health >/dev/null 2>&1 && return 0
    sleep 1
  done
  return 1
}

update_nexusd() {
  local from="" sha="" restart=1 rollback=0
  while [ $# -gt 0 ]; do
    case "$1" in
      --from) from="${2:?--from braucht einen Pfad}"; shift ;;
      --sha256) sha="${2:?--sha256 braucht einen Hex-Wert}"; shift ;;
      --no-restart) restart=0 ;;
      --rollback) rollback=1 ;;
      *) die "update nexusd: unbekannte Option: $1" ;;
    esac
    shift
  done
  if [ "$rollback" = 1 ]; then
    [ -f "$LIBEXEC/nexusd.prev" ] || [ "$DRY" = 1 ] || die "kein vorheriges nexusd ($LIBEXEC/nexusd.prev)"
    run install -m 0755 -o root -g root "$LIBEXEC/nexusd.prev" "$LIBEXEC/nexusd"
    run systemctl restart nexusd.service
    return 0
  fi
  if [ "${OPENNEXUS_IMAGE:-0}" = 1 ] && [ "$DRY" = 0 ]; then die "OS-Image: /usr ist schreibgeschuetzt (dm-verity). nexusd kommt mit dem naechsten Image-Update: systemd-sysupdate update"; fi
  [ -n "$from" ] || die "update nexusd: --from <datei|verzeichnis|tar.gz> fehlt"
  [ -z "$sha" ] || [[ "$sha" =~ ^[0-9a-f]{64}$ ]] || die "--sha256: 64 Hex-Zeichen erwartet"
  local work bin relay="" tmp
  work="$(mktemp -d /tmp/opennexus-update.XXXXXX)" || die "kein Arbeitsverzeichnis"
  chmod 0700 "$work"; trap 'rm -rf "$work"' RETURN
  [ -d "$from" ] && from="$from/nexusd"
  [ -f "$from" ] || die "nicht gefunden: $from"
  local want
  want="$(expected_sha "$from" "$sha")" || die "keine Pruefsumme: --sha256 <hex> angeben oder <datei>.sha256 / SHA256SUMS daneben legen"
  verify_sha "$from" "$want"
  case "$from" in
    *.tar.gz|*.tgz)
      tar -xzf "$from" -C "$work" || die "Archiv nicht lesbar"
      bin="$(find "$work" -path '*/components/nexusd/bin/nexusd' -type f | head -1)"
      relay="$(find "$work" -path '*/components/nexusd/bin/nexus-relay' -type f | head -1)"
      [ -n "$bin" ] || die "im Archiv fehlt components/nexusd/bin/nexusd" ;;
    *) bin="$from" ;;
  esac
  is_elf "$bin" || die "$bin ist keine ausfuehrbare Linux-Datei (ELF)"
  if cmp -s "$bin" "$LIBEXEC/nexusd" 2>/dev/null; then note "nexusd ist schon aktuell (gleiche Datei)."; return 0; fi
  need_root
  [ ! -f "$LIBEXEC/nexusd" ] || run cp -p "$LIBEXEC/nexusd" "$LIBEXEC/nexusd.prev"
  tmp="$LIBEXEC/.nexusd.new"
  run install -m 0755 -o root -g root "$bin" "$tmp"
  run mv -f "$tmp" "$LIBEXEC/nexusd"
  if [ -n "$relay" ] && is_elf "$relay" && ! cmp -s "$relay" "$LIBEXEC/nexus-relay" 2>/dev/null; then
    run install -m 0755 -o root -g root "$relay" "$LIBEXEC/.nexus-relay.new"
    run mv -f "$LIBEXEC/.nexus-relay.new" "$LIBEXEC/nexus-relay"
    [ "$restart" = 0 ] || run systemctl restart nexus-relay.service
  fi
  if [ "$restart" = 1 ]; then
    run systemctl restart nexusd.service
    if [ "$DRY" = 0 ] && ! health_wait; then
      note "nexusd antwortet nach dem Neustart nicht: spiele das vorherige Binary wieder ein."
      if [ -f "$LIBEXEC/nexusd.prev" ]; then install -m 0755 -o root -g root "$LIBEXEC/nexusd.prev" "$LIBEXEC/nexusd"; systemctl restart nexusd.service; fi
      die "Update zurueckgerollt (journalctl -u nexusd)"
    fi
    note "nexusd aktualisiert und gesund."
  else
    note "nexusd installiert, NICHT neu gestartet: sudo systemctl restart nexusd"
  fi
}

update_panel() {
  local repo; repo="$(repo_dir)" || die "scripts/ nicht gefunden (OPENNEXUS_REPO / $INSTALL_ROOT/current)"
  [ -f "$repo/scripts/update-panel.sh" ] || die "$repo/scripts/update-panel.sh fehlt"
  # update-panel.sh kennt --dry-run selbst: im Trockenlauf von opennexus wird nur der Aufruf gezeigt
  run bash "$repo/scripts/update-panel.sh" "$@"
}

cmd_update() {
  local what="${1:-}"; [ $# -gt 0 ] && shift
  case "$what" in
    nexusd) update_nexusd "$@" ;;
    panel) update_panel "$@" ;;
    *) die "update: nexusd | panel (opennexus help)" ;;
  esac
}

# ---------------------------------------------------------------- diag
# redact: entfernt Geheimnisse aus Text auf stdin (Schluessel=Wert, Bearer, JWT, lange Token, PEM-Bloecke, Pfad-Token der Edge)
redact() {
  sed -E \
    -e '/-----BEGIN [A-Z ]*PRIVATE KEY-----/,/-----END [A-Z ]*PRIVATE KEY-----/c\[PRIVATE KEY ENTFERNT]' \
    -e 's#([Bb]earer|[Bb]asic) +[A-Za-z0-9._~+/=-]+#\1 [ENTFERNT]#g' \
    -e 's#(([Pp]ass(word|wd)?|[Ss]ecret|[Tt]oken|[Aa]pi[_-]?[Kk]ey|[Aa]uthorization|[Cc]ookie|[Ss]ignature|[Cc]redential|APP_SECRET|DSN|NEXUSD_KEY)[A-Za-z0-9_.-]*)("?[ ]*[=:][ ]*"?)[^ ",;&]+#\1\4[ENTFERNT]#g' \
    -e 's#eyJ[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]{8,}\.[A-Za-z0-9_-]*#[JWT ENTFERNT]#g' \
    -e 's#(--token[= ]+)[^ ]+#\1[ENTFERNT]#g' \
    -e 's#://([^/:@ ]+):[^@ /]+@#://\1:[ENTFERNT]@#g' \
    -e 's#/(dbadmin|webmail|session|t)/[A-Za-z0-9_-]{16,}#/\1/[ENTFERNT]#g' \
    -e 's#\b[A-Fa-f0-9]{40,}\b#[HEX ENTFERNT]#g' \
    -e 's#\b[A-Za-z0-9+/_-]{48,}={0,2}#[LANG ENTFERNT]#g'
}

# sec <datei> <titel> <befehl...>: Ausgabe (stdout+stderr, redigiert) an die Datei anhaengen
sec() {
  local file="$1" title="$2"; shift 2
  { printf '\n### %s\n' "$title"; "$@" 2>&1 | redact; } >>"$file" 2>&1 || true
}

cmd_diag() {
  need_root
  local ts out work
  ts="$(date +%Y%m%d-%H%M%S)"
  out="$DIAG_DIR/opennexus-diag-$ts.tar.gz"
  if [ "$DRY" = 1 ]; then
    note "+ sammle: Versionen, Einheitszustaende, Journale (je 300 Zeilen, redigiert), Edge-Routen (nur Hosts), nft-Zusammenfassung, incus list, Speicher/Pool"
    note "+ schreibe $out (Modus 0600, ohne Geheimnisse)"
    return 0
  fi
  work="$(mktemp -d /tmp/opennexus-diag.XXXXXX)"; chmod 0700 "$work"; trap 'rm -rf "$work"' RETURN
  local d="$work/opennexus-diag-$ts"; mkdir -p "$d"
  local f
  f="$d/versions.txt"
  sec "$f" "opennexus version" cmd_version
  sec "$f" "uname" uname -a
  sec "$f" "os-release" cat /etc/os-release
  sec "$f" "incus" incus --version
  sec "$f" "uptime/load" uptime
  f="$d/units.txt"
  local u
  for u in nexusd nexus-relay cloudflared incus incus-startup opennexus-host-firewall opennexus-cell-firewall opennexus-dev; do
    sec "$f" "$u" bash -c "echo is-active: \$(systemctl is-active $u.service 2>/dev/null || systemctl is-active $u 2>/dev/null); echo is-enabled: \$(systemctl is-enabled $u 2>/dev/null); systemctl show -p Restart,NRestarts,ActiveEnterTimestamp,MemoryCurrent,OOMScoreAdjust,ProtectSystem $u 2>/dev/null"
  done
  sec "$f" "failed units" systemctl --failed --no-legend --no-pager
  f="$d/journals.txt"
  for u in nexusd nexus-relay cloudflared incus opennexus-dev; do
    sec "$f" "journal $u (letzte 300 Zeilen)" journalctl -u "$u*" -n 300 --no-pager -o short-iso
  done
  sec "$f" "Kernel: OOM/Fehler" bash -c "journalctl -k -p err -n 100 --no-pager -o short-iso; dmesg 2>/dev/null | grep -i 'out of memory\\|oom-kill' | tail -20"
  f="$d/edge.txt"
  if have incus && incus info p-edge >/dev/null 2>&1; then
    if have jq; then
      sec "$f" "Edge-Routen (nur @id und Hosts)" bash -c "incus exec p-edge -- curl -fsS --max-time 5 http://127.0.0.1:2019/config/apps/http/servers/nexus/routes | jq -c '.[] | {id: .[\"@id\"], host: (.match[0].host // null)}'"
    else
      sec "$f" "Edge-Routen (Anzahl)" bash -c "incus exec p-edge -- curl -fsS --max-time 5 http://127.0.0.1:2019/config/apps/http/servers/nexus/routes | grep -o '\"@id\"' | wc -l"
    fi
  else
    echo "p-edge nicht vorhanden" >"$f"
  fi
  f="$d/network.txt"
  if have nft; then
    sec "$f" "nft Tabellen" nft list tables
    sec "$f" "nft Regeln je Tabelle (Anzahl)" bash -c 'for t in $(nft list tables | awk "{print \$2\" \"\$3}" | tr " " "~"); do fam="${t%%~*}"; name="${t##*~}"; echo "$fam $name: $(nft list table "$fam" "$name" | grep -c -E "^\s+(ip|tcp|udp|iif|oif|ct|meta|counter|jump|accept|drop|reject|return|log)")"; done'
  fi
  sec "$f" "lauschende Ports" ss -tlnH
  f="$d/cells.txt"
  if have incus; then
    sec "$f" "incus list" incus list --format table -c ns4tSm
    sec "$f" "incus storage" incus storage list --format table
    sec "$f" "incus storage info default" incus storage info default
  fi
  f="$d/resources.txt"
  sec "$f" "Speicher" free -m
  sec "$f" "Swap" swapon --show
  sec "$f" "Platten" df -hT -x tmpfs -x devtmpfs -x overlay
  sec "$f" "inodes" df -i -x tmpfs -x devtmpfs -x overlay
  sec "$f" "sysctl (opennexus)" bash -c "sysctl fs.inotify.max_user_watches fs.inotify.max_user_instances vm.max_map_count vm.swappiness net.ipv4.ip_forward"
  sec "$f" "Journal-Groesse" journalctl --disk-usage
  sec "$f" "groesste Verzeichnisse unter /var/lib/opennexus" bash -c "du -xh --max-depth=2 /var/lib/opennexus 2>/dev/null | sort -rh | head -15"
  sec "$f" "Top-Prozesse (Speicher)" bash -c "ps -eo pid,user:12,rss,pmem,comm --sort=-rss | head -15"
  sec "$f" "nexusd health" bash -c "curl -fsS --max-time 5 --unix-socket /run/nexusd/nexusd.sock http://localhost/v1/health"
  sec "$f" "opennexus status" bash -c "$(repo_dir 2>/dev/null)/scripts/opennexus-status.sh --no-color 2>&1 || /usr/local/sbin/opennexus-status --no-color 2>&1"
  # Sicherheitsnetz: bleibt trotz Redaktion etwas Geheimnisaehnliches, wird die Zeile entfernt und gezaehlt
  local leaks=0
  while IFS= read -r file; do
    n="$(grep -c -E '(PRIVATE KEY|[Bb]earer [A-Za-z0-9._~+/=-]{20,}|eyJ[A-Za-z0-9_-]{20,}\.)' "$file" || true)"
    if [ "${n:-0}" -gt 0 ]; then leaks=$((leaks + n)); sed -i -E '/(PRIVATE KEY|[Bb]earer [A-Za-z0-9._~+\/=-]{20,}|eyJ[A-Za-z0-9_-]{20,}\.)/d' "$file"; fi
  done < <(find "$d" -type f)
  [ "$leaks" = 0 ] || note "Hinweis: $leaks verdaechtige Zeile(n) wurden zusaetzlich entfernt."
  printf 'Erzeugt von opennexus diag am %s. Enthaelt KEINE Schluessel, Tokens, Passwoerter, Zustandsverzeichnisse oder Aufzeichnungen; Journale sind redigiert.\n' "$(date -Is)" >"$d/README.txt"
  ( umask 077; tar -C "$work" -czf "$out" "opennexus-diag-$ts" ) || die "Buendel konnte nicht geschrieben werden"
  chmod 0600 "$out"
  note "Diagnose-Buendel: $out ($(du -h "$out" | cut -f1))"
  note "Vor dem Weitergeben kurz ansehen: tar -tzf $out; tar -xzOf $out | less"
}

# ---------------------------------------------------------------- approver
cmd_approver() {
  local sub="${1:-}"; [ $# -gt 0 ] && shift
  case "$sub" in add|list|remove) ;; *) die "approver: add | list | remove  (weitere Optionen wie bei: nexusd approver add --help)" ;; esac
  need_root
  local args=(approver "$sub" --approvers "$APPROVERS" --state-dir "$STATE_DIR")
  if [ "$sub" = add ] && [ -n "$LOGIN_ORIGIN" ]; then args+=(--login-origin "$LOGIN_ORIGIN"); fi
  run "$LIBEXEC/nexusd" "${args[@]}" "$@"
}

# ---------------------------------------------------------------- images (BC-04)
# Die Freigabeliste ist der eigene Vertrauensanker dieses Servers: nur root schreibt sie (nexusd und die Control Plane nur lesen).
cmd_images() {
  local sub="${1:-}"; [ $# -gt 0 ] && shift
  case "$sub" in approve|revoke|list) ;; *) die "images: approve <registry/name@sha256:...> | revoke <registry/name@sha256:...> | list" ;; esac
  [ "$sub" = list ] || need_root
  run "$LIBEXEC/nexusd" images "$sub" --file "$APPROVED_IMAGES" --state-dir "$STATE_DIR" "$@"
}

# ---------------------------------------------------------------- stacks (ADR-0030)
# Freigabe eigener Compose-Stacks: wie images ein Vertrauensanker nur dieses Servers. Den Fingerabdruck des Deploy-Keys liest nexusd
# selbst aus der Schluesseldatei des Servers (unter dem Zustandsverzeichnis), nie aus dem Panel.
cmd_stacks() {
  local sub="${1:-}"; [ $# -gt 0 ] && shift
  case "$sub" in approve|revoke|list) ;; *) die "stacks: approve <stackId> --repo <ssh://git@github.com/...> --ref <regel> | revoke <stackId> | list" ;; esac
  [ "$sub" = list ] || need_root
  run "$LIBEXEC/nexusd" stacks "$sub" --file "$APPROVED_STACKS" --keys-dir "$STATE_DIR/stacks" --state-dir "$STATE_DIR" "$@"
}

# ---------------------------------------------------------------- node (Worker, ADR-0029 MN-31)
# Nur an der Konsole des Workers: neuer Schluessel und neue Adresse des Hauptservers haben keinen Fernweg.
WORKER_PANEL_NFT="${OPENNEXUS_WORKER_PANEL_NFT:-/etc/opennexus/worker-panel.nft}"
cmd_node() {
  local sub="${1:-}"; [ $# -gt 0 ] && shift
  case "$sub" in
    rekey)
      need_root
      run "$LIBEXEC/nexusd" node rekey --state-dir "$STATE_DIR" || die "rekey fehlgeschlagen"
      run systemctl restart nexusd.service
      note "Jetzt im Panel beim Server \"Neuen Schluessel uebernehmen\" waehlen und den neuen Fingerabdruck vor der Aufnahme vergleichen." ;;
    panel-address)
      if [ $# -eq 0 ]; then run "$LIBEXEC/nexusd" node panel-address --state-dir "$STATE_DIR"; return; fi
      [ "${1:-}" = --set ] && [ -n "${2:-}" ] || die "node panel-address [--set <IP>[,<IP>]]"
      need_root
      local out a w4="" w6=""
      if [ "$DRY" = 1 ]; then
        run "$LIBEXEC/nexusd" node panel-address --state-dir "$STATE_DIR" --set "$2"
        out="${2//,/$'\n'}"
      else
        out="$("$LIBEXEC/nexusd" node panel-address --state-dir "$STATE_DIR" --set "$2")" || die "Adressen abgelehnt"
      fi
      # nexusd hat die Adressen geprueft (IP-Literale); hier nur nach Familie sortieren
      while IFS= read -r a; do
        case "$a" in *:*) w6="${w6:+$w6, }$a" ;; ?*) w4="${w4:+$w4, }$a" ;; esac
      done <<<"$out"
      local body
      body="$(printf '# Von `opennexus node panel-address` erzeugt: wer Port 7701 erreichen darf (ADR-0029).\nflush set inet opennexus_host worker_panel4\nflush set inet opennexus_host worker_panel6\n')"
      [ -z "$w4" ] || body="$body"$'\n'"add element inet opennexus_host worker_panel4 { $w4 }"
      [ -z "$w6" ] || body="$body"$'\n'"add element inet opennexus_host worker_panel6 { $w6 }"
      if [ "$DRY" = 1 ]; then printf '+ schreibe %s:\n%s\n' "$WORKER_PANEL_NFT" "$body"; else printf '%s\n' "$body" >"$WORKER_PANEL_NFT.tmp" && mv "$WORKER_PANEL_NFT.tmp" "$WORKER_PANEL_NFT"; fi
      run /usr/sbin/nft -f "$WORKER_PANEL_NFT"
      note "Port 7701 erreichen jetzt nur: ${out//$'\n'/ }" ;;
    *) die "node: rekey | panel-address [--set <IP>[,<IP>]]" ;;
  esac
}

# ---------------------------------------------------------------- cell
cmd_cell() {
  local sub="${1:-}"; [ $# -gt 0 ] && shift
  [ "$sub" = exec ] || die "cell: exec <name> [-- befehl...]"
  local name="${1:?cell exec braucht einen Zellennamen}"; shift
  valid_name "$name" || die "ungueltiger Zellenname: $name"
  need_root
  [ "${1:-}" != -- ] || shift
  have logger && [ "$DRY" = 0 ] && logger -t opennexus "cell exec $name (Benutzer ${SUDO_USER:-root})"
  if [ $# -gt 0 ]; then run incus exec "$name" -- "$@"
  elif [ "$DRY" = 1 ]; then run incus exec "$name" -- bash -l
  else incus exec "$name" -- bash -l || incus exec "$name" -- sh -l; fi
}

# ---------------------------------------------------------------- ssh password
SSH_DIR="${OPENNEXUS_SSHD_DIR:-/etc/ssh/sshd_config.d}"
SSH_PW_DROPIN="$SSH_DIR/01-opennexus-password.conf"
SSH_HARDEN_DROPIN="$SSH_DIR/00-opennexus-hardening.conf"
SSH_KEX_DROPIN="$SSH_DIR/00-opennexus-classic-kex.conf"

load_sshpw() {
  local f d
  for f in "$SELF_DIR/lib/sshpw.sh" /usr/local/lib/opennexus/sshpw.sh /usr/lib/opennexus/sshpw.sh; do
    # shellcheck disable=SC1090
    [ -r "$f" ] && { . "$f"; SSHPW_DROPIN="$SSH_PW_DROPIN"; return 0; }
  done
  if d="$(repo_dir)" && [ -r "$d/scripts/lib/sshpw.sh" ]; then . "$d/scripts/lib/sshpw.sh"; SSHPW_DROPIN="$SSH_PW_DROPIN"; return 0; fi
  die "scripts/lib/sshpw.sh nicht gefunden (host-setup.sh erneut ausfuehren)"
}

ssh_reload() {
  if [ "$DRY" = 1 ]; then printf '+ systemctl reload ssh.service (oder sshd.service)\n'; return 0; fi
  systemctl reload ssh.service 2>/dev/null || systemctl reload sshd.service 2>/dev/null || note "WARNUNG: sshd konnte nicht neu geladen werden (systemctl reload ssh): die Aenderung gilt erst nach dem naechsten Laden."
}

cmd_ssh() {
  local what="${1:-}"
  case "$what" in
    password) shift; cmd_ssh_password "$@" ;;
    kex) shift; cmd_ssh_kex "$@" ;;
    *) die "ssh: password status|on|off  |  kex status|classic-on|classic-off" ;;
  esac
}

load_sshkex() {
  local f d
  for f in "$SELF_DIR/lib/sshkex.sh" /usr/local/lib/opennexus/sshkex.sh /usr/lib/opennexus/sshkex.sh; do
    # shellcheck disable=SC1090
    [ -r "$f" ] && { . "$f"; SSHKEX_DROPIN="$SSH_KEX_DROPIN"; return 0; }
  done
  if d="$(repo_dir)" && [ -r "$d/scripts/lib/sshkex.sh" ]; then . "$d/scripts/lib/sshkex.sh"; SSHKEX_DROPIN="$SSH_KEX_DROPIN"; return 0; fi
  die "scripts/lib/sshkex.sh nicht gefunden (host-setup.sh erneut ausfuehren)"
}

cmd_ssh_kex() {
  local act="${1:-}"
  load_sshkex
  case "$act" in
    status)
      if have sshd || [ -x /usr/sbin/sshd ]; then
        if [ "$(id -u)" = 0 ] || [ "$DRY" = 1 ]; then run /usr/sbin/sshd -T 2>/dev/null | grep -E '^kexalgorithms' || true
        else note "(wirksame Werte: sudo opennexus ssh kex status)"; fi
      else note "sshd nicht installiert"; fi
      local f
      for f in "$SSH_HARDEN_DROPIN" "$SSH_KEX_DROPIN"; do
        if [ -f "$f" ]; then note "Drop-in vorhanden: $f"; else note "Drop-in fehlt:     $f"; fi
      done
      if [ -f "$SSH_KEX_DROPIN" ]; then note "Klassischer Kex: ERLAUBT (opennexus ssh kex classic-off)"
      else note "Klassischer Kex: laut opennexus-Drop-ins nicht erlaubt (Standard: nur PQ-Hybrid; Windows-OpenSSH 9.5 hat keinen: opennexus ssh kex classic-on)"; fi ;;
    classic-on)
      need_root
      if [ "$DRY" = 1 ]; then
        printf '+ schreibe %s:\n' "$SSH_KEX_DROPIN"; sshkex_content
        printf '+ /usr/sbin/sshd -t\n'; ssh_reload; return 0
      fi
      install -d -m 0755 "$SSH_DIR"
      local tmp existed=0 bak=""; tmp="$(mktemp)"; sshkex_content >"$tmp"
      if [ -f "$SSH_KEX_DROPIN" ]; then existed=1; bak="$(mktemp)"; cp -p "$SSH_KEX_DROPIN" "$bak"; fi
      install -m 0644 -o root -g root "$tmp" "$SSH_KEX_DROPIN"; rm -f "$tmp"
      local err; err="$(mktemp)"
      if ! /usr/sbin/sshd -t 2>"$err"; then
        if [ "$existed" = 1 ]; then install -m 0644 -o root -g root "$bak" "$SSH_KEX_DROPIN"; else rm -f "$SSH_KEX_DROPIN"; fi
        rm -f "$bak"
        local msg; msg="$(tr '\n' ' ' <"$err")"; rm -f "$err"
        die "sshd -t meldet einen Fehler ($msg): Drop-in zurueckgesetzt, nichts geaendert"
      fi
      rm -f "$err" "$bak"
      ssh_reload
      note "Klassischer Kex (curve25519) ist zusaetzlich ERLAUBT: $SSH_KEX_DROPIN. Pruefen: sudo opennexus ssh kex status"
      note "Hinweis: das ist schwaecher als PQ-only (ein heutiger Mitschnitt waere spaeter lesbar). Wieder zurueck: sudo opennexus ssh kex classic-off" ;;
    classic-off)
      need_root
      if [ "$DRY" = 1 ]; then printf '+ rm -f %s\n+ /usr/sbin/sshd -t\n' "$SSH_KEX_DROPIN"; ssh_reload; return 0; fi
      local bak=""
      if [ -f "$SSH_KEX_DROPIN" ]; then bak="$(mktemp)"; cp -p "$SSH_KEX_DROPIN" "$bak"; fi
      rm -f "$SSH_KEX_DROPIN"
      if ! /usr/sbin/sshd -t; then
        [ -z "$bak" ] || install -m 0644 -o root -g root "$bak" "$SSH_KEX_DROPIN"
        rm -f "$bak"
        die "sshd -t meldet einen Fehler: Drop-in wiederhergestellt, nichts geaendert"
      fi
      rm -f "$bak"
      ssh_reload
      note "Klassischer Kex: Drop-in entfernt, es gilt wieder nur PQ-Hybrid. Clients ohne PQ-Kex (Windows-OpenSSH 9.5) koennen sich nicht mehr verbinden."
      note "Pruefen: sudo opennexus ssh kex status" ;;
    *) die "ssh kex: status|classic-on|classic-off" ;;
  esac
}

cmd_ssh_password() {
  local act="${1:-}"
  load_sshpw
  case "$act" in
    status)
      if have sshd || [ -x /usr/sbin/sshd ]; then
        # sshd -T braucht root (Host-Schluessel); ohne root kommt nur ein Hinweis
        if [ "$(id -u)" = 0 ] || [ "$DRY" = 1 ]; then run /usr/sbin/sshd -T 2>/dev/null | grep -E '^(passwordauthentication|kbdinteractiveauthentication|kexalgorithms)' || true
        else note "(wirksame Werte: sudo opennexus ssh password status)"; fi
      else note "sshd nicht installiert"; fi
      local f
      for f in "$SSH_HARDEN_DROPIN" "$SSH_PW_DROPIN"; do
        if [ -f "$f" ]; then note "Drop-in vorhanden: $f"; else note "Drop-in fehlt:     $f"; fi
      done
      if [ -f "$SSH_PW_DROPIN" ]; then note "Passwort-Anmeldung: AUS (opennexus ssh password on)"; else note "Passwort-Anmeldung: laut opennexus-Drop-ins unveraendert (Standard AN, ausser der Host selbst schaltet sie ab)"; fi ;;
    off)
      need_root
      local users
      if ! users="$(sshpw_key_users "${SUDO_USER:-}")"; then
        die "weder root noch ${SUDO_USER:-der aufrufende Benutzer} hat einen gueltigen Schluessel in ~/.ssh/authorized_keys: Passwort-Anmeldung wird NICHT abgeschaltet (sonst sperrst du dich aus). Erst vom eigenen Rechner: ssh-copy-id <benutzer>@<host>, dann erneut."
      fi
      if [ "$DRY" = 1 ]; then
        printf '+ schreibe %s (Schluessel vorhanden fuer: %s):\n' "$SSH_PW_DROPIN" "$users"; sshpw_content
        printf '+ /usr/sbin/sshd -t\n'; ssh_reload; return 0
      fi
      install -d -m 0755 "$SSH_DIR"
      local tmp; tmp="$(mktemp)"; sshpw_content >"$tmp"
      install -m 0644 -o root -g root "$tmp" "$SSH_PW_DROPIN"; rm -f "$tmp"
      local err; err="$(mktemp)"
      if ! /usr/sbin/sshd -t 2>"$err"; then
        rm -f "$SSH_PW_DROPIN"
        local msg; msg="$(tr '\n' ' ' <"$err")"; rm -f "$err"
        die "sshd -t meldet einen Fehler ($msg): Drop-in wieder entfernt, nichts geaendert"
      fi
      rm -f "$err"
      ssh_reload
      note "Passwort-Anmeldung ist AUS (Schluessel vorhanden fuer: $users)."
      note "WARNUNG: NICHT abmelden, bevor eine ZWEITE Sitzung mit Schluessel funktioniert. Rueckweg: sudo opennexus ssh password on (oder Konsole des Anbieters)." ;;
    on)
      need_root
      if [ "$DRY" = 1 ]; then printf '+ rm -f %s\n+ /usr/sbin/sshd -t\n' "$SSH_PW_DROPIN"; ssh_reload; return 0; fi
      rm -f "$SSH_PW_DROPIN"
      /usr/sbin/sshd -t || die "sshd -t meldet einen Fehler: Konfiguration pruefen"
      ssh_reload
      note "Passwort-Anmeldung: Drop-in entfernt, es gilt wieder die Vorgabe des Hosts (Standard AN). Pruefen: sudo opennexus ssh password status"
      # Another file (e.g. 01-opennexus-access.conf from the Hetzner cloud-init, cloud-init's 50-, sshd_config) may still switch it off
      if /usr/sbin/sshd -T 2>/dev/null | grep -qx 'passwordauthentication no'; then
        note "WARNUNG: sshd meldet weiterhin 'passwordauthentication no'. Gesetzt in: $(grep -lisE '^[[:space:]]*PasswordAuthentication[[:space:]]+no' /etc/ssh/sshd_config "$SSH_DIR"/*.conf 2>/dev/null | tr '\n' ' ')- dort aendern oder entfernen, dann: sudo systemctl reload ssh"
      fi ;;
    *) die "ssh password: status|on|off" ;;
  esac
}

# ---------------------------------------------------------------- backup
cmd_backup() {
  [ "${1:-}" = now ] || die "backup: now"
  need_root
  # dieselbe Einheit wie der Timer in p-panel (scripts/install-panel.sh): Richtlinien, Ziele und Aufbewahrung kommen aus der Control Plane
  run incus exec p-panel -- systemctl start --wait opennexus-backup.service
  [ "$DRY" = 1 ] || incus exec p-panel -- systemctl --no-pager -n 20 status opennexus-backup.service 2>&1 | redact | tail -n 12
}

cmd_completion() {
  local f
  for f in /etc/bash_completion.d/opennexus "$SELF_DIR/opennexus.bash-completion"; do [ -f "$f" ] && { cat "$f"; return 0; }; done
  die "Vervollstaendigung nicht gefunden"
}

# ---------------------------------------------------------------- main
# Tests laden die Funktionen (scripts/tests/opennexus-cli-test.sh), ohne etwas auszufuehren
[ "${OPENNEXUS_SOURCE_ONLY:-0}" = 1 ] && return 0 2>/dev/null
ARGS=()
for a in "$@"; do if [ "$a" = --dry-run ]; then DRY=1; else ARGS+=("$a"); fi; done
set -- "${ARGS[@]+"${ARGS[@]}"}"

SUB="${1:-help}"; [ $# -gt 0 ] && shift
case "$SUB" in
  help|-h|--help) usage ;;
  version|--version) cmd_version ;;
  completion) cmd_completion ;;
  status) need_root; cmd_status "$@" ;;
  logs) need_root; cmd_logs "$@" ;;
  restart) need_root; cmd_restart "$@" ;;
  update) need_root; cmd_update "$@" ;;
  diag) cmd_diag ;;
  approver) cmd_approver "$@" ;;
  images) cmd_images "$@" ;;
  stacks) cmd_stacks "$@" ;;
  node) cmd_node "$@" ;;
  cell) cmd_cell "$@" ;;
  backup) cmd_backup "$@" ;;
  ssh) cmd_ssh "$@" ;;
  *) usage >&2; exit 2 ;;
esac
