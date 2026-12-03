#!/bin/sh
# Lodestone Dashboard — OpenNexus Gesundheitsprüfung (schnell, Exit 0 = gesund; läuft in der Zelle der Website)
set -eu

WWW=/srv/project/www

[ -f "$WWW/index.html" ] || { echo "Dashboard fehlt: $WWW/index.html" >&2; exit 1; }
[ -f "$WWW/.opennexus-health" ] || { echo "Gesundheitsdatei fehlt" >&2; exit 1; }
exit 0
