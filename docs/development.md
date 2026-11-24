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
  nexusd/                   Host-Agent (Go, nur Standardbibliothek)
  control-plane/            API, Rechte, Jobs, Audit, Reconciler (Symfony 8.1, PHP 8.4)
  ui/                       Studio, Workbench, Operator (Vue 3 + TypeScript)
  os-image/, connectors/    noch Platzhalter
scripts/dev.sh              startet den gesamten Entwicklungsstack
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

## Starten und Stoppen

```sh
scripts/dev.sh
```

Das Skript startet nexusd (Fake-Backend), die PHP-API, den Worker (`messenger:consume async delivery`) und den Vite-Dev-Server. Beim ersten Lauf werden Migrationen ausgeführt und `nexus:dev:seed` aufgerufen. Logs liegen unter `.dev/logs/`.

| Dienst | Adresse |
|---|---|
| UI | http://localhost:5173 |
| Control Plane (API) | http://127.0.0.1:8080 (Health: `/api/v1/health`) |
| nexusd (fake) | http://127.0.0.1:7701 |

Demo-Zugänge (nur Entwicklung): `admin@example.test` / `admin` (Operator), `kunde@example.test` / `kunde` (Inhaber), `agentur@example.test` / `agentur` (Inhaber), `dev@example.test` / `dev` (Entwickler).

Stoppen mit `Ctrl+C`; das Skript beendet dabei die gesamte Prozessgruppe.

Zurücksetzen: Stack stoppen, `components/control-plane/var/data.db` löschen, `.dev/state` im nexusd-Verzeichnis löschen und `scripts/dev.sh` erneut starten.

## Tests

| Komponente | Befehl | Umfang |
|---|---|---|
| nexusd | `make -C components/nexusd test` | `go vet` und `go test ./...` |
| Control Plane | `components/control-plane/bin/phpunit` | WebTestCase gegen SQLite, `sync://`-Transport und `FakeNexusd` |
| CLI | `make -C components/cli test` | `go vet` und `go test ./...` gegen `httptest`-Server |
| UI | `cd components/ui && npm test` | Vitest: Sprachdateien, Schlüsselgleichheit, keine festen Texte in Templates |

Die Control-Plane-Tests decken unter anderem Login, Rechte, Projekt → Job → Zelle, Deploy mit `pre-deploy`-Snapshot, Plan-und-Bestätigen, Update-Prüfung und Reconciler ab. Es gibt noch keine Browser-End-to-End-Tests.

Vor einem Commit: alle Befehle der betroffenen Komponenten ausführen. `npm run build` prüft zusätzlich die Typen (`vue-tsc`).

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

- Die Backends `incus` und Caddy in nexusd sind ungetestete Gerüste; lauffähig ist nur `fake`.
- PostgreSQL ist als Zielsystem vorgesehen, getestet wird auf SQLite.
- Passkeys und Push-Benachrichtigungen fehlen (E-Mail, Webhooks, Ruhezeiten und automatische Sicherheitsupdates im Wartungsfenster sind umgesetzt, siehe [contracts/webhooks.md](../contracts/webhooks.md)). Vollständige Liste: [components/control-plane/README.md](../components/control-plane/README.md).
