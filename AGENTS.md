# Hinweise für Agenten und Mitwirkende

Dieses Repository ist die **Dokumentations- und Konzeptbasis** von OpenNexus OS (Stand: Konzept v2.2) und enthält einen **lauffähigen Kern** (Entwicklungsstand). Code folgt der Roadmap.

## Verbindliche Quellen

1. [docs/vision/gesamtkonzept.md](docs/vision/gesamtkonzept.md) — Navigationskarte zum Konzept
2. [docs/vision/festung-build-store.md](docs/vision/festung-build-store.md) — Begleitdokument 1, verbindlich (Sicherheit in drei Schichten, schlanker Build, Erweiterungs-Store)
   [docs/vision/schwachstellen-matrix.md](docs/vision/schwachstellen-matrix.md) — Begleitdokument 2; Anforderungen **N1–N14 verbindlich**
3. Thematische Docs unter `docs/` — verbindliche Ausarbeitung
4. ADRs unter `docs/decisions/` — verbindliche Architekturentscheidungen
5. [contracts/](contracts/README.md) — verbindliche Schnittstellen zwischen den Komponenten
6. [docs/decisions/open-decisions.md](docs/decisions/open-decisions.md) — nicht stillschweigend entscheiden

## Harte Regeln aus dem Konzept

- Distribution, kein Panel-auf-Debian
- Zelle pro Projekt; keine geteilte Docker-Engine
- UI nur über öffentliche API
- nexusd: typisierte Ops, kein SSH als Orchestrierung
- Backup zählt erst nach Restore-Test
- KI lokal, getrennt, Freigabe Pflicht; Assistent = Plan-und-Bestätigen
- Cache/WAF/Bot-Schutz ab Werk an

## Code

- **Verträge sind bindend:** Schnittstellen zuerst in `contracts/` ändern, dann generieren (`npm run gen:api` in `components/ui`) und implementieren. Abweichungen im Code sind Fehler.
- **Sprachen:** Server und Code senden Schlüssel + Parameter (`{name}`), nie fertige Sätze. Quelle ist `de`; `en` ist vollständig und Rückfall für alle anderen Sprachen. Regeln: [contracts/i18n.md](contracts/i18n.md).
- **Tests:** nexusd in `components/nexusd/internal/**/*_test.go` (`make -C components/nexusd test`); Control Plane in `components/control-plane/tests/` (`bin/phpunit`); UI in `components/ui/src/tests/` (`npm test`).
- **Lokaler Start:** `scripts/dev.sh` (Details: [docs/development.md](docs/development.md)).
- **Produktion:** `scripts/host-setup.sh`, dann `scripts/install-panel.sh` (Control Plane in der Zelle `p-panel`, [ADR-0022](docs/decisions/adr-0022-control-plane-production.md)); Updates mit `scripts/update-panel.sh`; Release mit `scripts/build-panel-release.sh`. Nie `dev.sh` produktiv betreiben.
- Keine Shell-Ausführung in PHP oder nexusd; PHP nie als root.

## Sprache

Projektdokumentation und Kundensicht-Texte: **Deutsch** zuerst; Englisch parallel ab Produktstart geplant.
