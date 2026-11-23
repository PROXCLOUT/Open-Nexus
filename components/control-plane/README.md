# Komponente: Control Plane

Produktlogik, öffentliche API (`contracts/openapi.yaml`), Rechte, Soll-Zustand, Jobs, Audit, Reconciler, Ereignisse und Benachrichtigungen.

| | |
|---|---|
| Status | Phase 2: Kunden, Servicepläne, Abonnements, Services, Domains, Sicherungen, Server (Nodes). KI und Automatisierungen folgen in Phase 3 (heute `501 feature.not_available`) |
| Technik | PHP 8.4, Symfony 8 (modularer Monolith), Doctrine ORM, Messenger (Doctrine-Transport), PostgreSQL (Produktion) / SQLite (Entwicklung, Tests) |
| Spezifikation | [docs/architecture/control-plane.md](../../docs/architecture/control-plane.md), [ADR-0007](../../docs/decisions/adr-0007-panel-structure.md) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml), [nexusd-ops.md](../../contracts/nexusd-ops.md), [events.md](../../contracts/events.md), [webhooks.md](../../contracts/webhooks.md), [update-feed.md](../../contracts/update-feed.md), [i18n.md](../../contracts/i18n.md) |

## Grenzen

- PHP läuft nie als root und startet keine Prozesse (kein `exec`/`shell_exec`).
- Jede Wirkung auf einen Host geht über nexusd: signierte (Ed25519), typisierte Operationen, **eine Instanz je Node**.
- UI, CLI und MCP nutzen dieselbe API; ein Panel, Rechte aus der Rolle.
- Server senden Schlüssel + Parameter, nie Sätze. Übersetzt wird nur der `title` der Fehler und der Text der E-Mails.
- Kein Redis, kein RabbitMQ: PostgreSQL ist die Job-Queue.

## Modulkarte

```text
src/
  Api/            ApiController, Body (die eine Validierung), Page (page/perPage/q/sort), Plan, Op (Route = operationId + Fähigkeit),
                  problem+json (ExceptionListener), LocaleResolver
  Security/       Capabilities (die EINE Fähigkeiten-Karte), Role, Grants, Access (404/403 an einer Stelle), CapabilityListener,
                  Visibility (Sichtbarkeit in Listen), Secrets (AES-256-GCM), Token, Bearer-Authenticator
  Identity/       Anmeldung, Einladung annehmen, /me, Members (Benutzer eines Kunden/Abonnements, Einladung per E-Mail)
  Customer/       Kunden, Sperren, Kundenbenutzer (+ Jobs)
  Plan/           Servicepläne, Limits
  Subscription/   Abonnements, Usage (Limits), Platzierung/Anlage, Sperren, Plan-/Limitwechsel, Umzug (CellMover), Team
  Service/        Services (website/app/database/catalog), Umgebung (EnvStore), Deployments, Rollback, Datenbankpasswort
  Catalog/        statischer Katalog (WordPress, Nextcloud, Vaultwarden, n8n, Activepieces, Uptime Kuma, Plausible; Compose-Vorlagen sind Platzhalter)
  Domain/         Domains, TXT-Nachweis, Routen (DomainRouter), DNS
  Backup/         Sicherungen, Restore, Restore-Test, Aufbewahrung (Reconciler)
  Node/           Nodes, Join-Tokens, Registrierung, NodeMonitor (Gesundheit, Key-Pinning), CellScanner (Soll/Ist je Node)
  Nexusd/         NexusdClients (je Node), NexusdClient, Signer, Cells (die Nahtstelle zur Zelle, siehe unten)
  Job/            JobQueue, RunJobHandler, JobAction (je Modul eine Klasse für mehrere Jobtypen), JobController
  Event/          Events (der eine Publisher), EventCatalog (events.md), Recipients, EventPublished
  Notification/   Dispatcher (E-Mail, Webhooks, Ruhezeiten), Feed, Einstellungen, WebhookController, Delivery/*
  Help/           Hilfeanfragen mit technischem Kontext
  Update/         UpdateChecker (signierter Feed), Wartungsfenster, Auto-Updates, System-Endpunkte (Audit, Updates, Wartung)
  Overview/       Übersicht (rollenabhängig), Suche
  Reconcile/      periodische Abgleichung (nexus:reconcile)
  Placeholder/    501-Platzhalter für KI/Automatisierungen/Gateway (Phase 3)
  Entity/         alle Doctrine-Entitäten (ULID-Ids)
  Console/        nexus:* Befehle
translations/     messages.{de,en,fr,es}.yaml (Fehlertitel, Plan-Schritte, E-Mails; fr/es = englische Platzhalter)
fixtures/update-feed/   unsignierte Dev-Feeds (versioniert); signierte Kopien entstehen in var/update-feed/ (nicht versioniert)
migrations/       eine Anfangsmigration (Schema-API, läuft auf PostgreSQL und SQLite)
```

### Vertrag und Code bleiben synchron

Jede Operation ist ein Attribut `#[Op('GET', '/customers', 'listCustomers', 'customer.read')]`: Die Route heißt wie die `operationId` und trägt die Fähigkeit aus `x-capability`. `tests/Contract/ContractTest` liest `contracts/openapi.yaml` und prüft für alle 150 Operationen: geroutet, Pfad, Methode, Fähigkeit gleich, Fähigkeit in der Karte `Security/Capabilities`; und dass keine Route außerhalb des Vertrags existiert. Eine Änderung am Vertrag ohne Code (oder umgekehrt) bricht den Test.

Zugriff: `CapabilityListener` verweigert vor dem Controller, wenn der Benutzer die Fähigkeit nirgends hat; `Access::load()` lädt die Ressource, antwortet `404` für Unsichtbares und `403` für Sichtbares ohne Fähigkeit am konkreten Kunden/Abonnement. Listen werden mit `Visibility` auf Sichtbares eingeschränkt. Betreiber sehen alles; Kunden-Inhaber/-Admins alle Abonnements ihres Kunden; Teammitglieder ihr Abonnement. Einladungen gewähren nichts, bis sie angenommen sind.

### Nahtstelle zur Zelle

Alles, was einen Zellnamen, den Node einer Zelle oder einen nexusd-Aufruf mit `cell` braucht, geht über `Nexusd\Cells` (`name()`, `node()`, `client()`, `call()`, `cell()`). Aufrufer übergeben die Ressource, die sie haben (Abonnement, Service, Domain, Sicherung). Heute ist das Abonnement die Zelle; kommt eine Projektebene dazu, ändert sich nur `Cells::owner()`.

### Ereignisse

`Event\Events::publish($key, $params, $ids, $dedupeKey)` ist der einzige Weg, ein Ereignis auszulösen. Schweregrad, Zielgruppe und Link kommen aus `EventCatalog` (= [events.md](../../contracts/events.md), per Test geprüft; ein unbekannter Schlüssel ist ein Fehler). Es wird als `Entity\Event` gespeichert und als `EventPublished` verteilt: `Notification\Dispatcher` (E-Mail, ausgehende Webhooks) hört darauf, die Automatisierungs-Engine (Phase 3) abonniert dasselbe, ohne dass Aufrufer sich ändern. Audit schreibt eine einzige Klasse (`Audit\Audit`).

### Jobs

Schreibende Endpunkte legen eine `Job`-Zeile an (`202`, `Location`, `Job.resource`). Je Modul bearbeitet eine Klasse mehrere Jobtypen (`SubscriptionJobs`, `ServiceJobs`, `DeployJobs`, `BackupJobs`, `DomainJobs`, `CustomerJobs`, `MoveJobs`, `ApplySystemUpdate`). Wiederholbare Fehler (nexusd nicht erreichbar, 5xx, Abonnement noch in Einrichtung) werden bis zu 3-mal wiederholt, alle anderen beenden den Job sofort. nexusd-Aufrufe tragen die deterministische `requestId` `<jobId>:<schritt>` (höchstens 64 Zeichen). Einmalig lesbare Geheimnisse (Datenbankpasswort) liegen verschlüsselt am Job und erscheinen in `GET /jobs/{id}` unter `result.secrets` nur beim ersten Abruf des auslösenden Benutzers.

Zusätzlich zur Liste im Vertrag gibt es den Jobtyp `domain.route` (Route setzen/entfernen, wenn eine Domain verifiziert oder umgehängt wird).

Reihenfolge laut nexusd-Klarstellung: erst `workload.deploy`, dann `route.set` (sonst `service.not_found`). Umgebungsvariablen erreichen nexusd nur mit `workload.deploy`; ein Neustart nach Änderung der Umgebung deployt daher dieselbe Revision erneut (ohne neues Deployment und ohne Sicherung).

### Server (Nodes)

Der lokale Node wird beim ersten Zugriff (und durch `nexus:dev:seed`) aus `NEXUSD_URL` angelegt. Weitere Nodes: `POST /system/nodes/join-tokens` (Token und Befehl `nexusd join --panel <URL> --token …` einmalig), `nexusd join` ruft `POST /nodes/register` (Token wird atomar verbraucht, Ed25519-Schlüssel wird gepinnt). `nexus:reconcile` (`NodeMonitor`) vervollständigt den Beitritt (`node.info`, Schlüsselvergleich, `node.joined`), pollt `host.health` und setzt Nodes nach 3 verpassten Abfragen auf `offline`. Platzierung: `web`-Node, online, mit den wenigsten Zellen. Umzug (`cell.export`/`cell.import`) und Leeren (`drain`) verschieben je Abonnement.

## Lokal starten

```bash
export PATH=$HOME/.local/bin:$PATH
composer install
rm -f var/data.db                              # nach dem Umbau auf das neue Modell: frische Datenbank
bin/console doctrine:migrations:migrate -n     # SQLite: var/data.db
bin/console nexus:dev:seed                     # Pläne, Kunden, Benutzer, Abonnements
bin/console nexus:dev:sign-feed                # signierter Dev-Update-Feed nach var/update-feed/ (nichts Versioniertes wird verändert)

cd ../nexusd && make run-dev                   # 127.0.0.1:7701, Schlüssel ../nexusd/.dev/nexusd-client.key
php -S 127.0.0.1:8080 -t public                # API
bin/console messenger:consume async delivery -vv # Worker (Jobs und Zustellung!)
```

Oder alles zusammen: `scripts/dev.sh`. Ohne Worker bleiben Abonnements `provisioning`. Prüfen: `curl localhost:8080/api/v1/health`.

Demo-Zugänge (nur Entwicklung): `admin@example.test`/`admin` (Betreiber), `kunde@example.test`/`kunde` (Inhaber „Bäckerei Müller“, Plan Starter, Website + Domain), `agentur@example.test`/`agentur` (Inhaber „Agentur Nord“, Plan Developer, App aus Git + PostgreSQL), `dev@example.test`/`dev` (Entwickler im Abonnement „Agentur Shop“). Mit `NEXUSD_URL_2=http://127.0.0.1:7702` legt der Seed einen zweiten Node an.

Produktion: Worker und Timer als systemd-Dienste unter einem unprivilegierten Benutzer: `messenger:consume async delivery --time-limit=3600`, stündlich (oder öfter) `nexus:updates:check` und `nexus:reconcile`, alle paar Minuten `nexus:maintenance:run`.

## Umgebungsvariablen

| Variable | Standard | Bedeutung |
|---|---|---|
| `APP_ENV` / `APP_SECRET` | `dev` / Dev-Wert | In Produktion `prod` und eigenes Geheimnis (auch Schlüssel für gespeicherte Geheimnisse) |
| `DATABASE_URL` | SQLite `var/data.db` | Produktion: `postgresql://user:pw@host:5432/db?serverVersion=16&charset=utf8` |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default?auto_setup=0` | Queue in derselben Datenbank |
| `NEXUSD_URL` | `http://127.0.0.1:7701` | lokaler Node (wird als Node angelegt), oder `unix:///run/nexusd/nexusd.sock` |
| `NEXUSD_URL_2` | leer | nur Entwicklung: zweiter (Fake-)Node für den Seed |
| `NEXUSD_KEY` | `../nexusd/.dev/nexusd-client.key` | PKCS#8-PEM (Ed25519); signiert für alle Nodes; der öffentliche Teil geht an beitretende Worker |
| `NEXUS_WG_NETWORK` / `NEXUS_WG_PUBLIC_KEY` / `NEXUS_WG_ENDPOINT` | `10.77.0` / leer / leer | WireGuard-Netz (Control Plane = .1), Schlüssel und Endpunkt, die beitretende Worker erhalten |
| `NEXUS_UPDATE_FEED` | `var/update-feed` | Verzeichnis oder `https://`-URL des Feeds (`http://` wird abgelehnt) |
| `NEXUS_UPDATE_PUBKEY` | dev: `var/update-feed/dev-update.pub` | **In Produktion Pflicht**, kein Standardwert. PEM-Text oder Pfad |
| `NEXUS_UPDATE_MAX_AGE_DAYS` | `14` | Feeds mit älterem `generatedAt` werden verworfen (und nie älter als der zuletzt gesehene) |
| `NEXUS_BASE_DOMAIN` | `nexus.localhost` | Plattform-Adresse eines Services: `<service>.<abonnement>.<domain>` (vorab verifiziert) |
| `NEXUS_PUBLIC_IPV4` / `NEXUS_PUBLIC_IPV6` / `NEXUS_EDGE_HOSTNAME` | leer | Ziel für A-/AAAA-/CNAME-Eintrag eigener Domains |
| `DEFAULT_URI` | `http://localhost` | Panel-Adresse (Links in E-Mails, Installationsbefehl, reservierter Host) |
| `MAILER_DSN` / `MAILER_FROM` | `null://null` / `nexus@localhost` | Symfony-Mailer für Benachrichtigungen und Einladungen |
| `NEXUS_WEBHOOK_ALLOW_PRIVATE` | `0` | **Nur Entwicklung:** erlaubt Webhooks an `http`/private Adressen (in `prod` wirkungslos) |

## Befehle

| Befehl | Zweck |
|---|---|
| `nexus:user:create <email> <name> [--operator] [--locale=de] [--password=…]` | Benutzer anlegen |
| `nexus:dev:seed` | Demo-Daten, idempotent, nicht in `prod` |
| `nexus:dev:sign-feed` | signiert `fixtures/update-feed/*.json` mit dem Dev-Schlüssel (`var/dev-update.key`) nach `var/update-feed/` (nur Entwicklung) |
| `nexus:updates:check` | Feed prüfen (Signatur, Frische), einmal je Version benachrichtigen |
| `nexus:maintenance:run` | Sicherheitsupdate im Wartungsfenster automatisch einspielen, Kunden vorab informieren |
| `nexus:reconcile` | Nodes abfragen, Drift melden (`cell.drift`), Domain-Nachweise prüfen (7 Tage), Service-Gesundheit, Sicherungs-Aufbewahrung, abgelaufene Tokens löschen |
| `messenger:consume async delivery` | Worker für Jobs (`async`) und E-Mail/Webhook-Zustellung (`delivery`) |

## Tests

```bash
bin/phpunit
```

WebTestCase gegen SQLite, `sync://`-Transport und ein In-Memory-`FakeNexusd` je Node (`tests/Support`, setzt `contracts/nexusd-ops.md` samt Klarstellungen um). Abgedeckt: Vertrag ↔ Code (alle Operationen, Fähigkeiten), Isolation zwischen Kunden für jede Ressourcenart, Betreiber-Endpunkte, Rollen, Login-Rate-Limit, Einladung (einmalig), Plan-und-Bestätigen, Abonnement anlegen/Plan wechseln/sperren/umziehen/leeren/löschen, Services aller Arten (Deploy vor Route, Umgebung mit Geheimnissen, Rollback, Datenbankpasswort einmalig), Domains (Nachweis, Ablauf, reserviert), Sicherungen (Restore-Test, letzte geprüfte Sicherung, Aufbewahrung), Nodes (Join-Token einmalig, Key-Pinning, Offline/Recovery), Ereigniskatalog gegen events.md und Wörterbücher, Zustellung (E-Mail, Ruhezeiten, Webhook-Signatur, SSRF-Schutz), Update-Feed (Signatur, Frische, Rollback) und Wartungsfenster, Seed.

## Bewusst nicht enthalten

- KI-Modul und Automatisierungs-Engine (Phase 3): alle zugehörigen Operationen antworten `501 feature.not_available`
- CPU-/Speicher-/Plattenmessung je Abonnement (`usage` meldet 0/`null`), HTTP-Sonde der Gesundheitsprüfung
- geplante Sicherungen (`kind: scheduled`) ohne Zeitplan; Passkeys; Push-Zustellung
- der Reconciler korrigiert nicht, er meldet nur Drift
- `fr`/`es`: Dateien mit englischem Platzhaltertext
