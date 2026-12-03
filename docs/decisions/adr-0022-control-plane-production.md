# ADR-0022: Control Plane in Produktion — eigene Plattformzelle `p-panel`, PostgreSQL in derselben Zelle, signiertes Release

| | |
|---|---|
| Status | angenommen; **nie auf einem echten Host gelaufen** (nur Mock-, Fake- und Trockenlauf-getestet), siehe 7 |
| Datum | 2026-11-25 |
| Konfidenz | `[Wahrscheinlich]` (Aufbau und Trennung stehen; Debian-13-Pakete, idmapped Mount und Datenfluss über Proxy-Geräte sind erst durch eine echte Installation bewiesen) |
| Baut auf | [ADR-0014](adr-0014-hosting-stack-dev-host.md) (Hosting-Software läuft in Zellen, nicht auf dem Host), [ADR-0017](adr-0017-pruefpunkt-1-entscheidungen.md) (Freigabeseite mit eigener Herkunft), [ADR-0021](adr-0021-operator-roles-content-access.md) (Betreiberrollen), [Festung](../vision/festung-build-store.md) (nur nexusd ist privilegiert; Control Plane in eigener Zelle) |
| Verträge | [nexusd-ops.md](../../contracts/nexusd-ops.md) (`platform.cell.ensure` Rolle `panel`, `route.set` für `p-panel`), [update-feed.md](../../contracts/update-feed.md) (Signaturschema des Release-Eintrags) |

## Kontext

Die Control Plane lief bisher nur über `scripts/dev.sh`: `php -S` mit acht Prozessen, der Vite-Entwicklungsserver, SQLite, eine Bash-Schleife als Zeitgeber. Für einen Hetzner-VPS ist das nicht tragfähig: kein Neustart nach Absturz, keine Härtung, kein Zertifikats- und Proxy-Weg, kein Update mit Rückfall, keine PostgreSQL, keine Wartungsseite.

Zugleich gelten die harten Regeln: **Distribution, kein Panel auf Debian** ([ADR-0001](adr-0001-distribution-not-panel.md)), **Hosting-Software läuft in Zellen** (ADR-0014), **nur nexusd ist privilegiert** (Festung), **PHP nie als root, keine Shell-Ausführung in PHP** ([AGENTS.md](../../AGENTS.md)). `scripts/host-setup.sh` installiert absichtlich weder PHP noch einen Webserver auf den Host. Das Handbuch nannte „Produktionsbetrieb: Mindestkonfiguration“ nur als Liste von Variablen.

## Entscheidung

### 1. Die Control Plane läuft in der Plattformzelle `p-panel`

Eine neue Plattformrolle `panel` (`platform.cell.ensure {role: "panel"}`, Zelle `p-panel`, Adresse `.7`, Standardgrenzen 2 CPU, 2048 MB, 20 GB). Sie ist wie `p-edge` und `p-mail` eine Plattformzelle: nicht in `cell.list`, nicht port-isoliert, nur über nexusd anlegbar. Dasselbe tut das fake-Backend (nur diese Rolle), damit der Weg ohne Host ausprobierbar bleibt.

**nexusd legt nur die Zelle an, nie die Anwendung:** Debian-Pakete (PHP 8.4 mit FPM, PostgreSQL 17, Caddy), den Benutzer `nexus-cp` (uid 2000), die Verzeichnisse und drei Geräte:

| Gerät | Art | Zweck |
|---|---|---|
| `nexusd` | Proxy, lauscht **in der Zelle** auf `/var/lib/opennexus-panel/nexusd.sock` (Besitzer `nexus-cp`, 0660; erst nach der Einrichtung angelegt, weil Incus das Gerät vor systemd startet und `/run/nexusd` dann fehlt), verbindet mit dem Unix-Socket von nexusd auf dem Host. `/run/nexusd/nexusd.sock` in der Zelle ist eine Verknüpfung dorthin (systemd-tmpfiles, bei jedem Start) | die Control Plane erreicht nexusd mit `NEXUSD_URL=unix:///run/nexusd/nexusd.sock`; nexusd braucht `--listen unix:…` (Pflicht, sonst klare Fehlermeldung) |
| `relay` | Proxy `127.0.0.1:7720` (Zelle) zu `127.0.0.1:7720` (Host) | Terminal und binäre Datei-Übertragung über `nexus-relay`, das nur auf Loopback des Hosts lauscht |
| `cpkeys` | Platte, `/etc/opennexus-cp` des Hosts, **nur lesend**, idmapped (`shift`) | Schlüssel der Control Plane (`nexusd-client.key`, `audit.key`, `update.pub`), auf dem Host Besitzer uid 2000 = `nexus-cp` in der Zelle, Modus 0400/0600 |

Nichts Privilegiertes kommt in die Zelle: keine Incus-Gruppe, kein Docker-Socket, kein Schreibzugriff auf den Schlüsselordner. Was die Zelle bekommt, ist genau das, was die Control Plane vorher auf dem Host auch hatte: ein signierender Schlüssel und einen Socket. **Ein Einbruch in `p-panel` gibt dem Angreifer diesen Schlüssel und damit alle nexusd-Operationen, die keine zweite Signatur brauchen**; die zerstörenden Operationen verlangen weiter die Freigabe eines Genehmigers auf **eigener Herkunft** (ADR-0017, Freigabeseite von nexusd). Neu gegenüber dem Betrieb auf dem Host: der Angreifer hat weder das Dateisystem noch die Prozesse des Hosts.

Die **Schlüsselerzeugung** läuft vor `host-setup.sh` (`install-panel.sh keygen`), weil der öffentliche Schlüssel `--trust-key` von nexusd wird. `install-panel.sh` prüft, dass nexusd genau diesem Schlüssel vertraut, und dass `--login-origin` von nexusd zum Panel-Hostnamen passt.

**Netz:** Standardmäßig dürfen Zellen nur Web (80/443) und DNS ins Internet; private Bereiche sind gesperrt. Die Control Plane braucht mehr (SMTP-Relay des Mailers, später weitere Nodes). Dafür gibt es **`nexusd --panel-egress host:port,…`** (`host-setup.sh --panel-egress`), das **nur** `p-panel` erlaubt; Port 25 bleibt für alle gesperrt.

**Zugang von außen:** nur die Edge (`p-edge`) darf mit `p-panel` sprechen. Der Caddy in der Zelle antwortet allen anderen Quellen mit 403 (Projektzellen erreichen Plattformzellen), glaubt `X-Forwarded-For` nur von der Edge, und Symfony vertraut Proxys nur über `NEXUS_TRUSTED_PROXIES` (neu in `framework.yaml`; ohne Wert wird kein Proxy geglaubt). Die Route `panel.<domain>` setzt `install-panel.sh` mit der **bestehenden** Operation `route.set` (Zelle `p-panel`, Dienst `panel`, Port 80); `ingress.tunnel.set` und Zertifikate bleiben in der Hand des Panels.

### 2. PostgreSQL in derselben Zelle (nicht in `p-db`)

**Entscheidung: gleiche Zelle**, ausschließlich über den Unix-Socket (`listen_addresses = ''`), Anmeldung per **Peer-Authentifizierung** als Betriebssystem-Benutzer `nexus-cp` (Rolle `"nexus-cp"`, Datenbank `nexus`). Es gibt kein Datenbankpasswort, das gestohlen, rotiert oder falsch abgelegt werden könnte (`DATABASE_URL` enthält keines).

Begründung:

- Die Datenbank der Control Plane gehört **nur** der Control Plane. Eine eigene Zelle `p-db` änderte die Vertrauensgrenze nicht: wer `p-panel` übernimmt, hat die Daten ohnehin (die Anwendung öffnet sie), und er hat den nexusd-Schlüssel. Ein TCP-Weg und ein Datenbankpasswort zwischen zwei Zellen wären zusätzliche Angriffsfläche ohne Gewinn.
- Eine zweite Plattformrolle bedeutet einen zweiten Weg für Bereitstellung, Update, Sicherung und Wiederherstellung. Konsistente Sicherungen (Zelle plus Datenbank) und der Ausfall („Panel unten, weil die Datenbank unten ist“) bleiben **eine** Einheit.
- Auf einem einzelnen VPS ist das die kleinste Lösung, die funktioniert. Die Grenze: keine Hochverfügbarkeit, kein getrennter Lebenszyklus von Daten und Anwendung.

Zurückgestellt: eine eigene `p-db`, sobald es mehrere Control-Plane-Instanzen oder einen Replikationswunsch gibt. Die Anwendung ändert sich dafür nicht (nur `DATABASE_URL`).

**Sicherung der Panel-Datenbank:**

1. täglich 03:30 (`opennexus-pgdump.timer`): `pg_dump --format=custom`, danach `pg_restore --list` als Lesbarkeitsprüfung, die letzten 14 Dumps in `/var/lib/opennexus-panel/dumps` der Zelle (Modus 0600);
2. `update-panel.sh` schreibt vor jeder Migration einen Dump und kopiert ihn auf den **Host** (`/var/backups/opennexus-panel`, 0700, die letzten 5);
3. die Sicherungsrichtlinie mit Umfang **System** (`cell: "platform"` in `backup.restic.backup`) soll `/var/lib/opennexus-panel/dumps` mitnehmen: das ist der Weg zu externen Zielen (restic: S3, SFTP) und **noch nicht gebaut**, weil `backup.restic.backup` auf Incus erst mit Q22 kommt. **Bis dahin liegen die Dumps auf demselben Datenträger wie die Datenbank**; wer vorher produktiv geht, kopiert `/var/backups/opennexus-panel` selbst weg.

„Backup zählt erst nach Restore-Test“: der Wiederherstellungsweg der Datenbank (`pg_restore`) ist in `update-panel.sh` als Rückfall eingebaut und im Handbuch beschrieben, **aber noch nicht auf einem echten Host geübt**.

### 3. Dienste in der Zelle: Caddy, PHP-FPM, Messenger-Worker, Timer

| Teil | Wahl |
|---|---|
| Statische UI | Caddy liefert `components/ui/dist` aus (Einzelseitenanwendung, `immutable`-Cache für `/assets/*`) |
| API | PHP-FPM, eigener Pool `opennexus` (Benutzer `nexus-cp`, Unix-Socket nur für Gruppe `caddy`), `public/index.php`, Pfade `/api/*` und `/ai/*` (KI-Gateway); `disable_functions` sperrt `exec`, `shell_exec`, `proc_open` u. a. (keine Prozesse aus PHP); `/ws/*` und `/stream/*` gehen an den Relay des Hosts |
| Betriebsart | `APP_ENV=prod`, `APP_DEBUG=0`; OPcache an (`validate_timestamps=0`: Code ändert sich nur mit einem neuen Release und einem FPM-Neustart), kein JIT |
| Worker | `opennexus-worker.service`: `messenger:consume async delivery --memory-limit=300M --time-limit=3600`, `Restart=always` (Jobs bleiben sonst „queued“) |
| Zeitgeber | systemd-Timer, die Befehle und Abstände von `scripts/dev.sh`; ein Test (`tests/Deploy/DeployFilesTest`) hält beide gleich |
| Logs | alles nach journald (`monolog` in `prod` schreibt JSON nach stderr, FPM mit `catch_workers_output`); `journalctl -u opennexus-worker -f` |
| Härtung der Units | eigener Benutzer, `NoNewPrivileges`, `ProtectSystem=strict` (schreibbar nur `/opt/opennexus-panel` und `/var/lib/opennexus-panel`), `ProtectHome`, `PrivateDevices`, leere Capability-Menge, Adressfamilien auf UNIX/IPv4/IPv6 |

Zeitgeber (alle `Type=oneshot`, jeder Befehl mit `-`, damit ein Fehler die anderen nicht aufhält; `OnUnitInactiveSec`, also nie überlappend):

| Timer | Abstand | Befehle |
|---|---|---|
| `opennexus-tick-fast` | 30 s | `nexus:reconcile`, `nexus:metrics:sample`, `nexus:monitors:run`, `nexus:alerts:evaluate`, `nexus:cron:tick`, `nexus:automations:tick`, `nexus:integrations:tick` |
| `opennexus-tick-slow` | 5 min | `nexus:updates:check`, `nexus:maintenance:run`, `nexus:vulnerabilities:check`, `nexus:geoip:update`, `nexus:billing:run` |
| `opennexus-backup` | 1 min | `nexus:backup:run` |
| `opennexus-digest` | 15 min | `nexus:notifications:digest` |
| `opennexus-pgdump` | täglich 03:30 | Dump der Panel-Datenbank |

**Bekannte Grenze:** `GET /metrics/live` (Server-Sent Events, höchstens `NEXUS_LIVE_MAX_SECONDS`, in Produktion 300) hält einen FPM-Worker für die ganze Dauer. Der Pool hat 24 Worker; viele gleichzeitige Betrachter des Live-Dashboards können die API verdrängen. FrankenPHP oder ein eigener Stream-Dienst würden das beheben; FrankenPHP kommt nicht aus Debian und stünde außerhalb der signierten Paketquelle, deshalb nicht gewählt.

### 4. Konfiguration und Geheimnisse

- **`/etc/opennexus-panel/panel.env`** in der Zelle (0640 `root:nexus-cp`): echte Umgebungsvariablen für FPM (`EnvironmentFile` + `clear_env = no`), Worker und Timer. `APP_SECRET` wird bei der Installation mit `openssl rand -base64 48` erzeugt, **nie ausgegeben, nie ersetzt** (ein späterer Wechsel macht gespeicherte Geheimnisse unlesbar). `AppSecretGuard` verhindert ohnehin den Start mit dem Dev-Wert.
- Statt `.env.local` im Release: eine echte Umgebungsvariable schlägt jede `.env`-Datei (Dotenv überschreibt sie nie), das Release ist unveränderlich, und ein Geheimnis liegt nirgends im Code-Baum. Der Befehl `nexus-console` (in der Zelle) lädt dieselbe Datei für Konsolenaufrufe als `nexus-cp`.
- Die Schlüssel (`nexusd-client.key`, `audit.key`) liegen **nicht** in der Zelle, sondern im nur lesbar eingehängten Host-Ordner. Der Betreiber sichert sie außerhalb des Servers.

### 5. Das Release: ein signierter Tarball

`scripts/build-panel-release.sh` (Muster von `components/edge-caddy/build.sh`): `check` (Pins gegen die Lock-Dateien, Pflichtdateien, `bash -n`), `build` (`composer install --no-dev --classmap-authoritative --no-scripts`, `npm ci` und `npm run build`, nur die gebauten Dateien, ein Test-Start im Produktionsmodus), `entry`, `sign` (Ed25519 über die rohen Bytes des Eintrags, Base64, wie [update-feed.md](../../contracts/update-feed.md)), `verify` (Signatur, SHA-256, Größe, nur Pfade unter dem Wurzelverzeichnis, keine Gerätedateien), `refresh-pins`. `components/control-plane/deploy/pins.json` hält die SHA-256 von `composer.lock` und `package-lock.json`; ein Test vergleicht sie. Der Tarball ist deterministisch (sortiert, Besitzer 0, Zeit des letzten Commits) und enthält keine Geheimnisse, keine Tests, keine Entwicklungsdateien.

Inhalt: `components/control-plane` (ohne Tests und `vendor/bin/phpunit`), `components/ui/dist`, `components/default-pages/dist`, `contracts/openapi.yaml` (die Sicherheits-Flags der Operationen), `deploy/` (Caddyfile, FPM-Pool, php.ini, systemd-Units, `activate.sh`, `nexus-console`, `pg-dump.sh`), `RELEASE.json`. **Die Konfiguration der Laufzeit reist mit dem Release**, damit ein Update Code und Einheiten gemeinsam und konsistent tauscht.

**Der Cache wird auf dem Ziel gewärmt** (`cache:warmup` als `nexus-cp`), nicht im Tarball: der kompilierte Container enthält absolute Pfade des Releases.

### 6. Installation und Update

`scripts/install-panel.sh` (nach `host-setup.sh`, als root, idempotent, `--dry-run`): Release prüfen → `p-edge` und `p-panel` anlegen (`platform.cell.ensure`, mit Wiederholung, weil nexusd Aufrufe nach 140 s abbricht und die Paketinstallation länger dauern kann) → Release in die Zelle → `panel.env` (nie überschreiben) → `activate.sh` → Rolle und Datenbank → `current` schalten, `cache:warmup`, Migrationen, Dienste und Timer starten → erster Betreiber (`nexus:user:create --operator --password-stdin`, Passwort zufällig, einmal angezeigt, nie in einer Befehlszeile) → Route `panel.<domain>` → Gesundheitsprüfung → Hinweise (Tunnel oder direkt, Freigabeseite, Passkeys, Sicherung).

`scripts/update-panel.sh`: neues Release neben das alte → **Wartungsseite** (Caddy antwortet 503 mit `Retry-After`, solange `/var/lib/opennexus-panel/maintenance` existiert) → Worker und Timer anhalten → Dump → Migration mit dem neuen Code (`--all-or-nothing`: PostgreSQL rollt die Transaktion zurück) → `current` umschalten, `activate.sh`, PHP-FPM neu starten → **Gesundheitsprüfung** (Port `127.0.0.1:8081` ohne Wartungsseite: `/api/v1/health`, `SELECT 1`, Worker aktiv) → Wartungsseite aus. **Rückfall:** schlägt etwas nach dem Umschalten fehl, kommt das alte Release zurück; antwortet es mit dem neuen Schema nicht, wird der Dump von vor dem Update eingespielt (während der Wartung konnte niemand schreiben). Schlägt die Migration fehl, wurde nichts umgeschaltet.

**Regel für Migrationen (neu):** eine Migration darf den Code des **vorherigen** Release nicht brechen (erst ergänzen, dann im übernächsten Release entfernen). Nur dann ist „altes Release auf neuem Schema“ ein sicherer erster Rückfallschritt.

### 7. Produktionsmodus

Geprüft und angepasst: die drei Dev-Stand-in-Routen (`/dbadmin`, `/webmail`, `/__default-pages`, 404 außerhalb von dev/test) existieren in `prod` nicht mehr (nur `when@dev`/`when@test`); `monolog` (JSON nach stderr), `doctrine` (Query- und Ergebnis-Cache), `messenger` (Doctrine-Transport, `auto_setup=0`, Tabelle aus der ersten Migration), `framework` (neu: `trusted_proxies`) sind für `prod` gültig. `tests/Deploy/ProdKernelTest` startet den Kernel mit `APP_ENV=prod`, gültigem Geheimnis und einer PostgreSQL-DSN (nur geparst, keine Verbindung), prüft Routen, `/api/v1/health` im Produktionsmodus, Proxy-Vertrauen und die Wärmung des Caches.

## Verworfen

- **Control Plane auf dem Host:** bricht ADR-0001 und ADR-0014 und die Festung (privilegierter Host, PHP neben nexusd).
- **Eigene `p-db`:** siehe 2 (zurückgestellt, nicht ausgeschlossen).
- **FrankenPHP/Octane:** nicht aus Debian, daher außerhalb der Paketsicherheit; löst das SSE-Problem, aber auf Kosten der Lieferkette.
- **Docker/Compose für die Control Plane:** eine geteilte Engine ist ausgeschlossen („Zelle pro Projekt, keine geteilte Docker-Engine“).
- **`.env.local` im Release:** ein Geheimnis im Code-Baum, ein Release, das nicht unveränderlich ist.
- **SSH oder `incus exec` als Dauerweg:** `install-panel.sh` und `update-panel.sh` benutzen `incus exec/file push` als **einmalige Verwaltung des Hosts durch root** (wie `host-setup.sh`), nicht als Orchestrierung durch die Control Plane. Die Control Plane selbst ruft nur typisierte nexusd-Operationen.

## Konsequenzen

- Neue Plattformrolle `panel`: `contracts/nexusd-ops.md`, `PlatformImages::ROLES`, Inventar (`inventory.collect` scope `platform_cell`).
- `route.set` kennt genau eine Plattform-Ausnahme: Zelle `p-panel`, Dienst `panel`.
- `host-setup.sh --panel-egress`; neue Skripte `install-panel.sh`, `update-panel.sh`, `build-panel-release.sh`, `lib/nexusd-call.sh` (signierte nexusd-Aufrufe aus der Shell, gleiche Signatur wie die Control Plane).
- `nexus:user:create --password-stdin`.
- **Was nur eine echte Installation beweist:** Paketnamen und -versionen von Debian 13 (PHP 8.4, PostgreSQL 17, Caddy 2.6.2 in Debian 13: kein `resolve_root_symlink` und kein `trusted_proxies`, daher entfernt, am echten VPS festgestellt; `flush_interval` im `php_fastcgi`-Block); der idmapped Mount des Schlüsselordners (`shift=true`, Besitzer uid 2000) und ob `nexus-cp` in der Zelle die Dateien liest; die Proxy-Geräte mit Unix-Socket (`bind=instance`) in beide Richtungen; dass die Edge-Route zu `10.77.0.7:80` bei Tunnel und bei direkter Anbindung funktioniert; das Zusammenspiel von `REMOTE_ADDR` in FPM (Edge-Adresse) und Symfony-`trusted_proxies`; SSE hinter Caddy und Edge ohne Pufferung; Dauer der ersten Paketinstallation gegen das 140-s-Limit von nexusd; Migrationen auf echter PostgreSQL (nur auf SQLite ausgeführt, die Migrationen sind Schema-API); der Rückfall mit Dump; Speicherbedarf von PHP-FPM, Worker und PostgreSQL in 2 GB.
- Weiter offen: Sicherung des Umfangs „System“ nach extern (Q22), Restore-Test der Panel-Datenbank, Aufteilung von Live-Metriken aus FPM, unabhängige Sicherheitsprüfung des Schlüsselwegs (Schlüsselordner, Proxy-Geräte, `route.set` für `p-panel`).
