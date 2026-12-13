# Der Befehl `opennexus`

Ein Befehl für den Betrieb des Hosts. `scripts/host-setup.sh` installiert ihn nach `/usr/local/sbin/opennexus` (und `opennexus-status`), dazu die Bash-Vervollständigung `/etc/bash_completion.d/opennexus` und die Datei `/etc/opennexus/opennexus.env` (Pfade, keine Geheimnisse). Im OS-Image liegt er unter `/usr/sbin/opennexus`.

```text
sudo opennexus help
```

Alle Unterbefehle außer `version`, `help` und `completion` verlangen root. Die globale Option `--dry-run` (an beliebiger Stelle) zeigt nur die Befehle, die ausgeführt würden, und braucht kein root. Namen von Zellen werden streng geprüft (`[A-Za-z0-9-]`); kein Argument erreicht je eine Shell-Zeichenkette.

| Befehl | Wirkung |
|---|---|
| `opennexus status [--quiet]` | die Selbstprüfung `opennexus-status`: Host-Dienste, Zellen, Panel, **Betrieb** (sysctl, Swap, Haertung von nexusd, OOM-Schutz, Platte, Journal). Rückgabewert 1 bei rotem Ergebnis. Meldet Altlasten des entfernten System-Terminals rot (`opennexus-hostshell.socket`, `nexusd.service.d/host-shell.conf`) und warnt (gelb), wenn der Dev-Stack den öffentlichen Panel-Hostnamen bedient (keine echten Kundendaten) |
| `opennexus logs [Ziel] [-f] [-n 200]` | Ziel: `nexusd` (Standard), `relay`, `cloudflared`, `incus`, `dev` (opennexus-dev), `panel` (Worker, PHP-FPM, Caddy in `p-panel`), `cell <name>` (Journal der Zelle) |
| `opennexus restart [nexusd\|relay\|cloudflared\|panel\|all]` | Dienste neu starten (Standard `all`). Ein Neustart von nexusd beendet laufende Terminal-Sitzungen |
| `opennexus update nexusd --from <datei\|verzeichnis\|tar.gz> [--sha256 <hex>] [--no-restart]` | neues nexusd (und aus einem Host-Bundle auch `nexus-relay`) einspielen. **Prüfsumme ist Pflicht**: `--sha256`, eine Seitendatei `<datei>.sha256` oder eine `SHA256SUMS` im selben Verzeichnis (aus `scripts/build-release.sh`). Danach: ELF-Prüfung, vorheriges Binary als `nexusd.prev`, atomar ersetzen, neu starten, bis zu 30 s auf `/v1/health` warten, sonst **automatisch zurück** |
| `opennexus update nexusd --rollback` | `nexusd.prev` wieder einspielen |
| `opennexus update panel --release <tar.gz> --pubkey <pem> [--dry-run]` | ruft `scripts/update-panel.sh` (Signatur, Wartungsseite, Migration, Rückfall, [ADR-0022](../decisions/adr-0022-control-plane-production.md)) |
| `opennexus diag` | Diagnose-Bündel `/root/opennexus-diag-<zeit>.tar.gz` (0600): Versionen, Zustand der Einheiten, je 300 Journalzeilen (nexusd, Relay, cloudflared, Incus, Dev-Stack, Kernel-OOM), Edge-Routen (nur Kennungen und Hostnamen), nft-Zusammenfassung, `incus list`, Pool- und Plattenbelegung, Speicher, sysctl, Status. **Nie** enthalten: Schlüssel, Tokens, Passwörter, `/var/lib/opennexus/nexusd`, Aufzeichnungen, `/etc/cloudflared/token`. Journale und Befehlsausgaben laufen durch einen Filter (Schlüssel=Wert, Bearer, JWT, URL-Passwörter, Pfad-Token der Datenbanktools, lange Hex-/Base64-Folgen, PEM-Blöcke); verdächtige Restzeilen werden gelöscht und gezählt. Vor dem Weitergeben trotzdem kurz ansehen: `tar -xzOf <datei> \| less` |
| `opennexus approver add\|list\|remove …` | `nexusd approver …` mit den richtigen Pfaden (`--approvers`, `--state-dir`, bei `add` auch `--login-origin`), aus `/etc/opennexus/opennexus.env`. Weitere Optionen wie bei `nexusd approver add` (`--name`, `--credential-id`, `--public-key`, `--rp-id`, `--origin`) |
| `opennexus images approve\|revoke <registry/name@sha256:…>`, `opennexus images list` | `nexusd images …` mit den richtigen Pfaden (`--file /etc/opennexus/approved-images`, `--state-dir`): die **eigene Freigabeliste** dieses Servers für Container-Images (BC-04, ADR-0028). `approve` und `revoke` nur als root; die Control Plane kann die Liste nur lesen |
| `opennexus stacks approve <stackId> --repo <ssh://git@…> --ref <Regel>`, `opennexus stacks revoke <stackId>`, `opennexus stacks list` | `nexusd stacks …` mit den Pfaden `--file /etc/opennexus/approved-stacks` und `--keys-dir` unter dem Zustandsverzeichnis: die **eigene Freigabeliste** dieses Servers für Compose-Stacks (ADR-0030). Den Fingerabdruck des Deploy-Keys liest nexusd selbst aus der Schlüsseldatei des Servers. `approve` und `revoke` nur als root |
| `opennexus node rekey` | nur am Worker (ADR-0029, MN-31): erzeugt einen neuen Schlüssel für den Worker, startet nexusd neu und zeigt den neuen Fingerabdruck. Danach im Panel beim Server „Neuen Schlüssel übernehmen“ wählen und den Fingerabdruck vor der Aufnahme vergleichen |
| `opennexus node panel-address [--set <IP>[,<IP>]]` | nur am Worker: ohne `--set` zeigt die Adressen, von denen Port 7701 (Panel des Hauptservers) erreichbar sein darf; mit `--set` setzt sie neu. nexusd prüft die IP-Literale, `/etc/opennexus/worker-panel.nft` wird geschrieben und sofort geladen |
| `opennexus cell exec <name> [-- befehl …]` | Shell (`bash -l`) oder Befehl in einer Zelle; wird mit `logger` im Journal vermerkt |
| `opennexus ssh password status` | zeigt die wirksamen sshd-Werte (`passwordauthentication`, `kbdinteractiveauthentication`, `kexalgorithms`, nur als root) und welche opennexus-Drop-ins existieren |
| `opennexus ssh password off` | schaltet die SSH-Passwort-Anmeldung ab (Opt-in; Standard ist AN): schreibt `01-opennexus-password.conf`, prüft `sshd -t` (bei Fehler wird die Datei wieder entfernt), lädt sshd neu. Verweigert, solange weder `root` noch `$SUDO_USER` einen gültigen Schlüssel in `authorized_keys` hat (`ssh-copy-id`). **Danach erst in einer zweiten Sitzung den Schlüssel testen, dann abmelden.** Gleichwertig: `host-setup.sh --ssh-disable-password` |
| `opennexus ssh password on` | entfernt nur `01-opennexus-password.conf`, prüft `sshd -t`, lädt sshd neu |
| `opennexus ssh kex status` | zeigt den wirksamen `kexalgorithms`-Wert (nur als root) und ob das Drop-in `00-opennexus-classic-kex.conf` existiert (Standard: nur PQ-Hybrid) |
| `opennexus ssh kex classic-on` | erlaubt zusätzlich `curve25519-sha256` (Opt-in, z. B. für das eingebaute OpenSSH 9.5 von Windows, das keinen PQ-Kex hat): schreibt `00-opennexus-classic-kex.conf` (volle Liste, PQ zuerst; muss vor `00-opennexus-hardening.conf` sortieren), prüft `sshd -t` (bei Fehler Rollback), lädt sshd neu |
| `opennexus ssh kex classic-off` | entfernt nur dieses Drop-in, prüft `sshd -t`, lädt neu; danach wieder PQ-only |
| `opennexus backup now` | startet `opennexus-backup.service` in `p-panel` (Richtlinien, Ziele, Aufbewahrung kommen aus der Control Plane) und zeigt das Ergebnis |
| `opennexus version` | Version des Pakets, nexusd (Versionsstempel und Prüfsumme), Relay, Panel-Release, Incus |
| `opennexus completion` | gibt die Bash-Vervollständigung aus |

## Beispiele

```bash
sudo opennexus status
sudo opennexus logs nexusd -f
sudo opennexus logs cell c-shop-prod -n 100
sudo opennexus restart relay

# neues nexusd aus einem selbst gebauten Binary (Entwicklung): make nexusd-install zeigt diese Zeile fertig an
sudo opennexus update nexusd --from components/nexusd/bin/nexusd --sha256 "$(sha256sum components/nexusd/bin/nexusd | cut -d' ' -f1)"
# aus einem Release (SHA256SUMS liegt daneben, vorher mit der Signatur geprüft, siehe release-signieren.md)
sudo opennexus update nexusd --from dist/opennexus-host-1.2.0-linux-amd64.tar.gz
sudo opennexus update panel --release dist/opennexus-panel-1.2.0.tar.gz --pubkey dist/store-pubkey.pem

sudo opennexus diag            # Bündel für Fehlerberichte
sudo opennexus approver add --name "Inhaber" --credential-id <ID> --public-key key.pem --rp-id freigabe.example.com --origin https://freigabe.example.com
```

## Auf dem OS-Image

`/usr` ist dort schreibgeschützt (dm-verity). `opennexus update nexusd` verweigert sich (`OPENNEXUS_IMAGE=1` aus `/usr/lib/opennexus/opennexus.env`) und verweist auf `systemd-sysupdate update`; alles andere funktioniert wie auf dem Host.

## Was `host-setup.sh` sonst noch für den Betrieb einrichtet

Alles idempotent (zweiter Lauf ändert nichts, was stimmt) und im Trockenlauf sichtbar (`--dry-run`); `opennexus status` prüft es.

| Thema | Wert | Datei |
|---|---|---|
| Kernel für Incus | `fs.inotify.max_user_instances/watches` 1 048 576, `vm.max_map_count` 262 144, `fs.aio-max-nr`, `net.ipv4.ip_forward`, `vm.swappiness=10` | `/etc/sysctl.d/90-opennexus.conf` |
| journald | `SystemMaxUse=500M`, `SystemKeepFree=1G`, 1 Monat | `/etc/systemd/journald.conf.d/10-opennexus.conf` |
| tmp-Aufräumen | `/tmp/opennexus-*` 1 Tag, `/var/tmp/opennexus-*` 7 Tage, alte Diagnose-Bündel 30 Tage | `/etc/tmpfiles.d/opennexus.conf` |
| Swap | Hinweis bei ≤ 16 GB RAM ohne Swap; mit `--swap-gb 4` wird `/swapfile` angelegt (btrfs: `mkswapfile`), in `/etc/fstab` eingetragen | – |
| Neustartverhalten | nexusd, Relay, cloudflared: `Restart=always`, `StartLimitIntervalSec=0` | Einheiten |
| OOM-Schutz | `OOMScoreAdjust`: nexusd −900, Incus −500 (Zellen erben es), cloudflared −200, Relay −100, Dev-Stack +500 (stirbt zuerst), Panel-Worker +300 in der Zelle | Einheiten, `incus.service.d/10-opennexus.conf` |
| Speichergrenzen | Relay `MemoryHigh=384M/Max=512M`, cloudflared 256M/512M, Panel-Worker 700M/1G, Dev-Stack 1,5G/2G; nexusd bewusst **ohne** Grenze (er verwaltet Incus) | Einheiten |
| nexusd-Stopp | `TimeoutStopSec=180` (laufende Operationen bekommen bis zu 150 s) | `nexusd.service` |

Logs der Control Plane: Produktion schreibt nach stderr, also ins Journal von `p-panel` (Grenze 200 MB, `deploy/activate.sh`); der Dev-Stack kürzt seine Dateien selbst (`NEXUS_DEV_LOG_MAX_MB`, Standard 20) und Monolog rotiert `dev.log` täglich (3 Dateien, Stufe `info`).

## Was der Betreiber mit sudo ausführen muss

Nach dem Zusammenführen dieser Änderung einmalig, im Repository (Binary vorher mit `make build-nexusd` bauen):

```bash
sudo bash scripts/host-setup.sh --dry-run <bisherige Optionen>   # erst ansehen
sudo bash scripts/host-setup.sh <bisherige Optionen> [--swap-gb 4]
sudo opennexus status
```

Das installiert `opennexus`, schreibt die Einheiten mit den neuen Grenzen, die sysctl-/journald-Dateien, entfernt Altlasten des System-Terminals (`opennexus-hostshell.*`, `nexusd.service.d/host-shell.conf`) und startet nexusd neu (laufende Terminal-Sitzungen enden).
