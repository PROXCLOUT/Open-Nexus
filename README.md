# OpenNexus OS

**Die Open-Source-Hosting-Distribution für Menschen, Entwickler und deren Kunden.**

Projektbericht (Vision, Stack, Funktionen, Stand): [docs/github-bericht.md](docs/github-bericht.md)

Ein Image booten, Domain eintragen, fertig: ein Server, der Websites, Apps, E-Mail, Datenbanken und VMs sicher betreibt.

| | |
|---|---|
| Status | Lauffähig auf einer Test-VM (Debian 13, Incus, Cloudflare Tunnel); Betrieb mit echten Kundendaten noch nicht freigegeben, siehe [docs/status.md](docs/status.md) |
| Version | Konzept 2.1 |
| Lizenz | AGPL-3.0 (geplant) |
| Arbeitsname | OpenNexus OS (Distribution) / OpenNexus (Plattform) |

Der Kern läuft lokal mit einem Fake-Backend und auf einer Test-VM mit Incus. Das OS-Image, die Produktionsinstallation auf einem Hetzner-Server und die Stufe-0-Messungen stehen noch aus. Stand und offene Punkte: [docs/status.md](docs/status.md), Details: [CONTRIBUTING.md](CONTRIBUTING.md#aktueller-stand).

## Versprechen

| | Bedeutet |
|---|---|
| **Sicher** | Projektzellen isoliert; signiertes, unveränderliches System; Secrets nie im Klartext |
| **Schnell** | Cache und Bot-Schutz ab Werk; schnelle Bedienung |
| **Erreichbar** | Workloads überleben die Control Plane; WCAG 2.2 AA; mobil bedienbar |
| **Connectbar** | Alles, was die UI kann, geht auch über API, CLI und MCP |

## Drei Oberflächen, eine API

| Sicht | Für | Fokus |
|---|---|---|
| **Studio** | Kunden | Zustände in Sätzen, geführte Abläufe |
| **Workbench** | Entwickler | Git, Container, Deployments, Logs |
| **Operator** | Betreiber | Nodes, Zellen, Updates, Backups |

Mitgeliefert sind die Sprachen Deutsch (Quelle), Englisch, Französisch und Spanisch. Französisch und Spanisch sind vorerst englische Platzhalter. Texte kommen aus Schlüsseln, nicht aus dem Server.

## Architektur auf einen Blick

```text
Studio · Workbench · Operator · API · CLI · MCP
        ↓
Control Plane (Symfony · PostgreSQL · Reconciler)
        ↓
Plattformzellen (Edge · DNS · Mail · KI · Backup · …)
        ↓
Projektzellen (je Dataset, Netz, Limits, eigene Engine)
        ↓
nexusd · Incus · ZFS · nftables · WireGuard
        ↓
Unveränderliches Basis-Image (Debian 13) · A/B-Updates
```

Auf der Test-VM laufen Incus, nexusd als Dienst, die Edge-Zelle `p-edge` und die Plattformzellen `p-ssh`, `p-scan`, `p-ai` und `p-mail` (Stand: [docs/status.md](docs/status.md)). ZFS und das OS-Image sind noch Konzept.

## Schnellstart

Voraussetzungen: Go 1.27+ (nexusd; die CLI braucht 1.24), PHP 8.4, Composer, Node.js 20, make. Ohne Root-Rechte lassen sich alle Werkzeuge nach `~/.local` installieren, siehe [docs/development.md](docs/development.md).

```sh
export PATH="$HOME/.local/bin:$PATH"
(cd components/control-plane && composer install)
(cd components/ui && npm install)
scripts/dev.sh
```

`scripts/dev.sh` (oder `make dev`) startet nexusd (Fake-Backend), API, Worker und die UI im Vordergrund. Beim ersten Lauf werden Datenbank und Demodaten angelegt. Stoppen mit `Ctrl+C`. Auf der Test-VM läuft derselbe Stack als Dienst `opennexus-dev`, siehe [docs/development.md](docs/development.md).

| Dienst | Adresse |
|---|---|
| UI | http://localhost:5173 (Port per `NEXUS_UI_PORT`) |
| Control Plane (API) | http://127.0.0.1:8080 |
| nexusd (fake) | http://127.0.0.1:7701 |

Demo-Zugänge (E-Mail / Passwort, nur Entwicklung):

| Benutzer | Rolle |
|---|---|
| `admin@example.test` / `admin` | Operator |
| `kunde@example.test` / `kunde` | Inhaber |
| `agentur@example.test` / `agentur` | Inhaber |
| `dev@example.test` / `dev` | Entwickler |

## Installation auf einem Server (Debian 13)

Ein Befehl richtet Incus, nexusd, Cloudflare Tunnel und das Panel (in der Zelle `p-panel`, Produktion) ein; **alles startet nach jedem Neustart von selbst**. `<url>` ist die Release-Adresse (z. B. GitHub Releases, siehe [Installation](docs/betrieb/installation.md)).

Empfohlen (herunterladen, prüfen, ausführen):

```sh
curl -fsSLO <url>/install.sh && curl -fsSLO <url>/install.sh.sha256 && sha256sum -c install.sh.sha256 && sudo bash install.sh --domain example.com --email admin@example.com
```

Kurzform, nur Komfort (führt das Skript ungeprüft aus):

```sh
curl -fsSL <url>/install.sh | sudo bash -s -- --domain example.com --email admin@example.com --yes
```

Vorher ansehen: `sudo bash install.sh --domain example.com --email admin@example.com --dry-run`. Der Installer prüft Signatur und SHA-256 jedes Release-Teils; Selbstprüfung nach dem Start: `sudo opennexus-status`. Veröffentlichen und signieren: [release-signieren.md](docs/betrieb/release-signieren.md). Der Ein-Befehl-Installer ist **noch nicht auf einem echten Server gelaufen**; die Einzelschritte (`host-setup.sh`) laufen auf der Test-VM.

## Dokumentation

| Dokument | Inhalt |
|---|---|
| [docs/betrieb/installation.md](docs/betrieb/installation.md) | Ein-Befehl-Installation, Optionen, Autostart, Veröffentlichen |
| [docs/README.md](docs/README.md) | Dokumentationsindex |
| [docs/development.md](docs/development.md) | Entwicklungsumgebung, Tests, Arbeitsablauf |
| [contracts/README.md](contracts/README.md) | Verbindliche Schnittstellen (API, nexusd, Update-Feed, i18n, Sicherheits-Betrieb: [security-ops.md](contracts/security-ops.md)) |
| [docs/vision/gesamtkonzept.md](docs/vision/gesamtkonzept.md) | Vollständiges Gesamtkonzept v2.1 |
| [docs/roadmap/stages.md](docs/roadmap/stages.md) | Stufen 0–5 und Fertig-Kriterien |
| [docs/roadmap/first-30-days.md](docs/roadmap/first-30-days.md) | Erste 30 Tage |
| [CONTRIBUTING.md](CONTRIBUTING.md) | Beiträge |
| [SECURITY.md](SECURITY.md) | Sicherheitsmeldungen |

## Komponenten

| Pfad | Rolle | Stand |
|---|---|---|
| [contracts](contracts/README.md) | Verbindliche Schnittstellen | verbindlich; Änderungen zuerst hier |
| [components/nexusd](components/nexusd/README.md) | Host-Agent (Go) | Backends `fake` (Entwicklung) und `incus` (Test-VM) |
| [components/control-plane](components/control-plane/README.md) | API, Rechte, Soll-Zustand (Symfony) | Lauffähig (SQLite in Entwicklung) |
| [components/ui](components/ui/README.md) | Studio · Workbench · Operator (Vue 3) | Lauffähig, vier Sprachen |
| [components/cli](components/cli/README.md) | CLI `nexus` (Go, nur Standardbibliothek) | Lauffähig gegen den Vertrag, vier Sprachen |
| [components/os-image](components/os-image/README.md) | Unveränderliches OS-Image (mkosi, A/B) | geplant |
| [components/connectors](components/connectors/README.md) | Fachsystem-Connectoren | geplant |
| [components/edge-caddy](docs/platform/edge.md) | Edge-Zelle `p-edge`: Caddy mit Coraza-WAF (Bauen, Signieren, Prüfsummen; kein eigenes README) | im Test-Host eingesetzt |
| [components/default-pages](docs/handbuch/admin/standardseiten.md) | Standardseiten für leere Websites und nicht erreichbare Dienste (kein eigenes README) | lauffähig |
| [scripts/dev.sh](scripts/dev.sh) | Startet den gesamten Entwicklungsstack | lauffähig |

## Reihenfolge (Kurz)

1. **Stufe 0 – Beweis:** Image, Zellen, Routing, Dichte-Messung  
2. **Stufe 1 – Web:** Control Plane, Studio, Websites, Backup  
3. **Stufe 2 – Entwickler:** Git, Compose, CLI, API vollständig  
4. **Stufe 3 – Mail & DNS**  
5. **Stufe 4 – Umzug & Connectoren** (inkl. Plesk-Importer, KI A/B)  
6. **Stufe 5 – Größe** (Cluster, GPU, KI C)

Der lauffähige Kern ist ein Vorgriff auf Stufe 1, ersetzt aber nicht die Stufe-0-Messungen auf echter Hardware.

Details: [docs/roadmap/stages.md](docs/roadmap/stages.md)

## Vorbilder und Abgrenzung

Plesk (Hosting-Breite) · Coolify (Developer-Workflow) · Proxmox VE (Distribution als Produkt) — kombiniert als **eigenes OS-Image**, nicht als Panel auf Fremd-OS.

## Lizenz

Geplant: **AGPL-3.0**. Marke und Name vor Festlegung prüfen — siehe [docs/governance/license-and-editions.md](docs/governance/license-and-editions.md).

## Handbuch

Für Kunden, Betreiber, Entwickler und technische Admins: [Handbuch OpenNexus OS](docs/handbuch/README.md). Es beschreibt den Stand jeder Funktion ehrlich und verweist auf die Verträge. Begriffe erklärt das [Glossar](docs/handbuch/glossar.md).

## Feature-Status

Was läuft heute, was ist getestet, was geplant: [Feature-Status](docs/feature-status.md) (erzeugt aus dem Code, `node scripts/feature-status.mjs`).
