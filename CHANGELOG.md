# Changelog

Alle wesentlichen Änderungen an OpenNexus OS werden hier festgehalten.

Format angelehnt an [Keep a Changelog](https://keepachangelog.com/de/1.1.0/).
Versionierung geplant nach [Semantic Versioning](https://semver.org/lang/de/).

## [Unreleased]

### Hinzugefügt

- Hosting-Stack und Erweiterungsbibliothek ([ADR-0014](docs/decisions/adr-0014-hosting-stack-dev-host.md), [ADR-0015](docs/decisions/adr-0015-extension-library.md)), additiv, +92 Operationen: Tag `DNS` (21: Anbieter powerdns-local/cloudflare/hetzner/manual mit write-only Tokens, Zonen mit DNSSEC und Sync-Status je Node, Einträge mit geschützten Einträgen und Plan-und-Bestätigen, Vorlage, Import/Export, Prüfung), `Certificates` (7: Let's Encrypt HTTP-01/DNS-01/Staging, eigene Zertifikate, Erneuern), `Mail` (34: Mail-Server lokal/Remote-Node/extern, Domains mit DKIM/SPF/DMARC, Postfächer, App-Passwörter, Aliase, Abwesenheit, Spam, Zustellbarkeits-Ampel, Einrichtungsdaten, Replikation), `Runtimes` (15: `GET /runtimes`, PHP-/Node.js-Einstellungen am Service, SSH-Benutzer/-Gateway je Umgebung, Dateimanager mit Schnappschuss vor dem Speichern, Web-Terminal mit WebSocket-Protokoll), `StoreSources` (12: `/projects/{id}/packages`, Paket-Nachschlagen, `/system/store/sources`), `System` (3: `/system/ingress` Cloudflare Tunnel oder direkt); `StoreItem.source` (compose|npm|apt|sysext|template, gepinnt); Einstellungsabschnitte `certificates`, `files`, `terminal`, `ssh`, erweitert `dns`, `mail`, `store`, `hostingDefaults`; nexusd: Plattform-Zellen, `edge.*`, `dns.*`, `mail.*`, `ingress.*`, `runtime.install`, `package.*`, `files.*`, `terminal.open`, `ssh.*`, `node.ports.set`, feste Argumentvektoren; Ereignisse, Fehlerzustände, i18n-Familien, Audit-Aktionen
- Integrationen und Dienstkonten ([ADR-0013](docs/decisions/adr-0013-integrations.md), [contracts/integrations.md](contracts/integrations.md)), additiv, +50 Operationen im Tag `Integrations`: admin-definierte, codefreie Connectoren (`/system/integrations`: Verbindung mit write-only Geheimnissen, eingehende Routen `POST /hooks/i/{integrationKey}/{routeKey}` mit Verifikation, Deduplizierung und Zustellprotokoll, ausgehende Aktionen mit Trockenlauf, Ereignis-Abonnements, Datenkarten `GET /cards`, Portal-Anmeldung per signierter Assertion mit JWKS, Vorlagen für Plane und Client-Portal), `externalRefs` an Kunde, Abonnement, Projekt, Service und Domain mit `/external-refs/*`, Dienstkonten mit Tokens (`/system/service-accounts`); Automatisierungen: Auslöser `integration_route`, Schritte `integration_action` und `lookup_ref`; neue Fähigkeiten `integration.read|manage`, `serviceaccount.read|manage`; neue Ereignisse `integration.*`, `service_account.*`; Audit-Aktionen, Fehlerzustände und i18n-Schlüssel
- „Als Kunde ansehen“ ([contracts/support-access.md](contracts/support-access.md)), +4 Operationen (Tag `Security`): `POST/GET /impersonations`, `GET /impersonations/current`, `DELETE /impersonations/{id}`; Modi `view`/`act`, Bestätigung des Kunden optional (über den Support-Freigaben-Ablauf), `Me.impersonation`, `SupportAccessGrant.kind`, Einstellungen `security.impersonation`; Fähigkeiten `support.impersonate`, `support.impersonate.act`; Ereignisse `support.impersonation_*`; Fehlercodes `impersonation.*`
- Kapazitätszuteilung ([contracts/capacity.md](contracts/capacity.md)), +2 Operationen (Tag `Servers`): `GET /system/nodes/{id}/capacity` und `POST /capacity/preview` (Was-wäre-wenn, Kunden anonymisiert, Betreiber-Aufschlüsselung); Einstellungsabschnitt `capacity` (Überbuchung, Warnschwelle, Systemreserve); Fehlercode `capacity.exceeded` (Ausnahme über `/system/policy-exceptions`, `capacity.allocatable`), Planschritt `plan.capacity_warning`, Ereignisse `capacity.warning|critical`
- Metriken für Verlaufsdiagramme ([contracts/metrics.md](contracts/metrics.md)), +2 Operationen im Tag `Metrics`: `GET /metrics/series` (serverseitig verkleinert, mit Grenzlinie `limit`) und `GET /metrics/summary`; nexusd-Operation `metrics.sample`; Ereignis `metrics.threshold_exceeded`
- Verträge erweitert (additiv, +41 Operationen): globale Einstellungen mit Schema für generische Formulare (`/system/settings*`, `/branding`), Software-Update-Center (`/system/software`, `/software/updates*`, Update-Richtlinien), Sammelaktionen (`/bulk/*`, Eltern-/Kind-Jobs), Abrechnung als Connector mit Stripe zuerst ([ADR-0012](docs/decisions/adr-0012-billing-stripe-connector.md), [contracts/billing.md](contracts/billing.md)) inklusive Selbstregistrierung; neue Ereignisse `software.*`, `billing.*`, `bulk.*`, `settings.changed`
- Hilfeanfragen („Etwas stimmt nicht“): `POST/GET /projects/{id}/help-requests`, Betrieb `GET /system/help-requests` und `PATCH /system/help-requests/{id}`; technischer Kontext wird serverseitig erfasst und nur dem Betrieb gezeigt; Benachrichtigungen `help.request_created` und `help.request_updated`; Studio-Formular mit Statusliste, Operator-Seite „Anfragen“
- Domains: Eigentumsnachweis per TXT-Eintrag (`verification`, `dnsTarget`), `POST /domains/{id}/verify`, Routing erst nach Nachweis, periodische Prüfung in `nexus:reconcile` (nach 7 Tagen `failed` plus `domain.verification_failed`); Studio-Assistent mit DNS-Anleitung und Kopierknöpfen; neue Umgebungsvariablen `NEXUS_PUBLIC_IPV4`, `NEXUS_PUBLIC_IPV6`, `NEXUS_EDGE_HOSTNAME`
- Benachrichtigungszustellung ([contracts/webhooks.md](contracts/webhooks.md)): E-Mail (Symfony Mailer, Text und HTML in der Sprache des Empfängers, de/en/fr/es) und Webhooks (CloudEvents 1.0, `X-Nexus-Signature` HMAC-SHA256, 5 s Zeitlimit, Wiederholung mit Backoff, SSRF-Schutz) per Messenger; persönliche Einstellungen mit Mindest-Schweregrad und Ruhezeiten (`critical` umgeht sie); Webhooks je Projekt und plattformweit, Secret nur bei der Erstellung sichtbar; Push bewusst offen
- Automatische Sicherheitsupdates im Wartungsfenster: `GET/PUT /system/maintenance`, Befehl `nexus:maintenance:run`, Notifications `update.auto_scheduled` und `maintenance.scheduled` (Kunden), Akteur `system` im Audit-Log; Abschnitt „Wartung“ in der Operator-Sicht
- UI: Einstellungsseite „Benachrichtigungen“ im Benutzermenü, Webhook-Verwaltung in Workbench und Operator
- Verbindliche Verträge in `contracts/`: öffentliche REST-API v1 (OpenAPI), signierte nexusd-Operationen, signierter Update-Feed, Mehrsprachigkeitsregeln
- nexusd (Go, nur Standardbibliothek): signierte, typisierte Operationen mit Replay-Schutz; Fake-Backend lauffähig, Incus- und Caddy-Backends als ungetestete Gerüste
- Control Plane (Symfony 8.1, PHP 8.4, Doctrine, Messenger auf DB-Queue): alle 33 API-Operationen, Rollen und Fähigkeiten, Plan-und-Bestätigen, Jobs, Audit, Reconciler (meldet nur Drift), Update-Prüfung mit Benachrichtigung und Einspielen
- UI (Vue 3 + TypeScript): Studio, Workbench und Operator; Glocke für Benachrichtigungen, Banner bei Sicherheitsupdates; Sprachen de, en, fr, es
- `scripts/dev.sh` startet den gesamten Entwicklungsstack; Toolchain ohne root (Go, PHP 8.4, Composer, Node 20)
- `docs/development.md`: Entwicklungsleitfaden
- CLI `nexus` (Go, nur Standardbibliothek) in `components/cli`: Projekte, Websites, Deploy mit Warten auf den Job, Rollback, Logs (`-f`), Domains, Snapshots, Restore, Jobs, Benachrichtigungen, Betrieb und Updates; nur über die öffentliche API; Planen-dann-Bestätigen mit `--yes`, Tabellen oder `--json`, Sprachen de/en/fr/es, Exit-Codes 0–4
- Verifizierter Ablauf (Integrationstest): Anmeldung, Projekt, Website, Deployment mit Snapshot vor dem Deployment, Rechteprüfung, signierter Update-Feed, Benachrichtigung, Plan, Einspielen 0.1.0 → 0.2.0, Benachrichtigung erledigt

### Entschieden

- [ADR-0014](docs/decisions/adr-0014-hosting-stack-dev-host.md): Mail = Postfix + Dovecot + Rspamd in Mail-Zelle (offene Entscheidung 4 geklärt, Stalwart bleibt Alternative); Entwicklungs-Host (Debian 13 mit Incus, nftables, cloudflared, nexusd) mit Plattformzellen statt Hosting-Software auf dem Host; Cloudflare Tunnel oder direkt, Let's Encrypt per Caddy-ACME (DNS-01/HTTP-01, Staging); Synchronisation: Control Plane als Quelle, PowerDNS Primär/Sekundär mit TSIG, ein Mail-Node je Domain mit optionaler dsync-Replikation, ACME je Node mit gemeinsamem Konto-Schlüssel
- [ADR-0015](docs/decisions/adr-0015-extension-library.md): Erweiterungsbibliothek (Compose, npm, apt, sysext) installiert nur in Zellen, außer offizielle signierte sysext-Rollenerweiterungen; geprüfte Lieferkette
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
