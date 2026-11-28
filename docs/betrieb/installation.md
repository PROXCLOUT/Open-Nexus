# Installation mit einem Befehl (Debian 13)

`scripts/install.sh` richtet einen frischen Debian-13-Server (VPS oder eigene Hardware) komplett ein: Incus, Firewall, `nexusd`, `cloudflared`, die Plattformzellen und das **Panel in der Zelle `p-panel`** (Produktion nach [ADR-0022](../decisions/adr-0022-control-plane-production.md), **nicht** der Dev-Stack). Danach startet alles bei jedem Neustart **von selbst**.

> **Stand:** Der Installer, das Release-Bauen und die Signatur sind gebaut und per Trockenlauf/Prüfsummen-Selbsttest getestet. **Ein echter Lauf auf einem frischen Server steht aus** (wie `host-setup.sh`/`install-panel.sh`, siehe [Status](../status.md)). Erst auf einem Wegwerf-Server ausprobieren, keine Kundendaten vor den Abnahmetests.

## Der Befehl

`<url>` ist die Release-Adresse (GitHub: `https://github.com/<org>/<repo>/releases/latest/download`, oder dein Webserver, siehe [Veröffentlichen](#veröffentlichen)).

**Empfohlen: herunterladen, prüfen, ausführen**

```bash
curl -fsSLO <url>/install.sh && curl -fsSLO <url>/install.sh.sha256 && sha256sum -c install.sh.sha256 && sudo bash install.sh --domain example.com --email admin@example.com
```

Vorher ansehen lohnt sich (`less install.sh`) und der **Trockenlauf** zeigt den ganzen Plan, ohne etwas zu ändern oder zu laden:

```bash
sudo bash install.sh --domain example.com --email admin@example.com --dry-run
```

**Kurzform (nur Komfort):** führt ungeprüftes Netz-Skript als root aus. Der Installer prüft danach alle Dateien selbst (Signatur und SHA-256), aber das Skript **selbst** wurde dabei nicht geprüft. Für alles außer Wegwerf-Servern die Variante oben nehmen.

```bash
curl -fsSL <url>/install.sh | sudo bash -s -- --domain example.com --email admin@example.com
```

**Sicherheitsmodell:** Die Vertrauensbasis ist der **öffentliche Release-Schlüssel, der in `install.sh` eingebettet ist** (`RELEASE_PUBKEY`). Die Datei `install.sh.sha256` neben dem Skript schützt nur vor einem beschädigten Download, nicht vor einem manipulierten Server (Skript und Prüfsumme kommen vom selben Ort). Wer es genau nehmen will, lädt `install.sh` aus dem **getaggten Quelltext des Repositories** (GitHub-Tag) und vergleicht den Schlüssel mit dem Fingerabdruck, den das Projekt auf einem zweiten Weg veröffentlicht ([release-signieren.md](release-signieren.md)).

## Optionen

| Option | Bedeutung |
|---|---|
| `--domain <domain>` | **Pflicht.** Basis-Domain. Das Panel läuft unter `panel.<domain>`. |
| `--email <adresse>` | **Pflicht bei der Erstinstallation.** Erster Betreiber; das Einmalpasswort wird am Ende angezeigt. |
| `--ingress tunnel\|direct` | `tunnel` (Standard): Cloudflare Tunnel, kein Port 80/443 offen. `direct`: öffentliche IP, der Installer öffnet 80/443 im Host. |
| `--tunnel-token-file <datei>` | Datei mit dem Cloudflare-Tunnel-Token. **Nie als Argument** (Prozessliste, Shell-Verlauf); `--tunnel-token`/`--token` weist der Installer ab. Ohne Datei bleibt `cloudflared` inaktiv, bis das Token im Panel eingetragen ist. |
| `--approval-listen <h:p>` `--approval-origin <https-url>` | Freigabeseite von nexusd (zweite Signatur, [ADR-0017](../decisions/adr-0017-pruefpunkt-1-entscheidungen.md)); beide zusammen. Siehe [hetzner.md](hetzner.md), Abschnitt 5 und 7. |
| `--version <X.Y.Z>` | Bestimmte Version statt „latest“. |
| `--yes`, `-y` | Keine Rückfragen (nötig bei `curl … \| bash`). |
| `--dry-run` | Nur den Plan zeigen. Braucht kein root, lädt nichts, ändert nichts. |
| `--download-only` | Laden, prüfen, ablegen, dann stoppen. |
| `--uninstall [--purge-data]` | Rückbau über `host-uninstall.sh`. Ohne `--purge-data` bleiben Zellen und Daten; mit löscht es **alles** (Rückfrage bzw. `--yes`). |
| `--lang de\|en` | Sprache; Standard aus `$LANG` (Deutsch, sonst Englisch). |
| `OPENNEXUS_RELEASE_URL` | Umgebungsvariable: andere Release-Adresse (`https://…`). |

**Tunnel-Token sicher übergeben:**

```bash
install -m 600 /dev/null /root/tunnel.token && nano /root/tunnel.token    # Token einfügen, speichern
sudo bash install.sh --domain example.com --email admin@example.com --tunnel-token-file /root/tunnel.token --yes
shred -u /root/tunnel.token                                              # danach löschen
```

Der Installer ruft damit `ingress.tunnel.set` (Ursprung `http://127.0.0.1:18080`) bei nexusd auf; im Cloudflare-Dashboard legst du unter *Public Hostnames* `panel.<domain>` auf `http://127.0.0.1:18080`.

## Was der Installer tut

1. **Prüft** root, Debian 13, Architektur (amd64/arm64), RAM (mindestens 3 GB, empfohlen 4 GB), freien Platz (20 GB), Virtualisierung (kein Container-in-Container), systemd.
2. **Installiert** Abhängigkeiten (`curl`, `openssh-client`, `jq`, `openssl`, …).
3. **Lädt** `SHA256SUMS` und `SHA256SUMS.sig`, **prüft die Signatur** (`ssh-keygen -Y verify`, Namespace `opennexus-release`, eingebetteter Schlüssel) und erst dann **jede Datei gegen die Summen**. Fehlschlag = Abbruch, nichts wird verändert.
4. **Legt** das Host-Bundle (Skripte, `nexusd`, `nexus-relay`, `nexus`) nach `/opt/opennexus-os/releases/<version>` und schaltet `/opt/opennexus-os/current` um (die letzten 3 Versionen bleiben).
5. **Host** (`host-setup.sh`): Incus, nftables, `cloudflared`, `nexusd` samt Autostart; vorher `install-panel.sh keygen`.
6. **Panel** (`install-panel.sh`): `p-panel` mit PostgreSQL, PHP-FPM, Caddy, Worker und Timern; bei einem **zweiten Lauf** mit schon installiertem Panel stattdessen `update-panel.sh` (mit Rückfall).
7. **Wartet** auf `http://127.0.0.1:8081/api/v1/health` in `p-panel`, zeigt `opennexus-status`, die Panel-Adresse und die Erstanmeldung.

Idempotent: ein zweiter Lauf ändert nichts, was schon stimmt, und aktualisiert, was neuer ist. Ein vorhandenes `panel.env` (und damit `APP_SECRET`) wird nie überschrieben.

## Autostart: was nach einem Neustart von selbst kommt

| Ebene | Wie |
|---|---|
| Host | `incus.socket`, `incus.service`, `incus-startup.service`, `opennexus-host-firewall`, `opennexus-cell-firewall` (vor Incus), `cloudflared`, `nexus-relay` sind **enabled**. |
| `nexusd` | `nexusd.service` enabled, `After/Wants=incus.service`, **`Restart=always`**, `StartLimitIntervalSec=0` (gibt nie auf). |
| Zellen | Alle Plattformzellen (`p-edge`, `p-panel`, `p-dns`, `p-ssh`, `p-mail`, `p-scan`, `p-ai`) und Projektzellen bekommen beim Anlegen `boot.autostart=true` mit **Priorität** (Edge 100, Panel 90, DNS 80, SSH 70, Mail 60, Scan 50, KI 40, Projekte 10) und **Verzögerung**; Plattform startet vor Projekten. nexusd gleicht das bei **jedem Start** nach (auch für ältere Zellen) und startet danach einmal (nach 2 Minuten) Zellen, die laufen sollten, aber gestoppt sind. |
| Absichtlich gestoppt | `cell.stop`, `cell.delete`, Quarantäne setzen `boot.autostart=false`. Das ist die **gemerkte Absicht**; nexusd schaltet eine gestoppte Zelle nie von selbst auf „an“. Erst `cell.start` tut das. |
| In `p-panel` | `postgresql`, `php8.4-fpm` und `caddy` (mit `Restart=on-failure`), `opennexus-worker` (`Restart=always`), die Timer `tick-fast`, `tick-slow`, `backup`, `digest`, `pgdump` sind enabled. |

**Selbstprüfung** (jede Komponente grün/rot, Rückgabewert 1 bei Rot):

```bash
sudo opennexus-status        # von host-setup.sh nach /usr/local/sbin installiert
sudo bash /opt/opennexus-os/current/scripts/opennexus-status.sh --no-color
```

**Bestehender Host** (vor dieser Änderung eingerichtet): neues `nexusd` einspielen und `host-setup.sh` erneut ausführen (idempotent; schreibt die Einheit mit `Restart=always` neu und aktiviert die Incus-Einheiten), `scripts/update-panel.sh` mit einem neuen Release (setzt `Restart=on-failure` für PHP-FPM und Caddy in `p-panel`), dann `sudo opennexus-status`. Der Neustart von `nexusd` gleicht `boot.autostart` aller Zellen an.

## Veröffentlichen

1. Schlüssel erzeugen, in `scripts/install.sh` eintragen, GitHub-Secrets setzen: [release-signieren.md](release-signieren.md).
2. `GH_ORG`/`GH_REPO` oben in `scripts/install.sh` setzen (TODO im Skript).
3. Tag pushen (`git tag v1.2.0 && git push origin v1.2.0`): `.github/workflows/release.yml` baut mit `scripts/build-release.sh` und hängt `dist/` an das GitHub-Release.
4. **Eigener Webserver:** den Inhalt von `dist/` unverändert in ein Verzeichnis legen (`https://dl.example.com/opennexus/`) und `OPENNEXUS_RELEASE_URL=https://dl.example.com/opennexus` bzw. die `<url>` im Befehl verwenden. Alle Dateien müssen zusammen liegen (die Signatur deckt sie über `SHA256SUMS` ab).

## Fehlersuche

| Meldung | Ursache |
|---|---|
| „kein eingebetteter Release-Schlüssel“ | `RELEASE_PUBKEY` in `install.sh` ist leer (Platzhalter). |
| „SIGNATUR UNGÜLTIG“ | `SHA256SUMS` stammt nicht vom Schlüssel in `install.sh` (falscher Schlüssel, falsches Release, manipuliert). |
| „PRÜFSUMME STIMMT NICHT“ | Datei beschädigt oder ausgetauscht. |
| „nur Debian 13“ / „Container“ | Der Installer läuft nur auf Debian 13 in einer VM oder auf Hardware. |
| Panel antwortet nicht | `incus exec p-panel -- journalctl -u php8.4-fpm -u caddy -u opennexus-worker -n 50`; `sudo opennexus-status`. |

Siehe auch: [hetzner.md](hetzner.md) (Server, Volume, Firewall), [entwicklungs-host.md](entwicklungs-host.md), [umstieg-dev-auf-produktion.md](umstieg-dev-auf-produktion.md) (Test-VM mit Dev-Stack).
