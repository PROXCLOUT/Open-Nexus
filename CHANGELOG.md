# Changelog

Alle wesentlichen Änderungen an OpenNexus OS werden hier festgehalten.

Format angelehnt an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/).
Versionierung geplant nach [Semantic Versioning](https://semver.org/lang/de/).

## [Unreleased]

### Hinzugefügt

- Benachrichtigungszustellung ([contracts/webhooks.md](contracts/webhooks.md)): E-Mail (Symfony Mailer, Text und HTML in der Sprache des Empfängers, de/en/fr/es) und Webhooks (CloudEvents 1.0, `X-Nexus-Signature` HMAC-SHA256, 5 s Zeitlimit, Wiederholung mit Backoff, SSRF-Schutz) per Messenger; persönliche Einstellungen mit Mindest-Schweregrad und Ruhezeiten (`critical` umgeht sie); Webhooks je Projekt und plattformweit, Secret nur bei der Erstellung sichtbar; Push bewusst offen
- Automatische Sicherheitsupdates im Wartungsfenster: `GET/PUT /system/maintenance`, Befehl `nexus:maintenance:run`, Notifications `update.auto_scheduled` und `maintenance.scheduled` (Kunden), Akteur `system` im Audit-Log; Abschnitt „Wartung“ in der Operator-Sicht
- UI: Einstellungsseite „Benachrichtigungen“ im Benutzermenü, Webhook-Verwaltung in Workbench und Operator
- Verbindliche Verträge in `contracts/`: öffentliche REST-API v1 (OpenAPI), signierte nexusd-Operationen, signierter Update-Feed, Mehrsprachigkeitsregeln
- nexusd (Go, nur Standardbibliothek): signierte, typisierte Operationen mit Replay-Schutz; Fake-Backend lauffähig, Incus- und Caddy-Backends als ungetestete Gerüste
- Control Plane (Symfony 8.1, PHP 8.4, Doctrine, Messenger auf DB-Queue): alle 33 API-Operationen, Rollen und Fähigkeiten, Plan-und-Bestätigen, Jobs, Audit, Reconciler (meldet nur Drift), Update-Prüfung mit Benachrichtigung und Einspielen
- UI (Vue 3 + TypeScript): Studio, Workbench und Operator; Glocke für Benachrichtigungen, Banner bei Sicherheitsupdates; Sprachen de, en, fr, es
- `scripts/dev.sh` startet den gesamten Entwicklungsstack; Toolchain ohne root (Go, PHP 8.4, Composer, Node 20)
- `docs/development.md`: Entwicklungsleitfaden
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
