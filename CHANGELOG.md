# Changelog

Alle wesentlichen Änderungen an OpenNexus OS werden hier festgehalten.

Format angelehnt an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/).
Versionierung geplant nach [Semantic Versioning](https://semver.org/lang/de/).

## [Unreleased]

### Hinzugefügt

- Hilfeanfragen („Etwas stimmt nicht“): `POST/GET /projects/{id}/help-requests`, Betrieb `GET /system/help-requests` und `PATCH /system/help-requests/{id}`; technischer Kontext wird serverseitig erfasst und nur dem Betrieb gezeigt; Benachrichtigungen `help.request_created` und `help.request_updated`; Studio-Formular mit Statusliste, Operator-Seite „Anfragen“
- Domains: Eigentumsnachweis per TXT-Eintrag (`verification`, `dnsTarget`), `POST /domains/{id}/verify`, Routing erst nach Nachweis, periodische Prüfung in `nexus:reconcile` (nach 7 Tagen `failed` plus `domain.verification_failed`); Studio-Assistent mit DNS-Anleitung und Kopierknöpfen; neue Umgebungsvariablen `NEXUS_PUBLIC_IPV4`, `NEXUS_PUBLIC_IPV6`, `NEXUS_EDGE_HOSTNAME`
- Verbindliche Verträge in `contracts/`: öffentliche REST-API v1 (OpenAPI), signierte nexusd-Operationen, signierter Update-Feed, Mehrsprachigkeitsregeln
- nexusd (Go, nur Standardbibliothek): signierte, typisierte Operationen mit Replay-Schutz; Fake-Backend lauffähig, Incus- und Caddy-Backends als ungetestete Gerüste
- Control Plane (Symfony 8.1, PHP 8.4, Doctrine, Messenger auf DB-Queue): alle 33 API-Operationen, Rollen und Fähigkeiten, Plan-und-Bestätigen, Jobs, Audit, Reconciler (meldet nur Drift), Update-Prüfung mit Benachrichtigung und Einspielen
- UI (Vue 3 + TypeScript): Studio, Workbench und Operator; Glocke für Benachrichtigungen, Banner bei Sicherheitsupdates; Sprachen de, en, fr, es
- `scripts/dev.sh` startet den gesamten Entwicklungsstack; Toolchain ohne root (Go, PHP 8.4, Composer, Node 20)
- `docs/development.md`: Entwicklungsleitfaden
- CLI `nexus` (Go, nur Standardbibliothek) in `components/cli`: Projekte, Websites, Deploy mit Warten auf den Job, Rollback, Logs (`-f`), Domains, Snapshots, Restore, Jobs, Benachrichtigungen, Betrieb und Updates; nur über die öffentliche API; Planen-dann-Bestätigen mit `--yes`, Tabellen oder `--json`, Sprachen de/en/fr/es, Exit-Codes 0–4
- Verifizierter Ablauf (Integrationstest): Anmeldung, Projekt, Website, Deployment mit Snapshot vor dem Deployment, Rechteprüfung, signierter Update-Feed, Benachrichtigung, Plan, Einspielen 0.1.0 → 0.2.0, Benachrichtigung erledigt

### Entschieden

- [ADR-0006](docs/decisions/adr-0006-frontend-vue-i18n.md): Frontend in Vue 3 + TypeScript (Vite), API-Typen aus OpenAPI generiert; Mehrsprachigkeit über Schlüssel und Parameter, Übersetzung in der UI

### Dokumentiert

- Gesamtkonzept v2.1 als Projektdokumentation angelegt
- Dokumentationsstruktur, Roadmap-Stufen 0–5, erste 30 Tage
- Offene Entscheidungen und ADR-Vorlage
- Komponenten-READMEs

## [0.0.0] — 2026-11-23

### Hinzugefügt

- Projektbasis: Vision und Architekturkonzept (führt „Project Blueprint“ und „OpenNexus Product Concept v1.0“ zusammen)
- Neu gegenüber Quelldokumenten u. a.: Distribution statt Panel; lokale KI (7.11); Cache und Bot-Schutz als Standard (7.12)
