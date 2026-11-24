# Feature-Status OpenNexus OS

> Erzeugt am 2026-11-24 aus dem Stand von `main` mit `node scripts/feature-status.mjs`. Nicht von Hand ändern: Die Tabellen kommen aus dem Code (Vertrag, Control-Plane-Routen, PHPUnit-Tests, nexusd-Backends, UI-Router, CLI-README). Nur die Testlauf-Zeilen werden nach einem Lauf im Skript nachgetragen.

## Kurzfazit

**Läuft heute im Entwicklungsstand (simuliertes Backend); auf echtem Server noch nicht getestet.** Die Verwaltungsoberfläche, die API und die Auftragsabwicklung funktionieren im Entwicklungsstack gegen ein *Fake*-Backend von nexusd. Das Incus-Backend (echte Container) ist ein Gerüst, das nur gegen einen nachgebauten Incus-Mock getestet ist. Das Host-Setup auf einem echten Server steht noch aus; es wurde nichts auf echter Hardware gemessen.

| Kennzahl | Wert |
|---|---|
| Operationen im API-Vertrag (`contracts/openapi.yaml`) | **628** |
| davon umgesetzt in der Control Plane (nicht 501) | **465** (74 %) |
| davon getestet (PHPUnit fragt den Pfad an) | **357** (77 % der umgesetzten) |
| davon mit echter nexusd getestet (`RealNexusdTest`, nexusd mit Fake-Backend als echter Prozess) | **17** |
| im Vertrag geplant, antwortet 501 `feature.not_available` | **163** |
| nexusd-Operationen im Vertrag / im Code | 142 / 108 |
| UI-Seiten (Routen) / davon mit echten Daten / nur Platzhalter oder Demo | 43 / 31 / 9 |
| CLI-Befehle (README) / davon gegen den aktuellen Vertrag auflösbar | 92 / 89 |

Testläufe auf `main` (2026-11-24):

| Suite | Aufruf | Ergebnis |
|---|---|---|
| Control Plane (PHPUnit) | `bin/phpunit` | 479 Tests, 13666 Assertions grün (Stand 2026-11-24, Laufzeit ca. 33 min) |
| UI (Vitest) | `npx vitest run` | 341 Tests grün (32 Testdateien) |
| nexusd (Go) | `make test` | go vet + 168 Go-Tests in allen Paketen grün, kurzer Fuzz-Lauf je Operation |
| CLI (Go) | `make test` | go vet + 58 Go-Tests grün (inkl. Vertragsprüfung) |

Statisch gezählte Testfälle im Quelltext: Control Plane 474 Testmethoden, nexusd 439 Go-Tests/Fuzz-Ziele, UI 334 `it/test`-Blöcke, CLI 58 Go-Tests.

**Wie „getestet“ gezählt wird:** Eine Operation gilt als getestet, wenn ein PHPUnit-Test (außer `ContractTest`) ihren Pfad mit passender Methode anfragt. Tests, die nur die 501-Antwort prüfen, zählen nicht, weil 501-Operationen ohnehin nicht als umgesetzt gelten. Das Skript erkennt Pfade aus `api(...)`-Aufrufen inklusive zusammengesetzter Pfade; dynamisch aufgebaute Pfade können übersehen werden (dann wird eher zu wenig als zu viel gezählt). „Getestet“ heißt: der Pfad wird angesprochen und seine Antwort geprüft, nicht, dass jeder Fehlerfall abgedeckt ist.

## Statuslegende

| Symbol | Bedeutung |
|---|---|
| ✅ umgesetzt + getestet | Route in der Control Plane vorhanden (nicht 501), durch PHPUnit-Tests abgedeckt. Reine Logik in der Control Plane ohne Host-Zugriff. |
| 🟡 umgesetzt, ungetestet | Route vorhanden, aber kein oder nur teilweiser automatischer Test. |
| 🧪 nur simuliert (Fake-Backend) | Umgesetzt und getestet, **aber** die Wirkung auf den Server (Zellen, Dienste, Routen, Snapshots) läuft nur gegen das Fake-Backend von nexusd. Auf einem echten Incus-Host ist nichts davon gelaufen. |
| 📝 im Vertrag geplant | Operation steht im API-Vertrag und ist geroutet, antwortet aber 501 `feature.not_available`. Eine UI-Seite dazu zeigt „Bald verfügbar“ oder Demodaten und zählt **nicht** als umgesetzt. |
| 🗺️ Konzept/Roadmap | Nur in Konzept, ADR oder Roadmap beschrieben, kein Code. |

Die Spalte „Ebenen“ nennt je Ebene den Stand: **API** = umgesetzte von allen Operationen des Bereichs; **UI** = ✓ wenn mindestens eine Seite eine umgesetzte Operation aufruft (Demo, wenn die Seite nur 501-Operationen aufruft); **nexusd** = die betroffenen nexusd-Operationen (siehe Anhang B); **CLI** = ✓ wenn ein CLI-Befehl eine Operation des Bereichs aus dem aktuellen Vertrag aufruft.

## Bereichstabelle

| Bereich / Feature | Status | Ebenen (API · UI · nexusd · CLI) | Hinweis |
|---|---|---|---|
| Anmeldung, MFA, Passkeys, Sitzungen, Tokens | ✅ umgesetzt + getestet | API 29/29 · UI ✓ (17) · nexusd – · CLI ✓ (7) | 25 von 29 umgesetzten Operationen getestet; 1 mit echter nexusd (Fake-Backend) |
| Grundlagen: Übersicht, Suche, Jobs, Benachrichtigungen, Hilfeanfragen | ✅ umgesetzt + getestet | API 13/13 · UI ✓ (9) · nexusd – · CLI ✓ (7) | 13 von 13 umgesetzten Operationen getestet; 2 mit echter nexusd (Fake-Backend) |
| Kunden & Abonnements (inkl. Servicepläne) | 🟡 umgesetzt, teils ungetestet | API 32/32 · UI ✓ (28) · nexusd – · CLI ✓ (9) | 23 von 32 umgesetzten Operationen getestet; 1 mit echter nexusd (Fake-Backend) |
| Projekte & Umgebungen | 🧪 nur simuliert (Fake-Backend) | API 22/22 · UI ✓ (20) · nexusd cell.*, route.* · CLI ✓ (11) | 18 von 22 umgesetzten Operationen getestet; 6 mit echter nexusd (Fake-Backend) |
| Services & Deployments (Websites, Apps, Datenbanken) | 🧪 nur simuliert (Fake-Backend) | API 19/19 · UI ✓ (16) · nexusd workload.*, database.*, build.run, compose.check · CLI ✓ (13) | 16 von 19 umgesetzten Operationen getestet; 4 mit echter nexusd (Fake-Backend) |
| Domains | 🧪 nur simuliert (Fake-Backend) | API 9/9 · UI ✓ (9) · nexusd route.* · CLI ✓ (7) | 9 von 9 umgesetzten Operationen getestet |
| DNS (Zonen, Anbieter, Einträge) | 🧪 nur simuliert (Fake-Backend) | API 21/21 · UI ✓ (13) · nexusd dns.* (nur Vertrag) · CLI ✓ (4) | 19 von 21 umgesetzten Operationen getestet |
| Zertifikate (Let's Encrypt, eigene) | 🧪 nur simuliert (Fake-Backend) | API 7/7 · UI ✓ (1) · nexusd cert.* (nur Vertrag) · CLI – | 6 von 7 umgesetzten Operationen getestet |
| Mail (Server, Domains, Postfächer, Spam) | 🟡 umgesetzt, teils ungetestet (nur simuliert) | API 47/47 · UI ✓ (33) · nexusd mail.* (nur Vertrag) · CLI – | 26 von 47 umgesetzten Operationen getestet |
| Sicherungen & Wiederherstellen | 🧪 nur simuliert (Fake-Backend) (8/9) | API 8/9 · UI ✓ (5) · nexusd snapshot.*, cell.export/import · CLI ✓ (4) | 8 von 8 umgesetzten Operationen getestet; 3 mit echter nexusd (Fake-Backend); 1 noch 501 |
| Sicherungsziele & Richtlinien (restic, 3-2-1) | 🧪 nur simuliert (Fake-Backend) | API 20/20 · UI – · nexusd restic.* (nur Vertrag) · CLI ✓ (6) | 18 von 20 umgesetzten Operationen getestet |
| Server (Nodes) & Zellen | 🧪 nur simuliert (Fake-Backend) | API 19/19 · UI ✓ (10) · nexusd host.*, node.*, cell.*, platform.cell.* · CLI ✓ (2) | 17 von 19 umgesetzten Operationen getestet |
| Sicherheit: Regeln, Befunde, Ausnahmen, Beweise | ✅ umgesetzt + getestet (13/20) | API 13/20 · UI ✓ (12) · nexusd – · CLI – | 13 von 13 umgesetzten Operationen getestet; 7 noch 501 |
| Sicherheit: Quarantäne | 🟡 umgesetzt, teils ungetestet (nur simuliert) | API 9/9 · UI ✓ (9) · nexusd cell.quarantine/release, node.isolate · CLI – | 7 von 9 umgesetzten Operationen getestet |
| Sicherheit: Support-Zugriff & „Als Kunde ansehen“ | ✅ umgesetzt + getestet | API 8/8 · UI ✓ (4) · nexusd – · CLI – | 8 von 8 umgesetzten Operationen getestet |
| Audit (manipulationssicheres Protokoll) | ✅ umgesetzt + getestet | API 7/7 · UI ✓ (6) · nexusd Ereignisstrom · CLI ✓ (1) | 7 von 7 umgesetzten Operationen getestet |
| Sicherheitsstack: WAF | 🧪 nur simuliert (Fake-Backend) | API 20/20 · UI – · nexusd waf.* (nur Vertrag) · CLI – | 18 von 20 umgesetzten Operationen getestet |
| Sicherheitsstack: Einbruchsabwehr (CrowdSec/Fail2Ban) | 🟡 umgesetzt, teils ungetestet (nur simuliert) | API 14/14 · UI – · nexusd ips.* (nur Vertrag) · CLI – | 0 von 14 umgesetzten Operationen getestet |
| Sicherheitsstack: Schadsoftware-Scan | 🟡 umgesetzt, teils ungetestet (nur simuliert) | API 26/26 · UI – · nexusd malware.* (nur Vertrag) · CLI – | 18 von 26 umgesetzten Operationen getestet |
| Sicherheitsstack: Schwachstellen (CVE) | 📝 im Vertrag geplant | API 0/11 · UI Demo/„Bald verfügbar“ · nexusd inventory.* (nur Vertrag) · CLI – | noch kein Code: alle Operationen antworten 501 |
| WordPress-Toolkit | 📝 im Vertrag geplant | API 0/11 · UI – · nexusd wp.* (nur Vertrag) · CLI – | noch kein Code: alle Operationen antworten 501 |
| Updates & Wartung (Plattform) | 🧪 nur simuliert (Fake-Backend) | API 12/12 · UI ✓ (1) · nexusd system.update.apply · CLI ✓ (6) | 12 von 12 umgesetzten Operationen getestet |
| Software-Update-Center (Bestand, Richtlinien) | 📝 im Vertrag geplant | API 0/8 · UI Demo/„Bald verfügbar“ · nexusd workload.* · CLI – | noch kein Code: alle Operationen antworten 501 |
| Einstellungen (global, Branding) | ✅ umgesetzt + getestet (8/9) | API 8/9 · UI ✓ (2) · nexusd – · CLI ✓ (3) | 7 von 8 umgesetzten Operationen getestet; 1 noch 501 |
| Massenaktionen | 📝 im Vertrag geplant | API 0/8 · UI Demo/„Bald verfügbar“ · nexusd – · CLI – | noch kein Code: alle Operationen antworten 501 |
| Abrechnung (Stripe-Connector, Selbstregistrierung) | 📝 im Vertrag geplant | API 0/19 · UI Demo/„Bald verfügbar“ · nexusd – · CLI – | noch kein Code: alle Operationen antworten 501 |
| Integrationen & Dienstkonten | 📝 im Vertrag geplant | API 0/50 · UI – · nexusd – · CLI – | noch kein Code: alle Operationen antworten 501 |
| Webhooks (ausgehend/eingehend) | ✅ umgesetzt + getestet (6/7) | API 6/7 · UI ✓ (6) · nexusd – · CLI – | 5 von 6 umgesetzten Operationen getestet; 1 noch 501 |
| Metriken (Verlauf, live) | 🧪 nur simuliert (Fake-Backend) | API 4/4 · UI ✓ (1) · nexusd metrics.sample · CLI – | 4 von 4 umgesetzten Operationen getestet |
| Monitoring & Alarmierung | 🧪 nur simuliert (Fake-Backend) | API 23/23 · UI ✓ (1) · nexusd monitor.* (nur Vertrag) · CLI – | 23 von 23 umgesetzten Operationen getestet |
| KI & Assistent (Anbieter, Zuweisung, Gateway, Diagnose) | 🧪 mit Fake getestet | API 29/29 · UI echte API · nexusd – · CLI – | Anbieter nur mit gespielten Antworten getestet (kein echter Anbieter); offen: Plan-Standardzuweisung |
| Automatisierungen & Freigaben | 📝 im Vertrag geplant | API 0/17 · UI Demo/„Bald verfügbar“ · nexusd – · CLI – | noch kein Code: alle Operationen antworten 501 |
| Store & Erweiterungen (App-Vorlagen) | 🟡 umgesetzt, teils ungetestet (nur simuliert) | API 9/9 · UI ✓ (8) · nexusd workload.deploy (catalog) · CLI ✓ (3) | 3 von 9 umgesetzten Operationen getestet |
| Erweiterungsbibliothek (Pakete npm/apt, Quellen) | 🟡 umgesetzt, teils ungetestet (nur simuliert) | API 12/12 · UI – · nexusd pkg.* (nur Vertrag) · CLI – | 9 von 12 umgesetzten Operationen getestet |
| Dateien, Terminal, SSH/SFTP, Laufzeiten | 🟡 umgesetzt, teils ungetestet (nur simuliert) | API 25/25 · UI ✓ (12) · nexusd files.* (Incus), terminal/ssh/runtime (nur Vertrag) · CLI ✓ (7) | 3 von 25 umgesetzten Operationen getestet |

Weitere Bereiche ohne eigene API-Operationen:

| Bereich / Feature | Status | Ebenen | Hinweis |
|---|---|---|---|
| Docs (Handbuch, ADRs, Verträge) | ✅ umgesetzt | UI ✓ (/docs) · `scripts/build-docs.mjs` baut Index/Volltext | Ein Inhaltsprüfer der Stand-Kennzeichnung im Handbuch fehlt. |
| Welt / Lagezentrale (Topologie, Live-Karte) | 🟡 teils Demo | UI ✓ (/world): teils echt (10), teils 501 (5) | Jedes Widget nutzt echte Daten, sobald der Endpunkt antwortet; sonst „Daten folgen“ (501) oder, nur mit `?demo=1`, synthetische Daten. |
| CLI `nexus` | ✅ umgesetzt + getestet | CLI: 92 Befehle in der README, 89 davon passen auf den aktuellen Vertrag | Die Befehlstabelle in `internal/cli/spec.go` wird in `make test` gegen `openapi.yaml` geprüft (operationId, Methode, Pfad); jede Anfrage der CLI-Tests löst auf den Vertrag auf. Passkey-Anmeldung und zweite Signatur gehen nur im Panel (siehe Anhang D). |
| Plattform-Image (OS) | 🗺️ Konzept/Roadmap | – | Nur README in `components/os-image` (44 weitere Dateien). |
| Fachsystem-Connectoren | 🗺️ Konzept/Roadmap | – | Nur README in `components/connectors` (0 weitere Dateien). |

## Größte Lücken (Kurzliste)

Aus den Zahlen abgeleitet; Reihenfolge nach Gewicht für den Weg zum ersten echten Einsatz.

1. Nichts lief auf einem echten Incus-Host: Backend `incus` ist ein Gerüst (nur Mock-Tests); 142 nexusd-Operationen im Vertrag, davon im Incus-Backend 69 umgesetzt, 36 Stub und 34 nur im Vertrag.
2. 163 von 628 API-Operationen (26 %) antworten noch 501.
3. Bereiche ohne eine einzige umgesetzte Operation: Sicherheitsstack: Schwachstellen (CVE) (11); WordPress-Toolkit (11); Software-Update-Center (Bestand, Richtlinien) (8); Massenaktionen (8); Abrechnung (Stripe-Connector, Selbstregistrierung) (19); Integrationen & Dienstkonten (50); Automatisierungen & Freigaben (17).
4. Kein OS-Image, keine A/B-Updates, kein dm-verity, kein mkosi-Build (Stufe 0 der Roadmap).
5. Mail, DNS und Zertifikate (Stufe 3): im Vertrag, ohne Control-Plane-Logik und ohne nexusd-Operationen.
6. Sicherheitsstack (WAF, CrowdSec/Fail2Ban, Malware, CVE-Abgleich, WordPress-Toolkit, Monitoring): im Vertrag, antwortet 501.
7. Automatisierungs-Engine (ADR-0008): im Vertrag, antwortet 501; die UI-Seiten zeigen „Bald verfügbar“. Die KI-Schicht (ADR-0009) läuft in der Control Plane, mit gespielten Anbieterantworten getestet.
8. Dateimanager, Web-Terminal, SSH-Gateway: Dateien im Incus-Backend vorhanden (Mock-getestet), Terminal/SSH/Laufzeiten nur im Vertrag.
9. MCP-Server, Terraform-Provider und `nexus.yaml` fehlen (die CLI selbst passt zum aktuellen Vertrag).
10. Plesk-Importer, Fachsystem-Connectoren, VMs/GPU, Multi-Node-Failover, KI Ebene C: nur Roadmap; 8 offene Grundsatzentscheidungen (z. B. Rechtsform, Name, Budget).

## Geplant / nicht begonnen (aus Roadmap, ADRs, Vision)

### Roadmap-Stufen (`docs/roadmap/stages.md`)

| Stufe | Inhalt | Fertig, wenn … |
|---|---|---|
| 0 – Beweis | Image bootet, A/B + Rollback, nexusd erzeugt Zelle, Caddy routet, PHP-Site + Compose-Stack, Dichte mit 100 Zellen | Kernthese auf Mietserver gemessen trägt |
| 1 – Web | Control Plane, Studio + Operator, Websites (PHP modern/Legacy, statisch), Domains, Zertifikate, MariaDB, SFTP, Snapshots + externes Backup, Restore-Test, Passkeys, Cache-/Bot-Profile ab Werk | Laie in 10 Min. Website + Domain online und zurücksetzen |
| 2 – Entwickler | Git, Dockerfile/Compose, Previews, Logs, Rollback mit Daten, Dienste-Katalog, API vollständig, CLI | Coolify-Nutzer vermisst nichts Wesentliches |
| 3 – Mail & DNS | Mail-Zelle, Postfächer, Zustellbarkeits-Ampel, PowerDNS + Adapter, Webmail | 30 echte Postfächer, 4 Wochen ohne Zustellprobleme |
| 4 – Umzug & Connectoren | Plesk-Importer, Connector-Vertrag, Clientportal, Invoice Ninja, Nextcloud, Plane, MCP, KI A+B | Realer Plesk-Server vollständig abgelöst |
| 5 – Größe | Multi-Node, Replikation, Failover, VMs, GPU-Nodes, KI C, White-Label, Terraform, Marktplatz | Node-Ausfall ohne Datenverlust überstanden |

### Konzept-Punkte ohne (oder mit Teil-)Code, geprüft am Code

| Punkt | Stufe | Befund im Code | Quelle |
|---|---|---|---|
| OS-Image (Debian 13, mkosi, UKI) | Stufe 0 | Dateien außer README in components/os-image: 44; Treffer „mkosi“ im Code: 21 | docs/architecture/os-image.md |
| A/B-Updates mit Rollback (systemd-sysupdate) | Stufe 0 | Treffer „sysupdate“ im Code: 6; nexusd-Op system.update.apply ist im Incus-Backend ein Stub | ADR-0001 |
| dm-verity / unveränderliches Root-Dateisystem | Stufe 0 | Treffer „dm-verity“ im Code: 1 | Konzept Kap. 5 |
| TUF-artige signierte Update-Kanäle (stable/candidate/edge) | Stufe 0–1 | Treffer „tuf“ als Wort im Code: 0; vorhanden ist ein Ed25519-signierter Feed (SignFeedCommand, UpdateChecker) | contracts/update-feed.md |
| sysext-Rollen / Erweiterungen als Systemabbilder | Stufe 1–4 | Treffer „sysext“ im Code: 2 | ADR-0015 |
| Dichte-Test mit 100 Zellen (Messbericht) | Stufe 0 | Kein Messbericht im Repository; nichts lief auf echter Hardware | docs/roadmap/first-30-days.md |
| Betrieb auf echtem Incus-Host (Host-Setup) | Stufe 0 | scripts/host-setup.sh vorhanden, Lauf steht aus; Incus-Backend ist Gerüst (Tests gegen Mock-REST) | ADR-0014 |
| Plesk-Importer / Migration | Stufe 4 | Treffer „plesk“ im Code: 1 | docs/migration |
| VMs (Dedicated-Isolation als VM) und GPU-Nodes | Stufe 5 | Treffer „gpu“ im Code: 6 | Konzept Kap. 17 |
| MCP-Server | Stufe 4 | Treffer „mcp-server“ im Code: 0 | docs/api/README.md |
| Terraform-Provider / nexus.yaml | Stufe 5 | Treffer „terraform“ im Code: 0 | docs/api/README.md |
| KI Ebene C (KI als Kundenprodukt, GPU) | Stufe 5 (offen Nr. 7) | KI Ebene A+B laufen (Anbieter, Gateway, Assistent); GPU-Nodes und Kundenprodukt fehlen | ADR-0009 |
| Fachsystem-Connectoren (Clientportal, Invoice Ninja, Nextcloud, Plane) | Stufe 4 | Dateien außer README in components/connectors: 0 | docs/product/connectors.md |
| Multi-Node-Replikation, Failover | Stufe 5 | Mehrere Nodes sind im Vertrag/Control Plane vorgesehen (Join-Token, Umzug); Replikation/Failover ohne Code | Konzept Kap. 17 |
| White-Label, Marktplatz | Stufe 5 | Nur Branding-Einstellung (öffentlich); kein Marktplatz | Konzept Kap. 17 |
| Servicepläne veröffentlichen (Preis-Karten, Beta) | Backlog B1 | Nicht in Entwicklung | docs/roadmap/backlog.md |

### Backlog

| # | Thema | Status |
|---|---|---|
| B1 | Servicepläne veröffentlichen (Beta) | angemerkt, nicht in Entwicklung, ganz hinten |

### Offene Entscheidungen (`docs/decisions/open-decisions.md`)

| # | Frage | Stand |
|---|---|---|
| 1 | Hub oder eingebettet? | offen |
| 2 | Wer baut es, mit welchem Budget? | offen |
| 3 | Erste echte Installation? | offen |
| 4 | Mail integriert oder zuerst extern? | entschieden |
| 5 | Frontend Vue 3 oder Twig + Symfony UX? | entschieden |
| 6 | Name und Marke | offen |
| 7 | KI-Ziel | offen |
| 8 | KI-Crawler-Default | offen |
| 9 | Rechtsform | offen |
| 10 | Selbstregistrierung ohne Zahlung | offen |

### ADRs

| ADR | Titel | Status |
|---|---|---|
| 0001 | Distribution statt Panel | angenommen (Konzept v2.1) |
| 0002 | Zelle pro Projekt, eigene Engine | angenommen |
| 0003 | Typisierter Agent statt SSH-Orchestrierung | angenommen |
| 0004 | Symfony + Go nexusd + Vue 3 + PostgreSQL | angenommen (Frontend: siehe 0006) |
| 0005 | ADR-Vorlage | Meta |
| 0006 | Frontend Vue 3, Mehrsprachigkeit per Schlüssel | angenommen |
| 0007 | Panel-Struktur: Kunden → Abonnements → Domains + Services | angenommen |
| 0008 | Eingebaute Automatisierungen, n8n/Activepieces im Katalog | angenommen |
| 0010 | Projekt-Ebene (Zelle pro Projekt) unter dem Abonnement; Festung vor KI/Automatisierung; Fable-Prüfer | angenommen |
| 0011 | Umgebung = Zelle, Store-Form, Support-Zugriff, Reauth und zweite Signatur | angenommen |
| 0012 | Abrechnung als Connector (Stripe zuerst), generischer Billing-Vertrag; Zahlungsstatus nur aus Webhook/Abgleich | angenommen |
| 0013 | Integrationen: Admin-definierte, codefreie Connectoren (Routen, Aktionen, Karten, Dienstkonten); Kunden-Integrationen später per Planmerkmal | angenommen |
| 0014 | Hosting-Stack: Mail = Postfix + Dovecot + Rspamd in Mail-Zelle, Entwicklungs-Host mit Plattformzellen, Cloudflare Tunnel/Let's Encrypt, Synchronisation mehrerer Server | angenommen |
| 0015 | Erweiterungsbibliothek: Compose, npm, apt, sysext; nur in Zellen, geprüfte Lieferkette | angenommen |
| 0016 | Sicherheits- und Betriebs-Stack: Coraza-WAF (CRS 4), CrowdSec/Fail2Ban hinter einem Adapter, ClamAV+YARA, WP-CLI, restic-Ziele (S3 u. a.), Überwachung, CVE-Feeds, Lagezentrum | angenommen |
| 0017 | Prüfpunkt 1: eigene Genehmiger-Passkeys je Node, Auto-Snapshot vor Datenvernichtung, Firewall unabhängig von nexusd | angenommen |
| 0019 | Server-Domains und temporäre Adressen: einstufig `<name>.<Server-Domain>`, Platzhalter-Eintrag und -Zertifikat, Zufallsnamen, Ablauf | angenommen |
| 0020 | Webmail (Roundcube, nur in `p-mail`, Anmeldung per Einmal-Token ohne Passwort), Kalender und Kontakte (Radicale), Spam- und Virenprüfung (Rspamd + ClamAV) | angenommen |
| 0009 | KI-Anbieter (Claude, OpenAI, Ollama lokal/extern), Modellzuweisung an Kunden | angenommen |

Alle ADRs sind Entscheidungen, keine Umsetzungsnachweise. Welche Teile umgesetzt sind, zeigt die Bereichstabelle.

## Anhang A: Alle API-Operationen

Spalten: **Impl.** ✓ = umgesetzt (nicht 501), 501 = Platzhalter, ? = nicht geroutet; **Test** ✓ = PHPUnit fragt den Pfad an; **Echt** ✓ = in `RealNexusdTest`; **UI** ✓ = eine UI-Seite ruft sie auf; **CLI** ✓ = ein CLI-Befehl ruft sie auf.

Achtung: 23 Operationen sind keinem Bereich zugeordnet (getPhpCatalog, updatePhpSettings, setPhpVersionEnabled, listPhpPlanPolicies, setPhpPlanPolicy, checkPhpSecurity, upgradePhpServices, getServicePhp, updateServicePhp, upgradeServicePhp, listStoreItems, createStoreItem, getStoreItemAdmin, updateStoreItem, deleteStoreItem, publishStoreItem, disableStoreItem, enableStoreItem, listStoreItemVersions, getStoreItemVersion, testRunStoreItem, listStoreItemInstallations, checkStoreScripts).

### Anmeldung, MFA, Passkeys, Sitzungen, Tokens

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `login` | POST `/api/v1/auth/login` | public | ✓ | ✓ | – | – | ✓ | Anmelden: Bearer-Token oder MFA-Challenge |
| `verifyMfa` | POST `/api/v1/auth/mfa/verify` | public | ✓ | ✓ | – | – | ✓ | MFA-Challenge beantworten |
| `getPasskeyLoginOptions` | POST `/api/v1/auth/passkey/options` | public | ✓ | ✓ | – | ✓ | – | WebAuthn-Optionen für die Anmeldung mit Passkey |
| `verifyPasskeyLogin` | POST `/api/v1/auth/passkey/verify` | public | ✓ | ✓ | – | – | – | Mit Passkey anmelden |
| `acceptInvitation` | POST `/api/v1/auth/accept-invitation` | public | ✓ | ✓ | – | – | – | Einladung annehmen (Passwort setzen) |
| `logout` | POST `/api/v1/auth/logout` | authenticated | ✓ | ✓ | – | – | ✓ | Abmelden, aktuelles Token widerrufen |
| `reauth` | POST `/api/v1/auth/reauth` | authenticated | ✓ | ✓ | – | – | – | Erneut bestätigen (für sensible Aktionen) |
| `getReauthPasskeyOptions` | POST `/api/v1/auth/reauth/passkey-options` | authenticated | ✓ | ✓ | – | – | – | WebAuthn-Optionen für die erneute Bestätigung |
| `createApprovalChallenge` | POST `/api/v1/auth/approval-challenge` | authenticated | ✓ | ✓ | ✓ | – | – | Challenge für eine zweite Signatur (unumkehrbare Aktion) |
| `getMe` | GET `/api/v1/me` | authenticated | ✓ | ✓ | – | – | ✓ | Eigenes Profil |
| `updateMe` | PATCH `/api/v1/me` | authenticated | ✓ | – | – | – | – | Profil ändern |
| `getNotificationSettings` | GET `/api/v1/me/notification-settings` | authenticated | ✓ | ✓ | – | – | – | Eigene Benachrichtigungseinstellungen |
| `setNotificationSettings` | PUT `/api/v1/me/notification-settings` | authenticated | ✓ | ✓ | – | – | – | Eigene Benachrichtigungseinstellungen setzen |
| `listMySessions` | GET `/api/v1/me/sessions` | authenticated | ✓ | ✓ | – | ✓ | – | Eigene Sitzungen und Geräte |
| `revokeOtherSessions` | POST `/api/v1/me/sessions/revoke-others` | authenticated | ✓ | ✓ | – | ✓ | – | Alle anderen Sitzungen beenden |
| `revokeMySession` | DELETE `/api/v1/me/sessions/{sessionId}` | authenticated | ✓ | ✓ | – | ✓ | – | Eine Sitzung beenden |
| `listLoginHistory` | GET `/api/v1/me/login-history` | authenticated | ✓ | ✓ | – | ✓ | – | Eigener Anmeldeverlauf |
| `getMfaStatus` | GET `/api/v1/me/mfa` | authenticated | ✓ | ✓ | – | ✓ | – | MFA-Status |
| `startTotpEnrollment` | POST `/api/v1/me/mfa/totp` | authenticated | ✓ | ✓ | – | ✓ | – | TOTP einrichten (Geheimnis erzeugen) |
| `disableTotp` | DELETE `/api/v1/me/mfa/totp` | authenticated | ✓ | ✓ | – | ✓ | – | TOTP ausschalten |
| `verifyTotpEnrollment` | POST `/api/v1/me/mfa/totp/verify` | authenticated | ✓ | ✓ | – | ✓ | – | TOTP bestätigen und einschalten |
| `regenerateRecoveryCodes` | POST `/api/v1/me/mfa/recovery-codes` | authenticated | ✓ | – | – | ✓ | – | Wiederherstellungscodes neu erzeugen |
| `listPasskeys` | GET `/api/v1/me/passkeys` | authenticated | ✓ | – | – | ✓ | – | Eigene Passkeys |
| `registerPasskey` | POST `/api/v1/me/passkeys` | authenticated | ✓ | ✓ | – | ✓ | – | Passkey registrieren (Abschluss) |
| `getPasskeyRegistrationOptions` | POST `/api/v1/me/passkeys/options` | authenticated | ✓ | ✓ | – | ✓ | – | WebAuthn-Optionen für die Registrierung |
| `deletePasskey` | DELETE `/api/v1/me/passkeys/{passkeyId}` | authenticated | ✓ | – | – | ✓ | – | Passkey entfernen |
| `listApiTokens` | GET `/api/v1/me/tokens` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Eigene API-Tokens |
| `createApiToken` | POST `/api/v1/me/tokens` | authenticated | ✓ | ✓ | – | ✓ | ✓ | API-Token erzeugen |
| `revokeApiToken` | DELETE `/api/v1/me/tokens/{tokenId}` | authenticated | ✓ | ✓ | – | ✓ | ✓ | API-Token widerrufen |

### Grundlagen: Übersicht, Suche, Jobs, Benachrichtigungen, Hilfeanfragen

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getHealth` | GET `/api/v1/health` | public | ✓ | ✓ | – | – | ✓ | Lebenszeichen |
| `getOverview` | GET `/api/v1/overview` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Rollenabhängige Übersicht |
| `search` | GET `/api/v1/search` | authenticated | ✓ | ✓ | – | – | – | Befehlspalette durchsuchen |
| `listJobs` | GET `/api/v1/jobs` | authenticated | ✓ | ✓ | ✓ | – | ✓ | Jobs auflisten |
| `getJob` | GET `/api/v1/jobs/{jobId}` | authenticated | ✓ | ✓ | ✓ | ✓ | ✓ | Job abrufen |
| `listNotifications` | GET `/api/v1/notifications` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Benachrichtigungen auflisten |
| `markAllNotificationsRead` | POST `/api/v1/notifications/read-all` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Alle sichtbaren Benachrichtigungen als gelesen markieren |
| `markNotificationRead` | POST `/api/v1/notifications/{notificationId}/read` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Benachrichtigung als gelesen markieren |
| `listHelpRequests` | GET `/api/v1/subscriptions/{subscriptionId}/help-requests` | help.read | ✓ | ✓ | – | – | – | Hilfeanfragen des Abonnements |
| `createHelpRequest` | POST `/api/v1/subscriptions/{subscriptionId}/help-requests` | help.create | ✓ | ✓ | – | ✓ | – | Hilfe anfordern („Etwas stimmt nicht“) |
| `listAllHelpRequests` | GET `/api/v1/help-requests` | help.read | ✓ | ✓ | – | ✓ | – | Eigene Hilfeanfragen über alle Abonnements |
| `listSystemHelpRequests` | GET `/api/v1/system/help-requests` | help.manage | ✓ | ✓ | – | ✓ | – | Alle Hilfeanfragen mit technischem Kontext (Operator) |
| `updateHelpRequest` | PATCH `/api/v1/system/help-requests/{helpRequestId}` | help.manage | ✓ | ✓ | – | ✓ | – | Status setzen und optional antworten (Operator) |

### Kunden & Abonnements (inkl. Servicepläne)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listCustomers` | GET `/api/v1/customers` | customer.read | ✓ | ✓ | – | ✓ | ✓ | Kunden auflisten |
| `createCustomer` | POST `/api/v1/customers` | customer.create | ✓ | ✓ | – | ✓ | ✓ | Kunden anlegen |
| `getCustomer` | GET `/api/v1/customers/{customerId}` | customer.read | ✓ | ✓ | – | ✓ | ✓ | Kunden abrufen |
| `updateCustomer` | PATCH `/api/v1/customers/{customerId}` | customer.update | ✓ | – | – | ✓ | – | Kunden ändern |
| `deleteCustomer` | DELETE `/api/v1/customers/{customerId}` | customer.delete | ✓ | ✓ | – | – | ✓ | Kunden löschen (Plan, dann bestätigen) |
| `suspendCustomer` | POST `/api/v1/customers/{customerId}/suspend` | customer.suspend | ✓ | ✓ | – | ✓ | – | Kunden sperren (Plan, dann bestätigen) |
| `resumeCustomer` | POST `/api/v1/customers/{customerId}/resume` | customer.suspend | ✓ | ✓ | – | ✓ | – | Kunden entsperren (Plan, dann bestätigen) |
| `listCustomerUsers` | GET `/api/v1/customers/{customerId}/users` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Benutzer des Kunden auflisten |
| `inviteCustomerUser` | POST `/api/v1/customers/{customerId}/users` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Benutzer einladen |
| `updateCustomerUser` | PATCH `/api/v1/customers/{customerId}/users/{userId}` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Rolle eines Kundenbenutzers ändern |
| `removeCustomerUser` | DELETE `/api/v1/customers/{customerId}/users/{userId}` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Benutzer vom Kunden entfernen (Plan, dann bestätigen) |
| `listPlans` | GET `/api/v1/plans` | serviceplan.read | ✓ | ✓ | – | ✓ | ✓ | Servicepläne auflisten |
| `createPlan` | POST `/api/v1/plans` | serviceplan.manage | ✓ | ✓ | – | ✓ | – | Serviceplan anlegen |
| `getPlan` | GET `/api/v1/plans/{planId}` | serviceplan.read | ✓ | ✓ | – | – | – | Serviceplan abrufen |
| `updatePlan` | PUT `/api/v1/plans/{planId}` | serviceplan.manage | ✓ | ✓ | – | ✓ | – | Serviceplan ersetzen |
| `deletePlan` | DELETE `/api/v1/plans/{planId}` | serviceplan.manage | ✓ | ✓ | – | ✓ | – | Serviceplan löschen |
| `listSubscriptions` | GET `/api/v1/subscriptions` | subscription.read | ✓ | ✓ | – | ✓ | ✓ | Abonnements auflisten |
| `createSubscription` | POST `/api/v1/subscriptions` | subscription.create | ✓ | ✓ | ✓ | ✓ | ✓ | Abonnement anlegen |
| `getSubscription` | GET `/api/v1/subscriptions/{subscriptionId}` | subscription.read | ✓ | ✓ | – | ✓ | ✓ | Abonnement abrufen |
| `updateSubscription` | PATCH `/api/v1/subscriptions/{subscriptionId}` | subscription.update | ✓ | – | – | ✓ | – | Abonnement umbenennen |
| `deleteSubscription` | DELETE `/api/v1/subscriptions/{subscriptionId}` | subscription.delete | ✓ | – | – | ✓ | ✓ | Abonnement löschen (Plan, dann bestätigen) |
| `changeSubscriptionPlan` | POST `/api/v1/subscriptions/{subscriptionId}/change-plan` | subscription.limits | ✓ | ✓ | – | ✓ | – | Serviceplan wechseln (Plan, dann bestätigen) |
| `setSubscriptionLimitOverrides` | PUT `/api/v1/subscriptions/{subscriptionId}/limit-overrides` | subscription.limits | ✓ | – | – | ✓ | – | Limits überschreiben (Plan, dann bestätigen) |
| `setSubscriptionAccessOverrides` | PUT `/api/v1/subscriptions/{subscriptionId}/access-overrides` | subscription.limits | ✓ | ✓ | – | ✓ | – | Zugangsschalter des Abonnements überschreiben |
| `suspendSubscription` | POST `/api/v1/subscriptions/{subscriptionId}/suspend` | subscription.suspend | ✓ | ✓ | – | ✓ | – | Abonnement sperren (Plan, dann bestätigen) |
| `resumeSubscription` | POST `/api/v1/subscriptions/{subscriptionId}/resume` | subscription.suspend | ✓ | ✓ | – | ✓ | – | Abonnement entsperren (Plan, dann bestätigen) |
| `listSubscriptionMembers` | GET `/api/v1/subscriptions/{subscriptionId}/members` | subscription.members.manage | ✓ | – | – | ✓ | – | Team des Abonnements auflisten |
| `addSubscriptionMember` | POST `/api/v1/subscriptions/{subscriptionId}/members` | subscription.members.manage | ✓ | – | – | ✓ | – | Mitglied hinzufügen oder einladen |
| `updateSubscriptionMember` | PATCH `/api/v1/subscriptions/{subscriptionId}/members/{userId}` | subscription.members.manage | ✓ | – | – | ✓ | – | Rolle eines Mitglieds ändern |
| `removeSubscriptionMember` | DELETE `/api/v1/subscriptions/{subscriptionId}/members/{userId}` | subscription.members.manage | ✓ | – | – | ✓ | – | Mitglied entfernen (Plan, dann bestätigen) |
| `getSubscriptionSecuritySettings` | GET `/api/v1/subscriptions/{subscriptionId}/security-settings` | subscription.security.manage | ✓ | – | – | – | – | Sicherheitseinstellungen des Abonnements |
| `setSubscriptionSecuritySettings` | PUT `/api/v1/subscriptions/{subscriptionId}/security-settings` | subscription.security.manage | ✓ | ✓ | – | – | – | Sicherheitseinstellungen setzen |

### Projekte & Umgebungen

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listSubscriptionProjects` | GET `/api/v1/subscriptions/{subscriptionId}/projects` | project.read | ✓ | ✓ | ✓ | – | – | Projekte eines Abonnements |
| `createProject` | POST `/api/v1/subscriptions/{subscriptionId}/projects` | project.create | ✓ | ✓ | – | ✓ | ✓ | Projekt anlegen |
| `listProjects` | GET `/api/v1/projects` | project.read | ✓ | ✓ | – | ✓ | ✓ | Projekte auflisten |
| `getProject` | GET `/api/v1/projects/{projectId}` | project.read | ✓ | ✓ | ✓ | ✓ | ✓ | Projekt abrufen |
| `updateProject` | PATCH `/api/v1/projects/{projectId}` | project.manage | ✓ | ✓ | ✓ | ✓ | – | Projekt ändern |
| `deleteProject` | DELETE `/api/v1/projects/{projectId}` | project.delete | ✓ | ✓ | ✓ | ✓ | ✓ | Projekt löschen markieren (Plan, dann bestätigen) |
| `undeleteProject` | POST `/api/v1/projects/{projectId}/undelete` | project.delete | ✓ | ✓ | ✓ | ✓ | – | Gelöschtes Projekt wiederherstellen |
| `purgeProject` | POST `/api/v1/projects/{projectId}/purge` | project.delete | ✓ | ✓ | – | ✓ | ✓ | Projekt endgültig löschen (Plan, dann bestätigen) |
| `moveProject` | POST `/api/v1/projects/{projectId}/move` | project.move | ✓ | ✓ | – | ✓ | – | Projekt auf anderen Node verschieben (Plan, dann bestätigen) |
| `getProjectEgress` | GET `/api/v1/projects/{projectId}/egress` | project.read | ✓ | ✓ | – | ✓ | – | Ausgangssperre des Projekts |
| `setProjectEgress` | PUT `/api/v1/projects/{projectId}/egress` | project.manage | ✓ | – | – | ✓ | – | Ausgangssperre des Projekts setzen |
| `listEnvironments` | GET `/api/v1/projects/{projectId}/environments` | project.read | ✓ | ✓ | ✓ | ✓ | ✓ | Umgebungen eines Projekts |
| `createEnvironment` | POST `/api/v1/projects/{projectId}/environments` | project.manage | ✓ | ✓ | – | ✓ | ✓ | Umgebung anlegen (Plan, dann bestätigen) |
| `getEnvironment` | GET `/api/v1/environments/{environmentId}` | project.read | ✓ | ✓ | – | ✓ | ✓ | Umgebung abrufen |
| `updateEnvironment` | PATCH `/api/v1/environments/{environmentId}` | project.manage | ✓ | ✓ | – | – | – | Umgebung ändern |
| `deleteEnvironment` | DELETE `/api/v1/environments/{environmentId}` | project.manage | ✓ | ✓ | – | ✓ | ✓ | Umgebung löschen markieren (Plan, dann bestätigen) |
| `undeleteEnvironment` | POST `/api/v1/environments/{environmentId}/undelete` | project.manage | ✓ | ✓ | – | ✓ | – | Gelöschte Umgebung wiederherstellen |
| `purgeEnvironment` | POST `/api/v1/environments/{environmentId}/purge` | project.delete | ✓ | ✓ | – | ✓ | ✓ | Umgebung endgültig löschen (Plan, dann bestätigen) |
| `promoteEnvironment` | POST `/api/v1/environments/{environmentId}/promote` | project.manage | ✓ | ✓ | – | ✓ | ✓ | Stand auf Produktion übernehmen (Plan, dann bestätigen) |
| `getEnvironmentEgress` | GET `/api/v1/environments/{environmentId}/egress` | project.read | ✓ | – | – | ✓ | – | Ausgangssperre der Umgebung |
| `setEnvironmentEgress` | PUT `/api/v1/environments/{environmentId}/egress` | project.manage | ✓ | – | – | ✓ | – | Ausgangssperre der Umgebung setzen |
| `checkCompose` | POST `/api/v1/environments/{environmentId}/compose-check` | service.manage | ✓ | – | – | ✓ | – | Compose-Datei gegen die Regeln prüfen (Trockenlauf) |

### Services & Deployments (Websites, Apps, Datenbanken)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listServices` | GET `/api/v1/services` | service.read | ✓ | ✓ | – | ✓ | ✓ | Services auflisten |
| `createService` | POST `/api/v1/environments/{environmentId}/services` | service.manage | ✓ | ✓ | ✓ | ✓ | ✓ | Service anlegen |
| `getService` | GET `/api/v1/services/{serviceId}` | service.read | ✓ | ✓ | ✓ | ✓ | ✓ | Service abrufen |
| `updateService` | PATCH `/api/v1/services/{serviceId}` | service.manage | ✓ | ✓ | ✓ | ✓ | – | Service-Einstellungen ändern |
| `deleteService` | DELETE `/api/v1/services/{serviceId}` | service.manage | ✓ | ✓ | – | ✓ | ✓ | Service löschen (Plan, dann bestätigen) |
| `startService` | POST `/api/v1/services/{serviceId}/start` | service.control | ✓ | ✓ | – | – | ✓ | Service starten |
| `stopService` | POST `/api/v1/services/{serviceId}/stop` | service.control | ✓ | ✓ | – | – | ✓ | Service stoppen |
| `restartService` | POST `/api/v1/services/{serviceId}/restart` | service.control | ✓ | ✓ | – | ✓ | ✓ | Service neu starten |
| `getServiceHealth` | GET `/api/v1/services/{serviceId}/health` | service.read | ✓ | ✓ | – | ✓ | – | Gesundheit des Services |
| `getServiceLogs` | GET `/api/v1/services/{serviceId}/logs` | service.logs | ✓ | ✓ | – | ✓ | ✓ | Logzeilen abrufen |
| `listServiceEnv` | GET `/api/v1/services/{serviceId}/env` | service.env.read | ✓ | ✓ | – | ✓ | ✓ | Umgebungsvariablen auflisten |
| `patchServiceEnv` | PATCH `/api/v1/services/{serviceId}/env` | service.env.write | ✓ | ✓ | – | ✓ | ✓ | Umgebungsvariablen setzen und entfernen |
| `listDeployments` | GET `/api/v1/services/{serviceId}/deployments` | service.read | ✓ | ✓ | ✓ | ✓ | ✓ | Deployment-Historie |
| `createDeployment` | POST `/api/v1/services/{serviceId}/deployments` | service.deploy | ✓ | ✓ | – | ✓ | ✓ | Deployment starten |
| `getDeployment` | GET `/api/v1/services/{serviceId}/deployments/{deploymentId}` | service.read | ✓ | – | – | – | – | Deployment abrufen |
| `rollbackService` | POST `/api/v1/services/{serviceId}/rollback` | service.deploy | ✓ | ✓ | – | ✓ | ✓ | Rollback (Plan, dann bestätigen) |
| `createDatabaseAdminSession` | POST `/api/v1/services/{serviceId}/database/admin-session` | database.admin | ✓ | – | – | ✓ | – | Datenbank im Browser verwalten (phpMyAdmin / Adminer) – kurzlebige Sitzung |
| `deleteDatabaseAdminSession` | DELETE `/api/v1/services/{serviceId}/database/admin-session` | database.admin | ✓ | – | – | ✓ | – | Datenbank-Verwaltungssitzung beenden |
| `rotateDatabasePassword` | POST `/api/v1/services/{serviceId}/database/rotate-password` | service.manage | ✓ | ✓ | – | ✓ | – | Datenbankpasswort erneuern (Plan, dann bestätigen) |

### Domains

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listDomains` | GET `/api/v1/domains` | domain.read | ✓ | ✓ | – | ✓ | ✓ | Domains auflisten |
| `createDomain` | POST `/api/v1/environments/{environmentId}/domains` | domain.manage | ✓ | ✓ | – | ✓ | ✓ | Domain anlegen |
| `getDomain` | GET `/api/v1/domains/{domainId}` | domain.read | ✓ | ✓ | – | ✓ | ✓ | Domain abrufen |
| `updateDomain` | PATCH `/api/v1/domains/{domainId}` | domain.manage | ✓ | ✓ | – | ✓ | – | Domain auf einen Service routen |
| `deleteDomain` | DELETE `/api/v1/domains/{domainId}` | domain.manage | ✓ | ✓ | – | ✓ | ✓ | Domain entfernen (Plan, dann bestätigen) |
| `renameDomain` | POST `/api/v1/domains/{domainId}/rename` | domain.manage | ✓ | ✓ | – | ✓ | ✓ | Domain umbenennen (Hostname ändern; Plan, dann bestätigen) |
| `verifyDomain` | POST `/api/v1/domains/{domainId}/verify` | domain.manage | ✓ | ✓ | – | ✓ | ✓ | Eigentumsnachweis jetzt prüfen (TXT-Eintrag) |
| `issueTemporaryAddress` | POST `/api/v1/services/{serviceId}/temporary-addresses` | domain.manage | ✓ | ✓ | – | ✓ | ✓ | Temporäre Adresse ausstellen (<name>.<Server-Domain>) |
| `extendTemporaryAddress` | POST `/api/v1/domains/{domainId}/extend` | domain.manage | ✓ | ✓ | – | ✓ | – | Ablauf einer temporären Adresse ändern oder aufheben |

### DNS (Zonen, Anbieter, Einträge)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listDnsProviders` | GET `/api/v1/dns/providers` | dns.provider.read | ✓ | ✓ | – | ✓ | – | DNS-Anbieter auflisten (Betreiber) |
| `createDnsProvider` | POST `/api/v1/dns/providers` | dns.provider.manage | ✓ | ✓ | – | ✓ | – | DNS-Anbieter anlegen |
| `getDnsProvider` | GET `/api/v1/dns/providers/{dnsProviderId}` | dns.provider.read | ✓ | ✓ | – | – | – | DNS-Anbieter abrufen |
| `updateDnsProvider` | PATCH `/api/v1/dns/providers/{dnsProviderId}` | dns.provider.manage | ✓ | – | – | – | – | DNS-Anbieter ändern |
| `deleteDnsProvider` | DELETE `/api/v1/dns/providers/{dnsProviderId}` | dns.provider.manage | ✓ | ✓ | – | – | – | DNS-Anbieter entfernen (Plan, dann bestätigen) |
| `testDnsProvider` | POST `/api/v1/dns/providers/{dnsProviderId}/test` | dns.provider.manage | ✓ | ✓ | – | – | – | Zugang des Anbieters prüfen |
| `listDnsZones` | GET `/api/v1/dns/zones` | dns.read | ✓ | ✓ | – | – | ✓ | DNS-Zonen auflisten |
| `createDnsZone` | POST `/api/v1/dns/zones` | dns.manage | ✓ | ✓ | – | ✓ | – | DNS-Zone anlegen |
| `getDnsZone` | GET `/api/v1/dns/zones/{zoneId}` | dns.read | ✓ | ✓ | – | ✓ | – | DNS-Zone abrufen |
| `updateDnsZone` | PATCH `/api/v1/dns/zones/{zoneId}` | dns.manage | ✓ | ✓ | – | – | – | DNS-Zone ändern (DNSSEC, Mail-Verwaltung) |
| `deleteDnsZone` | DELETE `/api/v1/dns/zones/{zoneId}` | dns.manage | ✓ | ✓ | – | – | – | DNS-Zone löschen (Plan, dann bestätigen) |
| `listDnsRecords` | GET `/api/v1/dns/zones/{zoneId}/records` | dns.read | ✓ | ✓ | – | ✓ | ✓ | Einträge einer Zone auflisten |
| `createDnsRecord` | POST `/api/v1/dns/zones/{zoneId}/records` | dns.manage | ✓ | ✓ | – | ✓ | ✓ | Eintrag anlegen |
| `getDnsRecord` | GET `/api/v1/dns/zones/{zoneId}/records/{recordId}` | dns.read | ✓ | – | – | – | – | Eintrag abrufen |
| `updateDnsRecord` | PATCH `/api/v1/dns/zones/{zoneId}/records/{recordId}` | dns.manage | ✓ | ✓ | – | ✓ | – | Eintrag ändern |
| `deleteDnsRecord` | DELETE `/api/v1/dns/zones/{zoneId}/records/{recordId}` | dns.manage | ✓ | ✓ | – | ✓ | ✓ | Eintrag löschen (Plan, dann bestätigen) |
| `applyDnsTemplate` | POST `/api/v1/dns/zones/{zoneId}/apply-template` | dns.manage | ✓ | ✓ | – | ✓ | – | Zonen-Vorlage anwenden (Plan, dann bestätigen) |
| `importDnsZone` | POST `/api/v1/dns/zones/{zoneId}/import` | dns.manage | ✓ | ✓ | – | ✓ | – | Zonendatei importieren (Plan, dann bestätigen) |
| `exportDnsZone` | GET `/api/v1/dns/zones/{zoneId}/export` | dns.read | ✓ | ✓ | – | ✓ | – | Zonendatei exportieren |
| `checkDnsZone` | POST `/api/v1/dns/zones/{zoneId}/check` | dns.manage | ✓ | ✓ | – | ✓ | – | Verbreitung und Delegation prüfen |
| `syncDnsZone` | POST `/api/v1/dns/zones/{zoneId}/sync` | dns.manage | ✓ | ✓ | – | ✓ | – | Zone erneut abgleichen |

### Zertifikate (Let's Encrypt, eigene)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listCertificates` | GET `/api/v1/certificates` | certificate.read | ✓ | ✓ | – | ✓ | – | Zertifikate auflisten |
| `createCertificate` | POST `/api/v1/certificates` | certificate.manage | ✓ | ✓ | – | – | – | Zertifikat beantragen |
| `uploadCustomCertificate` | POST `/api/v1/certificates/custom` | certificate.manage | ✓ | ✓ | – | – | – | Eigenes Zertifikat hochladen |
| `getCertificate` | GET `/api/v1/certificates/{certificateId}` | certificate.read | ✓ | ✓ | – | – | – | Zertifikat abrufen |
| `updateCertificate` | PATCH `/api/v1/certificates/{certificateId}` | certificate.manage | ✓ | – | – | – | – | Zertifikat-Einstellungen ändern |
| `deleteCertificate` | DELETE `/api/v1/certificates/{certificateId}` | certificate.manage | ✓ | ✓ | – | – | – | Zertifikat entfernen (Plan, dann bestätigen) |
| `renewCertificate` | POST `/api/v1/certificates/{certificateId}/renew` | certificate.manage | ✓ | ✓ | – | – | – | Erneuern jetzt anstoßen |

### Mail (Server, Domains, Postfächer, Spam)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listMailServers` | GET `/api/v1/mail/servers` | mailserver.read | ✓ | ✓ | – | – | – | Mail-Server auflisten (Betreiber) |
| `createMailServer` | POST `/api/v1/mail/servers` | mailserver.manage | ✓ | ✓ | – | – | – | Mail-Server anlegen |
| `getMailServer` | GET `/api/v1/mail/servers/{mailServerId}` | mailserver.read | ✓ | ✓ | – | – | – | Mail-Server abrufen |
| `updateMailServer` | PATCH `/api/v1/mail/servers/{mailServerId}` | mailserver.manage | ✓ | ✓ | – | – | – | Mail-Server ändern |
| `deleteMailServer` | DELETE `/api/v1/mail/servers/{mailServerId}` | mailserver.manage | ✓ | ✓ | – | – | – | Mail-Server entfernen (Plan, dann bestätigen) |
| `checkMailServer` | POST `/api/v1/mail/servers/{mailServerId}/check` | mailserver.manage | ✓ | ✓ | – | – | – | Mail-Server prüfen (PTR, Port 25, TLS, Selbsttest) |
| `setMailReplication` | PUT `/api/v1/mail/servers/{mailServerId}/replication` | mailserver.manage | ✓ | ✓ | – | – | – | Replikation zu einem Standby setzen |
| `getMailQueue` | GET `/api/v1/mail/servers/{mailServerId}/queue` | mailserver.read | ✓ | ✓ | – | – | – | Mailwarteschlange und Replikationsstatus |
| `listMailDomains` | GET `/api/v1/mail/domains` | mail.read | ✓ | ✓ | – | ✓ | – | Mail-Domains auflisten |
| `createMailDomain` | POST `/api/v1/mail/domains` | mail.manage | ✓ | ✓ | – | ✓ | – | Mail für eine Domain aktivieren |
| `getMailDomain` | GET `/api/v1/mail/domains/{mailDomainId}` | mail.read | ✓ | ✓ | – | ✓ | – | Mail-Domain abrufen |
| `updateMailDomain` | PATCH `/api/v1/mail/domains/{mailDomainId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Mail-Domain ändern (Sammelpostfach, Limits) |
| `deleteMailDomain` | DELETE `/api/v1/mail/domains/{mailDomainId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Mail für die Domain abschalten (Plan, dann bestätigen) |
| `rotateMailDkim` | POST `/api/v1/mail/domains/{mailDomainId}/dkim/rotate` | mail.manage | ✓ | ✓ | – | ✓ | – | DKIM-Schlüssel rotieren (Plan, dann bestätigen) |
| `getMailClientSetup` | GET `/api/v1/mail/domains/{mailDomainId}/client-setup` | mail.read | ✓ | ✓ | – | ✓ | – | Einrichtungsdaten für Mailprogramme |
| `getMailSpamSettings` | GET `/api/v1/mail/domains/{mailDomainId}/spam` | mail.read | ✓ | – | – | ✓ | – | Spam-Einstellungen lesen |
| `setMailSpamSettings` | PUT `/api/v1/mail/domains/{mailDomainId}/spam` | mail.manage | ✓ | ✓ | – | ✓ | – | Spam-Einstellungen setzen |
| `listMailboxes` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes` | mail.read | ✓ | ✓ | – | ✓ | – | Postfächer auflisten |
| `createMailbox` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes` | mail.manage | ✓ | ✓ | – | ✓ | – | Postfach anlegen |
| `getMailbox` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}` | mail.read | ✓ | ✓ | – | – | – | Postfach abrufen |
| `updateMailbox` | PATCH `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}` | mail.manage | ✓ | – | – | ✓ | – | Postfach ändern |
| `deleteMailbox` | DELETE `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}` | mail.manage | ✓ | – | – | ✓ | – | Postfach löschen (Plan, dann bestätigen) |
| `setMailboxPassword` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/password` | mail.manage | ✓ | ✓ | – | ✓ | – | Passwort setzen oder Einmalpasswort erzeugen |
| `listMailAppPasswords` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords` | mail.read | ✓ | – | – | ✓ | – | App-Passwörter auflisten |
| `createMailAppPassword` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords` | mail.manage | ✓ | – | – | ✓ | – | App-Passwort erzeugen |
| `revokeMailAppPassword` | DELETE `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords/{appPasswordId}` | mail.manage | ✓ | – | – | ✓ | – | App-Passwort widerrufen |
| `getMailAutoresponder` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder` | mail.read | ✓ | – | – | ✓ | – | Abwesenheitsnotiz lesen |
| `setMailAutoresponder` | PUT `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder` | mail.manage | ✓ | – | – | ✓ | – | Abwesenheitsnotiz setzen |
| `listMailAliases` | GET `/api/v1/mail/domains/{mailDomainId}/aliases` | mail.read | ✓ | – | – | ✓ | – | Aliase und Weiterleitungen auflisten |
| `createMailAlias` | POST `/api/v1/mail/domains/{mailDomainId}/aliases` | mail.manage | ✓ | ✓ | – | ✓ | – | Alias oder Weiterleitung anlegen |
| `updateMailAlias` | PATCH `/api/v1/mail/domains/{mailDomainId}/aliases/{aliasId}` | mail.manage | ✓ | – | – | ✓ | – | Alias ändern |
| `deleteMailAlias` | DELETE `/api/v1/mail/domains/{mailDomainId}/aliases/{aliasId}` | mail.manage | ✓ | – | – | ✓ | – | Alias löschen |
| `listMailDeliverability` | GET `/api/v1/mail/deliverability` | mail.read | ✓ | ✓ | – | ✓ | – | Zustellbarkeits-Ampel je Domain |
| `checkMailDeliverability` | POST `/api/v1/mail/domains/{mailDomainId}/deliverability/check` | mail.manage | ✓ | ✓ | – | ✓ | – | Zustellbarkeit jetzt prüfen |
| `getMailPlatformSettings` | GET `/api/v1/mail/settings` | mailserver.read | ✓ | ✓ | – | – | – | Globale Mail-Einstellungen (Betreiber) |
| `updateMailPlatformSettings` | PATCH `/api/v1/mail/settings` | mailserver.manage | ✓ | ✓ | – | – | – | Globale Mail-Einstellungen ändern |
| `listMailQueueMessages` | GET `/api/v1/mail/servers/{mailServerId}/queue/messages` | mailserver.read | ✓ | – | – | – | – | Nachrichten der Mailwarteschlange |
| `actMailQueue` | POST `/api/v1/mail/servers/{mailServerId}/queue/actions` | mailserver.manage | ✓ | – | – | – | – | Aktion auf der Mailwarteschlange |
| `getMailServerSpamStats` | GET `/api/v1/mail/servers/{mailServerId}/spam/stats` | mailserver.read | ✓ | ✓ | – | – | – | Spam- und Virenstatistik eines Mail-Servers |
| `getMailSpamStats` | GET `/api/v1/mail/domains/{mailDomainId}/spam/stats` | mail.read | ✓ | – | – | ✓ | – | Spam- und Virenstatistik einer Domain |
| `listMailQuarantine` | GET `/api/v1/mail/domains/{mailDomainId}/quarantine` | mail.read | ✓ | – | – | ✓ | – | Quarantäne einer Domain |
| `releaseMailQuarantine` | POST `/api/v1/mail/domains/{mailDomainId}/quarantine/{quarantineId}/release` | mail.manage | ✓ | – | – | ✓ | – | Nachricht aus der Quarantäne freigeben |
| `deleteMailQuarantine` | DELETE `/api/v1/mail/domains/{mailDomainId}/quarantine/{quarantineId}` | mail.manage | ✓ | – | – | ✓ | – | Nachricht aus der Quarantäne löschen |
| `getMailForward` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/forward` | mail.read | ✓ | – | – | ✓ | – | Weiterleitung des Postfachs lesen |
| `setMailForward` | PUT `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/forward` | mail.manage | ✓ | – | – | ✓ | – | Weiterleitung des Postfachs setzen |
| `createMailWebmailSession` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/webmail-session` | mail.manage | ✓ | – | – | ✓ | – | Webmail öffnen (Einmal-Anmeldung) |
| `getMailGroupwareSetup` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/groupware` | mail.read | ✓ | – | – | ✓ | – | Kalender und Kontakte: Daten für Handy und Thunderbird |

### Sicherungen & Wiederherstellen

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listBackups` | GET `/api/v1/backups` | backup.read | ✓ | ✓ | – | ✓ | ✓ | Sicherungen auflisten |
| `createBackup` | POST `/api/v1/environments/{environmentId}/backups` | backup.manage | ✓ | ✓ | ✓ | ✓ | ✓ | Sicherung anlegen |
| `getBackup` | GET `/api/v1/backups/{backupId}` | backup.read | ✓ | ✓ | ✓ | – | – | Sicherung abrufen |
| `deleteBackup` | DELETE `/api/v1/backups/{backupId}` | backup.manage | ✓ | ✓ | – | ✓ | ✓ | Sicherung löschen (Plan, dann bestätigen) |
| `restoreBackup` | POST `/api/v1/backups/{backupId}/restore` | backup.manage | ✓ | ✓ | ✓ | ✓ | ✓ | Sicherung wiederherstellen (Plan, dann bestätigen) |
| `testBackupRestore` | POST `/api/v1/backups/{backupId}/restore-test` | backup.manage | ✓ | ✓ | – | ✓ | – | Restore-Test starten |
| `downloadBackup` | POST `/api/v1/backups/{backupId}/download` | backup.manage | 501 | – | – | – | – | Sicherung herunterladen (Link erzeugen) |
| `listBackupFiles` | GET `/api/v1/backups/{backupId}/files` | backup.manage | ✓ | ✓ | – | – | – | Dateien einer Sicherung durchsuchen |
| `listRestoreTests` | GET `/api/v1/restore-tests` | backup.read | ✓ | ✓ | – | – | – | Restore-Tests und Ergebnisse |

### Sicherungsziele & Richtlinien (restic, 3-2-1)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listBackupTargets` | GET `/api/v1/system/backup-targets` | backuptarget.read | ✓ | ✓ | – | – | ✓ | Sicherungsziele (Betreiber) |
| `createBackupTarget` | POST `/api/v1/system/backup-targets` | backuptarget.manage | ✓ | ✓ | – | – | – | Sicherungsziel anlegen |
| `getBackupTarget` | GET `/api/v1/system/backup-targets/{backupTargetId}` | backuptarget.read | ✓ | ✓ | – | – | – | Sicherungsziel abrufen |
| `updateBackupTarget` | PATCH `/api/v1/system/backup-targets/{backupTargetId}` | backuptarget.manage | ✓ | ✓ | – | – | – | Sicherungsziel ändern |
| `deleteBackupTarget` | DELETE `/api/v1/system/backup-targets/{backupTargetId}` | backuptarget.manage | ✓ | ✓ | – | – | – | Sicherungsziel entfernen (Plan, dann bestätigen) |
| `testBackupTarget` | POST `/api/v1/system/backup-targets/{backupTargetId}/test` | backuptarget.manage | ✓ | ✓ | – | – | – | Sicherungsziel prüfen |
| `getResticRepository` | GET `/api/v1/system/backup-targets/{backupTargetId}/repository` | backuptarget.read | ✓ | ✓ | – | – | – | restic-Repository: Zustand |
| `checkResticRepository` | POST `/api/v1/system/backup-targets/{backupTargetId}/repository/check` | backuptarget.manage | ✓ | ✓ | – | – | – | restic-Repository prüfen |
| `getStorageOverview` | GET `/api/v1/storage/overview` | backuptarget.read | ✓ | ✓ | – | – | – | Speicher-Übersicht der Sicherungen (Betreiber) |
| `listBackupPolicies` | GET `/api/v1/backup-policies` | backup.read | ✓ | – | – | – | ✓ | Sicherungsrichtlinien |
| `createBackupPolicy` | POST `/api/v1/backup-policies` | backup.manage | ✓ | ✓ | – | – | ✓ | Sicherungsrichtlinie anlegen |
| `listAvailableBackupTargets` | GET `/api/v1/backup-policies/available-targets` | backup.read | ✓ | ✓ | – | – | ✓ | Ziele, die ich wählen darf |
| `getBackupPolicy` | GET `/api/v1/backup-policies/{backupPolicyId}` | backup.read | ✓ | ✓ | – | – | – | Sicherungsrichtlinie abrufen |
| `updateBackupPolicy` | PATCH `/api/v1/backup-policies/{backupPolicyId}` | backup.manage | ✓ | ✓ | – | – | – | Sicherungsrichtlinie ändern |
| `deleteBackupPolicy` | DELETE `/api/v1/backup-policies/{backupPolicyId}` | backup.manage | ✓ | – | – | – | ✓ | Sicherungsrichtlinie löschen (Plan, dann bestätigen) |
| `previewBackupRetention` | POST `/api/v1/backup-policies/{backupPolicyId}/retention-preview` | backup.read | ✓ | ✓ | – | – | – | Aufbewahrung: Vorschau |
| `runBackupPolicy` | POST `/api/v1/backup-policies/{backupPolicyId}/run` | backup.manage | ✓ | ✓ | – | – | ✓ | Richtlinie jetzt ausführen |
| `runBackupPolicyRestoreTest` | POST `/api/v1/backup-policies/{backupPolicyId}/restore-test` | backup.manage | ✓ | ✓ | – | – | – | Wiederherstellungstest jetzt ausführen |
| `listBackupRuns` | GET `/api/v1/backup-runs` | backup.read | ✓ | ✓ | – | – | – | Sicherungsläufe (Verlauf) |
| `getBackupRun` | GET `/api/v1/backup-runs/{backupRunId}` | backup.read | ✓ | ✓ | – | – | – | Sicherungslauf abrufen |

### Server (Nodes) & Zellen

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listServerDomains` | GET `/api/v1/server-domains` | domain.read | ✓ | ✓ | – | ✓ | – | Server-Domains, die der Aufrufer für temporäre Adressen nutzen darf |
| `getServerDomain` | GET `/api/v1/server-domains/{serverDomainId}` | system.read | ✓ | ✓ | – | ✓ | – | Server-Domain abrufen |
| `updateServerDomain` | PATCH `/api/v1/server-domains/{serverDomainId}` | node.manage | ✓ | ✓ | – | ✓ | – | Server-Domain einstellen (Standard, für Kunden freigeben) |
| `disconnectServerDomain` | DELETE `/api/v1/server-domains/{serverDomainId}` | node.manage | ✓ | ✓ | – | ✓ | – | Server-Domain trennen (Plan, dann bestätigen) |
| `checkServerDomain` | POST `/api/v1/server-domains/{serverDomainId}/check` | node.manage | ✓ | ✓ | – | ✓ | – | Gesundheitsprüfung jetzt (Platzhalter-Eintrag und Zertifikat) |
| `listNodeServerDomains` | GET `/api/v1/system/nodes/{nodeId}/domains` | system.read | ✓ | – | – | ✓ | – | Mit dem Server verbundene Domains |
| `connectServerDomain` | POST `/api/v1/system/nodes/{nodeId}/domains` | node.manage | ✓ | – | – | ✓ | – | Domain mit dem Server verbinden (Plan, dann bestätigen) |
| `registerNode` | POST `/api/v1/nodes/register` | public | ✓ | ✓ | – | – | – | Worker-Node registrieren (Einmal-Token) |
| `listNodes` | GET `/api/v1/system/nodes` | system.read | ✓ | ✓ | – | ✓ | ✓ | Nodes auflisten |
| `listJoinTokens` | GET `/api/v1/system/nodes/join-tokens` | node.manage | ✓ | ✓ | – | – | – | Join-Tokens auflisten |
| `createJoinToken` | POST `/api/v1/system/nodes/join-tokens` | node.manage | ✓ | ✓ | – | – | – | Join-Token erzeugen |
| `revokeJoinToken` | DELETE `/api/v1/system/nodes/join-tokens/{joinTokenId}` | node.manage | ✓ | ✓ | – | – | – | Join-Token widerrufen |
| `getNode` | GET `/api/v1/system/nodes/{nodeId}` | system.read | ✓ | ✓ | – | ✓ | – | Node abrufen |
| `updateNode` | PATCH `/api/v1/system/nodes/{nodeId}` | node.manage | ✓ | ✓ | – | – | – | Node umbenennen oder Rollen ändern |
| `removeNode` | DELETE `/api/v1/system/nodes/{nodeId}` | node.manage | ✓ | ✓ | – | – | – | Node entfernen (Plan, dann bestätigen) |
| `getNodeCapacity` | GET `/api/v1/system/nodes/{nodeId}/capacity` | system.read | ✓ | ✓ | – | ✓ | – | Kapazität eines Nodes (Zuteilung und Nutzung) |
| `previewCapacity` | POST `/api/v1/capacity/preview` | subscription.limits \| project.manage \| project.move \| subscription.create \| project.create (je nach change) | ✓ | ✓ | – | – | – | Was-wäre-wenn: Kapazitätsvorschau für eine Änderung |
| `drainNode` | POST `/api/v1/system/nodes/{nodeId}/drain` | node.manage | ✓ | ✓ | – | – | – | Node leeren (Plan, dann bestätigen) |
| `listCells` | GET `/api/v1/system/cells` | system.read | ✓ | ✓ | – | – | ✓ | Zellen mit Soll/Ist |

### Sicherheit: Regeln, Befunde, Ausnahmen, Beweise

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getSecurityOverview` | GET `/api/v1/security/overview` | security.read | ✓ | ✓ | – | ✓ | – | Sicherheitsübersicht |
| `listSecurityRules` | GET `/api/v1/security/rules` | security.read | ✓ | ✓ | – | ✓ | – | Feste Regeln (Katalog) |
| `setSecurityRuleMode` | PUT `/api/v1/security/rules/{ruleId}/mode` | security.rules.manage | ✓ | ✓ | – | ✓ | – | Modus einer Regel für einen Bereich setzen |
| `listPolicyExceptions` | GET `/api/v1/system/policy-exceptions` | security.exceptions.manage | ✓ | ✓ | – | ✓ | – | Ausnahmen von Regeln |
| `createPolicyException` | POST `/api/v1/system/policy-exceptions` | security.exceptions.manage | ✓ | ✓ | – | ✓ | – | Ausnahme anlegen (Plan, dann bestätigen) |
| `getPolicyException` | GET `/api/v1/system/policy-exceptions/{exceptionId}` | security.exceptions.manage | ✓ | ✓ | – | – | – | Ausnahme abrufen |
| `revokePolicyException` | DELETE `/api/v1/system/policy-exceptions/{exceptionId}` | security.exceptions.manage | ✓ | ✓ | – | ✓ | – | Ausnahme widerrufen (Plan, dann bestätigen) |
| `listSecurityFindings` | GET `/api/v1/security/findings` | security.read | ✓ | ✓ | – | ✓ | – | Befunde auflisten |
| `getSecurityFinding` | GET `/api/v1/security/findings/{findingId}` | security.read | ✓ | ✓ | – | ✓ | – | Befund abrufen |
| `acknowledgeFinding` | POST `/api/v1/security/findings/{findingId}/acknowledge` | security.manage | ✓ | ✓ | – | ✓ | – | Befund zur Kenntnis nehmen |
| `resolveFinding` | POST `/api/v1/security/findings/{findingId}/resolve` | security.manage | ✓ | ✓ | – | ✓ | – | Befund als erledigt markieren |
| `remediateFinding` | POST `/api/v1/security/findings/{findingId}/remediate` | security.manage | ✓ | ✓ | – | ✓ | – | Geführte Behebung (Plan, dann bestätigen) |
| `listEvidence` | GET `/api/v1/security/evidence` | security.evidence.read | ✓ | ✓ | – | ✓ | – | Beweise auflisten (nur Metadaten) |
| `downloadEvidence` | POST `/api/v1/security/evidence/{evidenceId}/download` | security.evidence.read | 501 | – | – | ✓ | – | Beweis herunterladen (Link erzeugen) |
| `getThreatMap` | GET `/api/v1/security/threat-map` | security.read | 501 | – | – | ✓ | – | Bedrohungskarte (aggregiert) |
| `getThreatOrigin` | GET `/api/v1/security/threat-map/origins/{originId}` | security.read | 501 | – | – | – | – | Herkunft: Einzelheiten |
| `getSecurityIp` | GET `/api/v1/security/ip/{ip}` | security.ip.read | 501 | – | – | – | – | IP-Detailansicht (Betreiber) |
| `streamSecurityLive` | GET `/api/v1/security/live` | security.read | 501 | – | – | – | – | Live-Strom der Sicherheitsereignisse (SSE) |
| `createSituationReport` | POST `/api/v1/security/situation-report` | security.read | 501 | – | – | – | – | KI-Lagebericht |
| `listSecurityAnomalies` | GET `/api/v1/security/anomalies` | security.read | 501 | – | – | ✓ | – | Auffälligkeiten |

### Sicherheit: Quarantäne

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `quarantineProject` | POST `/api/v1/projects/{projectId}/quarantine` | security.quarantine | ✓ | ✓ | – | ✓ | – | Projekt in Quarantäne (Plan, dann bestätigen) |
| `releaseProjectQuarantine` | POST `/api/v1/projects/{projectId}/quarantine/release` | security.quarantine.release | ✓ | ✓ | – | ✓ | – | Quarantäne aufheben (Plan, dann bestätigen) |
| `quarantineSubscription` | POST `/api/v1/subscriptions/{subscriptionId}/quarantine` | security.quarantine | ✓ | – | – | ✓ | – | Abonnement in Quarantäne (Plan, dann bestätigen) |
| `releaseSubscriptionQuarantine` | POST `/api/v1/subscriptions/{subscriptionId}/quarantine/release` | security.quarantine.release | ✓ | – | – | ✓ | – | Quarantäne aufheben (Plan, dann bestätigen) |
| `quarantineNode` | POST `/api/v1/system/nodes/{nodeId}/quarantine` | security.quarantine | ✓ | ✓ | – | ✓ | – | Node isolieren (Plan, dann bestätigen) |
| `releaseNodeQuarantine` | POST `/api/v1/system/nodes/{nodeId}/quarantine/release` | security.quarantine.release | ✓ | ✓ | – | ✓ | – | Node-Isolation aufheben (Plan, dann bestätigen) |
| `listQuarantines` | GET `/api/v1/security/quarantines` | security.read | ✓ | ✓ | – | ✓ | – | Quarantänen auflisten |
| `getQuarantine` | GET `/api/v1/security/quarantines/{quarantineId}` | security.read | ✓ | ✓ | – | ✓ | – | Quarantäne abrufen |
| `decideQuarantineRelease` | POST `/api/v1/security/quarantines/{quarantineId}/decision` | security.quarantine.release | ✓ | ✓ | – | ✓ | – | Freigabe der Wiederherstellung entscheiden |

### Sicherheit: Support-Zugriff & „Als Kunde ansehen“

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listSupportAccessGrants` | GET `/api/v1/subscriptions/{subscriptionId}/support-access` | support.access.manage | ✓ | ✓ | – | ✓ | – | Support-Freigaben des Abonnements |
| `createSupportAccessGrant` | POST `/api/v1/subscriptions/{subscriptionId}/support-access` | support.access.manage | ✓ | ✓ | – | ✓ | – | Support-Zugriff auf Kundeninhalte freigeben |
| `approveSupportAccessGrant` | POST `/api/v1/subscriptions/{subscriptionId}/support-access/{grantId}/approve` | support.access.manage | ✓ | ✓ | – | ✓ | – | Von Betreiber beantragte Freigabe bestätigen |
| `revokeSupportAccessGrant` | DELETE `/api/v1/subscriptions/{subscriptionId}/support-access/{grantId}` | support.access.manage | ✓ | ✓ | – | ✓ | – | Support-Freigabe widerrufen |
| `listImpersonations` | GET `/api/v1/impersonations` | support.impersonate | ✓ | ✓ | – | – | – | Impersonationen auflisten (Betreiber) |
| `createImpersonation` | POST `/api/v1/impersonations` | support.impersonate | ✓ | ✓ | – | – | – | Als Kunde ansehen starten |
| `getCurrentImpersonation` | GET `/api/v1/impersonations/current` | authenticated | ✓ | ✓ | – | – | – | Laufende Impersonation (mit dem Impersonationstoken aufrufen) |
| `endImpersonation` | DELETE `/api/v1/impersonations/{impersonationId}` | authenticated | ✓ | ✓ | – | – | – | Impersonation beenden |

### Audit (manipulationssicheres Protokoll)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listAudit` | GET `/api/v1/system/audit` | system.read | ✓ | ✓ | – | ✓ | ✓ | Audit-Log |
| `verifyAudit` | GET `/api/v1/system/audit/verify` | system.read | ✓ | ✓ | – | ✓ | – | Prüfsummen-Kette prüfen |
| `listAuditCheckpoints` | GET `/api/v1/system/audit/checkpoints` | system.read | ✓ | ✓ | – | ✓ | – | Signierte Prüfpunkte |
| `getAuditExport` | GET `/api/v1/system/audit/export` | system.read | ✓ | ✓ | – | ✓ | – | Audit-Kopie außerhalb des Servers |
| `setAuditExport` | PUT `/api/v1/system/audit/export` | audit.manage | ✓ | ✓ | – | ✓ | – | Ziel der Audit-Kopie setzen |
| `testAuditExport` | POST `/api/v1/system/audit/export/test` | audit.manage | ✓ | ✓ | – | ✓ | – | Audit-Ziel prüfen |
| `listSubscriptionAudit` | GET `/api/v1/subscriptions/{subscriptionId}/audit` | subscription.audit.read | ✓ | ✓ | – | – | – | Audit des eigenen Abonnements |

### Sicherheitsstack: WAF

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getSiteWaf` | GET `/api/v1/sites/{domainId}/waf` | waf.read | ✓ | ✓ | – | – | – | WAF-Einstellungen einer Website |
| `updateSiteWaf` | PATCH `/api/v1/sites/{domainId}/waf` | waf.manage | ✓ | ✓ | – | – | – | WAF-Einstellungen einer Website ändern |
| `listWafExclusions` | GET `/api/v1/sites/{domainId}/waf/exclusions` | waf.read | ✓ | – | – | – | – | Regel-Ausnahmen einer Website |
| `createWafExclusion` | POST `/api/v1/sites/{domainId}/waf/exclusions` | waf.manage | ✓ | ✓ | – | – | – | Regel-Ausnahme anlegen |
| `updateWafExclusion` | PATCH `/api/v1/sites/{domainId}/waf/exclusions/{exclusionId}` | waf.manage | ✓ | ✓ | – | – | – | Regel-Ausnahme ändern |
| `deleteWafExclusion` | DELETE `/api/v1/sites/{domainId}/waf/exclusions/{exclusionId}` | waf.manage | ✓ | – | – | – | – | Regel-Ausnahme entfernen |
| `getSystemWaf` | GET `/api/v1/system/waf` | waf.system.read | ✓ | ✓ | – | – | – | WAF-Standards (Betreiber) |
| `updateSystemWaf` | PATCH `/api/v1/system/waf` | waf.system.manage | ✓ | ✓ | – | – | – | WAF-Standards ändern (Betreiber) |
| `listWafCustomRules` | GET `/api/v1/system/waf/rules` | waf.system.read | ✓ | ✓ | – | – | – | Eigene WAF-Regeln (Betreiber) |
| `createWafCustomRule` | POST `/api/v1/system/waf/rules` | waf.system.manage | ✓ | ✓ | – | – | – | Eigene WAF-Regel anlegen (Entwurf) |
| `validateWafCustomRule` | POST `/api/v1/system/waf/rules/validate` | waf.system.manage | ✓ | ✓ | – | – | – | SecLang prüfen |
| `dryRunWafCustomRule` | POST `/api/v1/system/waf/rules/dry-run` | waf.system.manage | ✓ | ✓ | – | – | – | Regel gegen Beispielanfragen testen |
| `getWafCustomRule` | GET `/api/v1/system/waf/rules/{wafRuleId}` | waf.system.read | ✓ | ✓ | – | – | – | Eigene WAF-Regel abrufen |
| `updateWafCustomRule` | PATCH `/api/v1/system/waf/rules/{wafRuleId}` | waf.system.manage | ✓ | ✓ | – | – | – | Eigene WAF-Regel ändern |
| `deleteWafCustomRule` | DELETE `/api/v1/system/waf/rules/{wafRuleId}` | waf.system.manage | ✓ | ✓ | – | – | – | Eigene WAF-Regel löschen (Plan, dann bestätigen) |
| `activateWafCustomRule` | POST `/api/v1/system/waf/rules/{wafRuleId}/activate` | waf.system.manage | ✓ | ✓ | – | – | – | Eigene WAF-Regel aktivieren (Plan, dann bestätigen) |
| `deactivateWafCustomRule` | POST `/api/v1/system/waf/rules/{wafRuleId}/deactivate` | waf.system.manage | ✓ | ✓ | – | – | – | Eigene WAF-Regel deaktivieren |
| `listWafRuleCatalog` | GET `/api/v1/waf/rule-catalog` | waf.read | ✓ | ✓ | – | – | – | CRS-Regeln nachschlagen |
| `listWafEvents` | GET `/api/v1/waf/events` | waf.read | ✓ | ✓ | – | – | – | Abgewehrte und erkannte Anfragen |
| `getWafSummary` | GET `/api/v1/waf/events/summary` | waf.read | ✓ | ✓ | – | – | – | WAF-Zusammenfassung und Kennzahlen |

### Sicherheitsstack: Einbruchsabwehr (CrowdSec/Fail2Ban)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getIntrusionPrevention` | GET `/api/v1/system/intrusion-prevention` | ips.read | ✓ | – | – | – | – | Einbruchsabwehr: Einstellungen |
| `updateIntrusionPrevention` | PATCH `/api/v1/system/intrusion-prevention` | ips.manage | ✓ | – | – | – | – | Einbruchsabwehr: Einstellungen ändern |
| `switchIntrusionPreventionEngine` | POST `/api/v1/system/intrusion-prevention/engine` | ips.manage | ✓ | – | – | – | – | Engine wechseln (Plan, dann bestätigen) |
| `getIntrusionPreventionStatus` | GET `/api/v1/system/intrusion-prevention/status` | ips.read | ✓ | – | – | – | – | Einbruchsabwehr: Zustand je Node |
| `listIpsScenarios` | GET `/api/v1/system/intrusion-prevention/scenarios` | ips.read | ✓ | – | – | – | – | Szenarien bzw. Jails |
| `updateIpsScenario` | PATCH `/api/v1/system/intrusion-prevention/scenarios/{scenarioId}` | ips.manage | ✓ | – | – | – | – | Szenario bzw. Jail ändern |
| `listIpsDecisions` | GET `/api/v1/system/intrusion-prevention/decisions` | ips.read | ✓ | – | – | – | – | Sperren (Entscheidungen) |
| `createIpsDecision` | POST `/api/v1/system/intrusion-prevention/decisions` | ips.manage | ✓ | – | – | – | – | Manuell sperren |
| `deleteIpsDecision` | DELETE `/api/v1/system/intrusion-prevention/decisions/{decisionId}` | ips.manage | ✓ | – | – | – | – | Sperre aufheben |
| `getIpsStats` | GET `/api/v1/system/intrusion-prevention/stats` | ips.read | ✓ | – | – | – | – | Einbruchsabwehr: Kennzahlen |
| `listIpsAllowlist` | GET `/api/v1/system/intrusion-prevention/allowlist` | ips.read | ✓ | – | – | – | – | Vertrauenswürdige Adressen (Erlaubnisliste) |
| `createIpsAllowlistEntry` | POST `/api/v1/system/intrusion-prevention/allowlist` | ips.manage | ✓ | – | – | – | – | Adresse vertrauen (Erlaubnisliste) |
| `deleteIpsAllowlistEntry` | DELETE `/api/v1/system/intrusion-prevention/allowlist/{ipsAllowlistId}` | ips.manage | ✓ | – | – | – | – | Vertrauen entziehen |
| `trustIpsDecision` | POST `/api/v1/system/intrusion-prevention/decisions/{decisionId}/trust` | ips.manage | ✓ | – | – | – | – | Gesperrte Adresse vertrauen |

### Sicherheitsstack: Schadsoftware-Scan

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `downloadMalwareExport` | GET `/api/v1/malware/exports/{exportToken}` | malware.read | ✓ | – | – | – | – | Berichtsexport herunterladen |
| `getMalwareOverview` | GET `/api/v1/malware/overview` | malware.read | ✓ | ✓ | – | – | – | Schadsoftware: Übersicht |
| `listMalwareScans` | GET `/api/v1/malware/scans` | malware.read | ✓ | ✓ | – | – | – | Scans auflisten |
| `createMalwareScan` | POST `/api/v1/malware/scans` | malware.scan | ✓ | ✓ | – | – | – | Scan starten (bei Quarantäne: Plan, dann bestätigen) |
| `getMalwareScan` | GET `/api/v1/malware/scans/{scanId}` | malware.read | ✓ | ✓ | – | – | – | Scan abrufen |
| `cancelMalwareScan` | POST `/api/v1/malware/scans/{scanId}/cancel` | malware.scan | ✓ | ✓ | – | – | – | Scan abbrechen |
| `getMalwareScanReport` | GET `/api/v1/malware/scans/{scanId}/report` | malware.read | ✓ | ✓ | – | – | – | Scan-Bericht mit Messwerten |
| `listMalwareScanFindings` | GET `/api/v1/malware/scans/{scanId}/findings` | malware.read | ✓ | ✓ | – | – | – | Funde eines Scans |
| `exportMalwareScanReport` | POST `/api/v1/malware/scans/{scanId}/report/export` | malware.read | ✓ | – | – | – | – | Bericht exportieren (Link erzeugen) |
| `listMalwareSchedules` | GET `/api/v1/malware/schedules` | malware.read | ✓ | – | – | – | – | Geplante Scans |
| `createMalwareSchedule` | POST `/api/v1/malware/schedules` | malware.manage | ✓ | – | – | – | – | Scan planen |
| `getMalwareSchedule` | GET `/api/v1/malware/schedules/{scheduleId}` | malware.read | ✓ | – | – | – | – | Geplanten Scan abrufen |
| `updateMalwareSchedule` | PATCH `/api/v1/malware/schedules/{scheduleId}` | malware.manage | ✓ | – | – | – | – | Geplanten Scan ändern |
| `deleteMalwareSchedule` | DELETE `/api/v1/malware/schedules/{scheduleId}` | malware.manage | ✓ | – | – | – | – | Geplanten Scan löschen |
| `runMalwareSchedule` | POST `/api/v1/malware/schedules/{scheduleId}/run` | malware.scan | ✓ | – | – | – | – | Geplanten Scan jetzt ausführen |
| `listMalwareQuarantine` | GET `/api/v1/malware/quarantine` | malware.read | ✓ | ✓ | – | – | – | Isolierte Dateien |
| `getMalwareQuarantineFile` | GET `/api/v1/malware/quarantine/{quarantineFileId}` | malware.read | ✓ | ✓ | – | – | – | Isolierte Datei abrufen |
| `deleteMalwareQuarantineFile` | DELETE `/api/v1/malware/quarantine/{quarantineFileId}` | malware.quarantine.manage | ✓ | ✓ | – | – | – | Isolierte Datei endgültig löschen (Plan, dann bestätigen) |
| `restoreMalwareQuarantineFile` | POST `/api/v1/malware/quarantine/{quarantineFileId}/restore` | malware.quarantine.manage | ✓ | ✓ | – | – | – | Isolierte Datei zurückholen (Plan, dann bestätigen) |
| `listMalwareAllowlist` | GET `/api/v1/malware/allowlist` | malware.read | ✓ | ✓ | – | – | – | Erlaubnisliste gegen Fehlalarme |
| `createMalwareAllowlistEntry` | POST `/api/v1/malware/allowlist` | malware.manage | ✓ | ✓ | – | – | – | Eintrag in die Erlaubnisliste |
| `deleteMalwareAllowlistEntry` | DELETE `/api/v1/malware/allowlist/{allowlistId}` | malware.manage | ✓ | ✓ | – | – | – | Erlaubnisliste: Eintrag entfernen |
| `getSystemMalware` | GET `/api/v1/system/malware` | malware.system.read | ✓ | ✓ | – | – | – | Schadsoftware-Scan: Einstellungen (Betreiber) |
| `updateSystemMalware` | PATCH `/api/v1/system/malware` | malware.system.manage | ✓ | ✓ | – | – | – | Schadsoftware-Scan: Einstellungen ändern (Betreiber) |
| `getMalwareEngineStatus` | GET `/api/v1/system/malware/status` | malware.system.read | ✓ | ✓ | – | – | – | Scanner: Zustand und Messwerte je Node |
| `updateMalwareSignatures` | POST `/api/v1/system/malware/signatures/update` | malware.system.manage | ✓ | ✓ | – | – | – | Signaturen jetzt aktualisieren |

### Sicherheitsstack: Schwachstellen (CVE)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getVulnerabilitySummary` | GET `/api/v1/vulnerabilities/summary` | vulnerability.read | 501 | – | – | – | – | Schwachstellen: Übersicht |
| `listVulnerabilities` | GET `/api/v1/vulnerabilities` | vulnerability.read | 501 | – | – | ✓ | – | Schwachstellen (je CVE zusammengefasst) |
| `getVulnerability` | GET `/api/v1/vulnerabilities/{cveId}` | vulnerability.read | 501 | – | – | – | – | Schwachstelle abrufen |
| `listVulnerabilityAffected` | GET `/api/v1/vulnerabilities/{cveId}/affected` | vulnerability.read | 501 | – | – | – | – | Betroffene Ressourcen einer Schwachstelle |
| `setVulnerabilityMitigation` | PUT `/api/v1/vulnerabilities/{cveId}/mitigation` | vulnerability.manage | 501 | – | – | – | – | Als abgeschwächt markieren |
| `acceptVulnerabilityRisk` | POST `/api/v1/vulnerabilities/{cveId}/accept-risk` | vulnerability.accept | 501 | – | – | – | – | Risiko übernehmen (Plan, dann bestätigen) |
| `getVulnerabilityFeeds` | GET `/api/v1/system/vulnerability-feeds` | vulnerability.feed.read | 501 | – | – | – | – | Schwachstellen-Quellen und Zeitplan |
| `updateVulnerabilityFeeds` | PATCH `/api/v1/system/vulnerability-feeds` | vulnerability.feed.manage | 501 | – | – | – | – | Schwachstellen-Quellen ändern |
| `syncVulnerabilityFeeds` | POST `/api/v1/system/vulnerability-feeds/sync` | vulnerability.feed.manage | 501 | – | – | – | – | Quellen jetzt abgleichen |
| `getMyVulnerabilityDigest` | GET `/api/v1/me/vulnerability-digest` | vulnerability.read | 501 | – | – | – | – | Eigener Schwachstellen-Digest |
| `setMyVulnerabilityDigest` | PUT `/api/v1/me/vulnerability-digest` | vulnerability.read | 501 | – | – | – | – | Eigenen Schwachstellen-Digest setzen |

### WordPress-Toolkit

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listWordpressInstalls` | GET `/api/v1/environments/{environmentId}/wordpress` | wordpress.read | 501 | – | – | – | – | Erkannte WordPress-Installationen |
| `installWordpress` | POST `/api/v1/environments/{environmentId}/wordpress` | wordpress.manage | 501 | – | – | – | – | WordPress aus der Store-Vorlage installieren (Plan, dann bestätigen) |
| `scanWordpress` | POST `/api/v1/environments/{environmentId}/wordpress/scan` | wordpress.read | 501 | – | – | – | – | WordPress-Bestand neu erfassen |
| `getWordpressInstall` | GET `/api/v1/environments/{environmentId}/wordpress/{installId}` | wordpress.read | 501 | – | – | – | – | WordPress-Installation abrufen |
| `updateWordpress` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/updates` | wordpress.manage | 501 | – | – | – | – | WordPress aktualisieren (Plan, dann bestätigen) |
| `updateWordpressPlugin` | PATCH `/api/v1/environments/{environmentId}/wordpress/{installId}/plugins/{pluginSlug}` | wordpress.manage | 501 | – | – | – | – | Plugin aktivieren oder deaktivieren |
| `cloneWordpressToStaging` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/clone-to-staging` | wordpress.manage | 501 | – | – | – | – | Nach Staging klonen (Plan, dann bestätigen) |
| `setWordpressMaintenance` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/maintenance` | wordpress.manage | 501 | – | – | – | – | Wartungsmodus ein- oder ausschalten |
| `resetWordpressAdminPassword` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/reset-admin-password` | wordpress.manage | 501 | – | – | – | – | Administrator-Passwort zurücksetzen (einmalig) |
| `searchReplaceWordpress` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/search-replace` | wordpress.manage | 501 | – | – | – | – | Suchen und Ersetzen in der Datenbank (Plan, dann bestätigen) |
| `applyWordpressHardening` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/hardening` | wordpress.manage | 501 | – | – | – | – | Härtung anwenden (Plan, dann bestätigen) |

### Updates & Wartung (Plattform)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getUpdateStatus` | GET `/api/v1/system/updates` | system.read | ✓ | ✓ | – | – | ✓ | Update-Status |
| `checkUpdates` | POST `/api/v1/system/updates/check` | system.update | ✓ | ✓ | – | – | ✓ | Update-Feed jetzt prüfen |
| `setUpdateChannel` | PUT `/api/v1/system/updates/channel` | system.update | ✓ | ✓ | – | – | ✓ | Update-Kanal wechseln |
| `applyUpdate` | POST `/api/v1/system/updates/apply` | system.update | ✓ | ✓ | – | – | ✓ | Update einspielen (Plan, dann bestätigen) |
| `postponeUpdates` | POST `/api/v1/system/updates/postpone` | system.update | ✓ | ✓ | – | – | ✓ | Automatische Updates verschieben |
| `cancelUpdatePostponement` | DELETE `/api/v1/system/updates/postpone` | system.update | ✓ | ✓ | – | – | ✓ | Verschiebung aufheben |
| `getTopology` | GET `/api/v1/system/topology` | system.read | ✓ | ✓ | – | ✓ | – | Topologie für die Weltübersicht (Betreiber) |
| `getMaintenance` | GET `/api/v1/system/maintenance` | system.read | ✓ | ✓ | – | – | – | Wartungsfenster und Auto-Update-Einstellung |
| `setMaintenance` | PUT `/api/v1/system/maintenance` | system.update | ✓ | ✓ | – | – | – | Wartungsfenster setzen |
| `getIngress` | GET `/api/v1/system/ingress` | ingress.read | ✓ | ✓ | – | – | – | Ingress: Tunnel oder direkt |
| `updateIngress` | PUT `/api/v1/system/ingress` | ingress.manage | ✓ | ✓ | – | – | – | Ingress einstellen |
| `testIngress` | POST `/api/v1/system/ingress/test` | ingress.manage | ✓ | ✓ | – | – | – | Ingress prüfen |

### Software-Update-Center (Bestand, Richtlinien)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listSoftwareInventory` | GET `/api/v1/system/software` | system.read | 501 | – | – | – | – | Software-Bestand der Plattform (Betreiber) |
| `checkSoftwareUpdates` | POST `/api/v1/system/software/check` | system.update | 501 | – | – | – | – | Store- und Update-Feed jetzt prüfen |
| `listSoftwareUpdates` | GET `/api/v1/software/updates` | software.read | 501 | – | – | ✓ | – | Verfügbare Software-Updates im eigenen Bereich |
| `applySoftwareUpdates` | POST `/api/v1/software/updates/apply` | software.update | 501 | – | – | ✓ | – | Mehrere Software-Updates einspielen (Plan, dann bestätigen) |
| `getSubscriptionUpdatePolicy` | GET `/api/v1/subscriptions/{subscriptionId}/update-policy` | software.read | 501 | – | – | ✓ | – | Update-Richtlinie des Abonnements |
| `setSubscriptionUpdatePolicy` | PUT `/api/v1/subscriptions/{subscriptionId}/update-policy` | software.policy.manage | 501 | – | – | ✓ | – | Update-Richtlinie des Abonnements setzen |
| `getProjectUpdatePolicy` | GET `/api/v1/projects/{projectId}/update-policy` | software.read | 501 | – | – | ✓ | – | Update-Richtlinie des Projekts |
| `setProjectUpdatePolicy` | PUT `/api/v1/projects/{projectId}/update-policy` | software.policy.manage | 501 | – | – | ✓ | – | Update-Richtlinie des Projekts setzen |

### Einstellungen (global, Branding)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getPublicBranding` | GET `/api/v1/branding` | public | 501 | – | – | – | – | Öffentliche Marken- und Rechtsangaben (Anmeldeseite, Registrierung) |
| `getSystemSettings` | GET `/api/v1/system/settings` | settings.read | ✓ | ✓ | – | ✓ | ✓ | Alle globalen Einstellungen (Betreiber) |
| `getSystemSettingsSchema` | GET `/api/v1/system/settings/schema` | settings.read | ✓ | ✓ | – | – | – | Beschreibung aller Abschnitte und Felder für generische Formulare |
| `testSystemMail` | POST `/api/v1/system/settings/mail/test` | settings.manage | ✓ | ✓ | – | – | – | Testmail über das SMTP-Relay senden |
| `getSystemSettingsSection` | GET `/api/v1/system/settings/{section}` | settings.read | ✓ | ✓ | – | ✓ | ✓ | Einen Abschnitt der Einstellungen lesen |
| `updateSystemSettingsSection` | PATCH `/api/v1/system/settings/{section}` | settings.manage | ✓ | ✓ | – | – | ✓ | Einen Abschnitt der Einstellungen ändern (Teiländerung) |
| `getDefaultPages` | GET `/api/v1/system/default-pages` | settings.read | ✓ | ✓ | – | – | – | Standardseiten und ihre Anpassung lesen (Betreiber) |
| `updateDefaultPages` | PUT `/api/v1/system/default-pages` | settings.manage | ✓ | ✓ | – | – | – | Standardseiten anpassen oder auf Standard zurücksetzen (Betreiber) |
| `previewDefaultPage` | GET `/api/v1/system/default-pages/{name}/preview` | settings.read | ✓ | – | – | – | – | Gerenderte Standardseite ansehen (Vorschau) |

### Massenaktionen

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `bulkSubscriptions` | POST `/api/v1/bulk/subscriptions` | authenticated | 501 | – | – | ✓ | – | Sammelaktion auf Abonnements (Plan, dann bestätigen) |
| `bulkServices` | POST `/api/v1/bulk/services` | authenticated | 501 | – | – | ✓ | – | Sammelaktion auf Services (Plan, dann bestätigen) |
| `bulkDomains` | POST `/api/v1/bulk/domains` | authenticated | 501 | – | – | ✓ | – | Sammelaktion auf Domains (Plan, dann bestätigen) |
| `bulkCustomers` | POST `/api/v1/bulk/customers` | authenticated | 501 | – | – | ✓ | – | Sammelaktion auf Kunden (Plan, dann bestätigen) |
| `listBulkOperations` | GET `/api/v1/bulk/operations` | authenticated | 501 | – | – | ✓ | – | Sammelaktionen auflisten (Eltern-Jobs) |
| `getBulkOperation` | GET `/api/v1/bulk/operations/{bulkId}` | authenticated | 501 | – | – | ✓ | – | Fortschritt und Ergebnis je Element |
| `retryBulkOperation` | POST `/api/v1/bulk/operations/{bulkId}/retry-failed` | authenticated | 501 | – | – | ✓ | – | Fehlgeschlagene Elemente erneut versuchen |
| `cancelBulkOperation` | POST `/api/v1/bulk/operations/{bulkId}/cancel` | authenticated | 501 | – | – | ✓ | – | Offene Elemente abbrechen |

### Abrechnung (Stripe-Connector, Selbstregistrierung)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getSystemBilling` | GET `/api/v1/system/billing` | billing.read | 501 | – | – | ✓ | – | Abrechnungs-Connector: Einstellungen und Verbindungsstatus |
| `setSystemBilling` | PUT `/api/v1/system/billing` | billing.manage | 501 | – | – | ✓ | – | Abrechnungs-Connector einrichten |
| `testBillingConnection` | POST `/api/v1/system/billing/test-connection` | billing.manage | 501 | – | – | ✓ | – | Verbindung zum Zahlungsanbieter prüfen |
| `listBillingPrices` | GET `/api/v1/system/billing/prices` | billing.read | 501 | – | – | ✓ | – | Zuordnung Serviceplan zu Anbieter-Preisen |
| `setBillingPriceMapping` | PUT `/api/v1/system/billing/prices/{planId}` | billing.manage | 501 | – | – | ✓ | – | Preise eines Serviceplans zuordnen |
| `syncBillingPrices` | POST `/api/v1/system/billing/prices/sync` | billing.manage | 501 | – | – | ✓ | – | Preise vom Anbieter abgleichen |
| `reconcileBilling` | POST `/api/v1/system/billing/reconcile` | billing.manage | 501 | – | – | ✓ | – | Abgleich mit dem Anbieter jetzt starten |
| `listBillingWebhookEvents` | GET `/api/v1/system/billing/webhook-events` | billing.read | 501 | – | – | ✓ | – | Eingegangene Anbieter-Ereignisse (Diagnose) |
| `getBillingOverview` | GET `/api/v1/billing/overview` | billing.read | 501 | – | – | ✓ | – | Abrechnungsübersicht (Betreiber) |
| `getCustomerBilling` | GET `/api/v1/customers/{customerId}/billing` | billing.read | 501 | – | – | ✓ | – | Abrechnungsstatus des Kunden |
| `refreshCustomerBilling` | POST `/api/v1/customers/{customerId}/billing/refresh` | billing.read | 501 | – | – | ✓ | – | Zahlungsstand jetzt beim Anbieter abgleichen |
| `createCheckoutSession` | POST `/api/v1/customers/{customerId}/billing/checkout` | billing.checkout | 501 | – | – | ✓ | – | Gehostete Bezahlseite für Kauf oder Planwechsel |
| `createBillingPortalSession` | POST `/api/v1/customers/{customerId}/billing/portal` | billing.checkout | 501 | – | – | ✓ | – | Gehostetes Kundenportal (Zahlungsmittel, Rechnungsdaten, Kündigung) |
| `listCustomerInvoices` | GET `/api/v1/customers/{customerId}/invoices` | billing.read | 501 | – | – | ✓ | – | Rechnungen des Kunden (nur lesend, vom Anbieter) |
| `receiveStripeWebhook` | POST `/api/v1/billing/webhooks/stripe` | public | 501 | – | – | – | – | Eingehender Stripe-Webhook |
| `listSignupPlans` | GET `/api/v1/signup/plans` | public | 501 | – | – | ✓ | – | Pläne zur Selbstregistrierung (öffentlich) |
| `startSignup` | POST `/api/v1/signup` | public | 501 | – | – | ✓ | – | Selbstregistrierung beginnen |
| `verifySignup` | POST `/api/v1/signup/verify` | public | 501 | – | – | ✓ | – | E-Mail bestätigen und zur Bezahlseite weiterleiten |
| `getSignupStatus` | GET `/api/v1/signup/{signupToken}` | public | 501 | – | – | ✓ | – | Status der Selbstregistrierung (Rückkehrseite) |

### Integrationen & Dienstkonten

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listIntegrations` | GET `/api/v1/system/integrations` | integration.read | 501 | – | – | – | – | Integrationen auflisten |
| `createIntegration` | POST `/api/v1/system/integrations` | integration.manage | 501 | – | – | – | – | Integration anlegen |
| `listIntegrationTemplates` | GET `/api/v1/system/integrations/templates` | integration.read | 501 | – | – | – | – | Mitgelieferte Integrationsvorlagen |
| `getIntegration` | GET `/api/v1/system/integrations/{integrationId}` | integration.read | 501 | – | – | – | – | Integration abrufen |
| `updateIntegration` | PUT `/api/v1/system/integrations/{integrationId}` | integration.manage | 501 | – | – | – | – | Integration ersetzen |
| `setIntegrationEnabled` | PATCH `/api/v1/system/integrations/{integrationId}` | integration.manage | 501 | – | – | – | – | Integration ein- oder ausschalten (Notschalter) |
| `deleteIntegration` | DELETE `/api/v1/system/integrations/{integrationId}` | integration.manage | 501 | – | – | – | – | Integration löschen (Plan, dann bestätigen) |
| `testIntegration` | POST `/api/v1/system/integrations/{integrationId}/test` | integration.manage | 501 | – | – | – | – | Verbindung testen |
| `listIntegrationSecrets` | GET `/api/v1/system/integrations/{integrationId}/secrets` | integration.read | 501 | – | – | – | – | Geheimnisse (nur Metadaten) |
| `setIntegrationSecret` | PUT `/api/v1/system/integrations/{integrationId}/secrets/{secretName}` | integration.manage | 501 | – | – | – | – | Geheimnis setzen oder erzeugen |
| `deleteIntegrationSecret` | DELETE `/api/v1/system/integrations/{integrationId}/secrets/{secretName}` | integration.manage | 501 | – | – | – | – | Geheimnis entfernen |
| `listIntegrationRoutes` | GET `/api/v1/system/integrations/{integrationId}/routes` | integration.read | 501 | – | – | – | – | Eingehende Routen auflisten |
| `createIntegrationRoute` | POST `/api/v1/system/integrations/{integrationId}/routes` | integration.manage | 501 | – | – | – | – | Eingehende Route anlegen |
| `getIntegrationRoute` | GET `/api/v1/system/integrations/{integrationId}/routes/{routeKey}` | integration.read | 501 | – | – | – | – | Route abrufen |
| `updateIntegrationRoute` | PUT `/api/v1/system/integrations/{integrationId}/routes/{routeKey}` | integration.manage | 501 | – | – | – | – | Route ersetzen |
| `deleteIntegrationRoute` | DELETE `/api/v1/system/integrations/{integrationId}/routes/{routeKey}` | integration.manage | 501 | – | – | – | – | Route löschen (Plan, dann bestätigen) |
| `listIntegrationDeliveries` | GET `/api/v1/system/integrations/{integrationId}/deliveries` | integration.read | 501 | – | – | – | – | Zustellprotokoll (eingehend) |
| `getIntegrationDelivery` | GET `/api/v1/system/integrations/{integrationId}/deliveries/{deliveryId}` | integration.read | 501 | – | – | – | – | Zustellung abrufen |
| `redeliverIntegrationDelivery` | POST `/api/v1/system/integrations/{integrationId}/deliveries/{deliveryId}/redeliver` | integration.manage | 501 | – | – | – | – | Zustellung erneut verarbeiten |
| `receiveIntegrationHook` | POST `/api/v1/hooks/i/{integrationKey}/{routeKey}` | public | 501 | – | – | – | – | Eingehende Integrationsroute (öffentlich) |
| `listIntegrationActions` | GET `/api/v1/system/integrations/{integrationId}/actions` | integration.read | 501 | – | – | – | – | Ausgehende Aktionen auflisten |
| `createIntegrationAction` | POST `/api/v1/system/integrations/{integrationId}/actions` | integration.manage | 501 | – | – | – | – | Ausgehende Aktion anlegen |
| `getIntegrationAction` | GET `/api/v1/system/integrations/{integrationId}/actions/{actionKey}` | integration.read | 501 | – | – | – | – | Aktion abrufen |
| `updateIntegrationAction` | PUT `/api/v1/system/integrations/{integrationId}/actions/{actionKey}` | integration.manage | 501 | – | – | – | – | Aktion ersetzen |
| `deleteIntegrationAction` | DELETE `/api/v1/system/integrations/{integrationId}/actions/{actionKey}` | integration.manage | 501 | – | – | – | – | Aktion löschen (Plan, dann bestätigen) |
| `testIntegrationAction` | POST `/api/v1/system/integrations/{integrationId}/actions/{actionKey}/test` | integration.manage | 501 | – | – | – | – | Aktion testen (Trockenlauf) |
| `listIntegrationSubscriptions` | GET `/api/v1/system/integrations/{integrationId}/subscriptions` | integration.read | 501 | – | – | – | – | Ereignis-Abonnements auflisten |
| `createIntegrationSubscription` | POST `/api/v1/system/integrations/{integrationId}/subscriptions` | integration.manage | 501 | – | – | – | – | Ereignis-Abonnement anlegen |
| `getIntegrationSubscription` | GET `/api/v1/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}` | integration.read | 501 | – | – | – | – | Ereignis-Abonnement abrufen |
| `updateIntegrationSubscription` | PUT `/api/v1/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}` | integration.manage | 501 | – | – | – | – | Ereignis-Abonnement ersetzen |
| `deleteIntegrationSubscription` | DELETE `/api/v1/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}` | integration.manage | 501 | – | – | – | – | Ereignis-Abonnement löschen |
| `listIntegrationCards` | GET `/api/v1/system/integrations/{integrationId}/cards` | integration.read | 501 | – | – | – | – | Datenkarten auflisten |
| `createIntegrationCard` | POST `/api/v1/system/integrations/{integrationId}/cards` | integration.manage | 501 | – | – | – | – | Datenkarte anlegen |
| `getIntegrationCard` | GET `/api/v1/system/integrations/{integrationId}/cards/{cardKey}` | integration.read | 501 | – | – | – | – | Datenkarte abrufen |
| `updateIntegrationCard` | PUT `/api/v1/system/integrations/{integrationId}/cards/{cardKey}` | integration.manage | 501 | – | – | – | – | Datenkarte ersetzen |
| `deleteIntegrationCard` | DELETE `/api/v1/system/integrations/{integrationId}/cards/{cardKey}` | integration.manage | 501 | – | – | – | – | Datenkarte löschen |
| `listCards` | GET `/api/v1/cards` | authenticated | 501 | – | – | – | – | Datenkarten für eine Ressource |
| `createIntegrationSsoLink` | POST `/api/v1/integrations/{integrationId}/sso-link` | authenticated | 501 | – | – | – | – | Einmal-Anmeldelink zum Portal (kurzlebig, signiert) |
| `getIntegrationSsoJwks` | GET `/api/v1/integrations/sso/jwks` | public | 501 | – | – | – | – | Öffentliche Schlüssel der Assertions |
| `resolveExternalRef` | GET `/api/v1/external-refs/resolve` | integration.read | 501 | – | – | – | – | Externe Kennung zu OpenNexus-Ressource auflösen |
| `setExternalRef` | PUT `/api/v1/external-refs/{resourceType}/{resourceId}/{integrationId}` | integration.manage | 501 | – | – | – | – | Externe Kennung setzen |
| `removeExternalRef` | DELETE `/api/v1/external-refs/{resourceType}/{resourceId}/{integrationId}` | integration.manage | 501 | – | – | – | – | Externe Kennung entfernen |
| `listServiceAccounts` | GET `/api/v1/system/service-accounts` | serviceaccount.read | 501 | – | – | – | – | Dienstkonten auflisten |
| `createServiceAccount` | POST `/api/v1/system/service-accounts` | serviceaccount.manage | 501 | – | – | – | – | Dienstkonto anlegen |
| `getServiceAccount` | GET `/api/v1/system/service-accounts/{serviceAccountId}` | serviceaccount.read | 501 | – | – | – | – | Dienstkonto abrufen |
| `updateServiceAccount` | PUT `/api/v1/system/service-accounts/{serviceAccountId}` | serviceaccount.manage | 501 | – | – | – | – | Dienstkonto ersetzen |
| `deleteServiceAccount` | DELETE `/api/v1/system/service-accounts/{serviceAccountId}` | serviceaccount.manage | 501 | – | – | – | – | Dienstkonto löschen (Plan, dann bestätigen) |
| `listServiceAccountTokens` | GET `/api/v1/system/service-accounts/{serviceAccountId}/tokens` | serviceaccount.read | 501 | – | – | – | – | Tokens eines Dienstkontos (maskiert) |
| `createServiceAccountToken` | POST `/api/v1/system/service-accounts/{serviceAccountId}/tokens` | serviceaccount.manage | 501 | – | – | – | – | Dienstkonto-Token erzeugen |
| `revokeServiceAccountToken` | DELETE `/api/v1/system/service-accounts/{serviceAccountId}/tokens/{serviceAccountTokenId}` | serviceaccount.manage | 501 | – | – | – | – | Dienstkonto-Token widerrufen |

### Webhooks (ausgehend/eingehend)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `receiveHook` | POST `/api/v1/hooks/{token}` | public | 501 | – | – | – | – | Eingehender Webhook-Auslöser |
| `listSubscriptionWebhooks` | GET `/api/v1/subscriptions/{subscriptionId}/webhooks` | webhook.manage | ✓ | ✓ | – | ✓ | – | Webhooks eines Abonnements |
| `createSubscriptionWebhook` | POST `/api/v1/subscriptions/{subscriptionId}/webhooks` | webhook.manage | ✓ | ✓ | – | ✓ | – | Webhook anlegen |
| `deleteSubscriptionWebhook` | DELETE `/api/v1/subscriptions/{subscriptionId}/webhooks/{webhookId}` | webhook.manage | ✓ | ✓ | – | ✓ | – | Webhook löschen (Plan, dann bestätigen) |
| `listSystemWebhooks` | GET `/api/v1/system/webhooks` | system.read | ✓ | – | – | ✓ | – | Plattformweite Webhooks |
| `createSystemWebhook` | POST `/api/v1/system/webhooks` | system.update | ✓ | ✓ | – | ✓ | – | Plattformweiten Webhook anlegen |
| `deleteSystemWebhook` | DELETE `/api/v1/system/webhooks/{webhookId}` | system.update | ✓ | ✓ | – | ✓ | – | Plattformweiten Webhook löschen (Plan, dann bestätigen) |

### Metriken (Verlauf, live)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getMetricSeries` | GET `/api/v1/metrics/series` | system.read (scope=node) \| subscription.read \| project.read \| service.read | ✓ | ✓ | – | ✓ | – | Zeitreihen für Diagramme |
| `getMetricSummary` | GET `/api/v1/metrics/summary` | system.read (scope=node) \| subscription.read \| project.read \| service.read | ✓ | ✓ | – | – | – | Kurzübersicht mit Trend |
| `getMetricBreakdown` | GET `/api/v1/metrics/breakdown` | system.read (by=node) \| subscription.read \| service.read | ✓ | ✓ | – | – | – | Aufschlüsselung der Auslastung nach Node, Abonnement oder Service |
| `streamMetricsLive` | GET `/api/v1/metrics/live` | system.read (scope=node) \| subscription.read \| project.read \| service.read | ✓ | ✓ | – | – | – | Live-Auslastung (SSE) |

### Monitoring & Alarmierung

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listMonitors` | GET `/api/v1/monitors` | monitor.read | ✓ | ✓ | – | ✓ | – | Monitore (Erreichbarkeitsprüfungen) |
| `createMonitor` | POST `/api/v1/monitors` | monitor.manage | ✓ | ✓ | – | – | – | Monitor anlegen |
| `getMonitor` | GET `/api/v1/monitors/{monitorId}` | monitor.read | ✓ | ✓ | – | – | – | Monitor abrufen |
| `updateMonitor` | PATCH `/api/v1/monitors/{monitorId}` | monitor.manage | ✓ | ✓ | – | – | – | Monitor ändern |
| `deleteMonitor` | DELETE `/api/v1/monitors/{monitorId}` | monitor.manage | ✓ | ✓ | – | – | – | Monitor löschen |
| `listMonitorResults` | GET `/api/v1/monitors/{monitorId}/results` | monitor.read | ✓ | ✓ | – | – | – | Monitor: Einzelergebnisse |
| `getMonitorUptime` | GET `/api/v1/monitors/{monitorId}/uptime` | monitor.read | ✓ | ✓ | – | – | – | Monitor: Verfügbarkeit |
| `runMonitor` | POST `/api/v1/monitors/{monitorId}/run` | monitor.manage | ✓ | ✓ | – | – | – | Monitor jetzt prüfen |
| `listMonitorLocations` | GET `/api/v1/system/monitoring/locations` | monitor.system.manage | ✓ | ✓ | – | – | – | Prüfstandorte |
| `createMonitorLocation` | POST `/api/v1/system/monitoring/locations` | monitor.system.manage | ✓ | ✓ | – | – | – | Prüfstandort anlegen |
| `updateMonitorLocation` | PATCH `/api/v1/system/monitoring/locations/{locationId}` | monitor.system.manage | ✓ | ✓ | – | – | – | Prüfstandort ändern |
| `deleteMonitorLocation` | DELETE `/api/v1/system/monitoring/locations/{locationId}` | monitor.system.manage | ✓ | ✓ | – | – | – | Prüfstandort entfernen |
| `getAgentChecks` | GET `/api/v1/monitoring/agent/checks` | agent | ✓ | ✓ | – | – | – | Prüf-Agent: Aufgaben abholen |
| `postAgentResults` | POST `/api/v1/monitoring/agent/results` | agent | ✓ | ✓ | – | – | – | Prüf-Agent: Ergebnisse melden |
| `listAlertRules` | GET `/api/v1/alert-rules` | alert.read | ✓ | ✓ | – | – | – | Alarmregeln |
| `createAlertRule` | POST `/api/v1/alert-rules` | alert.manage | ✓ | ✓ | – | – | – | Alarmregel anlegen |
| `getAlertRule` | GET `/api/v1/alert-rules/{alertRuleId}` | alert.read | ✓ | ✓ | – | – | – | Alarmregel abrufen |
| `updateAlertRule` | PATCH `/api/v1/alert-rules/{alertRuleId}` | alert.manage | ✓ | ✓ | – | – | – | Alarmregel ändern |
| `deleteAlertRule` | DELETE `/api/v1/alert-rules/{alertRuleId}` | alert.manage | ✓ | ✓ | – | – | – | Alarmregel löschen |
| `testAlertRule` | POST `/api/v1/alert-rules/{alertRuleId}/test` | alert.manage | ✓ | ✓ | – | – | – | Alarmregel testen |
| `listIncidents` | GET `/api/v1/incidents` | monitor.read | ✓ | ✓ | – | – | – | Vorfälle |
| `getIncident` | GET `/api/v1/incidents/{incidentId}` | monitor.read | ✓ | ✓ | – | – | – | Vorfall abrufen |
| `acknowledgeIncident` | POST `/api/v1/incidents/{incidentId}/acknowledge` | monitor.manage | ✓ | ✓ | – | – | – | Vorfall bestätigen |

### KI & Assistent (Anbieter, Zuweisung, Gateway, Diagnose)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `diagnoseService` | POST `/api/v1/services/{serviceId}/diagnose` | ai.use | 501 | – | – | ✓ | – | Service von der KI einschätzen lassen |
| `listAiProviders` | GET `/api/v1/system/ai/providers` | ai.manage | 501 | – | – | ✓ | – | KI-Anbieter auflisten |
| `createAiProvider` | POST `/api/v1/system/ai/providers` | ai.manage | 501 | – | – | – | – | KI-Anbieter anlegen |
| `getAiProvider` | GET `/api/v1/system/ai/providers/{providerId}` | ai.manage | 501 | – | – | – | – | KI-Anbieter abrufen |
| `updateAiProvider` | PATCH `/api/v1/system/ai/providers/{providerId}` | ai.manage | 501 | – | – | – | – | KI-Anbieter ändern |
| `deleteAiProvider` | DELETE `/api/v1/system/ai/providers/{providerId}` | ai.manage | 501 | – | – | – | – | KI-Anbieter löschen (Plan, dann bestätigen) |
| `checkAiProvider` | POST `/api/v1/system/ai/providers/{providerId}/check` | ai.manage | 501 | – | – | – | – | Erreichbarkeit prüfen |
| `pullAiModel` | POST `/api/v1/system/ai/providers/{providerId}/pull` | ai.manage | 501 | – | – | – | – | Lokales Ollama-Modell laden |
| `listAiModels` | GET `/api/v1/system/ai/models` | ai.manage | 501 | – | – | ✓ | – | KI-Modelle auflisten |
| `createAiModel` | POST `/api/v1/system/ai/models` | ai.manage | 501 | – | – | – | – | KI-Modell registrieren |
| `getAiModel` | GET `/api/v1/system/ai/models/{aiModelId}` | ai.manage | 501 | – | – | – | – | KI-Modell abrufen |
| `updateAiModel` | PATCH `/api/v1/system/ai/models/{aiModelId}` | ai.manage | 501 | – | – | – | – | KI-Modell ändern |
| `deleteAiModel` | DELETE `/api/v1/system/ai/models/{aiModelId}` | ai.manage | 501 | – | – | – | – | KI-Modell entfernen (Registrierung) |
| `purgeAiModel` | POST `/api/v1/system/ai/models/{aiModelId}/purge` | ai.manage | 501 | – | – | – | – | Lokales Modell von der Platte löschen (Plan, dann bestätigen) |
| `listAiAssignments` | GET `/api/v1/customers/{customerId}/ai-assignments` | ai.use | 501 | – | – | ✓ | – | KI-Zuweisungen eines Kunden |
| `createAiAssignment` | POST `/api/v1/customers/{customerId}/ai-assignments` | ai.assign | 501 | – | – | ✓ | – | KI-Zuweisung anlegen |
| `getAiAssignment` | GET `/api/v1/customers/{customerId}/ai-assignments/{assignmentId}` | ai.use | 501 | – | – | – | – | KI-Zuweisung abrufen |
| `updateAiAssignment` | PUT `/api/v1/customers/{customerId}/ai-assignments/{assignmentId}` | ai.assign | 501 | – | – | ✓ | – | KI-Zuweisung ersetzen |
| `deleteAiAssignment` | DELETE `/api/v1/customers/{customerId}/ai-assignments/{assignmentId}` | ai.assign | 501 | – | – | ✓ | – | KI-Zuweisung entfernen (Plan, dann bestätigen) |
| `getAiUsage` | GET `/api/v1/ai/usage` | ai.usage.read | 501 | – | – | – | – | KI-Verbrauch |
| `getSubscriptionAi` | GET `/api/v1/subscriptions/{subscriptionId}/ai` | ai.use | 501 | – | – | ✓ | – | KI des Abonnements |
| `grantAiConsent` | POST `/api/v1/subscriptions/{subscriptionId}/ai/consent` | ai.consent | 501 | – | – | ✓ | – | Einwilligung für externe Modelle erteilen |
| `revokeAiConsent` | DELETE `/api/v1/subscriptions/{subscriptionId}/ai/consent` | ai.consent | 501 | – | – | ✓ | – | Einwilligung widerrufen |
| `listAiKeys` | GET `/api/v1/subscriptions/{subscriptionId}/ai/keys` | ai.keys.manage | 501 | – | – | ✓ | – | KI-Schlüssel auflisten |
| `createAiKey` | POST `/api/v1/subscriptions/{subscriptionId}/ai/keys` | ai.keys.manage | 501 | – | – | ✓ | – | KI-Schlüssel erzeugen |
| `revokeAiKey` | DELETE `/api/v1/subscriptions/{subscriptionId}/ai/keys/{keyId}` | ai.keys.manage | 501 | – | – | ✓ | – | KI-Schlüssel widerrufen (Plan, dann bestätigen) |
| `askAssistant` | POST `/api/v1/assistant/ask` | ai.use | 501 | – | – | – | – | Den Assistenten fragen |
| `gatewayListModels` | GET `/ai/v1/models` | ai-key | 501 | – | – | – | – | Zugewiesene Modelle (OpenAI-Format) |
| `gatewayChatCompletions` | POST `/ai/v1/chat/completions` | ai-key | 501 | – | – | – | – | Chat-Completion (OpenAI-kompatible Teilmenge) |

### Automatisierungen & Freigaben

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listAutomations` | GET `/api/v1/automations` | automation.read | 501 | – | – | ✓ | – | Automatisierungen auflisten |
| `createAutomation` | POST `/api/v1/automations` | automation.manage | 501 | – | – | ✓ | – | Automatisierung anlegen |
| `listAutomationTemplates` | GET `/api/v1/automations/templates` | automation.read | 501 | – | – | ✓ | – | Mitgelieferte Vorlagen |
| `getAutomation` | GET `/api/v1/automations/{automationId}` | automation.read | 501 | – | – | ✓ | – | Automatisierung abrufen |
| `updateAutomation` | PUT `/api/v1/automations/{automationId}` | automation.manage | 501 | – | – | ✓ | – | Automatisierung ersetzen |
| `setAutomationEnabled` | PATCH `/api/v1/automations/{automationId}` | automation.manage | 501 | – | – | ✓ | – | Automatisierung ein- oder ausschalten |
| `deleteAutomation` | DELETE `/api/v1/automations/{automationId}` | automation.manage | 501 | – | – | ✓ | – | Automatisierung löschen (Plan, dann bestätigen) |
| `rotateAutomationWebhookSecret` | POST `/api/v1/automations/{automationId}/webhook/rotate-secret` | automation.manage | 501 | – | – | ✓ | – | Webhook-Secret erneuern |
| `runAutomation` | POST `/api/v1/automations/{automationId}/run` | automation.manage | 501 | – | – | ✓ | – | Automatisierung manuell ausführen |
| `testAutomation` | POST `/api/v1/automations/{automationId}/test` | automation.manage | 501 | – | – | ✓ | – | Trockenlauf (Plan) |
| `listAutomationRuns` | GET `/api/v1/automations/{automationId}/runs` | automation.read | 501 | – | – | ✓ | – | Läufe auflisten |
| `getAutomationRun` | GET `/api/v1/automations/{automationId}/runs/{runId}` | automation.read | 501 | – | – | ✓ | – | Lauf abrufen |
| `retryAutomationRun` | POST `/api/v1/automations/{automationId}/runs/{runId}/retry` | automation.manage | 501 | – | – | ✓ | – | Fehlgeschlagenen Lauf wiederholen |
| `listApprovals` | GET `/api/v1/approvals` | approval.decide | 501 | – | – | ✓ | – | Freigaben auflisten |
| `getApproval` | GET `/api/v1/approvals/{approvalId}` | approval.decide | 501 | – | – | – | – | Freigabe abrufen |
| `approveApproval` | POST `/api/v1/approvals/{approvalId}/approve` | approval.decide | 501 | – | – | ✓ | – | Freigabe erteilen |
| `rejectApproval` | POST `/api/v1/approvals/{approvalId}/reject` | approval.decide | 501 | – | – | ✓ | – | Freigabe ablehnen |

### Store & Erweiterungen (App-Vorlagen)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listStore` | GET `/api/v1/store` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Store: App-Vorlagen und Erweiterungen |
| `getStoreItem` | GET `/api/v1/store/{storeItemId}` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Store-Eintrag abrufen |
| `listProjectExtensions` | GET `/api/v1/projects/{projectId}/extensions` | extension.read | ✓ | – | – | ✓ | – | Installierte Erweiterungen des Projekts |
| `installExtension` | POST `/api/v1/projects/{projectId}/extensions` | extension.manage | ✓ | ✓ | – | ✓ | ✓ | Erweiterung installieren (Plan, dann bestätigen) |
| `getExtensionInstallation` | GET `/api/v1/projects/{projectId}/extensions/{installationId}` | extension.read | ✓ | – | – | – | – | Installierte Erweiterung abrufen |
| `setExtensionEnabled` | PATCH `/api/v1/projects/{projectId}/extensions/{installationId}` | extension.manage | ✓ | – | – | ✓ | – | Erweiterung ein- oder ausschalten |
| `removeExtension` | DELETE `/api/v1/projects/{projectId}/extensions/{installationId}` | extension.manage | ✓ | – | – | ✓ | – | Erweiterung entfernen (Plan, dann bestätigen) |
| `updateExtension` | POST `/api/v1/projects/{projectId}/extensions/{installationId}/update` | extension.manage | ✓ | – | – | ✓ | – | Erweiterung aktualisieren (Plan, dann bestätigen) |
| `purgeExtension` | POST `/api/v1/projects/{projectId}/extensions/{installationId}/purge` | extension.manage | ✓ | – | – | ✓ | – | Daten einer entfernten Erweiterung endgültig löschen |

### Erweiterungsbibliothek (Pakete npm/apt, Quellen)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `lookupPackage` | GET `/api/v1/store/packages/lookup` | package.read | ✓ | ✓ | – | – | – | Paket nachschlagen (npm, apt) |
| `listProjectPackages` | GET `/api/v1/projects/{projectId}/packages` | package.read | ✓ | ✓ | – | – | – | Installierte Pakete des Projekts auflisten |
| `installProjectPackage` | POST `/api/v1/projects/{projectId}/packages` | package.manage | ✓ | – | – | – | – | Paket installieren (Plan, dann bestätigen) |
| `getProjectPackage` | GET `/api/v1/projects/{projectId}/packages/{packageId}` | package.read | ✓ | ✓ | – | – | – | Installiertes Paket abrufen |
| `updateProjectPackage` | PATCH `/api/v1/projects/{projectId}/packages/{packageId}` | package.manage | ✓ | – | – | – | – | Paket aktivieren oder deaktivieren |
| `deleteProjectPackage` | DELETE `/api/v1/projects/{projectId}/packages/{packageId}` | package.manage | ✓ | – | – | – | – | Paket entfernen (Plan, dann bestätigen) |
| `listStoreSources` | GET `/api/v1/system/store/sources` | storesource.read | ✓ | ✓ | – | – | – | Bibliotheksquellen auflisten (Betreiber) |
| `createStoreSource` | POST `/api/v1/system/store/sources` | storesource.manage | ✓ | ✓ | – | – | – | Bibliotheksquelle anlegen |
| `getStoreSource` | GET `/api/v1/system/store/sources/{storeSourceId}` | storesource.read | ✓ | ✓ | – | – | – | Bibliotheksquelle abrufen |
| `updateStoreSource` | PATCH `/api/v1/system/store/sources/{storeSourceId}` | storesource.manage | ✓ | ✓ | – | – | – | Bibliotheksquelle ändern |
| `deleteStoreSource` | DELETE `/api/v1/system/store/sources/{storeSourceId}` | storesource.manage | ✓ | ✓ | – | – | – | Bibliotheksquelle entfernen (Plan, dann bestätigen) |
| `syncStoreSource` | POST `/api/v1/system/store/sources/{storeSourceId}/sync` | storesource.manage | ✓ | ✓ | – | – | – | Spiegel jetzt abgleichen |

### Dateien, Terminal, SSH/SFTP, Laufzeiten

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getSshOverview` | GET `/api/v1/system/ssh` | ssh.system.read | ✓ | ✓ | – | – | – | SSH/SFTP-Zugänge aller Abonnements und Zustand des Gateways (Betreiber) |
| `getCronOverview` | GET `/api/v1/system/cron` | cron.system.read | ✓ | ✓ | – | – | – | Cron-Jobs aller Abonnements mit letzten Läufen und Fehlern (Betreiber) |
| `listRuntimes` | GET `/api/v1/runtimes` | authenticated | ✓ | ✓ | – | – | – | Verfügbare Laufzeiten und Versionen |
| `getEnvironmentSsh` | GET `/api/v1/environments/{environmentId}/ssh` | ssh.read | ✓ | – | – | ✓ | – | SSH/SFTP-Zugang der Umgebung lesen |
| `listSshUsers` | GET `/api/v1/environments/{environmentId}/ssh-users` | ssh.read | ✓ | – | – | ✓ | ✓ | SSH-Benutzer der Umgebung auflisten |
| `createSshUser` | POST `/api/v1/environments/{environmentId}/ssh-users` | ssh.manage | ✓ | – | – | ✓ | ✓ | SSH-Benutzer anlegen |
| `setSshUserPassword` | POST `/api/v1/environments/{environmentId}/ssh-users/{sshUserId}/password` | ssh.manage | ✓ | – | – | ✓ | – | SFTP-/SSH-Passwort neu setzen oder erzeugen |
| `getSshUser` | GET `/api/v1/environments/{environmentId}/ssh-users/{sshUserId}` | ssh.read | ✓ | – | – | – | – | SSH-Benutzer abrufen |
| `updateSshUser` | PATCH `/api/v1/environments/{environmentId}/ssh-users/{sshUserId}` | ssh.manage | ✓ | – | – | ✓ | – | SSH-Benutzer ändern (Schlüssel, Shell, sperren) |
| `deleteSshUser` | DELETE `/api/v1/environments/{environmentId}/ssh-users/{sshUserId}` | ssh.manage | ✓ | – | – | ✓ | ✓ | SSH-Benutzer löschen (Plan, dann bestätigen) |
| `listCronJobs` | GET `/api/v1/environments/{environmentId}/cron-jobs` | cron.read | ✓ | – | – | ✓ | ✓ | Cron-Jobs der Umgebung auflisten |
| `createCronJob` | POST `/api/v1/environments/{environmentId}/cron-jobs` | cron.manage | ✓ | – | – | ✓ | ✓ | Cron-Job anlegen |
| `updateCronJob` | PUT `/api/v1/environments/{environmentId}/cron-jobs/{cronJobId}` | cron.manage | ✓ | – | – | ✓ | – | Cron-Job ersetzen |
| `deleteCronJob` | DELETE `/api/v1/environments/{environmentId}/cron-jobs/{cronJobId}` | cron.manage | ✓ | – | – | ✓ | ✓ | Cron-Job löschen |
| `runCronJob` | POST `/api/v1/environments/{environmentId}/cron-jobs/{cronJobId}/run` | cron.manage | ✓ | – | – | ✓ | ✓ | Cron-Job jetzt ausführen |
| `listCronJobRuns` | GET `/api/v1/environments/{environmentId}/cron-jobs/{cronJobId}/runs` | cron.read | ✓ | – | – | ✓ | – | Laufverlauf eines Cron-Jobs |
| `listEnvironmentFiles` | GET `/api/v1/environments/{environmentId}/files` | files.read | ✓ | – | – | – | – | Verzeichnis auflisten (Dateimanager) |
| `getEnvironmentFileContent` | GET `/api/v1/environments/{environmentId}/files/content` | files.read | ✓ | – | – | – | – | Textdatei lesen |
| `putEnvironmentFileContent` | PUT `/api/v1/environments/{environmentId}/files/content` | files.write | ✓ | – | – | – | – | Textdatei speichern |
| `uploadEnvironmentFiles` | POST `/api/v1/environments/{environmentId}/files/upload` | files.write | ✓ | – | – | – | – | Dateien hochladen (multipart) |
| `createEnvironmentFileUpload` | POST `/api/v1/environments/{environmentId}/files/upload-link` | files.write | ✓ | – | – | – | – | Adresse für den binären Datei-Upload erzeugen |
| `createEnvironmentFileDownload` | POST `/api/v1/environments/{environmentId}/files/download` | files.read | ✓ | – | – | – | – | Signierte Download-Adresse erzeugen |
| `runEnvironmentFileOp` | POST `/api/v1/environments/{environmentId}/files/ops` | files.write | ✓ | – | – | – | – | Dateioperation (Ordner, verschieben, kopieren, Rechte, löschen, entpacken, packen) |
| `createTerminalSession` | POST `/api/v1/environments/{environmentId}/terminal-sessions` | terminal.use | ✓ | – | – | – | – | Web-Terminal öffnen |
| `closeTerminalSession` | DELETE `/api/v1/environments/{environmentId}/terminal-sessions/{terminalSessionId}` | terminal.use | ✓ | – | – | – | – | Terminal-Sitzung beenden |

### (nicht zugeordnet)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getPhpCatalog` | GET `/api/v1/system/php` | php.system.read | ✓ | ✓ | – | – | – | PHP-Versionen, Patchstand und Sicherheitslage (Betreiber) |
| `updatePhpSettings` | PUT `/api/v1/system/php/settings` | php.system.manage | ✓ | ✓ | – | – | – | Globale PHP-Einstellungen ändern (Betreiber) |
| `setPhpVersionEnabled` | PATCH `/api/v1/system/php/versions/{version}` | php.system.manage | ✓ | ✓ | – | – | – | PHP-Version für Kunden freigeben oder sperren (Betreiber) |
| `listPhpPlanPolicies` | GET `/api/v1/system/php/plans` | php.system.read | ✓ | – | – | – | – | PHP-Richtlinie je Tarif (Betreiber) |
| `setPhpPlanPolicy` | PUT `/api/v1/system/php/plans/{planId}` | php.system.manage | ✓ | ✓ | – | – | – | PHP-Richtlinie eines Tarifs setzen (Betreiber) |
| `checkPhpSecurity` | POST `/api/v1/system/php/check` | php.system.manage | ✓ | ✓ | – | – | – | PHP-Sicherheitslage jetzt prüfen (Betreiber) |
| `upgradePhpServices` | POST `/api/v1/system/php/upgrades` | php.system.manage | ✓ | ✓ | – | – | – | Betroffene Services auf den neuesten Patchstand bringen (Plan, dann bestätigen) |
| `getServicePhp` | GET `/api/v1/services/{serviceId}/php` | php.read | ✓ | ✓ | – | ✓ | ✓ | PHP-Einstellungen eines Services |
| `updateServicePhp` | PUT `/api/v1/services/{serviceId}/php` | php.manage | ✓ | ✓ | – | ✓ | ✓ | PHP-Einstellungen ändern (Plan, dann bestätigen) |
| `upgradeServicePhp` | POST `/api/v1/services/{serviceId}/php/upgrade` | php.manage | ✓ | ✓ | – | ✓ | – | PHP-Version aktualisieren (Plan, dann bestätigen) |
| `listStoreItems` | GET `/api/v1/system/store/items` | store.read | ✓ | ✓ | – | – | – | Eigene Store-Einträge auflisten (Betreiber, mit Entwürfen und deaktivierten) |
| `createStoreItem` | POST `/api/v1/system/store/items` | store.manage | ✓ | ✓ | – | – | – | Store-Eintrag anlegen (Entwurf) |
| `getStoreItemAdmin` | GET `/api/v1/system/store/items/{storeItemId}` | store.read | ✓ | ✓ | – | ✓ | – | Store-Eintrag mit Arbeitsversion abrufen |
| `updateStoreItem` | PATCH `/api/v1/system/store/items/{storeItemId}` | store.manage | ✓ | ✓ | – | ✓ | – | Store-Eintrag ändern |
| `deleteStoreItem` | DELETE `/api/v1/system/store/items/{storeItemId}` | store.manage | ✓ | ✓ | – | ✓ | – | Store-Eintrag löschen (Plan, dann bestätigen) |
| `publishStoreItem` | POST `/api/v1/system/store/items/{storeItemId}/publish` | store.manage | ✓ | ✓ | – | – | – | Arbeitsversion veröffentlichen (Plan, dann bestätigen) |
| `disableStoreItem` | POST `/api/v1/system/store/items/{storeItemId}/disable` | store.manage | ✓ | ✓ | – | – | – | Store-Eintrag deaktivieren (Plan, dann bestätigen) |
| `enableStoreItem` | POST `/api/v1/system/store/items/{storeItemId}/enable` | store.manage | ✓ | ✓ | – | – | – | Deaktivierten Store-Eintrag wieder aktivieren |
| `listStoreItemVersions` | GET `/api/v1/system/store/items/{storeItemId}/versions` | store.read | ✓ | ✓ | – | ✓ | – | Versionen eines Eintrags (neueste zuerst, ohne Skripttext) |
| `getStoreItemVersion` | GET `/api/v1/system/store/items/{storeItemId}/versions/{version}` | store.read | ✓ | ✓ | – | ✓ | – | Eine Version mit Skripten abrufen |
| `testRunStoreItem` | POST `/api/v1/system/store/items/{storeItemId}/versions/{version}/test-run` | store.manage | ✓ | ✓ | – | ✓ | – | Testlauf der Skripte in einer Wegwerf-Kopie einer Umgebung |
| `listStoreItemInstallations` | GET `/api/v1/system/store/items/{storeItemId}/installations` | store.read | ✓ | ✓ | – | ✓ | – | Installationen eines Eintrags (welche Version wo läuft) |
| `checkStoreScripts` | POST `/api/v1/system/store/scripts/check` | store.manage | ✓ | ✓ | – | ✓ | – | Skripte prüfen, ohne zu speichern |

## Anhang B: nexusd-Operationen je Backend

Quelle: Operationstabellen in `contracts/nexusd-ops.md` gegen die Läufer in `components/nexusd/internal/api/api.go` und die Backends in `internal/backend/{fake,incus}`. **Hinweis:** Auf einem echten Incus-Host ist noch nichts gelaufen (Host-Setup steht aus). „Incus umgesetzt“ heißt: Code vorhanden und gegen einen nachgebauten Incus-REST-Mock getestet, nicht gegen echtes Incus.

Im Vertrag: 142 Operationen; im Code mit Läufer und Schema: 108; Fake-Backend umgesetzt: 96; Incus umgesetzt: 69; Handler (backend-unabhängig): 3.

Fake: „nicht unterstützt“ = Operation antwortet `backend.error` (eingebettetes `backend.Unsupported`). Incus: „Stub“ = Methode antwortet „not implemented“; „nicht umgesetzt“ = nicht überschrieben, also ebenfalls `backend.error`.

| Operation | Abschnitt im Vertrag | Im Code | Fake | Incus | Tests |
|---|---|---|---|---|---|
| `host.info` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `host.health` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops |
| `node.baseline` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.create` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.clone` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `cell.update_limits` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `cell.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.undelete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.purge` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `cell.start` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.stop` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.list` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.egress.set` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.quarantine` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.compare` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `cell.release` | Operationen | ✓ | umgesetzt | Stub | API/Ops, Fake, Incus (Mock) |
| `route.set` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `route.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops |
| `route.list` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.create` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.list` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.diff` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `snapshot.restore` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `cell.export` | Operationen | ✓ | umgesetzt | Stub | API/Ops, Fake |
| `cell.import` | Operationen | ✓ | umgesetzt | Stub | API/Ops, Fake |
| `build.run` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `compose.check` | Operationen | ✓ | Handler | Handler | API/Ops |
| `workload.deploy` | Operationen | ✓ | umgesetzt | Stub | API/Ops, Fake, Incus (Mock) |
| `workload.logs` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.start` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops |
| `workload.stop` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `workload.restart` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.status` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `database.create` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `database.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `database.rotate_password` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `node.info` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `metrics.sample` | Operationen | nur Vertrag | – | – | – |
| `node.isolate` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `node.release` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `node.decommission` | Operationen | ✓ | Handler | Handler | API/Ops |
| `host.keys.rotate` | Operationen | ✓ | Handler | Handler | API/Ops |
| `system.update.apply` | Operationen | ✓ | umgesetzt | Stub | API/Ops, Fake |
| `platform.cell.ensure` | Plattform-Zellen | ✓ | nicht unterstützt | Stub | API/Ops, Incus (Mock) |
| `platform.cell.status` | Plattform-Zellen | ✓ | nicht unterstützt | umgesetzt | API/Ops, Incus (Mock) |
| `node.ports.set` | Plattform-Zellen | nur Vertrag | – | – | – |
| `edge.route.set` | Edge (Caddy in `p-edge`) | ✓ | nicht unterstützt | umgesetzt | API/Ops, Incus (Mock) |
| `edge.cert.status` | Edge (Caddy in `p-edge`) | ✓ | nicht unterstützt | umgesetzt | API/Ops, Incus (Mock) |
| `edge.cert.renew` | Edge (Caddy in `p-edge`) | ✓ | nicht unterstützt | umgesetzt | API/Ops, Incus (Mock) |
| `edge.cert.custom.set` | Edge (Caddy in `p-edge`) | nur Vertrag | – | – | – |
| `edge.cert.delete` | Edge (Caddy in `p-edge`) | ✓ | nicht unterstützt | umgesetzt | API/Ops, Incus (Mock) |
| `edge.acme.set` | Edge (Caddy in `p-edge`) | ✓ | nicht unterstützt | umgesetzt | API/Ops, Incus (Mock) |
| `edge.pages.set` | Edge (Caddy in `p-edge`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dns.zone.set` | DNS (PowerDNS in `p-dns`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dns.zone.delete` | DNS (PowerDNS in `p-dns`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dns.zone.status` | DNS (PowerDNS in `p-dns`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dns.record.set` | DNS (PowerDNS in `p-dns`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dns.record.delete` | DNS (PowerDNS in `p-dns`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dns.secondary.set` | DNS (PowerDNS in `p-dns`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `mail.domain.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.domain.delete` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.mailbox.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.mailbox.delete` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.purge` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.alias.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.alias.delete` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.dkim.rotate` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.queue.status` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.selftest` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.cert.sync` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.replication.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.queue.list` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.queue.action` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.quarantine.list` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.quarantine.release` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.quarantine.delete` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.spam.stats` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.webmail.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `mail.webmail.login.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `ingress.tunnel.set` | Ingress (`cloudflared`) | ✓ | nicht unterstützt | umgesetzt | API/Ops, Incus (Mock) |
| `ingress.tunnel.status` | Ingress (`cloudflared`) | ✓ | nicht unterstützt | umgesetzt | API/Ops |
| `runtime.install` | Laufzeiten und Pakete (in Projektzellen) | nur Vertrag | – | – | – |
| `php.config.set` | Laufzeiten und Pakete (in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `package.resolve` | Laufzeiten und Pakete (in Projektzellen) | nur Vertrag | – | – | – |
| `package.install` | Laufzeiten und Pakete (in Projektzellen) | nur Vertrag | – | – | – |
| `package.remove` | Laufzeiten und Pakete (in Projektzellen) | nur Vertrag | – | – | – |
| `package.list` | Laufzeiten und Pakete (in Projektzellen) | nur Vertrag | – | – | – |
| `files.list` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.stat` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.read` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.write` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.move` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.copy` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.delete` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.mkdir` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.chmod` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.extract` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `files.compress` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `files.download.prepare` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `files.upload.prepare` | Dateien (Dateimanager, ohne Shell) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `cron.set` | Cron (`cron.*`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cron.run` | Cron (`cron.*`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `terminal.open` | Terminal (Web-Shell in der Zelle) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `store.script.run` | Store-Skripte (`store.script.run`, ADR-0018) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `ssh.user.set` | SSH-Gateway (`p-ssh`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `ssh.user.delete` | SSH-Gateway (`p-ssh`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `ssh.gateway.set` | SSH-Gateway (`p-ssh`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `waf.config.set` | WAF (Edge, Coraza in `p-edge`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `ips.config.set` | Einbruchsabwehr (CrowdSec \| Fail2Ban in `p-edge`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `ips.decisions.list` | Einbruchsabwehr (CrowdSec \| Fail2Ban in `p-edge`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `ips.ban` | Einbruchsabwehr (CrowdSec \| Fail2Ban in `p-edge`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `ips.unban` | Einbruchsabwehr (CrowdSec \| Fail2Ban in `p-edge`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.scan.start` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.scan.status` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.scan.report` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.scan.cancel` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.signatures.update` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.quarantine.move` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.quarantine.restore` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.quarantine.delete` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `wp.inventory` | WordPress (WP-CLI in Projektzellen) | nur Vertrag | – | – | – |
| `wp.update` | WordPress (WP-CLI in Projektzellen) | nur Vertrag | – | – | – |
| `wp.clone` | WordPress (WP-CLI in Projektzellen) | nur Vertrag | – | – | – |
| `wp.maintenance` | WordPress (WP-CLI in Projektzellen) | nur Vertrag | – | – | – |
| `wp.hardening` | WordPress (WP-CLI in Projektzellen) | nur Vertrag | – | – | – |
| `wp.admin.reset_password` | WordPress (WP-CLI in Projektzellen) | nur Vertrag | – | – | – |
| `wp.search_replace` | WordPress (WP-CLI in Projektzellen) | nur Vertrag | – | – | – |
| `backup.restic.init` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.restic.backup` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.restic.check` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.restic.restore` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.restic.forget` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.restic.status` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.restic.snapshots` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.restic.ls` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.restic.verify` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `backup.target.test` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `inventory.collect` | Inventar für den Schwachstellen-Abgleich | nur Vertrag | – | – | – |
| `dbadmin.start` | Datenbank-Verwaltung im Browser (`dbadmin.*`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dbadmin.stop` | Datenbank-Verwaltung im Browser (`dbadmin.*`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |

## Anhang C: UI-Seiten

„Status“ vergleicht die API-Aufrufe der Seite (samt eingebundener Teilkomponenten) mit den Routen der Control Plane: *echte Daten*, *teils echt*, *nur Platzhalter (501)* oder *ohne API-Aufruf*. Aufrufe mit dynamisch gebautem Pfad werden nicht erkannt.

| Route | Titel (i18n) | Fähigkeiten | API-Aufrufe | Status |
|---|---|---|---|---|
| `/login` |  | – | 1 | echte Daten |
| `/` | nav.overview | – | 9 | echte Daten |
| `/customers` | nav.customers | customer.create | 15 | teils echt (8), teils 501 (7) |
| `/customers/:id/:section?` | (Detail) | customer.create | 35 | teils echt (23), teils 501 (12) |
| `/subscriptions` | nav.subscriptions | subscription.read | 13 | teils echt (6), teils 501 (7) |
| `/subscriptions/:id/:section?` | (Detail) | subscription.read | 74 | teils echt (56), teils 501 (18) |
| `/projects` | nav.projects | project.read | 3 | echte Daten |
| `/projects/:id/:section?` | (Detail) | project.read | 57 | teils echt (46), teils 501 (11) |
| `/environments/:id/cron` | (Detail) | cron.read | 12 | echte Daten |
| `/environments/:id/:section?` | (Detail) | project.read | 41 | teils echt (34), teils 501 (7) |
| `/store` | nav.store | extension.read, extension.manage | 1 | echte Daten |
| `/store/:id` | (Detail) | extension.read, extension.manage | 2 | echte Daten |
| `/system/store-items/:id` | (Detail) | store.manage | 9 | echte Daten |
| `/software` | nav.software | software.read | 7 | teils echt (1), teils 501 (6) |
| `/security` | nav.security | – | 43 | teils echt (42), teils 501 (1) |
| `/security/findings/:id` | (Detail) | security.read | 4 | echte Daten |
| `/security/quarantines/:id` | (Detail) | security.read | 7 | teils echt (6), teils 501 (1) |
| `/bulk/:id` | (Detail) | – | 7 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/billing` | nav.billing | billing.read | 15 | teils echt (2), teils 501 (13) |
| `/billing/return` | nav.billing | billing.read | 2 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/services` | nav.services | service.read | 12 | teils echt (5), teils 501 (7) |
| `/services/new` | services.new | service.manage | 3 | echte Daten |
| `/services/:id/:section?` | (Detail) | service.read | 43 | teils echt (35), teils 501 (8) |
| `/domains` | nav.domains | domain.read | 21 | teils echt (14), teils 501 (7) |
| `/domains/:id/:section?` | (Detail) | domain.read | 22 | echte Daten |
| `/backups` | nav.backups | backup.read | 5 | echte Daten |
| `/automations` | nav.automations | automation.read | 7 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/automations/new` | automations.new | automation.manage | 10 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/automations/:id` | (Detail) | automation.read | 10 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/automations/:id/runs/:runId` | (Detail) | automation.read | 10 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/plans` | nav.plans | serviceplan.manage | 5 | teils echt (4), teils 501 (1) |
| `/system/nodes/:id` | (Detail) | node.manage | 10 | echte Daten |
| `/system/audit` | nav.audit | system.read | 14 | teils echt (6), teils 501 (8) |
| `/docs` | docs.title | – | 0 | ohne API-Aufruf |
| `/docs/:path(.*)` | docs.title | – | 0 | ohne API-Aufruf |
| `/help` | nav.help | help.read | 4 | echte Daten |
| `/mail` | nav.mail | mail.read | 3 | echte Daten |
| `/mail/domains/:id/:section?` | (Detail) | mail.read | 32 | echte Daten |
| `/world` | nav.world | system.read | 15 | teils echt (10), teils 501 (5) |
| `/signup` | nav.signup | – | 2 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/signup/verify` | nav.signup | – | 1 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/signup/:token` | nav.signup | – | 1 | nur Platzhalter (501): „Bald verfügbar“/Demo |
| `/:rest(.*)*` |  | – | 0 | ohne API-Aufruf |

Seiten, die nur 501-Operationen aufrufen, zeigen „Bald verfügbar“ bzw. Demodaten.

### Navigation (`components/ui/src/nav.ts`)

| Eintrag | Ziel | Gruppe | Sichtbar mit Fähigkeit | Stufe |
|---|---|---|---|---|
| overview | `/` | hosting | authenticated | main |
| customers | `/customers` | hosting | customer.create | main |
| subscriptions | `/subscriptions` | hosting | subscription.read | main |
| projects | `/projects` | hosting | project.read | main |
| services | `/services` | hosting | service.read | main |
| domains | `/domains` | hosting | domain.read | main |
| backups | `/backups` | hosting | backup.read | main |
| mail | `/mail` | hosting | mail.read | more |
| files | `/files` | hosting | files.read | more |
| store | `/store` | hosting | extension.read, extension.manage | more |
| software | `/software` | hosting | software.read | more |
| automations | `/automations` | automation | automation.read | more |
| ai | `/ai` | automation | ai.use, ai.manage | more |
| security | `/security` | system | authenticated | more |
| world | `/world` | system | system.read | more |
| storeadmin | `/system/store-items` | system | store.manage | more |
| plans | `/plans` | system | serviceplan.manage | more |
| servers | `/system/nodes` | system | node.manage | more |
| php | `/system/php` | system | php.system.read | more |
| backuptargets | `/system/backup-targets` | system | backuptarget.read | more |
| updates | `/system/updates` | system | system.update | more |
| billing | `/billing` | system | billing.read | more |
| settings | `/system/settings` | system | settings.read | more |
| audit | `/system/audit` | system | system.read | more |
| help | `/help` | system | help.read | footer |
| docs | `/docs` | system | system.read, service.env.read | footer |

UI ruft 299 verschiedene Operationen auf, davon 65 noch 501: `diagnoseService`, `downloadEvidence`, `listAutomations`, `createAutomation`, `listAutomationTemplates`, `getAutomation`, `updateAutomation`, `setAutomationEnabled`, `deleteAutomation`, `rotateAutomationWebhookSecret`, `runAutomation`, `testAutomation`, `listAutomationRuns`, `getAutomationRun`, `retryAutomationRun`, `listApprovals`, `approveApproval`, `rejectApproval`, `listAiProviders`, `listAiModels`, `listAiAssignments`, `createAiAssignment`, `updateAiAssignment`, `deleteAiAssignment`, `getSubscriptionAi`, `grantAiConsent`, `revokeAiConsent`, `listAiKeys`, `createAiKey`, `revokeAiKey`, `listSoftwareUpdates`, `applySoftwareUpdates`, `getSubscriptionUpdatePolicy`, `setSubscriptionUpdatePolicy`, `getProjectUpdatePolicy`, `setProjectUpdatePolicy`, `bulkSubscriptions`, `bulkServices`, `bulkDomains`, `bulkCustomers`, `listBulkOperations`, `getBulkOperation`, `retryBulkOperation`, `cancelBulkOperation`, `getSystemBilling`, `setSystemBilling`, `testBillingConnection`, `listBillingPrices`, `setBillingPriceMapping`, `syncBillingPrices`, `reconcileBilling`, `listBillingWebhookEvents`, `getBillingOverview`, `getCustomerBilling`, `refreshCustomerBilling`, `createCheckoutSession`, `createBillingPortalSession`, `listCustomerInvoices`, `listSignupPlans`, `startSignup`, `verifySignup`, `getSignupStatus`, `listVulnerabilities`, `getThreatMap`, `listSecurityAnomalies`.

## Anhang D: CLI `nexus`

Quelle: Befehlstabelle in `components/cli/README.md`. Die Spalte „im Vertrag“ zeigt, ob der aufgerufene Pfad im aktuellen `openapi.yaml` existiert.

| Befehl | Wirkung | API laut README | im aktuellen Vertrag | umgesetzt in Control Plane |
|---|---|---|---|---|
| `login [--email E] [--password-stdin/--token-stdin] [--mfa-method totp/recovery] [--code C]` | Anmelden (ggf. MFA), Token speichern | POST /auth/login, POST /auth/mfa/verify, GET /me | ja | ja |
| `logout` | Token widerrufen und lokal löschen | POST /auth/logout | ja | ja |
| `whoami` | Benutzer, Rollen, Fähigkeiten | GET /me | ja | ja |
| `status` | Serverzustand und Übersicht (ohne Anmeldung nur der Zustand) | GET /health, GET /overview | ja | ja |
| `tokens list` | Persönliche Tokens | GET /me/tokens | ja | ja |
| `tokens create <name> --cap a,b [-s S [-p P]] [--expires-days N]` | Token anlegen (Wert nur einmal) | POST /me/tokens, GET /subscriptions, GET /projects | ja | ja |
| `tokens revoke <id/name>` | Token widerrufen | DELETE /me/tokens/{tokenId} | ja | ja |
| `customers list` | Kunden auflisten | GET /customers | ja | ja |
| `customers show <c>` | Kunde anzeigen (auch `get`) | GET /customers/{customerId} | ja | ja |
| `customers create <name> --email E [--kind company/individual] [--owner E]` | Kunde anlegen | POST /customers | ja | ja |
| `customers delete <c>` | Kunde löschen (Plan, Reauth) | DELETE /customers/{customerId} | ja | ja |
| `subscriptions list [--customer C]` | Abonnements auflisten | GET /subscriptions | ja | ja |
| `subscriptions show <s>` | Abonnement anzeigen | GET /subscriptions/{subscriptionId} | ja | ja |
| `subscriptions create <name> --customer C --plan P [--isolation I]` | Abonnement buchen (Job) | POST /subscriptions, GET /plans | ja | ja |
| `subscriptions delete <s>` | Abonnement löschen (Plan, Reauth) | DELETE /subscriptions/{subscriptionId} | ja | ja |
| `projects list` | Projekte auflisten | GET /projects | ja | ja |
| `projects show <p>` | Projekt anzeigen | GET /projects/{projectId} | ja | ja |
| `projects create <name> [-s S] [--slug] [--isolation]` | Projekt anlegen (Job) | POST /subscriptions/{subscriptionId}/projects | ja | ja |
| `projects delete <p>` | Projekt zum Löschen markieren (Karenzzeit; Plan, Reauth) | DELETE /projects/{projectId} | ja | ja |
| `projects purge <p>` | endgültig löschen: **nur im Panel** (zweite Signatur) | POST /projects/{projectId}/purge | ja | ja |
| `envs list [p]` | Umgebungen eines Projekts (Alias `environments`) | GET /projects/{projectId}/environments | ja | ja |
| `envs show <e>` | Umgebung anzeigen | GET /environments/{environmentId} | ja | ja |
| `envs clone <e> --name N [--kind staging/preview] [--branch B] [--with-data/--no-data] [--expires T]` | Umgebung klonen (Plan) | POST /projects/{projectId}/environments | ja | ja |
| `envs promote <e> [--services a,b]` | Staging/Vorschau nach Produktion (Plan) | POST /environments/{environmentId}/promote | ja | ja |
| `envs delete <e>` | Umgebung löschen (Plan, Reauth) | DELETE /environments/{environmentId} | ja | ja |
| `envs purge <e>` | endgültig löschen: **nur im Panel** | POST /environments/{environmentId}/purge | ja | ja |
| `services list [--kind K] [--status S]` | Services (Filter `-s`, `-p`, `-e`) | GET /services | ja | ja |
| `services show <s>` | Service anzeigen | GET /services/{serviceId} | ja | ja |
| `services create <name> -e E --kind website/app/database/catalog …` | Service anlegen (Datenbank-Zugangsdaten einmalig) | POST /environments/{environmentId}/services | ja | ja |
| `services deploy <s> [--ref REF]` | Deployment starten, auf den Job warten | POST /services/{serviceId}/deployments | ja | ja |
| `services rollback <s> [deploymentId]` | Zurücksetzen mit `impact` (Plan) | POST /services/{serviceId}/rollback, GET /services/{serviceId}/deployments | ja | ja |
| `services logs <s> [-n 200] [-f] [--since 10m]` | Logzeilen; `-f` folgt (alle 2 s, nur neue) | GET /services/{serviceId}/logs | ja | ja |
| `services start <s>` | Service starten | POST /services/{serviceId}/start | ja | ja |
| `services stop <s>` | Service stoppen | POST /services/{serviceId}/stop | ja | ja |
| `services restart <s>` | Service neu starten | POST /services/{serviceId}/restart | ja | ja |
| `services delete <s>` | Service löschen (Plan, Reauth) | DELETE /services/{serviceId} | ja | ja |
| `services env get <s>` | Variablen anzeigen (Geheimnisse nie lesbar) | GET /services/{serviceId}/env | ja | ja |
| `services env set <s> K=V… [--secret]` | Variablen setzen; `K=-` liest den Wert von stdin | PATCH /services/{serviceId}/env | ja | ja |
| `services env unset <s> K…` | Variablen entfernen | PATCH /services/{serviceId}/env | ja | ja |
| `deploy <s> [--ref REF]` | Kurzform von `services deploy` | POST /services/{serviceId}/deployments | ja | ja |
| `logs <s> [-f]` | Kurzform von `services logs` | GET /services/{serviceId}/logs | ja | ja |
| `domains list` | Domains auflisten | GET /domains | ja | ja |
| `domains show <d>` | Domain mit Nachweis und Ziel anzeigen | GET /domains/{domainId} | ja | ja |
| `domains add <host> -e E [--service S]` | Domain anlegen; nennt TXT- und DNS-Ziel | POST /environments/{environmentId}/domains | ja | ja |
| `domains verify <d>` | Eigentumsnachweis prüfen | POST /domains/{domainId}/verify | ja | ja |
| `domains rename <d> <neuer-host> [--redirect-days N]` | Hostname ändern (Plan, Job) | POST /domains/{domainId}/rename | ja | ja |
| `domains temp <service> [--label NAME] [--expires T]` | Temporäre Adresse unter einer Server-Domain ausstellen | POST /services/{serviceId}/temporary-addresses | ja | ja |
| `domains remove <d>` | Domain entfernen (Plan, Reauth; auch `delete`) | DELETE /domains/{domainId} | ja | ja |
| `dns zones` | DNS-Zonen | GET /dns/zones | ja | ja |
| `dns records list <zone>` | Einträge einer Zone (Domain oder ID) | GET /dns/zones/{zoneId}/records | ja | ja |
| `dns records add <zone> <name> <type> <value> [--ttl N] [--priority N]` | Eintrag anlegen | POST /dns/zones/{zoneId}/records | ja | ja |
| `dns records delete <zone> <recordId>` | Eintrag löschen (Plan) | DELETE /dns/zones/{zoneId}/records/{recordId} | ja | ja |
| `backups list [-e E] [--kind K]` | Sicherungen | GET /backups | ja | ja |
| `backups create -e E [--label L]` | Sicherung anlegen (Job) | POST /environments/{environmentId}/backups | ja | ja |
| `backups restore <b> [--mode in_place/new_environment/files] [--new-env N] [--paths a,b] [--overwrite]` | Wiederherstellen mit `impact` (Plan) | POST /backups/{backupId}/restore | ja | ja |
| `backups delete <b>` | **nur im Panel** (zweite Signatur) | DELETE /backups/{backupId} | ja | ja |
| `backups targets` | Sicherungsziele (Betreiber) | GET /system/backup-targets | ja | ja |
| `backups policies list` | Sicherungsrichtlinien | GET /backup-policies | ja | ja |
| `backups policies create <name> --scope environment:ID --frequency daily --at 03:00 --targets T1,T2 [--keep-daily N]` | Richtlinie anlegen (Ziele per Name oder ID; statt `--frequency` geht `--cron "0 3 * * *"`) | POST /backup-policies, GET /backup-policies/available-targets | ja | ja |
| `backups policies run <policy>` | Richtlinie sofort ausführen (Job) | POST /backup-policies/{backupPolicyId}/run | ja | ja |
| `backups policies delete <policy>` | Richtlinie löschen (Plan) | DELETE /backup-policies/{backupPolicyId} | ja | ja |
| `cron list -e E` | Cron-Jobs einer Umgebung | GET /environments/{environmentId}/cron-jobs | ja | ja |
| `cron add <name> -e E --schedule "0 3 * * *" --command CMD [--service S]` | Cron-Job anlegen | POST /environments/{environmentId}/cron-jobs | ja | ja |
| `cron run <job> -e E` | Job sofort ausführen, Ausgabe zeigen | POST /environments/{environmentId}/cron-jobs/{cronJobId}/run | ja | ja |
| `cron delete <job> -e E` | Cron-Job löschen | DELETE /environments/{environmentId}/cron-jobs/{cronJobId} | ja | ja |
| `ssh list -e E` | SSH-/SFTP-Benutzer einer Umgebung | GET /environments/{environmentId}/ssh-users | ja | ja |
| `ssh add <user> -e E (--key-file F.pub/--password-auth) [--shell] [--service S]` | Benutzer anlegen (erzeugtes Passwort einmalig) | POST /environments/{environmentId}/ssh-users | ja | ja |
| `ssh delete <user> -e E` | Benutzer löschen (Plan) | DELETE /environments/{environmentId}/ssh-users/{sshUserId} | ja | ja |
| `php show <s>` | PHP-Version und -Einstellungen eines Services | GET /services/{serviceId}/php | ja | ja |
| `php set <s> [--version 8.3] [key=value…]` | PHP ändern (Plan; `opcache.enabled=true` für verschachtelte Felder) | PUT /services/{serviceId}/php | ja | ja |
| `store list [--kind template/extension]` | App-Vorlagen und Erweiterungen | GET /store | ja | ja |
| `store show <item>` | Eintrag anzeigen | GET /store/{storeItemId} | ja | ja |
| `store install <item> -e E [--name N]` | Vorlage als Service anlegen bzw. Erweiterung ins Projekt installieren | POST /projects/{projectId}/extensions, POST /environments/{environmentId}/services | ja | ja |
| `settings get [section]` | Systemeinstellungen als JSON (Betreiber) | GET /system/settings, GET /system/settings/{section} | ja | ja |
| `settings set <section> key.path=value…` | Abschnitt ändern (Merge-Patch mit Versionsstand; Reauth) | PATCH /system/settings/{section} | ja | ja |
| `jobs list [--status S] [--type T]` | Jobs | GET /jobs | ja | ja |
| `jobs show <id>` | Job anzeigen | GET /jobs/{jobId} | ja | ja |
| `jobs wait <id>` | Auf Job warten; Exit 4 bei Fehlschlag | GET /jobs/{jobId} | ja | ja |
| `notifications list [--unread]` | Benachrichtigungen (`nexus notifications` genügt) | GET /notifications | ja | ja |
| `notifications read <id>` | als gelesen markieren | POST /notifications/{notificationId}/read | ja | ja |
| `notifications read-all` | alle als gelesen markieren | POST /notifications/read-all | ja | ja |
| `system nodes` | Nodes (Fähigkeit `system.read`) | GET /system/nodes | ja | ja |
| `system cells [--drift]` | Zellen | GET /system/cells | ja | ja |
| `system updates` | Update-Stand (Betreiber) | GET /system/updates | ja | ja |
| `system updates check` | Auf Updates prüfen | POST /system/updates/check | ja | ja |
| `system updates channel <c>` | Kanal wählen | PUT /system/updates/channel | ja | ja |
| `system updates apply` | Installieren (Plan mit `version`) | POST /system/updates/apply | ja | ja |
| `system updates postpone --until 7d [--reason R] / --cancel` | Verschieben bzw. aufheben | POST /system/updates/postpone, DELETE /system/updates/postpone | ja | ja |
| `audit [--action A*] [--severity S] [--category C] [--from T] [--to T]` | Audit-Log (Betreiber), neueste zuerst | GET /system/audit | ja | ja |
| `docs` | Adressen von `/docs` und `/llms.txt` | – | – | – |
| `completion bash/zsh` | Shell-Vervollständigung aus der Befehlstabelle ausgeben | – | – | – |
| `version` | Version des CLI | – | – | – |

## So aktualisieren

`node scripts/feature-status.mjs` (benötigt `npm ci` in `components/ui`, dort liegt das Paket `yaml`). Testlauf-Ergebnisse oben im Skript (`TEST_RUNS`) nach den Läufen `bin/phpunit`, `npx vitest run`, `make test` nachtragen.
