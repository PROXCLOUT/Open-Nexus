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
| `--ingress tunnel\|direct` | `tunnel` (Standard): Cloudflare Tunnel, kein Port 80/443 offen. `direct`: öffentliche IP, **voll automatisch** (siehe [Direktbetrieb](#direktbetrieb-öffentliche-ip)). |
| `--panel-port <port>` | Nur `direct`. Das Panel läuft **nur** auf `https://panel.<domain>:<port>` (Standard **4200**), nicht auf 443. 80/443 bleiben für Kundenseiten. |
| `--acme-staging` | Nur `direct`. Let's-Encrypt-**Staging**-CA (zum Testen; der Browser vertraut dem Zertifikat nicht). Standard: Produktion. |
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
5. **Host** (`host-setup.sh`): Incus (Debian, auf Wunsch Zabbly, siehe unten), nftables, `cloudflared`, `nexusd` samt Autostart; vorher `install-panel.sh keygen`.
6. **Panel** (`install-panel.sh`): `p-panel` mit PostgreSQL, PHP-FPM, Caddy, Worker und Timern; bei einem **zweiten Lauf** mit schon installiertem Panel stattdessen `update-panel.sh` (mit Rückfall).
7. **Wartet** auf `http://127.0.0.1:8081/api/v1/health` in `p-panel`, zeigt `opennexus-status`, die Panel-Adresse und die Erstanmeldung.

Idempotent: ein zweiter Lauf ändert nichts, was schon stimmt, und aktualisiert, was neuer ist. Ein vorhandenes `panel.env` (und damit `APP_SECRET`) wird nie überschrieben.

## Incus: Debian (Standard) oder Zabbly (Opt-in)

`host-setup.sh` installiert standardmäßig **Debians Incus 6.0.4**. Container-Workloads aus OCI-Images ([ADR-0028](../decisions/adr-0028-container-workloads.md)) brauchen ein neueres Incus; dafür gibt es die **ausdrückliche Option `--incus-source zabbly`**. Sie wird nie automatisch gewählt und gilt nur für Hosts, die du bewusst umstellst.

Was `--incus-source zabbly` tut (`pkgs.zabbly.com/incus/lts-7.0`, Suite = `trixie`):

- **LTS-Kanal, keine laufende Version:** der Kanal ist die Konstante `ZABBLY_CHANNEL="lts-7.0"`. Der laufende Kanal `stable` ist nicht wählbar (das Skript prüft `lts-X.Y` und bricht sonst ab).
- **Exakte Version:** `ZABBLY_INCUS_VERSION` (aktuell `1:7.0.2-debian13-202611302340`) wird installiert und per apt-Pin auf Priorität 1001 festgehalten. **Es gibt keine automatischen Incus-Aktualisierungen**: ein `apt upgrade` ändert nichts. Eine neue Version ist eine bewusste, vorher auf einer Wegwerf-VM geprobte Änderung dieser Konstante. Stand der Version: am 2026-12-04 aus dem Packages-Index der Quelle gelesen, **unverifiziert** bis zur Phase-0-Probe.
- **Nur drei Pakete aus Zabbly:** `incus`, `incus-base`, `incus-client` (alles andere, was sie brauchen, etwa `libseccomp2`, kommt aus Debian). `/etc/apt/preferences.d/zabbly-incus` setzt diese drei in der geprüften Version auf 1001, alles andere aus Zabbly (auch `incus-extra`, `incus-ui-canonical`, andere Versionen) auf -1 und `incus*` aus Debian auf -1. `incus-ui-canonical` wird nicht installiert.
- **Schlüssel gepinnt:** `key.asc` (nur https) wird bei jedem Lauf gegen den Fingerabdruck `4EFC 5906 96CB 15B8 7C73 A3AD 82CC 8797 C838 DCFD` geprüft (Quelle: README von github.com/zabbly/incus); der Schlüssel liegt in `/usr/share/keyrings/zabbly-incus.asc`, die Quelle verweist per `Signed-By` nur darauf.
- **Prüfungen nach der Installation (sonst Abbruch):** installierte Version == Pin; `incus.service` und `incus-startup.service` existieren und die OpenNexus-Drop-ins (`10-opennexus.conf`, Zellen-Firewall vor Incus) wirken; der Daemon antwortet; `incus query /1.0` meldet die API-Erweiterung `instance_oci` (Incus 7.0.2 hat keine Digest-Erweiterung; der Start per `repo@sha256:…` funktioniert trotzdem, auf Incus 7.0.2 gemessen; OCI-Unterstützung wird daran erkannt, nicht an der Versionsnummer; `incus --version` ≥ 6.17 ist nur die Zweitprüfung).

### Bestehender Host mit Instanzen

Der Wechsel ist eine **Aktualisierung an Ort und Stelle** (`/var/lib/incus` bleibt, keine Neu-Initialisierung), aber **ohne Rückweg**: ein Downgrade der Incus-Datenbank wird nicht unterstützt, und `--incus-source debian` wird auf einem Zabbly-Host verweigert.

- **Hosts mit Echtdaten-Marke** (`/var/lib/opennexus/real-data` oder `/etc/opennexus/production`, dieselbe Prüfung wie bei `--dev-redeploy`): der Wechsel wird **immer verweigert**, auch mit `--allow-incus-upgrade`.
- **Andere Hosts mit Instanzen:** nur mit `--allow-incus-upgrade`; ohne die Option bricht das Skript vor jeder Änderung ab (auch im Trockenlauf).
- Vorher: Sicherung von `/var/lib/incus` (Snapshot/Kopie) und `incus admin sql global .dump`. Das Skript legt den SQL-Auszug zusätzlich unter `/root/incus-sql-vor-umstieg-<zeit>.sql` ab (0600) und bricht ab, wenn er scheitert. Kopie ausserhalb des Hosts aufbewahren.
- Probe vor jedem echten Wechsel: `sudo bash scripts/spike/incus-migration-rehearsal.sh --throwaway-vm` auf einer frischen Wegwerf-VM (Debian-Incus 6.0.4, Instanzen jedes Typs, Wechsel mit der Logik von `host-setup.sh`, Bericht zu Überleben der Instanzen, Einheitennamen, AppArmor, lxcfs). Phase-0-Nachweise zur Sicherheit von OCI-Containern: `scripts/spike/oci-spike.sh`.
- **Ausnahme Test-Host mit VM-Snapshot:** Kann keine Wegwerf-VM angelegt werden (z. B. VirtualBox ohne verschachtelte Virtualisierung), laufen beide Skripte mit `--on-this-host-with-vm-snapshot` auch auf einem OpenNexus-**Test**-Host – nur nachdem ein Snapshot der ganzen VM im Hypervisor angelegt wurde, und erst nach Eingabe des Hostnamens im Terminal. Die Umstiegsprobe ist dann der echte Umstieg dieses Hosts (Rückweg nur über den Snapshot); bestehende Instanzen werden nicht angefasst, nur vorher/nachher verglichen. Hosts mit Echtdaten-Marke (`/var/lib/opennexus/real-data`, `/etc/opennexus/production`) werden immer verweigert. Danach braucht jeder `host-setup.sh`-Lauf `--incus-source zabbly`.

Ein zweiter Lauf ändert nichts, wenn Zabbly schon richtig eingerichtet ist (Schlüssel, Quelle, Pin, Version). Rückbau: `host-uninstall.sh --remove-packages` entfernt auch die Zabbly-Quelle, den Pin und den Schlüssel.

## Kernelmodule: seltene Protokolle sind gesperrt

`host-setup.sh` schreibt `/etc/modprobe.d/opennexus-blocklist.conf` (BC-30, Entscheidung des Betreibers 2026-12-06). Der Kernel lädt das Modul einer Socket-Familie oder eines Protokolls beim ersten `socket()`-Aufruf selbst nach, ohne Capability; die Seccomp-Sperre von nexusd deckt das für 32-Bit-Programme nicht ab (siehe [Prüfbericht](../security/reviews/2026-12-pruefpunkt-b-c-container.md), BC-30). Darum gilt hostseitig für jede ABI und jede Zelle: **was ein Hosting-Host nie braucht, lässt sich nicht mehr nachladen.**

- **Form:** `install <modul> /bin/false` (nicht nur `blacklist`: das hielte nur Alias-Ladevorgänge auf, ein ausdrückliches `modprobe <modul>` ginge durch). Jedes Modul steht einzeln, auch abhängige.
- **Gesperrt:** `af_alg`/`algif_*` (AF_ALG), **vsock und seine Transporte (immer)**, RDS, TIPC, SCTP, DCCP, L2TP, X.25, AX.25/NET/ROM/ROSE, AppleTalk, IPX, `llc2` (AF_LLC), PPPoE/PPTP/`pppox`, ATM, CAN, PHONET, IEEE 802.15.4, CAIF, NFC, KCM, SMC, RXRPC, QRTR, MCTP, Bluetooth. **Die Liste steht in einer Datei:** `components/nexusd/internal/modblock/blocklist.txt` (Gruppen `core`, `af_alg`, `vsock`). `host-setup.sh` schreibt daraus die Sperrdatei, nexusd prüft aus derselben (eingebetteten) Datei; es gibt keine zweite Liste.
- **Nie gesperrt**, weil Incus, nftables, WireGuard, Bridge, overlay, btrfs/zfs, veth, tun, Mail und DNS sie brauchen: `bridge`, `llc` und `stp` (die Bridge hängt an `llc`; gesperrt ist nur `llc2`), `veth`, `tun`, `overlay`, `btrfs`, `zfs`, `nf_*`/`nft_*`/`xt_*`, `nfnetlink`, `br_netfilter`, `wireguard`, `vxlan`, `af_packet`, `af_key`/`xfrm_*` (IPsec-Gateways), `fuse`, `loop`.
- **vsock wird immer gesperrt (BC-40, Entscheidung des Betreibers 2026-12-06).** Es gibt keine automatische Ausnahme mehr, auch nicht auf einer VM mit virtio-vsock-Gerät: vsock kennt keine Netz-Namespaces, ein Container erreichte damit den Hypervisor und lauschende vsock-Dienste des Hosts an nftables vorbei. Vor dem ersten Lauf auf einer VM prüfen, ob etwas vsock nutzt: `ss --vsock -ln`, `systemctl list-sockets | grep -i vsock`. **Ausdrücklicher Opt-out** für einen Host, der den Hypervisor-Kanal wirklich braucht: `host-setup.sh ... --allow-vsock`. Das ist eine bewusste Betreiber-Entscheidung (Eintrag in der Risikoliste R-38 mit Datum): die Option trägt `vsock` in `/etc/opennexus/kmod-exceptions` ein, lässt die vsock-Gruppe aus der Sperrdatei weg, und die Basisprüfung `kernel.modules_blocked` bleibt grün, **nennt die Ausnahme aber sichtbar** (`EXCEPTION recorded by the operator, group not blocked: vsock`). Ohne die Option sperrt jeder Lauf vsock und nimmt die Ausnahme wieder zurück.
- **Host mit verschlüsselter Platte (BC-43):** `af_alg`/`algif_*` nutzen auch Programme des Hosts (je nach Bauart `cryptsetup`/LUKS-Schlüsselplätze, strongSwan `af-alg`, `iwd`), und die Initramfs übernimmt `modprobe.d`. Das Skript erkennt LUKS/dm-crypt (`/etc/crypttab`-Einträge, `lsblk` mit Typ `crypt`, `dmsetup ls --target crypt`); dann **warnt es deutlich und sperrt `af_alg`/`algif_*` nicht** (Eintrag `af_alg` in `kmod-exceptions`, in der Basisprüfung sichtbar). Folge: für 32-Bit-Programme in Containern bleibt AF_ALG erreichbar (R-38). Trotzdem sperren: `--force-af-alg`, vorher auf einer Kopie oder mit Konsolenzugang den Neustart proben (Test-Öffnen bei gesperrtem Modul). **Rückweg** (Host bootet nicht mehr): Rettungssystem oder Konsole, `/etc/modprobe.d/opennexus-blocklist.conf` entfernen, `update-initramfs -u`, Neustart; danach `host-setup.sh` ohne `--force-af-alg` laufen lassen.
- **Initramfs:** `update-initramfs` kopiert `modprobe.d` in die Initramfs. `host-setup.sh` führt nach einer geänderten Sperrdatei `update-initramfs -u` aus, wenn initramfs-tools vorhanden ist (nur im echten Lauf, nicht im `--dry-run`). Wer die Datei von Hand ändert, muss das selbst tun.
- **Pflichtschritt Neustart (BC-39):** `install … /bin/false` hält nur das Nachladen auf. Was beim Lauf schon geladen ist (auf einem Host, auf dem die Spike-Probe lief, z. B. `af_alg`), bleibt bis zum **Neustart** (oder `rmmod`). Bis dahin ist die Basisprüfung `kernel.modules_blocked` rot und **nexusd verweigert Dienste aus Images** (`host.modules_not_blocked`, 409; laufende Dienste bleiben). Die Prüfung ist rot, wenn ein Modul der Liste (a) in der Sperrdatei fehlt, (b) in `/proc/modules` steht oder (c) in `/lib/modules/$(uname -r)/modules.builtin` steht (fest eingebaut, nicht sperrbar), oder wenn eine Quelle nicht lesbar ist.
- **Idempotent, im `--dry-run` sichtbar** (`wuerde schreiben: /etc/modprobe.d/opennexus-blocklist.conf`), `host-uninstall.sh` entfernt die Datei und `/etc/opennexus`.
- **Prüfen nach dem Neustart:** `modprobe -n -v af_alg` zeigt `install /bin/false`; `grep -E 'vsock|af_alg|algif' /proc/modules` bleibt leer; `node.baseline` (Sicherheitszentrale) zeigt `kernel.modules_blocked` grün; danach die Probe (`scripts/spike/oci-reduction-probe.sh`, Zusammenfassung „F2“: `i386-alg`, `i386-alg359`, `i386-vsock`, `i386-vsock359` = 97).
- **Einzelnes Modul wieder erlauben:** nicht in der Sperrdatei (die schreibt der nächste Lauf zurück und nexusd prüft die ganze Liste), sondern nur über die Ausnahmen (`--allow-vsock`, `--force-af-alg` weglassen) oder durch eine begründete Änderung von `blocklist.txt` im Quelltext.
- **Folgen:** SCTP-Dienste in Zellen (Telefonie) laufen auf diesem Host nicht.

## Direktbetrieb (öffentliche IP)

```bash
sudo bash install.sh --domain example.com --email admin@example.com --ingress direct --yes
```

Danach ist **kein weiterer Schritt** nötig außer dem DNS-Eintrag:

1. **DNS:** A-Eintrag `panel.example.com` → öffentliche IPv4 des Servers (für Kundendomains je Domain ebenso).
2. **Anbieter-Firewall** (z. B. Hetzner): TCP **80**, **443** und **4200** (bzw. `--panel-port`) offen; für Kundendienste zusätzlich deren Ports. Die Host-Firewall braucht keine Regel: nexusd leitet die Ports per DNAT an `p-edge` (`node.ports.set`), diese Pakete erreichen den Eingang des Hosts nie.
3. **Panel:** `https://panel.example.com:4200`. Das Zertifikat bestellt `p-edge` selbst bei Let's Encrypt (HTTP-01 auf Port 80, ACME-Konto mit `--email`), sobald der DNS-Eintrag stimmt; bis dahin wiederholt Caddy den Versuch. Zustand: `edge.cert.status {host:"panel.example.com"}`.

Was der Installer dafür tut: `edge.acme.set` (E-Mail, Produktion oder Staging) vor `route.set panel.<domain>` (die Route bestellt bei vorhandenem Konto das Zertifikat, `edgetls.go` `autoCert`), `node.ports.set` für tcp 80, tcp+udp 443 und tcp `<panel-port>` → `p-edge` (die vorhandene Liste aus `ports.json` wird gelesen und nur die `edge`-Einträge ersetzt; Wiederholung ist unschädlich), und er speichert den Direktbetrieb samt Panel-Port in den Einstellungen der Control Plane, damit spätere Port-Änderungen (Mail, DNS, SSH) die Weiterleitungen nicht löschen.

**Das Panel läuft nur auf dem eigenen Port:** auf 443 und im Klartext auf 80 weist die Edge `panel.<domain>` mit 404 ab (nur `/.well-known/acme-challenge/` bleibt offen). WebAuthn: Herkunft `https://panel.<domain>:<port>`, RP-ID bleibt `panel.<domain>`; `nexusd --login-origin` und `NEXUS_ORIGIN` tragen den Port. Wer den Port später ändert, muss `--login-origin` (host-setup.sh) und `NEXUS_ORIGIN`/`DEFAULT_URI` in `panel.env` anpassen (vorhandene Passkeys gelten für den Hostnamen weiter).

**Kundendienste (Minecraft u. ä.):** `port.set` (Kundenbereich Standard 20000–29999, ein Betreiber darf jede Nummer ab 1024, z. B. 25565) leitet per DNAT an die Zelle, wie oben. Dafür muss nur der Port in der Anbieter-Firewall offen sein, am Host (`host-setup.sh`) ist nichts zu ändern. Der Dienst muss auf `0.0.0.0` lauschen.

**Nicht automatisch:** ein zweiter Lauf des Installers mit schon installiertem Panel führt nur das Update aus (die Weiterleitungen und das Konto bleiben gespeichert). Auf echter Hardware ist dieser Ablauf **noch ungetestet** (Mock-Tests der Edge-Konfiguration und der Skripte).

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
