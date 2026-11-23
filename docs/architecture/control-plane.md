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

Verbindlich: [ADR-0007](../decisions/adr-0007-panel-structure.md). Ersetzt „Organisation → Projekt“. API: [contracts/openapi.yaml](../../contracts/openapi.yaml).

```text
Serviceplan                 Vorlage: Limits (cpu, memoryMB, diskGB, maxServices, maxDomains, maxDatabases,
                            backupRetentionDays), Isolation, optionale KI-Standards, selfService
Kunde                       Firma oder Person; Kontakt, Sprache, Status aktiv/gesperrt
├── Benutzer                Rolle owner | admin
└── Abonnement              Serviceplan + Überschreibungen = Zelle (slug = Zellname) auf einem Node
    │                       Status provisioning | active | suspended | error | deleting
    ├── Services            website | app | database | catalog (je: Status, Umgebungsvariablen, Logs)
    │   └── Deployments     website/app/catalog; Rollback mit Sicherung vor jedem Deployment
    ├── Domains             Eigentumsnachweis (TXT), Zertifikat, Routing auf einen Service
    ├── Sicherungen         manuell | geplant | vor Deployment | vor Wiederherstellung; Restore-Test
    ├── Team                Rolle developer | editor | readonly
    ├── Automatisierungen   Auslöser + Schritte; Läufe; Freigaben
    └── KI                  wirksame Zuweisung, KI-Schlüssel für das Gateway, Verbrauch

Plattform: Server (Nodes, Zellen), KI-Anbieter und -Modelle, Webhooks, Updates, Wartung, Protokoll
```

- Eine Zelle je Abonnement ([ADR-0002](../decisions/adr-0002-cell-per-project.md) gilt unverändert); alle Services eines Abonnements laufen in dieser Zelle und sind dort über ihren Namen (`service` in nexusd) adressiert.
- Platzierung: `Subscription.nodeId` ist der Soll-Node. Der Reconciler gleicht Soll und Ist je Node ab (`/system/cells`).
- Effektive Limits = Serviceplan, überlagert mit `limitOverrides`. Sie werden bei Anlage von Services/Domains geprüft (`limit.exceeded`) und gemessen (`subscription.quota_exceeded`).
- Wirksame KI-Zuweisung eines Abonnements: Zuweisung am Abonnement, sonst am Kunden, sonst Standard des Serviceplans, sonst keine (ab Werk).

## Rollen und Fähigkeiten

Rollen sind Bündel von Fähigkeiten. Jede API-Operation nennt ihre Fähigkeit in `x-capability`; jede Ressource liefert `permissions`. Nicht sichtbare Ressourcen liefern 404, sichtbare, aber nicht erlaubte Aktionen 403.

| Geltungsbereich | Rolle | Bedeutung |
|---|---|---|
| Plattform | `operator` | Betreiber: alles |
| Kunde | `owner` | Inhaber: Vollzugriff auf den Kunden und alle seine Abonnements, Benutzerverwaltung |
| Kunde | `admin` | wie `owner`, ohne Löschen von Abonnements und ohne Inhaberwechsel |
| Abonnement | `developer` | Services, Deployments, Umgebung, Domains, Sicherungen, Automatisierungen, KI-Schlüssel |
| Abonnement | `editor` | Inhalte: lesen, Logs, deployen, Services starten/stoppen |
| Abonnement | `readonly` | lesen (ohne Logs und Geheimnis-Metadaten) |

Fähigkeiten (`x-capability`):

| Fähigkeit | operator | owner | admin | developer | editor | readonly |
|---|---|---|---|---|---|---|
| `customer.create`, `customer.suspend`, `customer.delete` | ✓ | – | – | – | – | – |
| `customer.read`, `customer.update` | ✓ | ✓ | ✓ | – | – | – |
| `customer.users.manage` | ✓ | ✓ | ✓ | – | – | – |
| `serviceplan.read` | ✓ | ✓ (Selbstbedienungs- und eigene Pläne) | ✓ | – | – | – |
| `serviceplan.manage` | ✓ | – | – | – | – | – |
| `subscription.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `subscription.create` | ✓ | ✓ (Plan mit `selfService`) | ✓ (ebenso) | – | – | – |
| `subscription.update`, `subscription.members.manage` | ✓ | ✓ | ✓ | – | – | – |
| `subscription.delete` | ✓ | ✓ | – | – | – | – |
| `subscription.limits` (Plan wechseln, Überschreibungen, verschieben), `subscription.suspend` | ✓ | – | – | – | – | – |
| `service.read`, `domain.read`, `backup.read`, `automation.read`, `help.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `service.logs`, `service.control`, `service.deploy` | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| `service.manage`, `service.env.read`, `service.env.write`, `domain.manage`, `backup.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `automation.manage`, `approval.decide`, `webhook.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `automation.platform` | ✓ | – | – | – | – | – |
| `help.create` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `help.manage` | ✓ | – | – | – | – | – |
| `ai.use`, `ai.usage.read` | ✓ | ✓ | ✓ | ✓ | ✓ (nur `assistant`) | – |
| `ai.keys.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `ai.consent` | ✓ (im Namen des Kunden, protokolliert) | ✓ | ✓ | – | – | – |
| `ai.manage`, `ai.assign` | ✓ | – | – | – | – | – |
| `system.read`, `system.update`, `node.manage` | ✓ | – | – | – | – | – |

`authenticated` = jeder angemeldete Benutzer (Ergebnis ist auf Sichtbares beschränkt); `public` = ohne Bearer (Signatur bzw. Einmal-Token); `ai-key` = KI-Schlüssel eines Abonnements. Die Prüfung läuft in einer zentralen Stelle (`Access`), nicht in Controllern. Das Kontingent und die Einwilligung der KI werden zusätzlich im Gateway und im Assistenten geprüft.

KI-Fähigkeiten und Datenschutzregeln: [ADR-0009](../decisions/adr-0009-ai-adapter.md), [platform/ai.md](../platform/ai.md).

## Module des modularen Monolithen

| Modul | Verantwortung | API-Bereiche (Tags) |
|---|---|---|
| Identity | Anmeldung, Token, Einladungen, Mitgliedschaften, Fähigkeiten, Rate-Limit | Auth, Me |
| Customers | Kunden, Kundenbenutzer, Sperren | Customers |
| Plans | Servicepläne | Plans |
| Subscriptions | Abonnements, Limits, Team, Platzierung, Umzug | Subscriptions |
| Services | Services, Deployments, Umgebung, Logs, Katalog | Services, Catalog |
| Domains | Domains, Nachweis, Routen | Domains |
| Backups | Sicherungen, Aufbewahrung, Restore-Test | Backups |
| **Nodes** | Server verbinden (Join-Tokens, Registrierung, WireGuard-Adressen), Node-Überwachung, Platzierung, Drain, Reconciler über alle Nodes | Servers |
| **Automations** | Definitionen (versioniert), Auslöser (Ereignisse, eingehende Webhooks, Zeitplan), Läufe, Freigaben; Messenger-Queue | Automations, Webhooks (`/hooks`) |
| **AI** | Anbieter, Modelle, Zuweisungen, Kontingent und Verbrauch, Schlüssel, Einwilligung, Assistent und Diagnose, KI-Gateway (`/ai/v1`); Adapter `AiProvider` (`anthropic`, `openai`, `ollama`, `openai-compatible`, Fake) | AiAdmin, Ai, AiGateway |
| Notifications | Ereigniskatalog, Posteingang, E-Mail, ausgehende Webhooks ([events.md](../../contracts/events.md)) | Notifications, Webhooks |
| Help | Hilfeanfragen mit technischem Kontext | Help |
| System | Updates, Wartung, Audit, Jobs, Übersicht, Suche | System, Jobs, Overview, Search |

Regeln:

- Module sprechen nur über Dienste und Ereignisse miteinander; privilegierte Arbeit läuft ausschließlich über nexusd-Operationen ([nexusd-ops.md](../../contracts/nexusd-ops.md)), je Node über dessen Adresse.
- **Nodes:** Der Client für nexusd wird je Node aufgelöst (lokal Unix-Socket, Worker per WireGuard-URL). Jobs tragen den Ziel-Node aus der Platzierung. Bei `offline` Node schlagen Jobs mit `node.offline` fehl (Wiederholung mit Backoff), der Reconciler meldet Drift statt zu korrigieren.
- **Automations:** Ein Lauf handelt mit den Rechten seines Besitzers; die Engine ruft die öffentliche API intern über dieselben Controller-Dienste mit dem Besitzer als Akteur (Audit-Akteur `automation:<id>`). Zerstörende Aktionen nur nach `approval`-Schritt. Logs und KI-Ausgaben werden nur als Daten weitergereicht.
- **AI:** Der Assistent und der KI-Schritt der Automatisierungen laden Kontext nur mit den Rechten der fragenden Person bzw. des Besitzers, schwärzen ihn (Tokens, Passwörter, Schlüssel, E-Mail-Adressen) und trennen Daten von Anweisungen. Verbrauch wird je Anfrage gebucht; das Gateway prüft Schlüssel, Zuweisung, Zweck, Einwilligung und Kontingent in dieser Reihenfolge.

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

```text
Organisation
└── Projekt                      ← Besitz-, Sicherheits-, Abrechnungsgrenze = Zelle(n)
    ├── Umgebung (Produktion / Staging / Vorschau)
    │   ├── Websites & Apps
    │   ├── Domains & Routen
    │   ├── Datenbanken
    │   ├── Postfächer
    │   ├── Speicher
    │   ├── Geplante Aufgaben
    │   └── Sicherungen
    ├── Team & Rechte
    └── Verknüpfungen (Dateien, Aufgaben, Verträge, Rechnungen)
```

## Rollen und Fähigkeiten

Rollen = Bündel aus Fähigkeiten (lesen, Secrets lesen, deployen, schreiben, löschen, verwalten), vergeben auf Organisation, Projekt, Umgebung oder Ressource.

Mitgeliefert: Inhaber, Admin, Entwickler, Redakteur, Buchhaltung, Nur-Lesen, Support (zeitlich begrenzt, protokolliert).

KI-Fähigkeiten (`ki.nutzen`, `ki.inferenz`, `ki.trainieren`, `ki.daten.freigeben`, `ki.gpu`, `ki.modell.verwalten`) folgen demselben Schema — siehe [platform/ai.md](../platform/ai.md).

## Komponente

[components/control-plane/README.md](../../components/control-plane/README.md)
