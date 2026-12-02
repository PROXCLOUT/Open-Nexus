# Entwicklung: Lokaler Start und Arbeitsweise

Dieser Leitfaden beschreibt, wie der lauffähige Kern von OpenNexus OS lokal gebaut, gestartet und getestet wird. Er gilt für Entwicklung, nicht für Produktion.

## Voraussetzungen

| Werkzeug | Version | Zweck |
|---|---|---|
| Go | 1.24 oder neuer (`components/nexusd/go.mod`) | nexusd |
| PHP | 8.4 (Composer: `>=8.4`) | Control Plane |
| Composer | 2.x | PHP-Abhängigkeiten |
| Node.js | 20 LTS | UI (Vite, Vitest) |
| make | beliebige Version | Build und Start von nexusd, Build der CLI |

Ohne Root-Rechte lassen sich die Werkzeuge nach `~/.local` installieren. `scripts/dev.sh` setzt `PATH` bereits auf `~/.local/bin`.

### Toolchain ohne root installieren

**Go** (Tarball von go.dev, entpackt nach `~/.local/opt`):

```sh
mkdir -p ~/.local/opt ~/.local/bin
GOV=$(curl -s 'https://go.dev/VERSION?m=text' | head -1)   # aktuelle Version, mind. 1.24
curl -sL https://go.dev/dl/$GOV.linux-amd64.tar.gz | tar xz -C ~/.local/opt
ln -sf ~/.local/opt/go/bin/go ~/.local/opt/go/bin/gofmt ~/.local/bin/
```

**PHP 8.4** (statisches CLI-Binary von dl.static-php.dev, nach `~/.local/bin/php`):

```sh
# Neueste 8.4.x-CLI-Datei ermitteln und nach ~/.local/bin entpacken (liefert ~/.local/bin/php)
F=$(curl -s https://dl.static-php.dev/static-php-cli/common/ | grep -o 'php-8\.4\.[0-9]*-cli-linux-x86_64\.tar\.gz' | sort -V | tail -1)
curl -sL https://dl.static-php.dev/static-php-cli/common/$F | tar xz -C ~/.local/bin
php -v          # muss 8.4.x melden
php -m          # Erweiterungen prüfen (u. a. openssl mit Ed25519, pdo_sqlite, pdo_pgsql)
```

**Composer** (Phar von getcomposer.org):

```sh
curl -fsSL https://getcomposer.org/composer-stable.phar -o ~/.local/bin/composer
chmod +x ~/.local/bin/composer
composer --version
```

**Node.js 20 LTS:** über den Paketmanager oder einen Node-Tarball nach `~/.local/opt/node` installieren und `bin/` in `~/.local/bin` verlinken.

Prüfung aller Werkzeuge:

```sh
export PATH="$HOME/.local/bin:$PATH"
go version && php -v | head -1 && composer --version && node -v && make -v | head -1
```

## Repository-Aufbau

```text
contracts/                  verbindliche Schnittstellen (zuerst ändern)
  openapi.yaml              öffentliche REST-API v1
  nexusd-ops.md             signierte Host-Operationen
  update-feed.md            signierter Update-Feed
  i18n.md                   Mehrsprachigkeit
components/
  nexusd/                   Host-Agent (Go, nur Standardbibliothek; Backends fake, incus)
  control-plane/            API, Rechte, Jobs, Audit, Reconciler (Symfony 8.1, PHP 8.4)
  ui/                       Studio, Workbench, Operator (Vue 3 + TypeScript)
  cli/                      CLI `nexus` (Go, gegen den Vertrag)
  edge-caddy/, default-pages/  Caddy-Build für die Edge-Zelle, Standardseiten
  os-image/, connectors/    noch Platzhalter (Image nie gebaut)
scripts/dev.sh              startet den gesamten Entwicklungsstack (Vordergrund)
scripts/opennexus.sh        Betriebsbefehl `opennexus` (siehe docs/betrieb/opennexus-befehl.md)
docs/                       Konzept, ADRs, Roadmap
.dev/                       Laufzeitdaten des Entwicklungsstacks (Logs, nicht versioniert)
```

## Einmalige Einrichtung

```sh
export PATH="$HOME/.local/bin:$PATH"
cd components/control-plane && composer install && cd -
cd components/ui && npm install && cd -
```

Die Datenbank (`components/control-plane/var/data.db`) legt `scripts/dev.sh` beim ersten Start selbst an (Migration und Demodaten).

## Make-Ziele (Einstieg)

Im Wurzelverzeichnis: `make help` listet alles. Alles läuft nacheinander (`.NOTPARALLEL`) und mit wenig Parallelität; die Test-VM hat 10,6 GB RAM und 4 GB Swap, trotzdem keine zwei schweren Läufe gleichzeitig.

| Ziel | Wirkung |
|---|---|
| `make dev` | Dev-Stack im Vordergrund (`scripts/dev.sh`); auf der Test-VM stattdessen die Systemd-Einheit, siehe unten |
| `make build` | nexusd + nexus-relay (`-trimpath`, Versionsstempel `-X main.version`), CLI `nexus`, UI (`vue-tsc` + `vite build`, ohne Source-Maps) |
| `make test-fast` | **nur geänderte Dateien** (gegen `main`, plus nicht eingecheckte): `go vet`/`go test -p 2` der betroffenen Pakete, `vitest related --maxWorkers=2`, `phpunit --filter <Testklassen>` (geänderte Tests und Tests, die den Klassennamen einer geänderten Quelldatei nennen), `ContractTest` bei Vertragsänderung, `bash -n` + Skript-Tests. `bash scripts/test-fast.sh --dry-run` zeigt nur, was liefe; `--base <ref>` ändert den Vergleich |
| `make test-all` | Skript-Tests, Go (nexusd + CLI), UI (Vitest + `vue-tsc`), PHPUnit komplett nacheinander. PHPUnit allein ca. 40 Minuten: nur auf einer ruhigen VM |
| `make test-go` / `test-ui` / `test-php` / `test-scripts` | einzeln; `test-scripts`: `bash -n` aller Skripte, Tests von `opennexus` und `host-setup.sh --dry-run` |
| `make lint` | `bash -n` (+ `shellcheck`, wenn installiert), `go vet` + `gofmt -l`, `vue-tsc`, `php -l` und `lint:container`/`lint:yaml` |
| `make build-nexusd` / `build-cli` / `build-ui` | einzelne Bausteine bauen |
| `make nexusd-install` | baut nexusd und **zeigt** den Einspiel-Befehl (`sudo opennexus update nexusd --from … --sha256 …`); mit `NEXUSD_INSTALL=1` führt er ihn aus (nur der Betreiber hat sudo) |
| `make worker-reload` | lädt den Dev-Worker neu (siehe unten) |
| `make clean-logs` | kürzt Dev-Logs |

**Geschwindigkeit.** Go nutzt den Build-Cache von selbst (`go env GOCACHE`); bleib beim selben Checkout/Pfad, dann sind Neubauten inkrementell. `GO_P=2` und `VITEST_W=2` begrenzen die Parallelität (`make test-go GO_P=1`, wenn nebenbei andere Arbeit läuft). Composer in Produktion: `--no-dev --classmap-authoritative` (`scripts/build-panel-release.sh`); lokal reicht `composer install` (der Autoloader wird bei Bedarf mit `composer dump-autoload -o` optimiert). Vite: Source-Maps und Größenbericht sind im Build ausgeschaltet, Monaco ist bewusst ein großer, träge geladener Chunk.

**PHPUnit.** `components/control-plane/phpunit.dist.xml` setzt 512 MB `memory_limit`; `make test-php` ruft `php -d memory_limit=512M vendor/bin/phpunit --no-coverage`. PHPUnit hat keine eigene Parallelität und die Tests teilen sich **eine SQLite-Datei**: nie zwei PHPUnit-Läufe gleichzeitig (auch nicht aus zwei Terminals oder zwei Worktrees mit demselben `var/`). Gezielt: `vendor/bin/phpunit --filter KlasseTest` oder `--filter 'KlasseA|KlasseB'`; ohne Coverage (`--no-coverage`), das spart Speicher. Nie PHPUnit, Go-Vollbuild und Vite-Build zugleich auf der Test-VM.

## Die Dev-VM (opennexus-dev.service)

Auf der Test-VM (Debian 13, 10,6 GB RAM, 4 GB Swap) läuft der Dev-Stack mit dem **echten** nexusd als Dienst, damit er einen Neustart überlebt. Die Einheit ist der übliche Weg dort; `scripts/dev.sh` von Hand ist nur für den Entwicklungsrechner gedacht. Ob das Panel öffentlich läuft und was noch fehlt: [status.md](status.md).

1. Einmalig (root): `sudo bash scripts/dev-autostart/install-dev-autostart.sh <benutzer> [repo-pfad] [--now]` schreibt `/etc/systemd/system/opennexus-dev.service` (Benutzer, Pfad eingesetzt) und legt `~/.config/opennexus/dev.env` aus `scripts/dev-autostart/dev.env.example` an.
2. `~/.config/opennexus/dev.env` (systemd-`EnvironmentFile`, `KEY=wert`, **keine Geheimnisse**): `NEXUS_REAL_NEXUSD=1`, `NEXUS_UI_PORT=18173`, `NEXUS_UI_ALLOWED_HOSTS=panel.example.com`, optional `NEXUS_UI_HOST`, `NEXUS_DEV_LOG_MAX_MB`. `NEXUSD_URL`/`NEXUSD_KEY` bleiben wie bisher in `components/control-plane/.env.local`.
3. Betrieb: `sudo systemctl start|stop|restart opennexus-dev`, Log `journalctl -u opennexus-dev` (ohne sudo: `sg systemd-journal -c "journalctl -u opennexus-dev"`), Dateilogs in `.dev/logs/`.
4. Die Einheit ist absichtlich **entbehrlich**: `OOMScoreAdjust=500`, `MemoryHigh=1536M`, `MemoryMax=2G`. Bei Speichermangel stirbt zuerst der Dev-Stack, nie nexusd oder Incus.

**Worker neu laden (nach Änderungen an der Control Plane).** Der Worker läuft in `scripts/dev.sh` in einer Bash-Schleife (`while true; php … messenger:consume …; sleep 1; done`). Zum Neuladen **nur den php-Prozess** beenden, die Schleife startet ihn neu: `make worker-reload`. Niemals `pkill -f messenger` oder Ähnliches: das Muster steht auch in der Kommandozeile der Schleife (und der Einheit), die dann mitstirbt. Den ganzen Stack neu starten: `sudo systemctl restart opennexus-dev` (beendet die Prozessgruppe sauber, `KillMode=control-group`); von Hand gestartet: die Prozessgruppe von `scripts/dev.sh` beenden (`kill -- -<pgid>`).

**Logs wachsen nicht mehr unbegrenzt.** `scripts/dev.sh` kürzt alle Dateien unter `.dev/logs/` und `components/control-plane/var/log/` alle 5 Minuten auf die letzten 2 MB, sobald sie `NEXUS_DEV_LOG_MAX_MB` (Standard 20) überschreiten; Monolog schreibt in dev täglich rotiert (`dev-<datum>.log`, 3 Dateien, Stufe `info`, ohne Doctrine-Debug).

**nexusd auf der VM aktualisieren.** `make nexusd-install` (siehe oben); Host-Befehle: [betrieb/opennexus-befehl.md](betrieb/opennexus-befehl.md).

## Starten und Stoppen

Auf dem Entwicklungsrechner im Vordergrund:

```sh
make dev        # oder: scripts/dev.sh
```

Auf der Test-VM läuft der Dev-Stack als Dienst `opennexus-dev` (siehe unten). Ihn **nicht** zusätzlich von Hand starten: die Ports sind dann belegt.

Das Skript startet nexusd (Fake-Backend, außer mit `NEXUS_REAL_NEXUSD=1`), die PHP-API, den Worker (`messenger:consume async delivery`), die Zeitgeber (`nexus:reconcile`, Metriken, Backups, Updates …) und den Vite-Dev-Server. Beim ersten Lauf werden Migrationen ausgeführt und `nexus:dev:seed` aufgerufen. Logs liegen unter `.dev/logs/`.

| Dienst | Adresse |
|---|---|
| UI | http://localhost:5173 (Port `NEXUS_UI_PORT`; auf der Test-VM 18173) |
| Control Plane (API) | http://127.0.0.1:8080 (Health: `/api/v1/health`) |
| nexusd (fake) | http://127.0.0.1:7701 (echter nexusd auf dem Host: `127.0.0.1:7710`, Socket `/run/nexusd/nexusd.sock`) |

Demo-Zugänge (nur Entwicklung): `admin@example.test` / `admin` (Operator), `kunde@example.test` / `kunde` (Inhaber), `agentur@example.test` / `agentur` (Inhaber), `dev@example.test` / `dev` (Entwickler).

Stoppen mit `Ctrl+C`; das Skript beendet dabei die gesamte Prozessgruppe.

Zurücksetzen: Stack stoppen, `components/control-plane/var/data.db` löschen, `.dev/state` im nexusd-Verzeichnis löschen und `scripts/dev.sh` erneut starten.

## Tests

| Komponente | Befehl | Umfang |
|---|---|---|
| nexusd | `make -C components/nexusd test` (`make test-go` auch mit CLI) | `go vet` und `go test ./...` |
| Control Plane | `components/control-plane/bin/phpunit` | WebTestCase gegen SQLite, `sync://`-Transport und `FakeNexusd` |
| CLI | `make -C components/cli test` | `go vet` und `go test ./...` gegen `httptest`-Server |
| UI | `cd components/ui && npm test` | Vitest: Sprachdateien, Schlüsselgleichheit, keine festen Texte in Templates |

Die Control-Plane-Tests decken unter anderem Login, Rechte, Projekt → Job → Zelle, Deploy mit `pre-deploy`-Snapshot, Plan-und-Bestätigen, Update-Prüfung und Reconciler ab. Die Vertragsprüfung `ContractTest` zählt die Operationen aus `contracts/openapi.yaml` (aktuell 693). Browser-Tests sind Playwright (`playwright-core`, `@axe-core/playwright` in `components/ui`); sie sind kein `make`-Ziel.

Vor einem Commit: die Befehle der betroffenen Komponenten ausführen, oder `make test-fast` (nur geänderte Dateien). `npm run build` prüft zusätzlich die Typen (`vue-tsc`).

## CLI `nexus` gegen den Entwicklungsstack

```sh
make -C components/cli build                         # components/cli/bin/nexus
export PATH="$PWD/components/cli/bin:$PATH"
nexus login --server http://127.0.0.1:8080           # z. B. dev@example.test / dev
nexus projects list
nexus deploy Shop                                    # wartet auf den Job
nexus rollback Shop <deploymentId>                   # Plan, dann Bestätigung (oder --yes)
```

Für einen zweiten Stack auf anderen Ports (z. B. `php -S 127.0.0.1:28080`, nexusd `--listen 127.0.0.1:27701`, API mit `NEXUSD_URL=http://127.0.0.1:27701`) genügt ein anderer `--server`; mit `XDG_CONFIG_HOME` bleibt die Konfiguration getrennt. Das CLI spricht nur die öffentliche API; Details: [components/cli/README.md](../components/cli/README.md).

## Update-Benachrichtigungen in der Entwicklung

Der **signierte** Update-Feed liegt lokal unter `components/control-plane/var/update-feed/` (gitignoriert; Standard der Entwicklung: `NEXUS_UPDATE_FEED=var/update-feed` in `.env.dev`). Je Kanal gibt es dort `stable.json`, `candidate.json`, `edge.json` plus Signaturen `*.json.sig`. Die Dateien unter `components/control-plane/fixtures/update-feed/` sind die **unsignierten JSON-Vorlagen** (versioniert); der Public Key ist `dev-update.pub`.

```sh
cd components/control-plane
bin/console nexus:dev:sign-feed     # fixtures/ -> var/update-feed/: frisches generatedAt, Signatur mit dem Dev-Schlüssel
bin/console nexus:updates:check     # Feed prüfen, Signatur verifizieren, Benachrichtigung anlegen (idempotent je Version)
bin/console nexus:vulnerabilities:check  # Schwachstellen-Feed (var/update-feed/vulnerabilities.json, von nexus:dev:sign-feed signiert) laden und abgleichen
```

`scripts/dev.sh` ruft `nexus:dev:sign-feed` bei jedem Start auf; versionierte Dateien bleiben dabei unberührt. Ein Testszenario:

1. Eine neue Version in eine Vorlage unter `fixtures/update-feed/` eintragen (z. B. in `stable.json` ein Release `0.3.0` mit `"security": true`).
2. `bin/console nexus:dev:sign-feed` ausführen. Der Befehl setzt `generatedAt` neu (Feeds älter als `NEXUS_UPDATE_MAX_AGE_DAYS` werden verworfen) und signiert mit dem privaten Dev-Schlüssel `var/dev-update.key` (gitignoriert, wird bei Bedarf erzeugt); er ist nie für Produktion gedacht.
3. `bin/console nexus:updates:check` ausführen. Als Operator (`admin@example.test`) erscheint die Notification in der Glocke, bei Sicherheitsupdates zusätzlich das Banner.
4. Einspielen über die Operator-Ansicht (Plan, dann Bestätigen) oder `POST /api/v1/system/updates/apply`. Automatisch eingespielt werden nur Sicherheitskorrekturen im Wartungsfenster; `POST /api/v1/system/updates/postpone` verschiebt das.

Ungültige Signaturen verwerfen den Feed und erzeugen `update.feed_invalid`. Die Fixtures niemals direkt als `NEXUS_UPDATE_FEED` verwenden (sie sind unsigniert).

## Eine Sprache hinzufügen

Regeln: [contracts/i18n.md](../contracts/i18n.md). Ablauf für z. B. `it`:

1. `components/ui/src/i18n/it.json` mit allen Schlüsseln aus `de.json` anlegen (fehlende Schlüssel fallen auf `en` zurück).
2. In `components/ui/src/i18n/index.ts` importieren und in `LOCALES` eintragen.
3. Den Code in `contracts/openapi.yaml` bei `Locale` aufnehmen (Vertrag zuerst), dann `npm run gen:api`.
4. Optional: `components/control-plane/translations/messages.it.yaml` für Fehlertitel anlegen.
5. `npm test` ausführen.

## Vertragsorientierter Arbeitsablauf

1. **Vertrag ändern:** `contracts/openapi.yaml` (bzw. `nexusd-ops.md`, `security-rules.md`, `audit-events.md`, `error-states.md`, `update-feed.md`, `i18n.md`, `events.md`).
2. **UI-Typen neu erzeugen:** `cd components/ui && npm run gen:api` (schreibt `src/api/schema.d.ts`).
3. **Control Plane implementieren:** Controller, Job-Aktion und Test. Neue Endpunkte müssen im OpenAPI-Vertrag stehen, bevor sie implementiert werden.
4. **nexusd erweitern** (falls nötig): neue Operation mit festem Typ in `internal/ops`, Backend-Umsetzung, Test.
5. **UI anpassen:** nur über den typisierten Client, Texte über Schlüssel.
6. Tests aller betroffenen Komponenten ausführen.

## Grundsätze

- **Reduziert:** kleinste sinnvolle Änderung; keine Funktionen auf Vorrat.
- **Keine Shell-Ausführung:** weder in PHP (`exec`, `shell_exec`, Backticks) noch in nexusd. Jede Host-Wirkung ist eine typisierte, signierte Operation.
- **PHP nie als root:** Geschäftslogik liegt in der Control Plane; privilegierte Arbeit nur in nexusd.
- **UI nur über die öffentliche API:** keine versteckten Endpunkte, keine Umgehung über Datenbankzugriff.
- **Server senden Schlüssel + Parameter**, nie fertige Sätze.
- **Keine Secrets im Repository.** `.env`-Dateien mit Entwicklungswerten sind die Ausnahme; `*.key` außerhalb von `.dev/` nie einchecken.

## Bekannte Grenzen

- `fake` ist das Entwicklungs-Backend von nexusd. Das Backend `incus` läuft auf der Test-VM; was dort getestet ist und was nicht, steht in [status.md](status.md) (Abschnitte 4 und 5).
- In der Entwicklung läuft die Control Plane auf SQLite. Jede Verbindung setzt `busy_timeout` (15 s) und `journal_mode = WAL` (`SqlitePragmasMiddleware`), damit Web-Anfragen und Worker parallel schreiben können, ohne „database is locked“ zu melden. Produktion ist PostgreSQL in der Zelle `p-panel` (ADR-0022); diese Installation ist noch nicht auf einem echten Host gelaufen.
- Push-Benachrichtigungen fehlen. E-Mail und Webhooks sind umgesetzt, siehe [contracts/webhooks.md](../contracts/webhooks.md). Vollständige Liste: [components/control-plane/README.md](../components/control-plane/README.md).
