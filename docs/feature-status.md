# Feature-Status OpenNexus OS

> Erzeugt am 2026-12-15 aus dem Stand von `main` mit `node scripts/feature-status.mjs`. Nicht von Hand ändern: Die Tabellen kommen aus dem Code (Vertrag, Control-Plane-Routen, PHPUnit-Tests, nexusd-Backends, UI-Router, CLI-README). Nur die Testlauf-Zeilen werden nach einem Lauf im Skript nachgetragen.

## Kurzfazit

**Stand 2026-11-29 (aktueller Zustand des Testservers: docs/status.md): Ein echter Host läuft, der Kernpfad ist dort durchlaufen.** Seit 24./25. November gibt es einen echten Server: Debian 13 mit Incus, nexusd als systemd-Dienst, Cloudflare Tunnel, Panel unter panel.pipercode.dev. Auf diesem Host verifiziert sind (Abnahmeprotokoll `docs/qualitaet/host-e2e-2026-11-25.md`): Host-Setup, die Edge-Zelle `p-edge` mit Caddy, der Cloudflare Tunnel, die Server-Domain `pipercode.dev` mit automatisch ausgestellten temporären Adressen, Projektzellen, Website-Deploys (statisch, PHP) mit Startverzeichnis und Standardseite, MariaDB inkl. Passwortwechsel, die Contao-Vorlage, Dateimanager (auch binär), Web-Terminal über den Relay-Dienst, Cron, Snapshots anlegen/wiederherstellen, `metrics.sample` und das Signatur-Update in `p-scan`. **Noch rot auf dem Host:** SSH/SFTP (Gateway neu gebaut, ADR-0023, wartet auf Installation), PostgreSQL/Adminer und die phpMyAdmin-Anmeldung (Fix wartet auf Installation). **Noch nicht auf dem Host:** Mail-Zelle und Webmail, PowerDNS, externe Backups (restic), WAF/Coraza, WordPress, Panel-Produktionsinstallation `p-panel`, OS-Image.

Alles andere läuft weiterhin nur gegen das *Fake*-Backend von nexusd oder gegen den nachgebauten Incus-Mock. Der Dichte-Test mit 100 Zellen steht aus; es gibt keine Messung unter Last. Beim Host-Lauf gefundene und behobene Fehler (Auswahl): `br_netfilter` für die Adressfilter der Zellen; Caddy-Konfiguration nach `--resume`; Caddy-Admin-Socket nach nexusd-Neustart (`RuntimeDirectoryPreserve`); Schutzroute bei leerer Routenliste (Caddy 2.6); Tunnel-Ziel 127.0.0.1:18080; DNS-Abfragen von cloudflared an die Resolver des Hosts; CNAME-Ziel `<Tunnel-ID>.cfargotunnel.com`; cloudflared-Neustart ohne Warten; Server-Domains hinter dem Tunnel ohne Edge-Zertifikat.

**Alle Operationen des Vertrags sind umgesetzt** (keine antwortet 501). Die Selbstregistrierung ist seit 2026-12-06 entfernt (HP-10), nicht offen.

| Kennzahl | Wert |
|---|---|
| Operationen im API-Vertrag (`contracts/openapi.yaml`) | **747** |
| davon umgesetzt in der Control Plane (nicht 501) | **747** (100 %) |
| davon getestet (PHPUnit fragt den Pfad an) | **732** (98 % der umgesetzten) |
| davon mit echter nexusd getestet (`RealNexusdTest`, nexusd mit Fake-Backend als echter Prozess) | **17** |
| im Vertrag geplant, antwortet 501 `feature.not_available` | **0** |
| nexusd-Operationen im Vertrag / im Code | 170 / 165 |
| UI-Seiten (Routen) / davon mit echten Daten / nur Platzhalter oder Demo | 46 / 43 / 0 |
| CLI-Befehle (README) / davon gegen den aktuellen Vertrag auflösbar | 92 / 89 |

Testläufe auf `main` (2026-11-29):

| Suite | Aufruf | Ergebnis |
|---|---|---|
| Control Plane (PHPUnit) | `bin/phpunit` | 1069 Tests (Lauf 2026-11-29, ca. 59 min; ein damals roter Test ist seither behoben) |
| UI (Vitest) | `npx vitest run` | 655 Tests grün (Lauf 2026-11-29) |
| nexusd (Go) | `make -C components/nexusd test` | go vet ohne Befund, Tests grün (Lauf 2026-11-29) |
| CLI (Go) | `make -C components/cli test` | go vet + 58 Go-Tests grün (inkl. Vertragsprüfung; Lauf 2026-11-24) |

Statisch gezählte Testfälle im Quelltext: Control Plane 1327 Testmethoden, nexusd 1135 Go-Tests/Fuzz-Ziele, UI 734 `it/test`-Blöcke, CLI 58 Go-Tests.

**Wie „getestet“ gezählt wird:** Eine Operation gilt als getestet, wenn ein PHPUnit-Test (außer `ContractTest`) ihren Pfad mit passender Methode anfragt. Tests, die nur die 501-Antwort prüfen, zählen nicht, weil 501-Operationen ohnehin nicht als umgesetzt gelten. Das Skript erkennt Pfade aus `api(...)`-Aufrufen inklusive zusammengesetzter Pfade; dynamisch aufgebaute Pfade können übersehen werden (dann wird eher zu wenig als zu viel gezählt). „Getestet“ heißt: der Pfad wird angesprochen und seine Antwort geprüft, nicht, dass jeder Fehlerfall abgedeckt ist.

## Statuslegende

| Symbol | Bedeutung |
|---|---|
| ✅ umgesetzt + getestet | Route in der Control Plane vorhanden (nicht 501), durch PHPUnit-Tests abgedeckt. Reine Logik in der Control Plane ohne Host-Zugriff. |
| 🟡 umgesetzt, ungetestet | Route vorhanden, aber kein oder nur teilweiser automatischer Test. |
| 🧪 nur simuliert (Fake-Backend) | Umgesetzt und getestet, **aber** die Wirkung auf den Server (Zellen, Dienste, Routen, Snapshots) läuft nur gegen das Fake-Backend von nexusd. Ausnahmen nennt die Notiz „auf echtem Host geprüft“. |
| 📝 im Vertrag geplant | Operation steht im API-Vertrag und ist geroutet, antwortet aber 501 `feature.not_available`. Eine UI-Seite dazu zeigt „Bald verfügbar“ oder Demodaten und zählt **nicht** als umgesetzt. |
| 🗺️ Konzept/Roadmap | Nur in Konzept, ADR oder Roadmap beschrieben, kein Code. |

Die Spalte „Ebenen“ nennt je Ebene den Stand: **API** = umgesetzte von allen Operationen des Bereichs; **UI** = ✓ wenn mindestens eine Seite eine umgesetzte Operation aufruft (Demo, wenn die Seite nur 501-Operationen aufruft); **nexusd** = die betroffenen nexusd-Operationen (siehe Anhang B); **CLI** = ✓ wenn ein CLI-Befehl eine Operation des Bereichs aus dem aktuellen Vertrag aufruft.

## Bereichstabelle

| Bereich / Feature | Status | Ebenen (API · UI · nexusd · CLI) | Hinweis |
|---|---|---|---|
| Anmeldung, MFA, Passkeys, Sitzungen, Tokens | ✅ umgesetzt + getestet | API 34/34 · UI ✓ (22) · nexusd – · CLI ✓ (7) | 33 von 34 umgesetzten Operationen getestet; 1 mit echter nexusd (Fake-Backend) |
| Grundlagen: Übersicht, Suche, Jobs, Benachrichtigungen, Hilfeanfragen | ✅ umgesetzt + getestet | API 14/14 · UI ✓ (9) · nexusd – · CLI ✓ (7) | 14 von 14 umgesetzten Operationen getestet; 2 mit echter nexusd (Fake-Backend) |
| Kunden & Abonnements (inkl. Servicepläne) | ✅ umgesetzt + getestet | API 38/38 · UI ✓ (34) · nexusd – · CLI ✓ (9) | 38 von 38 umgesetzten Operationen getestet; 1 mit echter nexusd (Fake-Backend) |
| Projekte & Umgebungen | 🧪 simuliert, teils auf echtem Host geprüft | API 28/28 · UI ✓ (28) · nexusd cell.*, route.* · CLI ✓ (11) | 26 von 28 umgesetzten Operationen getestet; 6 mit echter nexusd (Fake-Backend); auf echtem Host geprüft: Projektzellen angelegt, Startverzeichnis, Standardseite bei leerer Website, Snapshots anlegen/wiederherstellen |
| Services & Deployments (Websites, Apps, Datenbanken) | 🧪 simuliert, teils auf echtem Host geprüft | API 38/38 · UI ✓ (33) · nexusd workload.*, database.*, build.run, compose.check · CLI ✓ (13) | 33 von 38 umgesetzten Operationen getestet; 4 mit echter nexusd (Fake-Backend); auf echtem Host geprüft: Website-Deploys (statisch, PHP), MariaDB inkl. Passwortwechsel, Contao-Vorlage installiert und erreichbar |
| Domains | 🧪 simuliert, teils auf echtem Host geprüft | API 9/9 · UI ✓ (9) · nexusd route.*, ingress.tunnel.*, edge.route.set · CLI ✓ (7) | 9 von 9 umgesetzten Operationen getestet; auf echtem Host geprüft: Cloudflare Tunnel, Edge-Route (p-edge), Server-Domain pipercode.dev, temporäre Adressen automatisch |
| DNS (Zonen, Anbieter, Einträge) | 🧪 nur simuliert (Fake-Backend) | API 43/43 · UI ✓ (23) · nexusd dns.* (Fake und Incus-Mock) · CLI ✓ (4) | 43 von 43 umgesetzten Operationen getestet |
| Zertifikate (Let's Encrypt, eigene) | 🧪 nur simuliert (Fake-Backend) | API 7/7 · UI ✓ (1) · nexusd edge.cert.*, edge.acme.* (Incus-Mock) · CLI – | 7 von 7 umgesetzten Operationen getestet |
| Mail (Server, Domains, Postfächer, Spam) | 🧪 nur simuliert (Fake-Backend) | API 52/52 · UI ✓ (37) · nexusd mail.webmail.* (Fake); übrige mail.* nur Vertrag · CLI – | 52 von 52 umgesetzten Operationen getestet |
| Sicherungen & Wiederherstellen | 🧪 nur simuliert (Fake-Backend) | API 10/10 · UI ✓ (6) · nexusd snapshot.*, cell.export/import · CLI ✓ (4) | 10 von 10 umgesetzten Operationen getestet; 3 mit echter nexusd (Fake-Backend) |
| Sicherungsziele & Richtlinien (restic, 3-2-1) | 🧪 nur simuliert (Fake-Backend) | API 20/20 · UI – · nexusd backup.restic.*, backup.target.test (Fake) · CLI ✓ (6) | 20 von 20 umgesetzten Operationen getestet |
| Server (Nodes) & Zellen | 🧪 simuliert, teils auf echtem Host geprüft | API 24/24 · UI ✓ (17) · nexusd host.*, node.*, cell.*, platform.cell.* · CLI ✓ (2) | 24 von 24 umgesetzten Operationen getestet; auf echtem Host geprüft: Host-Setup, Edge-Zelle p-edge, Relay-Dienst, node.ports.set |
| Sicherheit: Regeln, Befunde, Ausnahmen, Beweise | ✅ umgesetzt + getestet | API 20/20 · UI ✓ (15) · nexusd – · CLI – | 20 von 20 umgesetzten Operationen getestet |
| Sicherheit: Quarantäne | 🧪 nur simuliert (Fake-Backend) | API 9/9 · UI ✓ (9) · nexusd cell.quarantine/release, node.isolate · CLI – | 9 von 9 umgesetzten Operationen getestet |
| Sicherheit: Support-Zugriff & „Als Kunde ansehen“ | ✅ umgesetzt + getestet | API 8/8 · UI ✓ (4) · nexusd – · CLI – | 8 von 8 umgesetzten Operationen getestet |
| Audit (manipulationssicheres Protokoll) | ✅ umgesetzt + getestet | API 7/7 · UI ✓ (6) · nexusd Ereignisstrom · CLI ✓ (1) | 7 von 7 umgesetzten Operationen getestet |
| Sicherheitsstack: WAF | 🧪 nur simuliert (Fake-Backend) | API 20/20 · UI – · nexusd waf.config.set (Fake und Incus-Mock) · CLI – | 20 von 20 umgesetzten Operationen getestet |
| Sicherheitsstack: Einbruchsabwehr (CrowdSec/Fail2Ban) | 🧪 nur simuliert (Fake-Backend) | API 14/14 · UI – · nexusd ips.* (Incus-Mock, Fail2Ban in p-edge) · CLI – | 14 von 14 umgesetzten Operationen getestet |
| Sicherheitsstack: Schadsoftware-Scan | 🧪 simuliert, teils auf echtem Host geprüft | API 26/26 · UI – · nexusd malware.* (Fake und Incus-Mock) · CLI – | 24 von 26 umgesetzten Operationen getestet; auf echtem Host geprüft: Signatur-Update in p-scan |
| Sicherheitsstack: Schwachstellen (CVE) | ✅ umgesetzt + getestet | API 11/11 · UI ✓ (11) · nexusd inventory.collect (nur Vertrag) · CLI – | 11 von 11 umgesetzten Operationen getestet |
| WordPress-Toolkit | 🧪 nur simuliert (Fake-Backend) | API 11/11 · UI ✓ (3) · nexusd wp.* (Fake und Incus-Mock) · CLI – | 11 von 11 umgesetzten Operationen getestet |
| Updates & Wartung (Plattform) | 🧪 nur simuliert (Fake-Backend) | API 12/12 · UI ✓ (1) · nexusd system.update.apply (Fake; Incus: Stub) · CLI ✓ (6) | 12 von 12 umgesetzten Operationen getestet |
| Software-Update-Center (Bestand, Richtlinien) | 🧪 nur simuliert (Fake-Backend) | API 8/8 · UI ✓ (6) · nexusd workload.* · CLI – | 8 von 8 umgesetzten Operationen getestet |
| Einstellungen (global, Branding) | ✅ umgesetzt + getestet | API 12/12 · UI ✓ (2) · nexusd – · CLI ✓ (3) | 12 von 12 umgesetzten Operationen getestet |
| Massenaktionen | ✅ umgesetzt + getestet | API 9/9 · UI ✓ (9) · nexusd – · CLI – | 8 von 9 umgesetzten Operationen getestet |
| Abrechnung (Stripe-Connector, Selbstregistrierung) | ✅ umgesetzt + getestet | API 15/15 · UI ✓ (14) · nexusd – · CLI – | 15 von 15 umgesetzten Operationen getestet |
| Integrationen & Dienstkonten | ✅ umgesetzt + getestet | API 50/50 · UI ✓ (23) · nexusd – · CLI – | 50 von 50 umgesetzten Operationen getestet |
| Webhooks (ausgehend/eingehend) | ✅ umgesetzt + getestet | API 7/7 · UI ✓ (6) · nexusd – · CLI – | 7 von 7 umgesetzten Operationen getestet |
| Metriken (Verlauf, live) | 🧪 simuliert, teils auf echtem Host geprüft | API 5/5 · UI ✓ (1) · nexusd metrics.sample · CLI – | 5 von 5 umgesetzten Operationen getestet; auf echtem Host geprüft: metrics.sample |
| Monitoring & Alarmierung | 🧪 nur simuliert (Fake-Backend) | API 23/23 · UI ✓ (1) · nexusd – · CLI – | 23 von 23 umgesetzten Operationen getestet |
| KI & Assistent (Anbieter, Zuweisung, Gateway, Diagnose) | ✅ umgesetzt + getestet | API 37/37 · UI ✓ (13) · nexusd – · CLI – | 37 von 37 umgesetzten Operationen getestet |
| Automatisierungen & Freigaben | ✅ umgesetzt + getestet | API 18/18 · UI ✓ (17) · nexusd – · CLI – | 18 von 18 umgesetzten Operationen getestet |
| Store & Erweiterungen (App-Vorlagen) | 🧪 nur simuliert (Fake-Backend) | API 9/9 · UI ✓ (8) · nexusd workload.deploy (catalog) · CLI ✓ (3) | 9 von 9 umgesetzten Operationen getestet |
| Erweiterungsbibliothek (Pakete npm/apt, Quellen) | 🧪 nur simuliert (Fake-Backend) | API 15/15 · UI ✓ (1) · nexusd package.* (nur Vertrag) · CLI – | 15 von 15 umgesetzten Operationen getestet |
| Dateien, Terminal, SSH/SFTP, Laufzeiten | 🧪 simuliert, teils auf echtem Host geprüft | API 25/25 · UI ✓ (13) · nexusd files.*, terminal.open, ssh.* (Fake und Incus-Mock); runtime.install (nur Vertrag) · CLI ✓ (7) | 24 von 25 umgesetzten Operationen getestet; auf echtem Host geprüft: Dateimanager binär (hoch/runter, umbenennen, löschen mit Schutz-Snapshot), Web-Terminal über Relay, Cron |

Weitere Bereiche ohne eigene API-Operationen:

| Bereich / Feature | Status | Ebenen | Hinweis |
|---|---|---|---|
| Docs (Handbuch, ADRs, Verträge) | ✅ umgesetzt | UI ✓ (/docs) · `scripts/build-docs.mjs` baut Index/Volltext | Ein Inhaltsprüfer der Stand-Kennzeichnung im Handbuch fehlt. |
| Welt / Lagezentrale (Topologie, Live-Karte) | ✅ umgesetzt | UI ✓ (/world): echte Daten | Jedes Widget nutzt echte Daten, sobald der Endpunkt antwortet; sonst „Daten folgen“ (501) oder, nur mit `?demo=1`, synthetische Daten. |
| CLI `nexus` | ✅ umgesetzt + getestet | CLI: 92 Befehle in der README, 89 davon passen auf den aktuellen Vertrag | Die Befehlstabelle in `internal/cli/spec.go` wird in `make test` gegen `openapi.yaml` geprüft (operationId, Methode, Pfad); jede Anfrage der CLI-Tests löst auf den Vertrag auf. Passkey-Anmeldung und zweite Signatur gehen nur im Panel (siehe Anhang D). |
| Plattform-Image (OS) | 🗺️ Konzept/Roadmap | – | Nur README in `components/os-image` (49 weitere Dateien). |
| Fachsystem-Connectoren | 🗺️ Konzept/Roadmap | – | Nur README in `components/connectors` (0 weitere Dateien). |

## Größte Lücken (Kurzliste)

Aus den Zahlen abgeleitet; Reihenfolge nach Gewicht für den Weg zum ersten echten Einsatz.

1. Nur die im Kurzfazit genannten Pfade sind auf dem echten Host gelaufen. Im Incus-Backend sind 147 nexusd-Operationen umgesetzt, 10 Stub und 5 nur im Vertrag; der Rest ist nur gegen Fake oder Incus-Mock getestet.
2. 0 von 747 API-Operationen (0 %) antworten noch 501 (Selbstregistrierung, Beta, Backlog B1).
3. Bereiche ohne eine einzige umgesetzte Operation: keine.
4. OS-Image (Debian 13, mkosi, A/B-Updates) ist im Repo, aber auf dem Host nicht als Update- und Rollback-Lauf dokumentiert; dm-verity ist nicht umgesetzt (Stufe 0 der Roadmap).
5. Mail (Stufe 3): Postfächer, Queue und Spam sind nur im Vertrag bzw. gegen Fake getestet (52 von 52 umgesetzte Operationen getestet). DNS (43 von 43) und Zertifikate sind umgesetzt, auf dem Host nicht verifiziert.
6. Sicherheitsstack: Einbruchsabwehr 14 von 14 Operationen getestet, WordPress 11 von 11. Auf dem Host nur das Signatur-Update in p-scan geprüft.
7. KI (37 von 37 getestet) und Automatisierungen (18 von 18 getestet) sind umgesetzt; auf dem Host nicht geprüft.
8. Dateimanager, Web-Terminal und SSH sind umgesetzt und gegen Fake oder Incus-Mock getestet; Laufzeiten (`runtime.install`) und Paketverwaltung (`package.*`) nur im Vertrag.
9. MCP-Server, Terraform-Provider und `nexus.yaml` fehlen (die CLI selbst passt zum aktuellen Vertrag).
10. Plesk-Importer, Fachsystem-Connectoren, VMs/GPU, Multi-Node-Failover, KI Ebene C: nur Roadmap; 13 offene Grundsatzentscheidungen (z. B. Rechtsform, Name, Budget).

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
| OS-Image (Debian 13, mkosi, UKI) | Stufe 0 | Dateien außer README in components/os-image: 49; Treffer „mkosi“ im Code: 23 | docs/architecture/os-image.md |
| A/B-Updates mit Rollback (systemd-sysupdate) | Stufe 0 | Treffer „sysupdate“ im Code: 38; nexusd-Op system.update.apply ist im Incus-Backend ein Stub | ADR-0001 |
| dm-verity / unveränderliches Root-Dateisystem | Stufe 0 | Treffer „dm-verity“ im Code: 2 | Konzept Kap. 5 |
| TUF-artige signierte Update-Kanäle (stable/candidate/edge) | Stufe 0–1 | Treffer „tuf“ als Wort im Code: 0; vorhanden ist ein Ed25519-signierter Feed (SignFeedCommand, UpdateChecker) | contracts/update-feed.md |
| sysext-Rollen / Erweiterungen als Systemabbilder | Stufe 1–4 | Treffer „sysext“ im Code: 2 | ADR-0015 |
| Dichte-Test mit 100 Zellen (Messbericht) | Stufe 0 | Kein Messbericht im Repository; nichts lief auf echter Hardware | docs/roadmap/first-30-days.md |
| Betrieb auf echtem Incus-Host (Host-Setup) | Stufe 0 | Debian-13-Host mit Incus, nexusd-Dienst und Cloudflare Tunnel läuft; verifiziert sind Host-Setup, p-edge, Tunnel, Server-Domain, temporäre Adressen, Projektzellen, Website-Deploys, MariaDB, Contao, Dateimanager, Web-Terminal, Cron, Snapshots, metrics.sample und p-scan-Signaturen (siehe Kurzfazit). Übrige Pfade ohne Host-Lauf | ADR-0014 |
| Plesk-Importer / Migration | Stufe 4 | Treffer „plesk“ im Code: 4 | docs/migration |
| VMs (Dedicated-Isolation als VM) und GPU-Nodes | Stufe 5 | Treffer „gpu“ im Code: 22 | Konzept Kap. 17 |
| MCP-Server | Stufe 4 | Treffer „mcp-server“ im Code: 0 | docs/api/README.md |
| Terraform-Provider / nexus.yaml | Stufe 5 | Treffer „terraform“ im Code: 0 | docs/api/README.md |
| KI Ebene C (KI als Kundenprodukt, GPU) | Stufe 5 (offen Nr. 7) | KI-Operationen im Vertrag, alle 501; kein Adapter-Code | ADR-0009 |
| Fachsystem-Connectoren (Clientportal, Invoice Ninja, Nextcloud, Plane) | Stufe 4 | Dateien außer README in components/connectors: 0 | docs/product/connectors.md |
| Multi-Node-Replikation, Failover | Stufe 5 | Mehrere Nodes sind im Vertrag/Control Plane vorgesehen (Join-Token, Umzug); Replikation/Failover ohne Code | Konzept Kap. 17 |
| White-Label, Marktplatz | Stufe 5 | Nur Branding-Einstellung (öffentlich); kein Marktplatz | Konzept Kap. 17 |
| Servicepläne veröffentlichen (Preis-Karten, Beta) | Backlog B1 | Nicht in Entwicklung; die 4 Selbstregistrierungs-Operationen antworten 501 | docs/roadmap/backlog.md |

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
| 11 | DNS: Zonen von Kunden im Cloudflare-Konto des Betreibers anlegen? | offen |
| 12 | DNS: Standard der Vorlagen-Vererbung | offen |
| 13 | DNS: Aufbewahrung der Zonen-Sicherungen | offen |
| 14 | DNS: Zeitplan des Abgleichs mit Cloudflare | offen |
| 15 | Container-Workloads (ADR-0028): Incus `lts-7.0` aus Zabbly (opt-in) | offen |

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
| 0009 | KI-Anbieter (Claude, OpenAI, Ollama lokal/extern), Modellzuweisung an Kunden | angenommen |
| 0010 | Projekt-Ebene (Zelle pro Projekt) unter dem Abonnement; Festung vor KI/Automatisierung; Fable-Prüfer | angenommen |
| 0011 | Umgebung = Zelle, Store-Form, Support-Zugriff, Reauth und zweite Signatur | angenommen |
| 0012 | Abrechnung als Connector (Stripe zuerst), generischer Billing-Vertrag; Zahlungsstatus nur aus Webhook/Abgleich | angenommen |
| 0013 | Integrationen: Admin-definierte, codefreie Connectoren (Routen, Aktionen, Karten, Dienstkonten); Kunden-Integrationen später per Planmerkmal | angenommen |
| 0014 | Hosting-Stack: Mail = Postfix + Dovecot + Rspamd in Mail-Zelle, Entwicklungs-Host mit Plattformzellen, Cloudflare Tunnel/Let's Encrypt, Synchronisation mehrerer Server | angenommen |
| 0015 | Erweiterungsbibliothek: Compose, npm, apt, sysext; nur in Zellen, geprüfte Lieferkette | angenommen |
| 0016 | Sicherheits- und Betriebs-Stack: Coraza-WAF (CRS 4), CrowdSec/Fail2Ban hinter einem Adapter, ClamAV+YARA, WP-CLI, restic-Ziele (S3 u. a.), Überwachung, CVE-Feeds, Lagezentrum | angenommen |
| 0017 | Prüfpunkt 1: eigene Genehmiger-Passkeys je Node, Auto-Snapshot vor Datenvernichtung, Firewall unabhängig von nexusd | angenommen |
| 0018 | Bearbeitbarer Store mit Installationsskripten (inkl. Nachtrag Updates) | angenommen |
| 0019 | Server-Domains und temporäre Adressen: einstufig `<name>.<Server-Domain>`, Platzhalter-Eintrag und -Zertifikat, Zufallsnamen, Ablauf | angenommen |
| 0020 | Webmail (Roundcube, nur in `p-mail`, Anmeldung per Einmal-Token ohne Passwort), Kalender und Kontakte (Radicale), Spam- und Virenprüfung (Rspamd + ClamAV) | angenommen |
| 0021 | Betreiberrollen (Administrator, Support, Techniker, Nur lesen, eigene) und `content.access`: Kundeninhalte ohne Support-Freigabe, jeder Zugriff protokolliert und für den Kunden sichtbar | angenommen, eigene Rollen durch feste Rollen abgelöst (HP-10), Prüfpunkt ausstehend |
| 0022 | Control Plane in Produktion: eigene Plattformzelle `p-panel` (Caddy, PHP-FPM, Worker, Timer), PostgreSQL in derselben Zelle (Unix-Socket, Peer), signiertes Release, Installation und Update mit Rückfall | angenommen, auf echtem Host ungetestet |
| 0023 | SSH/SFTP-Gateway als Reverse-Proxy: Anmeldung (Schlüssel/Passwort) in `p-ssh`, Sitzung in einem sshd der Projektzelle (nur `project`, nur Gateway-Schlüssel); kein Dateizugriff zwischen Zellen, kein chroot | angenommen, auf echtem Host ungetestet |
| 0024 | Datenbanken nur lokal erreichbar; Fernzugriff nur mit ausdrücklicher Freigabe je Abonnement | angenommen, auf echtem Host nicht erprobt |
| 0025 | DNS-Management mit Cloudflare-Anbieter, Vorlagen und Tunnel-Hostnamen | angenommen (Phasen 1–4 umgesetzt) |
| 0026 | Lokale KI in der Plattformzelle `p-ai` (Ollama nie auf dem Host) | angenommen, auf echtem Host nicht erprobt |
| 0027 | Break-glass System-Terminal: Root-Shell auf dem Host nur mit zweiter Signatur, aufgezeichnet und befristet | **überholt** (2026-12-06, HP-10: System-Terminal entfernt; `asRoot` in der Zelle bleibt) |
| 0028 | Container-Workloads (OCI-Images als Dienste) und Terminal in den Container | angenommen, auf echtem Host nicht erprobt |
| 0029 | Mehrknoten sicher: kein WireGuard, Worker nur über mTLS 1.3 mit `X25519MLKEM768` und gepinnten Schlüsseln, Beitritt per Datei mit Fingerabdruck-Vergleich, Aufnahme nur mit zweiter Signatur | angenommen, Phasen 0 bis 4 umgesetzt (gesperrt bis zur Abnahme) |
| 0030 | Eigene Compose-Stacks aus privaten Git-Repositories (nur Betreiber): Deploy-Key auf dem Server, gepinnter Host-Key von github.com, root-eigene Freigabe `approved-stacks`, strikte Compose-Teilmenge, ein Netz je Stack, Builds ohne Docker-Daemon | angenommen (2026-12-09), Phase 1 und Phase 2 (Control Plane und Panel) umgesetzt, Mock-getestet |
| 0031 | Private Git-Repositories für Kunden-Services: Deploy-Key je Service auf dem Server, Abruf außerhalb der Zelle in einer Wegwerf-Instanz (System-Container, kein OCI), nur GitHub mit gepinntem Host-Key, Schalter des Betreibers plus Zugangsschalter, Zugangsdaten in URLs verboten | angenommen, auf echtem Host nicht erprobt |

Alle ADRs sind Entscheidungen, keine Umsetzungsnachweise. Welche Teile umgesetzt sind, zeigt die Bereichstabelle.

## Anhang A: Alle API-Operationen

Spalten: **Impl.** ✓ = umgesetzt (nicht 501), 501 = Platzhalter, ? = nicht geroutet; **Test** ✓ = PHPUnit fragt den Pfad an; **Echt** ✓ = in `RealNexusdTest`; **UI** ✓ = eine UI-Seite ruft sie auf; **CLI** ✓ = ein CLI-Befehl ruft sie auf.

Achtung: 59 Operationen sind keinem Bereich zugeordnet (getPhpCatalog, updatePhpSettings, setPhpVersionEnabled, listPhpPlanPolicies, setPhpPlanPolicy, checkPhpSecurity, upgradePhpServices, applyPhpDefaults, listStacks, createStack, getStack, updateStack, deleteStack, updateStackConfig, getStackKey, deleteStackKey, rotateStackKey, inspectStack, listStackVariables, updateStackVariables, importStackVariables, deployStack, listStackRevisions, rollbackStack, controlStack, getStackStatus, getStackLogs, listStackDomains, createStackDomain, issueStackTemporaryAddress, getServicePhp, updateServicePhp, upgradeServicePhp, listStoreUpdates, listStoreItems, createStoreItem, importStoreItem, exportStoreItem, getStoreItemAdmin, updateStoreItem, deleteStoreItem, publishStoreItem, disableStoreItem, enableStoreItem, getStoreItemImageApproval, listStoreItemVersions, getStoreItemVersion, testRunStoreItem, listStoreItemInstallations, checkStoreScripts, listOperatorCapabilities, listOperatorRoles, updateOperatorRole, listOperators, getOperator, updateOperator, removeOperator, createOperatorPasswordLink, assignOperatorRole).

### Anmeldung, MFA, Passkeys, Sitzungen, Tokens

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `login` | POST `/api/v1/auth/login` | public | ✓ | ✓ | – | – | ✓ | Anmelden: Bearer-Token oder MFA-Challenge |
| `verifyMfa` | POST `/api/v1/auth/mfa/verify` | public | ✓ | ✓ | – | – | ✓ | MFA-Challenge beantworten |
| `getPasskeyLoginOptions` | POST `/api/v1/auth/passkey/options` | public | ✓ | ✓ | – | ✓ | – | WebAuthn-Optionen für die Anmeldung mit Passkey |
| `verifyPasskeyLogin` | POST `/api/v1/auth/passkey/verify` | public | ✓ | ✓ | – | – | – | Mit Passkey anmelden |
| `acceptInvitation` | POST `/api/v1/auth/accept-invitation` | public | ✓ | – | – | – | – | Einladung annehmen (Passwort setzen) |
| `checkPasswordLink` | POST `/api/v1/auth/set-password/check` | public | ✓ | ✓ | – | ✓ | – | Link zum Passwort-Setzen ansehen (ohne ihn zu verbrauchen) |
| `setPassword` | POST `/api/v1/auth/set-password` | public | ✓ | ✓ | – | ✓ | – | Passwort mit einem Einmal-Link setzen und anmelden |
| `requestPasswordReset` | POST `/api/v1/auth/password-reset` | public | ✓ | ✓ | – | ✓ | – | Passwort vergessen: Link per E-Mail anfordern |
| `logout` | POST `/api/v1/auth/logout` | authenticated | ✓ | ✓ | – | – | ✓ | Abmelden, aktuelles Token widerrufen |
| `reauth` | POST `/api/v1/auth/reauth` | authenticated | ✓ | ✓ | – | – | – | Erneut bestätigen (für sensible Aktionen) |
| `getReauthPasskeyOptions` | POST `/api/v1/auth/reauth/passkey-options` | authenticated | ✓ | ✓ | – | – | – | WebAuthn-Optionen für die erneute Bestätigung |
| `createApprovalChallenge` | POST `/api/v1/auth/approval-challenge` | authenticated | ✓ | ✓ | ✓ | – | – | Challenge für eine zweite Signatur (unumkehrbare Aktion) |
| `createApproverRegistration` | POST `/api/v1/auth/approver-registration` | system.purge | ✓ | ✓ | – | ✓ | – | Freigabe-Passkey einrichten (Link zur Freigabeseite, Registrierungsmodus) |
| `getMe` | GET `/api/v1/me` | authenticated | ✓ | ✓ | – | – | ✓ | Eigenes Profil |
| `updateMe` | PATCH `/api/v1/me` | authenticated | ✓ | ✓ | – | – | – | Profil ändern |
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
| `regenerateRecoveryCodes` | POST `/api/v1/me/mfa/recovery-codes` | authenticated | ✓ | ✓ | – | ✓ | – | Wiederherstellungscodes neu erzeugen |
| `listPasskeys` | GET `/api/v1/me/passkeys` | authenticated | ✓ | ✓ | – | ✓ | – | Eigene Passkeys |
| `registerPasskey` | POST `/api/v1/me/passkeys` | authenticated | ✓ | ✓ | – | ✓ | – | Passkey registrieren (Abschluss) |
| `getPasskeyRegistrationOptions` | POST `/api/v1/me/passkeys/options` | authenticated | ✓ | ✓ | – | ✓ | – | WebAuthn-Optionen für die Registrierung |
| `getDeletionPolicy` | GET `/api/v1/me/deletion-policy` | authenticated | ✓ | ✓ | – | ✓ | – | Geltende Löschrichtlinie (Grund, Bestätigungsart) |
| `deletePasskey` | DELETE `/api/v1/me/passkeys/{passkeyId}` | authenticated | ✓ | ✓ | – | ✓ | – | Passkey entfernen |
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
| `getJobLog` | GET `/api/v1/jobs/{jobId}/log` | authenticated | ✓ | ✓ | – | – | – | Protokoll eines Jobs abrufen |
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
| `updateCustomer` | PATCH `/api/v1/customers/{customerId}` | customer.update | ✓ | ✓ | – | ✓ | – | Kunden ändern |
| `deleteCustomer` | DELETE `/api/v1/customers/{customerId}` | customer.delete | ✓ | ✓ | – | – | ✓ | Kunden löschen (Plan, dann bestätigen) |
| `suspendCustomer` | POST `/api/v1/customers/{customerId}/suspend` | customer.suspend | ✓ | ✓ | – | ✓ | – | Kunden sperren (Plan, dann bestätigen) |
| `resumeCustomer` | POST `/api/v1/customers/{customerId}/resume` | customer.suspend | ✓ | ✓ | – | ✓ | – | Kunden entsperren (Plan, dann bestätigen) |
| `listCustomerUsers` | GET `/api/v1/customers/{customerId}/users` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Benutzer des Kunden auflisten |
| `inviteCustomerUser` | POST `/api/v1/customers/{customerId}/users` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Benutzer einladen |
| `createCustomerUserPasswordLink` | POST `/api/v1/customers/{customerId}/users/{userId}/password-link` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Passwort-Link für einen Kundenbenutzer senden oder kopieren |
| `getCustomerUser` | GET `/api/v1/customers/{customerId}/users/{userId}` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Einen Kundenbenutzer ansehen (Rolle, Status, zweiter Faktor, letzte Anmeldung) |
| `updateCustomerUser` | PATCH `/api/v1/customers/{customerId}/users/{userId}` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Kundenbenutzer ändern: Rolle, Name, deaktivieren / reaktivieren |
| `removeCustomerUser` | DELETE `/api/v1/customers/{customerId}/users/{userId}` | customer.users.manage | ✓ | ✓ | – | ✓ | – | Benutzer vom Kunden entfernen (Plan, dann bestätigen) |
| `listPlans` | GET `/api/v1/plans` | serviceplan.read | ✓ | ✓ | – | ✓ | ✓ | Servicepläne auflisten |
| `createPlan` | POST `/api/v1/plans` | serviceplan.manage | ✓ | ✓ | – | ✓ | – | Serviceplan anlegen |
| `getPlan` | GET `/api/v1/plans/{planId}` | serviceplan.read | ✓ | ✓ | – | – | – | Serviceplan abrufen |
| `updatePlan` | PUT `/api/v1/plans/{planId}` | serviceplan.manage | ✓ | ✓ | – | ✓ | – | Serviceplan ersetzen |
| `deletePlan` | DELETE `/api/v1/plans/{planId}` | serviceplan.manage | ✓ | ✓ | – | ✓ | – | Serviceplan löschen |
| `listSubscriptions` | GET `/api/v1/subscriptions` | subscription.read | ✓ | ✓ | – | ✓ | ✓ | Abonnements auflisten |
| `createSubscription` | POST `/api/v1/subscriptions` | subscription.create | ✓ | ✓ | ✓ | ✓ | ✓ | Abonnement anlegen |
| `getSubscription` | GET `/api/v1/subscriptions/{subscriptionId}` | subscription.read | ✓ | ✓ | – | ✓ | ✓ | Abonnement abrufen |
| `updateSubscription` | PATCH `/api/v1/subscriptions/{subscriptionId}` | subscription.update | ✓ | ✓ | – | ✓ | – | Abonnement umbenennen |
| `deleteSubscription` | DELETE `/api/v1/subscriptions/{subscriptionId}` | subscription.delete | ✓ | ✓ | – | ✓ | ✓ | Abonnement löschen (Plan, dann bestätigen) |
| `purgeSubscriptionNow` | POST `/api/v1/subscriptions/{subscriptionId}/purge-now` | system.purge | ✓ | ✓ | – | ✓ | – | Abonnement sofort endgültig löschen (Plan, dann bestätigen) |
| `retrySubscriptionProvision` | POST `/api/v1/subscriptions/{subscriptionId}/retry-provision` | subscription.create | ✓ | ✓ | – | ✓ | – | Einrichtung erneut starten |
| `changeSubscriptionPlan` | POST `/api/v1/subscriptions/{subscriptionId}/change-plan` | subscription.limits | ✓ | ✓ | – | ✓ | – | Serviceplan wechseln (Plan, dann bestätigen) |
| `setSubscriptionLimitOverrides` | PUT `/api/v1/subscriptions/{subscriptionId}/limit-overrides` | subscription.limits | ✓ | ✓ | – | ✓ | – | Limits überschreiben (Plan, dann bestätigen) |
| `setSubscriptionAccessOverrides` | PUT `/api/v1/subscriptions/{subscriptionId}/access-overrides` | subscription.limits | ✓ | ✓ | – | ✓ | – | Zugangsschalter des Abonnements überschreiben |
| `suspendSubscription` | POST `/api/v1/subscriptions/{subscriptionId}/suspend` | subscription.suspend | ✓ | ✓ | – | ✓ | – | Abonnement sperren (Plan, dann bestätigen) |
| `resumeSubscription` | POST `/api/v1/subscriptions/{subscriptionId}/resume` | subscription.suspend | ✓ | ✓ | – | ✓ | – | Abonnement entsperren (Plan, dann bestätigen) |
| `listSubscriptionMembers` | GET `/api/v1/subscriptions/{subscriptionId}/members` | subscription.members.manage | ✓ | ✓ | – | ✓ | – | Team des Abonnements auflisten |
| `addSubscriptionMember` | POST `/api/v1/subscriptions/{subscriptionId}/members` | subscription.members.manage | ✓ | ✓ | – | ✓ | – | Mitglied hinzufügen oder einladen |
| `createSubscriptionMemberPasswordLink` | POST `/api/v1/subscriptions/{subscriptionId}/members/{userId}/password-link` | subscription.members.manage | ✓ | ✓ | – | ✓ | – | Passwort-Link für ein Teammitglied senden oder kopieren |
| `getSubscriptionMember` | GET `/api/v1/subscriptions/{subscriptionId}/members/{userId}` | subscription.members.manage | ✓ | ✓ | – | ✓ | – | Ein Teammitglied ansehen (Rolle, Status, zweiter Faktor, letzte Anmeldung) |
| `updateSubscriptionMember` | PATCH `/api/v1/subscriptions/{subscriptionId}/members/{userId}` | subscription.members.manage | ✓ | ✓ | – | ✓ | – | Teammitglied ändern: Rolle, deaktivieren / reaktivieren |
| `removeSubscriptionMember` | DELETE `/api/v1/subscriptions/{subscriptionId}/members/{userId}` | subscription.members.manage | ✓ | ✓ | – | ✓ | – | Mitglied entfernen (Plan, dann bestätigen) |
| `getSubscriptionSecuritySettings` | GET `/api/v1/subscriptions/{subscriptionId}/security-settings` | subscription.security.manage | ✓ | ✓ | – | – | – | Sicherheitseinstellungen des Abonnements |
| `setSubscriptionSecuritySettings` | PUT `/api/v1/subscriptions/{subscriptionId}/security-settings` | subscription.security.manage | ✓ | ✓ | – | – | – | Sicherheitseinstellungen setzen |

### Projekte & Umgebungen

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listSubscriptionProjects` | GET `/api/v1/subscriptions/{subscriptionId}/projects` | project.read | ✓ | ✓ | ✓ | ✓ | – | Projekte eines Abonnements |
| `createProject` | POST `/api/v1/subscriptions/{subscriptionId}/projects` | project.create | ✓ | ✓ | – | ✓ | ✓ | Projekt anlegen |
| `listProjects` | GET `/api/v1/projects` | project.read | ✓ | ✓ | – | ✓ | ✓ | Projekte auflisten |
| `createOwnerProject` | POST `/api/v1/projects` | project.create | ✓ | ✓ | – | ✓ | – | Projekt im Einzelbetrieb anlegen |
| `getProject` | GET `/api/v1/projects/{projectId}` | project.read | ✓ | ✓ | ✓ | ✓ | ✓ | Projekt abrufen |
| `updateProject` | PATCH `/api/v1/projects/{projectId}` | project.manage | ✓ | ✓ | ✓ | ✓ | – | Projekt ändern |
| `deleteProject` | DELETE `/api/v1/projects/{projectId}` | project.delete | ✓ | ✓ | ✓ | ✓ | ✓ | Projekt löschen markieren (Plan, dann bestätigen) |
| `undeleteProject` | POST `/api/v1/projects/{projectId}/undelete` | project.delete | ✓ | ✓ | ✓ | ✓ | – | Gelöschtes Projekt wiederherstellen |
| `purgeProject` | POST `/api/v1/projects/{projectId}/purge` | project.delete | ✓ | ✓ | – | ✓ | ✓ | Projekt endgültig löschen (Plan, dann bestätigen) |
| `purgeEnvironmentNow` | POST `/api/v1/environments/{environmentId}/purge-now` | system.purge | ✓ | ✓ | – | ✓ | – | Umgebung sofort endgültig löschen (Plan, dann bestätigen) |
| `purgeProjectNow` | POST `/api/v1/projects/{projectId}/purge-now` | system.purge | ✓ | ✓ | – | ✓ | – | Projekt sofort endgültig löschen (Plan, dann bestätigen) |
| `moveProject` | POST `/api/v1/projects/{projectId}/move` | project.move | ✓ | ✓ | – | ✓ | – | Projekt auf anderen Node verschieben (Plan, dann bestätigen) |
| `getProjectEgress` | GET `/api/v1/projects/{projectId}/egress` | project.read | ✓ | ✓ | – | ✓ | – | Ausgangssperre des Projekts |
| `setProjectEgress` | PUT `/api/v1/projects/{projectId}/egress` | project.manage | ✓ | ✓ | – | ✓ | – | Ausgangssperre des Projekts setzen |
| `listEnvironments` | GET `/api/v1/projects/{projectId}/environments` | project.read | ✓ | ✓ | ✓ | ✓ | ✓ | Umgebungen eines Projekts |
| `createEnvironment` | POST `/api/v1/projects/{projectId}/environments` | project.manage | ✓ | ✓ | – | ✓ | ✓ | Umgebung anlegen (Plan, dann bestätigen) |
| `getEnvironment` | GET `/api/v1/environments/{environmentId}` | project.read | ✓ | ✓ | – | ✓ | ✓ | Umgebung abrufen |
| `updateEnvironment` | PATCH `/api/v1/environments/{environmentId}` | project.manage | ✓ | ✓ | – | ✓ | – | Umgebung ändern |
| `deleteEnvironment` | DELETE `/api/v1/environments/{environmentId}` | project.manage | ✓ | ✓ | – | ✓ | ✓ | Umgebung löschen markieren (Plan, dann bestätigen) |
| `resetEnvironment` | POST `/api/v1/environments/{environmentId}/reset` | project.delete | ✓ | ✓ | – | ✓ | – | Umgebung zurücksetzen: alle Services löschen (Plan, dann bestätigen) |
| `undeleteEnvironment` | POST `/api/v1/environments/{environmentId}/undelete` | project.manage | ✓ | ✓ | – | ✓ | – | Gelöschte Umgebung wiederherstellen |
| `purgeEnvironment` | POST `/api/v1/environments/{environmentId}/purge` | project.delete | ✓ | ✓ | – | ✓ | ✓ | Umgebung endgültig löschen (Plan, dann bestätigen) |
| `promoteEnvironment` | POST `/api/v1/environments/{environmentId}/promote` | project.manage | ✓ | ✓ | – | ✓ | ✓ | Stand auf Produktion übernehmen (Plan, dann bestätigen) |
| `getEnvironmentEgress` | GET `/api/v1/environments/{environmentId}/egress` | project.read | ✓ | ✓ | – | ✓ | – | Ausgangssperre der Umgebung |
| `setEnvironmentEgress` | PUT `/api/v1/environments/{environmentId}/egress` | project.manage | ✓ | ✓ | – | ✓ | – | Ausgangssperre der Umgebung setzen |
| `checkCompose` | POST `/api/v1/environments/{environmentId}/compose-check` | service.manage | ✓ | ✓ | – | ✓ | – | Compose-Datei gegen die Regeln prüfen (Trockenlauf) |
| `listEnvironmentVariables` | GET `/api/v1/environments/{environmentId}/variables` | service.env.read | ✓ | – | – | ✓ | – | Gemeinsame Variablen der Umgebung auflisten |
| `patchEnvironmentVariables` | PATCH `/api/v1/environments/{environmentId}/variables` | service.env.write | ✓ | – | – | ✓ | – | Gemeinsame Variablen setzen und entfernen (Plan, dann bestätigen) |

### Services & Deployments (Websites, Apps, Datenbanken)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listServices` | GET `/api/v1/services` | service.read | ✓ | ✓ | – | ✓ | ✓ | Services auflisten |
| `createService` | POST `/api/v1/environments/{environmentId}/services` | service.manage | ✓ | ✓ | ✓ | ✓ | ✓ | Service anlegen |
| `getService` | GET `/api/v1/services/{serviceId}` | service.read | ✓ | ✓ | ✓ | ✓ | ✓ | Service abrufen |
| `updateService` | PATCH `/api/v1/services/{serviceId}` | service.manage | ✓ | ✓ | ✓ | ✓ | – | Service-Einstellungen ändern |
| `deleteService` | DELETE `/api/v1/services/{serviceId}` | service.manage | ✓ | ✓ | – | ✓ | ✓ | Service löschen (Plan, dann bestätigen) |
| `updateStoreService` | POST `/api/v1/services/{serviceId}/store-update` | service.manage | ✓ | ✓ | – | – | – | Dienst aus einer Store-Vorlage aktualisieren (Plan, dann bestätigen) |
| `reinstallStoreService` | POST `/api/v1/services/{serviceId}/store-reinstall` | service.manage | ✓ | ✓ | – | – | – | Neue Version neben dem alten Dienst installieren (geführte Migration, Plan, dann bestätigen) |
| `startService` | POST `/api/v1/services/{serviceId}/start` | service.control | ✓ | ✓ | – | – | ✓ | Service starten |
| `stopService` | POST `/api/v1/services/{serviceId}/stop` | service.control | ✓ | ✓ | – | – | ✓ | Service stoppen |
| `restartService` | POST `/api/v1/services/{serviceId}/restart` | service.control | ✓ | ✓ | – | ✓ | ✓ | Service neu starten |
| `getServiceHealth` | GET `/api/v1/services/{serviceId}/health` | service.read | ✓ | ✓ | – | ✓ | – | Gesundheit des Services |
| `getServiceLogs` | GET `/api/v1/services/{serviceId}/logs` | service.logs | ✓ | ✓ | – | ✓ | ✓ | Logzeilen abrufen |
| `listServiceEnv` | GET `/api/v1/services/{serviceId}/env` | service.env.read | ✓ | ✓ | – | ✓ | ✓ | Umgebungsvariablen auflisten |
| `patchServiceEnv` | PATCH `/api/v1/services/{serviceId}/env` | service.env.write | ✓ | ✓ | – | ✓ | ✓ | Umgebungsvariablen setzen und entfernen |
| `getServiceEffectiveEnv` | GET `/api/v1/services/{serviceId}/env/effective` | service.env.read | ✓ | ✓ | – | ✓ | – | Wirksame Umgebung eines Services mit Quelle |
| `listDeployments` | GET `/api/v1/services/{serviceId}/deployments` | service.read | ✓ | ✓ | ✓ | ✓ | ✓ | Deployment-Historie |
| `createDeployment` | POST `/api/v1/services/{serviceId}/deployments` | service.deploy | ✓ | ✓ | – | ✓ | ✓ | Deployment starten |
| `createServiceUpload` | POST `/api/v1/services/{serviceId}/upload-link` | service.deploy | ✓ | ✓ | – | ✓ | – | Adresse für das Hochladen eines Archivs (ZIP, tar.gz) |
| `inspectServiceUpload` | GET `/api/v1/services/{serviceId}/uploads/{uploadId}` | service.deploy | ✓ | ✓ | – | ✓ | – | Hochgeladenes Archiv ansehen (ohne Entpacken) |
| `getDeployment` | GET `/api/v1/services/{serviceId}/deployments/{deploymentId}` | service.read | ✓ | – | – | – | – | Deployment abrufen |
| `rollbackService` | POST `/api/v1/services/{serviceId}/rollback` | service.deploy | ✓ | ✓ | – | ✓ | ✓ | Rollback (Plan, dann bestätigen) |
| `createDatabaseAdminSession` | POST `/api/v1/services/{serviceId}/database/admin-session` | database.admin | ✓ | ✓ | – | ✓ | – | Datenbank im Browser verwalten (phpMyAdmin / Adminer) – kurzlebige Sitzung |
| `deleteDatabaseAdminSession` | DELETE `/api/v1/services/{serviceId}/database/admin-session` | database.admin | ✓ | ✓ | – | ✓ | – | Datenbank-Verwaltungssitzung beenden |
| `rotateDatabasePassword` | POST `/api/v1/services/{serviceId}/database/rotate-password` | service.manage | ✓ | ✓ | – | ✓ | – | Datenbankpasswort erneuern (Plan, dann bestätigen) |
| `getDatabaseExternalAccess` | GET `/api/v1/services/{serviceId}/database/external-access` | service.read | ✓ | ✓ | – | ✓ | – | Zugriff von außen auf eine Datenbank lesen |
| `setDatabaseExternalAccess` | PUT `/api/v1/services/{serviceId}/database/external-access` | service.manage | ✓ | ✓ | – | ✓ | – | Zugriff von außen ein- oder ausschalten (Plan, dann bestätigen) |
| `listServicePorts` | GET `/api/v1/services/{serviceId}/ports` | service.read | ✓ | – | – | ✓ | – | Öffentliche Ports eines Dienstes auflisten |
| `createServicePort` | POST `/api/v1/services/{serviceId}/ports` | service.manage | ✓ | – | – | ✓ | – | Öffentlichen Port eines Dienstes freigeben |
| `deleteServicePort` | DELETE `/api/v1/services/{serviceId}/ports/{portId}` | service.manage | ✓ | – | – | ✓ | – | Öffentlichen Port eines Dienstes schließen |
| `getEnvironmentPrivateGit` | GET `/api/v1/environments/{environmentId}/private-git` | service.read | ✓ | – | – | ✓ | – | Sind private Git-Repos hier erlaubt? |
| `getServiceGitKey` | GET `/api/v1/services/{serviceId}/git-key` | service.read | ✓ | ✓ | – | ✓ | – | Deploy-Key eines Services mit privatem Git-Repo |
| `deleteServiceGitKey` | DELETE `/api/v1/services/{serviceId}/git-key` | service.manage | ✓ | ✓ | – | ✓ | – | Deploy-Key löschen und den privaten Modus beenden |
| `rotateServiceGitKey` | POST `/api/v1/services/{serviceId}/git-key/rotate` | service.manage | ✓ | ✓ | – | ✓ | – | Deploy-Key erneuern |
| `checkServiceGitKey` | POST `/api/v1/services/{serviceId}/git-key/check` | service.manage | ✓ | ✓ | – | ✓ | – | Verbindung prüfen |
| `updateServiceDocumentRoot` | PUT `/api/v1/services/{serviceId}/document-root` | service.manage | ✓ | ✓ | – | ✓ | – | Startverzeichnis einer Website ändern (Plan, dann bestätigen) |
| `getServiceWebSettings` | GET `/api/v1/services/{serviceId}/web-settings` | service.read | ✓ | ✓ | – | ✓ | – | Webserver-Einstellungen eines Services |
| `updateServiceWebSettings` | PUT `/api/v1/services/{serviceId}/web-settings` | service.manage | ✓ | ✓ | – | ✓ | – | Webserver-Einstellungen ändern (Plan, dann bestätigen) |
| `setServiceMaintenance` | PUT `/api/v1/services/{serviceId}/maintenance` | service.manage | ✓ | ✓ | – | ✓ | – | Wartungsmodus ein- oder ausschalten (Plan, dann bestätigen) |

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
| `updateDnsProvider` | PATCH `/api/v1/dns/providers/{dnsProviderId}` | dns.provider.manage | ✓ | ✓ | – | – | – | DNS-Anbieter ändern |
| `deleteDnsProvider` | DELETE `/api/v1/dns/providers/{dnsProviderId}` | dns.provider.manage | ✓ | ✓ | – | – | – | DNS-Anbieter entfernen (Plan, dann bestätigen) |
| `testDnsProvider` | POST `/api/v1/dns/providers/{dnsProviderId}/test` | dns.provider.manage | ✓ | ✓ | – | – | – | Zugang des Anbieters prüfen |
| `listDnsProviderZones` | GET `/api/v1/dns/providers/{dnsProviderId}/zones` | dns.provider.manage | ✓ | ✓ | – | – | – | Zonen im Konto des Anbieters auflisten (Betreiber) |
| `importDnsProviderZone` | POST `/api/v1/dns/providers/{dnsProviderId}/zones` | dns.provider.manage | ✓ | ✓ | – | – | – | Zone aus dem Konto des Anbieters importieren (Betreiber) |
| `listDnsTemplates` | GET `/api/v1/dns/templates` | dns.read | ✓ | ✓ | – | ✓ | – | DNS-Vorlagen auflisten |
| `createDnsTemplate` | POST `/api/v1/dns/templates` | dns.template.manage | ✓ | ✓ | – | – | – | DNS-Vorlage anlegen (Betreiber) |
| `getDnsTemplate` | GET `/api/v1/dns/templates/{templateId}` | dns.read | ✓ | ✓ | – | – | – | DNS-Vorlage abrufen |
| `updateDnsTemplate` | PATCH `/api/v1/dns/templates/{templateId}` | dns.template.manage | ✓ | ✓ | – | – | – | DNS-Vorlage ändern (neue Version) |
| `deleteDnsTemplate` | DELETE `/api/v1/dns/templates/{templateId}` | dns.template.manage | ✓ | ✓ | – | – | – | DNS-Vorlage archivieren (Plan, dann bestätigen) |
| `copyDnsTemplate` | POST `/api/v1/dns/templates/{templateId}/copy` | dns.template.manage | ✓ | ✓ | – | – | – | DNS-Vorlage kopieren (Betreiber) |
| `listDnsTunnels` | GET `/api/v1/dns/tunnels` | dns.tunnel.read | ✓ | ✓ | – | – | – | Cloudflare-Tunnel auflisten |
| `syncDnsTunnels` | POST `/api/v1/dns/tunnels/sync` | dns.tunnel.manage | ✓ | ✓ | – | – | – | Tunnel und Hostnamen mit Cloudflare abgleichen |
| `updateDnsTunnel` | PATCH `/api/v1/dns/tunnels/{tunnelId}` | dns.tunnel.manage | ✓ | ✓ | – | – | – | Tunnel einem Kunden oder Abonnement zuweisen |
| `assignDnsTunnelHostname` | POST `/api/v1/dns/tunnels/{tunnelId}/hostnames` | dns.tunnel.manage | ✓ | ✓ | – | – | – | Hostnamen einem Tunnel zuordnen (Plan, dann bestätigen) |
| `unassignDnsTunnelHostname` | DELETE `/api/v1/dns/tunnels/{tunnelId}/hostnames/{hostnameId}` | dns.tunnel.manage | ✓ | ✓ | – | – | – | Hostnamen vom Tunnel lösen (Plan, dann bestätigen) |
| `listDnsZones` | GET `/api/v1/dns/zones` | dns.read | ✓ | ✓ | – | – | ✓ | DNS-Zonen auflisten |
| `createDnsZone` | POST `/api/v1/dns/zones` | dns.manage | ✓ | ✓ | – | ✓ | – | DNS-Zone anlegen |
| `getDnsZone` | GET `/api/v1/dns/zones/{zoneId}` | dns.read | ✓ | ✓ | – | ✓ | – | DNS-Zone abrufen |
| `updateDnsZone` | PATCH `/api/v1/dns/zones/{zoneId}` | dns.manage | ✓ | ✓ | – | – | – | DNS-Zone ändern (DNSSEC, Mail-Verwaltung) |
| `deleteDnsZone` | DELETE `/api/v1/dns/zones/{zoneId}` | dns.manage | ✓ | ✓ | – | – | – | DNS-Zone löschen (Plan, dann bestätigen) |
| `listDnsRecords` | GET `/api/v1/dns/zones/{zoneId}/records` | dns.read | ✓ | ✓ | – | ✓ | ✓ | Einträge einer Zone auflisten |
| `createDnsRecord` | POST `/api/v1/dns/zones/{zoneId}/records` | dns.manage | ✓ | ✓ | – | ✓ | ✓ | Eintrag anlegen |
| `getDnsRecord` | GET `/api/v1/dns/zones/{zoneId}/records/{recordId}` | dns.read | ✓ | ✓ | – | – | – | Eintrag abrufen |
| `updateDnsRecord` | PATCH `/api/v1/dns/zones/{zoneId}/records/{recordId}` | dns.manage | ✓ | ✓ | – | ✓ | – | Eintrag ändern |
| `deleteDnsRecord` | DELETE `/api/v1/dns/zones/{zoneId}/records/{recordId}` | dns.manage | ✓ | ✓ | – | ✓ | ✓ | Eintrag löschen (Plan, dann bestätigen) |
| `applyDnsTemplate` | POST `/api/v1/dns/zones/{zoneId}/apply-template` | dns.manage | ✓ | ✓ | – | ✓ | – | Zonen-Vorlagen anwenden (Plan, dann bestätigen) |
| `importDnsZone` | POST `/api/v1/dns/zones/{zoneId}/import` | dns.manage | ✓ | ✓ | – | ✓ | – | Zonendatei importieren (Plan, dann bestätigen) |
| `exportDnsZone` | GET `/api/v1/dns/zones/{zoneId}/export` | dns.read | ✓ | ✓ | – | ✓ | – | Zonendatei exportieren |
| `checkDnsZone` | POST `/api/v1/dns/zones/{zoneId}/check` | dns.manage | ✓ | ✓ | – | ✓ | – | Verbreitung und Delegation prüfen |
| `syncDnsZone` | POST `/api/v1/dns/zones/{zoneId}/sync` | dns.manage | ✓ | ✓ | – | ✓ | – | Zone erneut abgleichen |
| `reconcileDnsZone` | POST `/api/v1/dns/zones/{zoneId}/reconcile` | dns.manage | ✓ | ✓ | – | ✓ | – | Zone mit dem Anbieter abgleichen (Ist-Zustand lesen) |
| `getDnsZoneDrift` | GET `/api/v1/dns/zones/{zoneId}/drift` | dns.manage | ✓ | ✓ | – | ✓ | – | Abweichungen zwischen Plattform und Anbieter anzeigen |
| `resolveDnsRecordDrift` | POST `/api/v1/dns/zones/{zoneId}/records/{recordId}/resolve` | dns.manage | ✓ | ✓ | – | ✓ | – | Abweichung eines Eintrags auflösen |
| `listDnsZoneSnapshots` | GET `/api/v1/dns/zones/{zoneId}/snapshots` | dns.read | ✓ | ✓ | – | ✓ | – | Sicherungen des Zonenstands auflisten |
| `restoreDnsZoneSnapshot` | POST `/api/v1/dns/zones/{zoneId}/snapshots/{snapshotId}/restore` | dns.manage | ✓ | ✓ | – | ✓ | – | Zonenstand wiederherstellen (Plan, dann bestätigen) |
| `listDnsZoneTemplates` | GET `/api/v1/dns/zones/{zoneId}/templates` | dns.read | ✓ | ✓ | – | ✓ | – | Zugewiesene Vorlagen einer Zone auflisten |
| `assignDnsZoneTemplate` | POST `/api/v1/dns/zones/{zoneId}/templates` | dns.manage | ✓ | ✓ | – | ✓ | – | Vorlage einer Zone oder Subdomain zuweisen |
| `unassignDnsZoneTemplate` | DELETE `/api/v1/dns/zones/{zoneId}/templates/{assignmentId}` | dns.manage | ✓ | ✓ | – | ✓ | – | Zuweisung einer Vorlage aufheben |
| `previewDnsZoneTemplates` | POST `/api/v1/dns/zones/{zoneId}/template-preview` | dns.manage | ✓ | ✓ | – | ✓ | – | Änderungsübersicht der Vorlagen-Synchronisierung (Vorschau) |

### Zertifikate (Let's Encrypt, eigene)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listCertificates` | GET `/api/v1/certificates` | certificate.read | ✓ | ✓ | – | ✓ | – | Zertifikate auflisten |
| `createCertificate` | POST `/api/v1/certificates` | certificate.manage | ✓ | ✓ | – | – | – | Zertifikat beantragen |
| `uploadCustomCertificate` | POST `/api/v1/certificates/custom` | certificate.manage | ✓ | ✓ | – | – | – | Eigenes Zertifikat hochladen |
| `getCertificate` | GET `/api/v1/certificates/{certificateId}` | certificate.read | ✓ | ✓ | – | – | – | Zertifikat abrufen |
| `updateCertificate` | PATCH `/api/v1/certificates/{certificateId}` | certificate.manage | ✓ | ✓ | – | – | – | Zertifikat-Einstellungen ändern |
| `deleteCertificate` | DELETE `/api/v1/certificates/{certificateId}` | certificate.manage | ✓ | ✓ | – | – | – | Zertifikat entfernen (Plan, dann bestätigen) |
| `renewCertificate` | POST `/api/v1/certificates/{certificateId}/renew` | certificate.manage | ✓ | ✓ | – | – | – | Erneuern jetzt anstoßen |

### Mail (Server, Domains, Postfächer, Spam)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listMailServers` | GET `/api/v1/mail/servers` | mailserver.read | ✓ | ✓ | – | ✓ | – | Mail-Server auflisten (Betreiber) |
| `createMailServer` | POST `/api/v1/mail/servers` | mailserver.manage | ✓ | ✓ | – | – | – | Mail-Server anlegen |
| `setupLocalMailServer` | POST `/api/v1/mail/servers/local` | mailserver.manage | ✓ | ✓ | – | ✓ | – | Lokalen Mail-Server einrichten |
| `getMailServer` | GET `/api/v1/mail/servers/{mailServerId}` | mailserver.read | ✓ | ✓ | – | – | – | Mail-Server abrufen |
| `updateMailServer` | PATCH `/api/v1/mail/servers/{mailServerId}` | mailserver.manage | ✓ | ✓ | – | – | – | Mail-Server ändern |
| `deleteMailServer` | DELETE `/api/v1/mail/servers/{mailServerId}` | mailserver.manage | ✓ | ✓ | – | – | – | Mail-Server entfernen (Plan, dann bestätigen) |
| `checkMailServer` | POST `/api/v1/mail/servers/{mailServerId}/check` | mailserver.manage | ✓ | ✓ | – | – | – | Mail-Server prüfen (PTR, Port 25, TLS, Selbsttest) |
| `testMailRelay` | POST `/api/v1/mail/servers/{mailServerId}/relay/test` | mailserver.manage | ✓ | ✓ | – | – | – | Ausgehendes Relay testen (Testmail) |
| `setMailReplication` | PUT `/api/v1/mail/servers/{mailServerId}/replication` | mailserver.manage | ✓ | ✓ | – | – | – | Replikation zu einem Standby setzen |
| `getMailQueue` | GET `/api/v1/mail/servers/{mailServerId}/queue` | mailserver.read | ✓ | ✓ | – | – | – | Mailwarteschlange und Replikationsstatus |
| `listMailDomains` | GET `/api/v1/mail/domains` | mail.read | ✓ | ✓ | – | ✓ | – | Mail-Domains auflisten |
| `createMailDomain` | POST `/api/v1/mail/domains` | mail.manage | ✓ | ✓ | – | ✓ | – | Mail für eine Domain aktivieren |
| `getMailDomain` | GET `/api/v1/mail/domains/{mailDomainId}` | mail.read | ✓ | ✓ | – | ✓ | – | Mail-Domain abrufen |
| `updateMailDomain` | PATCH `/api/v1/mail/domains/{mailDomainId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Mail-Domain ändern (Sammelpostfach, Limits) |
| `deleteMailDomain` | DELETE `/api/v1/mail/domains/{mailDomainId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Mail für die Domain abschalten (Plan, dann bestätigen) |
| `publishMailDomainDns` | POST `/api/v1/mail/domains/{mailDomainId}/dns` | mail.manage | ✓ | ✓ | – | – | – | DNS-Einträge der Mail-Domain automatisch setzen (Plan, dann bestätigen) |
| `purgeMailDomainNow` | POST `/api/v1/mail/domains/{mailDomainId}/purge-now` | system.purge | ✓ | ✓ | – | ✓ | – | Mail-Domain sofort endgültig löschen (Plan, dann bestätigen) |
| `rotateMailDkim` | POST `/api/v1/mail/domains/{mailDomainId}/dkim/rotate` | mail.manage | ✓ | ✓ | – | ✓ | – | DKIM-Schlüssel rotieren (Plan, dann bestätigen) |
| `getMailClientSetup` | GET `/api/v1/mail/domains/{mailDomainId}/client-setup` | mail.read | ✓ | ✓ | – | ✓ | – | Einrichtungsdaten für Mailprogramme |
| `getMailSpamSettings` | GET `/api/v1/mail/domains/{mailDomainId}/spam` | mail.read | ✓ | ✓ | – | ✓ | – | Spam-Einstellungen lesen |
| `setMailSpamSettings` | PUT `/api/v1/mail/domains/{mailDomainId}/spam` | mail.manage | ✓ | ✓ | – | ✓ | – | Spam-Einstellungen setzen |
| `listMailboxes` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes` | mail.read | ✓ | ✓ | – | ✓ | – | Postfächer auflisten |
| `createMailbox` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes` | mail.manage | ✓ | ✓ | – | ✓ | – | Postfach anlegen |
| `getMailbox` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}` | mail.read | ✓ | ✓ | – | – | – | Postfach abrufen |
| `updateMailbox` | PATCH `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Postfach ändern |
| `deleteMailbox` | DELETE `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Postfach löschen (Plan, dann bestätigen) |
| `purgeMailboxNow` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/purge-now` | system.purge | ✓ | ✓ | – | ✓ | – | Postfach sofort endgültig löschen (Plan, dann bestätigen) |
| `setMailboxPassword` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/password` | mail.manage | ✓ | ✓ | – | ✓ | – | Passwort setzen oder Einmalpasswort erzeugen |
| `listMailAppPasswords` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords` | mail.read | ✓ | ✓ | – | ✓ | – | App-Passwörter auflisten |
| `createMailAppPassword` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords` | mail.manage | ✓ | ✓ | – | ✓ | – | App-Passwort erzeugen |
| `revokeMailAppPassword` | DELETE `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/app-passwords/{appPasswordId}` | mail.manage | ✓ | ✓ | – | ✓ | – | App-Passwort widerrufen |
| `getMailAutoresponder` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder` | mail.read | ✓ | ✓ | – | ✓ | – | Abwesenheitsnotiz lesen |
| `setMailAutoresponder` | PUT `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/autoresponder` | mail.manage | ✓ | ✓ | – | ✓ | – | Abwesenheitsnotiz setzen |
| `listMailAliases` | GET `/api/v1/mail/domains/{mailDomainId}/aliases` | mail.read | ✓ | ✓ | – | ✓ | – | Aliase und Weiterleitungen auflisten |
| `createMailAlias` | POST `/api/v1/mail/domains/{mailDomainId}/aliases` | mail.manage | ✓ | ✓ | – | ✓ | – | Alias oder Weiterleitung anlegen |
| `updateMailAlias` | PATCH `/api/v1/mail/domains/{mailDomainId}/aliases/{aliasId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Alias ändern |
| `deleteMailAlias` | DELETE `/api/v1/mail/domains/{mailDomainId}/aliases/{aliasId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Alias löschen |
| `listMailDeliverability` | GET `/api/v1/mail/deliverability` | mail.read | ✓ | ✓ | – | ✓ | – | Zustellbarkeits-Ampel je Domain |
| `checkMailDeliverability` | POST `/api/v1/mail/domains/{mailDomainId}/deliverability/check` | mail.manage | ✓ | ✓ | – | ✓ | – | Zustellbarkeit jetzt prüfen |
| `getMailPlatformSettings` | GET `/api/v1/mail/settings` | mailserver.read | ✓ | ✓ | – | – | – | Globale Mail-Einstellungen (Betreiber) |
| `updateMailPlatformSettings` | PATCH `/api/v1/mail/settings` | mailserver.manage | ✓ | ✓ | – | – | – | Globale Mail-Einstellungen ändern |
| `listMailQueueMessages` | GET `/api/v1/mail/servers/{mailServerId}/queue/messages` | mailserver.read | ✓ | ✓ | – | – | – | Nachrichten der Mailwarteschlange |
| `actMailQueue` | POST `/api/v1/mail/servers/{mailServerId}/queue/actions` | mailserver.manage | ✓ | ✓ | – | – | – | Aktion auf der Mailwarteschlange |
| `getMailServerSpamStats` | GET `/api/v1/mail/servers/{mailServerId}/spam/stats` | mailserver.read | ✓ | ✓ | – | – | – | Spam- und Virenstatistik eines Mail-Servers |
| `getMailSpamStats` | GET `/api/v1/mail/domains/{mailDomainId}/spam/stats` | mail.read | ✓ | ✓ | – | ✓ | – | Spam- und Virenstatistik einer Domain |
| `listMailQuarantine` | GET `/api/v1/mail/domains/{mailDomainId}/quarantine` | mail.read | ✓ | ✓ | – | ✓ | – | Quarantäne einer Domain |
| `releaseMailQuarantine` | POST `/api/v1/mail/domains/{mailDomainId}/quarantine/{quarantineId}/release` | mail.manage | ✓ | ✓ | – | ✓ | – | Nachricht aus der Quarantäne freigeben |
| `deleteMailQuarantine` | DELETE `/api/v1/mail/domains/{mailDomainId}/quarantine/{quarantineId}` | mail.manage | ✓ | ✓ | – | ✓ | – | Nachricht aus der Quarantäne löschen |
| `getMailForward` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/forward` | mail.read | ✓ | ✓ | – | ✓ | – | Weiterleitung des Postfachs lesen |
| `setMailForward` | PUT `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/forward` | mail.manage | ✓ | ✓ | – | ✓ | – | Weiterleitung des Postfachs setzen |
| `createMailWebmailSession` | POST `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/webmail-session` | mail.manage | ✓ | ✓ | – | ✓ | – | Webmail öffnen (Einmal-Anmeldung) |
| `getMailGroupwareSetup` | GET `/api/v1/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/groupware` | mail.read | ✓ | ✓ | – | ✓ | – | Kalender und Kontakte: Daten für Handy und Thunderbird |

### Sicherungen & Wiederherstellen

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listBackups` | GET `/api/v1/backups` | backup.read | ✓ | ✓ | – | ✓ | ✓ | Sicherungen auflisten |
| `createBackup` | POST `/api/v1/environments/{environmentId}/backups` | backup.manage | ✓ | ✓ | ✓ | ✓ | ✓ | Sicherung anlegen |
| `getBackup` | GET `/api/v1/backups/{backupId}` | backup.read | ✓ | ✓ | ✓ | – | – | Sicherung abrufen |
| `deleteBackup` | DELETE `/api/v1/backups/{backupId}` | backup.manage | ✓ | ✓ | – | ✓ | ✓ | Sicherung löschen (Plan, dann bestätigen) |
| `restoreBackup` | POST `/api/v1/backups/{backupId}/restore` | backup.manage | ✓ | ✓ | ✓ | ✓ | ✓ | Sicherung wiederherstellen (Plan, dann bestätigen) |
| `testBackupRestore` | POST `/api/v1/backups/{backupId}/restore-test` | backup.manage | ✓ | ✓ | – | ✓ | – | Restore-Test starten |
| `downloadBackup` | POST `/api/v1/backups/{backupId}/download` | backup.manage | ✓ | ✓ | – | ✓ | – | Sicherung herunterladen (Link erzeugen) |
| `downloadTransfer` | GET `/api/v1/downloads/{downloadToken}` | authenticated | ✓ | ✓ | – | – | – | Sicherung oder Beweis herunterladen (Einmal-Link einlösen) |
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
| `listBackupPolicies` | GET `/api/v1/backup-policies` | backup.read | ✓ | ✓ | – | – | ✓ | Sicherungsrichtlinien |
| `createBackupPolicy` | POST `/api/v1/backup-policies` | backup.manage | ✓ | ✓ | – | – | ✓ | Sicherungsrichtlinie anlegen |
| `listAvailableBackupTargets` | GET `/api/v1/backup-policies/available-targets` | backup.read | ✓ | ✓ | – | – | ✓ | Ziele, die ich wählen darf |
| `getBackupPolicy` | GET `/api/v1/backup-policies/{backupPolicyId}` | backup.read | ✓ | ✓ | – | – | – | Sicherungsrichtlinie abrufen |
| `updateBackupPolicy` | PATCH `/api/v1/backup-policies/{backupPolicyId}` | backup.manage | ✓ | ✓ | – | – | – | Sicherungsrichtlinie ändern |
| `deleteBackupPolicy` | DELETE `/api/v1/backup-policies/{backupPolicyId}` | backup.manage | ✓ | ✓ | – | – | ✓ | Sicherungsrichtlinie löschen (Plan, dann bestätigen) |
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
| `listNodeServerDomains` | GET `/api/v1/system/nodes/{nodeId}/domains` | system.read | ✓ | ✓ | – | ✓ | – | Mit dem Server verbundene Domains |
| `connectServerDomain` | POST `/api/v1/system/nodes/{nodeId}/domains` | node.manage | ✓ | ✓ | – | ✓ | – | Domain mit dem Server verbinden (Plan, dann bestätigen) |
| `listNodes` | GET `/api/v1/system/nodes` | system.read | ✓ | ✓ | – | ✓ | ✓ | Nodes auflisten |
| `listJoinTokens` | GET `/api/v1/system/nodes/join-tokens` | node.manage | ✓ | ✓ | – | – | – | Join-Tokens auflisten |
| `createJoinToken` | POST `/api/v1/system/nodes/join-tokens` | node.manage | ✓ | ✓ | – | – | – | Join-Token erzeugen |
| `revokeJoinToken` | DELETE `/api/v1/system/nodes/join-tokens/{joinTokenId}` | node.manage | ✓ | ✓ | – | – | – | Join-Token widerrufen |
| `getNode` | GET `/api/v1/system/nodes/{nodeId}` | system.read | ✓ | ✓ | – | ✓ | – | Node abrufen |
| `updateNode` | PATCH `/api/v1/system/nodes/{nodeId}` | node.manage | ✓ | ✓ | – | ✓ | – | Node umbenennen, Rollen oder öffentliche Adresse ändern |
| `removeNode` | DELETE `/api/v1/system/nodes/{nodeId}` | node.manage | ✓ | ✓ | – | – | – | Node entfernen (Plan, dann bestätigen) |
| `checkNodePublicAddress` | POST `/api/v1/system/nodes/{nodeId}/public-address/check` | node.manage | ✓ | ✓ | – | ✓ | – | Öffentliche Adresse prüfen (DNS und PTR) |
| `getNodeCapacity` | GET `/api/v1/system/nodes/{nodeId}/capacity` | system.read | ✓ | ✓ | – | ✓ | – | Kapazität eines Nodes (Zuteilung und Nutzung) |
| `previewCapacity` | POST `/api/v1/capacity/preview` | subscription.limits \| project.manage \| project.move \| subscription.create \| project.create (je nach change) | ✓ | ✓ | – | – | – | Was-wäre-wenn: Kapazitätsvorschau für eine Änderung |
| `drainNode` | POST `/api/v1/system/nodes/{nodeId}/drain` | node.manage | ✓ | ✓ | – | – | – | Node leeren (Plan, dann bestätigen) |
| `approveNode` | POST `/api/v1/system/nodes/{nodeId}/approve` | node.manage | ✓ | ✓ | – | ✓ | – | Node aufnehmen (Plan, dann bestätigen; zweite Signatur) |
| `rekeyNode` | POST `/api/v1/system/nodes/{nodeId}/rekey` | node.manage | ✓ | ✓ | – | ✓ | – | Neuen Schlüssel eines Workers übernehmen (Plan, dann bestätigen) |
| `upgradeNode` | POST `/api/v1/system/nodes/{nodeId}/update` | system.update | ✓ | ✓ | – | ✓ | – | Worker auf die Version des Hauptservers aktualisieren (Plan, dann bestätigen) |
| `getNodeRevokeChecklist` | GET `/api/v1/system/nodes/{nodeId}/revoke-checklist` | system.read | ✓ | ✓ | – | ✓ | – | Checkliste nach dem Sperren eines Workers |
| `revokeNode` | POST `/api/v1/system/nodes/{nodeId}/revoke` | node.manage | ✓ | ✓ | – | ✓ | – | Node sofort sperren (Plan, dann bestätigen) |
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
| `downloadEvidence` | POST `/api/v1/security/evidence/{evidenceId}/download` | security.evidence.read | ✓ | ✓ | – | ✓ | – | Beweis herunterladen (Link erzeugen) |
| `getThreatMap` | GET `/api/v1/security/threat-map` | security.read | ✓ | ✓ | – | ✓ | – | Bedrohungskarte (aggregiert) |
| `getThreatOrigin` | GET `/api/v1/security/threat-map/origins/{originId}` | security.read | ✓ | ✓ | – | – | – | Herkunft: Einzelheiten |
| `getSecurityIp` | GET `/api/v1/security/ip/{ip}` | security.ip.read | ✓ | ✓ | – | – | – | IP-Detailansicht (Betreiber) |
| `streamSecurityLive` | GET `/api/v1/security/live` | security.read | ✓ | ✓ | – | – | – | Live-Strom der Sicherheitsereignisse (SSE) |
| `createSituationReport` | POST `/api/v1/security/situation-report` | security.read | ✓ | ✓ | – | – | – | KI-Lagebericht |
| `listSecurityAnomalies` | GET `/api/v1/security/anomalies` | security.read | ✓ | ✓ | – | ✓ | – | Auffälligkeiten |

### Sicherheit: Quarantäne

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `quarantineProject` | POST `/api/v1/projects/{projectId}/quarantine` | security.quarantine | ✓ | ✓ | – | ✓ | – | Projekt in Quarantäne (Plan, dann bestätigen) |
| `releaseProjectQuarantine` | POST `/api/v1/projects/{projectId}/quarantine/release` | security.quarantine.release | ✓ | ✓ | – | ✓ | – | Quarantäne aufheben (Plan, dann bestätigen) |
| `quarantineSubscription` | POST `/api/v1/subscriptions/{subscriptionId}/quarantine` | security.quarantine | ✓ | ✓ | – | ✓ | – | Abonnement in Quarantäne (Plan, dann bestätigen) |
| `releaseSubscriptionQuarantine` | POST `/api/v1/subscriptions/{subscriptionId}/quarantine/release` | security.quarantine.release | ✓ | ✓ | – | ✓ | – | Quarantäne aufheben (Plan, dann bestätigen) |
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
| `listWafExclusions` | GET `/api/v1/sites/{domainId}/waf/exclusions` | waf.read | ✓ | ✓ | – | – | – | Regel-Ausnahmen einer Website |
| `createWafExclusion` | POST `/api/v1/sites/{domainId}/waf/exclusions` | waf.manage | ✓ | ✓ | – | – | – | Regel-Ausnahme anlegen |
| `updateWafExclusion` | PATCH `/api/v1/sites/{domainId}/waf/exclusions/{exclusionId}` | waf.manage | ✓ | ✓ | – | – | – | Regel-Ausnahme ändern |
| `deleteWafExclusion` | DELETE `/api/v1/sites/{domainId}/waf/exclusions/{exclusionId}` | waf.manage | ✓ | ✓ | – | – | – | Regel-Ausnahme entfernen |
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
| `getIntrusionPrevention` | GET `/api/v1/system/intrusion-prevention` | ips.read | ✓ | ✓ | – | – | – | Einbruchsabwehr: Einstellungen |
| `updateIntrusionPrevention` | PATCH `/api/v1/system/intrusion-prevention` | ips.manage | ✓ | ✓ | – | – | – | Einbruchsabwehr: Einstellungen ändern |
| `switchIntrusionPreventionEngine` | POST `/api/v1/system/intrusion-prevention/engine` | ips.manage | ✓ | ✓ | – | – | – | Engine wechseln (Plan, dann bestätigen) |
| `getIntrusionPreventionStatus` | GET `/api/v1/system/intrusion-prevention/status` | ips.read | ✓ | ✓ | – | – | – | Einbruchsabwehr: Zustand je Node |
| `listIpsScenarios` | GET `/api/v1/system/intrusion-prevention/scenarios` | ips.read | ✓ | ✓ | – | – | – | Szenarien bzw. Jails |
| `updateIpsScenario` | PATCH `/api/v1/system/intrusion-prevention/scenarios/{scenarioId}` | ips.manage | ✓ | ✓ | – | – | – | Szenario bzw. Jail ändern |
| `listIpsDecisions` | GET `/api/v1/system/intrusion-prevention/decisions` | ips.read | ✓ | ✓ | – | – | – | Sperren (Entscheidungen) |
| `createIpsDecision` | POST `/api/v1/system/intrusion-prevention/decisions` | ips.manage | ✓ | ✓ | – | – | – | Manuell sperren |
| `deleteIpsDecision` | DELETE `/api/v1/system/intrusion-prevention/decisions/{decisionId}` | ips.manage | ✓ | ✓ | – | – | – | Sperre aufheben |
| `getIpsStats` | GET `/api/v1/system/intrusion-prevention/stats` | ips.read | ✓ | ✓ | – | – | – | Einbruchsabwehr: Kennzahlen |
| `listIpsAllowlist` | GET `/api/v1/system/intrusion-prevention/allowlist` | ips.read | ✓ | ✓ | – | – | – | Vertrauenswürdige Adressen (Erlaubnisliste) |
| `createIpsAllowlistEntry` | POST `/api/v1/system/intrusion-prevention/allowlist` | ips.manage | ✓ | ✓ | – | – | – | Adresse vertrauen (Erlaubnisliste) |
| `deleteIpsAllowlistEntry` | DELETE `/api/v1/system/intrusion-prevention/allowlist/{ipsAllowlistId}` | ips.manage | ✓ | ✓ | – | – | – | Vertrauen entziehen |
| `trustIpsDecision` | POST `/api/v1/system/intrusion-prevention/decisions/{decisionId}/trust` | ips.manage | ✓ | ✓ | – | – | – | Gesperrte Adresse vertrauen |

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
| `listMalwareSchedules` | GET `/api/v1/malware/schedules` | malware.read | ✓ | ✓ | – | – | – | Geplante Scans |
| `createMalwareSchedule` | POST `/api/v1/malware/schedules` | malware.manage | ✓ | ✓ | – | – | – | Scan planen |
| `getMalwareSchedule` | GET `/api/v1/malware/schedules/{scheduleId}` | malware.read | ✓ | ✓ | – | – | – | Geplanten Scan abrufen |
| `updateMalwareSchedule` | PATCH `/api/v1/malware/schedules/{scheduleId}` | malware.manage | ✓ | ✓ | – | – | – | Geplanten Scan ändern |
| `deleteMalwareSchedule` | DELETE `/api/v1/malware/schedules/{scheduleId}` | malware.manage | ✓ | ✓ | – | – | – | Geplanten Scan löschen |
| `runMalwareSchedule` | POST `/api/v1/malware/schedules/{scheduleId}/run` | malware.scan | ✓ | ✓ | – | – | – | Geplanten Scan jetzt ausführen |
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
| `getVulnerabilitySummary` | GET `/api/v1/vulnerabilities/summary` | vulnerability.read | ✓ | ✓ | – | ✓ | – | Schwachstellen: Übersicht |
| `listVulnerabilities` | GET `/api/v1/vulnerabilities` | vulnerability.read | ✓ | ✓ | – | ✓ | – | Schwachstellen (je CVE zusammengefasst) |
| `getVulnerability` | GET `/api/v1/vulnerabilities/{cveId}` | vulnerability.read | ✓ | ✓ | – | ✓ | – | Schwachstelle abrufen |
| `listVulnerabilityAffected` | GET `/api/v1/vulnerabilities/{cveId}/affected` | vulnerability.read | ✓ | ✓ | – | ✓ | – | Betroffene Ressourcen einer Schwachstelle |
| `setVulnerabilityMitigation` | PUT `/api/v1/vulnerabilities/{cveId}/mitigation` | vulnerability.manage | ✓ | ✓ | – | ✓ | – | Als abgeschwächt markieren |
| `acceptVulnerabilityRisk` | POST `/api/v1/vulnerabilities/{cveId}/accept-risk` | vulnerability.accept | ✓ | ✓ | – | ✓ | – | Risiko übernehmen (Plan, dann bestätigen) |
| `getVulnerabilityFeeds` | GET `/api/v1/system/vulnerability-feeds` | vulnerability.feed.read | ✓ | ✓ | – | ✓ | – | Schwachstellen-Quellen und Zeitplan |
| `updateVulnerabilityFeeds` | PATCH `/api/v1/system/vulnerability-feeds` | vulnerability.feed.manage | ✓ | ✓ | – | ✓ | – | Schwachstellen-Quellen ändern |
| `syncVulnerabilityFeeds` | POST `/api/v1/system/vulnerability-feeds/sync` | vulnerability.feed.manage | ✓ | ✓ | – | ✓ | – | Quellen jetzt abgleichen |
| `getMyVulnerabilityDigest` | GET `/api/v1/me/vulnerability-digest` | vulnerability.read | ✓ | ✓ | – | ✓ | – | Eigener Schwachstellen-Digest |
| `setMyVulnerabilityDigest` | PUT `/api/v1/me/vulnerability-digest` | vulnerability.read | ✓ | ✓ | – | ✓ | – | Eigenen Schwachstellen-Digest setzen |

### WordPress-Toolkit

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listWordpressInstalls` | GET `/api/v1/environments/{environmentId}/wordpress` | wordpress.read | ✓ | ✓ | – | ✓ | – | Erkannte WordPress-Installationen |
| `installWordpress` | POST `/api/v1/environments/{environmentId}/wordpress` | wordpress.manage | ✓ | ✓ | – | ✓ | – | WordPress aus der Store-Vorlage installieren (Plan, dann bestätigen) |
| `scanWordpress` | POST `/api/v1/environments/{environmentId}/wordpress/scan` | wordpress.read | ✓ | ✓ | – | ✓ | – | WordPress-Bestand neu erfassen |
| `getWordpressInstall` | GET `/api/v1/environments/{environmentId}/wordpress/{installId}` | wordpress.read | ✓ | ✓ | – | – | – | WordPress-Installation abrufen |
| `updateWordpress` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/updates` | wordpress.manage | ✓ | ✓ | – | – | – | WordPress aktualisieren (Plan, dann bestätigen) |
| `updateWordpressPlugin` | PATCH `/api/v1/environments/{environmentId}/wordpress/{installId}/plugins/{pluginSlug}` | wordpress.manage | ✓ | ✓ | – | – | – | Plugin aktivieren oder deaktivieren |
| `cloneWordpressToStaging` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/clone-to-staging` | wordpress.manage | ✓ | ✓ | – | – | – | Nach Staging klonen (Plan, dann bestätigen) |
| `setWordpressMaintenance` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/maintenance` | wordpress.manage | ✓ | ✓ | – | – | – | Wartungsmodus ein- oder ausschalten |
| `resetWordpressAdminPassword` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/reset-admin-password` | wordpress.manage | ✓ | ✓ | – | – | – | Administrator-Passwort zurücksetzen (einmalig) |
| `searchReplaceWordpress` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/search-replace` | wordpress.manage | ✓ | ✓ | – | – | – | Suchen und Ersetzen in der Datenbank (Plan, dann bestätigen) |
| `applyWordpressHardening` | POST `/api/v1/environments/{environmentId}/wordpress/{installId}/hardening` | wordpress.manage | ✓ | ✓ | – | – | – | Härtung anwenden (Plan, dann bestätigen) |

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
| `listSoftwareInventory` | GET `/api/v1/system/software` | system.read | ✓ | ✓ | – | – | – | Software-Bestand der Plattform (Betreiber) |
| `checkSoftwareUpdates` | POST `/api/v1/system/software/check` | system.update | ✓ | ✓ | – | – | – | Store- und Update-Feed jetzt prüfen |
| `listSoftwareUpdates` | GET `/api/v1/software/updates` | software.read | ✓ | ✓ | – | ✓ | – | Verfügbare Software-Updates im eigenen Bereich |
| `applySoftwareUpdates` | POST `/api/v1/software/updates/apply` | software.update | ✓ | ✓ | – | ✓ | – | Mehrere Software-Updates einspielen (Plan, dann bestätigen) |
| `getSubscriptionUpdatePolicy` | GET `/api/v1/subscriptions/{subscriptionId}/update-policy` | software.read | ✓ | ✓ | – | ✓ | – | Update-Richtlinie des Abonnements |
| `setSubscriptionUpdatePolicy` | PUT `/api/v1/subscriptions/{subscriptionId}/update-policy` | software.policy.manage | ✓ | ✓ | – | ✓ | – | Update-Richtlinie des Abonnements setzen |
| `getProjectUpdatePolicy` | GET `/api/v1/projects/{projectId}/update-policy` | software.read | ✓ | ✓ | – | ✓ | – | Update-Richtlinie des Projekts |
| `setProjectUpdatePolicy` | PUT `/api/v1/projects/{projectId}/update-policy` | software.policy.manage | ✓ | ✓ | – | ✓ | – | Update-Richtlinie des Projekts setzen |

### Einstellungen (global, Branding)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getPublicBranding` | GET `/api/v1/branding` | public | ✓ | ✓ | – | – | – | Öffentliche Marken- und Rechtsangaben (Anmeldeseite, Registrierung) |
| `getSystemSettings` | GET `/api/v1/system/settings` | settings.read | ✓ | ✓ | – | ✓ | ✓ | Alle globalen Einstellungen (Betreiber) |
| `getSystemSettingsSchema` | GET `/api/v1/system/settings/schema` | settings.read | ✓ | ✓ | – | – | – | Beschreibung aller Abschnitte und Felder für generische Formulare |
| `getSingleOwnerMode` | GET `/api/v1/system/single-owner-mode` | settings.read | ✓ | ✓ | – | – | – | Einzelbetrieb: Zustand und Hindernisse |
| `listModules` | GET `/api/v1/system/modules` | settings.read | ✓ | ✓ | – | – | – | Modulschalter: welche Bereiche an sind |
| `setModule` | PUT `/api/v1/system/modules/{moduleId}` | settings.manage | ✓ | ✓ | – | – | – | Modul ein- oder ausschalten |
| `testSystemMail` | POST `/api/v1/system/settings/mail/test` | settings.manage | ✓ | ✓ | – | – | – | Testmail über das SMTP-Relay senden |
| `getSystemSettingsSection` | GET `/api/v1/system/settings/{section}` | settings.read | ✓ | ✓ | – | ✓ | ✓ | Einen Abschnitt der Einstellungen lesen |
| `updateSystemSettingsSection` | PATCH `/api/v1/system/settings/{section}` | settings.manage | ✓ | ✓ | – | – | ✓ | Einen Abschnitt der Einstellungen ändern (Teiländerung) |
| `getDefaultPages` | GET `/api/v1/system/default-pages` | settings.read | ✓ | ✓ | – | – | – | Standardseiten und ihre Anpassung lesen (Betreiber) |
| `updateDefaultPages` | PUT `/api/v1/system/default-pages` | settings.manage | ✓ | ✓ | – | – | – | Standardseiten anpassen oder auf Standard zurücksetzen (Betreiber) |
| `previewDefaultPage` | GET `/api/v1/system/default-pages/{name}/preview` | settings.read | ✓ | ✓ | – | – | – | Gerenderte Standardseite ansehen (Vorschau) |

### Massenaktionen

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `bulkSubscriptions` | POST `/api/v1/bulk/subscriptions` | authenticated | ✓ | ✓ | – | ✓ | – | Sammelaktion auf Abonnements (Plan, dann bestätigen) |
| `bulkServices` | POST `/api/v1/bulk/services` | authenticated | ✓ | ✓ | – | ✓ | – | Sammelaktion auf Services (Plan, dann bestätigen) |
| `bulkDomains` | POST `/api/v1/bulk/domains` | authenticated | ✓ | ✓ | – | ✓ | – | Sammelaktion auf Domains (Plan, dann bestätigen) |
| `bulkCustomers` | POST `/api/v1/bulk/customers` | authenticated | ✓ | ✓ | – | ✓ | – | Sammelaktion auf Kunden (Plan, dann bestätigen) |
| `bulkDeleteItems` | POST `/api/v1/system/bulk-delete` | authenticated | ✓ | – | – | ✓ | – | Mehrere Dinge gleichzeitig löschen (Plan, dann bestätigen; auch „Endgültig löschen“) |
| `listBulkOperations` | GET `/api/v1/bulk/operations` | authenticated | ✓ | ✓ | – | ✓ | – | Sammelaktionen auflisten (Eltern-Jobs) |
| `getBulkOperation` | GET `/api/v1/bulk/operations/{bulkId}` | authenticated | ✓ | ✓ | – | ✓ | – | Fortschritt und Ergebnis je Element |
| `retryBulkOperation` | POST `/api/v1/bulk/operations/{bulkId}/retry-failed` | authenticated | ✓ | ✓ | – | ✓ | – | Fehlgeschlagene Elemente erneut versuchen |
| `cancelBulkOperation` | POST `/api/v1/bulk/operations/{bulkId}/cancel` | authenticated | ✓ | ✓ | – | ✓ | – | Offene Elemente abbrechen |

### Abrechnung (Stripe-Connector, Selbstregistrierung)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getSystemBilling` | GET `/api/v1/system/billing` | billing.read | ✓ | ✓ | – | ✓ | – | Abrechnungs-Connector: Einstellungen und Verbindungsstatus |
| `setSystemBilling` | PUT `/api/v1/system/billing` | billing.manage | ✓ | ✓ | – | ✓ | – | Abrechnungs-Connector einrichten |
| `testBillingConnection` | POST `/api/v1/system/billing/test-connection` | billing.manage | ✓ | ✓ | – | ✓ | – | Verbindung zum Zahlungsanbieter prüfen |
| `listBillingPrices` | GET `/api/v1/system/billing/prices` | billing.read | ✓ | ✓ | – | ✓ | – | Zuordnung Serviceplan zu Anbieter-Preisen |
| `setBillingPriceMapping` | PUT `/api/v1/system/billing/prices/{planId}` | billing.manage | ✓ | ✓ | – | ✓ | – | Preise eines Serviceplans zuordnen |
| `syncBillingPrices` | POST `/api/v1/system/billing/prices/sync` | billing.manage | ✓ | ✓ | – | ✓ | – | Preise vom Anbieter abgleichen |
| `reconcileBilling` | POST `/api/v1/system/billing/reconcile` | billing.manage | ✓ | ✓ | – | ✓ | – | Abgleich mit dem Anbieter jetzt starten |
| `listBillingWebhookEvents` | GET `/api/v1/system/billing/webhook-events` | billing.read | ✓ | ✓ | – | ✓ | – | Eingegangene Anbieter-Ereignisse (Diagnose) |
| `getBillingOverview` | GET `/api/v1/billing/overview` | billing.read | ✓ | ✓ | – | ✓ | – | Abrechnungsübersicht (Betreiber) |
| `getCustomerBilling` | GET `/api/v1/customers/{customerId}/billing` | billing.read | ✓ | ✓ | – | ✓ | – | Abrechnungsstatus des Kunden |
| `refreshCustomerBilling` | POST `/api/v1/customers/{customerId}/billing/refresh` | billing.read | ✓ | ✓ | – | ✓ | – | Zahlungsstand jetzt beim Anbieter abgleichen |
| `createCheckoutSession` | POST `/api/v1/customers/{customerId}/billing/checkout` | billing.checkout | ✓ | ✓ | – | ✓ | – | Gehostete Bezahlseite für Kauf oder Planwechsel |
| `createBillingPortalSession` | POST `/api/v1/customers/{customerId}/billing/portal` | billing.checkout | ✓ | ✓ | – | ✓ | – | Gehostetes Kundenportal (Zahlungsmittel, Rechnungsdaten, Kündigung) |
| `listCustomerInvoices` | GET `/api/v1/customers/{customerId}/invoices` | billing.read | ✓ | ✓ | – | ✓ | – | Rechnungen des Kunden (nur lesend, vom Anbieter) |
| `receiveStripeWebhook` | POST `/api/v1/billing/webhooks/stripe` | public | ✓ | ✓ | – | – | – | Eingehender Stripe-Webhook |

### Integrationen & Dienstkonten

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listIntegrations` | GET `/api/v1/system/integrations` | integration.read | ✓ | ✓ | – | – | – | Integrationen auflisten |
| `createIntegration` | POST `/api/v1/system/integrations` | integration.manage | ✓ | ✓ | – | – | – | Integration anlegen |
| `listIntegrationTemplates` | GET `/api/v1/system/integrations/templates` | integration.read | ✓ | ✓ | – | – | – | Mitgelieferte Integrationsvorlagen |
| `getIntegration` | GET `/api/v1/system/integrations/{integrationId}` | integration.read | ✓ | ✓ | – | ✓ | – | Integration abrufen |
| `updateIntegration` | PUT `/api/v1/system/integrations/{integrationId}` | integration.manage | ✓ | ✓ | – | ✓ | – | Integration ersetzen |
| `setIntegrationEnabled` | PATCH `/api/v1/system/integrations/{integrationId}` | integration.manage | ✓ | ✓ | – | ✓ | – | Integration ein- oder ausschalten (Notschalter) |
| `deleteIntegration` | DELETE `/api/v1/system/integrations/{integrationId}` | integration.manage | ✓ | ✓ | – | ✓ | – | Integration löschen (Plan, dann bestätigen) |
| `testIntegration` | POST `/api/v1/system/integrations/{integrationId}/test` | integration.manage | ✓ | ✓ | – | ✓ | – | Verbindung testen |
| `listIntegrationSecrets` | GET `/api/v1/system/integrations/{integrationId}/secrets` | integration.read | ✓ | ✓ | – | – | – | Geheimnisse (nur Metadaten) |
| `setIntegrationSecret` | PUT `/api/v1/system/integrations/{integrationId}/secrets/{secretName}` | integration.manage | ✓ | ✓ | – | ✓ | – | Geheimnis setzen oder erzeugen |
| `deleteIntegrationSecret` | DELETE `/api/v1/system/integrations/{integrationId}/secrets/{secretName}` | integration.manage | ✓ | ✓ | – | ✓ | – | Geheimnis entfernen |
| `listIntegrationRoutes` | GET `/api/v1/system/integrations/{integrationId}/routes` | integration.read | ✓ | ✓ | – | ✓ | – | Eingehende Routen auflisten |
| `createIntegrationRoute` | POST `/api/v1/system/integrations/{integrationId}/routes` | integration.manage | ✓ | ✓ | – | ✓ | – | Eingehende Route anlegen |
| `getIntegrationRoute` | GET `/api/v1/system/integrations/{integrationId}/routes/{routeKey}` | integration.read | ✓ | ✓ | – | – | – | Route abrufen |
| `updateIntegrationRoute` | PUT `/api/v1/system/integrations/{integrationId}/routes/{routeKey}` | integration.manage | ✓ | ✓ | – | ✓ | – | Route ersetzen |
| `deleteIntegrationRoute` | DELETE `/api/v1/system/integrations/{integrationId}/routes/{routeKey}` | integration.manage | ✓ | ✓ | – | ✓ | – | Route löschen (Plan, dann bestätigen) |
| `listIntegrationDeliveries` | GET `/api/v1/system/integrations/{integrationId}/deliveries` | integration.read | ✓ | ✓ | – | ✓ | – | Zustellprotokoll (eingehend) |
| `getIntegrationDelivery` | GET `/api/v1/system/integrations/{integrationId}/deliveries/{deliveryId}` | integration.read | ✓ | ✓ | – | ✓ | – | Zustellung abrufen |
| `redeliverIntegrationDelivery` | POST `/api/v1/system/integrations/{integrationId}/deliveries/{deliveryId}/redeliver` | integration.manage | ✓ | ✓ | – | ✓ | – | Zustellung erneut verarbeiten |
| `receiveIntegrationHook` | POST `/api/v1/hooks/i/{integrationKey}/{routeKey}` | public | ✓ | ✓ | – | – | – | Eingehende Integrationsroute (öffentlich) |
| `listIntegrationActions` | GET `/api/v1/system/integrations/{integrationId}/actions` | integration.read | ✓ | ✓ | – | ✓ | – | Ausgehende Aktionen auflisten |
| `createIntegrationAction` | POST `/api/v1/system/integrations/{integrationId}/actions` | integration.manage | ✓ | ✓ | – | ✓ | – | Ausgehende Aktion anlegen |
| `getIntegrationAction` | GET `/api/v1/system/integrations/{integrationId}/actions/{actionKey}` | integration.read | ✓ | ✓ | – | – | – | Aktion abrufen |
| `updateIntegrationAction` | PUT `/api/v1/system/integrations/{integrationId}/actions/{actionKey}` | integration.manage | ✓ | ✓ | – | ✓ | – | Aktion ersetzen |
| `deleteIntegrationAction` | DELETE `/api/v1/system/integrations/{integrationId}/actions/{actionKey}` | integration.manage | ✓ | ✓ | – | ✓ | – | Aktion löschen (Plan, dann bestätigen) |
| `testIntegrationAction` | POST `/api/v1/system/integrations/{integrationId}/actions/{actionKey}/test` | integration.manage | ✓ | ✓ | – | ✓ | – | Aktion testen (Trockenlauf) |
| `listIntegrationSubscriptions` | GET `/api/v1/system/integrations/{integrationId}/subscriptions` | integration.read | ✓ | ✓ | – | ✓ | – | Ereignis-Abonnements auflisten |
| `createIntegrationSubscription` | POST `/api/v1/system/integrations/{integrationId}/subscriptions` | integration.manage | ✓ | ✓ | – | ✓ | – | Ereignis-Abonnement anlegen |
| `getIntegrationSubscription` | GET `/api/v1/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}` | integration.read | ✓ | ✓ | – | – | – | Ereignis-Abonnement abrufen |
| `updateIntegrationSubscription` | PUT `/api/v1/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}` | integration.manage | ✓ | ✓ | – | ✓ | – | Ereignis-Abonnement ersetzen |
| `deleteIntegrationSubscription` | DELETE `/api/v1/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}` | integration.manage | ✓ | ✓ | – | ✓ | – | Ereignis-Abonnement löschen |
| `listIntegrationCards` | GET `/api/v1/system/integrations/{integrationId}/cards` | integration.read | ✓ | ✓ | – | – | – | Datenkarten auflisten |
| `createIntegrationCard` | POST `/api/v1/system/integrations/{integrationId}/cards` | integration.manage | ✓ | ✓ | – | – | – | Datenkarte anlegen |
| `getIntegrationCard` | GET `/api/v1/system/integrations/{integrationId}/cards/{cardKey}` | integration.read | ✓ | ✓ | – | – | – | Datenkarte abrufen |
| `updateIntegrationCard` | PUT `/api/v1/system/integrations/{integrationId}/cards/{cardKey}` | integration.manage | ✓ | ✓ | – | – | – | Datenkarte ersetzen |
| `deleteIntegrationCard` | DELETE `/api/v1/system/integrations/{integrationId}/cards/{cardKey}` | integration.manage | ✓ | ✓ | – | – | – | Datenkarte löschen |
| `listCards` | GET `/api/v1/cards` | authenticated | ✓ | ✓ | – | – | – | Datenkarten für eine Ressource |
| `createIntegrationSsoLink` | POST `/api/v1/integrations/{integrationId}/sso-link` | authenticated | ✓ | ✓ | – | – | – | Einmal-Anmeldelink zum Portal (kurzlebig, signiert) |
| `getIntegrationSsoJwks` | GET `/api/v1/integrations/sso/jwks` | public | ✓ | ✓ | – | – | – | Öffentliche Schlüssel der Assertions |
| `resolveExternalRef` | GET `/api/v1/external-refs/resolve` | integration.read | ✓ | ✓ | – | – | – | Externe Kennung zu OpenNexus-Ressource auflösen |
| `setExternalRef` | PUT `/api/v1/external-refs/{resourceType}/{resourceId}/{integrationId}` | integration.manage | ✓ | ✓ | – | – | – | Externe Kennung setzen |
| `removeExternalRef` | DELETE `/api/v1/external-refs/{resourceType}/{resourceId}/{integrationId}` | integration.manage | ✓ | ✓ | – | – | – | Externe Kennung entfernen |
| `listServiceAccounts` | GET `/api/v1/system/service-accounts` | serviceaccount.read | ✓ | ✓ | – | – | – | Dienstkonten auflisten |
| `createServiceAccount` | POST `/api/v1/system/service-accounts` | serviceaccount.manage | ✓ | ✓ | – | – | – | Dienstkonto anlegen |
| `getServiceAccount` | GET `/api/v1/system/service-accounts/{serviceAccountId}` | serviceaccount.read | ✓ | ✓ | – | – | – | Dienstkonto abrufen |
| `updateServiceAccount` | PUT `/api/v1/system/service-accounts/{serviceAccountId}` | serviceaccount.manage | ✓ | ✓ | – | – | – | Dienstkonto ersetzen |
| `deleteServiceAccount` | DELETE `/api/v1/system/service-accounts/{serviceAccountId}` | serviceaccount.manage | ✓ | ✓ | – | – | – | Dienstkonto löschen (Plan, dann bestätigen) |
| `listServiceAccountTokens` | GET `/api/v1/system/service-accounts/{serviceAccountId}/tokens` | serviceaccount.read | ✓ | ✓ | – | – | – | Tokens eines Dienstkontos (maskiert) |
| `createServiceAccountToken` | POST `/api/v1/system/service-accounts/{serviceAccountId}/tokens` | serviceaccount.manage | ✓ | ✓ | – | – | – | Dienstkonto-Token erzeugen |
| `revokeServiceAccountToken` | DELETE `/api/v1/system/service-accounts/{serviceAccountId}/tokens/{serviceAccountTokenId}` | serviceaccount.manage | ✓ | ✓ | – | – | – | Dienstkonto-Token widerrufen |

### Webhooks (ausgehend/eingehend)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `receiveHook` | POST `/api/v1/hooks/{token}` | public | ✓ | ✓ | – | – | – | Eingehender Webhook-Auslöser |
| `listSubscriptionWebhooks` | GET `/api/v1/subscriptions/{subscriptionId}/webhooks` | webhook.manage | ✓ | ✓ | – | ✓ | – | Webhooks eines Abonnements |
| `createSubscriptionWebhook` | POST `/api/v1/subscriptions/{subscriptionId}/webhooks` | webhook.manage | ✓ | ✓ | – | ✓ | – | Webhook anlegen |
| `deleteSubscriptionWebhook` | DELETE `/api/v1/subscriptions/{subscriptionId}/webhooks/{webhookId}` | webhook.manage | ✓ | ✓ | – | ✓ | – | Webhook löschen (Plan, dann bestätigen) |
| `listSystemWebhooks` | GET `/api/v1/system/webhooks` | system.read | ✓ | ✓ | – | ✓ | – | Plattformweite Webhooks |
| `createSystemWebhook` | POST `/api/v1/system/webhooks` | system.update | ✓ | ✓ | – | ✓ | – | Plattformweiten Webhook anlegen |
| `deleteSystemWebhook` | DELETE `/api/v1/system/webhooks/{webhookId}` | system.update | ✓ | ✓ | – | ✓ | – | Plattformweiten Webhook löschen (Plan, dann bestätigen) |

### Metriken (Verlauf, live)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getMetricSeries` | GET `/api/v1/metrics/series` | system.read (scope=node) \| subscription.read \| project.read \| service.read | ✓ | ✓ | – | ✓ | – | Zeitreihen für Diagramme |
| `getMetricSummary` | GET `/api/v1/metrics/summary` | system.read (scope=node) \| subscription.read \| project.read \| service.read | ✓ | ✓ | – | – | – | Kurzübersicht mit Trend |
| `getMetricBreakdown` | GET `/api/v1/metrics/breakdown` | system.read (by=node) \| subscription.read \| service.read | ✓ | ✓ | – | – | – | Aufschlüsselung der Auslastung nach Node, Abonnement oder Service |
| `getMonitoringBreakdown` | GET `/api/v1/metrics/monitoring` | metrics.system.read | ✓ | ✓ | – | – | – | Betreiber-Monitoring: Auslastung des Servers nach Kunde, Abonnement, Projekt, Umgebung und Service |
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
| `diagnoseService` | POST `/api/v1/services/{serviceId}/diagnose` | ai.use | ✓ | ✓ | – | ✓ | – | Service von der KI einschätzen lassen |
| `listAiProviders` | GET `/api/v1/system/ai/providers` | ai.manage | ✓ | ✓ | – | ✓ | – | KI-Anbieter auflisten |
| `createAiProvider` | POST `/api/v1/system/ai/providers` | ai.manage | ✓ | ✓ | – | – | – | KI-Anbieter anlegen |
| `getAiProvider` | GET `/api/v1/system/ai/providers/{providerId}` | ai.manage | ✓ | ✓ | – | – | – | KI-Anbieter abrufen |
| `updateAiProvider` | PATCH `/api/v1/system/ai/providers/{providerId}` | ai.manage | ✓ | ✓ | – | – | – | KI-Anbieter ändern |
| `deleteAiProvider` | DELETE `/api/v1/system/ai/providers/{providerId}` | ai.manage | ✓ | ✓ | – | – | – | KI-Anbieter löschen (Plan, dann bestätigen) |
| `checkAiProvider` | POST `/api/v1/system/ai/providers/{providerId}/check` | ai.manage | ✓ | ✓ | – | – | – | Erreichbarkeit prüfen |
| `pullAiModel` | POST `/api/v1/system/ai/providers/{providerId}/pull` | ai.manage | ✓ | ✓ | – | – | – | Lokales Ollama-Modell laden |
| `getAiRuntime` | GET `/api/v1/system/ai/runtime` | ai.manage | ✓ | ✓ | – | – | – | Lokale KI-Runtime abfragen |
| `mutateAiRuntime` | POST `/api/v1/system/ai/runtime` | ai.manage | ✓ | ✓ | – | – | – | Lokale KI-Runtime installieren, Limits anwenden oder entfernen |
| `listAiModels` | GET `/api/v1/system/ai/models` | ai.manage | ✓ | ✓ | – | ✓ | – | KI-Modelle auflisten |
| `createAiModel` | POST `/api/v1/system/ai/models` | ai.manage | ✓ | ✓ | – | – | – | KI-Modell registrieren |
| `getAiModel` | GET `/api/v1/system/ai/models/{aiModelId}` | ai.manage | ✓ | ✓ | – | – | – | KI-Modell abrufen |
| `updateAiModel` | PATCH `/api/v1/system/ai/models/{aiModelId}` | ai.manage | ✓ | ✓ | – | – | – | KI-Modell ändern |
| `deleteAiModel` | DELETE `/api/v1/system/ai/models/{aiModelId}` | ai.manage | ✓ | ✓ | – | – | – | KI-Modell entfernen (Registrierung) |
| `purgeAiModel` | POST `/api/v1/system/ai/models/{aiModelId}/purge` | ai.manage | ✓ | ✓ | – | – | – | Lokales Modell von der Platte löschen (Plan, dann bestätigen) |
| `listAiAssignments` | GET `/api/v1/customers/{customerId}/ai-assignments` | ai.use | ✓ | ✓ | – | ✓ | – | KI-Zuweisungen eines Kunden |
| `createAiAssignment` | POST `/api/v1/customers/{customerId}/ai-assignments` | ai.assign | ✓ | ✓ | – | ✓ | – | KI-Zuweisung anlegen |
| `getAiAssignment` | GET `/api/v1/customers/{customerId}/ai-assignments/{assignmentId}` | ai.use | ✓ | ✓ | – | – | – | KI-Zuweisung abrufen |
| `updateAiAssignment` | PUT `/api/v1/customers/{customerId}/ai-assignments/{assignmentId}` | ai.assign | ✓ | ✓ | – | ✓ | – | KI-Zuweisung ersetzen |
| `deleteAiAssignment` | DELETE `/api/v1/customers/{customerId}/ai-assignments/{assignmentId}` | ai.assign | ✓ | ✓ | – | ✓ | – | KI-Zuweisung entfernen (Plan, dann bestätigen) |
| `getAiUsage` | GET `/api/v1/ai/usage` | ai.usage.read | ✓ | ✓ | – | – | – | KI-Verbrauch |
| `getSubscriptionAi` | GET `/api/v1/subscriptions/{subscriptionId}/ai` | ai.use | ✓ | ✓ | – | ✓ | – | KI des Abonnements |
| `grantAiConsent` | POST `/api/v1/subscriptions/{subscriptionId}/ai/consent` | ai.consent | ✓ | ✓ | – | ✓ | – | Einwilligung für externe Modelle erteilen |
| `revokeAiConsent` | DELETE `/api/v1/subscriptions/{subscriptionId}/ai/consent` | ai.consent | ✓ | ✓ | – | ✓ | – | Einwilligung widerrufen |
| `listAiKeys` | GET `/api/v1/subscriptions/{subscriptionId}/ai/keys` | ai.keys.manage | ✓ | ✓ | – | ✓ | – | KI-Schlüssel auflisten |
| `createAiKey` | POST `/api/v1/subscriptions/{subscriptionId}/ai/keys` | ai.keys.manage | ✓ | ✓ | – | ✓ | – | KI-Schlüssel erzeugen |
| `revokeAiKey` | DELETE `/api/v1/subscriptions/{subscriptionId}/ai/keys/{keyId}` | ai.keys.manage | ✓ | ✓ | – | ✓ | – | KI-Schlüssel widerrufen (Plan, dann bestätigen) |
| `askAssistant` | POST `/api/v1/assistant/ask` | ai.use | ✓ | ✓ | – | – | – | Den Assistenten fragen |
| `askAssistantStream` | POST `/api/v1/assistant/ask/stream` | ai.use | ✓ | ✓ | – | – | – | Den Assistenten fragen (Strom) |
| `listAssistantConversations` | GET `/api/v1/assistant/conversations` | ai.use | ✓ | ✓ | – | – | – | Eigene Chats des Assistenten auflisten |
| `createAssistantConversation` | POST `/api/v1/assistant/conversations` | ai.use | ✓ | ✓ | – | – | – | Neuen Chat anlegen |
| `getAssistantConversation` | GET `/api/v1/assistant/conversations/{conversationId}` | ai.use | ✓ | ✓ | – | – | – | Einen Chat mit allen Nachrichten lesen |
| `renameAssistantConversation` | PATCH `/api/v1/assistant/conversations/{conversationId}` | ai.use | ✓ | ✓ | – | – | – | Chat umbenennen |
| `deleteAssistantConversation` | DELETE `/api/v1/assistant/conversations/{conversationId}` | ai.use | ✓ | ✓ | – | – | – | Chat schließen (löscht ihn samt Nachrichten) |
| `gatewayListModels` | GET `/ai/v1/models` | ai-key | ✓ | ✓ | – | – | – | Zugewiesene Modelle (OpenAI-Format) |
| `gatewayChatCompletions` | POST `/ai/v1/chat/completions` | ai-key | ✓ | ✓ | – | – | – | Chat-Completion (OpenAI-kompatible Teilmenge) |

### Automatisierungen & Freigaben

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listAutomations` | GET `/api/v1/automations` | automation.read | ✓ | ✓ | – | ✓ | – | Automatisierungen auflisten |
| `createAutomation` | POST `/api/v1/automations` | automation.manage | ✓ | ✓ | – | ✓ | – | Automatisierung anlegen |
| `listAutomationTemplates` | GET `/api/v1/automations/templates` | automation.read | ✓ | ✓ | – | ✓ | – | Mitgelieferte Vorlagen |
| `getAutomation` | GET `/api/v1/automations/{automationId}` | automation.read | ✓ | ✓ | – | ✓ | – | Automatisierung abrufen |
| `updateAutomation` | PUT `/api/v1/automations/{automationId}` | automation.manage | ✓ | ✓ | – | ✓ | – | Automatisierung ersetzen |
| `setAutomationEnabled` | PATCH `/api/v1/automations/{automationId}` | automation.manage | ✓ | ✓ | – | ✓ | – | Automatisierung ein- oder ausschalten |
| `deleteAutomation` | DELETE `/api/v1/automations/{automationId}` | automation.manage | ✓ | ✓ | – | ✓ | – | Automatisierung löschen (Plan, dann bestätigen) |
| `rotateAutomationWebhookSecret` | POST `/api/v1/automations/{automationId}/webhook/rotate-secret` | automation.manage | ✓ | ✓ | – | ✓ | – | Webhook-Secret erneuern |
| `runAutomation` | POST `/api/v1/automations/{automationId}/run` | automation.manage | ✓ | ✓ | – | ✓ | – | Automatisierung manuell ausführen |
| `testAutomation` | POST `/api/v1/automations/{automationId}/test` | automation.manage | ✓ | ✓ | – | ✓ | – | Trockenlauf (Plan) |
| `listAutomationRuns` | GET `/api/v1/automations/{automationId}/runs` | automation.read | ✓ | ✓ | – | ✓ | – | Läufe auflisten |
| `getAutomationRun` | GET `/api/v1/automations/{automationId}/runs/{runId}` | automation.read | ✓ | ✓ | – | ✓ | – | Lauf abrufen |
| `retryAutomationRun` | POST `/api/v1/automations/{automationId}/runs/{runId}/retry` | automation.manage | ✓ | ✓ | – | ✓ | – | Fehlgeschlagenen Lauf wiederholen |
| `cancelAutomationRun` | POST `/api/v1/automations/{automationId}/runs/{runId}/cancel` | automation.manage | ✓ | ✓ | – | ✓ | – | Lauf abbrechen |
| `listApprovals` | GET `/api/v1/approvals` | approval.decide | ✓ | ✓ | – | ✓ | – | Freigaben auflisten |
| `getApproval` | GET `/api/v1/approvals/{approvalId}` | approval.decide | ✓ | ✓ | – | – | – | Freigabe abrufen |
| `approveApproval` | POST `/api/v1/approvals/{approvalId}/approve` | approval.decide | ✓ | ✓ | – | ✓ | – | Freigabe erteilen |
| `rejectApproval` | POST `/api/v1/approvals/{approvalId}/reject` | approval.decide | ✓ | ✓ | – | ✓ | – | Freigabe ablehnen |

### Store & Erweiterungen (App-Vorlagen)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `listStore` | GET `/api/v1/store` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Store: App-Vorlagen und Erweiterungen |
| `getStoreItem` | GET `/api/v1/store/{storeItemId}` | authenticated | ✓ | ✓ | – | ✓ | ✓ | Store-Eintrag abrufen |
| `listProjectExtensions` | GET `/api/v1/projects/{projectId}/extensions` | extension.read | ✓ | ✓ | – | ✓ | – | Installierte Erweiterungen des Projekts |
| `installExtension` | POST `/api/v1/projects/{projectId}/extensions` | extension.manage | ✓ | ✓ | – | ✓ | ✓ | Erweiterung installieren (Plan, dann bestätigen) |
| `getExtensionInstallation` | GET `/api/v1/projects/{projectId}/extensions/{installationId}` | extension.read | ✓ | ✓ | – | – | – | Installierte Erweiterung abrufen |
| `setExtensionEnabled` | PATCH `/api/v1/projects/{projectId}/extensions/{installationId}` | extension.manage | ✓ | ✓ | – | ✓ | – | Erweiterung ein- oder ausschalten |
| `removeExtension` | DELETE `/api/v1/projects/{projectId}/extensions/{installationId}` | extension.manage | ✓ | ✓ | – | ✓ | – | Erweiterung entfernen (Plan, dann bestätigen) |
| `updateExtension` | POST `/api/v1/projects/{projectId}/extensions/{installationId}/update` | extension.manage | ✓ | ✓ | – | ✓ | – | Erweiterung aktualisieren (Plan, dann bestätigen) |
| `purgeExtension` | POST `/api/v1/projects/{projectId}/extensions/{installationId}/purge` | extension.manage | ✓ | ✓ | – | ✓ | – | Daten einer entfernten Erweiterung endgültig löschen |

### Erweiterungsbibliothek (Pakete npm/apt, Quellen)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `resolveImage` | POST `/api/v1/images/resolve` | storesource.manage | ✓ | ✓ | – | ✓ | – | Image auflösen (Betreiber) |
| `lookupPackage` | GET `/api/v1/store/packages/lookup` | package.read | ✓ | ✓ | – | – | – | Paket nachschlagen (npm, apt) |
| `listProjectPackages` | GET `/api/v1/projects/{projectId}/packages` | package.read | ✓ | ✓ | – | – | – | Installierte Pakete des Projekts auflisten |
| `installProjectPackage` | POST `/api/v1/projects/{projectId}/packages` | package.manage | ✓ | ✓ | – | – | – | Paket installieren (Plan, dann bestätigen) |
| `getProjectPackage` | GET `/api/v1/projects/{projectId}/packages/{packageId}` | package.read | ✓ | ✓ | – | – | – | Installiertes Paket abrufen |
| `updateProjectPackage` | PATCH `/api/v1/projects/{projectId}/packages/{packageId}` | package.manage | ✓ | ✓ | – | – | – | Paket aktivieren oder deaktivieren |
| `deleteProjectPackage` | DELETE `/api/v1/projects/{projectId}/packages/{packageId}` | package.manage | ✓ | ✓ | – | – | – | Paket entfernen (Plan, dann bestätigen) |
| `listStoreSources` | GET `/api/v1/system/store/sources` | storesource.read | ✓ | ✓ | – | – | – | Bibliotheksquellen auflisten (Betreiber) |
| `createStoreSource` | POST `/api/v1/system/store/sources` | storesource.manage | ✓ | ✓ | – | – | – | Bibliotheksquelle anlegen |
| `getStoreRegistries` | GET `/api/v1/system/store/sources/registries` | storesource.read | ✓ | ✓ | – | – | – | Registry-Allowlist für Image-Dienste lesen (Betreiber) |
| `setStoreRegistries` | PUT `/api/v1/system/store/sources/registries` | storesource.manage | ✓ | ✓ | – | – | – | Registry-Allowlist für Image-Dienste setzen (Betreiber) |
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
| `getEnvironmentSsh` | GET `/api/v1/environments/{environmentId}/ssh` | ssh.read | ✓ | ✓ | – | ✓ | – | SSH/SFTP-Zugang der Umgebung lesen |
| `listSshUsers` | GET `/api/v1/environments/{environmentId}/ssh-users` | ssh.read | ✓ | ✓ | – | ✓ | ✓ | SSH-Benutzer der Umgebung auflisten |
| `createSshUser` | POST `/api/v1/environments/{environmentId}/ssh-users` | ssh.manage | ✓ | ✓ | – | ✓ | ✓ | SSH-Benutzer anlegen |
| `setSshUserPassword` | POST `/api/v1/environments/{environmentId}/ssh-users/{sshUserId}/password` | ssh.manage | ✓ | ✓ | – | ✓ | – | SFTP-/SSH-Passwort neu setzen oder erzeugen |
| `getSshUser` | GET `/api/v1/environments/{environmentId}/ssh-users/{sshUserId}` | ssh.read | ✓ | ✓ | – | – | – | SSH-Benutzer abrufen |
| `updateSshUser` | PATCH `/api/v1/environments/{environmentId}/ssh-users/{sshUserId}` | ssh.manage | ✓ | ✓ | – | ✓ | – | SSH-Benutzer ändern (Schlüssel, Shell, sperren) |
| `deleteSshUser` | DELETE `/api/v1/environments/{environmentId}/ssh-users/{sshUserId}` | ssh.manage | ✓ | ✓ | – | ✓ | ✓ | SSH-Benutzer löschen (Plan, dann bestätigen) |
| `listCronJobs` | GET `/api/v1/environments/{environmentId}/cron-jobs` | cron.read | ✓ | ✓ | – | ✓ | ✓ | Cron-Jobs der Umgebung auflisten |
| `createCronJob` | POST `/api/v1/environments/{environmentId}/cron-jobs` | cron.manage | ✓ | ✓ | – | ✓ | ✓ | Cron-Job anlegen |
| `updateCronJob` | PUT `/api/v1/environments/{environmentId}/cron-jobs/{cronJobId}` | cron.manage | ✓ | ✓ | – | ✓ | – | Cron-Job ersetzen |
| `deleteCronJob` | DELETE `/api/v1/environments/{environmentId}/cron-jobs/{cronJobId}` | cron.manage | ✓ | ✓ | – | ✓ | ✓ | Cron-Job löschen |
| `runCronJob` | POST `/api/v1/environments/{environmentId}/cron-jobs/{cronJobId}/run` | cron.manage | ✓ | ✓ | – | ✓ | ✓ | Cron-Job jetzt ausführen |
| `listCronJobRuns` | GET `/api/v1/environments/{environmentId}/cron-jobs/{cronJobId}/runs` | cron.read | ✓ | ✓ | – | ✓ | – | Laufverlauf eines Cron-Jobs |
| `listEnvironmentFiles` | GET `/api/v1/environments/{environmentId}/files` | files.read | ✓ | ✓ | – | ✓ | – | Verzeichnis auflisten (Dateimanager) |
| `getEnvironmentFileContent` | GET `/api/v1/environments/{environmentId}/files/content` | files.read | ✓ | ✓ | – | – | – | Textdatei lesen |
| `putEnvironmentFileContent` | PUT `/api/v1/environments/{environmentId}/files/content` | files.write | ✓ | ✓ | – | – | – | Textdatei speichern |
| `uploadEnvironmentFiles` | POST `/api/v1/environments/{environmentId}/files/upload` | files.write | ✓ | – | – | – | – | Dateien hochladen (multipart) |
| `createEnvironmentFileUpload` | POST `/api/v1/environments/{environmentId}/files/upload-link` | files.write | ✓ | ✓ | – | – | – | Adresse für den binären Datei-Upload erzeugen |
| `createEnvironmentFileDownload` | POST `/api/v1/environments/{environmentId}/files/download` | files.read | ✓ | ✓ | – | – | – | Signierte Download-Adresse erzeugen |
| `runEnvironmentFileOp` | POST `/api/v1/environments/{environmentId}/files/ops` | files.write | ✓ | ✓ | – | – | – | Dateioperation (Ordner, verschieben, kopieren, Rechte, löschen, entpacken, packen) |
| `createTerminalSession` | POST `/api/v1/environments/{environmentId}/terminal-sessions` | terminal.use | ✓ | ✓ | – | – | – | Web-Terminal öffnen |
| `closeTerminalSession` | DELETE `/api/v1/environments/{environmentId}/terminal-sessions/{terminalSessionId}` | terminal.use | ✓ | ✓ | – | – | – | Terminal-Sitzung beenden |

### (nicht zugeordnet)

| operationId | Methode Pfad | Fähigkeit | Impl. | Test | Echt | UI | CLI | Zusammenfassung |
|---|---|---|---|---|---|---|---|---|
| `getPhpCatalog` | GET `/api/v1/system/php` | php.system.read | ✓ | ✓ | – | – | – | PHP-Versionen, Patchstand und Sicherheitslage (Betreiber) |
| `updatePhpSettings` | PUT `/api/v1/system/php/settings` | php.system.manage | ✓ | ✓ | – | – | – | Globale PHP-Einstellungen ändern (Betreiber) |
| `setPhpVersionEnabled` | PATCH `/api/v1/system/php/versions/{version}` | php.system.manage | ✓ | ✓ | – | – | – | PHP-Version für Kunden freigeben oder sperren (Betreiber) |
| `listPhpPlanPolicies` | GET `/api/v1/system/php/plans` | php.system.read | ✓ | ✓ | – | – | – | PHP-Richtlinie je Tarif (Betreiber) |
| `setPhpPlanPolicy` | PUT `/api/v1/system/php/plans/{planId}` | php.system.manage | ✓ | ✓ | – | – | – | PHP-Richtlinie eines Tarifs setzen (Betreiber) |
| `checkPhpSecurity` | POST `/api/v1/system/php/check` | php.system.manage | ✓ | ✓ | – | – | – | PHP-Sicherheitslage jetzt prüfen (Betreiber) |
| `upgradePhpServices` | POST `/api/v1/system/php/upgrades` | php.system.manage | ✓ | ✓ | – | – | – | Betroffene Services auf den neuesten Patchstand bringen (Plan, dann bestätigen) |
| `applyPhpDefaults` | POST `/api/v1/system/php/defaults/apply` | php.system.manage | ✓ | ✓ | – | – | – | Geänderte Systemstandards auf alle Services anwenden, die sie nutzen (Plan, dann bestätigen) |
| `listStacks` | GET `/api/v1/stacks` | stack.read | ✓ | ✓ | – | – | – | Eigene Compose-Stacks auflisten |
| `createStack` | POST `/api/v1/environments/{environmentId}/stacks` | stack.manage | ✓ | ✓ | – | – | – | Stack anlegen und Deploy-Key erzeugen |
| `getStack` | GET `/api/v1/stacks/{stackId}` | stack.read | ✓ | ✓ | – | ✓ | – | Stack lesen |
| `updateStack` | PATCH `/api/v1/stacks/{stackId}` | stack.manage | ✓ | – | – | – | – | Name, Repository oder Ref ändern |
| `deleteStack` | DELETE `/api/v1/stacks/{stackId}` | stack.manage | ✓ | ✓ | – | ✓ | – | Stack löschen (Plan, dann bestätigen) |
| `updateStackConfig` | PUT `/api/v1/stacks/{stackId}/config` | stack.manage | ✓ | ✓ | – | ✓ | – | Entscheidungen des Betreibers ändern |
| `getStackKey` | GET `/api/v1/stacks/{stackId}/key` | stack.read | ✓ | ✓ | – | ✓ | – | Deploy-Key und Stand der Serverfreigabe |
| `deleteStackKey` | DELETE `/api/v1/stacks/{stackId}/key` | stack.manage | ✓ | – | – | ✓ | – | Deploy-Key löschen |
| `rotateStackKey` | POST `/api/v1/stacks/{stackId}/key/rotate` | stack.manage | ✓ | ✓ | – | ✓ | – | Deploy-Key erneuern |
| `inspectStack` | POST `/api/v1/stacks/{stackId}/inspect` | stack.manage | ✓ | ✓ | – | ✓ | – | Ref prüfen (stack.inspect) |
| `listStackVariables` | GET `/api/v1/stacks/{stackId}/variables` | stack.read | ✓ | ✓ | – | ✓ | – | Variablen des Stacks |
| `updateStackVariables` | PUT `/api/v1/stacks/{stackId}/variables` | stack.manage | ✓ | ✓ | – | ✓ | – | Variablen setzen und löschen |
| `importStackVariables` | POST `/api/v1/stacks/{stackId}/variables/import` | stack.manage | ✓ | ✓ | – | ✓ | – | Eingefügten .env-Block übernehmen |
| `deployStack` | POST `/api/v1/stacks/{stackId}/deploy` | stack.manage | ✓ | ✓ | – | ✓ | – | Ausrollen (Plan, dann bestätigen) |
| `listStackRevisions` | GET `/api/v1/stacks/{stackId}/revisions` | stack.read | ✓ | ✓ | – | ✓ | – | Revisionen (Verlauf) |
| `rollbackStack` | POST `/api/v1/stacks/{stackId}/revisions/{revisionId}/rollback` | stack.manage | ✓ | ✓ | – | ✓ | – | Auf eine frühere Revision zurückrollen (Plan, dann bestätigen) |
| `controlStack` | POST `/api/v1/stacks/{stackId}/control` | stack.manage | ✓ | ✓ | – | ✓ | – | Starten, Stoppen, Neustarten (ganzer Stack oder ein Dienst) |
| `getStackStatus` | GET `/api/v1/stacks/{stackId}/status` | stack.read | ✓ | ✓ | – | ✓ | – | Zustand der Dienste |
| `getStackLogs` | GET `/api/v1/stacks/{stackId}/logs` | stack.read | ✓ | ✓ | – | ✓ | – | Log eines Dienstes |
| `listStackDomains` | GET `/api/v1/stacks/{stackId}/domains` | stack.read | ✓ | ✓ | – | ✓ | – | Domains des Stacks |
| `createStackDomain` | POST `/api/v1/stacks/{stackId}/domains` | stack.manage | ✓ | ✓ | – | ✓ | – | Eigene Domain auf den gerouteten Dienst legen |
| `issueStackTemporaryAddress` | POST `/api/v1/stacks/{stackId}/temporary-addresses` | stack.manage | ✓ | – | – | ✓ | – | Temporäre Adresse für den Stack ausstellen |
| `getServicePhp` | GET `/api/v1/services/{serviceId}/php` | php.read | ✓ | ✓ | – | ✓ | ✓ | PHP-Einstellungen eines Services |
| `updateServicePhp` | PUT `/api/v1/services/{serviceId}/php` | php.manage | ✓ | ✓ | – | ✓ | ✓ | PHP-Einstellungen ändern (Plan, dann bestätigen) |
| `upgradeServicePhp` | POST `/api/v1/services/{serviceId}/php/upgrade` | php.manage | ✓ | ✓ | – | ✓ | – | PHP-Version aktualisieren (Plan, dann bestätigen) |
| `listStoreUpdates` | GET `/api/v1/system/store/updates` | store.read | ✓ | ✓ | – | – | – | Store-Updates: Dienste mit neuerer Vorlagenversion |
| `listStoreItems` | GET `/api/v1/system/store/items` | store.read | ✓ | ✓ | – | – | – | Eigene Store-Einträge auflisten (Betreiber, mit Entwürfen und deaktivierten) |
| `createStoreItem` | POST `/api/v1/system/store/items` | store.manage | ✓ | ✓ | – | – | – | Store-Eintrag anlegen (Entwurf) |
| `importStoreItem` | POST `/api/v1/system/store/items/import` | store.manage | ✓ | ✓ | – | – | – | Vorlage aus einer Bundle-Datei importieren (immer als Entwurf) |
| `exportStoreItem` | GET `/api/v1/system/store/items/{storeItemId}/export` | store.read | ✓ | ✓ | – | – | – | Vorlage als Bundle-Datei exportieren |
| `getStoreItemAdmin` | GET `/api/v1/system/store/items/{storeItemId}` | store.read | ✓ | ✓ | – | ✓ | – | Store-Eintrag mit Arbeitsversion abrufen |
| `updateStoreItem` | PATCH `/api/v1/system/store/items/{storeItemId}` | store.manage | ✓ | ✓ | – | ✓ | – | Store-Eintrag ändern |
| `deleteStoreItem` | DELETE `/api/v1/system/store/items/{storeItemId}` | store.manage | ✓ | ✓ | – | ✓ | – | Store-Eintrag löschen (Plan, dann bestätigen) |
| `publishStoreItem` | POST `/api/v1/system/store/items/{storeItemId}/publish` | store.manage | ✓ | ✓ | – | – | – | Arbeitsversion veröffentlichen (Plan, dann bestätigen) |
| `disableStoreItem` | POST `/api/v1/system/store/items/{storeItemId}/disable` | store.manage | ✓ | ✓ | – | – | – | Store-Eintrag deaktivieren (Plan, dann bestätigen) |
| `enableStoreItem` | POST `/api/v1/system/store/items/{storeItemId}/enable` | store.manage | ✓ | ✓ | – | – | – | Deaktivierten Store-Eintrag wieder aktivieren |
| `getStoreItemImageApproval` | GET `/api/v1/system/store/items/{storeItemId}/image-approval` | store.read | ✓ | ✓ | – | ✓ | – | Freigabe des Images auf den Servern (Betreiber) |
| `listStoreItemVersions` | GET `/api/v1/system/store/items/{storeItemId}/versions` | store.read | ✓ | ✓ | – | ✓ | – | Versionen eines Eintrags (neueste zuerst, ohne Skripttext) |
| `getStoreItemVersion` | GET `/api/v1/system/store/items/{storeItemId}/versions/{version}` | store.read | ✓ | ✓ | – | ✓ | – | Eine Version mit Skripten abrufen |
| `testRunStoreItem` | POST `/api/v1/system/store/items/{storeItemId}/versions/{version}/test-run` | store.manage | ✓ | ✓ | – | ✓ | – | Testlauf der Skripte in einer Wegwerf-Kopie einer Umgebung |
| `listStoreItemInstallations` | GET `/api/v1/system/store/items/{storeItemId}/installations` | store.read | ✓ | ✓ | – | ✓ | – | Installationen eines Eintrags (welche Version wo läuft) |
| `checkStoreScripts` | POST `/api/v1/system/store/scripts/check` | store.manage | ✓ | ✓ | – | ✓ | – | Skripte prüfen, ohne zu speichern |
| `listOperatorCapabilities` | GET `/api/v1/system/operator-capabilities` | operator.team.read | ✓ | ✓ | – | – | – | Katalog der Betreiber-Fähigkeiten (gruppiert nach Bereich) |
| `listOperatorRoles` | GET `/api/v1/system/operator-roles` | operator.team.read | ✓ | ✓ | – | – | – | Betreiberrollen (feste Rollen, ggf. frühere eigene Rollen) |
| `updateOperatorRole` | PATCH `/api/v1/system/operator-roles/{roleId}` | operator.team.manage | ✓ | ✓ | – | – | – | Berechtigungen einer festen Rolle einstellen (nur Administratoren) |
| `listOperators` | GET `/api/v1/system/operators` | operator.team.read | ✓ | ✓ | – | – | – | Betreiber mit ihrer Rolle |
| `getOperator` | GET `/api/v1/system/operators/{userId}` | operator.team.read | ✓ | ✓ | – | – | – | Einen Betreiber ansehen (Rolle, Status, zweiter Faktor, letzte Anmeldung) |
| `updateOperator` | PATCH `/api/v1/system/operators/{userId}` | operator.team.manage | ✓ | ✓ | – | – | – | Betreiber deaktivieren oder reaktivieren (nur Administratoren) |
| `removeOperator` | DELETE `/api/v1/system/operators/{userId}` | operator.team.manage | ✓ | ✓ | – | – | – | Betreiber aus dem Team entfernen (nur Administratoren) |
| `createOperatorPasswordLink` | POST `/api/v1/system/operators/{userId}/password-link` | operator.team.manage | ✓ | ✓ | – | – | – | Passwort-Link für einen Betreiber senden oder kopieren (nur Administratoren) |
| `assignOperatorRole` | PUT `/api/v1/system/operators/{userId}/role` | operator.team.manage | ✓ | ✓ | – | – | – | Rolle eines Betreibers setzen (nur Administratoren) |

## Anhang B: nexusd-Operationen je Backend

Quelle: Operationstabellen in `contracts/nexusd-ops.md` gegen die Läufer in `components/nexusd/internal/api/api.go` und die Backends in `internal/backend/{fake,incus}`. **Hinweis:** „Incus umgesetzt“ heißt: Code vorhanden und in Tests gegen den nachgebauten Incus-REST-Mock geprüft. Welche Pfade auf dem echten Host gelaufen sind, steht im Kurzfazit.

Im Vertrag: 170 Operationen; im Code mit Läufer und Schema: 165; Fake-Backend umgesetzt: 150; Incus umgesetzt: 147; Handler (backend-unabhängig): 8.

Fake: „nicht unterstützt“ = Operation antwortet `backend.error` (eingebettetes `backend.Unsupported`). Incus: „Stub“ = Methode antwortet „not implemented“; „nicht umgesetzt“ = nicht überschrieben, also ebenfalls `backend.error`.

| Operation | Abschnitt im Vertrag | Im Code | Fake | Incus | Tests |
|---|---|---|---|---|---|
| `host.info` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `host.health` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops |
| `node.baseline` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.create` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.clone` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.update_limits` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `cell.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.undelete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.purge` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.purge_now` | Operationen | nur Vertrag | – | – | – |
| `cell.start` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.stop` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.list` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.egress.set` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.quarantine` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.compare` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `cell.release` | Operationen | ✓ | umgesetzt | Stub | API/Ops, Fake, Incus (Mock) |
| `route.set` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `route.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `route.list` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.create` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.list` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.diff` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.restore` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `snapshot.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `cell.export` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `cell.import` | Operationen | nur Vertrag | – | – | – |
| `cell.import.prepare` | Operationen | nur Vertrag | – | – | – |
| `build.run` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `compose.check` | Operationen | ✓ | Handler | Handler | API/Ops |
| `workload.deploy` | Operationen | ✓ | umgesetzt | Stub | API/Ops, Fake, Incus (Mock) |
| `workload.upload.prepare` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.upload.inspect` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.logs` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.start` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.stop` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.restart` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.status` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `workload.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `database.create` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `database.delete` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `database.rotate_password` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `database.access.set` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `node.info` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `metrics.sample` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `node.isolate` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `node.release` | Operationen | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `node.decommission` | Operationen | ✓ | Handler | Handler | API/Ops |
| `node.activate` | Operationen | ✓ | Handler | Handler | API/Ops |
| `node.admit` | Operationen | ✓ | Handler | Handler | API/Ops |
| `node.revoke` | Operationen | ✓ | Handler | Handler | API/Ops |
| `node.admitted.list` | Operationen | ✓ | Handler | Handler | API/Ops |
| `node.join.expect` | Operationen | ✓ | Handler | Handler | API/Ops |
| `host.keys.rotate` | Operationen | ✓ | Handler | Handler | API/Ops |
| `system.update.apply` | Operationen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `platform.cell.ensure` | Plattform-Zellen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `platform.cell.status` | Plattform-Zellen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `node.ports.set` | Plattform-Zellen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `port.set` | Plattform-Zellen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `port.delete` | Plattform-Zellen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `port.list` | Plattform-Zellen | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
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
| `mail.domain.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.domain.delete` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.mailbox.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.mailbox.delete` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.purge` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.purge_now` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | nur Vertrag | – | – | – |
| `mail.alias.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.alias.delete` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.dkim.rotate` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.queue.status` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.selftest` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.cert.sync` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.replication.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.queue.list` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.queue.action` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.quarantine.list` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.quarantine.release` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.quarantine.delete` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.spam.stats` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `mail.webmail.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `mail.webmail.login.set` | Mail (Postfix, Dovecot, Rspamd in `p-mail`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `ai.runtime.set` | Lokale KI (Ollama in `p-ai`, ADR-0026) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `ai.runtime.status` | Lokale KI (Ollama in `p-ai`, ADR-0026) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `ai.model.pull` | Lokale KI (Ollama in `p-ai`, ADR-0026) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `ai.model.delete` | Lokale KI (Ollama in `p-ai`, ADR-0026) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `ai.model.list` | Lokale KI (Ollama in `p-ai`, ADR-0026) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `ingress.tunnel.set` | Ingress (`cloudflared`) | ✓ | nicht unterstützt | umgesetzt | API/Ops, Incus (Mock) |
| `ingress.tunnel.status` | Ingress (`cloudflared`) | ✓ | nicht unterstützt | umgesetzt | API/Ops |
| `runtime.install` | Laufzeiten und Pakete (in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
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
| `store.script.start` | Store-Skripte (`store.script.run`, ADR-0018) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `store.script.status` | Store-Skripte (`store.script.run`, ADR-0018) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `store.script.cancel` | Store-Skripte (`store.script.run`, ADR-0018) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `ssh.user.set` | SSH-Gateway (`p-ssh`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `ssh.user.delete` | SSH-Gateway (`p-ssh`) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `ssh.gateway.set` | SSH-Gateway (`p-ssh`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `image.resolve` | Container-Dienste (`runtime: image`, ADR-0028, verbindlich ab 2026-12-05) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `image.approvals.list` | Container-Dienste (`runtime: image`, ADR-0028, verbindlich ab 2026-12-05) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `stack.key.create` | Eigene Compose-Stacks (`runtime: compose` mit `stack`, ADR-0030, verbindlich ab 2026-12-09) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `stack.key.rotate` | Eigene Compose-Stacks (`runtime: compose` mit `stack`, ADR-0030, verbindlich ab 2026-12-09) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `stack.key.delete` | Eigene Compose-Stacks (`runtime: compose` mit `stack`, ADR-0030, verbindlich ab 2026-12-09) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `stack.inspect` | Eigene Compose-Stacks (`runtime: compose` mit `stack`, ADR-0030, verbindlich ab 2026-12-09) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `stack.approvals.list` | Eigene Compose-Stacks (`runtime: compose` mit `stack`, ADR-0030, verbindlich ab 2026-12-09) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `git.key.create` | Private Git-Repos von Kunden-Services (`source.private`, ADR-0031) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `git.key.rotate` | Private Git-Repos von Kunden-Services (`source.private`, ADR-0031) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `git.key.delete` | Private Git-Repos von Kunden-Services (`source.private`, ADR-0031) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `git.check` | Private Git-Repos von Kunden-Services (`source.private`, ADR-0031) | ✓ | umgesetzt | umgesetzt | API/Ops, Incus (Mock) |
| `waf.config.set` | WAF (Edge, Coraza in `p-edge`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `ips.config.set` | Einbruchsabwehr (CrowdSec \| Fail2Ban in `p-edge`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `ips.decisions.list` | Einbruchsabwehr (CrowdSec \| Fail2Ban in `p-edge`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `ips.ban` | Einbruchsabwehr (CrowdSec \| Fail2Ban in `p-edge`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `ips.unban` | Einbruchsabwehr (CrowdSec \| Fail2Ban in `p-edge`) | ✓ | umgesetzt | nicht umgesetzt | API/Ops, Fake |
| `malware.scan.start` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `malware.scan.status` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `malware.scan.report` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `malware.scan.cancel` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `malware.signatures.update` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `malware.quarantine.move` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `malware.quarantine.restore` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `malware.quarantine.delete` | Schadsoftware (`p-scan`, Quarantäne) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `wp.inventory` | WordPress (WP-CLI in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `wp.update` | WordPress (WP-CLI in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `wp.clone` | WordPress (WP-CLI in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `wp.maintenance` | WordPress (WP-CLI in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `wp.hardening` | WordPress (WP-CLI in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `wp.admin.reset_password` | WordPress (WP-CLI in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `wp.search_replace` | WordPress (WP-CLI in Projektzellen) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.restic.init` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.restic.backup` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.restic.check` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake |
| `backup.restic.restore` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.restic.forget` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.restic.status` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.restic.snapshots` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.restic.ls` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.restic.verify` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `backup.target.test` | restic (Sicherung auf Ziele) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `inventory.collect` | Inventar für den Schwachstellen-Abgleich | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dbadmin.start` | Datenbank-Verwaltung im Browser (`dbadmin.*`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |
| `dbadmin.stop` | Datenbank-Verwaltung im Browser (`dbadmin.*`) | ✓ | umgesetzt | umgesetzt | API/Ops, Fake, Incus (Mock) |

Im Code, aber nicht in der Operationstabelle des Vertrags: `php.config.set`.

## Anhang C: UI-Seiten

„Status“ vergleicht die API-Aufrufe der Seite (samt eingebundener Teilkomponenten) mit den Routen der Control Plane: *echte Daten*, *teils echt*, *nur Platzhalter (501)* oder *ohne API-Aufruf*. Aufrufe mit dynamisch gebautem Pfad werden nicht erkannt.

| Route | Titel (i18n) | Fähigkeiten | API-Aufrufe | Status |
|---|---|---|---|---|
| `/login` |  | – | 2 | echte Daten |
| `/enrol-passkey` | enrol.title | – | 2 | echte Daten |
| `/` | nav.overview | – | 9 | echte Daten |
| `/customers` | nav.customers | customer.create | 17 | echte Daten |
| `/customers/:id/:section?` | (Detail) | customer.create | 42 | echte Daten |
| `/subscriptions` | nav.subscriptions | subscription.read | 15 | echte Daten |
| `/subscriptions/:id/:section?` | (Detail) | subscription.read | 89 | echte Daten |
| `/projects` | nav.projects | project.read | 14 | echte Daten |
| `/projects/:id/:section?` | (Detail) | project.read | 67 | echte Daten |
| `/environments/:id/cron` | (Detail) | cron.read | 12 | echte Daten |
| `/environments/:id/wordpress` | (Detail) | wordpress.read | 9 | echte Daten |
| `/environments/:id/:section?` | (Detail) | project.read | 56 | echte Daten |
| `/store` | nav.store | extension.read, extension.manage | 1 | echte Daten |
| `/store/:id` | (Detail) | extension.read, extension.manage | 2 | echte Daten |
| `/system/store-items/:id` | (Detail) | store.manage | 13 | echte Daten |
| `/software` | nav.software | software.read | 7 | echte Daten |
| `/security` | nav.security | – | 61 | echte Daten |
| `/account/security` | user.account_security | – | 49 | echte Daten |
| `/security/findings/:id` | (Detail) | security.read | 4 | echte Daten |
| `/security/quarantines/:id` | (Detail) | security.read | 7 | echte Daten |
| `/bulk/:id` | (Detail) | – | 7 | echte Daten |
| `/billing` | nav.billing | billing.read | 17 | echte Daten |
| `/billing/return` | nav.billing | billing.read | 2 | echte Daten |
| `/services` | nav.services | service.read | 14 | echte Daten |
| `/services/new` | services.new | service.manage | 12 | echte Daten |
| `/services/:id/:section?` | (Detail) | service.read | 64 | echte Daten |
| `/domains` | nav.domains | domain.read | 24 | echte Daten |
| `/domains/:id/:section?` | (Detail) | domain.read | 32 | echte Daten |
| `/backups` | nav.backups | backup.read | 6 | echte Daten |
| `/automations` | nav.automations | automation.read | 7 | echte Daten |
| `/automations/new` | automations.new | automation.manage | 11 | echte Daten |
| `/automations/:id` | (Detail) | automation.read | 11 | echte Daten |
| `/automations/:id/runs/:runId` | (Detail) | automation.read | 11 | echte Daten |
| `/plans` | nav.plans | serviceplan.manage | 5 | echte Daten |
| `/system/nodes/:id` | (Detail) | node.manage | 17 | echte Daten |
| `/system/integrations/:id` | (Detail) | integration.read | 23 | echte Daten |
| `/stacks/:id` | (Detail) | stack.read | 45 | echte Daten |
| `/system/audit` | nav.audit | system.read | 14 | echte Daten |
| `/docs` | docs.title | – | 0 | ohne API-Aufruf |
| `/docs/:path(.*)` | docs.title | – | 0 | ohne API-Aufruf |
| `/help` | nav.help | help.read | 4 | echte Daten |
| `/mail` | nav.mail | mail.read | 5 | echte Daten |
| `/mail/domains/:id/:section?` | (Detail) | mail.read | 39 | echte Daten |
| `/world` | nav.world | system.read | 23 | echte Daten |
| `/set-password` | setpw.title_invite | – | 4 | echte Daten |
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
| files | `/files` | hosting | files.read | more |
| store | `/store` | hosting | extension.read, extension.manage | more |
| software | `/software` | hosting | software.read | more |
| world | `/world` | operations | system.read | more |
| servers | `/system/nodes` | operations | node.manage | more |
| php | `/system/php` | operations | php.system.read | more |
| backuptargets | `/system/backup-targets` | operations | backuptarget.read | more |
| updates | `/system/updates` | operations | system.update | more |
| audit | `/system/audit` | operations | system.read | more |
| plans | `/plans` | admin | serviceplan.manage | more |
| storeadmin | `/system/store-items` | admin | store.manage | more |
| settings | `/system/settings` | admin | settings.read | more |
| security | `/security` | admin | authenticated | more |
| help | `/help` | system | help.read | footer |
| docs | `/docs` | system | system.read, service.env.read | footer |

UI ruft 413 verschiedene Operationen auf, davon 0 noch 501.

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
