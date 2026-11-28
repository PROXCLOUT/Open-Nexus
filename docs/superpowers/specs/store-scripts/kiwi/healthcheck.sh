#!/bin/sh
# KIWI — OpenNexus Healthcheck (schnell, Exit 0 = gesund)
# OpenNexus: Datenbank per PDO prüfen ("bin/console dbal:run-sql" gibt es mit DBAL 4 nicht mehr).
# TODO Bundle-Entwickler: core:health (Exit 0 = Datenbank, Schema, CoreOptions in Ordnung) statt der Prüfung hier (siehe install.sh, Punkt 4).
set -eu

ROOT=/srv/project
DOCROOT_NAME="${DOCROOT_NAME:-public}"
WWW="$ROOT/www"

[ -d "$WWW" ] || { echo "Installation fehlt: $WWW" >&2; exit 1; }
[ -f "$WWW/$DOCROOT_NAME/index.php" ] || { echo "Document Root ohne index.php" >&2; exit 1; }
[ -f "$WWW/$DOCROOT_NAME/.opennexus-health" ] || { echo "Health-Datei fehlt" >&2; exit 1; }
[ -f "$WWW/.env.local" ] || { echo ".env.local fehlt" >&2; exit 1; }

# DB erreichbar? DATABASE_URL aus der Umgebung, sonst aus .env.local (Dotenv-Maskierung \\ \" \$ wird zurückgenommen)
php -r '
$u = getenv("DATABASE_URL");
if ($u === false || $u === "") {
	foreach (file($argv[1], FILE_IGNORE_NEW_LINES) ?: [] as $l) {
		if (preg_match("/^DATABASE_URL=\"(.*)\"$/", $l, $m)) { $u = preg_replace("/\\\\(.)/", "$1", $m[1]); }
	}
}
$p = parse_url((string) $u);
if (!is_array($p) || !isset($p["host"])) { fwrite(STDERR, "DATABASE_URL fehlt\n"); exit(1); }
try {
	$pdo = new PDO(sprintf("mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4", $p["host"], $p["port"] ?? 3306, ltrim($p["path"] ?? "", "/")), rawurldecode($p["user"] ?? ""), rawurldecode($p["pass"] ?? ""), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 5]);
	$pdo->query("SELECT 1 FROM core_option LIMIT 1");
} catch (Throwable $e) { fwrite(STDERR, "Datenbank nicht erreichbar: " . preg_replace("/\s+/", " ", $e->getMessage()) . "\n"); exit(1); }
' "$WWW/.env.local" || exit 1

# Optional HTTP innerhalb der Zelle (Caddy → PHP-FPM)
if command -v curl >/dev/null 2>&1; then
	curl -fsS -o /dev/null --max-time 5 "http://127.0.0.1/" \
		|| { echo "HTTP-Check fehlgeschlagen (Caddy/PHP-FPM?)" >&2; exit 1; }
fi

exit 0
