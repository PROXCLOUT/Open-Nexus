# Beiträge zu OpenNexus OS

Danke für dein Interesse. Dieses Dokument beschreibt, wie Beiträge willkommen sind, solange das Projekt noch in der Konzept- und Beweisphase steckt.

## Aktueller Stand

Es gibt einen **lauffähigen Kern**: nexusd (Backends `fake` und `incus`), Control Plane (API, Rechte, Jobs, Audit, Update-Benachrichtigung, Mail, DNS, Backups) und UI (Studio, Workbench, Operator). Entwicklung: `make dev` bzw. `scripts/dev.sh`; auf der Test-VM läuft der Stack als Dienst `opennexus-dev`. Einrichtung und Tests: [docs/development.md](docs/development.md). Was auf dem Test-Server bereits grün ist und was offen bleibt: [docs/status.md](docs/status.md).

**Noch nicht umgesetzt bzw. offen:**

- Produktionsinstallation: Control Plane in `p-panel` mit PostgreSQL und Ein-Befehl-Installer auf einem echten Server (noch nie gelaufen); Stufe-0-Messungen
- OS-Image (mkosi, A/B-Updates)
- Push-Benachrichtigungen; Selbstregistrierung (4 Operationen antworten 501)
- Hilfe-Anfrage-Endpunkt, Restore-Vorschau unter temporärer Adresse

Hilfreiche Beiträge jetzt:

- Feedback zu Annahmen und offenen Entscheidungen ([docs/decisions/open-decisions.md](docs/decisions/open-decisions.md))
- Korrekturen und Klarstellungen in der Dokumentation
- Messungen und Gegenbeispiele zu Risiken (Zelldichte, ZFS, Mail, KI)
- Vorschläge für Architecture Decision Records (ADRs)
- Tests für die bestehenden Komponenten und Rückmeldungen zum lokalen Start

## Grundsätze für Code (wenn er kommt)

1. **API first** — die UI nutzt ausschließlich die öffentliche API.
2. **Kein SSH-Orchestrierung auf dem Host** — nur typisierte Operationen über `nexusd`.
3. **Kein Root in PHP** — Geschäftslogik in der Control Plane; privilegierte Arbeit nur im Agenten.
4. **Soll-Zustand und Abgleich** statt ad-hoc Shell.
5. **Adapter hinter jeder Plattformzelle** — Bausteine austauschbar halten.
6. **Tests vor „fertig“** — besonders Restore-Tests und Isolationsannahmen.

## Pull Requests

1. Issue oder ADR zuerst bei Architekturfragen.
2. Kleine, nachvollziehbare Änderungen.
3. Dokumentation mitziehen, wenn Verhalten oder Schnittstellen sich ändern.
4. Keine Secrets, keine produktionsnahen Kundendaten in Issues/PRs.

## Entwickler-Herkunftsnachweis

Geplant: **DCO** (Developer Certificate of Origin) statt Contributor License Agreement. Details folgen unter [docs/governance/](docs/governance/README.md).

## Verhaltenskodex

Siehe [CODE_OF_CONDUCT.md](CODE_OF_CONDUCT.md).

## Sicherheit

Schwachstellen nicht öffentlich posten — siehe [SECURITY.md](SECURITY.md).
