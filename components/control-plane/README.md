# Komponente: Control Plane

Produktlogik, öffentliche API (`contracts/openapi.yaml`), Rechte, Soll-Zustand, Jobs, Audit, Reconciler, Ereignisse und Benachrichtigungen.

| | |
|---|---|
| Status | Phase 3 Teil A: Modell **Kunde → Abonnement → Projekt → Umgebung → Services/Domains/Sicherungen**, Store und Erweiterungen, Topologie, Verifikation von Deployments, Wiederherstellungs-Pläne mit Auswirkung, Fehlerzustände. Sicherheitszentrale, Anmeldung (MFA, Passkeys, erneute Bestätigung), Audit-Kette, KI, Automatisierungen und die später beschriebenen Bereiche sind geroutet und antworten `501 feature.not_available` |
| Technik | PHP 8.4, Symfony 8 (modularer Monolith), Doctrine ORM, Messenger (Doctrine-Transport), PostgreSQL (Produktion) / SQLite (Entwicklung, Tests) |
| Spezifikation | [docs/architecture/control-plane.md](../../docs/architecture/control-plane.md), [ADR-0007](../../docs/decisions/adr-0007-panel-structure.md), [ADR-0010](../../docs/decisions/adr-0010-project-layer-fortress.md), [ADR-0011](../../docs/decisions/adr-0011-environments-security-contracts.md) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml), [nexusd-ops.md](../../contracts/nexusd-ops.md), [events.md](../../contracts/events.md), [error-states.md](../../contracts/error-states.md), [webhooks.md](../../contracts/webhooks.md), [update-feed.md](../../contracts/update-feed.md), [i18n.md](../../contracts/i18n.md) |

## Grenzen

- PHP läuft nie als root und startet keine Prozesse (kein `exec`/`shell_exec`).
- Jede Wirkung auf einen Host geht über nexusd: signierte (Ed25519), typisierte Operationen, **eine Instanz je Node**. Der Akteur (`X-Nexus-Actor`) ist Teil der Signatur.
- UI, CLI und MCP nutzen dieselbe API; ein Panel, Rechte aus der Rolle.
- Server senden Schlüssel + Parameter, nie Sätze. Übersetzt wird nur der `title` der Fehler und der Text der E-Mails.
- Kein Redis, kein RabbitMQ: PostgreSQL ist die Job-Queue.
- **Kennungen statt Namen (N14):** nexusd kennt nur `c-<ulid der Umgebung>` und `s-<ulid des Services>`; Namen, `slug` und Beschriftungen sind Anzeige und umbenennbar.

## Modell

```text
Kunde ── Abonnement (Decke: Limits, Sicherheitsstufe; keine Zelle)
            └── Projekt (ein Node, engere Limits, Ausgangssperre, Erweiterungen)
                  └── Umgebung (production | staging | preview) = eine Zelle `c-<ulid>`
                        ├── Services (website | app | database | catalog), je Service eigene Umgebungsvariablen
                        ├── Domains
                        └── Sicherungen
```

- **Decke:** wirksame Limits = Abonnement, enger durch das Projekt (`Limits::narrow`, `409 limit.exceeds_ceiling`). Zählgrenzen (`maxServices`, `maxDomains`, `maxDatabases`) gelten für das Abonnement und für das Projekt (`Usage::assertRoom`). Die Zellen-Limits (`cpu`, `memoryMB`, `diskGB`) einer Umgebung: eigene Werte, sonst Produktion = Limits des Projekts, Staging/Vorschau = die Hälfte. Plan- oder Limitwechsel und engere Projektlimits gehen per `cell.update_limits` an alle Zellen.
- **Platzierung:** `Project.nodeId`; alle Zellen eines Projekts liegen auf demselben Node. Umzug (`project.move`) kopiert alle Zellen (`cell.export`/`cell.import`), schaltet dann den Node des Projekts um und markiert die alten Zellen zum Löschen.
- **Löschen ist Markieren:** `DELETE` auf Projekt/Umgebung/Abonnement ruft `cell.delete` (Zelle gestoppt, ohne Netz, `purgeAfter` 7 Tage). `undelete` ruft `cell.undelete` und startet die Zellen. Endgültig löscht nur `purge` nach Ablauf der Frist mit **zweiter Signatur**: der Body trägt `approval` (Passkey-Assertion aus `POST /auth/approval-challenge`), die Control Plane prüft nur Form und Vorhandensein (`403 approval.required|invalid`) und reicht sie unverändert an `cell.purge` weiter, nexusd prüft sie selbst. Dasselbe gilt für `deleteBackup` (`snapshot.delete`) und `removeNode` (`node.decommission`). Das Abonnement verschwindet mit dem letzten endgültig gelöschten Projekt.
- **Staging** ist ein Klon der Produktion (`snapshot.create` mit Beruhigung, dann `cell.clone`): die Services kommen mit, **Geheimnisse nie** (sie erscheinen mit `missing: true`, ein Service mit fehlendem Geheimnis startet nicht, `409 service.secret_missing`), Datenbanken erhalten neue Zugangsdaten (`database.rotate_password`), eigene Domains werden nicht übernommen. **Vorschau** ist eine leere Zelle. **Promote** deployt Commit bzw. Image des Stands auf die gleichnamigen Services der Produktion, als normales Deployment mit Zustandsprüfung (Plan nennt `plan.downtime_announced` bei `exclusiveVolume`).
- **Ausgangssperre** (`Project/Egress`): `default` (Web und DNS) oder `strict` plus `allow`; Port 25 nie (`422 egress.port25_forbidden`, auch Bereiche und `*`); nur enger als die Ebene darüber (`409 egress.loosening_forbidden`); wirkt per `cell.egress.set`.

## Modulkarte

```text
src/
  Api/            ApiController, Body (die eine Validierung, auch `approval`), Page, Filters, Plan (mit `impact`), Op (Route = operationId + Fähigkeit), problem+json
  Security/       Capabilities (die EINE Fähigkeiten-Karte), Role, Grants, Access (404/403 an einer Stelle), CapabilityListener, Visibility, Secrets, Bearer-Authenticator
  Identity/       Anmeldung, Einladung annehmen, /me (Mitgliedschaften mit ihren Fähigkeiten), Members
  Customer/       Kunden, Sperren, Kundenbenutzer (+ Jobs)
  Plan/           Servicepläne, Limits (Decke, `narrow`)
  Subscription/   Abonnements, Usage (Limits je Abonnement/Projekt/Umgebung), Plan-/Limitwechsel, Team
  Project/        Projekte, Umgebungen, Projects (Anlegen, Platzierung), CellLifecycle (sperren, markieren, wiederherstellen, endgültig, Limits, Ausgangssperre),
                  CellMover (Umzug), Egress, Promotion, Removal, Jobs (Projekt, Umgebung, Knoten leeren/entfernen)
  Service/        Services (website/app/database/catalog), EnvStore (je Service, `assignedTo`, `missing`), Deployments (DeployRunner = Verifikation N10), Rollback
  Store/          Store (Katalog: Vorlagen und Erweiterungen), StoreController, ExtensionController/-Jobs (Installation je Projekt, gepinnte Prüfsumme)
  Domain/         Domains je Umgebung, TXT-Nachweis, Routen (DomainRouter)
  Backup/         Sicherungen (Konsistenz, Beruhigung), RestoreImpact (`snapshot.diff`), Restore, Restore-Test mit Prüfpunkten
  Diagnosis/      Diagnoser: Fehlerzustände (N13) aus Fehlercodes, Beleg und nächster Schritt
  Node/           Nodes, Join-Tokens, Registrierung, NodeMonitor, CellScanner (Soll/Ist je Umgebung)
  Nexusd/         NexusdClients (je Node), NexusdClient, Actor, Signer, Label, Cells (die Nahtstelle zur Zelle, siehe unten)
  Job/            JobQueue, RunJobHandler, JobAction, JobController (mit Diagnose)
  Event/          Events (der eine Publisher), EventCatalog (= events.md, per Test geprüft), Recipients
  Notification/   Dispatcher (E-Mail, Webhooks, Ruhezeiten), Feed, Einstellungen, Webhooks
  Help/           Hilfeanfragen mit technischem Kontext, globale Liste
  Update/         UpdateChecker (signierter Feed, Verschieben), Wartungsfenster, Auto-Updates (nur Sicherheitskorrekturen), System-Endpunkte
  System/         TopologyController (`GET /system/topology`), Settings
  Overview/       Übersicht (rollenabhängig), Suche
  Reconcile/      periodische Abgleichung (nexus:reconcile)
  Placeholder/    501-Platzhalter: KI/Automatisierungen/Gateway, Sicherheit/Anmeldung/Audit, Plattformbereiche (Einstellungen, Software, Sammelaktionen, Abrechnung, Registrierung), Integrationen/Dienstkonten/Metriken/Kapazität/Impersonation
  Entity/         alle Doctrine-Entitäten (ULID-Ids)
  Console/        nexus:* Befehle
translations/     messages.{de,en,fr,es}.yaml (Fehlertitel, Plan-Schritte, E-Mails; fr/es = englischer Text)
migrations/       eine Anfangsmigration (Schema-API, läuft auf PostgreSQL und SQLite)
```

### Vertrag und Code bleiben synchron

Jede Operation ist ein Attribut `#[Op('GET', '/projects', 'listProjects', 'project.read')]`: Die Route heißt wie die `operationId` und trägt die Fähigkeit aus `x-capability`. `tests/Contract/ContractTest` liest `contracts/openapi.yaml` und prüft für alle Operationen: geroutet, Pfad, Methode, Fähigkeit gleich, Fähigkeit in der Karte `Security/Capabilities`; und dass keine Route außerhalb des Vertrags existiert. Beschreibende Fähigkeiten mit Alternativen (`a | b (scope=…)`, Metriken, Kapazitätsvorschau) gelten als dokumentierter Sonderfall: der Listener lässt sie passieren, der Code prüft später je Geltungsbereich. Platzhalter prüfen die Fähigkeit vor dem `501`.

Zugriff: `CapabilityListener` verweigert vor dem Controller, wenn der Benutzer die Fähigkeit nirgends hat; `Access::load()` lädt die Ressource, antwortet `404` für Unsichtbares und `403` für Sichtbares ohne Fähigkeit am konkreten Kunden/Abonnement. Listen (auch die globalen `/projects`, `/services`, `/domains`, `/backups`, `/help-requests`) werden mit `Visibility` auf Sichtbares eingeschränkt, Filter wirken nur innerhalb davon. Betreiber sehen alles; Kunden-Inhaber/-Admins alle Abonnements ihres Kunden; Teammitglieder ihr Abonnement. Die Topologie ist Betreibern vorbehalten (`system.read`).

Noch nicht erzwungen (Teil B): der Header `X-Nexus-Reauth` bei `x-reauth`-Operationen und die Support-Freigabe bei `x-content`.

### Nahtstelle zur Zelle

Alles, was einen Zellnamen, den Node einer Zelle oder einen nexusd-Aufruf mit `cell` braucht, geht über `Nexusd\Cells` (`name()`, `node()`, `client()`, `call()`, `cell()`, `idempotent()`). Aufrufer übergeben die Ressource, die sie haben (Umgebung, Service, Domain, Sicherung); die Zelle ist die der Umgebung, der Node der des Projekts, bei einem Service kommt `service` (`s-<ulid>`) dazu. Der Akteur (`Nexusd\Actor`) ist im Job der Auslöser (`user:<id>`), in der Anfrage der angemeldete Benutzer, sonst `system:control-plane`.

### Deployment (N10), Build (N8)

`DeployRunner`: Sicherung `pre-deploy` → bei App aus Git `build.run` in der Wegwerf-Zelle mit den Build-Limits des Plans (`buildCpu`, `buildMemoryMB`, `buildDiskGB`, `buildTimeoutMinutes`) → Status `verifying` → `workload.deploy` (neue Version neben der alten, Zustandsprüfung, Beobachtungszeit, Standard Hauptroute `/`, 60 s) → erst dann Routen. Fehlschlag (`outcome: rolled_back`): die alte Version läuft weiter, Deployment `failed` mit `diagnosis` (`deployment.restart_loop`, `deployment.health_check_failed`, …), Ereignis `service.deploy_rolled_back`, der Job schlägt mit demselben Code fehl; ohne frühere Version wird der Service `error` (`service.deploy_failed`). Der Wert `expectedStatus` ist in der API Text (`2xx` oder Code), nexusd erwartet eine Zahl (`0` = jeder Erfolg): `DeployRunner::nexusdCheck` übersetzt. Umgebungsvariablen ändern heißt `workload.restart` mit dem vollständigen `env`; bei Compose-Apps bekommt jeder Compose-Dienst nur die ihm zugewiesenen Variablen (`assignedTo`, N7).

### Sicherungen (N2, N6)

`snapshot.create` mit `quiesce: true`, sobald die Umgebung eine Datenbank hat; liefert nexusd `consistency: crash`, vermerkt die Sicherung das und löst `backup.crash_consistent` aus. Der Plan von `restoreBackup` und `rollbackService` trägt `impact` (aus `snapshot.diff`) und `plan.impact`; das Zurückspielen legt immer zuerst einen Stand des Jetzt an (`preRestoreSnapshotId` wird als Sicherung `pre-restore` festgehalten). Der Restore-Test importiert den Schnappschuss in eine temporäre Zelle (`c-<ulid der Sicherung>`) und prüft `cell.imported`, `database.starts`, `database.answers`; erst ein bestandener Test setzt `restoreTestedAt`.

### Fehlerzustände (N13)

`Diagnosis\Diagnoser` bildet Fehlercodes auf die Zustände aus `contracts/error-states.md` ab (Ursache, Beleg, nächster Schritt mit normaler API-Anfrage); unbekannte Codes werden `unknown` (nächster Schritt: Hilfe anfordern). `diagnosis` steht an fehlgeschlagenen Jobs, Deployments und Services mit `status: error`.

### Ereignisse

`Event\Events::publish($key, $params, $ids, $dedupeKey)` ist der einzige Weg, ein Ereignis auszulösen. Schweregrad, Zielgruppe und Link kommen aus `EventCatalog` (= [events.md](../../contracts/events.md), per Test geprüft; ein unbekannter Schlüssel ist ein Fehler). Ereignisse ohne Zielgruppe (z. B. Sitzungs-, MFA-Ereignisse) sind nur Ereignisse; ihre Auslöser kommen mit Teil B.

### Jobs

Schreibende Endpunkte legen eine `Job`-Zeile an (`202`, `Location`, `Job.resource`). Je Modul bearbeitet eine Klasse mehrere Jobtypen (`SubscriptionJobs`, `ProjectJobs`, `EnvironmentJobs`, `ServiceJobs`, `DeployJobs`, `BackupJobs`, `DomainJobs`, `ExtensionJobs`, `CustomerJobs`, `ApplySystemUpdate`). Wiederholbare Fehler (nexusd nicht erreichbar, 5xx, Umgebung noch in Einrichtung) werden bis zu 3-mal wiederholt, alle anderen beenden den Job sofort. nexusd-Aufrufe tragen die deterministische `requestId` `<jobId>:<schritt>` (höchstens 64 Zeichen). Einmalig lesbare Geheimnisse (Datenbankpasswort) liegen verschlüsselt am Job und erscheinen in `GET /jobs/{id}` unter `result.secrets` nur beim ersten Abruf des auslösenden Benutzers.

### Server (Nodes)

Der lokale Node wird beim ersten Zugriff (und durch `nexus:dev:seed`) aus `NEXUSD_URL` angelegt. Weitere Nodes: `POST /system/nodes/join-tokens`, `nexusd join` ruft `POST /nodes/register` (Token einmalig, Ed25519-Schlüssel gepinnt). `nexus:reconcile` (`NodeMonitor`) vervollständigt den Beitritt, pollt `host.health` und setzt Nodes nach 3 verpassten Abfragen auf `offline`. Platzierung: `web`-Node, online, mit den wenigsten Zellen. Leeren (`drain`) verschiebt Projekte.

## Lokal starten

```bash
export PATH=$HOME/.local/bin:$PATH
composer install
rm -f var/data.db                              # nach dem Umbau auf das neue Modell: frische Datenbank
bin/console doctrine:migrations:migrate -n     # SQLite: var/data.db
bin/console nexus:dev:seed                     # Pläne, Kunden, Benutzer, Projekte (Jobs: der Worker legt die Zellen an)
bin/console nexus:dev:sign-feed                # signierter Dev-Update-Feed nach var/update-feed/ (nichts Versioniertes wird verändert)

cd ../nexusd && make run-dev                   # 127.0.0.1:7701, Schlüssel ../nexusd/.dev/nexusd-client.key
php -S 127.0.0.1:8080 -t public                # API
bin/console messenger:consume async delivery -vv # Worker (Jobs und Zustellung!)
```

Oder alles zusammen: `scripts/dev.sh`. Ohne Worker bleiben Projekte und Umgebungen `provisioning`. Prüfen: `curl localhost:8080/api/v1/health`.

Demo-Zugänge (nur Entwicklung): `admin@example.test`/`admin` (Betreiber), `kunde@example.test`/`kunde` (Inhaber „Bäckerei Müller“, Plan Starter: Projekt „Website“, Produktion mit Website und Domain), `agentur@example.test`/`agentur` (Inhaber „Agentur Nord“, Plan Developer: Projekt „Shop“ mit Produktion und Staging, App aus Git + PostgreSQL), `dev@example.test`/`dev` (Entwickler im Abonnement „Agentur Shop“). Mit `NEXUSD_URL_2=http://127.0.0.1:7702` legt der Seed einen zweiten Node an.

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
| `NEXUS_BASE_DOMAIN` | `nexus.localhost` | Plattform-Adresse eines Services: `<service>.<projekt>.<domain>` (Staging/Vorschau: `<service>.<umgebung>.<projekt>.<domain>`; vorab verifiziert) |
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
| `nexus:maintenance:run` | Sicherheitsupdate im Wartungsfenster automatisch einspielen (nie während einer Verschiebung), Kunden vorab informieren |
| `nexus:reconcile` | Nodes abfragen, Drift melden (`cell.drift`), Domain-Nachweise prüfen (7 Tage), Service-Gesundheit, Sicherungs-Aufbewahrung, abgelaufene Tokens löschen |
| `messenger:consume async delivery` | Worker für Jobs (`async`) und E-Mail/Webhook-Zustellung (`delivery`) |

## Tests

```bash
bin/phpunit
```

WebTestCase gegen SQLite, `sync://`-Transport und ein In-Memory-`FakeNexusd` je Node (`tests/Support`). Der Fake ist **so streng wie das echte nexusd**: unbekannte Operationen, unbekannte oder fehlende Felder und falsche Werte sind `op.invalid`, Operationen mit zweiter Signatur verlangen `approval`, Löschen markiert nur. Die Argumenttabelle steht an einer Stelle (`tests/Support/NexusdOps.php`); `NexusdOpsTableTest` vergleicht sie mit `contracts/nexusd-ops.md`.

Abgedeckt: Vertrag ↔ Code (alle Operationen, Fähigkeiten), Isolation zwischen Kunden für Projekte, Umgebungen, Erweiterungen, globale Listen und Filter, Topologie (nur Betreiber), Rollen, Login-Rate-Limit, Einladung, Abonnement anlegen/Plan wechseln/sperren/löschen, Projekte (Limits, Ausgangssperre, Markieren, Wiederherstellen, endgültig mit zweiter Signatur, Umzug, Leeren), Umgebungen (Staging-Klon ohne Geheimnisse, Vorschau, Promote), Services aller Arten, Deployment-Verifikation mit automatischem Zurücksetzen und Diagnose, Build-Limits, Umgebungsvariablen je Compose-Dienst, Sicherungen (Konsistenz, Auswirkung, Restore-Test mit Prüfpunkten), Domains, Store und Erweiterungen, Nodes, Ereigniskatalog gegen events.md und Wörterbücher, Zustellung, Update-Feed, Wartungsfenster und Verschieben, Seed.

**Integrationstest gegen das echte nexusd** (`tests/Integration/RealNexusdTest.php`): baut `../nexusd` (nur mit `go`, sonst übersprungen), startet es mit dem Fake-Backend auf einem freien Port mit temporärem Zustand und Schlüsseln und läuft Abonnement → Projekt → Umgebung → Service (verifiziert) → Route → Sicherung → Wiederherstellungsplan mit Auswirkung → Löschen markieren → Wiederherstellen durch. Nur diese Suite: `bin/phpunit tests/Integration`.

## Bewusst nicht enthalten

- Teil B (Fortress): Anmeldung mit MFA/Passkeys, erneute Bestätigung (`X-Nexus-Reauth`), Challenge für die zweite Signatur (heute übergibt der Aufrufer `approval` samt `nonce`/`notAfter`), Support-Freigaben (`x-content`), Regeln, Befunde, Quarantäne, Audit-Kette, Download von Sicherungen und Beweisen
- KI-Modul und Automatisierungs-Engine, Einstellungen, Software-Update-Center, Sammelaktionen, Abrechnung, Registrierung, Integrationen, Dienstkonten, Metriken, Kapazität, „Als Kunde ansehen“: alle zugehörigen Operationen antworten `501 feature.not_available`
- CPU-/Speicher-/Plattenmessung (`usage` meldet 0/`null`), Sicherungsziele und KI-Anbieter in der Topologie, HTTP-Sonde der Gesundheitsprüfung
- geplante Sicherungen (`kind: scheduled`) ohne Zeitplan; Aufbewahrung vergisst nur die Zeilen (`snapshot.delete` braucht eine Signatur eines Menschen)
- Vorschau-Umgebungen laufen nicht von selbst ab (`expiresAt` wird gespeichert, noch nicht ausgewertet)
- Änderung der Isolation eines bestehenden Projekts wirkt nur für neue Umgebungen
- der Reconciler korrigiert nicht, er meldet nur Drift
- `fr`/`es`: Dateien mit englischem Platzhaltertext
