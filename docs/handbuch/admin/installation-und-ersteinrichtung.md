# Installation und Ersteinrichtung

Wie Sie OpenNexus OS lokal ausprobieren, auf einem Server (Hetzner-VPS) produktiv installieren und wie die Installation als fertiges Image später aussehen soll.

> Stand: verfügbar (Entwicklungsstand) für den Entwicklungsstack. Stand: verfügbar, auf einem echten Host noch ungetestet, für die Installation mit `install.sh` (und von Hand mit `host-setup.sh` und `install-panel.sh`). Stand: geplant (Stufe 0) für das installierbare Basis-Image mit Rescue-Installer.

## Worum geht es?

OpenNexus OS wird als eigenes Betriebssystem-Image ausgeliefert, nicht als Programm, das Sie auf einem fremden System installieren ([ADR-0001](../../decisions/adr-0001-distribution-not-panel.md)). Das fertige Image ist noch nicht verfügbar. Diese Seite zeigt deshalb zuerst den Normalfall (ein Befehl auf einem Debian-13-Server), dann den Weg von Hand, den Entwicklungsstack zum Ausprobieren und das Zielbild.

## Normalfall: Installation mit einem Befehl

Auf einem frischen Debian-13-Server (VPS oder eigene Hardware, mindestens 4 GB RAM empfohlen) richtet **ein Befehl** alles ein: Incus, Firewall, nexusd, den signierten Edge-Caddy, die Plattformzellen und das Panel in `p-panel`. Der Eingang ist ab Werk **direkt** über die öffentliche IP (kein Cloudflare nötig).

```sh
curl -fsSLO https://github.com/PROXCLOUT/Open-Nexus/releases/latest/download/install.sh
curl -fsSLO https://github.com/PROXCLOUT/Open-Nexus/releases/latest/download/install.sh.sha256
sha256sum -c install.sh.sha256 && sudo bash install.sh --domain <domain> --email <ihre-adresse>
```

Danach: DNS-Eintrag `panel.<domain>` auf die IP des Servers, in der Firewall des Anbieters TCP 80, 443 und 4200 öffnen, das Panel unter `https://panel.<domain>:4200` öffnen und mit dem einmal angezeigten Passwort anmelden. Bei der ersten Anmeldung richten Sie einen **Passkey** ein (Pflicht für Betreiber). Optionen, Trockenlauf (`--dry-run`), Sicherheit ab Werk und Sonderfälle (Cloudflare Tunnel, Zabbly-Incus, verschlüsselte Platte) stehen in [Installation mit einem Befehl](../../betrieb/installation.md).

> Stand: gebaut und per Trockenlauf getestet, **ein echter Lauf auf einem frischen Server steht aus**. Den ersten Lauf auf einem Wegwerf-Server einplanen.

## Von Hand, Schritt für Schritt (Fachleute)

Den folgenden Weg geht `install.sh` selbst. Von Hand brauchen Sie ihn nur, wenn Sie einzelne Schritte getrennt ausführen oder nachvollziehen wollen.

Die Control Plane läuft **nicht** auf dem Host, sondern unprivilegiert in einer eigenen Plattformzelle `p-panel` ([ADR-0022](../../decisions/adr-0022-control-plane-production.md)). Auf dem Host läuft nur nexusd. Die Zelle enthält Caddy (liefert die Oberfläche aus), PHP-FPM, den Aufgaben-Worker, alle Zeitgeber und PostgreSQL. Die Datenbank ist nur über einen Unix-Socket erreichbar und braucht kein Passwort.

> Stand: verfügbar, **auf einem echten Server noch nie gelaufen** (nur gegen Simulation und Trockenlauf geprüft). Planen Sie den ersten Lauf auf einem Wegwerf-Server ein.

### Voraussetzungen

- Ein Server mit Debian 13, mindestens 4 GB RAM, 40 GB Platte, root-Zugang, eine Domain, deren DNS Sie steuern.
- Ein **signiertes Release** der Control Plane (`scripts/build-panel-release.sh build`, dann `sign`; gebaut wird auf einem Build-Rechner, nicht auf dem Server) und der **öffentliche** Store-Schlüssel, mit dem es signiert wurde.
- Das Repository auf dem Server (für die Skripte) und das gebaute nexusd (`make -C components/nexusd build`).
- Zwei Hostnamen: `panel.<domain>` für die Oberfläche und **ein anderer** (z. B. `freigabe.<domain>`) für die Freigabeseite (zweite Signatur, ADR-0017).

### Schritte

1. **Schlüssel der Control Plane erzeugen** (vor dem Host-Setup, weil nexusd dem öffentlichen Schlüssel vertrauen muss):

   ```sh
   sudo bash scripts/install-panel.sh keygen
   ```

   Das legt `/etc/opennexus-cp` an (`nexusd-client.key`, `nexusd-client.pub`, `audit.key`). Sichern Sie die beiden privaten Schlüssel **außerhalb** des Servers.
2. **Host einrichten** (Incus, Firewall, nexusd, Relay), siehe [Entwicklungs-Host](../../betrieb/entwicklungs-host.md):

   ```sh
   sudo bash scripts/host-setup.sh --trust-key /etc/opennexus-cp/nexusd-client.pub \
     --login-origin https://panel.<domain> --no-nexusd-tcp \
     --approval-listen 0.0.0.0:18730 --approval-origin https://freigabe.<domain> \
     --panel-egress smtp.<anbieter>:587
   ```

   `--panel-egress` brauchen Sie nur, wenn die Control Plane E-Mails über einen SMTP-Dienst senden soll. Port 25 bleibt immer gesperrt.
3. **Control Plane installieren.** Erst ansehen, dann ausführen:

   ```sh
   sudo bash scripts/install-panel.sh --dry-run --release opennexus-panel-1.0.0.tar.gz --pubkey store-pubkey.pem \
     --domain <domain> --operator-email <ihre-adresse> \
     --mail-dsn 'smtp://user:pass@smtp.<anbieter>:587' --mail-from panel@<domain>
   sudo bash scripts/install-panel.sh <dieselben Optionen ohne --dry-run>
   ```

   Das Skript prüft zuerst Signatur und Hash des Release, legt `p-panel` an, erzeugt `APP_SECRET` und die Datenbank, führt die Migrationen aus, startet alle Dienste, legt den ersten Betreiber an und routet `panel.<domain>`. **Das Passwort des Betreibers erscheint genau einmal am Ende.** Ein zweiter Lauf ändert nichts, was schon stimmt; ein vorhandenes `panel.env` (mit `APP_SECRET`) wird nie überschrieben.
4. **Erreichbarkeit herstellen:** im Direktbetrieb (Standard) per DNS-Eintrag auf die öffentliche IP und mit offenen Ports 80, 443 und dem Panel-Port; nur im Tunnel-Modus `panel.<domain>` als Public Hostname auf den Tunnel-Port legen. Das Skript nennt am Ende die passende Anleitung.
5. **Anmelden, Passwort ändern, Passkey registrieren** (für Betreiber Pflicht: ohne Passkey ist nach der Anmeldung nur die Einrichtung möglich). Danach den Genehmiger-Passkey auf der Freigabeseite registrieren (siehe Entwicklungs-Host, „Zweite Signatur“).
6. **Sicherung einrichten:** ein Sicherungsziel und eine Richtlinie mit Umfang „System“. Die Datenbank der Control Plane wird täglich nach `/var/lib/opennexus-panel/dumps` in der Zelle gesichert und vor jedem Update zusätzlich auf den Host (`/var/backups/opennexus-panel`). Solange kein externes Ziel läuft, liegen alle Kopien auf demselben Server: kopieren Sie diesen Ordner selbst weg. **Eine Sicherung zählt erst nach einem Restore-Test.**

### Updates

```sh
sudo bash scripts/update-panel.sh --release opennexus-panel-1.1.0.tar.gz --pubkey store-pubkey.pem
```

Ablauf: Release prüfen, Wartungsseite an (Besucher sehen „Wartungsarbeiten“, Status `503`), Worker anhalten, Dump, Migration, umschalten, Gesundheitsprüfung, Wartungsseite aus. **Schlägt etwas fehl, geht es zurück:** zuerst auf das alte Release; passt das nicht zum neuen Datenbankschema, wird der Dump von vor dem Update eingespielt. Die letzten Releases bleiben liegen.

### Im Alltag

| Was | Befehl (auf dem Host) |
|---|---|
| Befehl der Control Plane ausführen | `incus exec p-panel -- nexus-console <befehl>` |
| Weiteren Betreiber anlegen | `incus exec p-panel -- nexus-console nexus:user:create <email> <name> --operator` |
| Logs ansehen | `incus exec p-panel -- journalctl -u opennexus-worker -u php8.4-fpm -u caddy -f` |
| Zeitgeber prüfen | `incus exec p-panel -- systemctl list-timers 'opennexus-*'` |
| Gesundheit | `incus exec p-panel -- curl -s http://127.0.0.1:8081/api/v1/health` |

## Zum Ausprobieren: Entwicklungsstack

Der Entwicklungsstack ist kein Produktivbetrieb. Er nutzt SQLite und ein Fake-Backend für Zellen. Er eignet sich zum Ausprobieren, Testen und Entwickeln.

### Voraussetzungen

| Werkzeug | Version |
|---|---|
| Go | 1.27 oder neuer |
| PHP | 8.4 |
| Composer | 2.x |
| Node.js | 20 LTS |
| make | beliebig |

Die Installation der Werkzeuge ohne Root-Rechte beschreibt [Entwicklungsumgebung](../betrieb/entwicklungsumgebung.md).

### Schritte

1. Repository klonen.
2. Einmalige Einrichtung ausführen: Abhängigkeiten der Control Plane und der UI installieren.
3. Den Stack starten:

   ```sh
   scripts/dev.sh
   ```

   Beim ersten Start werden Datenbank-Migrationen ausgeführt und Demodaten angelegt.
4. Die Oberfläche unter `http://localhost:5173` öffnen und sich mit einem Demo-Zugang anmelden. Die Demo-Zugänge stehen in [Entwicklungsumgebung](../betrieb/entwicklungsumgebung.md).
5. Eigenen Betreiber anlegen, bevor Sie Demo-Zugänge abschalten:

   ```sh
   bin/console nexus:user:create <email> <name> --operator
   ```

   Der Befehl läuft im Verzeichnis `components/control-plane`.

### Was der Entwicklungsstack nicht kann

- Keine echten Zellen. nexusd läuft mit dem Fake-Backend, Websites werden nicht wirklich isoliert.
- Keine Produktionsdatenbank. Getestet wird auf SQLite; für Produktion gibt es die Installation mit PostgreSQL (oben).
- Kein automatischer Start als Dienst. Für Produktion nicht verwenden: `scripts/dev.sh` ist kein Produktionsbetrieb.

## Auf einem gemieteten Server (Hetzner Cloud)

Wer OpenNexus OS auf einem Hetzner-VPS betreiben will, findet Servergröße, Firewall, cloud-init, Host-Setup, Mail (Port 25, PTR) und Sicherung auf eine Storage Box im Runbook [Hetzner Cloud](../../betrieb/hetzner.md). Stand: Debian 13 mit `scripts/host-setup.sh`, noch nicht das Image.

## Zielbild: Installation vom Image

Die Installation soll so aussehen. Die Schritte sind geplant und noch nicht umgesetzt.

```text
Image laden (ISO, USB oder Cloud-Image)
    │
    ▼
Rescue-Installer startet, prüft Hardware und Netz
    │
    ▼
Festplatte wird eingerichtet (nur-lesendes Basissystem, A/B-Partition für Updates)
    │
    ▼
Ersteinrichtung: Name des Servers, Betreiber-Konto, Zeitzone, Panel-Adresse
    │
    ▼
Basisprüfung des Servers (Grundprüfung, siehe Server verbinden)
    │
    ▼
Server ist betriebsbereit, Panel erreichbar
```

Ein Server darf erst Kundenarbeit annehmen, wenn die Basisprüfung besteht. Siehe [Sicherheitsmodell](../betrieb/sicherheitsmodell.md).

## Produktionsbetrieb: Mindestkonfiguration

`scripts/install-panel.sh` schreibt diese Konfiguration für Sie nach `/etc/opennexus-panel/panel.env` in der Zelle `p-panel` (Modus 0640, nur für den Benutzer der Control Plane lesbar). Von Hand brauchen Sie sie nur, wenn Sie die Control Plane anders betreiben. Diese Variablen sind in Produktion wichtig:

| Variable | Bedeutung |
|---|---|
| `APP_ENV=prod` | Schaltet den Produktionsmodus ein. |
| `APP_SECRET` | Eigenes, zufälliges Geheimnis (mindestens 32 Zeichen, z. B. `openssl rand -base64 48`). Es schützt auch die gespeicherten Geheimnisse und die Bestätigungs-Token. Mit dem Dev-Wert aus `.env` oder einem zu kurzen Wert startet die Control Plane in `prod` nicht. Nicht in `.env` im Repo, sondern als Umgebungsvariable oder in einer Datei `0600` außerhalb des Repos. |
| `DATABASE_URL` | PostgreSQL-Verbindung. Die Installation nutzt den Unix-Socket ohne Passwort: `postgresql://nexus-cp@localhost/nexus?host=/var/run/postgresql&serverVersion=17&charset=utf8`. |
| `NEXUSD_URL`, `NEXUSD_KEY` | Der Socket von nexusd (in der Zelle `unix:///run/nexusd/nexusd.sock`) und der private Schlüssel, mit dem die Control Plane signiert. |
| `NEXUS_AUDIT_KEY` | Schlüssel für die Prüfpunkte der Audit-Kette. In Produktion Pflicht. |
| `NEXUS_UPDATE_FEED`, `NEXUS_UPDATE_PUBKEY` | Adresse (https) und öffentlicher Schlüssel des Update-Feeds. In Produktion Pflicht, sonst läuft der Update-Check nicht. |
| `NEXUS_BASE_DOMAIN` | Basis-Domain für Plattform-Adressen. |
| `DEFAULT_URI`, `NEXUS_ORIGIN`, `NEXUS_RP_ID` | Öffentliche Adresse des Panels (Links in E-Mails, Passkeys). |
| `NEXUSD_APPROVAL_URL` | Adresse der Freigabeseite (eigene Herkunft). |
| `NEXUS_TRUSTED_PROXIES` | Adressen, deren `X-Forwarded-For` geglaubt wird (die Edge). Ohne Wert gilt der Header nicht. |
| `MAILER_DSN`, `MAILER_FROM` | E-Mail-Versand (SMTP). Das Ziel muss bei `host-setup.sh --panel-egress` erlaubt sein. |

Die vollständige Liste steht im [Komponenten-README der Control Plane](../../../components/control-plane/README.md).

Dazu laufen in der Zelle als systemd-Dienste (alle unter dem unprivilegierten Benutzer `nexus-cp`, Logs im Journal):

- der Worker für Aufgaben und Zustellung: `messenger:consume async delivery`, bei Absturz automatisch neu gestartet
- alle 30 Sekunden: Abgleich (`nexus:reconcile`), Metriken, Monitore, Alarme, Cron, Automatisierungen, Integrationen
- alle 5 Minuten: `nexus:updates:check`, `nexus:maintenance:run`, `nexus:vulnerabilities:check` (Schwachstellen-Abgleich, Digests, automatische Updates), GeoIP und `nexus:billing:run` (Abgleich und Mahnlauf der Abrechnung, tut nichts ohne aktivierten Connector)
- jede Minute `nexus:backup:run` (Sicherungsrichtlinien), alle 15 Minuten die Benachrichtigungs-Zusammenfassungen
- täglich ein Dump der Datenbank der Control Plane

Die Control Plane startet selbst keine Prozesse und läuft nie als root.

## Gut zu wissen

- Ohne laufenden Worker bleiben neu angelegte Abonnements im Status „provisioning“. Das ist kein Fehler des Panels, sondern fehlt die Hintergrundarbeit.
- Demo-Zugänge gehören nicht in eine produktive Umgebung.

## Wenn etwas nicht klappt

| Symptom | Ursache | Nächster Schritt |
|---|---|---|
| Abonnements bleiben auf „provisioning“. | Der Worker läuft nicht. | Starten Sie den Worker und prüfen Sie die Logs (Produktion: `incus exec p-panel -- journalctl -u opennexus-worker`). |
| `/api/v1/health` antwortet nicht. | Die API läuft nicht oder der Port ist falsch. | Entwicklung: Port `8080`. Produktion: in der Zelle `systemctl status php8.4-fpm caddy`. |
| Die Anmeldung schlägt fehl. | Konto fehlt oder falsches Passwort. | Legen Sie den Betreiber mit `nexus:user:create` neu an (Produktion: `incus exec p-panel -- nexus-console nexus:user:create …`). |
| Das Panel zeigt „Wartungsarbeiten“. | `update-panel.sh` läuft oder wurde abgebrochen. | Auf das Ende warten. Nach einem Abbruch das Journal lesen und `incus exec p-panel -- rm /var/lib/opennexus-panel/maintenance` ausführen, falls das Skript es nicht getan hat. |
| `install-panel.sh` meldet, nexusd vertraue dem Schlüssel nicht. | `host-setup.sh` lief mit einem anderen `--trust-key`. | `host-setup.sh --trust-key /etc/opennexus-cp/nexusd-client.pub --replace-trust-key` erneut ausführen. |
