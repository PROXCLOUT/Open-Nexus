#!/bin/bash
# Rescue-Installer: schreibt das OpenNexus-OS-Image auf die Platte eines Mietservers (Rescue-System, root).
# Zerstoert ALLE Daten auf dem Ziel. Ohne --yes-wipe passiert nichts ausser einer Anzeige.
#
#   rescue-install.sh --image opennexus-os.raw.zst --sha256 <hash> --disk /dev/sda --yes-wipe \
#                     [--node-conf node.conf] [--trust-key trust.pub]
set -euo pipefail
die() { echo "rescue-install: $*" >&2; exit 1; }
IMAGE=""; SHA=""; DISK=""; WIPE=0; NODECONF=""; TRUST=""
while [ $# -gt 0 ]; do
  case "$1" in
    --image) IMAGE="${2:?}"; shift ;;
    --sha256) SHA="${2:?}"; shift ;;
    --disk) DISK="${2:?}"; shift ;;
    --node-conf) NODECONF="${2:?}"; shift ;;
    --trust-key) TRUST="${2:?}"; shift ;;
    --yes-wipe) WIPE=1 ;;
    -h|--help) sed -n '2,8p' "$0"; exit 0 ;;
    *) die "unbekannte Option $1" ;;
  esac
  shift
done
[ "$(id -u)" = 0 ] || die "root noetig"
[ -f "$IMAGE" ] || die "--image fehlt"
[[ "$SHA" =~ ^[0-9a-f]{64}$ ]] || die "--sha256 <64 hex> noetig (Pruefsumme aus dem signierten SHA256SUMS)"
[ -b "$DISK" ] || die "--disk muss ein Blockgeraet sein"
[ -z "$NODECONF" ] || [ -f "$NODECONF" ] || die "--node-conf nicht gefunden"
[ -z "$TRUST" ] || { [ -f "$TRUST" ] && ! grep -q 'PRIVATE KEY' "$TRUST"; } || die "--trust-key fehlt oder ist ein privater Schluessel"
got="$(sha256sum "$IMAGE" | cut -d' ' -f1)"
[ "$got" = "$SHA" ] || die "Pruefsumme stimmt nicht ($got)"
if lsblk -no MOUNTPOINTS "$DISK" | grep -q .; then die "$DISK hat eingehaengte Dateisysteme"; fi
echo "Ziel: $DISK ($(lsblk -dno SIZE,MODEL "$DISK")), Image: $IMAGE"
[ "$WIPE" = 1 ] || { echo "Trockenlauf: nichts geschrieben. Mit --yes-wipe wird $DISK ueberschrieben."; exit 0; }
case "$IMAGE" in
  *.zst) zstd -dc "$IMAGE" | dd of="$DISK" bs=4M conv=fsync status=progress ;;
  *.raw) dd if="$IMAGE" of="$DISK" bs=4M conv=fsync status=progress ;;
  *) die "erwartet .raw oder .raw.zst" ;;
esac
partprobe "$DISK"; sync
if [ -n "$NODECONF" ]; then
  esp="$(lsblk -lno PATH,PARTTYPE "$DISK" | awk 'tolower($2)=="c12a7328-f81f-11d2-ba4b-00a0c93ec93b"{print $1; exit}')"
  [ -n "$esp" ] || die "ESP nicht gefunden"
  m="$(mktemp -d)"; mount "$esp" "$m"
  install -d -m 0755 "$m/opennexus"
  install -m 0644 "$NODECONF" "$m/opennexus/node.conf"
  [ -z "$TRUST" ] || install -m 0644 "$TRUST" "$m/opennexus/$(basename "$TRUST")"
  umount "$m"; rmdir "$m"
fi
echo "Fertig. Rescue-System beenden und von der Platte starten; Erstboot richtet den Knoten ein."
