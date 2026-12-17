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


## 8. Rückmeldung von OpenNexus an das KIWI-Team (2026-11-26)

Danke für das Paket (`opennexus/`). Wir haben alle Skripte gegen unseren Vertrag geprüft (POSIX-`sh`, je höchstens 64 KiB, unprivilegierter Benutzer `project`, `/srv/project`, keine Geheimnisse in Ausgaben, wiederholbar, atomares Umschalten). `dash -n` ist für alle vier grün, alle Skripte bestehen die Store-Prüfung (`ScriptChecker`), die Prüfsumme (SHA-256) bleibt die des gelieferten Textes. **Unsere Kopie** liegt unter `docs/superpowers/specs/store-scripts/kiwi/`; die Änderungen sind dort mit `OpenNexus:` markiert. Bitte übernehmt sie in euer Repository, damit beide Stände gleich bleiben.

### 8.1 Was sich für euch ändert: der Stack legt Datenbank und Website selbst an

Der Kunde installiert KIWI im Store mit **einem** Plan: OpenNexus legt die MariaDB (ab 10.11) und die PHP-8.4-Website (Startverzeichnis `public`, mit `imagick`) in der Umgebung an (oder nutzt eine vorhandene passende Datenbank), verknüpft beide und führt dann euer `install.sh` und `healthcheck.sh` aus. Für euch heißt das:

- **`DATABASE_URL` kommt von OpenNexus** (aus den Zugangsdaten des Datenbank-Dienstes, Format `mysql://{user}:{password}@{host}:{port}/{db}?serverVersion=11.8-MariaDB&charset=utf8mb4`, alle Werte URL-kodiert). Der Kunde tippt sie nie ein, sie ist ein Geheimnis (in jeder Ausgabe `***`). Euer Skript liest sie wie bisher aus der Umgebung. Der Host ist der Dienstname der Datenbank in der Zelle (zum Beispiel `s-01j…`), nicht `localhost`.
- **`APP_URL`** ist vorbelegt mit der temporären Adresse der neuen Website (`https://<zufall>.<server-domain>`), wenn der Kunde das Feld leer lässt.
- **`REPO_URL` und `REPO_REF`** setzt der Betreiber im Store-Eintrag; der Kunde sieht sie nicht.
- Der Kunde gibt nur ein: `GITHUB_TOKEN`, `ADMIN_EMAIL`, `ADMIN_PASSWORD` sowie optional `COMPOSER_GITHUB_TOKEN`, `APP_URL`, `MAILER_DSN`, `CORS_ALLOW_ORIGIN`, `AI_API_KEY`, `AI_PROVIDER`, `AI_MODEL`. `BUILD_ASSETS` bieten wir nicht an (siehe 8.4).
- Scheitert eine Stufe, baut OpenNexus die angelegten Dienste wieder zurück; der Kunde kann sofort neu beginnen. Euer Skript muss dafür nur mit Exit ≠ 0 enden und auf `stderr` eine verständliche Meldung schreiben (macht ihr schon).
- Zeitlimit: 1800 s (Höchstwert). Netzfreigaben: eure Liste (`github.com`, `api.github.com`, `codeload.github.com`, `objects.githubusercontent.com`, `getcomposer.org`, `repo.packagist.org`, `packagist.org`, je `:443`) plus `api.anthropic.com:443` und `api.openai.com:443` für die KI-Felder.

### 8.2 Antworten auf eure offenen Punkte

1. **`ext-imagick`:** Nicht Teil der Grundausstattung des Service-Typs „Website (PHP)“, aber **verfügbar und jetzt Teil des Stacks**: Der Stack bestellt `imagick` als Erweiterung der Website, nexusd installiert `php-imagick` (Debian 13, PHP 8.4, für FPM **und** CLI) beim Bereitstellen, **bevor** euer Skript läuft. Die übrigen Pflicht-Erweiterungen sind abgedeckt: `mbstring`, `curl`, `xml`/`dom`/`simplexml`, `zip`, `intl`, `gd`, `pdo_mysql` kommen aus der Grundausstattung, `ctype`, `iconv`, `openssl`, `pdo`, `tokenizer`, `fileinfo`, `sodium`, `json` aus PHP selbst. Ein Test sichert das (nexusd `php_kiwi_test.go`). Ohne `imagick` bricht jetzt unser Skript früh mit „PHP-Erweiterung fehlt: imagick“ ab, statt erst bei `composer install`.
2. **Ein Token für mehrere Repositories?** Ein Fine-grained-Token gilt immer nur für Repositories **eines** Besitzers (Benutzer oder Organisation). Gehört `PROXCLOUT/core-management-bundle` einem anderen Besitzer als das KIWI-Repository, reicht **ein** Token nicht. Wir haben deshalb das optionale Passwortfeld **`COMPOSER_GITHUB_TOKEN`** eingebaut: Composer nutzt `${COMPOSER_GITHUB_TOKEN:-$GITHUB_TOKEN}` (`auth.json`), `git clone` nutzt weiter `GITHUB_TOKEN`. Gleicher Besitzer: Feld leer lassen.
3. **Testlauf:** Der Testlauf im Store-Editor spiegelt den Stack jetzt in der Wegwerf-Kopie: eine neue MariaDB (mit eigenen Zugangsdaten, die echte Datenbank der Umgebung wird nie berührt), die PHP-8.4-Website mit `imagick` und Startverzeichnis `public`, dann euer Skript mit einer echten `DATABASE_URL`. Das Netz wird erst danach auf eure Freigabeliste geschlossen.

### 8.3 Befunde und Änderungen in unserer Kopie

Behoben in unserer Kopie (bitte übernehmen):

| Skript | Befund | Änderung |
|---|---|---|
| `install.sh`, `update.sh` | `env_set` maskiert `$` nicht. Symfony Dotenv wertet in doppelten Anführungszeichen `$VAR` und `$(befehl)` aus; ein `$` im Passwort einer `MAILER_DSN` zerstört den Wert, ein Wert mit `$(…)` führt einen Befehl aus. | `$` wird mit `\$` maskiert. |
| `install.sh`, `update.sh` | `auth.json` mit dem Token blieb nach dem Lauf in `/srv/project/.composer` liegen (und damit in Sicherungen), nur `uninstall.sh` löschte sie. | `trap … EXIT` löscht sie immer, auch nach einem Fehler; angelegt mit `umask 077` nur für diese Datei (die übrigen Dateien müssen für den Webserver lesbar bleiben). |
| `install.sh`, `update.sh` | Umschalten: schlägt das zweite `mv` fehl, ist `www` weg (Seite offline). | Bei Fehler kommt `www.old` zurück, Meldung auf `stderr`. |
| `install.sh` | Admin-Anlage: `*exist*` im Ausgabetext wurde als „Admin gibt es schon“ gewertet, auch bei „Table … doesn't exist“; ein echter Fehler wurde als Erfolg gemeldet. | Nur noch `already exists`, `already in use`, `duplicate entry`, `bereits vorhanden`. **Wunsch:** ein nicht interaktiver Befehl `core:admin-create --email … --password-from-env=ADMIN_PASSWORD --if-not-exists` wäre robuster als stdin und Textvergleich. |
| `install.sh`, `update.sh` | `cache:clear`/`cache:warmup` mit `2>/dev/null \|\| true`: ein Fehler fällt erst beim ersten Seitenaufruf als 500 auf. | Fehler brechen ab (bei `update.sh` vor dem Umschalten, die Live-Version bleibt). |
| `install.sh`, `update.sh` | `REPO_URL` wurde nicht geprüft (`http://`, Zugangsdaten in der URL, Schrägstrich am Ende führen zu kaputter Klon-URL oder Token in falscher Umgebung). | Nur `https://github.com/<org>/<repo>` ohne `@`. |
| `install.sh` | Kein Test von PHP-Version und Erweiterungen; Fehler erscheinen spät und unklar. | Frühe Prüfung (PHP ≥ 8.4, alle Pflicht-Erweiterungen) mit klarer Meldung. |
| `install.sh`, `update.sh` | `npm ci --omit=dev` lässt `webpack-encore` (devDependency) weg: `npm run build` kann so nie laufen. | `npm ci` ohne `--omit=dev`. |
| `lib.sh` | Wird im Store nicht mitgeliefert (ein Skripttext je Phase), daher nie eingebunden; doppelte Pflege. | Nicht in den Store übernommen. Nur als Referenz behalten oder streichen. |

Offene Hinweise, die wir **nicht** selbst geändert haben:

- **Echt atomar umschalten:** `mv www www.old; mv www.tmp www` hat eine kurze Lücke. Besser sind Release-Verzeichnisse und `ln -sfn <release> www.new && mv -Tf www.new www` (ein Umbenennen). Der Webserver folgt dem Symlink.
- **Medien kopieren:** `cp -a public/media` verdoppelt bei großen Mediatheken Platz und Zeit bei jedem Update. Besser ein gemeinsames Verzeichnis `/srv/project/shared/media` mit Symlink aus jeder Version.
- **Migration vor dem Umschalten:** `update.sh` migriert die **Live-Datenbank**, bevor umgeschaltet wird. Scheitert danach ein Schritt, läuft der alte Code gegen das neue Schema. Rückwärtskompatible Migrationen (erst erweitern, später aufräumen) oder eine Sicherung vorher sind nötig; OpenNexus sichert Vorlagen-Dienste nicht automatisch vor einem Skriptlauf.
- **`dbal:run-sql`** (im Healthcheck): bitte bestätigen, dass der Befehl in eurer DoctrineBundle-/DBAL-Version existiert (DBAL 4 hat die Konsolenbefehle entfernt). Alternative: eine kurze PHP-Zeile mit `Doctrine\DBAL\DriverManager`.
- **Update und Deinstallation:** `update.sh` und `uninstall.sh` werden mitgespeichert und per Prüfsumme gesichert, aber OpenNexus führt sie heute nur für **Erweiterungen** automatisch aus; für Vorlagen (wie KIWI) laufen `install.sh` und `healthcheck.sh`. Ein Update ist bis dahin ein erneuter Aufruf des Installationsablaufs. Das Anbinden von Update/Deinstallation für Vorlagen steht auf unserer Liste.
- **`.opennexus-health`** liegt im Startverzeichnis und ist damit öffentlich abrufbar (Inhalt `ok`, harmlos). Wenn ihr das stört: Datei unter `/srv/project/www/` statt `public/` ablegen, wir prüfen nur `www/<startverzeichnis>/.opennexus-health` zusätzlich, nicht zwingend.
- **`cron`:** enthält nur Kommentare; OpenNexus legt für Vorlagen keine Cron-Aufgaben aus dieser Datei an.

### 8.4 Node.js und Asset-Build (geändert, 2. Runde)

Die Website-Zelle bekommt Node.js jetzt über den Stack: `stack.website.node = "22"`. nexusd legt Node.js 22 (derzeit 22.23.5, erfüllt Encore `^22.18`) samt npm aus dem **offiziellen** Archiv von nodejs.org mit **fest hinterlegter SHA-256-Prüfsumme** auf den `PATH` der Zelle (`/usr/local/bin/node|npm|npx`), vor eurem Skript; kein `curl | sh`, kein NodeSource-Schlüssel. Euer Schritt `npm install` + `npm run build` läuft damit in der Zelle (Netzfreigabe `registry.npmjs.org:443` ist im Eintrag). Das Skript prüft die Version (≥ 22.18) und bricht sonst klar ab. `BUILD_ASSETS` bieten wir nicht als Eingabe an (der Build läuft, wenn `npm` da ist; sonst wird `public/build` aus dem Release verwendet).

### 8.5 Zweite Runde: neue Skripte, Bundle-Repository (2026-11-26)

**Das Repository.** Der Betreiber kennt nur `PROXCLOUT/core-management-bundle` (privat): das ist das **Bundle**, nicht die Website. `REPO_URL` ist deshalb `https://github.com/PROXCLOUT/core-management-bundle` (für Kunden unsichtbar, `REPO_REF` zunächst `main`); ein Token genügt. Wir brauchen **keine** URL eines Site-Repositorys mehr, wenn ihr den folgenden Weg bestätigt:

- Hat der Klon `bin/console`, ist er die Website (wie bisher: `composer install`).
- Sonst behandelt `install.sh` das Repository als Bundle: `composer create-project symfony/skeleton:<Linie des Bundles>.*` (Linie aus `require.symfony/framework-bundle` der `composer.json`), `composer config repositories.opennexus-bundle vcs <REPO_URL>`, `composer require <Paketname>:<Tag oder dev-Zweig> -W` (Token über `auth.json`, nach dem Lauf gelöscht), dann Eintrag in `config/bundles.php`, falls Flex das nicht tut. Danach läuft eure Kette unverändert. `update.sh` kopiert die vorhandene Anwendung und hebt nur das Bundle auf die neue Version.

**Bitte bestätigt oder liefert:** (1) dass „leeres Symfony-Skelett + Bundle“ als Host-Anwendung reicht, oder gebt uns ein minimales Skelett/Rezept (Routen, `config/packages/*.yaml`, `bundles.php`, `public/index.php`, `.env`), das `core:setup`/`core:install`/`core:base-install` erwarten, am besten als `opennexus/host-app/` im Bundle-Repository; (2) ob `core:setup` in diesem Aufbau die fehlenden Konfigurationsdateien selbst anlegt; (3) wie ein Release-Tag des Bundles aussieht (Kunden bekommen einen Tag, keinen Zweig). Dieser Weg ist **nie gegen das echte Repository gelaufen** (privat, nur durch die Skripttests und `sh -n` abgesichert).

**Was wir aus eurer neuen Lieferung übernommen haben** (`install.sh`, `update.sh`; `lib.sh` nicht, der Store speichert je Phase einen Skripttext): die Kette `core:setup` → `core:install` → `core:base-install` → `core:npm-install` → `npm install` + `npm run build` → `core:admin-create`, `DATABASE_URL`-Parser für `core:setup`, euer FRESH-Konzept (Re-Lauf ohne `core:install`), Medien/JWT/`var/share` behalten, Schema-Update (Migrationen oder `schema:update`) im Update-Pfad, Fallback auf `public/build` der Live-Version.

**Was wir wieder eingebaut haben** (jeweils mit `OpenNexus:` markiert; bitte in euer Repository übernehmen): `$`-Maskierung in `env_set`; `trap`, das `auth.json` (und `src.tmp`) immer löscht; `COMPOSER_GITHUB_TOKEN`; PHP-Version- und Erweiterungsprüfung vor `composer`; Validierung von `REPO_URL`; Zurückrollen, wenn das Umschalten scheitert; engere Admin-Fehlerbehandlung (nur `already exists`, `already in use`, `duplicate entry`, `bereits vorhanden`); `cache:clear`/`cache:warmup` brechen bei Fehlern ab; Node-Versionsprüfung. **Neu gegenüber eurem Stand:** die FRESH-Erkennung nutzt eine PDO-Abfrage statt `bin/console dbal:run-sql` (der Befehl fehlt mit DBAL 4, und ein Verbindungsfehler wurde als „leer“ gelesen, dann wäre `core:install` auf eine gefüllte Datenbank gelaufen): Ergebnis 0 = installiert, 1 = leer, 2 = nicht erreichbar (Abbruch). Bitte übernehmen; im `healthcheck.sh` steht noch `dbal:run-sql`, den ersetzen wir nach eurer Rückmeldung genauso.

**Was ihr übernehmen solltet:** alle `OpenNexus:`-Stellen oben; `INSTALL.md` und `ANTWORT-OPENNEXUS.md` nennen noch ein Site-Repository, `BUILD_ASSETS` und eine selbst angelegte Umgebung mit Website und MariaDB: im Store legt OpenNexus beides selbst an. Der Token-Abschnitt lautet jetzt: ein Fine-grained Token nur für `PROXCLOUT/core-management-bundle`, `Contents: Read-only`, Ablaufdatum.



### 8.6 Dritte Runde: neue Reihenfolge ohne Klon, Befunde, Wünsche an das Bundle (2026-11-28)

**Neue Reihenfolge (Wunsch des Betreibers).** Das Skript klont das Bundle nicht mehr. Es macht: (1) `composer create-project symfony/skeleton:<Linie>` (Linie aus `composer.json` des Bundles, `require symfony/framework-bundle`, per GitHub-API gelesen; Betreiber-Eingabe `SYMFONY_VERSION` geht vor), (2) in der `composer.json` des neuen Projekts das VCS-Repository `REPO_URL` und `require <BUNDLE_PACKAGE>:<Tag oder dev-Zweig aus REPO_REF>` (Paketname aus eurer `composer.json`, Eingabe `BUNDLE_PACKAGE`), (3) `composer install` (Token über `auth.json`, nach dem Lauf gelöscht), (4) Bundle in `config/bundles.php` eintragen, falls Flex es nicht tat, (5) `php bin/console list core --format=json` und dann eure Kommandos: `core:setup` → `core:install` → `core:base-install` → `core:npm-install` → npm install/build → `core:admin-create`. Das Update macht `composer update <Bundle> --with-all-dependencies` in einer Kopie der Live-Anwendung und danach `core:npm-install`, Build und Schema. Nur bei `REPO_KIND=site` (fertige Website mit `bin/console`) wird weiter geklont. Das Token braucht Contents: Read auf das Bundle-Repository und die Egress-Freigabe `api.github.com:443`.

**Befund „Datenbank nicht erreichbar“ (unser Fehler, behoben).** Wir haben der `DATABASE_URL` den Dienstnamen der Datenbank als Host gegeben; in der Zelle ist er nicht auflösbar. Jetzt steht dort `127.0.0.1` (Datenbank und Website teilen die Zelle, die Datenbank lauscht nur lokal). Das Skript wartet bis 60 s auf die Datenbank und nennt den Grund (Zugang, Datenbankname, Host). Nichts zu tun für euch.

**Wünsche an das Bundle** (im Skript als `# TODO Bundle-Entwickler (n)`, jeweils mit funktionierendem Ersatz bis dahin):

| Nr. | Wunsch | Warum / Signatur, die wir aufrufen würden |
|---|---|---|
| 1 | `core:admin-create` nicht interaktiv | `core:admin-create --email=<mail> --password-env=ADMIN_PASSWORD --if-not-exists` (Exit 0, wenn der Benutzer existiert). Heute füttern wir stdin und erkennen „schon vorhanden“ am Text. Sobald die Optionen existieren, nutzt das Skript sie selbst (es fragt `help --format=json` ab). |
| 2 | `core:setup`/`core:install` lesen `DATABASE_URL` aus der Umgebung | Heute zerlegen wir die URL und geben fünf Zeilen per stdin an `core:setup`. |
| 3 | `core:status` und `core:install --if-not-installed` | `core:status`: Exit 0 installiert, 1 leer, 2 Datenbank nicht erreichbar. Heute prüfen wir die Tabelle `core_option` per PDO. |
| 4 | `core:health` | Exit 0 = Datenbank, Schema und CoreOptions in Ordnung; für unseren Healthcheck statt Dateien und PDO. |
| 5 | Flex-Recipe oder Bundle-Konfiguration | Registriert das Bundle und legt Mindestkonfiguration an (doctrine, security, lexik_jwt, nelmio_cors, Routen). Heute tragen wir die Klasse in `config/bundles.php` ein und hoffen, dass `core:base-install` den Rest anlegt. |
| 6 | `core:build` | `core:npm-install` + `npm install` + `npm run build` in einem Schritt mit Exit-Code. |
| 7 | `core:install` gibt einen richtigen Exit-Code zurück | `CoreInstallCommand::execute()` endet heute mit `return true;` (PHP macht daraus Exit-Code 1, also „Fehler“) und im Fehlerfall mit `return false;` (0, also „Erfolg“). Richtig: `return Command::SUCCESS;` bzw. `return Command::FAILURE;`. Heute prüft das Skript nach einem Exit-Code ungleich 0 selbst, ob `core_option` und die JWT-Schlüssel da sind. |

Annahmen, bitte bestätigen: Die Kommandos liegen im Namensraum `core`, die Bundle-Klasse in `src/*Bundle.php`, und das Bundle läuft in einem leeren `symfony/skeleton` (ohne weiteres Zutun außer Schritt 4).

### 8.7 Testlauf 1.0.4 auf dem echten Host (2026-12-02)

Die Plattform-Seite läuft jetzt durch: Skripte dürfen bis zur eingestellten Zeitgrenze laufen (vorher brach nexusd nach 140 s ab), das Jobprotokoll zeigt die vollständige Ausgabe, und der Datenbankbenutzer bekommt bei jeder Installation das aktuelle Passwort. Der Testlauf scheitert nur noch im Skript bzw. Bundle:

1. **`npm run build` scheitert (Abbruchursache):** `@symfony/stimulus-bridge` lädt `webpack/lib/dependencies/LoaderDependency`, das es im installierten webpack nicht mehr gibt (`Cannot find module 'webpack/lib/dependencies/LoaderDependency'`, aus `assets/controllers.json`). Die Host-`package.json`, die `build_assets` schreibt, legt die Versionen nicht fest. Bitte die Versionen von `webpack`, `@symfony/webpack-encore` und `@symfony/stimulus-bridge` auf eine Kombination festlegen, die bei euch lokal baut, und ein `package-lock.json` mitliefern (dann `npm ci` statt `npm install`).
2. **`core:npm-install` → `npm error Cannot read properties of null (reading 'edgesOut')`:** typischer npm-Fehler bei einem `node_modules`/Lockfile, das nicht zur `package.json` passt. Wird vom Skript übersprungen; im Bundle sollte der Befehl entweder sauber laufen oder wegfallen.
3. **`core:install` endet mit Exit 1**, weil die Datenbank schon existiert (`1007 Can't create database`). Die Datenbank legt OpenNexus an; `core:install` sollte sie nur anlegen, wenn sie fehlt (`--if-not-exists`), und bei Erfolg 0 zurückgeben.
4. **`core:setup` fragt interaktiv** (Datenbank-Host/-Port/-Name …) und liest leere Eingaben. Bitte eine nicht-interaktive Variante (`--no-interaction`, Werte aus `DATABASE_URL`).
5. **Protokoll-Rauschen:** `encore production --progress` schreibt mehrere hundert Zeilen nach stderr; ohne `--progress` bleibt die eigentliche Fehlermeldung sichtbar. Die Sass-Warnungen (`@import`, `map-get`) sind nur Hinweise auf Dart Sass 3.

### 8.8 Erste lauffähige Installation (1.0.6, 2026-12-03)

KIWI installiert jetzt durch. Zwei Fehler lagen bei OpenNexus und sind behoben (Commit `4fa0b94`): Die Adresse des Stacks zeigte die Seite „Diese Website ist bereit“ statt KIWI, und Pfade mit `/` am Ende (`/core/dashboard/`) landeten auf dieser Seite statt bei `public/index.php`. Beim Testen sind drei Punkte in KIWI aufgefallen:

1. **Weiterleitung auf `http://`:** `/core/dashboard` leitet auf `http://…/core/dashboard/` um. KIWI läuft hinter dem OpenNexus-Proxy (TLS endet dort), Symfony kennt das Protokoll deshalb nur aus `X-Forwarded-Proto`. Bitte `framework.trusted_proxies` (z. B. über `TRUSTED_PROXIES=REMOTE_ADDR` bzw. die private Adresse des Proxys) und `trusted_headers` mit `x-forwarded-proto`, `x-forwarded-host` und `x-forwarded-for` setzen. Sonst entstehen http-Links, Weiterleitungen und Cookies ohne `Secure`.
2. **`/core/login` antwortet mit 500:** `Cache key "page_core/login" contains reserved characters "{}()/\@:"`. Der Seiten-Cache verwendet den Pfad ungefiltert als Schlüssel. Bitte den Schlüssel bereinigen, z. B. `'page_'.hash('xxh128', $path)`.
3. **`/` antwortet mit Status 500**, die Seite selbst zeigt aber „403 – Seite nicht veröffentlicht“. Eine nicht veröffentlichte Seite sollte mit 403 oder 404 antworten, nicht mit 500. Sonst meldet unser Monitoring die Website als gestört.

### 8.8 Exit-Code von `core:install` (2026-12-17)

Auf dem echten Host (Bundle `dev-main a68a9f6`) brach die Installation nach `core:install` ab, obwohl Schema, CoreOptions und JWT-Schlüssel angelegt waren. Die Meldung `1007 Can't create database` ist dabei nur ein Hinweis, nicht die Ursache. Die Ursache steht in `src/Command/CoreInstallCommand.php`: Nach dem JWT-Schritt steht `return true;` (im Fehlerfall `return false;`). Bei einer Methode mit Rückgabetyp `int` wird `true` zu 1, also zu „fehlgeschlagen“. Der Code danach („2. Schritt abgeschlossen!“, `return Command::SUCCESS;`) wird nie erreicht. Bitte ändern: `return Command::SUCCESS;` bzw. `return Command::FAILURE;`. Bis dahin prüft unser Skript das Ergebnis selbst (Wunsch 7 in 8.6).
