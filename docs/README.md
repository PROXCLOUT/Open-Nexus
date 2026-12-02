# Dokumentation OpenNexus OS

Einstieg und Landkarte aller Projektdokumente.

## Schnellstart Lesen

1. [Vision / Gesamtkonzept](vision/gesamtkonzept.md) — verbindliche Quelle für das „Was“ und „Warum“
2. [Architektur-Übersicht](architecture/overview.md) — Schichten und Bausteine
3. [Roadmap-Stufen](roadmap/stages.md) — Reihenfolge und Fertig-Kriterien
4. [Offene Entscheidungen](decisions/open-decisions.md) — was vor dem Bauen geklärt werden muss

## Entwicklung und Verträge

| Dokument | Inhalt |
|---|---|
| [development.md](development.md) | Lokaler Start, Toolchain, `make`-Ziele, Dev-VM, Tests, Arbeitsablauf |
| [status.md](status.md) | Übergabe-Stand: was auf dem Test-Server grün ist, was offen ist, Zahlen |
| [betrieb/installation.md](betrieb/installation.md) | Ein-Befehl-Installation auf einem Server (Debian 13) |
| [betrieb/entwicklungs-host.md](betrieb/entwicklungs-host.md) | Test-VM als Entwicklungs-Host einrichten |
| [betrieb/opennexus-befehl.md](betrieb/opennexus-befehl.md) | Der Betriebsbefehl `opennexus` (status, logs, update, diag, …) |
| [../contracts/README.md](../contracts/README.md) | Verbindliche Schnittstellen (OpenAPI, nexusd, Update-Feed, i18n) |
| [decisions/adr-0006-frontend-vue-i18n.md](decisions/adr-0006-frontend-vue-i18n.md) | ADR-0006: Vue 3 + TypeScript, Mehrsprachigkeit per Schlüssel |

## Konfidenz-Tags

In Konzept und ADRs:

| Tag | Bedeutung |
|---|---|
| `[Sicher]` | belegt |
| `[Wahrscheinlich]` | starke Schlussfolgerung |
| `[Geraten]` | Lücke gefüllt, vor Umsetzung prüfen |

## Inhaltsverzeichnis

### Vision und Produkt

| Dokument | Inhalt |
|---|---|
| [vision/gesamtkonzept.md](vision/gesamtkonzept.md) | Konzept v2.2 mit Verweisen; Vollfassung: [gesamtkonzept-volltext.md](vision/gesamtkonzept-volltext.md) |
| [vision/gesamtkonzept-volltext.md](vision/gesamtkonzept-volltext.md) | Ungekürzte Originalfassung (Kap. 0–22) |
| [vision/principles.md](vision/principles.md) | Leitprinzipien |
| [vision/audiences.md](vision/audiences.md) | Zielgruppen und Oberflächen |
| [product/studio.md](product/studio.md) | Kundensicht |
| [product/workbench.md](product/workbench.md) | Entwicklersicht |
| [product/operator.md](product/operator.md) | Betreibersicht |
| [product/connectors.md](product/connectors.md) | Kunden-Hub und Connectoren |

### Architektur

| Dokument | Inhalt |
|---|---|
| [architecture/overview.md](architecture/overview.md) | Schichtenmodell |
| [architecture/os-image.md](architecture/os-image.md) | Unveränderliches Basis-Image |
| [architecture/cells.md](architecture/cells.md) | Projektzellen und Isolation |
| [architecture/control-plane.md](architecture/control-plane.md) | Control Plane und Ressourcenmodell |
| [architecture/agent-nexusd.md](architecture/agent-nexusd.md) | Host-Agent |

### Plattformdienste

| Dokument | Inhalt |
|---|---|
| [platform/README.md](platform/README.md) | Index der Plattformzellen |
| [platform/edge.md](platform/edge.md) | Caddy, WAF |
| [platform/dns.md](platform/dns.md) | PowerDNS und Adapter |
| [platform/mail.md](platform/mail.md) | Stalwart / Mail-Zelle |
| [platform/databases.md](platform/databases.md) | MariaDB, PostgreSQL, Valkey |
| [platform/storage.md](platform/storage.md) | Dateien und Objektspeicher |
| [platform/backups.md](platform/backups.md) | Snapshots, Restore-Tests |
| [platform/secrets.md](platform/secrets.md) | Secrets und TPM/OpenBao |
| [platform/identity.md](platform/identity.md) | OIDC, Passkeys |
| [platform/observability.md](platform/observability.md) | Metriken und Logs |
| [platform/build.md](platform/build.md) | Build-Zellen |
| [platform/ai.md](platform/ai.md) | Lokale KI (Ebenen A–C) |
| [platform/cache-bot-protection.md](platform/cache-bot-protection.md) | Cache und Bot-Schutz ab Werk |

### API, Sicherheit, Migration

| Dokument | Inhalt |
|---|---|
| [api/README.md](api/README.md) | REST, CLI, Webhooks; MCP ist für Stufe 4 vorgesehen |
| [security/README.md](security/README.md) | Sicherheitsmodell |
| [migration/README.md](migration/README.md) | Importer (Plesk zuerst) |

### Planung und Governance

| Dokument | Inhalt |
|---|---|
| [roadmap/stages.md](roadmap/stages.md) | Stufen 0–5 |
| [roadmap/first-30-days.md](roadmap/first-30-days.md) | Erste 30 Tage |
| [versions/1.2.md](versions/1.2.md) | Version 1.2: nächste 10 Prioritäten (R1–R4) |
| [versions/README.md](versions/README.md) | Index der Versionsdokumente |
| [decisions/README.md](decisions/README.md) | ADR-Index |
| [decisions/open-decisions.md](decisions/open-decisions.md) | Offene Fragen |
| [decisions/adr-0001-distribution-not-panel.md](decisions/adr-0001-distribution-not-panel.md) | Distribution statt Panel |
| [risks.md](risks.md) | Risiken und Gegenmittel |
| [governance/README.md](governance/README.md) | Träger, Beiträge |
| [governance/license-and-editions.md](governance/license-and-editions.md) | Lizenz und Finanzierung |

## Komponenten-READMEs

Siehe [`../components/`](../components/) — je ein README für OS-Image, nexusd, Control Plane, UI, CLI und Connectoren. Für `edge-caddy` und `default-pages` gibt es kein eigenes README; die Beschreibung steht in [Plattform: Edge](platform/edge.md) und im [Handbuch: Standardseiten](handbuch/admin/standardseiten.md).

## Handbuch (Kunden, Betreiber, Entwickler)

Benutzer- und Betriebsdokumentation in einfacher Sprache, mit Stand-Kennzeichnung pro Funktion: [Handbuch](handbuch/README.md). Einstieg für Kunden: [Erste Schritte](handbuch/kunden/erste-schritte.md), für Betreiber: [Installation und Ersteinrichtung](handbuch/admin/installation-und-ersteinrichtung.md), Begriffe: [Glossar](handbuch/glossar.md).

## Feature-Status

Was ist umgesetzt, getestet, geplant? Ehrliche, aus dem Code erzeugte Übersicht: [Feature-Status](feature-status.md) (aktualisieren mit `node scripts/feature-status.mjs`).
