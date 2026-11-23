# Komponente: Control Plane

Produktlogik, öffentliche API (`contracts/openapi.yaml`), Rechte, Soll-Zustand, Jobs, Audit, Reconciler, Update-Benachrichtigung.

| | |
|---|---|
| Status | Lauffähiges Grundgerüst — Stufe 1 |
| Technik | PHP 8.4, Symfony 8 (modularer Monolith), Doctrine ORM, Messenger (Doctrine-Transport), PostgreSQL (Produktion) / SQLite (Entwicklung, Tests) |
| Spezifikation | [docs/architecture/control-plane.md](../../docs/architecture/control-plane.md) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml), [nexusd-ops.md](../../contracts/nexusd-ops.md), [update-feed.md](../../contracts/update-feed.md), [i18n.md](../../contracts/i18n.md) |

## Grenzen

- PHP läuft nie als root und startet keine Prozesse (kein `exec`/`shell_exec`).
- Jede Wirkung auf den Host geht über `NexusdClient`: signierte (Ed25519), typisierte Operationen an nexusd.
- UI, CLI und MCP nutzen dieselbe API. Studio, Workbench und Operator sind nur Sichten; die Rechte kommen aus der Rolle.
- Server senden Schlüssel + Parameter, nie Sätze. Übersetzt wird nur der `title` der Fehler (problem+json).
- Kein Redis, kein RabbitMQ: PostgreSQL ist die Job-Queue.

## Modulkarte

```text
src/
  Api/            dünne Controller, Body-Validierung, Plan, problem+json (ExceptionListener), Access
  Entity/         User, Membership, Project, Site, Deployment, Domain, Snapshot, Job,
                  Notification(+Read), AuditEntry, ApiToken, SystemSetting (ULID-Ids)
  Security/       Role, Capabilities (Rolle → Fähigkeiten, eine Stelle), CapabilityVoter,
                  BearerTokenAuthenticator, TokenService, UserFactory
  Nexusd/         NexusdClientInterface, NexusdClient (Signatur, Fehler-Mapping), NexusdException
  Job/            JobQueue, RunJob(+Handler), JobAction, Action/* (ein Typ pro Klasse, idempotent)
  Project/        ProjectCreator, SiteCreator, SnapshotTaker, SlugGenerator
  Dns/            DnsResolver (PhpDnsResolver), DnsTarget, DomainVerifier (TXT-Eigentumsnachweis)
  Help/           HelpContextCollector (technischer Kontext von Hilfeanfragen)
  Notification/   Notifier (idempotent per dedupeKey), NotificationFeed (Sichtbarkeit, Lesestand pro Benutzer)
  Update/         UpdateChecker, FeedSource, Channel
  Reconcile/      Reconciler (Soll/Ist, Drift)
  Audit/, System/ Audit-Log, Settings (Key/Value)
  Console/        nexus:* Befehle
translations/     messages.{de,en,fr,es}.yaml (nur Fehlertitel; fr/es = englische Platzhalter)
fixtures/update-feed/   signierte Dev-Feeds + öffentlicher Dev-Schlüssel
migrations/       Schema-API, läuft auf PostgreSQL und SQLite
```

### Rollen

`owner`, `admin`, `developer`, `editor`, `readonly` je Projekt; `operator` (Mitgliedschaft ohne Projekt) gibt `system.read` und `system.update`. Operatoren sehen **keine** Projektinhalte. Fremde Projekte liefern `404`, fehlende Fähigkeit im eigenen Projekt `403`.

### Asynchrone Schreibzugriffe

Schreibende Endpunkte legen eine `Job`-Zeile an und senden `RunJob` an Messenger. Der Handler führt die nexusd-Operationen aus, setzt Job/Entitäten, schreibt den Audit-Eintrag. Wiederholbare Fehler (nexusd nicht erreichbar, 5xx, Projekt noch in Einrichtung) werden bis zu 3-mal wiederholt (`Job::MAX_ATTEMPTS`, `messenger.yaml`), alle anderen nexusd-/Job-Fehler beenden den Job sofort mit `error.code`. Unerwartete Ausnahmen werden geloggt und wie wiederholbare behandelt; im letzten Versuch endet der Job mit `internal.error` und der Fehler-Hook der Aktion setzt Site/Deployment zurück. nexusd-Aufrufe der Jobs tragen die deterministische `requestId` `<jobId>:<schritt>`, Wiederholungen treffen so nexusds Idempotenz-Cache.
Deploy legt vorher automatisch einen Snapshot `pre-deploy` an, Restore/Rollback einen `pre-restore`.

Annahme: `POST /sites/{id}/rollback` macht das Deployment `deploymentId` **rückgängig** (Snapshot unmittelbar vor diesem Deployment, inkl. Daten).

## Lokal starten

```bash
export PATH=$HOME/.local/bin:$PATH
composer install
bin/console doctrine:migrations:migrate -n     # SQLite: var/data.db
bin/console nexus:dev:seed                     # Demo-Benutzer und -Projekte

# nexusd (Fake-Backend) in einem zweiten Terminal
cd ../nexusd && make run-dev                   # 127.0.0.1:7701, Schlüssel ../nexusd/.dev/nexusd-client.key

php -S 127.0.0.1:8080 -t public                # API
bin/console messenger:consume async delivery -vv # Worker (Jobs und Zustellung!), in einem dritten Terminal
```

Ohne Worker bleiben Projekte im Status `provisioning`. Prüfen: `curl localhost:8080/api/v1/health`.

Demo-Zugänge (nur Entwicklung): `admin@example.test`/`admin` (Operator), `kunde@example.test`/`kunde` (Inhaber „Bäckerei Müller“), `agentur@example.test`/`agentur` (Inhaber „Agentur Shop“), `dev@example.test`/`dev` (Entwickler auf „Agentur Shop“).

Produktion: Worker und Timer als systemd-Dienste unter einem unprivilegierten Benutzer, z. B. `messenger:consume async delivery --time-limit=3600` (Jobs sowie Mail-/Webhook-Zustellung), stündlich `nexus:updates:check` und `nexus:reconcile`, alle paar Minuten `nexus:maintenance:run`.

## Umgebungsvariablen

| Variable | Standard | Bedeutung |
|---|---|---|
| `APP_ENV` / `APP_SECRET` | `dev` / Dev-Wert | In Produktion `prod` und eigenes Geheimnis |
| `DATABASE_URL` | SQLite `var/data.db` | Produktion: `postgresql://user:pw@host:5432/db?serverVersion=16&charset=utf8` |
| `MESSENGER_TRANSPORT_DSN` | `doctrine://default?auto_setup=0` | Queue in derselben Datenbank |
| `NEXUSD_URL` | `http://127.0.0.1:7701` | oder `unix:///run/nexusd/nexusd.sock` |
| `NEXUSD_KEY` | `../nexusd/.dev/nexusd-client.key` | PKCS#8-PEM (Ed25519), relativ zum Projekt oder absolut |
| `NEXUS_UPDATE_FEED` | `fixtures/update-feed` | Verzeichnis oder `https://`-URL des Feeds (`http://` wird abgelehnt) |
| `NEXUS_UPDATE_PUBKEY` | nur dev/test (`.env.dev`, `.env.test`) | **In Produktion Pflicht**, kein Standardwert; ohne Wert verweigert der UpdateChecker den Dienst. PEM-Text oder Pfad |
| `NEXUS_UPDATE_MAX_AGE_DAYS` | `14` | Feeds mit älterem `generatedAt` werden verworfen; je Kanal gilt zusätzlich: nie älter als der zuletzt gesehene Feed |
| `NEXUS_BASE_DOMAIN` | `nexus.localhost` | Standardadresse neuer Websites: `<site>.<projekt>.<domain>` |
| `NEXUS_PUBLIC_IPV4` / `NEXUS_PUBLIC_IPV6` | leer | Ziel für A-/AAAA-Eintrag eigener Domains (IPv4 hat Vorrang) |
| `NEXUS_EDGE_HOSTNAME` | leer | Ziel für CNAME, wenn keine IP gesetzt ist |
| `MAILER_DSN` | `null://null` (Entwicklung: verwirft Mails) | Symfony-Mailer-DSN für Benachrichtigungs-E-Mails, z. B. `smtp://user:pw@mail.example.org:587` |
| `MAILER_FROM` | `nexus@localhost` | Absenderadresse |
| `NEXUS_WEBHOOK_ALLOW_PRIVATE` | `0` | **Nur Entwicklung:** erlaubt Webhooks an `http`/private Adressen (in `prod` wirkungslos) |

## Befehle

| Befehl | Zweck |
|---|---|
| `nexus:user:create <email> <name> [--operator] [--locale=de] [--password=…]` | Benutzer anlegen (Passwort wird sonst abgefragt) |
| `nexus:dev:seed` | Demo-Daten, idempotent, nicht in `prod` |
| `nexus:updates:check` | Feed prüfen, Signatur verifizieren, einmal je Version benachrichtigen (stündlich) |
| `nexus:reconcile` | Soll (Projekte) gegen `cell.list`; neue Abweichung → Notification `cell.drift`; prüft offene Domain-Eigentumsnachweise (7 Tage, dann `failed`); löscht abgelaufene API-Tokens |
| `nexus:maintenance:run` | Sicherheitsupdate im Wartungsfenster automatisch einspielen, Ankündigung an Betreiber und Projektinhaber (alle paar Minuten); siehe [contracts/update-feed.md](../../contracts/update-feed.md) |
| `nexus:dev:sign-feed` | Dev-Feeds mit frischem `generatedAt` neu signieren (`scripts/dev.sh` ruft es bei jedem Start auf). Privater Dev-Schlüssel `var/dev-update.key` (gitignoriert, wird bei Bedarf erzeugt; dann `fixtures/update-feed/dev-update.pub` mit committen), nie produktiv verwenden |
| `messenger:consume async delivery` | Worker für Jobs (`async`) sowie E-Mail- und Webhook-Zustellung (`delivery`, eigene Queue) |

## Benachrichtigungszustellung

Nach dem Anlegen einer Notification (`Notifier`) verteilt `Dispatcher` sie als Messenger-Nachrichten: E-Mail (Symfony Mailer, Text und HTML in der Sprache des Empfängers aus `translations/messages.*.yaml`, Schlüssel `notification.<schlüssel>.subject/.body`) und Webhooks (CloudEvents, HMAC-Signatur, SSRF-Schutz, Wiederholung mit Backoff). Persönliche Einstellungen (`GET/PUT /me/notification-settings`) bestimmen Mindest-Schweregrad und Ruhezeiten; `critical` umgeht Ruhezeiten. Idempotenz über die Tabelle `notification_deliveries`. Push ist nicht umgesetzt. Format und Signatur: [contracts/webhooks.md](../../contracts/webhooks.md).

Webhook-Secrets liegen im Klartext in der Datenbank (sie werden zum Signieren gebraucht); Datenbankzugriff ist daher schützenswert. **Nächster Schritt:** Verschlüsselung mit einem Schlüssel außerhalb der Datenbank.

## Anmeldung und Tokens

- `POST /auth/login`: Rate-Limit 5 Fehlversuche/Minute je IP und E-Mail (Sliding Window, Zustand in `cache.app`, kein Redis) → `429 auth.too_many_attempts`. Ein erfolgreicher Login setzt den Zähler zurück.
- `POST /auth/logout` widerruft das aktuelle Token (204). Ein Passwortwechsel macht alle Tokens des Benutzers ungültig (Token ist an den Passwort-Hash gebunden).

## Domains

Benutzer können keine Hostnamen unter `NEXUS_BASE_DOMAIN`, den Panel-Host (`DEFAULT_URI`) oder `localhost` anlegen (`422 domain.reserved`); diese Adressen vergibt nur `SiteCreator` (vorab verifiziert).

**Eigentumsnachweis:** Eine vom Benutzer angelegte Domain startet mit `verification.status = pending` und wird **nicht** geroutet. Der Kunde setzt den TXT-Eintrag `_opennexus-challenge.<hostname>` mit dem zufälligen Token (`verification.txtValue`) und lässt die Domain auf `dnsTarget` zeigen (A/AAAA aus `NEXUS_PUBLIC_IPV4`/`NEXUS_PUBLIC_IPV6`, sonst CNAME auf `NEXUS_EDGE_HOSTNAME`, ohne Angabe `edge.<NEXUS_BASE_DOMAIN>`). `POST /domains/{id}/verify` startet den Job `domain.verify`; `nexus:reconcile` prüft alle `pending`-Domains regelmäßig. Bei Treffer: `verified`, danach Job `domain.attach` (`route.set`). Nach 7 Tagen ohne Treffer: `failed` plus Benachrichtigung `domain.verification_failed`; erneutes Prüfen startet eine neue Frist. Die DNS-Abfrage läuft über das Interface `DnsResolver` (Produktion `dns_get_record`, Tests `FakeDnsResolver`). Bestehende Domains gelten nach der Migration als verifiziert.

## Hilfeanfragen

`POST /projects/{id}/help-requests` legt eine Anfrage an und erfasst serverseitig den technischen Kontext (Website-Status, letzte 3 Deployments, letzte Job-Fehler, letzte 50 Logzeilen über `workload.logs`, Zertifikats-/Verifikationsstatus der Domains, User-Agent, Sprache). Der Kontext erscheint **nie** in Kundenantworten, nur unter `GET /system/help-requests` (`system.read`). Logzeilen sind Daten und werden als Text gespeichert, nie als Anweisung gelesen. `PATCH /system/help-requests/{id}` setzt Status/Antwort und benachrichtigt den Kunden (`help.request_updated`); neue Anfragen erzeugen `help.request_created` für den Betrieb. Fähigkeit `help.request` hat jede Rolle mit Projektzugriff.

## Tests

```bash
bin/phpunit
```

WebTestCase gegen SQLite (`var/test.db`), `sync://`-Transport und ein In-Memory-`FakeNexusd` (`tests/Support`) statt echtem Host. Abgedeckt: Login, Rechte (Kunde sieht fremdes Projekt und `/system/*` nicht), Projekt → Job → Zelle, Deploy mit `pre-deploy`-Snapshot, Plan/Bestätigen (Restore, Löschen), lokalisierte Fehlertitel, UpdateChecker (gültig, einmalig, Security = critical, ungültige Signatur, veralteter/älterer Feed, fehlerhafte Release, ohne Public Key; Tests signieren ihren Feed selbst), Update einspielen (Version gebunden), Reconciler, Domain-Eigentumsnachweis (pending → verified → Route, ohne Nachweis keine Route, Ablauf nach 7 Tagen), Hilfeanfragen (Kontext nur für Betrieb, fremdes Projekt 404, Statuswechsel → Kundenbenachrichtigung), reservierte Hostnamen, nexusd-Fehler → 502, abstürzende Jobs, Login-Rate-Limit, Logout, `gitUrl`-Schema, Job-Sichtbarkeit.

## Bewusst nicht enthalten

- **Passkeys** (nächster Schritt; heute Passwort + Bearer-Token)
- **E-Mail-/Push-Zustellung** von Benachrichtigungen (Struktur ist sprachneutral vorbereitet)
- **Automatisches Einspielen von Sicherheitsupdates im Wartungsfenster** und `maintenance.scheduled`
- **Postgres in der Zelle**, Datenbanken, Postfächer, Geplante Aufgaben als Ressourcen
- Reconciler **korrigiert nicht**, er meldet nur Drift
- Restore-Tests (`lastRestoreTestAt` ist immer `null`), Teamverwaltung per API, Organisationsebene
- `fr`/`es`: Dateien mit englischem Platzhaltertext, Übersetzung folgt
