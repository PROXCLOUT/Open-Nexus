# Control Plane

Quelle: Gesamtkonzept Kapitel 8.

## Komponenten

| Komponente | Technik | Aufgabe |
|---|---|---|
| **Control Plane** | Symfony (modularer Monolith), PostgreSQL | Produktlogik, Rechte, Soll-Zustand, API, Jobs, Audit |
| **Reconciler** | Teil der Control Plane | Vergleicht Soll und Ist, korrigiert, meldet Drift |
| **Jobs** | Symfony Messenger auf PostgreSQL | Asynchron mit Status, Wiederholung, Idempotenz |
| **UI** | Vue 3 + TypeScript | Ein Panel, Seitenleiste nach Rolle ([ADR-0007](../decisions/adr-0007-panel-structure.md)) |

Härte Grenze: PHP läuft **nie** als root. Geschäftslogik bleibt hier; privilegierte Arbeit nur in [`nexusd`](agent-nexusd.md).

**Kein RabbitMQ/Redis in der Control Plane:** `[Wahrscheinlich]` Wenige tausend Jobs/Tag — PostgreSQL als Queue reicht. Jeder Extra-Dienst muss gesichert und überwacht werden.

## Ressourcenmodell

Verbindlich: [ADR-0007](../decisions/adr-0007-panel-structure.md) (Kunden, Abonnements, Servicepläne), [ADR-0010](../decisions/adr-0010-project-layer-fortress.md) und [ADR-0011](../decisions/adr-0011-environments-security-contracts.md) (Projekt, Umgebung, Fortress). API: [contracts/openapi.yaml](../../contracts/openapi.yaml).

```text
Serviceplan                 Vorlage: Limits (Decke), Isolation, Sicherheitsstufe, Build-Limits, optionale KI-Standards, selfService
Kunde                       Firma oder Person; Kontakt, Sprache, Status aktiv/gesperrt
├── Benutzer                Rolle owner | admin
└── Abonnement              Plan + Überschreibungen = Decke (Limits, Sicherheitsstufe); Team; Sicherheitseinstellungen
    │                       Berechtigungs-, Kontingent- und Abrechnungsgrenze, KEINE Zelle
    ├── Team                Rolle developer | editor | readonly
    ├── Support-Freigaben   befristete, sichtbare Zugriffsrechte des Betreibers auf Kundeninhalte
    ├── Automatisierungen, KI (Zuweisung, Schlüssel, Verbrauch), Webhooks
    └── Projekt             harte Isolationsgrenze, auf EINEM Node platziert; engere Limits; Ausgangssperre; Erweiterungen
        └── Umgebung        production | staging | preview = eine eigene Zelle (c-<ulid>)
            ├── Services    website | app | database | catalog; je Service: eigene Umgebungsvariablen/Secrets, Deployments
            ├── Domains     Eigentumsnachweis, Zertifikat, Routing auf einen Service der Umgebung
            └── Sicherungen manuell | geplant | vor Deployment | vor Wiederherstellung; Konsistenz; Restore-Test

Plattform: Server (Nodes, Zellen), Regeln und Ausnahmen, Befunde, Quarantänen, Audit, KI-Anbieter, Updates, Store
```

Entscheidungen:

- **Jede Umgebung ist eine eigene Zelle** (`c-<ulid der Umgebung>`). Staging ist ein Klon der Produktion (`cell.clone` aus einem Schnappschuss, Secrets werden nie kopiert), Vorschau gehört zu einem Branch. Dadurch erreicht Staging die Produktion nicht (kein gemeinsames Netz, eigene Secrets, eigenes Dataset). Alle Zellen eines Projekts liegen auf dem Node des Projekts; Umzug und Quarantäne gelten für das Projekt als Ganzes oder für einzelne Umgebungen.
- **Kennungen statt Namen (N14):** nexusd kennt Zellen und Services nur über stabile, aus der ULID abgeleitete Namen; `name` und `slug` sind Anzeige und umbenennbar.
- **Decken-Prinzip:** wirksame Limits und Regeln = Minimum aus Server, Abonnement, Projekt (und Umgebung). Projekte und Umgebungen dürfen nur enger sein (`limit.exceeds_ceiling`); Lockern nur per Ausnahme (`/system/policy-exceptions`). Die Summe der Zellen eines Abonnements wird gegen die Decke gemessen (`subscription.quota_exceeded`).
- **Mitgliedschaft auf Projektebene** gibt es vorerst nicht (offen): Rollen gelten auf Kunde und Abonnement.
- **Löschen ist Markieren:** Projekte und Umgebungen wechseln auf `pending_deletion` mit `purgeAfter` (Standard 7 Tage); endgültig nur `purge` mit zweiter Signatur (N5).
- Platzierung: `Project.nodeId` ist der Soll-Node. Der Reconciler gleicht Soll und Ist je Node ab (`/system/cells`).
- Wirksame KI-Zuweisung eines Abonnements: Zuweisung am Abonnement, sonst am Kunden, sonst Standard des Serviceplans, sonst keine (ab Werk).
- **Store:** ein signierter Katalog (`/store`) mit `kind: template` (Einmalklick-Dienste, werden als Service `kind: catalog` angelegt) und `kind: extension` (Manifest, Klassen `declarative`, `connector`, `system`; Installation pro Projekt mit gepinnter Prüfsumme, Stufe 4, nur die Form ist festgelegt).

## Rollen und Fähigkeiten

Rollen sind Bündel von Fähigkeiten. Jede API-Operation nennt ihre Fähigkeit in `x-capability`; jede Ressource liefert `permissions`. Nicht sichtbare Ressourcen liefern 404, sichtbare, aber nicht erlaubte Aktionen 403.

| Geltungsbereich | Rolle | Bedeutung |
|---|---|---|
| Plattform | `operator` | Betreiber: Verwaltung aller Kunden, Server, Regeln; **kein Zugriff auf Kundeninhalte ohne Support-Freigabe** |
| Kunde | `owner` | Inhaber: Vollzugriff auf den Kunden und alle seine Abonnements, Benutzerverwaltung |
| Kunde | `admin` | wie `owner`, ohne Löschen von Abonnements und ohne Inhaberwechsel |
| Abonnement | `developer` | Projekte verwalten, Services, Deployments, Umgebung, Domains, Sicherungen, Erweiterungen, Automatisierungen, KI-Schlüssel |
| Abonnement | `editor` | Inhalte: lesen, Logs, deployen, Services starten/stoppen |
| Abonnement | `readonly` | lesen (ohne Logs und Geheimnis-Metadaten) |

Fähigkeiten (`x-capability`; o Betreiber, O Inhaber, A Admin, D Entwickler, E Redakteur, R Nur-Lesen):

| Fähigkeit | o | O | A | D | E | R |
|---|---|---|---|---|---|---|
| `customer.create`, `customer.suspend`, `customer.delete`, `customer.notes.manage` | ✓ | – | – | – | – | – |
| `customer.read`, `customer.update`, `customer.users.manage` | ✓ | ✓ | ✓ | – | – | – |
| `serviceplan.read` | ✓ | ✓ | ✓ | – | – | – |
| `serviceplan.manage` | ✓ | – | – | – | – | – |
| `subscription.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `subscription.create`, `subscription.update`, `subscription.members.manage` | ✓ | ✓ | ✓ | – | – | – |
| `subscription.delete` | ✓ | ✓ | – | – | – | – |
| `subscription.limits`, `subscription.suspend` | ✓ | – | – | – | – | – |
| `subscription.security.manage` (Sicherheitseinstellungen) | ✓ | ✓ | ✓ | – | – | – |
| `subscription.audit.read` (eigenes Audit) | ✓ | ✓ | ✓ | – | – | – |
| `project.read`, `extension.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `project.create` | ✓ | ✓ | ✓ | – | – | – |
| `project.manage` (ändern, Umgebungen, Ausgangssperre), `extension.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `project.delete` (markieren, wiederherstellen, endgültig) | ✓ | ✓ | – | – | – | – |
| `project.move` | ✓ | – | – | – | – | – |
| `service.read`, `domain.read`, `backup.read`, `automation.read`, `help.read`, `help.create` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `service.logs`, `service.control`, `service.deploy` | ✓* | ✓ | ✓ | ✓ | ✓ | – |
| `service.manage`, `service.env.read`, `service.env.write`, `domain.manage`, `backup.manage` | ✓* | ✓ | ✓ | ✓ | – | – |
| `automation.manage`, `approval.decide`, `webhook.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `automation.platform`, `help.manage` | ✓ | – | – | – | – | – |
| `support.impersonate` (Als Kunde ansehen, nur lesen), `support.impersonate.act` (handelnd) | ✓ | – | – | – | – | – |
| `content.access` (Kundeninhalte ohne Support-Freigabe, jeder Zugriff protokolliert und für den Kunden sichtbar; nur Betreiberrollen mit dieser Fähigkeit, [ADR-0021](../decisions/adr-0021-operator-roles-content-access.md)) | ✓** | – | – | – | – | – |
| `operator.team.read`, `operator.team.manage` (Betreiber-Team, Rollen; Verwalten nur Administratoren) | ✓** | – | – | – | – | – |
| `integration.read`, `integration.manage` (Integrationen, Routen, Aktionen, Zustellprotokoll, externe Kennungen; ADR-0013) | ✓ | – | – | – | – | – |
| `serviceaccount.read`, `serviceaccount.manage` (Dienstkonten und deren Tokens) | ✓ | – | – | – | – | – |
| `dns.read`, `certificate.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `dns.manage`, `certificate.manage` (Zonen, Einträge, Zertifikate der eigenen Domains) | ✓ | ✓ | ✓ | ✓ | – | – |
| `dns.provider.read`, `dns.provider.manage` (DNS-Anbieter, write-only Tokens) | ✓ | – | – | – | – | – |
| `mail.read` (Mail-Domains, Postfächer, Ampel, Einrichtungsdaten) | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `mail.manage` (Domains aktivieren, Postfächer, Aliase, Spam, DKIM) | ✓ | ✓ | ✓ | ✓ | – | – |
| `mailserver.read`, `mailserver.manage` (Mail-Server, Replikation, Warteschlange) | ✓ | – | – | – | – | – |
| `files.read`, `files.write` (Dateimanager, Editor; Kundeninhalt, `x-content`) | ✓* | ✓ | ✓ | ✓ | ✓ | – |
| `terminal.use` (Web-Terminal, `x-reauth`, `x-content`) | ✓* | ✓ | ✓ | ✓ | – | – |
| `terminal.manage` (fremde Sitzungen beenden) | ✓ | ✓ | ✓ | – | – | – |
| `ssh.read`, `ssh.manage` (SSH/SFTP-Benutzer, Schlüssel) | ✓ | ✓ | ✓ | ✓ | – | – |
| `cron.read`, `cron.manage` (Cron-Jobs der Umgebung; Zugang je Abonnement über den Schalter `access.cron`) | ✓ | ✓ | ✓ | ✓ | ✓ (nur `cron.read`) | – |
| `package.read` (Pakete ansehen, nachschlagen) | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| `package.manage` (npm/apt-Pakete in Zellen installieren, deaktivieren, entfernen) | ✓ | ✓ | ✓ | ✓ | – | – |
| `storesource.read`, `storesource.manage` (Bibliotheksquellen, Spiegel) | ✓ | – | – | – | – | – |
| `store.read`, `store.manage` (eigene Store-Einträge, Versionen, Installationsskripte, Testlauf; ADR-0018) | ✓ | – | – | – | – | – |
| `ingress.read`, `ingress.manage` (Cloudflare Tunnel / direkt) | ✓ | – | – | – | – | – |
| `ai.use`, `ai.usage.read` | ✓ | ✓ | ✓ | ✓ | ✓ (nur `assistant`) | – |
| `ai.keys.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `ai.consent` | ✓ (im Namen, protokolliert) | ✓ | ✓ | – | – | – |
| `ai.manage`, `ai.assign` | ✓ | – | – | – | – | – |
| `security.read` (Übersicht, Regeln, Befunde, Quarantänen des eigenen Bereichs) | ✓ | ✓ | ✓ | ✓ | – | – |
| `security.manage` (Befunde bestätigen/schließen/beheben) | ✓ | ✓ | ✓ | ✓ | – | – |
| `security.rules.manage` (Regelmodus verschärfen; Serverebene nur Betreiber) | ✓ | ✓ | ✓ | – | – | – |
| `security.exceptions.manage`, `security.quarantine`, `security.quarantine.release`, `security.evidence.read` | ✓ | – | – | – | – | – |
| `support.access.manage` (Freigaben des Abonnements verwalten) | ✓ | ✓ | ✓ | – | – | – |
| `system.read`, `system.update`, `node.manage`, `audit.manage` | ✓ | – | – | – | – | – |
| `stack.read` (eigene Compose-Stacks ansehen, ADR-0030), `stack.manage` (anlegen, ändern, ausrollen; unter den Betreiberrollen nur Administrator) | ✓ | – | – | – | – | – |
| `waf.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `waf.manage` (Modus, Ausnahmen der eigenen Websites; ADR-0016) | ✓ | ✓ | ✓ | ✓ | – | – |
| `waf.system.read`, `waf.system.manage` (WAF-Standards, eigene SecLang-Regeln) | ✓ | – | – | – | – | – |
| `ips.read`, `ips.manage` (Einbruchsabwehr: CrowdSec/Fail2Ban) | ✓ | – | – | – | – | – |
| `malware.read` | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| `malware.scan`, `malware.manage` (Scans, Zeitpläne, Erlaubnisliste) | ✓ | ✓ | ✓ | ✓ | – | – |
| `malware.quarantine.manage` (isolierte Dateien zurückholen/löschen) | ✓* | ✓ | ✓ | ✓ | – | – |
| `malware.system.read`, `malware.system.manage` (Engines, Signaturen, Berichtsvorlage, Schwellen) | ✓ | – | – | – | – | – |
| `wordpress.read` | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| `wordpress.manage` (Updates, Klon, Härtung, Passwort-Reset, Suchen/Ersetzen) | ✓* | ✓ | ✓ | ✓ | – | – |
| `backuptarget.read`, `backuptarget.manage` (Sicherungsziele, restic-Repository, Speicher-Übersicht) | ✓ | – | – | – | – | – |
| `monitor.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `monitor.manage`, `alert.read`, `alert.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `monitor.system.manage` (Prüfstandorte, Prüf-Agenten) | ✓ | – | – | – | – | – |
| `vulnerability.read`, `vulnerability.manage` (Schwachstellen im eigenen Bereich, Abschwächung markieren) | ✓ | ✓ | ✓ | ✓ | – | – |
| `vulnerability.accept`, `vulnerability.feed.read`, `vulnerability.feed.manage` (Risiko übernehmen, Quellen) | ✓ | – | – | – | – | – |
| `security.ip.read` (IP-Detailansicht im Lagezentrum) | ✓ | – | – | – | – | – |
| `settings.read`, `settings.manage` (globale Einstellungen, `/system/settings`) | ✓ | – | – | – | – | – |
| `software.read` (Updates im eigenen Bereich, Richtlinien lesen) | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| `software.update` (Software-Updates einspielen; Plattform nur über `system.update`) | ✓* | ✓ | ✓ | ✓ | – | – |
| `software.policy.manage` (Update-Richtlinie des Abonnements/Projekts) | ✓ | ✓ | ✓ | ✓ | – | – |
| `billing.read` (Abrechnungsstatus, Rechnungen; Kunden nur eigener Kunde) | ✓ | ✓ | ✓ | – | – | – |
| `billing.checkout` (gehostete Bezahlseite und Kundenportal) | – | ✓ | ✓ | – | – | – |
| `billing.manage` (Abrechnungs-Connector, Preise, Abgleich) | ✓ | – | – | – | – | – |

`✓*` = nur mit aktiver **Support-Freigabe**, wenn die Operation `x-content: true` trägt (Logs, Umgebungswerte, Datenbankpasswort-Rotation, KI-Diagnose, Backup- und Beweis-Download, technischer Kontext der Hilfeanfragen). Verwaltungsaktionen (sperren, Limits, löschen markieren, Quarantäne) bleiben ohne Freigabe möglich, sind aber auditiert.

`✓**` = nur Betreiber mit passender **Betreiberrolle** (ADR-0021): `Administrator` hält alles, `Support` entspricht dem bisherigen Verhalten (Kundeninhalte nur mit Support-Freigabe), `Techniker` und `Nur lesen` sind Voreinstellungen, eigene Rollen sind eine Auswahl des Katalogs. Wo `✓*` steht, ersetzt `content.access` die Support-Freigabe; jeder solche Zugriff wird als `operator.content_access` protokolliert und ist für den Kunden sichtbar.

**Sammelaktionen** (`/bulk/*`) haben als Operation `authenticated`; geprüft wird **je Element** die Fähigkeit der Einzelaktion (`x-item-capability`), fehlende Fähigkeit macht nur das Element `forbidden`. `software.update` mit `✓*`: Betreiber nur mit Support-Freigabe, soweit Kundeninhalt berührt wird (App-Pakete, Datenbanken); Plattform-Updates brauchen `system.update`. Die Selbstregistrierung (`/signup*`, `/billing/webhooks/stripe`) ist `public` und durch Einmal-Token bzw. Signatur und Ratenbegrenzung geschützt.

`authenticated` = jeder angemeldete Benutzer (Ergebnis ist auf Sichtbares beschränkt); `public` = ohne Bearer (Signatur, Einmal-Token, Anmeldung); `ai-key` = KI-Schlüssel eines Abonnements. Die Prüfung läuft in einer zentralen Stelle (`Access`), nicht in Controllern.

### Erneute Bestätigung, Inhaltszugriff, zweite Signatur

| Erweiterung | Bedeutung | Durchsetzung |
|---|---|---|
| `x-reauth: true` | sensible Aktion (Löschen, Rollenänderung, Token-/Schlüsselerzeugung, KI-Einwilligung, Quarantäne-Freigabe, Ausnahmen, Sicherheitseinstellungen, MFA-Änderungen, Audit-Ziel, Downloads) | Header `X-Nexus-Reauth` aus `POST /auth/reauth` (5 Minuten, an Benutzer und Sitzung gebunden); sonst `403 auth.reauth_required` |
| `x-content: true` | Kundeninhalt | für Betreiber ohne Mitgliedschaft aktive `SupportAccessGrant` (Bereich, Inhaltstyp, ≤ 24 h) nötig; sonst `403 support.access_required`; jede Nutzung `support_access.used` |
| `x-approval: true` | unumkehrbar (Projekt/Umgebung endgültig löschen, Sicherung löschen, Node entfernen) | `approval` mit Passkey-Signatur im `confirm`-Body; nexusd prüft sie selbst ([nexusd-ops.md](../../contracts/nexusd-ops.md)) |

Anmeldung: `POST /auth/login` liefert bei MFA eine Challenge; Passkeys sind der Standard (WebAuthn-JSON), TOTP mit Wiederherstellungscodes der Rückfall. Sitzungen und Geräte sind einsehbar und einzeln widerrufbar (`/me/sessions`), der Anmeldeverlauf unter `/me/login-history`. IP-Freigabeliste je Abonnement ab Sicherheitsstufe `professional`. Sicherheitsstufen: [Begleitdokument 2.2](../vision/festung-build-store.md).

KI-Fähigkeiten und Datenschutzregeln: [ADR-0009](../decisions/adr-0009-ai-adapter.md), [platform/ai.md](../platform/ai.md).

## Module des modularen Monolithen

| Modul | Verantwortung | API-Bereiche (Tags) |
|---|---|---|
| Identity | Anmeldung, MFA, Passkeys, Sitzungen, erneute Bestätigung, zweite Signatur (Challenge), API-Tokens, Einladungen, Mitgliedschaften, Fähigkeiten, Rate-Limit | Auth, Me |
| Customers | Kunden, Kundenbenutzer, Sperren | Customers |
| Plans | Servicepläne | Plans |
| Subscriptions | Abonnements, Limits (Decke), Team, Sicherheitseinstellungen | Subscriptions |
| **Projects** | Projekte, Umgebungen (je eine Zelle), Platzierung, Umzug, Ausgangssperre, Klonen/Promoten, Löschen mit Karenzzeit | Projects, Environments |
| Services | Services, Deployments (Zustandsprüfung, Herkunft), Umgebung, Logs, Compose-Prüfung | Services |
| **Store** | signierter Katalog (Vorlagen, Erweiterungen), Installationen je Projekt | Store, Extensions |
| **Impersonation** (in Security) | „Als Kunde ansehen“ ([support-access.md](../../contracts/support-access.md)): Sitzung mit den Rechten des Zielbenutzers (nie mehr), `view`/`act`, feste Sperrliste von Operationen, Bestätigung des Kunden optional, Banner-Daten (`/impersonations/current`), Audit je Anfrage in `act` | Security |
| **Security** | Regeln, Ausnahmen, Befunde, Quarantäne und Beweise, Support-Freigaben, Sicherheitsübersicht | Security |
| **Audit** | Ereignisformat mit Prüfsummen-Kette, Prüfpunkte, Kopie außerhalb, Übernahme der nexusd-Ketten | Audit |
| Domains | Domains, Nachweis, Routen | Domains |
| Backups | Sicherungen, Aufbewahrung, Restore-Test | Backups |
| **Nodes** | Server verbinden (Join-Tokens, Registrierung, WireGuard-Adressen), Node-Überwachung, Platzierung, Drain, Reconciler über alle Nodes | Servers |
| **Automations** | Definitionen (versioniert), Auslöser (Ereignisse, eingehende Webhooks, Zeitplan), Läufe, Freigaben; Messenger-Queue | Automations, Webhooks (`/hooks`) |
| **AI** | Anbieter, Modelle, Zuweisungen, Kontingent und Verbrauch, Schlüssel, Einwilligung, Assistent und Diagnose, KI-Gateway (`/ai/v1`); Adapter `AiProvider` (`anthropic`, `openai`, `ollama`, `openai-compatible`, Fake) | AiAdmin, Ai, AiGateway |
| **Integrations** | admin-definierte Integrationen ([ADR-0013](../decisions/adr-0013-integrations.md), [integrations.md](../../contracts/integrations.md)): Verbindungen mit write-only Geheimnissen, eingehende Routen (Verifikation, Deduplizierung, Zustellprotokoll, asynchrone Verarbeitung), ausgehende Aktionen (logikfreie Vorlagen, SSRF-Schutz, Idempotenz), Ereignis-Abonnements, Datenkarten (Cache, Zeitlimit, nie seitenbrechend), `externalRefs`, SSO-Assertions (EdDSA, JWKS), Dienstkonten mit Tokens (Freigabe-Pflicht für Zerstörendes), Vorlagen; Notschalter und Auto-Abschaltung; Anbindung an Automatisierungen (`integration_route`, `integration_action`, `lookup_ref`) | Integrations |
| **Metrics** | Zeitreihen und Kurzübersicht ([metrics.md](../../contracts/metrics.md)): Abfrageschicht über VictoriaMetrics (Produktion) bzw. lokalen Stichprobenspeicher (Entwicklung, nexusd `metrics.sample`), LTTB-Downsampling, Aufbewahrungsstufen, Schwellwert-Ereignis | Metrics |
| **Capacity** | Kapazitätsrechnung je Node ([capacity.md](../../contracts/capacity.md)): zuteilbar = Hardware × Überbuchung − Systemreserve, Summe der wirksamen Projektlimits, Vorschau (Was-wäre-wenn, Kunden anonymisiert), Prüfung `capacity.exceeded` mit Ausnahme `capacity.allocatable`, Ereignisse `capacity.warning|critical`; Einstellungsabschnitt `capacity` | Servers, Settings |
| **Hosting** | DNS-Anbieter und Zonen (Adapter `DnsProvider`: `powerdns-local`, `cloudflare`, `hetzner`, `manual`; Sekundäre per AXFR/TSIG), Zertifikate (Caddy/ACME, Staging, eigene), Mail-Server/-Domains/-Postfächer (Adapter `MailEngine`: Postfix + Dovecot + Rspamd, Stalwart möglich; lokal, anderer Node, extern), Ingress (Cloudflare Tunnel oder direkt), Laufzeiten (PHP, Node.js), Dateimanager, Web-Terminal, SSH-Gateway; Plattformzellen `p-edge|p-dns|p-mail|p-ssh` über `platform.cell.ensure`; Control Plane = einzige Quelle des Soll-Zustands, Reconciler gleicht jeden Node ab ([ADR-0014](../decisions/adr-0014-hosting-stack-dev-host.md)) | DNS, Certificates, Mail, Runtimes, System (`/system/ingress`) |
| **Library** | Erweiterungsbibliothek ([ADR-0015](../decisions/adr-0015-extension-library.md)): Pakete (npm, apt) nur in Zellen, Prüfung (OSV, Lizenz, Prüfsummen, Skripte aus), Spiegel je Node, Quellen, Vertrauensstufen | StoreSources, Store |
| **WAF** | Coraza-/CRS-Modus je Website, typisierte Ausnahmen mit Ablauf, eigene SecLang-Regeln (Prüfung, Probelauf, Aktivierung), Ereignisse und Kennzahlen ([ADR-0016](../decisions/adr-0016-security-ops-stack.md), [security-ops.md](../../contracts/security-ops.md)) | WAF |
| **IntrusionPrevention** | Adapter `IntrusionPrevention`: `crowdsec` (Standard) und `fail2ban`, genau eine Engine je Node; Szenarien/Jails, Sperren, Erlaubnisliste, Konsole (optional) | IntrusionPrevention |
| **Malware** | ClamAV + YARA: Scans (Rolle `scanner`, Zelle `p-scan`), Zeitpläne, Berichte mit Messwerten (JSON/CSV/PDF), Quarantäne, Erlaubnisliste, Signatur-Updates; Mail-Scan über `p-mail` | Malware |
| **WordPress** | WP-CLI-Toolkit: Inventar, Updates (Plan, Probelauf in Staging), Klon, Wartungsmodus, Härtung, Passwort-Reset, Suchen/Ersetzen, Installation aus der Vorlage | WordPress |
| **BackupTargets** | restic-Ziele (S3 und andere; Adapter je `type`), Zugangsdaten-Klassen `write`/`read`/`maintenance` (write-only), Rechteprüfung, Richtlinien mit Aufbewahrung und 3-2-1-Bewertung, Restore-Tests, Speicher-Übersicht | BackupTargets, Backups |
| **Monitoring** | Monitore mit externen Standorten (Prüf-Agent), Verfügbarkeit, Alarmregeln, Vorfälle | Monitoring |
| **Vulnerabilities** | CVE-Abgleich: lokaler Spiegel (OSV, Debian Security Tracker, CISA KEV, EPSS, WPVulnerability), Inventare (`inventory.collect`), Befunde (`update.security_applied`), Risikoübernahme, Digest | Vulnerabilities |
| **Security (Lagezentrum)** | Bedrohungskarte (Land/AS, ohne IPs), Live-Strom (SSE), Auffälligkeiten, KI-Lagebericht über den KI-Adapter, GeoIP (DB-IP Lite) | Security |
| Notifications | Ereigniskatalog, Posteingang, E-Mail, ausgehende Webhooks ([events.md](../../contracts/events.md)) | Notifications, Webhooks |
| Help | Hilfeanfragen mit technischem Kontext | Help |
| System | Updates (nur Sicherheitskorrekturen automatisch, verschiebbar), Wartung, Jobs, Übersicht, Suche, Topologie (`/system/topology`) | System, Jobs, Overview, Search |
| **Settings** | globale Einstellungen in Abschnitten („Werkzeuge und Einstellungen“): allgemein/Marke, Kundenstandards, Hosting-Standards, DNS, Mail, Sicherungen, Sicherheit, Benachrichtigungen, Updates, Store, Aufbewahrung; Schema für generische Formulare mit Hinweis/Hilfe/Beispiel je Feld; bedingte erneute Bestätigung je Feld; Standardwerte wirken nur auf Neues; öffentliches Branding | Settings |
| **Software** | Update-Center: Inventar (Plattform, Laufzeiten, Erweiterungen, App-Vorlagen/-Pakete, Datenbanken, EOL), Updates je Bereich, Einspielen im Stapel mit Plan (Breaking, Ausfall, Sicherung, Probelauf im Staging-Klon), Richtlinien je Abonnement/Projekt (N12: automatisch nur Sicherheit; Pins) | Software |
| **Bulk** | Sammelaktionen: Auflösen von `ids`/`filter`, Plan je Element mit `planHash`, Eltern-Job + Kind-Jobs, Fortschritt, Teilfehler, Wiederholen/Abbrechen, Grenzen (200 Elemente, Ratenbegrenzung); wiederverwendet die Dienste der Einzelaktionen, prüft Fähigkeiten je Element | Bulk |
| **Billing** | generischer Billing-Vertrag ([billing.md](../../contracts/billing.md)): Zustandsmaschine, Mahnablauf mit aktivem Abgleich, idempotente Webhook-Verarbeitung (Deduplizierung, Reihenfolge, Abgleich-Job), Selbstregistrierung; **Adapter** `BillingProvider` (Stripe-Connector, später z. B. Invoice Ninja) hinter dem Connector-Vertrag; Geheimnisse write-only; nie Kartendaten ([ADR-0012](../decisions/adr-0012-billing-stripe-connector.md)) | Billing |

Regeln:

- Module sprechen nur über Dienste und Ereignisse miteinander; privilegierte Arbeit läuft ausschließlich über nexusd-Operationen ([nexusd-ops.md](../../contracts/nexusd-ops.md)), je Node über dessen Adresse.
- **Nodes:** Der Client für nexusd wird je Node aufgelöst (lokal Unix-Socket, Worker per WireGuard-URL). Jobs tragen den Ziel-Node aus der Platzierung. Bei `offline` Node schlagen Jobs mit `node.offline` fehl (Wiederholung mit Backoff), der Reconciler meldet Drift statt zu korrigieren.
- **Automations:** Ein Lauf handelt mit den Rechten seines Besitzers; die Engine ruft die öffentliche API intern über dieselben Controller-Dienste mit dem Besitzer als Akteur (Audit-Akteur `automation:<id>`). Zerstörende Aktionen nur nach `approval`-Schritt. Logs und KI-Ausgaben werden nur als Daten weitergereicht.
- **Settings:** Jeder Abschnitt hat eine Version (optimistische Sperre) und ein Schema mit i18n-Schlüsseln je Feld; Änderungen schreiben Audit (`settings.section.changed`) ohne Geheimnisse. Sicherheitsstandards wirken als Boden, Update-Standards als Decke; Standardwerte ändern nie bestehende Ressourcen.
- **Software/Bulk:** Ein Stapel ist ein Eltern-Job mit Kind-Jobs je Element; jedes Kind läuft unter den Rechten des auslösenden Benutzers über dieselben Dienste wie die Einzelaktion (kein Sonderpfad an Prüfungen vorbei). Der Wartungsplaner kündigt automatische Updates vor dem Einspielen an und prüft die wirksame Richtlinie (strengste Stufe aus Server, Abonnement, Projekt).
- **Billing:** Webhooks werden nur gespeichert und quittiert; Wirkung im Messenger, idempotent je `event.id` und Abonnement. Folgen (Sperren/Wiederaufnehmen) nur nach aktivem Abgleich mit dem Anbieter; Sperren sind `suspendedBy: billing` und heben keine Betreiber-/Kundensperre auf. Ausfall des Connectors sperrt nichts. Der Adapter hat als Netzziel nur den Anbieter und erhält Schlüssel pro Aufruf von der Control Plane.
- **AI:** Der Assistent und der KI-Schritt der Automatisierungen laden Kontext nur mit den Rechten der fragenden Person bzw. des Besitzers, schwärzen ihn (Tokens, Passwörter, Schlüssel, E-Mail-Adressen) und trennen Daten von Anweisungen. Verbrauch wird je Anfrage gebucht; das Gateway prüft Schlüssel, Zuweisung, Zweck, Einwilligung und Kontingent in dieser Reihenfolge.

## Komponente

[components/control-plane/README.md](../../components/control-plane/README.md)

**Integrationen und Metriken (Capability-Hinweise):** `GET /cards`, `POST /integrations/{id}/sso-link` sind `authenticated`; geprüft wird je Ressource die Sichtbarkeit und die `visibilityCapability` der Karte. `POST /hooks/i/{integrationKey}/{routeKey}` und `GET /integrations/sso/jwks` sind `public` (Route: Verifikation, Rate-Limit, Größe; JWKS: öffentlich). `GET /metrics/series|summary` prüfen je `scope`: `node` → `system.read`, `subscription` → `subscription.read`, `project`/`environment` → `project.read`, `service` → `service.read`. Dienstkonto-Tokens (`nxsa_…`) tragen nur eine Teilmenge der Fähigkeiten des Anlegers; Aktionen „Plan, dann bestätigen“ mit `confirm: true` verlangen dort die Freigabe eines Menschen (`403 serviceaccount.human_approval_required`).
