# Status und Übergabe – OpenNexus OS

Stand: 2026-12-09 (Stand des Codes: `main` ab 2026-12-08) · Zielgruppe: das übernehmende Team.

**Neu seit 2026-12-02 (Kurzfassung, Einzelheiten im CHANGELOG):** Container-Dienste aus Images mit Modulsperre und Basisprüfung ([ADR-0028](decisions/adr-0028-container-workloads.md), BC-30 bis BC-43); Transport gehärtet ([Prüfbericht HP-01 bis HP-23](security/reviews/2026-12-haertung-pqc-minimierung.md)): signierter Edge-Caddy Pflicht, **Eingang ab Werk direkt** (Cloudflare Tunnel nur mit `--ingress tunnel`), nexusd nur Unix-Socket, TLS 1.3 mit `X25519MLKEM768`, sshd mit PQ-Hybrid-Kex, Kunden-Gateway nur Schlüssel; „weniger Funktionen“ ([Usability-Review](qualitaet/usability-review-2026-12.md), HP-10): Modulschalter, feste Betreiberrollen, Passkey-Pflicht für Betreiber, Selbstregistrierung und **System-Terminal entfernt** (ADR-0027 überholt); Mehrknoten ([ADR-0029](decisions/adr-0029-multi-node-sicher.md)) Phasen 0 bis 4 (Schlüsseltausch, Worker-Update, Umzug über das Relay, hybride Identität mit ML-DSA-65), **gesperrt** hinter `NEXUS_MULTI_NODE_ENABLED=0` bis zur Abnahme.
Zahlen aus `docs/feature-status.md` (erzeugt mit `node scripts/feature-status.mjs`), Prioritäten aus `docs/versions/1.2.md`. Was seit dem letzten Stand neu dazukam, steht in `CHANGELOG.md`.

## 1. Was OpenNexus OS ist

Open-Source-Hosting-Distribution: Panel wie Plesk (Kunden, Abos, Servicepläne, Domains, Mail), Git/Docker-Services wie Coolify, Automatisierungen wie n8n, KI-Anbieter für Kunden. Jedes Projekt läuft in einer eigenen Incus-Zelle (in Kundentexten: „Container“). Deutsch zuerst, de/en/fr/es.

| Baustein | Pfad | Technik | Rolle |
|---|---|---|---|
| nexusd | `components/nexusd` | Go | einziger privilegierter Prozess auf dem Host; signierte Operationen, feste Argumentvektoren, keine Shell (`internal/nosh`-Tests) |
| Control Plane | `components/control-plane` | Symfony 8.1 / PHP 8.4, SQLite (dev) / PostgreSQL (prod), Messenger-Worker | API, Jobs, Audit, Rechte |
| UI | `components/ui` | Vue 3, TypeScript, Vite | Kunden- und Betreiberoberfläche |
| CLI | `components/cli` | Go | 92 Befehle gegen den Vertrag |
| Verträge | `contracts/` | OpenAPI (`openapi.yaml`, 718 Operationen), `nexusd-ops.md`, `i18n.md`, `audit-events.md` | **contract-first**: erst Vertrag, dann Code |
| Entscheidungen | `docs/decisions/` | ADR-0001 … ADR-0030 verbindlich (ADR-0027 überholt) |

## 2. Zahlen

| Kennzahl | Wert |
|---|---|
| API-Operationen im Vertrag (`contracts/openapi.yaml`, `ContractTest` zählt 709) | 709 (neu 2026-12-02: `getOperator`, `updateOperator`, `removeOperator`, `getSubscriptionMember`) |
| davon umgesetzt (nicht 501) | 705 (4 offen: Selbstregistrierung, Backlog B1 – bewusst noch nicht gebaut) |
| davon durch PHPUnit abgedeckt | 692 von 701; Mandantentrennung zusätzlich generiert über alle Pfad-IDs (`TenantIsolationContractTest`) |
| nexusd-Operationen Vertrag / Code | 149 / 146 |
| UI-Routen / mit echten Daten | 47 / 41 |

Die Operationen je Bereich stehen in `docs/feature-status.md`; neue Operationen kommen mit dem Vertrag und werden dort und in `ContractTest` gezählt.

Letzte dokumentierte Vollläufe: PHPUnit 1069 Tests (2026-11-29, ca. 59 min, einzeln laufen lassen; der eine rote Test ist seitdem behoben), Vitest 655 grün (2026-11-29), nexusd `make -C components/nexusd test` grün. Gezielt testen: `make test-fast`.

## 3. Echter Host (Test-Server)

- Debian-13-VM `OpenNexusReal`, 10,6 GB RAM, 4 GB Swap-Datei, Platte 138 GB (Zellen-Pool 100 GB, Loop-Datei `/var/lib/opennexus/pool.img`) – höchstens 2 schwere Prozesse (Tests/Builds/Agents) gleichzeitig.
- Panel läuft als Dienst `opennexus-dev` (Dev-Stack, startet beim Booten); Worker neu laden: `make worker-reload` (nur PHP-Prozess beenden, nie die Bash-Schleife). Freigabeseite: `https://approve.pipercode.dev` → `127.0.0.1:18730` (Tunnel-Eintrag **vor** `*.pipercode.dev`), nexusd-Drop-in `/etc/systemd/system/nexusd.service.d/approval.conf`.
- Incus; nexusd als systemd-Dienst (Socket `/run/nexusd/nexusd.sock`; auf der Test-VM zusätzlich `127.0.0.1:7710` für den Dev-Stack, `--nexusd-tcp`).
- Eingang über **Cloudflare Tunnel** (die Test-VM ist ein Altbestand im Tunnel-Modus: `host-setup.sh` braucht dort `--ingress tunnel`, und weil der Dev-Stack nexusd über TCP anspricht, auch `--nexusd-tcp`; neue Installationen laufen ab Werk direkt, siehe [Installation](betrieb/installation.md)). Panel: `https://panel.pipercode.dev` → Vite-UI auf `127.0.0.1:18173`. Edge-Caddy in `p-edge` (10.77.0.2), Eingang `127.0.0.1:18080`. Server-Domain `pipercode.dev`, temporäre Adressen `<zufall>.pipercode.dev`.
- **Keine echten Kundendaten vor dem Umstieg auf `p-panel` (Entscheidung Betreiber 2026-11-29, Risikoliste R-22).** Die Test-VM bedient das Panel als Dev-Stack (Vite, Symfony `dev`); `sudo opennexus status` warnt, solange der Dev-Stack den öffentlichen Hostnamen bedient. Umstieg: [betrieb/umstieg-dev-auf-produktion.md](betrieb/umstieg-dev-auf-produktion.md). Dazu: Mail zuerst ohne Webmail, bis Host-Test T-30 bestanden ist ([qualitaet/host-tests-pruefpunkt-2.md](qualitaet/host-tests-pruefpunkt-2.md)).
- Plattformzellen: `p-edge` .2, `p-ssh` .5, `p-scan` .6, `p-panel` .7, `p-ai` .8 (lokale KI, Ollama, nur über `ai.runtime.set`, [ADR-0026](decisions/adr-0026-lokale-ki-plattformzelle-p-ai.md); ab Werk aus); Projektzellen ab 10.77.0.10.
- **Autostart (2026-11-28):** nach einem Neustart (die VM ist schon einmal wegen Speichermangel neu gestartet) kam das Panel nicht zurück, weil es als Dev-Stack lief. Neu: nexusd `Restart=always`, Zellen `boot.autostart` mit Priorität (Plattform vor Projekten, nexusd gleicht bei jedem Start nach, absichtlich gestoppte Zellen bleiben aus), Selbstprüfung `sudo opennexus status` (= `opennexus-status`; Betriebsbefehl [betrieb/opennexus-befehl.md](betrieb/opennexus-befehl.md)). Das Panel selbst kommt erst mit dem Produktions-Panel in `p-panel` von selbst: Umstieg [betrieb/umstieg-dev-auf-produktion.md](betrieb/umstieg-dev-auf-produktion.md) (**nicht ausgeführt**) oder als Zwischenlösung `scripts/dev-autostart/opennexus-dev.service` (nur Test-VM). Neues nexusd einspielen (siehe unten) und `host-setup.sh` erneut ausführen, damit die Dienst-Einheit `Restart=always` bekommt.
- Dev-Stack: läuft als `opennexus-dev.service` (Einstellungen in `~/.config/opennexus/dev.env`); Neustart nur mit `sudo systemctl restart opennexus-dev`. Nach Control-Plane-Änderungen reicht `bin/console cache:clear` plus `make worker-reload`.
- Store-Entwürfe ohne Panel-Login einspielen: `bin/console nexus:store:import <ordner> <id> --repo-url … --repo-ref …`.
- Neues nexusd einspielen (nur der Betreiber hat sudo): `make nexusd-install` baut und zeigt `sudo opennexus update nexusd --from … --sha256 …` (Prüfsumme, Neustart, Rückfall bei Fehler); ältere Hosts ohne `opennexus`: `sudo install -m 0755 components/nexusd/bin/nexusd /usr/local/libexec/opennexus/nexusd && sudo systemctl restart nexusd`
- Logs ohne sudo: `sg systemd-journal -c "journalctl -u nexusd …"`. In Zellen (`incus exec`) nur mit sudo – Diagnose-Befehle dem Betreiber geben.
- Zugangsdaten (Betreiber-Login, Cloudflare-Tokens) stehen **nicht** im Repo; beim Betreiber erfragen. Tokens nur im Panel oder in `.env.local` eingeben, nie in Chat/Tickets.

## 4. Auf dem echten Host grün (Stand 2026-11-29)

**Seit 2026-11-26/28 zusätzlich:** Mail mit Smarthost (Mailjet, extern zugestellt), Webmail-SSO, CalDAV/CardDAV, restic-Sicherung + Datei-Wiederherstellung, ClamAV + Quarantäne, Alarme, lokale KI `p-ai` (Ollama läuft, Modell geladen), Autostart nach Neustart, Edge-Auffangseiten statt leerer Antworten, Freigabeseite `approve.pipercode.dev`, KIWI-Testlauf bis `core:install` (Symfony-Projekt + Bundle per VCS + composer install + Bundle-Befehle). Protokolle: `docs/qualitaet/host-e2e-2026-11-26-*.md`, `host-e2e-2026-11-28.md`.

**2026-11-25:** Terminal + Stream-Relay, Cron in Zellen, Snapshots/Wiederherstellen, Dateimanager (neu als Explorer), MariaDB, PostgreSQL, Passwort neu erzeugen, **phpMyAdmin mit automatischer Anmeldung**, **Adminer**, **SSH/SFTP über das Gateway `p-ssh` (Schlüssel und Passwort)**, Contao als Store-Vorlage, Standardseite für leere Websites, temporäre Domains, Server-Domain hinter dem Tunnel. Protokoll: `docs/qualitaet/host-e2e-2026-11-25.md`.

## 5. Offen – Reihenfolge laut `docs/versions/1.2.md`

| Nr. | Thema | Stand |
|---|---|---|
| Q20 Rest | SSH-Login von außen über den öffentlichen Port; Binär-Upload/Bildvorschau im Dateimanager über den Relay | braucht direkte Erreichbarkeit (Hetzner) bzw. einen Test |
| ADR-0027 | Break-glass System-Terminal | **entfernt** (2026-12-06, HP-10). Root **in der Zelle** für Betreiber mit `content.access` bleibt ([Kunden-Terminal](handbuch/admin/kunden-terminal.md)); `host-setup.sh` räumt alte Einheiten weg |
| ADR-0029 | Mehrknoten sicher | Phasen 0 bis 4 umgesetzt, **gesperrt** (`NEXUS_MULTI_NODE_ENABLED=0`) bis zur Zwei-VM-Abnahme `scripts/tests/multi-node-2vm.sh` (MN-26) |
| HP-04/07/08/09, BC-42 | restliche Punkte des Härtungsberichts | umgesetzt (Sitzung im HttpOnly-Cookie mit CSRF und erzwungener CSP, Schlüssel je Zweck, zweite Signatur ML-DSA-65, MPTCP gesperrt; ruhende Daten Betreibersache, siehe [installation.md](betrieb/installation.md)); Einzelheiten im CHANGELOG |
| ADR-0030 | Eigene Compose-Stacks aus Git | angenommen (2026-12-09), Phase 0 und reiner Code von Phase 1 (Compose-Modell, Freigabe je Server); Deploy auf Incus folgt nach den Messwerten |
| ADR-0024 | Datenbank-Fernzugriff (Port je Datenbank, IP-Liste, TLS) | gebaut, **nur Mock-getestet**; neues nexusd bauen/einspielen und auf dem Host prüfen. Achtung: MariaDB `require_secure_transport` gilt auch für 127.0.0.1 – phpMyAdmin/Apps ohne TLS brechen, solange Fernzugriff an ist |
| Q22 | Backups mit echtem restic (SFTP/S3) + Wiederherstellungstest, Monitoring/Alarme mit echten Daten, ClamAV-Scan, WAF (Coraza im gebauten Caddy), WordPress, Update-Center | wartet |
| Q23 | PowerDNS `p-dns` (Port 53), Mail-Zelle Ende-zu-Ende (öffentliche IP, PTR, Port 25 oder Relay), Ollama, Stripe Testmodus, Integrationen | wartet; Mail braucht Hetzner-IP oder Relay (z. B. Brevo 587) |
| Q24/Q25 | Produktionsinstallation auf Hetzner-VPS (`install-panel.sh`, Control Plane in `p-panel` mit PostgreSQL), Runbook `docs/betrieb/hetzner.md`, `scripts/hetzner/` | Skripte fertig, **nie auf echtem Host gelaufen**. Neu 2026-11-28: Ein-Befehl-Installer `scripts/install.sh` ([betrieb/installation.md](betrieb/installation.md)), `build-release.sh`, `release.yml`, Signatur [release-signieren.md](betrieb/release-signieren.md); Signierschlüssel und `GH_ORG`/`GH_REPO` sind in `install.sh` eingetragen; offen: erster echter Lauf (Direktbetrieb ist jetzt der Standard) |
| Q9 | OS-Image (mkosi/UKI) + A/B-Updates | nie gebaut, nie gebootet |
| UI | Anzeige `usage.pendingDeletion` („in Löschung, zählt nicht“) | erledigt (Abonnement-Seite und Kundenübersicht, de/en/fr/es, Vitest) |
| Store-Updates | Dienste aus lokalen Vorlagen aktualisieren (Plan, Schnappschuss, `update`-Skript der neuen Version, Gesundheitsprüfung, bei Fehlschlag alte Version + Wiederherstellung), geführte Neuinstallation bei geändertem Stack, `uninstall` beim Löschen ([ADR-0018](decisions/adr-0018-store-editor-install-scripts.md) Nachtrag „Updates“) | gebaut, **nur Fake-/Mock-getestet**; auf dem Test-Server prüfen (KIWI 1.0.0 → 1.0.1) |
| Löschrichtlinie | Einstellungen › Löschen & Bestätigung: Grund Pflicht (Standard an), Passwort oder nur Passkey; zweite Signatur von nexusd bleibt immer ([ADR-0017](decisions/adr-0017-pruefpunkt-1-entscheidungen.md) Nachtrag 4) | gebaut und getestet (Fake-Backend); **Betreiber-Skripte müssen `reason` mitsenden** |
| Store | Preis & Freischaltung (Stripe) gebaut und getestet gegen simuliertes Stripe; KIWI-Vorlage wartet auf das KIWI-Team (`docs/store/kiwi-entwickler-anleitung.md`) | – |
| KIWI | Testlauf 1.0.1 bis `core:install` grün, dort `serverVersion`-Format behoben (c8a7a7f); Wiederholung + Veröffentlichung durch den Betreiber; 6 Wünsche ans Bundle-Team (`docs/store/kiwi-entwickler-anleitung.md` §8.6) | wartet auf Testlauf |
| Einzelbetrieb | Kunden/Abos/Abrechnung ausblendbar, interner Kunde „Eigene Projekte“ (Einstellungen › Allgemein) | gebaut, Fake-getestet |
| Monitoring | Betreiber-Monitoring (Server + Aufschlüsselung Kunde → Service), Plattenwert je Zelle per `du` | gebaut; nexusd mit Platten-Fix einspielen |
| Host-Tests | T-01 … T-35 aus Prüfpunkt 1 und 2 (u. a. T-30 Mail-Absender, T-35 SSH-Gateway nur Port 22) | ausstehend, braucht sudo des Betreibers |
| UX | Menü Betrieb/Verwaltung, Umbenennungen, Audit `docs/ux/audit-2026-11-29.md`; ein Hauptknopf je Karte und Beispiele in Feldern (Abo-Einstellungen, Automatisierung) seit 2026-12-02 erledigt, Test `uxaudit.test.ts` | weitgehend erledigt |
| Bewusst gestoppt | Geheimnisse/GitHub-Token je Store-Eintrag | **nicht bauen** (Entscheidung Betreiber) |

**Abnahme 1.2** (erst dann nach `docs/versions/done/` verschieben): bootfähiges Image mit A/B-Rollback, echte Incus-Zellen, externes Backup mit verifiziertem Restore, Monitoring in `/world`, DNS + Zertifikate + Mail Ende-zu-Ende, aktiver Security-Stack, Entwickler-Workflow mit CLI.

## 6. Sicherheit

**Prüfpunkt 2 (2026-11-29) ist gelaufen:** [Bericht](security/reviews/2026-11-29-pruefpunkt-2.md) (0 Kritisch, 3 Hoch, 9 Mittel, 11 Niedrig; die hohen und die billigen mittleren sind im Code behoben), [Risikoliste](security/risikoliste.md) mit den Entscheidungen für den Betreiber. Vor echten Kundendaten: neues nexusd einspielen, `composer install`, Abnahme auf der VM (T-01 … T-35), Entscheidungen 1–5 des Berichts, Umstieg auf die Produktionsinstallation. Der folgende Absatz ist der Stand **vor** Prüfpunkt 2 (die dort vorgemerkten Punkte sind im Bericht einzeln bewertet).

Vor echten Kundendaten: nächster unabhängiger Sicherheitsprüfpunkt. Vorgemerkt: ADR-0017 Nachtrag 2026-11-28 (Sammelfreigabe in nexusd, Passkey-Freigabe als erneute Anmeldung in `SecurityGate`), ADR-0021 (Administratoren sehen Kundeninhalte ohne Freigabe), ADR-0023 (SSH-Gateway-Schlüssel gruppenlesbar), ADR-0024 (Datenbank-Fernzugriff), `asRoot` in der Zelle (ADR-0027 sonst entfallen: das System-Terminal ist entfernt), der Härtungsbericht [2026-12](security/reviews/2026-12-haertung-pqc-minimierung.md) und der Mehrknotenbetrieb (ADR-0029, unabhängiger Prüfpunkt MN-26 vor dem Einschalten), Webmail-Loopback-Postfix ohne Anmeldung, `isOperator()`-Prüfungen (aufgeräumt, Zuordnung im Anhang von ADR-0021; übrig sind bewusste Betreiber-Identitätsprüfungen). Testplan: [security/securitytesting.md](security/securitytesting.md). Feste Regeln: nie Klartext-FTP (auch nicht für Backups), Geheimnisse nur write-only, Host-Setup nur mit Wegwerfdaten, kein `--dev-redeploy` auf Hosts mit echten Daten, cloudflared-Schlüssel-Fingerabdruck prüfen (`CC94B39C77AE7342A68B89628A682D308D4E5E73`).

## 7. Arbeitsweise

- Verträge zuerst (`contracts/`), ContractTest zählt die Operationen (aktuell 718) – bei neuen Operationen anpassen.
- Jede Änderung mit Tests: PHPUnit gezielt (`--filter`), Go `make -C components/nexusd test` (bzw. `make test-go`), Vitest + `vue-tsc`. Nie zwei PHPUnit-Läufe gleichzeitig (gemeinsame SQLite).
- Echte Host-Fehler bekommen einen Regressionstest, der die Wirklichkeit nachbildet (Incus-Mock).
- UI: jedes Feld mit Hinweis, „Was ist das?“ und Beispiel; i18n de/en/fr/es; Lucide-Icons; Tabellen für große Datenmengen.
- Commits mit Attribution, Doku (`docs/versions/1.2.md`, CHANGELOG, Feature-Status) nach jedem Merge nachziehen.
