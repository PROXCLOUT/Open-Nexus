# Architecture Decision Records (ADRs)

Kurz und verbindlich: Kontext → Entscheidung → Konsequenzen. Status: vorgeschlagen · angenommen · abgelehnt · ersetzt · überholt (die Funktion ist entfernt, das Dokument bleibt als Geschichte).

## Index

| ADR | Titel | Status |
|---|---|---|
| [0001](adr-0001-distribution-not-panel.md) | Distribution statt Panel | angenommen (Konzept v2.1) |
| [0002](adr-0002-cell-per-project.md) | Zelle pro Projekt, eigene Engine | angenommen |
| [0003](adr-0003-agent-not-ssh.md) | Typisierter Agent statt SSH-Orchestrierung | angenommen |
| [0004](adr-0004-tech-stack.md) | Symfony + Go nexusd + Vue 3 + PostgreSQL | angenommen (Frontend: siehe 0006) |
| [0005](adr-0005-template.md) | ADR-Vorlage | Meta |
| [0006](adr-0006-frontend-vue-i18n.md) | Frontend Vue 3, Mehrsprachigkeit per Schlüssel | angenommen |
| [0007](adr-0007-panel-structure.md) | Panel-Struktur: Kunden → Abonnements → Domains + Services | angenommen |
| [0008](adr-0008-automation-engine.md) | Eingebaute Automatisierungen, n8n/Activepieces im Katalog | angenommen |
| [0009](adr-0009-ai-adapter.md) | KI-Anbieter (Claude, OpenAI, Ollama lokal/extern), Modellzuweisung an Kunden | angenommen |
| [0010](adr-0010-project-layer-fortress.md) | Projekt-Ebene (Zelle pro Projekt) unter dem Abonnement; Festung vor KI/Automatisierung; Fable-Prüfer | angenommen |
| [0011](adr-0011-environments-security-contracts.md) | Umgebung = Zelle, Store-Form, Support-Zugriff, Reauth und zweite Signatur | angenommen |
| [0012](adr-0012-billing-stripe-connector.md) | Abrechnung als Connector (Stripe zuerst), generischer Billing-Vertrag; Zahlungsstatus nur aus Webhook/Abgleich | angenommen |
| [0013](adr-0013-integrations.md) | Integrationen: Admin-definierte, codefreie Connectoren (Routen, Aktionen, Karten, Dienstkonten); Kunden-Integrationen später per Planmerkmal | angenommen |
| [0014](adr-0014-hosting-stack-dev-host.md) | Hosting-Stack: Mail = Postfix + Dovecot + Rspamd in Mail-Zelle, Entwicklungs-Host mit Plattformzellen, Cloudflare Tunnel/Let's Encrypt, Synchronisation mehrerer Server | angenommen |
| [0015](adr-0015-extension-library.md) | Erweiterungsbibliothek: Compose, npm, apt, sysext; nur in Zellen, geprüfte Lieferkette | angenommen |
| [0016](adr-0016-security-ops-stack.md) | Sicherheits- und Betriebs-Stack: Coraza-WAF (CRS 4), CrowdSec/Fail2Ban hinter einem Adapter, ClamAV+YARA, WP-CLI, restic-Ziele (S3 u. a.), Überwachung, CVE-Feeds, Lagezentrum | angenommen |
| [0017](adr-0017-pruefpunkt-1-entscheidungen.md) | Prüfpunkt 1: eigene Genehmiger-Passkeys je Node, Auto-Snapshot vor Datenvernichtung, Firewall unabhängig von nexusd | angenommen |
| [0018](adr-0018-store-editor-install-scripts.md) | Bearbeitbarer Store mit Installationsskripten (inkl. Nachtrag Updates) | angenommen |
| [0019](adr-0019-server-domains-temporary-addresses.md) | Server-Domains und temporäre Adressen: einstufig `<name>.<Server-Domain>`, Platzhalter-Eintrag und -Zertifikat, Zufallsnamen, Ablauf | angenommen |
| [0020](adr-0020-webmail-calendar.md) | Webmail (Roundcube, nur in `p-mail`, Anmeldung per Einmal-Token ohne Passwort), Kalender und Kontakte (Radicale), Spam- und Virenprüfung (Rspamd + ClamAV) | angenommen |
| [0021](adr-0021-operator-roles-content-access.md) | Betreiberrollen (Administrator, Support, Techniker, Nur lesen, eigene) und `content.access`: Kundeninhalte ohne Support-Freigabe, jeder Zugriff protokolliert und für den Kunden sichtbar | angenommen, eigene Rollen durch feste Rollen abgelöst (HP-10), Prüfpunkt ausstehend |
| [0022](adr-0022-control-plane-production.md) | Control Plane in Produktion: eigene Plattformzelle `p-panel` (Caddy, PHP-FPM, Worker, Timer), PostgreSQL in derselben Zelle (Unix-Socket, Peer), signiertes Release, Installation und Update mit Rückfall | angenommen, auf echtem Host ungetestet |
| [0023](adr-0023-ssh-gateway-reverse-proxy.md) | SSH/SFTP-Gateway als Reverse-Proxy: Anmeldung (Schlüssel/Passwort) in `p-ssh`, Sitzung in einem sshd der Projektzelle (nur `project`, nur Gateway-Schlüssel); kein Dateizugriff zwischen Zellen, kein chroot | angenommen, auf echtem Host ungetestet |
| [0024](adr-0024-database-local-only-external-optin.md) | Datenbanken nur lokal erreichbar; Fernzugriff nur mit ausdrücklicher Freigabe je Abonnement | angenommen, auf echtem Host nicht erprobt |
| [0025](adr-0025-dns-management-cloudflare.md) | DNS-Management mit Cloudflare-Anbieter, Vorlagen und Tunnel-Hostnamen | angenommen (Phasen 1–4 umgesetzt) |
| [0026](adr-0026-lokale-ki-plattformzelle-p-ai.md) | Lokale KI in der Plattformzelle `p-ai` (Ollama nie auf dem Host) | angenommen, auf echtem Host nicht erprobt |
| [0027](adr-0027-break-glass-system-terminal.md) | Break-glass System-Terminal: Root-Shell auf dem Host nur mit zweiter Signatur, aufgezeichnet und befristet | **überholt** (2026-12-06, HP-10: System-Terminal entfernt; `asRoot` in der Zelle bleibt) |
| [0028](adr-0028-container-workloads.md) | Container-Workloads (OCI-Images als Dienste) und Terminal in den Container | angenommen, auf echtem Host nicht erprobt |
| [0029](adr-0029-multi-node-sicher.md) | Mehrknoten sicher: kein WireGuard, Worker nur über mTLS 1.3 mit `X25519MLKEM768` und gepinnten Schlüsseln, Beitritt per Datei mit Fingerabdruck-Vergleich, Aufnahme nur mit zweiter Signatur | angenommen, Phasen 0 bis 4 umgesetzt (gesperrt bis zur Abnahme) |
| [0030](adr-0030-compose-stacks-aus-git.md) | Eigene Compose-Stacks aus privaten Git-Repositories (nur Betreiber): Deploy-Key auf dem Server, gepinnter Host-Key von github.com, root-eigene Freigabe `approved-stacks`, strikte Compose-Teilmenge, ein Netz je Stack, Builds ohne Docker-Daemon | angenommen (2026-12-09), Phase 1 und Phase 2 (Control Plane und Panel) umgesetzt, Mock-getestet |
| [0031](adr-0031-private-git-repos.md) | Private Git-Repositories für Kunden-Services: Deploy-Key je Service auf dem Server, Abruf außerhalb der Zelle in einer Wegwerf-Instanz (System-Container, kein OCI), nur GitHub mit gepinntem Host-Key, Schalter des Betreibers plus Zugangsschalter, Zugangsdaten in URLs verboten | angenommen, auf echtem Host nicht erprobt |

Offene Produktfragen (noch keine ADR): [open-decisions.md](open-decisions.md).
