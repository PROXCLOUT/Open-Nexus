# ADR-0007: Panel-Struktur Kunden → Abonnements → Domains + Services

| | |
|---|---|
| Status | angenommen, teilweise ersetzt durch [ADR-0010](adr-0010-project-layer-fortress.md) (Projekt-Ebene) |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ersetzt | Ressourcenmodell „Organisation → Projekt“ in [control-plane.md](../architecture/control-plane.md); drei getrennte Sichten aus [ADR-0006](adr-0006-frontend-vue-i18n.md) (Technik bleibt) |

## Kontext

Hoster, Agenturen und Selbsthoster kennen die Begriffe aus Plesk („Kunden, Abonnements, Servicepläne, Domains“) und aus Coolify („Projekte, Ressourcen, Services, Deployments“). Drei getrennte Oberflächen (Studio, Workbench, Operator) und das abstrakte „Projekt“ waren schwerer zu erklären als diese bekannten Begriffe. Es fehlten außerdem Kundenverwaltung und Tarife (Limits als Vorlage).

## Entscheidung

### Datenmodell

```text
Serviceplan            Vorlage: Limits (CPU, RAM, Speicher, Anzahl Services/Domains/Datenbanken),
                       Isolationsstufe, Sicherungs-Aufbewahrung
Kunde                  Firma oder Person; Kontakt, Sprache, Status (aktiv/gesperrt)
└── Abonnement         gebucht aus einem Serviceplan (Limits überschreibbar)
    │                  = Zelle = Sicherheits-, Besitz- und Abrechnungsgrenze (ersetzt „Projekt“)
    ├── Domains        zeigen auf einen Service; Zertifikat, DNS-Nachweis
    ├── Services       Website (statisch/PHP/PHP-Legacy) · App (Git/Dockerfile/Compose)
    │                  · Datenbank (MariaDB/PostgreSQL) · Dienst aus dem Katalog (z. B. WordPress, Nextcloud)
    │                  └── Deployments, Logs, Umgebungsvariablen
    ├── Sicherungen    Snapshots + Wiederherstellen
    └── Team & Zugänge Benutzer mit Rolle auf Kunde oder Abonnement
```

- „Zelle pro Projekt“ ([ADR-0002](adr-0002-cell-per-project.md)) gilt unverändert: **eine Zelle pro Abonnement**; alle Services eines Abonnements laufen in dieser Zelle.
- Rollen: plattformweit `operator`; je Kunde `owner`/`admin`; je Abonnement `developer`/`editor`/`readonly`. Fähigkeiten-Schema bleibt.

### Oberfläche

**Ein Panel**, Seitenleiste nach Rolle. Keine getrennten Produkte; was jemand nicht darf, sieht er nicht.

| Bereich | Betreiber | Kunde | Entwickler |
|---|---|---|---|
| Übersicht | ✓ | ✓ | ✓ |
| Kunden | ✓ | – | – |
| Abonnements | ✓ | ✓ | ✓ |
| Domains | ✓ | ✓ | ✓ |
| Services | ✓ | ✓ | ✓ (+ Deployments, Logs, Strg+K) |
| Sicherungen | ✓ | ✓ | ✓ |
| Automatisierungen | ✓ (plattformweit) | ✓ (eigene Abonnements) | ✓ |
| KI (Anbieter, Modelle, Zuweisung, Verbrauch) | ✓ | ✓ (zugewiesene Modelle, API-Schlüssel, Verbrauch) | ✓ |
| Servicepläne | ✓ | – | – |
| Server (Nodes verbinden, Zellen, Platzierung) | ✓ | – | – |
| Updates & Wartung | ✓ | – | – |
| Protokoll | ✓ | – | – |
| Hilfe | ✓ (Anfragen bearbeiten) | ✓ | ✓ |

Der **Assistent** (lokale KI, [ADR-0009](adr-0009-ai-adapter.md)) ist kein eigener Bereich. Er steht überall als Seitenpanel bereit und kann Logs einschätzen, Zustände erklären und Pläne vorschlagen.

Muster: Listen mit Suche, Filter, Status und Schnellaktionen; Detailseiten mit Reitern. Ein Service hat zum Beispiel die Reiter Übersicht · Deployments · Logs · Umgebung · Domains · Einstellungen. Kunden ohne Entwicklerrolle sehen dieselben Seiten in einfacher Sprache und ohne Fachreiter (Grundsatz „Einfach oben, Erweitert aufklappbar“).

### Zielbild

Ein Linux-Server-Build, der drei Werkzeuge zusammenführt: **Plesk** (Hosting-Breite: Kunden, Abonnements, Domains, Mail), **Coolify** (Git- und Docker-Services, mehrere Server verbunden) und **n8n** (Automatisierungen, [ADR-0008](adr-0008-automation-engine.md)). Dazu kommt **lokale KI** als Helfer für Kunden und Betreiber.

Server werden wie bei Coolify verbunden, aber **ohne SSH** ([ADR-0003](adr-0003-agent-not-ssh.md)): gleiches Image im Modus „Worker“, Einmal-Token, WireGuard, signierte nexusd-Operationen. Ein Abonnement wird einem Node zugeordnet (Platzierung).

## Alternativen

- **Nur umbenennen:** schnell, aber ohne Kundenverwaltung und Servicepläne, also kein Ersatz für Plesk.
- **Drei Sichten behalten:** doppelte Navigation, schwerer zu erklären und zu testen.

## Konsequenzen

- API v1 (noch nicht veröffentlicht) wird umgebaut: `/customers`, `/plans`, `/subscriptions`, `/services`, `/domains`. Es gibt keine Kompatibilitätsschicht, weil noch kein Release existiert.
- `nexusd`: `workload.*` bekommt `service` als Argument (mehrere Services pro Zelle).
- Die Kundensicht bleibt einfach: dieselben Seiten mit Textvarianten und ausgeblendeten Fachreitern statt eines eigenen Produkts.
- Konzeptdokumente (Studio/Workbench/Operator) beschreiben ab jetzt **Rollen-Modi** desselben Panels.
