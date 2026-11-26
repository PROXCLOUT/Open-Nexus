#!/bin/sh
# KIWI — OpenNexus Deinstallation
# OpenNexus legt vorher einen geschützten Snapshot an.
# Daten (DB, Medien) werden hier NICHT endgültig gelöscht.
set -eu

ROOT=/srv/project

# Caches / Composer-Auth (Token!) entfernen
rm -rf "$ROOT/.composer" 2>/dev/null || true
rm -f "$ROOT/composer.phar" 2>/dev/null || true

if [ -d "$ROOT/www" ]; then
	rm -rf "$ROOT/www/var/cache" 2>/dev/null || true
	rm -rf "$ROOT/www/var/log" 2>/dev/null || true
	# Staging-Reste
	rm -rf "$ROOT/www.tmp" "$ROOT/www.old" 2>/dev/null || true
	# Health-Marker
	rm -f "$ROOT/www/public/.opennexus-health" 2>/dev/null || true
fi

# Keine Hintergrund-Worker / Cron-Dateien von KIWI außerhalb von www
# (Cron-Jobs legt OpenNexus selbst an/entfernt sie über den Store-Eintrag)

echo "KIWI Uninstall: Caches bereinigt (Daten/Medien/DB bleiben für Snapshot erhalten)"
exit 0
