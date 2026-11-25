# Komponente: Control Plane

Produktlogik, öffentliche API (`contracts/openapi.yaml`), Rechte, Soll-Zustand, Jobs, Audit, Reconciler, Ereignisse und Benachrichtigungen.

| | |
|---|---|
| Status | Phase 3 Teil A und B: Modell **Kunde → Abonnement → Projekt → Umgebung → Services/Domains/Sicherungen**, Store, Topologie, Verifikation von Deployments, Fehlerzustände; **Sicherheit (Fortress)**: Anmeldung mit MFA/Passkeys, erneute Bestätigung, zweite Signatur, Support-Freigaben und „Als Kunde ansehen“, Audit-Kette, feste Regeln, Befunde, Ausnahmen, Quarantäne. **Hosting** (DNS, Zertifikate, Mail, Dateien, Terminal-Sitzungen, SSH/SFTP, Ingress, Pakete, Laufzeiten, Store-Quellen: siehe „Hosting“); WAF/Einbruchsabwehr/Malware/WordPress, Sicherungsziele, Monitoring, Schwachstellen sind geroutet und antworten `501 feature.not_available` |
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
  Store/          Store (Katalog: Vorlagen und Erweiterungen), StoreCatalog (Image-Katalog + eigene Einträge), StoreController, ExtensionController/-Jobs (Installation je Projekt, gepinnte Prüfsumme);
                  Store-Editor (ADR-0018): LocalStore (Versionen, Sichtbarkeit), StoreAdminController (`/system/store/items`), StoreItemJobs (veröffentlichen, deaktivieren, löschen, Testlauf im Wegwerf-Klon), StoreScripts (Skripte der Eingaben über nexusd `store.script.run`, Geheimnisse verschlüsselt und geschwärzt), ScriptChecker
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
  Hosting/        DNS (Anbieter, Zonen, Einträge, BIND), Certificate, Mail, Files (Dateimanager), Terminal, Ssh, Ingress, Package (Pakete, Store-Quellen), Runtime (PHP/Node), Platform (Plattformzellen), PortForwards
  Placeholder/    501-Platzhalter: Sicherheit/Anmeldung/Audit, Plattformbereiche (Einstellungen, Software, Sammelaktionen, Abrechnung, Registrierung), Integrationen/Dienstkonten/Metriken/Kapazität/Impersonation
  Entity/         alle Doctrine-Entitäten (ULID-Ids)
  Console/        nexus:* Befehle
translations/     messages.{de,en,fr,es}.yaml (Fehlertitel, Plan-Schritte, E-Mails; fr/es = englischer Text)
migrations/       eine Anfangsmigration (Schema-API, läuft auf PostgreSQL und SQLite)
```

### Vertrag und Code bleiben synchron

Jede Operation ist ein Attribut `#[Op('GET', '/projects', 'listProjects', 'project.read')]`: Die Route heißt wie die `operationId` und trägt die Fähigkeit aus `x-capability`. `tests/Contract/ContractTest` liest `contracts/openapi.yaml` und prüft für alle Operationen: geroutet, Pfad, Methode, Fähigkeit gleich, Fähigkeit in der Karte `Security/Capabilities`; und dass keine Route außerhalb des Vertrags existiert. Beschreibende Fähigkeiten mit Alternativen (`a | b (scope=…)`, Metriken, Kapazitätsvorschau) gelten als dokumentierter Sonderfall: der Listener lässt sie passieren, der Code prüft später je Geltungsbereich. Platzhalter prüfen die Fähigkeit vor dem `501`.

Zugriff: `CapabilityListener` verweigert vor dem Controller, wenn der Benutzer die Fähigkeit nirgends hat; `Access::load()` lädt die Ressource, antwortet `404` für Unsichtbares und `403` für Sichtbares ohne Fähigkeit am konkreten Kunden/Abonnement. Listen (auch die globalen `/projects`, `/services`, `/domains`, `/backups`, `/help-requests`) werden mit `Visibility` auf Sichtbares eingeschränkt, Filter wirken nur innerhalb davon. Betreiber sehen alles; Kunden-Inhaber/-Admins alle Abonnements ihres Kunden; Teammitglieder ihr Abonnement. Die Topologie ist Betreibern vorbehalten (`system.read`).

Erzwungen wird beides vom `SecurityGate` (siehe „Sicherheit“): `X-Nexus-Reauth` bei `x-reauth` und die Support-Freigabe bei `x-content`.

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

Produktion ([ADR-0022](../../docs/decisions/adr-0022-control-plane-production.md)): die Control Plane läuft in der Plattformzelle `p-panel` (Caddy, PHP-FPM, PostgreSQL, Worker und Timer als systemd-Units unter dem Benutzer `nexus-cp`). Alles dafür liegt in [`deploy/`](deploy/) und reist im signierten Release mit: `scripts/build-panel-release.sh` baut es, `scripts/install-panel.sh` installiert, `scripts/update-panel.sh` aktualisiert. Die Timer entsprechen der Schleife von `scripts/dev.sh` (30 s, 5 min, 1 min, 15 min; ein Test hält beides gleich). `scripts/dev.sh` ist kein Produktionsbetrieb.

## Umgebungsvariablen

| Variable | Standard | Bedeutung |
|---|---|---|
| `APP_ENV` / `APP_SECRET` | `dev` / Dev-Wert | In Produktion `prod` und eigenes Geheimnis (auch Schlüssel für gespeicherte Geheimnisse und Reauth-Token). **In `prod` startet die Control Plane nicht mit dem Dev-Wert aus `.env`, nicht mit Platzhaltern und nicht mit weniger als 32 Zeichen** (B-08). Erzeugen: `openssl rand -base64 48`; als echte Umgebungsvariable oder in einer Datei `0600` außerhalb des Repos (z. B. `/etc/opennexus/control-plane.env`) setzen, nie in `.env`. Ein späterer Wechsel macht gespeicherte Geheimnisse unlesbar: Rotation = neu eingeben lassen |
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
| `NEXUS_AI_OLLAMA_URL` | `http://127.0.0.1:11434` | Die KI-Zelle: ein Ollama-Anbieter ohne eigene Adresse spricht diese an; die Adresse ist ausdrücklich erlaubt (auch `http`, privat) |
| `NEXUS_TRUSTED_PROXIES` | leer | Kommagetrennte Adressen der Proxys (in Produktion `127.0.0.1` und die Adresse von `p-edge`), deren `X-Forwarded-For`/`-Proto`/`-Host` geglaubt wird; ohne Wert wird kein Proxy geglaubt. Wirkt auf die Client-Adresse von Ratenbegrenzung, Audit und Einbruchsabwehr |
| `NEXUS_AI_ALLOWED_HOSTS` | leer | Weitere `host:port`-Ziele (kommagetrennt), die KI-Anbieter trotz `http`/privater Adresse nutzen dürfen, z. B. ein Ollama im Büronetz. Alles andere: nur `https` mit öffentlicher Adresse oder das WireGuard-Netz |
| `NEXUS_RP_ID` / `NEXUS_ORIGIN` | aus `DEFAULT_URI` | WebAuthn-Relying-Party (Passkeys, zweite Signatur); nexusd-Genehmiger tragen dieselbe Origin |
| `NEXUS_OPENAPI` | `../../contracts/openapi.yaml` | Vertrag, aus dem die Schutzmarken `x-reauth`/`x-content`/`x-approval` gelesen werden |
| `NEXUS_AUDIT_KEY` | dev/test: `var/audit.key` (wird erzeugt) | Ed25519-Schlüssel (PKCS#8-PEM) für die Prüfpunkte der Audit-Kette; in Produktion Pflicht |

## Befehle

| Befehl | Zweck |
|---|---|
| `nexus:user:create <email> <name> [--operator] [--locale=de] [--password=…]` | Benutzer anlegen |
| `nexus:dev:seed` | Demo-Daten, idempotent, nicht in `prod` |
| `nexus:dev:sign-feed` | signiert `fixtures/update-feed/*.json` mit dem Dev-Schlüssel (`var/dev-update.key`) nach `var/update-feed/` (nur Entwicklung) |
| `nexus:updates:check` | Feed prüfen (Signatur, Frische), einmal je Version benachrichtigen |
| `nexus:automations:tick` | Zeitpläne der Automatisierungen starten, fällige (wartende) Läufe fortsetzen, abgelaufene Freigaben schließen (alle 30 s) |
| `nexus:maintenance:run` | Sicherheitsupdate im Wartungsfenster automatisch einspielen (nie während einer Verschiebung), Kunden vorab informieren |
| `nexus:vulnerabilities:check` | Schwachstellen-Feed zum Zeitplan laden (signiert), Bestand abgleichen, Digests senden, automatische PHP-Patchstände nach Ankündigung im Wartungsfenster einspielen, Sammelaktionen schließen (alle paar Minuten) |
| `nexus:geoip:update` | Monatliche Länder- und AS-Daten von DB-IP Lite (CC BY 4.0) in die lokalen GeoIP-Tabellen laden (der einzige Abruf bei db-ip.com; höchstens zweimal am Tag, tut nichts, wenn der Monat geladen ist); `--country-file`/`--asn-file` für Dateien ohne Netz, `--month`, `--force` |
| `nexus:reconcile` | Nodes abfragen, Drift melden (`cell.drift`), Domain-Nachweise prüfen (7 Tage), Service-Gesundheit, Sicherungs-Aufbewahrung, abgelaufene Tokens löschen |
| `nexus:security:run [--checkpoint]` | Node-Ereignisse in die Audit-Kette übernehmen, Prüfpunkt und Kopie, Ablauf von Freigaben/Ausnahmen, Sicherheitsregeln prüfen |
| `messenger:consume async delivery` | Worker für Jobs (`async`) und E-Mail/Webhook-Zustellung (`delivery`) |


## Sicherheit (Teil B)

**Eine Quelle für die Schutzmarken:** `x-reauth`, `x-content` und `x-approval` liest `Security\OperationFlags` beim Aufbau des Caches (Cache-Warmer) aus `contracts/openapi.yaml` (`NEXUS_OPENAPI`, Standard `../../contracts/openapi.yaml`); es gibt keine zweite Liste im Code. `Security\SecurityGate` (nach dem Fähigkeiten-Listener) erzwingt der Reihe nach: Impersonation (nur lesend: `impersonation.read_only`; feste Sperrliste `Security\ImpersonationPolicy`: `impersonation.forbidden_action`), erneute Bestätigung (`auth.reauth_required`, nie durch eine Impersonation erfüllbar), Inhaltszugriff von Betreibern (`support.access_required`).

- **Sitzungen und Tokens** (`api_tokens`, `kind: session|personal`): je Anmeldung eine Sitzung mit Gerät, Adresse, letzter Aktivität, Methode, MFA; Lebensdauer nach der strengsten Einstellung der Abonnements (`Security\SecuritySettings`: Stufe `standard|professional|enterprise` als Decke für MFA-Pflicht, Sitzungsdauer, IP-Freigabeliste; Abonnements dürfen nur enger werden). Persönliche Tokens (`nxp_…`) tragen eine Teilmenge der eigenen Fähigkeiten, einen Bereich (Abonnement/Projekt) und höchstens 90 Tage; sie laufen über eingeschränkte `Grants`.
- **MFA:** TOTP (RFC 6238, eigene Umsetzung, Vergleich in konstanter Zeit, jeder Zeitschritt nur einmal), zehn Wiederherstellungscodes (nur Hashes), Passkeys (`Auth\WebAuthn`: Registrierung mit Attestation `none`, Anmeldung mit ES256 und EdDSA, Prüfung von Typ, Challenge, Origin, rpIdHash, UP/UV, Signatur und Zähler). Passwort-Anmeldung eines Benutzers mit zweitem Faktor liefert eine `MfaChallenge`; Fehlversuche zählen zum Rate-Limit, nach fünf falschen Antworten verfällt die Challenge. MFA-Pflicht ohne eingerichteten Faktor sperrt nicht aus; sie steht in `GET /me` und die Regel `mfa.required_for_admins` meldet es als Befund. Relying Party: `NEXUS_RP_ID`/`NEXUS_ORIGIN` (Standard aus `DEFAULT_URI`).
- **Erneute Bestätigung:** `POST /auth/reauth` (Passwort, TOTP oder Passkey) liefert ein zustandsloses HMAC-Token (5 Minuten, an Benutzer und Sitzung gebunden, mehrfach verwendbar).
- **Zweite Signatur:** `POST /auth/approval-challenge` speichert Operation, Ziel, `nonce` und `notAfter` (höchstens 10 Minuten) unter einer `optionsId`; Challenge = Base64url(SHA-256(op ␊ Ziel ␊ nonce ␊ notAfter)), Ziele wie in den „Klarstellungen“ von nexusd (`cell.purge` Zellname, `snapshot.delete` `<Zelle>/<Id>`, `node.decommission` `node`). Beim Bestätigen baut `Auth\Approvals` aus der Assertion des Browsers und den gespeicherten Werten den `approval`-Umschlag für nexusd (Operation und Ziel müssen passen, einmalig, noch mindestens 30 s gültig); nexusd prüft alles selbst. **Ein Projekt mit mehreren Zellen braucht je Zelle eine Challenge** (Ziel: die Umgebung); der Body von `purgeProject` trägt dann `approvals` (Liste) statt `approval`, der Plan nennt `plan.second_signature_per_cell`.
- **Audit-Kette** (`Audit\Audit` ist der einzige Erzeuger, `Audit\AuditChain` der einzige Schreiber): Tabelle `audit_events` mit `seq`, `prev_hash`, `hash` über die kanonische JSON-Form (`Audit\Canonical`), Kopf in `audit_head` (gesperrt beim Anfügen, lückenlos). Schwärzen an der Quelle (`Audit\Redactor`: Schlüssel-Sperrliste und Wertmuster für Tokens, Schlüssel, JWT, URLs mit Zugangsdaten; Test schleust Fremdgeheimnisse durch API und Schreiber). `GET /system/audit/verify` prüft Kette, Lücken und signierte Prüfpunkte (`Audit\AuditCheckpoints`, Ed25519, `NEXUS_AUDIT_KEY` PKCS#8, in Dev/Test automatisch erzeugt); Bruch → `audit.chain_broken`. Kopie außerhalb (`Audit\AuditExport`, Zugangsdaten verschlüsselt und write-only; Löschschutz wird durch einen Löschversuch geprüft): umgesetzt ist der Typ `https`, `s3` und `sftp` werden gespeichert, aber abgelehnt (`audit.export_transport_unsupported`). nexusd-Ereignisse (`GET /v1/events?after=`, Akteur `system:ingest`) übernimmt `Audit\AuditIngest` mit Knotenzuordnung und prüft dabei die Kette des Nodes. Kunden sehen unter `/subscriptions/{id}/audit` nur ihr Abonnement in Kundensicht.
- **Support und Impersonation** (`Support\*`, Tabelle `support_access`): Freigaben ≤ 24 h, Inhaltstypen, Bereich; `ContentAccess` erzwingt sie für Betreiber ohne Mitgliedschaft und meldet jede Nutzung (`support_access.used`). Impersonation: Token `nxi_…` gehört zur imitierten Sitzung, Rechte sind exakt die des Zielbenutzers zum Zeitpunkt der Anfrage; `view` nur lesend, `act` mit Sperrliste, jede Anfrage im Audit mit Akteur `support` und `on_behalf_of`; Einstellungen `security.impersonation` (`Support\ImpersonationSettings`).
- **Regeln, Befunde, Ausnahmen, Quarantäne** (`Policy\*`): die 31 festen Regeln stehen in `Policy\Rules` (ein Test vergleicht sie mit `contracts/security-rules.md`); der wirksame Modus ist das Strengste aus Standard und Überschreibungen, Modi dürfen nur verschärft werden, Lockern nur per befristeter Ausnahme (≤ 90 Tage, Besitzer, Begründung, erneute Bestätigung, Plan und Bestätigen). `Policy\ChecksRunner` führt die detektiven Regeln aus (`nexus:security:run`, alle paar Minuten) und speichert Ergebnis, Beleg und Zeit je Regel und Bereich; die Sicherheitsübersicht ist nur grün, wenn jede Prüfung frisch bestanden hat, Regeln ohne Datenquelle bleiben `unknown`. Befunde werden zusammengefasst und schließen sich selbst; geführte Behebung kennt `egress.tighten`, `cell.quarantine`, `session.revoke`, `token.rotate`, `extension.disable`. Quarantäne (`cell.quarantine`, `node.isolate`) friert ein, sichert Beweise, widerruft Tokens des Bereichs; die Freigabe stellt aus einer Sicherung in neue Zellen wieder her (`cell.clone`), vergleicht (`cell.compare`) und wartet auf die Entscheidung (ab Stufe `professional` eine andere Person), erst dann übernimmt `cell.release`; Nodes brauchen zuvor `node.baseline`.
- **Ausgangssperre:** Port 25 nie (`egress.port25_forbidden`), nur enger als die Ebene darüber (siehe oben).

Betrieb: `nexus:security:run` (Ereignisse der Nodes übernehmen, stündlich Prüfpunkt und Kopie, Ablauf von Freigaben und Ausnahmen, Regeln prüfen) alle paar Minuten neben `nexus:reconcile`.
## Metriken und Kapazität (Phase 4)

- **Messung** (`Metrics\MetricSampler`, `nexus:metrics:sample`, in `scripts/dev.sh` alle 30 s): `metrics.sample` je Node liefert Node-Werte, je Zelle und Service Zähler und Momentwerte. Zähler (CPU-Sekunden, Netzbytes) werden zu Raten; ein rückwärts laufender Zähler ist eine Lücke, nie ein negativer Wert. Zellen werden Umgebungen zugeordnet, `s-…` den Services; gespeichert werden nur Zahlen und Kennungen (Test). Kennt ein nexusd `metrics.sample` noch nicht (das echte nexusd im Entwicklungsstand), liefert `host.info` wenigstens den Arbeitsspeicher des Nodes.
- **Speicher** hinter der Nahtstelle `Metrics\MetricStore` (Entwicklung: `SqlMetricStore`, Tabelle `metric_points`, SQLite und PostgreSQL; Produktion später VictoriaMetrics mit festen Abfragen): roh 15 s für 2 Tage, 5 Minuten für 30 Tage, 1 Stunde für 13 Monate; das Aufrollen und Löschen läuft bei jeder Messung. Aggregate (Abonnement, Projekt) sind Summen der Umgebungen zur Lesezeit (`latency_p95`: Maximum).
- **`GET /metrics/series|summary`** (`Metrics\MetricQuery`): feinste Stufe, die den Zeitraum abdeckt; serverseitig LTTB (`Metrics\Lttb`, je zusammenhängendem Abschnitt, Lücken bleiben `null`-Punkte), `summary` aus den ungekürzten Daten, `limit` aus den wirksamen Grenzen (Zelle, Projekt, Abonnement, Node-Hardware). Die Fähigkeit hängt vom `scope` ab (`Metrics\MetricScopes`: Node nur Betreiber, sonst Zugriff über `Access`, Fremdes ist 404). Metriken ohne Quelle (Anfragen, Antwortzeit, Fehler ohne Edge, KI-Tokens) sind leer, nichts wird erfunden.
- **`GET /metrics/live` ist echtes SSE** (`StreamedResponse`): `sample` je Intervall, `heartbeat` nach 20 s Stille, `end` bei Token-Ablauf oder nach höchstens 15 Minuten (der Client verbindet neu). Alle Fehler (Bereich, Rechte, Limit) kommen vor dem Strom als problem+json. Höchstens 3 Ströme je Benutzer, gezählt in der Tabelle `metric_live_connections` (jeder Strom ist ein eigener PHP-Prozess; tote Zeilen verfallen nach 60 s). **`php -S` ist ohne Arbeitsprozesse einprozessig und würde jede andere Anfrage blockieren:** `scripts/dev.sh` startet ihn mit `PHP_CLI_SERVER_WORKERS=8`. Geprüft: Ströme kommen über `php -S` und den Vite-Proxy (`/api`) ereignisweise an, ein paralleler Aufruf bleibt schnell. Umgebungsvariablen `NEXUS_LIVE_SLEEP`, `NEXUS_LIVE_MAX_TICKS`, `NEXUS_LIVE_MAX_SECONDS` (Tests laufen ohne Pause).
- **`/system/nodes`** zeigt `memoryUsedMB` und (neu, optional im Vertrag) `cpuPercent` aus der letzten Messung.
- **Kapazität** (`Capacity\Capacity`): `zuteilbar = Hardware × Überbuchung − Systemreserve`, zugeteilt = Summe der wirksamen Projektlimits des Nodes (CPU, Speicher, Platte, Build-CPU, Build-Speicher), genutzt aus den Messwerten. Standard-Systemreserve: CPU 0,5 (bis 2 Kerne) sonst 1; Speicher max(512 MB, 10 %); Platte max(5 GB, 10 %). Meldet ein Node seine Plattengröße nicht, gelten 500 GB als Annahme. `GET /system/nodes/{id}/capacity` (Betreiber), `POST /capacity/preview` (Fähigkeit je Änderung; Kunden nur anonymisierte Prozentwerte ohne Node und Namen, Betreiber optional `breakdown`). Die Prüfung `422 capacity.exceeded` sitzt an den API-Stellen, die zuteilen (Projekt anlegen/ändern/verschieben, Planwechsel, Limit-Überschreibungen), nicht im Seed; sie gilt nur für Nodes mit gemeldeter Hardware und entfällt bei einer aktiven Ausnahme `capacity.allocatable` (`POST /system/policy-exceptions`, Bereich Server, Node, Abonnement oder Projekt). Pläne nennen `plan.capacity_warning`. `nexus:reconcile` löst `capacity.warning|critical` höchstens einmal je Node, Ressource und Tag aus. Der Seed erlaubt auf der Entwicklungsmaschine den größten Überbuchungsfaktor für Speicher und Platte.
- **Einstellungen** `GET|PATCH /system/settings/capacity` (`System\SettingsController`, versioniert, Merge-Patch, `settings.version_conflict`, `settings.invalid`, Audit `settings.section.changed`, Ereignis `settings.changed`); die übrigen Abschnitte bleiben `501`.

## Hosting

Alle Operationen des Hosting-Stacks (ADR-0014/0015) sind umgesetzt; jede Wirkung auf einen Host geht über die Nahtstellen (`Nexusd\Cells` für Zellen und Services, `Hosting\Platform` für Plattformzellen und Node-Operationen). Entitäten liegen wie die übrigen in `src/Entity`, Logik in `src/Hosting/<Bereich>`; Migrationen `Version2026112600000*` (eine je Bereich). Ohne die Hosting-Operationen im echten nexusd (Registry fehlt sie noch) scheitern Jobs mit dem nexusd-Fehlercode (diagnostizierbar), die Tests nutzen `tests/Support/FakeHosting` (zustandsbehaftet, streng gegen `NexusdOps`).

| Bereich | Umsetzung |
|---|---|
| **Laufzeiten** | `GET /runtimes` aus `Runtime\RuntimeCatalog` (PHP 8.1–8.4, Node 18–24, EOL-Status, Erweiterungs-Allowlist). `ServiceSpec` nimmt `website.php` und `app.runtime: node` + `app.node` an (EOL: `422 runtime.version_eol`, Erweiterung: `runtime.extension_forbidden`, Befehle: `runtime.command_invalid`; Befehle sind Argumentlisten nach strenger Grammatik, `Runtime\CommandLine`). Der `DeployRunner` ruft vor `workload.deploy` `runtime.install` und sendet `php` bzw. `node` im Deploy. |
| **Zertifikate** | `Certificate`: Ausstellen über `edge.route.set` (TLS-Aussteller, Challenge), Status aus `edge.cert.status` (`CertificateSync`, beim Lesen und in Jobs), Erneuern, Löschen (Plan), eigenes Zertifikat (`CertificatePem` prüft Paar, Hostname, Ablauf, Kette; der Schlüssel geht nur an `edge.cert.custom.set`, wird nie gespeichert, ausgegeben oder auditiert). Ereignisse `certificate.*`. Ein periodischer Abgleich (Reconcile-Haken) fehlt noch. |
| **DNS** | `DnsProvider` (PowerDNS-Zelle `p-dns`, Cloudflare per API, Hetzner angelegt aber `dns.provider_unsupported`, `manual`), `DnsZone`, `DnsRecord` als Soll-Zustand; geschrieben wird über `DnsBackend` (`dns.zone.*`, `dns.record.*` bzw. `ExternalDns`). Geschützte Einträge (`managedBy` ≠ `user`/`template`: Mail, Nachweis, Zertifikat, Tunnel, Zone) ändern nur mit `acknowledgeProtected`, die NS der Zone nie. Vorlage (`settings.dns.templateRecords` oder Plattformadresse), BIND-Import (Plan, merge/replace) und -Export, Prüfung (Delegation, Seriennummer, höchstens 1/Minute), Abgleich als Job. Sekundäre (TSIG/AXFR, `dns.secondary.set`) werden noch nicht eingerichtet. |
| **Mail** | Server (`platform.cell.ensure` Rolle `mail`, Ports über `PortForwards`), Domains (DKIM aus `mail.domain.set`; MX/SPF/DKIM/DMARC werden bei eigener Zone als geschützte Einträge geschrieben, sonst steht die Liste in `requiredDnsRecords` und `Job.result.dnsRecords`), Postfächer (argon2id in PHP, nexusd erhält nur `passwordHash`; Einmalpasswort entsteht im Job und kommt nur über `Job.result.secrets`), App-Passwörter (nur Hash; nexusd hat dafür noch keine Operation), Aliase, Autoresponder, Spam, Zustellbarkeit (SPF/DKIM/DMARC/MX per öffentlichem DNS; PTR, Blacklist, TLS bleiben `unknown`), Warteschlange, Replikation, DKIM-Wechsel. Endgültiges Löschen: `Mail\MailPurge` mit zweiter Signatur; Freigabeziel `p-mail/<domain>` bzw. `p-mail/<domain>/<localPart>` (`POST /auth/approval-challenge`, Op `mail.purge`, Ziel `mailDomain`/`mailbox`). Es gibt dafür noch keine API-Operation. |
| **Dateien** | `Files\FilesController`/`FileGateway`: Liste, Inhalt, Speichern mit Schnappschuss davor (`snapshot.create`, als `Backup` `manual`, innerhalb von `settings.files.snapshotMinIntervalSeconds` wiederverwendet) und mtime-Sperre (`409 files.conflict` mit aktueller `mtime`), Upload (UTF-8-Text bis 5 MiB über `files.write`; **binär** über `POST …/files/upload-link`: die Datei wird beim Stream-Relais angemeldet, der Browser sendet die rohen Bytes direkt dorthin, `409 files.stream_unavailable` ohne Relais = Rückfall), Download-Adresse (mit Relais `/stream/download/<token>`, sonst `Files\SignedLinks`: HMAC, 60 s, an Benutzer und Pfad gebunden, Ticket verschlüsselt), Operationen (mkdir, move, copy, chmod, delete mit Plan, extract, compress). |
| **Terminal** | `terminal.open` liefert ein Einmal-Ticket; die Sitzung (`TerminalSession`, höchstens 3 offen je Benutzer) trägt eine signierte `wsUrl` (`/ws/terminal/<token>`, 60 s). **Das WebSocket-Relais ist nicht Teil der Control Plane** (mit PHP nicht machbar): es ist `nexus-relay` (`components/nexusd/cmd/nexus-relay`). `Hosting\Stream\StreamRelay` (`HttpStreamRelay`) meldet jeden Strom signiert beim Relais an (Art, SHA-256 eines Zufallstokens, Knotenadresse, nexusd-Ticket) und gibt dem Browser nur das Token (`/ws/terminal/<token>`, `/stream/download/<token>`, `/stream/upload/<token>`; 60 s, einmalig). Konfiguration `RELAY_URL` (leer = ohne Relais: signierte Adressen wie bisher, Text-Upload). `RELAY_URL` nicht erreichbar oder abgelehnt: `502 relay.unavailable`. Die Beendigung (`DELETE …/terminal-sessions/{id}`) setzt `closedAt` in der Control Plane; der Relais-Strom endet mit dem Token (Leerlauf und Obergrenze trennt nexusd selbst). |
| **Datenbank im Browser** | `DatabaseAdminSessions` (`Hosting/DbAdmin`): Werkzeug folgt der Engine (MariaDB/MySQL → phpMyAdmin, PostgreSQL → Adminer, sonst `422 dbadmin.tool_unsupported`), Dienst `online` (`409 database.not_ready`), Einstellung `database.adminTools` (`403 dbadmin.disabled`, einfache Schlüssel mit Vorgaben). Token: 32 Zufallsbytes, **nur der SHA-256 wird gespeichert** (`database_admin_sessions`), die Adresse `/dbadmin/<token>/` steht nur in der Antwort; `dbadmin.start` bekommt nie das Passwort, nur `credentialRef`. Eine Sitzung je Dienst (neue ersetzt alte, `dbadmin.stop`), `DELETE` beendet, `nexus:reconcile` schließt abgelaufene. Audit `database.admin_session.started|ended` (ohne Token). `x-reauth` und Support-Freigabe (`database`) kommen aus dem Vertrag. Entwicklung: `GET /dbadmin/{token}/` zeigt nur eine Hinweisseite (`DbAdminDevRelay`, nur dev/test); in Produktion leitet die Edge an die Zelle weiter. |
| **SSH** | `SshUser` (nur öffentliche Schlüssel, `SshKeys` prüft Typ, Länge ≥ 3072 Bit, keine Optionen), Anmeldung `<benutzer>@<slug>`; `ssh.user.set|delete`, das Gateway (`p-ssh`, `ssh.gateway.set`, Port über `PortForwards`) wird beim ersten Benutzer eines Nodes eingerichtet. `shell: true` verlangt erneute Bestätigung (bedingt, `Hosting\ConditionalReauth`). |
| **SFTP mit Passwort** | `SshUser.passwordAuth/passwordSetAt` (Passwort-Hash bleibt in der Datenbank, nie in einer Antwort). Anlegen mit Schlüsseln und/oder Passwort (mindestens eines, sonst `422`; Passwort nur bei `ssh.allowPasswordAuth`, sonst `403 ssh.password_auth_disabled`; Länge `ssh.passwordMinLength` bis 128). Ohne eigenes Passwort erzeugt `Ssh\SshPassword` ein starkes (24 Zeichen, ohne verwechselbare Zeichen), das **einmal** als `generatedPassword` zurückkommt. Gehasht wird mit **sha512-crypt** (`crypt()`, `$6$rounds=656000$<16 Zeichen Salt>$…`): nexusd nimmt yescrypt oder sha512-crypt, PHP kennt kein yescrypt. An nexusd geht nur `passwordHash` (`ssh.user.set` trägt immer den ganzen Zustand, also auch bei Schlüsseländerungen; bei abgeschalteter Einstellung `null`). `POST …/ssh-users/{id}/password` (`setSshUserPassword`, erneute Bestätigung) setzt oder dreht es. Audit `ssh.user.created`/`ssh.password_set` nennen nur, **dass** ein Passwort gesetzt wurde; ein Test sucht den Klartext in Audit, Jobs, Datenbank und nexusd-Aufrufen. `GET …/ssh` liefert `loginSuffix`, `allowPasswordAuth`, `passwordMinLength` |
| **Domain umbenennen** | `Domain\DomainRenamer`, `POST /domains/{id}/rename` (Plan mit `plan.domain_rename_*`, dann Job `domain.rename`; `409 domain.exists` auch für Namen, die noch weiterleiten, `422 domain.reserved`, `409 domain.not_verified`). Der Job ist eine Zustandsmaschine: neuer Eigentumsnachweis (`Domain.pendingRename`, `verification` nennt dann den TXT-Eintrag des **neuen** Namens, der alte läuft weiter; `verifyDomain` und `nexus:reconcile` prüfen weiter, nach 7 Tagen verfällt die Umbenennung), dann `route.set` für den neuen Namen (fordert das Zertifikat an), erst danach die alte Route: `route.delete` oder `route.set` mit `redirect: {to, status: 301, until}` für `redirectDays` Tage. Verwaltete DNS-Einträge (Mail, Vorlage; nie die des Kunden, nie NS) ziehen in die Zone des neuen Namens um. Der alte Name bleibt in `previousHostnames` (`redirectUntil`); `nexus:reconcile` beendet abgelaufene Weiterleitungen (`route.delete`). Ereignis `domain.renamed`, Audit über den Job. **Lücke in nexusd:** es gibt keine Weiterleitungs-Operation; `redirect` ist ein zusätzliches Feld von `route.set` (siehe `contracts/nexusd-ops.md`). Kennt die Edge es nicht (`args.invalid`), entfernt die Control Plane die alte Route und meldet `redirect: unsupported` im Job-Ergebnis |
| **DNS-Zone der Domain** | `Domain.dnsZoneId` setzt `Domain\DomainZones` selbst: beim Anlegen der Domain, wenn eine Zone entsteht (`DnsZones::provision`), beim Umbenennen und wenn eine Zone gelöscht wird (Rückfall auf die Elternzone oder `null`). Es gilt die Zone des Hostnamens oder seiner nächsten Elternzone (die längste gewinnt), nur desselben Kunden. Alle Domain-Antworten tragen es |
| **Ingress** | `GET/PUT /system/ingress`, Test; Tunnel-Token und API-Token write-only und verschlüsselt, `ingress.tunnel.set|status`, Portfreigaben über `PortForwards` (`node.ports.set` ersetzt die ganze Liste, deshalb baut sie ein Dienst aus dem Soll-Zustand). Hostnamen im Cloudflare-Tunnel und deren CNAME werden noch nicht veröffentlicht (`published: false`). |
| **Pakete, Quellen** | `package.resolve` zeigt Prüfung (Lizenzen gegen Richtlinie, Skripte, Prüfsummen) im Plan; `confirm` verlangt `version` und `integrity` (`409 package.plan_changed`), Installieren/Entfernen als Job, Entfernen nur deaktiviert. OSV-Funde sind noch nicht angebunden (`osv.status: unavailable`), Deaktivieren ist ein Zustand der Control Plane (nexusd kennt keine Operation dafür). Store-Quellen: nur https, SSRF-Schutz (`UrlGuard`), Zugangsdaten write-only; der Abgleich stempelt nur (Spiegel-Abgleich ist Sache des Nodes). |

Fehlerzustände des Bereichs: `Hosting\HostingDiagnosis` (Zertifikat, DNS, Mail, Tunnel, Pakete) mit Texten `error_state.*`; nexusd-Fehlercodes der Hosting-Operationen bildet `Hosting\HostingErrors` auf API-Status ab (`files.conflict` 409, `files.path_denied` 403, `files.too_large` 413, …).

## Tests

```bash
bin/phpunit
```

WebTestCase gegen SQLite, `sync://`-Transport und ein In-Memory-`FakeNexusd` je Node (`tests/Support`). Der Fake ist **so streng wie das echte nexusd**: unbekannte Operationen, unbekannte oder fehlende Felder und falsche Werte sind `op.invalid`, Operationen mit zweiter Signatur verlangen `approval`, Löschen markiert nur. Die Argumenttabelle steht an einer Stelle (`tests/Support/NexusdOps.php`); `NexusdOpsTableTest` vergleicht sie mit `contracts/nexusd-ops.md`.

Abgedeckt: Vertrag ↔ Code (alle Operationen, Fähigkeiten), Isolation zwischen Kunden für Projekte, Umgebungen, Erweiterungen, globale Listen und Filter, Topologie (nur Betreiber), Rollen, Login-Rate-Limit, Einladung, Abonnement anlegen/Plan wechseln/sperren/löschen, Projekte (Limits, Ausgangssperre, Markieren, Wiederherstellen, endgültig mit zweiter Signatur, Umzug, Leeren), Umgebungen (Staging-Klon ohne Geheimnisse, Vorschau, Promote), Services aller Arten, Deployment-Verifikation mit automatischem Zurücksetzen und Diagnose, Build-Limits, Umgebungsvariablen je Compose-Dienst, Sicherungen (Konsistenz, Auswirkung, Restore-Test mit Prüfpunkten), Domains, Store und Erweiterungen, Nodes, Ereigniskatalog gegen events.md und Wörterbücher, Zustellung, Update-Feed, Wartungsfenster und Verschieben, Seed.

**Integrationstest gegen das echte nexusd** (`tests/Integration/RealNexusdTest.php`): baut `../nexusd` (nur mit `go`, sonst übersprungen), startet es mit dem Fake-Backend auf einem freien Port mit temporärem Zustand und Schlüsseln und läuft Abonnement → Projekt → Umgebung → Service (verifiziert) → Route → Sicherung → Wiederherstellungsplan mit Auswirkung → Löschen markieren → Wiederherstellen durch. Nur diese Suite: `bin/phpunit tests/Integration`.

## Bewusst nicht enthalten

- Sicherheit: Download von Sicherungen und Beweisen (`downloadBackup`, `downloadEvidence`: geschützt, aber `501`), Kopie der Audit-Kette nach `s3`/`sftp`, Regeln ohne Datenquelle (`secrets.repo_scan`, `runtime.supported`) bleiben `unknown`, Projekt-Tokens begrenzen nur Projekt-Ressourcen (nicht Abonnement-Ressourcen), Wiederherstellung aus der Quarantäne ersetzt je Anfrage die Zelle einer Sicherung (weitere Zellen werden an Ort und Stelle freigegeben), Texte der neuen Hosting-/Sicherheits-Ereignisse sind generisch
- Bereiche WAF, Einbruchsabwehr, Malware, WordPress, Sicherungsziele und -richtlinien, Schwachstellen, Lagezentrum: nur geroutet (`501`)
- Einstellungen, Software-Update-Center, Sammelaktionen, Abrechnung, Registrierung, Integrationen, Dienstkonten, die übrigen Einstellungsabschnitte, „Als Kunde ansehen“: alle zugehörigen Operationen antworten `501 feature.not_available`
- `usage` der Abonnements, Projekte und Umgebungen meldet CPU/Speicher/Platte weiter als 0/`null` (die Messwerte stehen unter `/metrics/*`), Anfragen/Antwortzeit/Fehler brauchen einen Edge-Zähler, Sicherungsziele und KI-Anbieter in der Topologie, HTTP-Sonde der Gesundheitsprüfung

- Bereiche WAF, Einbruchsabwehr, Malware, WordPress, Sicherungsziele und -richtlinien, Monitoring, Schwachstellen, Lagezentrum und Live-Metriken: nur geroutet (`501`)
- Hosting (siehe oben): WebSocket-Relais des Terminals und Strom-Relais für Datei-Download/-Upload binär, Cloudflare-Tunnel-Hostnamen, OSV-Abgleich, Sekundär-DNS (TSIG), DNSBL/PTR-Prüfung, periodischer Zertifikats-Abgleich
- Einstellungen, Software-Update-Center, Sammelaktionen, Abrechnung, Registrierung, Integrationen, Dienstkonten, Metriken, Kapazität, „Als Kunde ansehen“: alle zugehörigen Operationen antworten `501 feature.not_available`
- CPU-/Speicher-/Plattenmessung (`usage` meldet 0/`null`), Sicherungsziele und KI-Anbieter in der Topologie, HTTP-Sonde der Gesundheitsprüfung
- geplante Sicherungen (`kind: scheduled`) ohne Zeitplan; Aufbewahrung vergisst nur die Zeilen (`snapshot.delete` braucht eine Signatur eines Menschen)
- Vorschau-Umgebungen laufen nicht von selbst ab (`expiresAt` wird gespeichert, noch nicht ausgewertet)
- Änderung der Isolation eines bestehenden Projekts wirkt nur für neue Umgebungen
- der Reconciler korrigiert nicht, er meldet nur Drift
- `fr`/`es`: Dateien mit englischem Platzhaltertext
