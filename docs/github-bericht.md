# OpenNexus OS – Projektbericht

Kurz: OpenNexus OS ist eine Open-Source-Hosting-Distribution als eigenes Server-Image, die Websites, Apps, E-Mail, Datenbanken und VMs betreibt. Zielgruppe: Hosting-Anbieter, Agenturen und Selbsthoster, die Kunden und Projekte auf einem Server verwalten.

> Stand: 2026-12-02. Version 1.2 ist in Arbeit und **noch nicht produktionsreif**.

## Vision

- Plesk (Hosting-Breite), Coolify (Git- und Container-Workflow) und n8n-artige Automatisierung mit KI in einer Distribution, ohne Panel auf Fremd-OS.
- Jedes Projekt läuft in einer eigenen Zelle (Incus-Container bzw. VM) mit eigenem Netz und Limits.
- Sicherheit in drei Schichten: isolierte Zellen, eine Edge mit WAF und Bot-Schutz, Betreiber- und Kundenrechte mit Audit-Protokoll.
- Deutsch zuerst; Englisch, Französisch und Spanisch sind mitgeliefert (FR/ES vorerst englische Platzhalter).
- Contract-first: Schnittstellen stehen zuerst in `contracts/` (OpenAPI), dann folgt der Code.

Vollständig: [docs/vision/gesamtkonzept.md](vision/gesamtkonzept.md).

## Stack

| Bereich | Technik | Pfad |
|---|---|---|
| Host-Agent | Go (`nexusd`, einziger privilegierter Prozess) | `components/nexusd` |
| Control Plane | Symfony 8.1 / PHP 8.4, PostgreSQL (Produktion), SQLite (Entwicklung), Messenger-Worker | `components/control-plane` |
| Oberfläche | Vue 3, TypeScript, Vite | `components/ui` |
| CLI | Go, nur Standardbibliothek (`nexus`) | `components/cli` |
| Virtualisierung | Incus (Zellen) | über `nexusd` |
| Edge | Caddy, Coraza-WAF (OWASP CRS) | Plattformzelle `p-edge` |
| Zugang von außen | Cloudflare Tunnel | `nexusd` / `cloudflared` |
| DNS | Cloudflare als Anbieter ([ADR-0025](decisions/adr-0025-dns-management-cloudflare.md)); PowerDNS als Plattformzelle `p-dns` geplant |
| Mail | Postfix, Dovecot, Rspamd | Mail-Zelle (in Arbeit) |
| Sicherungen | restic | SFTP/S3/REST-Ziele; Sicherung und Datei-Wiederherstellung auf echtem Host geprüft |
| Lokale KI | Ollama | Plattformzelle `p-ai` (ab Werk aus) |

Die Bausteine stehen in den ADRs: [docs/decisions/README.md](decisions/README.md).

## Funktionen

Der Stand je Bereich steht in [docs/feature-status.md](feature-status.md).

- **Kunden & Abos:** Kunden, Abonnements, Servicepläne.
- **Projekte:** Projekte, Umgebungen (Produktion, Staging, Vorschau), Services.
- **Store:** Stack-Vorlagen (Contao auf dem Host geprüft; KIWI-Vorlage wartet auf das KIWI-Team).
- **Domains & Zertifikate:** Domains, DNS-Zonen, Let's Encrypt und eigene Zertifikate, temporäre Server-Domains.
- **Mail:** Domains, Postfächer, Spam- und Virenprüfung, Webmail.
- **Datenbanken:** MariaDB, PostgreSQL, phpMyAdmin und Adminer.
- **Dateien & Zugang:** Dateimanager, Web-Terminal, SSH/SFTP über ein Gateway.
- **Sicherungen:** Schnappschüsse, Sicherungsziele (restic), Wiederherstellung.
- **Sicherheit:** WAF, Fail2Ban/CrowdSec, ClamAV, Quarantäne, Freigaben mit Passkey, CVE-Hinweise.
- **Monitoring:** Metriken, Alarmierung, Lagezentrale (`/world`).
- **KI:** lokal (Ollama) oder extern (Claude, OpenAI), pro Kunde zugewiesen.
- **Automatisierungen:** eingebaute Abläufe mit Freigaben.
- **Integrationen:** Webhooks, Dienstkonten, konfigurierbare Connectoren.
- **Abrechnung:** Stripe als Connector (gegen simuliertes Stripe getestet, noch kein Testmodus-Lauf).
- **Betreiberrollen:** Administrator, Support, Techniker, Nur lesen, eigene Rollen; Kundeninhalte nur mit Freigabe ([ADR-0021](decisions/adr-0021-operator-roles-content-access.md)).

## Stand

**Zahlen** (aus `docs/feature-status.md`, Stand 2026-12-02):

| Kennzahl | Wert |
|---|---|
| API-Operationen im Vertrag | 705 |
| davon umgesetzt (nicht 501) | 701 |
| davon durch PHPUnit getestet | 692 |
| im Vertrag, aber noch 501 | 4 (Selbstregistrierung) |
| nexusd-Operationen Vertrag / Code | 146 / 143 |
| UI-Seiten / mit echten Daten | 47 / 41 |

**Tests** (letzte dokumentierte Vollläufe, 2026-11-29): PHPUnit 1069 Tests grün, Vitest 655 grün, nexusd `make -C components/nexusd test` grün; CLI 58 Go-Tests grün (Lauf 2026-11-24).

**Echter Host** (Debian 13 in einer Test-VM, Stand 2026-11-29): Auf dem Host geprüft sind unter anderem Host-Setup, Edge-Zelle mit Caddy, Cloudflare Tunnel, Server-Domain mit temporären Adressen, Projektzellen, Website-Deploys (statisch, PHP), MariaDB/PostgreSQL, Contao-Vorlage, Dateimanager, Web-Terminal, Cron, Schnappschüsse, phpMyAdmin/Adminer, SSH/SFTP über das Gateway, Mail-Zelle mit Smarthost-Versand, Webmail (Roundcube) mit Kalender/Kontakten (Radicale), restic-Sicherung mit Datei-Wiederherstellung, ClamAV-Scan mit Quarantäne, Alarme, lokale KI-Laufzeit (Ollama in `p-ai`) und Autostart nach Neustart. Protokolle: `docs/qualitaet/host-e2e-*.md`.

**Nur gegen Fake-Backend oder Incus-Mock getestet:** PowerDNS, Zertifikate per ACME, Mail-Empfang von außen (braucht öffentliche IP), Wiederherstellung einer ganzen Umgebung, WAF, Einbruchsabwehr, WordPress-Toolkit, Store-Stack-Vorlagen und Erweiterungsbibliothek, Cloudflare-DNS-Verwaltung, Abrechnung. Der OS-Image mit A/B-Updates ist konfiguriert, aber **nie gebaut oder gebootet**.

**Noch offen für Version 1.2** (Abnahme in [docs/versions/1.2.md](versions/1.2.md)): bootfähiges Image mit A/B-Rollback, echte Incus-Zellen, externes Backup mit verifiziertem Restore, Monitoring, DNS + Zertifikate + Mail Ende-zu-Ende, aktiver Security-Stack, Entwickler-Workflow mit CLI.

**Version 1.2 ist in Arbeit und noch nicht produktionsreif.** Es gibt keine Messung unter Last.

## Installation

Ein Befehl auf einem frischen Debian-13-Server, Details in [docs/betrieb/installation.md](betrieb/installation.md):

```sh
curl -fsSLO <url>/install.sh && curl -fsSLO <url>/install.sh.sha256 && sha256sum -c install.sh.sha256 && sudo bash install.sh --domain example.com --email admin@example.com
```

`<url>` ist die Release-Adresse. Vorher ansehen: `--dry-run`. **Ein echter Lauf auf einem frischen Server steht noch aus.**

## Mitmachen und Lizenz

- Beiträge: [CONTRIBUTING.md](../CONTRIBUTING.md). Sicherheitsmeldungen: [SECURITY.md](../SECURITY.md). Verhaltenskodex: [CODE_OF_CONDUCT.md](../CODE_OF_CONDUCT.md).
- Verträge zuerst: [contracts/README.md](../contracts/README.md).
- Lizenz: geplant AGPL-3.0-or-later. Der Lizenztext ([LICENSE.md](../LICENSE.md)) folgt, sobald Marken- und Domainprüfung abgeschlossen sind.

---

## English summary

OpenNexus OS is an open-source hosting distribution shipped as its own server image. It runs websites, apps, mail, databases and VMs for hosting providers, agencies and self-hosters, with one isolated Incus cell per project. The stack is Go (nexusd), Symfony with PHP 8.4 and PostgreSQL, Vue 3 and a Go CLI. Contracts come first. Version 1.2 is in progress and not yet production-ready. Parts run on a real Debian 13 test host; mail sending, webmail, backups, malware scanning and the local AI runtime run on the real host; DNS, ACME certificates, WAF and the OS image are still tested only against a fake backend or mock, and the OS image has never been built or booted. Installation uses `scripts/install.sh` (not yet run on a fresh server). License: AGPL-3.0-or-later is planned.
