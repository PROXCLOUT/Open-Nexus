# KIWI für OpenNexus OS bereitstellen – Anleitung für die Entwicklung

Stand: 2026-11-25. Zielgruppe: die Entwickler von KIWI. Ergebnis: KIWI lässt sich im OpenNexus-Store mit einem Klick in eine Kundenumgebung installieren, aktualisieren und entfernen.

## 1. Wie OpenNexus eine Store-Vorlage ausführt

- **Wo:** Jede Installation läuft in einer **eigenen, isolierten Zelle** (Debian-13-Systemcontainer, Incus) des Kunden – nie auf dem Host.
- **Als wer:** Die Skripte laufen als **unprivilegierter Projektbenutzer** (`project`, kein root, kein `sudo`). Systempakete installieren geht deshalb **nicht** im Skript. Was an Laufzeit nötig ist, stellt OpenNexus über den Service-Typ bereit (siehe 2).
- **Wie:** `/bin/sh -eu <skript>` mit Zeitlimit (Standard 600 s, höchstens 1800 s). POSIX-`sh`, **kein bash**. `set -eu` ist aktiv: jeder Fehler und jede ungesetzte Variable bricht ab.
- **Größe:** ein Skript höchstens 64 KiB. Größere Logik gehört ins Repository (z. B. `bin/opennexus-install.sh`), das Store-Skript ruft sie nur auf.
- **Eingaben:** kommen als **Umgebungsvariablen** (Namen `A-Z0-9_`, höchstens 8 KiB je Wert). Felder vom Typ „Passwort“ werden in jeder Ausgabe durch `***` ersetzt – trotzdem **nie** ausgeben (`echo`, `set -x`, `env`).
- **Netz:** Nach außen ist nur erlaubt, was im Store-Eintrag unter „Rechte & Netz“ freigegeben ist (Host:Port). Alles andere ist gesperrt. Private Netze sind nie erreichbar.
- **Ergebnis:** Exit-Code 0 = Erfolg, alles andere = Fehler. Die letzten Zeilen von `stderr` sieht der Kunde in der Fehlermeldung – also verständliche Meldungen auf `stderr` schreiben.

## 2. Verzeichnisse und Laufzeit in der Zelle

| Pfad | Bedeutung |
|---|---|
| `/srv/project` | Projektverzeichnis, gehört `project`, beschreibbar |
| `/srv/project/www` | Webroot-Basis. Der Webserver (Caddy) liefert von hier aus, **plus Startverzeichnis** (Document Root, z. B. `public`) |
| `/srv/project/.env*` | Ort für Konfiguration (nicht im Webroot ablegen, was nicht öffentlich sein darf) |
| `/home/project` | `HOME` des Projektbenutzers (Caches: Composer, npm) |

- **Service-Typ „Website (PHP)“:** PHP 8.x mit PHP-FPM (Version und `php.ini`-Werte stellt der Kunde im Panel ein), Caddy, `git`, `curl`, `zip`/`unzip`. **Kein** Composer vorinstalliert → im Skript `composer.phar` nach `/srv/project` laden (siehe Beispiel).
- **Node.js:** über den Service-Typ „App (Node)“. Wenn KIWI ein Frontend-Build braucht, bitte angeben, ob es **vorgebaut** im Repository/Release liegt (empfohlen) oder in der Zelle gebaut werden muss (dann Node-Version nennen).
- **Datenbank:** MariaDB oder PostgreSQL als eigener Datenbank-Service in derselben Umgebung. Die Verbindungsdaten kommen als Eingabe `DATABASE_URL` (z. B. `mysql://user:pass@host:3306/db`).
- **Startverzeichnis:** Bitte nennen (z. B. `public`). OpenNexus setzt es beim Anlegen der Website.
- **Rückfall:** Liegt im Startverzeichnis keine `index.php`/`index.html`, zeigt OpenNexus eine Standardseite – das ist nach einer fehlgeschlagenen Installation das sichtbare Zeichen.

## 3. Was wir von euch brauchen

Bitte im KIWI-Repository einen Ordner `opennexus/` mit:

1. **`install.sh`** – Erstinstallation. Muss **wiederholbar** sein (ein zweiter Lauf darf nichts kaputt machen, nichts doppelt anlegen und bestehende Daten/Geheimnisse wie `APP_SECRET` nicht überschreiben).
2. **`update.sh`** – Update auf eine neue Version: Code holen, Abhängigkeiten, Migrationen, Caches leeren. Muss bei Fehlern mit Exit ≠ 0 enden, **bevor** die laufende Version kaputt ist (z. B. in `www.tmp` bauen, dann atomar umschalten).
3. **`uninstall.sh`** – Aufräumen, was nicht im Webroot liegt (Cronjobs, Caches). Daten **nicht** endgültig löschen – OpenNexus legt vorher selbst einen geschützten Snapshot an.
4. **`healthcheck.sh`** – prüft in wenigen Sekunden, ob KIWI läuft (z. B. `php bin/console kiwi:health` oder ein `curl -fsS http://127.0.0.1/health` innerhalb der Zelle). Exit 0 = gesund.
5. **`INSTALL.md`** – Installationsanleitung für Betreiber (siehe Abschnitt 5).
6. Optional: **`cron`** – Liste der regelmäßigen Aufgaben (Ausdruck + Befehl), wir legen sie als Cron-Jobs der Umgebung an.

### Eingaben (bitte bestätigen oder ergänzen)

| Name | Typ | Pflicht | Bedeutung |
|---|---|---|---|
| `GITHUB_TOKEN` | Passwort | ja | Fine-grained GitHub-Token, **nur Leserecht** (Contents: read) auf das KIWI-Repository |
| `REPO_URL` | Text | ja | `https://github.com/<org>/<repo>` (ohne Token!) |
| `REPO_REF` | Text | nein | Branch oder Tag, Standard `main`; für Kunden besser ein **Release-Tag** |
| `DATABASE_URL` | Passwort | ja | Verbindung zur Datenbank der Umgebung |
| `ADMIN_EMAIL` | Text | ja | erster Admin |
| `ADMIN_PASSWORD` | Passwort | ja | erstes Admin-Passwort |
| … | | | weitere KIWI-Einstellungen (Mail, Sprache, Lizenzschlüssel?) bitte ergänzen |

### Netz-Freigaben (bitte vollständig angeben)

Mindestens `github.com:443`. Je nach Build zusätzlich `codeload.github.com:443`, `objects.githubusercontent.com:443`, `getcomposer.org:443`, `repo.packagist.org:443`, `registry.npmjs.org:443`. Alles, was KIWI zur Laufzeit erreicht (APIs, Lizenzserver), ebenfalls auflisten.

## 4. Regeln für die Skripte

- **Token nie in Dateien, Remotes oder Logs:** Klonen mit `https://x-access-token:${GITHUB_TOKEN}@github.com/...`, danach sofort `git remote set-url origin "$REPO_URL"`; `git`-Ausgabe beim Klonen nach `/dev/null`.
- **Kein root, kein apt, kein sudo.** Was fehlt, bitte melden – wir nehmen es in den Service-Typ auf.
- **Nur unterhalb von `/srv/project` und `$HOME` schreiben.**
- **Keine Hintergrundprozesse** starten, die das Skript überleben (Worker → als Cron oder als eigener App-Service, bitte melden).
- **Atomar umschalten:** in `/srv/project/www.tmp` vorbereiten, dann `mv`.
- **Geheimnisse der App** (`APP_SECRET` o. ä.) beim ersten Lauf erzeugen und bei Updates **behalten**.
- **Gesundheitsdatei:** am Ende `printf 'ok\n' > /srv/project/www/<startverzeichnis>/.opennexus-health` (wir prüfen sie zusätzlich).
- **Verständliche Fehler:** z. B. `echo "Datenbank nicht erreichbar: DATABASE_URL prüfen" >&2; exit 1`.

## 5. Inhalt von `INSTALL.md` (für Betreiber)

1. Voraussetzungen: Umgebung mit Website-Service (PHP, Startverzeichnis `…`), Datenbank (MariaDB/PostgreSQL), Speicher-/RAM-Bedarf.
2. GitHub-Token anlegen: GitHub → Settings → Developer settings → Fine-grained tokens → nur dieses Repository, „Contents: Read-only“, Ablaufdatum setzen.
3. Im Panel: *Store → KIWI → Installieren* → Umgebung wählen → Eingaben ausfüllen → bestätigen.
4. Nach der Installation: Adresse (temporäre Domain oder eigene Domain), Admin-Login, erste Schritte.
5. Updates: wie neue Versionen veröffentlicht werden (Release-Tag) und was beim Update passiert.
6. Fehlerbilder: Token abgelaufen, fehlende Netz-Freigabe, Datenbank nicht erreichbar – jeweils mit Lösung.

## 6. Referenz-Skript (Ausgangspunkt)

```sh
#!/bin/sh
set -eu
: "${GITHUB_TOKEN:?GITHUB_TOKEN fehlt}" "${REPO_URL:?REPO_URL fehlt}" "${DATABASE_URL:?DATABASE_URL fehlt}"
REF="${REPO_REF:-main}"
ROOT=/srv/project
export COMPOSER_HOME="$ROOT/.composer" COMPOSER_NO_INTERACTION=1
[ -f "$ROOT/composer.phar" ] || curl -fsSL -o "$ROOT/composer.phar" https://getcomposer.org/download/latest-stable/composer.phar

rm -rf "$ROOT/www.tmp"
git clone --depth 1 --branch "$REF" "https://x-access-token:${GITHUB_TOKEN}@${REPO_URL#https://}" "$ROOT/www.tmp" >/dev/null 2>&1 \
  || { echo "git clone fehlgeschlagen: Token oder REPO_URL/REPO_REF prüfen" >&2; exit 1; }
git -C "$ROOT/www.tmp" remote set-url origin "$REPO_URL"

cd "$ROOT/www.tmp"
php "$ROOT/composer.phar" install --no-dev --optimize-autoloader --no-progress
# vorhandene Konfiguration (APP_SECRET!) aus der laufenden Version übernehmen
[ -f "$ROOT/www/.env.local" ] && cp "$ROOT/www/.env.local" .env.local
touch .env.local
grep -v '^DATABASE_URL=' .env.local > .env.local.new || true
printf 'DATABASE_URL=%s\n' "$DATABASE_URL" >> .env.local.new && mv .env.local.new .env.local
grep -q '^APP_SECRET=' .env.local || printf 'APP_SECRET=%s\n' "$(php -r 'echo bin2hex(random_bytes(16));')" >> .env.local
# KIWI-spezifisch: Migrationen, Admin anlegen (wiederholbar!), Caches
# php bin/console doctrine:migrations:migrate --no-interaction
# php bin/console kiwi:user:create "$ADMIN_EMAIL" --password-from-env=ADMIN_PASSWORD --if-not-exists

cd "$ROOT"
rm -rf www.old; [ -e www ] && mv www www.old; mv www.tmp www; rm -rf www.old
printf 'ok\n' > "$ROOT/www/public/.opennexus-health"
```

Zum Testen: Im Panel unter *Store verwalten → KIWI → Testlauf* läuft das Skript in einer Wegwerf-Kopie einer Umgebung, die Ausgabe ist live sichtbar.

## 7. Bitte zurückmelden

- Startverzeichnis, PHP-Version, benötigte PHP-Erweiterungen
- Datenbank (MariaDB oder PostgreSQL, Mindestversion)
- vollständige Liste der Eingaben und Netz-Freigaben
- Build: vorgebaut oder in der Zelle (Node-Version)
- Cron-Aufgaben und Hintergrund-Worker
- Ressourcenbedarf (RAM, Speicher)
