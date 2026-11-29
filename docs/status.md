# Status und Übergabe – OpenNexus OS

Stand: 2026-11-28 · Branch `main` · Zielgruppe: das übernehmende Team.
Zahlen aus `docs/feature-status.md` (erzeugt mit `node scripts/feature-status.mjs`), Prioritäten aus `docs/versions/1.2.md`.

## 1. Was OpenNexus OS ist

Open-Source-Hosting-Distribution: Panel wie Plesk (Kunden, Abos, Servicepläne, Domains, Mail), Git/Docker-Services wie Coolify, Automatisierungen wie n8n, KI-Anbieter für Kunden. Jedes Projekt läuft in einer eigenen Incus-Zelle. Deutsch zuerst, de/en/fr/es.

| Baustein | Pfad | Technik | Rolle |
|---|---|---|---|
| nexusd | `components/nexusd` | Go | einziger privilegierter Prozess auf dem Host; signierte Operationen, feste Argumentvektoren, keine Shell (`internal/nosh`-Tests) |
| Control Plane | `components/control-plane` | Symfony 8.1 / PHP 8.4, SQLite (dev) / PostgreSQL (prod), Messenger-Worker | API, Jobs, Audit, Rechte |
| UI | `components/ui` | Vue 3, TypeScript, Vite | Kunden- und Betreiberoberfläche |
| CLI | `components/cli` | Go | 92 Befehle gegen den Vertrag |
| Verträge | `contracts/` | OpenAPI (`openapi.yaml`, 685 Operationen), `nexusd-ops.md`, `i18n.md`, `audit-events.md` | **contract-first**: erst Vertrag, dann Code |
| Verträge | `contracts/` | OpenAPI (`openapi.yaml`, 688 Operationen), `nexusd-ops.md`, `i18n.md`, `audit-events.md` | **contract-first**: erst Vertrag, dann Code |
| Entscheidungen | `docs/decisions/` | ADR-0001 … ADR-0027 | verbindlich |

## 2. Zahlen

| Kennzahl | Wert |
|---|---|
| API-Operationen im Vertrag | 685 (davon neu 2026-11-28: `getMonitoringBreakdown`, `createSystemShellSession`, `createApproverRegistration`, `applyPhpDefaults`, `resetEnvironment`, `getJobLog`; 2026-11-27: 5 × `purge*Now`) |
| API-Operationen im Vertrag | 688 (davon neu 2026-11-28: `getDeletionPolicy`, `listStoreUpdates`, `updateStoreService`, `reinstallStoreService`, `createSystemShellSession`, `createApproverRegistration`, `applyPhpDefaults`, `resetEnvironment`, `getJobLog`; 2026-11-27: 5 × `purge*Now`) |
| davon umgesetzt | 639 (4 offen: Selbstregistrierung, Backlog B1 – bewusst nicht bauen) |
| davon durch PHPUnit abgedeckt | 660 (von 664; Skript zählt seit 2026-11-26 auch Pfade aus Variablen) |
| nexusd-Operationen Vertrag / Code | 144 / 138 |
| UI-Routen / mit echten Daten | 45 / 39 |

Letzte Vollläufe: PHPUnit 699 Tests grün (ca. 41 min, nur einzeln laufen lassen), Vitest grün, `make test` (nexusd) grün. Seitdem nur gezielte Läufe nach jedem Merge.

## 3. Echter Host (Test-Server)

- Debian-13-VM `OpenNexusReal`, 8 GB RAM, **kein Swap** – höchstens 2 schwere Prozesse (Tests/Builds/Agents) gleichzeitig, sonst stürzt die VM ab.
- Incus; nexusd als systemd-Dienst (`127.0.0.1:7710`, Socket `/run/nexusd/nexusd.sock`).
- Eingang über **Cloudflare Tunnel**. Panel: `https://panel.pipercode.dev` → Vite-UI auf `127.0.0.1:18173`. Edge-Caddy in `p-edge` (10.77.0.2), Eingang `127.0.0.1:18080`. Server-Domain `pipercode.dev`, temporäre Adressen `<zufall>.pipercode.dev`.
- **Keine echten Kundendaten vor dem Umstieg auf `p-panel` (Entscheidung Betreiber 2026-11-29, Risikoliste R-22).** Die Test-VM bedient das Panel als Dev-Stack (Vite, Symfony `dev`); `sudo opennexus status` warnt, solange der Dev-Stack den öffentlichen Hostnamen bedient. Umstieg: [betrieb/umstieg-dev-auf-produktion.md](betrieb/umstieg-dev-auf-produktion.md). Dazu: Mail zuerst ohne Webmail, bis Host-Test T-30 bestanden ist ([qualitaet/host-tests-pruefpunkt-2.md](qualitaet/host-tests-pruefpunkt-2.md)).
- Plattformzellen: `p-edge` .2, `p-ssh` .5, `p-scan` .6, `p-panel` .7, `p-ai` .8 (lokale KI, Ollama, nur über `ai.runtime.set`, [ADR-0026](decisions/adr-0026-lokale-ki-plattformzelle-p-ai.md); ab Werk aus); Projektzellen ab 10.77.0.10.
- **Autostart (2026-11-28):** nach einem Neustart (die VM ist schon einmal wegen Speichermangel neu gestartet) kam das Panel nicht zurück, weil es als Dev-Stack lief. Neu: nexusd `Restart=always`, Zellen `boot.autostart` mit Priorität (Plattform vor Projekten, nexusd gleicht bei jedem Start nach, absichtlich gestoppte Zellen bleiben aus), Selbstprüfung `sudo opennexus status` (= `opennexus-status`; Betriebsbefehl [betrieb/opennexus-befehl.md](betrieb/opennexus-befehl.md)). Das Panel selbst kommt erst mit dem Produktions-Panel in `p-panel` von selbst: Umstieg [betrieb/umstieg-dev-auf-produktion.md](betrieb/umstieg-dev-auf-produktion.md) (**nicht ausgeführt**) oder als Zwischenlösung `scripts/dev-autostart/opennexus-dev.service` (nur Test-VM). Neues nexusd einspielen (siehe unten) und `host-setup.sh` erneut ausführen, damit die Dienst-Einheit `Restart=always` bekommt.
- Dev-Stack im Echtmodus starten:
  `NEXUS_REAL_NEXUSD=1 NEXUS_UI_PORT=18173 NEXUS_UI_ALLOWED_HOSTS=panel.pipercode.dev setsid scripts/dev.sh`
  Neustart: Prozessgruppe von `scripts/dev.sh` beenden (`kill -- -<pgid>`), **nicht** mit `pkill`-Mustern. Nach jeder Control-Plane-Änderung neu starten (sonst alter Worker).
- Neues nexusd einspielen (nur der Betreiber hat sudo): `make nexusd-install` baut und zeigt `sudo opennexus update nexusd --from … --sha256 …` (Prüfsumme, Neustart, Rückfall bei Fehler); ältere Hosts ohne `opennexus`: `sudo install -m 0755 components/nexusd/bin/nexusd /usr/local/libexec/opennexus/nexusd && sudo systemctl restart nexusd`
- Logs ohne sudo: `sg systemd-journal -c "journalctl -u nexusd …"`. In Zellen (`incus exec`) nur mit sudo – Diagnose-Befehle dem Betreiber geben.
- Zugangsdaten (Betreiber-Login, Cloudflare-Tokens) stehen **nicht** im Repo; beim Betreiber erfragen. Tokens nur im Panel oder in `.env.local` eingeben, nie in Chat/Tickets.

## 4. Auf dem echten Host grün (2026-11-25)

Terminal + Stream-Relay, Cron in Zellen, Snapshots/Wiederherstellen, Dateimanager (neu als Explorer), MariaDB, PostgreSQL, Passwort neu erzeugen, **phpMyAdmin mit automatischer Anmeldung**, **Adminer**, **SSH/SFTP über das Gateway `p-ssh` (Schlüssel und Passwort)**, Contao als Store-Vorlage, Standardseite für leere Websites, temporäre Domains, Server-Domain hinter dem Tunnel. Protokoll: `docs/qualitaet/host-e2e-2026-11-25.md`.

## 5. Offen – Reihenfolge laut `docs/versions/1.2.md`

| Nr. | Thema | Stand |
|---|---|---|
| Q20 Rest | SSH-Login von außen über den öffentlichen Port; Binär-Upload/Bildvorschau im Dateimanager über den Relay | braucht direkte Erreichbarkeit (Hetzner) bzw. einen Test |
| ADR-0027 | Break-glass System-Terminal (Root-Shell auf dem Host, `host.shell.open`, Schalter `--allow-host-shell`, zweite Signatur, Aufzeichnung) und Root in der Zelle für Betreiber | gebaut, **nur Fake-/PTY-getestet**; seit 2026-11-28 läuft die Shell in einer eigenen Einheit (`opennexus-hostshell@.service`, Socket-Aktivierung), nexusd bleibt voll gehärtet; auf der Test-VM erst nach Einschalten (siehe Handbuch „System-Terminal“) prüfbar; **Fable-Prüfpunkt vorgemerkt** |
| ADR-0024 | Datenbank-Fernzugriff (Port je Datenbank, IP-Liste, TLS) | gebaut, **nur Mock-getestet**; neues nexusd bauen/einspielen und auf dem Host prüfen. Achtung: MariaDB `require_secure_transport` gilt auch für 127.0.0.1 – phpMyAdmin/Apps ohne TLS brechen, solange Fernzugriff an ist |
| Q22 | Backups mit echtem restic (SFTP/S3) + Wiederherstellungstest, Monitoring/Alarme mit echten Daten, ClamAV-Scan, WAF (Coraza im gebauten Caddy), WordPress, Update-Center | wartet |
| Q23 | PowerDNS `p-dns` (Port 53), Mail-Zelle Ende-zu-Ende (öffentliche IP, PTR, Port 25 oder Relay), Ollama, Stripe Testmodus, Integrationen | wartet; Mail braucht Hetzner-IP oder Relay (z. B. Brevo 587) |
| Q24/Q25 | Produktionsinstallation auf Hetzner-VPS (`install-panel.sh`, Control Plane in `p-panel` mit PostgreSQL), Runbook `docs/betrieb/hetzner.md`, `scripts/hetzner/` | Skripte fertig, **nie auf echtem Host gelaufen**. Neu 2026-11-28: Ein-Befehl-Installer `scripts/install.sh` ([betrieb/installation.md](betrieb/installation.md)), `build-release.sh`, `release.yml`, Signatur [release-signieren.md](betrieb/release-signieren.md); offen: Signierschlüssel erzeugen und in `install.sh` eintragen, `GH_ORG`/`GH_REPO` setzen, erster echter Lauf |
| Q9 | OS-Image (mkosi/UKI) + A/B-Updates | nie gebaut, nie gebootet |
| UI | Anzeige `usage.pendingDeletion` („in Löschung, zählt nicht“) | erledigt (Abonnement-Seite und Kundenübersicht, de/en/fr/es, Vitest) |
| Store-Updates | Dienste aus lokalen Vorlagen aktualisieren (Plan, Schnappschuss, `update`-Skript der neuen Version, Gesundheitsprüfung, bei Fehlschlag alte Version + Wiederherstellung), geführte Neuinstallation bei geändertem Stack, `uninstall` beim Löschen ([ADR-0018](decisions/adr-0018-store-editor-install-scripts.md) Nachtrag „Updates“) | gebaut, **nur Fake-/Mock-getestet**; auf dem Test-Server prüfen (KIWI 1.0.0 → 1.0.1) |
| Löschrichtlinie | Einstellungen › Löschen & Bestätigung: Grund Pflicht (Standard an), Passwort oder nur Passkey; zweite Signatur von nexusd bleibt immer ([ADR-0017](decisions/adr-0017-pruefpunkt-1-entscheidungen.md) Nachtrag 4) | gebaut und getestet (Fake-Backend); **Betreiber-Skripte müssen `reason` mitsenden** |
| Store | Preis & Freischaltung (Stripe) gebaut und getestet gegen simuliertes Stripe; KIWI-Vorlage wartet auf das KIWI-Team (`docs/store/kiwi-entwickler-anleitung.md`) | – |
| Bewusst gestoppt | Geheimnisse/GitHub-Token je Store-Eintrag | **nicht bauen** (Entscheidung Betreiber) |

**Abnahme 1.2** (erst dann nach `docs/versions/done/` verschieben): bootfähiges Image mit A/B-Rollback, echte Incus-Zellen, externes Backup mit verifiziertem Restore, Monitoring in `/world`, DNS + Zertifikate + Mail Ende-zu-Ende, aktiver Security-Stack, Entwickler-Workflow mit CLI.

## 6. Sicherheit

**Prüfpunkt 2 (2026-11-29) ist gelaufen:** [Bericht](security/reviews/2026-11-29-pruefpunkt-2.md) (0 Kritisch, 3 Hoch, 9 Mittel, 11 Niedrig; die hohen und die billigen mittleren sind im Code behoben), [Risikoliste](security/risikoliste.md) mit den Entscheidungen für den Betreiber. Vor echten Kundendaten: neues nexusd einspielen, `composer install`, Abnahme auf der VM (T-01 … T-35), Entscheidungen 1–5 des Berichts, Umstieg auf die Produktionsinstallation. Der folgende Absatz ist der Stand **vor** Prüfpunkt 2 (die dort vorgemerkten Punkte sind im Bericht einzeln bewertet).

Vor echten Kundendaten: nächster unabhängiger Sicherheitsprüfpunkt. Vorgemerkt: ADR-0017 Nachtrag 2026-11-28 (Sammelfreigabe in nexusd, Passkey-Freigabe als erneute Anmeldung in `SecurityGate`), ADR-0021 (Administratoren sehen Kundeninhalte ohne Freigabe), ADR-0023 (SSH-Gateway-Schlüssel gruppenlesbar), ADR-0024 (Datenbank-Fernzugriff), **ADR-0027 (Break-glass System-Terminal: Schalter-vor-Signatur-Reihenfolge, Ein-Sitzung-Zustand, Aufzeichnung, `asRoot`, Socket der Host-Shell-Einheit `opennexus-hostshell.socket`, nexusd bleibt gehärtet)**, Webmail-Loopback-Postfix ohne Anmeldung, `isOperator()`-Prüfungen (aufgeräumt, Zuordnung im Anhang von ADR-0021; übrig sind bewusste Betreiber-Identitätsprüfungen). Testplan: [security/securitytesting.md](security/securitytesting.md). Feste Regeln: nie Klartext-FTP (auch nicht für Backups), Geheimnisse nur write-only, Host-Setup nur mit Wegwerfdaten, kein `--dev-redeploy` auf Hosts mit echten Daten, cloudflared-Schlüssel-Fingerabdruck prüfen (`CC94B39C77AE7342A68B89628A682D308D4E5E73`).

## 7. Arbeitsweise

- Verträge zuerst (`contracts/`), ContractTest zählt die Operationen (aktuell 685) – bei neuen Operationen anpassen.
- Verträge zuerst (`contracts/`), ContractTest zählt die Operationen (aktuell 688) – bei neuen Operationen anpassen.
- Jede Änderung mit Tests: PHPUnit gezielt (`--filter`), Go `make test` in `components/nexusd`, Vitest + `vue-tsc`. Nie zwei PHPUnit-Läufe gleichzeitig (gemeinsame SQLite).
- Echte Host-Fehler bekommen einen Regressionstest, der die Wirklichkeit nachbildet (Incus-Mock).
- UI: jedes Feld mit Hinweis, „Was ist das?“ und Beispiel; i18n de/en/fr/es; Lucide-Icons; Tabellen für große Datenmengen.
- Commits mit Attribution, Doku (`docs/versions/1.2.md`, CHANGELOG, Feature-Status) nach jedem Merge nachziehen.
