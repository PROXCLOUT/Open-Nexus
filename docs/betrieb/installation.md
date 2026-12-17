# Installation mit einem Befehl (Debian 13)

`scripts/install.sh` richtet einen frischen Debian-13-Server (VPS oder eigene Hardware) komplett ein: Incus, Firewall, `nexusd`, den signierten Edge-Caddy (`cloudflared` nur auf ausdrücklichen Wunsch mit `--ingress tunnel`), die Plattformzellen und das **Panel in der Zelle `p-panel`** (Produktion nach [ADR-0022](../decisions/adr-0022-control-plane-production.md), **nicht** der Dev-Stack). Danach startet alles bei jedem Neustart **von selbst**.

> **Stand:** Der Installer, das Release-Bauen und die Signatur sind gebaut und per Trockenlauf/Prüfsummen-Selbsttest getestet. **Ein echter Lauf auf einem frischen Server steht aus** (wie `host-setup.sh`/`install-panel.sh`, siehe [Status](../status.md)). Erst auf einem Wegwerf-Server ausprobieren, keine Kundendaten vor den Abnahmetests.


**Aufbau dieser Seite:** zuerst der Normalfall (ein Server mit öffentlicher IP, Direktbetrieb): Befehl, DNS und Firewall, Optionen, was dabei passiert, Sicherheit ab Werk, Worker, Fehlersuche. Danach, deutlich getrennt, die [Sonderfälle](#sonderfälle): Cloudflare Tunnel und Umstieg vom Tunnel, Incus aus Zabbly, Kernelmodule und Hosts mit verschlüsselter Platte. Wer keinen Sonderfall hat, braucht den zweiten Teil nicht.

## Der Befehl

`<url>` ist die Release-Adresse (GitHub: `https://github.com/<org>/<repo>/releases/latest/download`, oder Ihr eigener Webserver, siehe [Veröffentlichen](#veröffentlichen-nur-für-die-herausgeber-eines-releases)).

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

## Nach dem Befehl: DNS, Firewall, Panel (Direktbetrieb)

```bash
sudo bash install.sh --domain example.com --email admin@example.com --yes   # --ingress direct ist der Standard
```

Danach ist **kein weiterer Schritt** nötig außer dem DNS-Eintrag:

1. **DNS:** A-Eintrag `panel.example.com` → öffentliche IPv4 des Servers (für Kundendomains je Domain ebenso).
2. **Anbieter-Firewall** (z. B. Hetzner): TCP **80**, **443** und **4200** (bzw. `--panel-port`) offen; für Kundendienste zusätzlich deren Ports. Die Host-Firewall braucht keine Regel: nexusd leitet die Ports per DNAT an `p-edge` (`node.ports.set`), diese Pakete erreichen den Eingang des Hosts nie.
3. **Panel:** `https://panel.example.com:4200`. Das Zertifikat bestellt `p-edge` selbst bei Let's Encrypt (HTTP-01 auf Port 80, ACME-Konto mit `--email`), sobald der DNS-Eintrag stimmt; bis dahin wiederholt Caddy den Versuch. Zustand: `edge.cert.status {host:"panel.example.com"}`.

Was der Installer dafür tut: `edge.acme.set` (E-Mail, Produktion oder Staging) vor `route.set panel.<domain>` (die Route bestellt bei vorhandenem Konto das Zertifikat, `edgetls.go` `autoCert`), `node.ports.set` für tcp 80, tcp 443 und tcp `<panel-port>` → `p-edge` (HTTP/3 ist aus, kein udp 443) (die vorhandene Liste aus `ports.json` wird gelesen und nur die `edge`-Einträge ersetzt; Wiederholung ist unschädlich), und er speichert den Direktbetrieb samt Panel-Port in den Einstellungen der Control Plane, damit spätere Port-Änderungen (Mail, DNS, SSH) die Weiterleitungen nicht löschen.

**Das Panel läuft nur auf dem eigenen Port:** auf 443 und im Klartext auf 80 weist die Edge `panel.<domain>` mit 404 ab (nur `/.well-known/acme-challenge/` bleibt offen). WebAuthn: Herkunft `https://panel.<domain>:<port>`, RP-ID bleibt `panel.<domain>`; `nexusd --login-origin` und `NEXUS_ORIGIN` tragen den Port. Wer den Port später ändert, muss `--login-origin` (host-setup.sh) und `NEXUS_ORIGIN`/`DEFAULT_URI` in `panel.env` anpassen (vorhandene Passkeys gelten für den Hostnamen weiter).

**Kundendienste (Minecraft u. ä.):** `port.set` (Kundenbereich Standard 20000–29999, ein Betreiber darf jede Nummer ab 1024, z. B. 25565) leitet per DNAT an die Zelle, wie oben. Dafür muss nur der Port in der Anbieter-Firewall offen sein, am Host (`host-setup.sh`) ist nichts zu ändern. Der Dienst muss auf `0.0.0.0` lauschen.

**Nicht automatisch:** ein zweiter Lauf des Installers mit schon installiertem Panel führt nur das Update aus (die Weiterleitungen und das Konto bleiben gespeichert). Auf echter Hardware ist dieser Ablauf **noch ungetestet** (Mock-Tests der Edge-Konfiguration und der Skripte).

## Optionen

> Container-Images (Compose, Containerdienste) brauchen das Image-Volume `opennexus-images` mit Quota; `host-setup.sh` legt es an (`--images-volume-size <GB|auto>`, siehe [Entwicklungs-Host](entwicklungs-host.md)).

| Option | Bedeutung |
|---|---|
| `--join <datei>` | **Worker (ADR-0029):** diesen Server an einen bestehenden Hauptserver anschließen (der **einzige** Beitrittsweg, siehe [Worker anschließen](#worker-anschließen---join)). Schließt `--domain`, `--email`, `--ingress`, `--panel-port`, `--acme-staging` und `--tunnel-token-file` aus. Ein Token auf der Befehlszeile gibt es nicht. |
| `--domain <domain>` | **Pflicht** (außer mit `--join`). Basis-Domain. Das Panel läuft unter `panel.<domain>`. |
| `--email <adresse>` | **Pflicht bei der Erstinstallation.** Erster Betreiber; das Einmalpasswort wird am Ende angezeigt. |
| `--ingress direct\|tunnel` | `direct` (**Standard** seit 2026-12-06, HP-02): öffentliche IP, **voll automatisch**, TLS endet am eigenen Edge (siehe [Direktbetrieb](#nach-dem-befehl-dns-firewall-panel-direktbetrieb)). `tunnel`: Cloudflare Tunnel, **nur auf ausdrücklichen Wunsch**; TLS endet dann bei Cloudflare (R-18). `cloudflared`, dessen apt-Quelle, Benutzer und nft-Regeln gibt es **nur** in diesem Modus. Bestehende Tunnel-Hosts: [Umstieg](#umstieg-bestehender-tunnel-host-hp-02). |
| `--panel-port <port>` | Nur `direct`. Das Panel läuft **nur** auf `https://panel.<domain>:<port>` (Standard **4200**), nicht auf 443. 80/443 bleiben für Kundenseiten. |
| `--acme-staging` | Nur `direct`. Let's-Encrypt-**Staging**-CA (zum Testen; der Browser vertraut dem Zertifikat nicht). Standard: Produktion. |
| `--tunnel-token-file <datei>` | Nur `tunnel`. Datei mit dem Cloudflare-Tunnel-Token. **Nie als Argument** (Prozessliste, Shell-Verlauf); `--tunnel-token`/`--token` weist der Installer ab. Ohne Datei bleibt `cloudflared` inaktiv, bis das Token im Panel eingetragen ist. |
| `--server-domain-token-file <datei>` | Cloudflare-API-Token (Zone › DNS › Edit) in einer Datei, die `root` gehört und Modus `0600` oder strenger hat. Der Installer legt damit die Standard-Server-Domain an (`apps.<domain>`, Platzhalter-Eintrag und -Zertifikat), sodass Dienste unter `<dienst>-<projekt>.apps.<domain>` laufen. Das Token geht nur über die Standardeingabe in die Panel-Zelle, **nie als Argument**. Ohne die Option ändert sich nichts (auch bei Updates). Siehe [Server-Domains](../handbuch/admin/server-domains.md#bei-der-installation-anlegen). |
| `--server-domain <name>` | Nur mit `--server-domain-token-file`: anderer Name als `apps.<domain>` (genau eine Ebene unter `--domain`). |
| `--approval-listen <h:p>` `--approval-origin <https-url>` | Freigabeseite von nexusd (zweite Signatur, [ADR-0017](../decisions/adr-0017-pruefpunkt-1-entscheidungen.md)); beide zusammen. Siehe [hetzner.md](hetzner.md), Abschnitt 5 und 7. |
| `--version <X.Y.Z>` | Bestimmte Version statt „latest“. |
| `--yes`, `-y` | Keine Rückfragen (nötig bei `curl … \| bash`). |
| `--dry-run` | Nur den Plan zeigen. Braucht kein root, lädt nichts, ändert nichts. Prüft auch die Tunnel-Altlast bei `--ingress direct` (nur lesend). |
| `--download-only` | Laden, prüfen, ablegen, dann stoppen. |
| `--uninstall [--purge-data]` | Rückbau über `host-uninstall.sh`. Ohne `--purge-data` bleiben Zellen und Daten; mit löscht es **alles** (Rückfrage bzw. `--yes`). |
| `--lang de\|en` | Sprache; Standard aus `$LANG` (Deutsch, sonst Englisch). |
| `OPENNEXUS_RELEASE_URL` | Umgebungsvariable: andere Release-Adresse (`https://…`). |

## Was der Installer tut

1. **Prüft** root, Debian 13, Architektur (amd64/arm64), RAM (mindestens 3 GB, empfohlen 4 GB), freien Platz (20 GB), Virtualisierung (kein Container-in-Container), systemd. Außerdem läuft der **Preflight** (`host-setup.sh --check-only`: Optionen und Voraussetzungen prüfen, ändert nichts). Mit `--ingress direct` bricht er ab, wenn eine **Tunnel-Altlast** existiert (`/etc/cloudflared/token` oder ein aktiviertes `cloudflared.service`); dieselbe Prüfung macht schon der `--dry-run`. Ohne root sagt er deutlich, was er nicht prüfen konnte.
2. **Installiert** Abhängigkeiten (`curl`, `openssh-client`, `jq`, `openssl`, …).
3. **Lädt** `SHA256SUMS` und `SHA256SUMS.sig`, **prüft die Signatur** (`ssh-keygen -Y verify`, Namespace `opennexus-release`, eingebetteter Schlüssel) und erst dann **jede Datei gegen die Summen**. Fehlschlag = Abbruch, nichts wird verändert.
4. **Legt** das Host-Bundle (Skripte, `nexusd`, `nexus-relay`, `nexus`) nach `/opt/opennexus-os/releases/<version>` ab und schaltet `/opt/opennexus-os/current` um (die letzten 3 Versionen bleiben). Das Umschalten erfolgt **erst nach bestandenem Preflight**. Scheitert danach `host-setup.sh` oder der Panel-Schritt, setzt ein Trap `current` automatisch auf das vorherige Ziel zurück und sagt das deutlich. Ein erneuter Lauf macht dort weiter, wo er abgebrochen ist (idempotent).
5. **Host** (`host-setup.sh`): Incus (Debian, auf Wunsch Zabbly, siehe unten), nftables, `nexusd` samt Autostart (nur Unix-Socket, kein TCP-Port), **Härtung des Host-`sshd`** (siehe [SSH des Hosts](#ssh-des-hosts-hp-06)), nur mit `--ingress tunnel` zusätzlich `cloudflared`; vorher `install-panel.sh keygen`.
   Dazu legt der Installer den **signierten Edge-Caddy** (Caddy 2.11.x mit Coraza-WAF und Cloudflare-DNS, `components/edge-caddy`) aus dem Release nach `/opt/opennexus-os/edge/` und übergibt ihn mit `--edge-caddy`. **Er ist Pflicht** (HP-01): fehlt er im Release oder ist die Signatur falsch, bricht die Installation ab; es gibt **keinen Rückfall auf Debians Caddy**. Es gibt ihn nur für amd64: auf arm64 bricht der Installer mit einer klaren Meldung ab.
6. **Panel** (`install-panel.sh`): `p-panel` mit PostgreSQL, PHP-FPM, Caddy, Worker und Timern; bei einem **zweiten Lauf** mit schon installiertem Panel stattdessen `update-panel.sh` (mit Rückfall).
7. **Wartet** auf `http://127.0.0.1:8081/api/v1/health` in `p-panel`, zeigt `opennexus-status`, die Panel-Adresse und die Erstanmeldung.

Idempotent: ein zweiter Lauf ändert nichts, was schon stimmt, und aktualisiert, was neuer ist. Ein vorhandenes `panel.env` (und damit `APP_SECRET`) wird nie überschrieben.

**Update:** Ein bestehender Server wird aktualisiert, indem Sie den Installer erneut ausführen, zum Beispiel `sudo bash install.sh --domain example.com --yes` (optional `--version <X.Y.Z>` für eine bestimmte Version). Der Lauf prüft zuerst den Preflight und das neue Release, legt es ab, schaltet `current` um und aktualisiert Host und Panel (`update-panel.sh`, mit Rückfall). Mit `--dry-run` sehen Sie vorher den Plan. Scheitert das Update nach dem Umschalten, setzt der Installer `current` zurück (Schritt 4); ein erneuter Lauf setzt den Vorgang fort.

## Sicherheit ab Werk

Ohne weitere Optionen gilt auf jedem Server, was die drei folgenden Abschnitte beschreiben. Abschalten lässt sich davon nur die SSH-Härtung.

### TLS am Edge (HP-01)

Beide öffentlichen Listener (`:443`, Panel-Port) verlangen **TLS 1.3** (`protocol_min: tls1.3`) und bieten die Gruppen `x25519mlkem768` (hybrid, quantensicherer Schlüsselaustausch) und `x25519` (Rückfall für ältere Browser) an. TLS 1.2 gibt es nicht und **keine Ausnahme je Domain**. HTTP/3 ist aus (nur HTTP/1.1 und HTTP/2), der `Server`-Kopf wird entfernt. Am Panel-Listener sendet die Edge `Strict-Transport-Security: max-age=63072000; includeSubDomains`; die Freigabeseite von nexusd sendet ihr eigenes HSTS. Auf `:443` (Kundenseiten) gibt es **kein** HSTS (der Kunde entscheidet über seine Domain). Prüfung von außen: `openssl s_client -connect panel.<domain>:4200 -groups X25519MLKEM768` gelingt, `-tls1_2` scheitert (OpenSSL 3.5 oder neuer).

Clients ohne TLS 1.3 (sehr alte Systeme, Java 8, alte Zahlungs-Webhooks) kommen **nicht** mehr durch. Das ist die Entscheidung des Betreibers vom 2026-12-06.

### nexusd: nur Unix-Socket (HP-05)

nexusd lauscht ab Werk nur auf `/run/nexusd/nexusd.sock` (Gruppe `opennexus`); der TCP-Port `127.0.0.1:7710` ist aus. `opennexus status`, `opennexus-status` und die Control Plane nutzen den Socket. Nur wer den **Dev-Stack** gegen einen echten nexusd laufen lässt (`NEXUSD_URL=http://127.0.0.1:7710` in `.env.local`), gibt `host-setup.sh --nexusd-tcp` an (Port mit `--nexusd-port`). Produktion: nie.

### SSH des Hosts (HP-06)

`host-setup.sh` schreibt `/etc/ssh/sshd_config.d/00-opennexus-hardening.conf` (der Name `00-` gewinnt gegen `50-cloud-init.conf`, denn sshd nimmt je Schlüsselwort den ersten Treffer):

- `KexAlgorithms` nur PQ-Hybride: `mlkem768x25519-sha256`, `sntrup761x25519-sha512`, `sntrup761x25519-sha512@openssh.com` (nur, was `ssh -Q kex` des installierten OpenSSH kennt; Debian 13 = OpenSSH 10.0 kennt alle drei). Clients vor **OpenSSH 9.0** (ältere PuTTY-/Termius-Stände) verbinden sich danach **nicht mehr**.
- `Ciphers chacha20-poly1305@openssh.com,aes256-gcm@openssh.com`, `MACs` nur Etm (`hmac-sha2-512-etm`, `hmac-sha2-256-etm`).
- **Passwort-Anmeldung bleibt standardmäßig unverändert** (Entscheidung des Betreibers, 2026-12-13): das `00-`Drop-in enthält kein `PasswordAuthentication`. Abschalten ist ein bewusster Opt-in: `host-setup.sh --ssh-disable-password` oder später `sudo opennexus ssh password off`. Beides schreibt ein eigenes Drop-in `/etc/ssh/sshd_config.d/01-opennexus-password.conf` (`PasswordAuthentication no`, `KbdInteractiveAuthentication no`) und tut das **nur**, wenn für `root` oder den aufrufenden Benutzer ein gültiger Schlüssel in `~/.ssh/authorized_keys` steht; sonst warnt es und lässt alles (kein Aussperren; erst `ssh-copy-id`). Wieder einschalten: `sudo opennexus ssh password on`. Der Zustand steht in der Zusammenfassung (`Passwort-Anmeldung: AN|AUS`).
- **Migration:** ein Host, der mit dem alten Standard eingerichtet wurde (altes `00-`Drop-in mit `PasswordAuthentication no`), behält diese Wahl: `host-setup.sh` schreibt dafür das `01-`Drop-in, bevor es das `00-`Drop-in neu schreibt. Passwort-Anmeldung wird nie still wieder eingeschaltet.
- **Klassischer Kex ist ein Opt-in** (Windows!): Das in Windows eingebaute OpenSSH (gemessen: `OpenSSH_for_Windows_9.5p2`) bietet **keinen** PQ-Kex an (nur `curve25519`, `ecdh`, `dh`) und sperrt sich damit aus. Standard bleibt PQ-only (Produktregel: neueste Kryptografie). Wer solche Clients braucht, erlaubt zusätzlich `curve25519-sha256` bewusst: `host-setup.sh --ssh-classic-kex` oder später `sudo opennexus ssh kex classic-on` (zurück: `classic-off`, Stand: `status`). Das schreibt `/etc/ssh/sshd_config.d/00-opennexus-classic-kex.conf` mit der **vollständigen** Liste (PQ zuerst, dahinter `curve25519-sha256,curve25519-sha256@libssh.org`). Der Dateiname ist Absicht: sshd nimmt je Schlüsselwort den ersten Treffer und verknüpft `+Liste` nicht mit anderen Dateien (gemessen mit `sshd -T -f`), die Datei muss also **vor** `00-opennexus-hardening.conf` stehen (`c` < `h`) und darf kein `KexAlgorithms +…` sein. `sshd -t` läuft vor dem Neuladen, bei einem Fehler wird zurückgerollt. Ein vorhandenes Drop-in bleibt bei jedem erneuten `host-setup.sh` erhalten (nie still entfernt); `host-uninstall.sh` entfernt es. `opennexus-status` zeigt einen erlaubten klassischen Kex als Warnung (gelb, nicht rot).
- **Warnung vor der ersten Einschränkung:** erlaubt der `sshd` eines Hosts heute klassischen Kex (`sshd -T`) und gibt es noch kein `00-opennexus-hardening.conf`, druckt `host-setup.sh` eine deutliche WARNUNG (Windows-OpenSSH 9.5 hat keinen PQ-Kex; zweite Anmeldung testen, bevor die Sitzung geschlossen wird; Rückweg `opennexus ssh kex classic-on` oder Konsole des Anbieters) und wiederholt sie in der Zeile `SSH:` der Zusammenfassung.
- `sshd -t` läuft vor dem Neuladen; schlägt es fehl, wird das Drop-in wieder entfernt. `systemctl reload ssh` trennt bestehende Sitzungen nicht.

**Vor dem Lauf:** `ssh -Q kex` am Client prüfen, eine zweite Sitzung offen halten, Rückweg über die Konsole des Anbieters. Abschalten: `--no-ssh-hardening` (sshd bleibt unberührt); `--ssh-keep-password` bleibt als wirkungsloser Alias (ist jetzt Standard). Das **SSH-Gateway für Kunden** (Port 2222) nimmt nur Schlüssel (Ed25519, ECDSA, RSA ab 3072 Bit) und kein Passwort mehr; hybrider Kex wird bevorzugt, `curve25519-sha256` bleibt als Rückfall für Kunden-Clients, Gateway → Zellen-`sshd` ist nur hybrid. **Folge:** bestehende Gateway-Zugänge mit Passwort funktionieren nach dem Update nicht mehr; die Kunden hinterlegen einen Schlüssel.

## Ruhende Daten: Verschlüsselung ist Betreibersache (HP-09)

**Stand:** `install.sh` und `host-setup.sh` richten **keine** Plattenverschlüsselung ein (kein LUKS, keine ZFS-Verschlüsselung). Verschlüsselt sind nur die Backups (restic: AES-256 + Poly1305, Schlüssel aus scrypt) und die Geheimnisse in der Datenbank der Control Plane (AES-256-GCM, Schlüssel je Zweck, siehe unten). Im Klartext auf der Platte liegen damit: Dateien und Datenbanken der Kunden in den Zellen, die Umgebungsvariablen der Container-Dienste in der Incus-Datenbank (R-34), Aufzeichnungen des System-Terminals (R-16), Schlüssel unter `/etc/opennexus*`. Wer die Platte (oder ein Abbild beim Anbieter) bekommt, liest das.

**Optionen für den Betreiber**, vor der Installation zu entscheiden (nachträglich nur mit Umzug der Daten):

| Weg | Was | Entsperren nach einem Neustart | Hinweise |
|---|---|---|---|
| LUKS2 unter allem (empfohlen bei eigenem Blech) | `cryptsetup luksFormat --type luks2 --pbkdf argon2id --cipher aes-xts-plain64 --key-size 512` auf der Daten- oder Systempartition, darauf das Dateisystem bzw. der Incus-Pool | Passphrase an der Konsole, Dropbear-SSH in der Initramfs (`dropbear-initramfs`), oder TPM2 (`systemd-cryptenroll --tpm2-device=auto --tpm2-pcrs=7`) | schützt gegen Plattendiebstahl und Abbilder; nicht gegen jemanden mit Root auf dem laufenden Host. Vor dem Pflicht-Neustart die Modulsperre prüfen: `af_alg`/`algif_*` sind gesperrt (BC-43), LUKS2 mit Standard-Chiffre braucht sie nicht, `cryptsetup open --test-passphrase` vorher ausprobieren |
| ZFS-Verschlüsselung für den Zellen-Pool | `zpool create -O encryption=aes-256-gcm -O keyformat=passphrase -O keylocation=prompt …`, dann `incus storage create … zfs source=<pool>` | `zfs load-key -a` vor dem Start von Incus | betrifft nur die Zellen, nicht `/etc`, `/var/lib/incus/database` (R-34) und die Control-Plane-Schlüssel |
| Anbieter-Verschlüsselung (VPS) | beim Anbieter einschalten | – | schützt nur gegen den Weg „ausgemusterte Platte“, nicht gegen den Anbieter |

Ein Host, der nach einem Neustart auf eine Passphrase wartet, startet Zellen und Panel erst danach: bei VPS ohne Konsole TPM2 oder Dropbear wählen. Die Entscheidung (E-6) trifft der Betreiber; OpenNexus prüft sie nicht und meldet nichts.

## Schlüssel der Control Plane: einer je Zweck (HP-07)

`install-panel.sh keygen` legt unter `/etc/opennexus-cp/keyring/` je Zweck eine Datei an (`secrets`, `reauth`, `signed-links`, `sso`, `csrf`; Zeilen `<kid> <Base64 von 32 Zufallsbytes>`, die erste ist aktiv, Modus 0400). Mit `NEXUS_KEYRING_DIR` in `panel.env` (setzt `install-panel.sh install|ensure-env`) nimmt die Control Plane diese Schlüssel statt der aus `APP_SECRET` abgeleiteten. Gespeicherte Geheimnisse tragen dann Schlüssel-ID und zugehörige Daten (`v2.<kid>.…`); ältere bleiben lesbar und werden mit `nexus-console nexus:secrets:rewrap` (idempotent, `--dry-run` zählt nur) auf den aktiven Schlüssel umgeschlüsselt – `install`/`ensure-env` tun das selbst.

- **Bestehender Host:** `sudo bash scripts/install-panel.sh keygen`, dann `sudo bash scripts/install-panel.sh ensure-env`. Folge: laufende Sitzungen bleiben, Bestätigungen (Reauth, 5 min) und Kurzadressen (60 s) verfallen einmal; der SSO-Signierschlüssel wechselt (neue `kid` im JWKS, Portale laden es neu).
- **Tauschen:** `sudo bash scripts/install-panel.sh rotate-key <zweck>` (neuer aktiver Schlüssel, ältere bleiben lesbar; bei `secrets` folgt `nexus:secrets:rewrap`). Einen alten Schlüssel erst aus der Datei löschen, wenn `nexus:secrets:rewrap --dry-run` 0 meldet.
- **Sichern:** den Ordner `keyring` wie `audit.key` außerhalb des Servers; ohne `secrets.keys` sind die gespeicherten Geheimnisse verloren.

## Autostart: was nach einem Neustart von selbst kommt

| Ebene | Wie |
|---|---|
| Host | `incus.socket`, `incus.service`, `incus-startup.service`, `opennexus-host-firewall`, `opennexus-cell-firewall` (vor Incus), `nexus-relay` (und nur im Tunnel-Modus `cloudflared`) sind **enabled**. |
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

## Worker anschließen (`--join`)

Ein zweiter Server wird als **Worker** eingerichtet: kein Panel, kein Relay, kein `cloudflared`, keine Domain. Er lauscht nur auf **7701/TCP** (TLS 1.3, nur `X25519MLKEM768`), und diese Firewall-Regel lässt **nur den Hauptserver** durch. Ablauf und Hintergründe: [Server verbinden](../handbuch/admin/server-verbinden.md), [ADR-0029](../decisions/adr-0029-multi-node-sicher.md).

1. Im Panel unter **Server verbinden** die Beitrittsdatei erzeugen und auf den neuen Server bringen (`chmod 600`). Das Token steht nur in dieser Datei.
2. Trockenlauf (zeigt den Plan, ändert nichts; prüft die Datei vorab):

   ```bash
   sudo bash install.sh --join /root/opennexus-join --dry-run
   ```

3. Echter Lauf:

   ```bash
   sudo bash install.sh --join /root/opennexus-join
   ```

   Der Installer bricht **vor jeder Änderung** ab, wenn die Datei kein reguläres Stück Datei ist (Link), größer als 16 KiB, nicht `nxjoin1.…`, nicht Version 1, abgelaufen oder ohne gültige Adresse (`IP:7701`) ist. Dann lädt und prüft er das Release wie sonst, richtet den Worker ein (`host-setup.sh --worker --worker-from <Adresse des Hauptservers>`), wendet die Datei an (`nexusd join --file`, ohne Netzverbindung) und startet nexusd erst dann.
4. **Fingerabdruck notieren:** Am Ende steht der Fingerabdruck dieses Servers groß auf dem Schirm. Vergleichen Sie ihn im Panel, bevor Sie aufnehmen.
5. Datei löschen (`shred -u /root/opennexus-join`); das Token wird beim Anwenden aus ihr entfernt, die Schlüssel bleiben.
6. Port 7701 in der Firewall des Anbieters nur für den Hauptserver öffnen.

Ein Worker hat keine Zugangsdaten zum Hauptserver und keine Ausgangsregel dorthin. Zerstörende Aktionen auf ihm brauchen einen eigenen Genehmiger (`sudo opennexus approver add …`). Schlüsseltausch (`opennexus node rekey`) und Adressänderung des Hauptservers (`opennexus node panel-address`) sind gebaut (ADR-0029 Phase 3) und wie der ganze Mehrknotenbetrieb bis zur Abnahme gesperrt.

## Fehlersuche

| Meldung | Ursache |
|---|---|
| „kein eingebetteter Release-Schlüssel“ | `RELEASE_PUBKEY` in `install.sh` ist leer (Platzhalter). |
| „SIGNATUR UNGÜLTIG“ | `SHA256SUMS` stammt nicht vom Schlüssel in `install.sh` (falscher Schlüssel, falsches Release, manipuliert). |
| „PRÜFSUMME STIMMT NICHT“ | Datei beschädigt oder ausgetauscht. |
| „nur Debian 13“ / „Container“ | Der Installer läuft nur auf Debian 13 in einer VM oder auf Hardware. |
| „Dieses Release enthält keinen signierten Edge-Caddy“ | Das Release stammt aus der Zeit vor der Aufnahme des Edge-Caddys (HP-01) oder wurde mit `--skip-edge` gebaut: ein neueres Release verwenden. Kein Rückfall auf Debians Caddy. |
| „cloudflared ist eingerichtet (Tunnel)“ bei `host-setup.sh` | Der Host hat einen Tunnel: mit `--ingress tunnel` erneut ausführen (siehe Umstieg). |
| Panel antwortet nicht | `incus exec p-panel -- journalctl -u php8.4-fpm -u caddy -u opennexus-worker -n 50`; `sudo opennexus-status`. |

## Veröffentlichen (nur für die Herausgeber eines Releases)

1. Schlüssel erzeugen, in `scripts/install.sh` eintragen, GitHub-Secrets setzen: [release-signieren.md](release-signieren.md).
2. `GH_ORG`/`GH_REPO` oben in `scripts/install.sh` sind gesetzt (`PROXCLOUT`/`Open-Nexus`) und bestimmen die Standard-Release-Adresse `https://github.com/PROXCLOUT/Open-Nexus/releases/latest/download` sowie `RELEASE_BASE` im Installationsvermerk. Nur wer ein eigenes Repository (Fork) veröffentlicht, ändert die beiden Werte dort.
3. Tag pushen (`git tag v1.2.0 && git push origin v1.2.0`): `.github/workflows/release.yml` baut mit `scripts/build-release.sh` und hängt `dist/` an das GitHub-Release. Dazu gehört der **Edge-Caddy** (`opennexus-edge-caddy-<version>-linux-amd64` mit `.entry.json` und `.entry.json.sig`, gebaut mit der Go-Version aus `components/edge-caddy/pins.json`, mehrere GB RAM; der Eintrag wird beim Signieren neu erzeugt und mit dem Store-Schlüssel signiert). Ohne ihn ist das Release nicht installierbar; `--skip-edge` gibt es nur zum Testen.
4. **Eigener Webserver:** den Inhalt von `dist/` unverändert in ein Verzeichnis legen (`https://dl.example.com/opennexus/`) und `OPENNEXUS_RELEASE_URL=https://dl.example.com/opennexus` bzw. die `<url>` im Befehl verwenden. Alle Dateien müssen zusammen liegen (die Signatur deckt sie über `SHA256SUMS` ab).

---

## Sonderfälle

Die folgenden Abschnitte betreffen nur bestimmte Server. Der Normalfall oben braucht keinen davon.

### Cloudflare Tunnel (nur auf ausdrücklichen Wunsch)

Mit `--ingress tunnel` endet TLS bei Cloudflare (R-18); `cloudflared` samt apt-Quelle, Benutzer und nft-Regeln wird nur dann eingerichtet. **Tunnel-Token sicher übergeben:**

```bash
install -m 600 /dev/null /root/tunnel.token && nano /root/tunnel.token    # Token einfügen, speichern
sudo bash install.sh --domain example.com --email admin@example.com --tunnel-token-file /root/tunnel.token --yes
shred -u /root/tunnel.token                                              # danach löschen
```

Der Installer ruft damit `ingress.tunnel.set` (Ursprung `http://127.0.0.1:18080`) bei nexusd auf; im Cloudflare-Dashboard legen Sie unter *Public Hostnames* `panel.<domain>` auf `http://127.0.0.1:18080`.

### Umstieg: bestehender Tunnel-Host (HP-02)

Ein Host, auf dem `cloudflared` läuft, wird **nie still umgebaut**:

1. **Weiter mit Tunnel:** den Installer/`host-setup.sh` künftig mit `--ingress tunnel` aufrufen (`sudo bash install.sh --domain <d> --ingress tunnel --yes`). Alles bleibt wie bisher (Quelle, Benutzer, Firewall-Regeln, Dienst, Token).
2. **Ohne `--ingress tunnel`** bricht `host-setup.sh` auf einem Host mit `/etc/cloudflared/token` oder aktivem `cloudflared.service` mit einer klaren Meldung ab (im `--dry-run` nur Warnung); es wird nichts entfernt.
3. **Auf Direktbetrieb umstellen:** DNS auf die öffentliche IP, Anbieter-Firewall (80/443/Panel-Port) öffnen, Panel auf Direktbetrieb umschalten (Einstellungen > Ingress bzw. `install-panel.sh --ingress direct`), dann bewusst `systemctl disable --now cloudflared`, `rm /etc/cloudflared/token`, optional `apt purge cloudflared` und die Quelle `/etc/apt/sources.list.d/cloudflared.list` samt `/etc/apt/preferences.d/cloudflare` entfernen. `host-setup.sh` lässt die nft-Regeln des Benutzers `cloudflared` im Direktbetrieb weg.
4. In diesem Modus gibt es `ingress.tunnel.*` praktisch nicht mehr: der Dienst fehlt, die Operation scheitert beim Schreiben des Tokens (`backend.error`).

Reihenfolge beim Update eines bestehenden Hosts: neues Release einspielen, `nexusd` mit `--edge-caddy-binary` neu starten (der Installer tut das), eine **schon eingerichtete Edge-Zelle** (die noch Debians `/usr/bin/caddy` 2.6 ohne Cloudflare-DNS, Coraza-WAF und hybriden Schlüsselaustausch betreibt) wird bei der nächsten Bereitstellung (`platform.cell.ensure {role: edge}`) oder dem nächsten ACME-/DNS-01-Aufruf (`edge.acme.set`, `edge.acme.dns01.set`) auf den signierten Caddy umgestellt, und jedes spätere Release mit einem neuen Edge-Caddy aktualisiert sie ebenso. nexusd vergleicht dazu den SHA-256 von `/usr/local/bin/caddy` in `p-edge` mit dem signierten Eintrag: gleich = nichts passiert, kein Neustart. Sonst prüft nexusd die Signatur, legt die Datei unter einem Zwischennamen ab und benennt sie um, kopiert Speicher (`/var/lib/caddy/.local/share/caddy` nach `/var/lib/caddy/caddy`: ACME-Konto, ausgestellte Zertifikate, auch das Panel-Zertifikat) und die gespeicherte Konfiguration (`.config/caddy` nach `/var/lib/caddy-config/caddy`) und stellt die Einheit auf den Edge-Caddy um (der alte Drop-in `10-opennexus.conf` entfällt, die Umgebungsdatei `/etc/opennexus/caddy.env` mit den Geheimnissen bleibt unberührt). Danach Neustart von Caddy; Journal-Zeile `edge caddy upgraded`. Antwortet Caddy danach nicht, stellt nexusd Einheit, Drop-in und Binärdatei wieder her und startet den alten Caddy neu (Fehler `backend.error`, „previous Caddy restored“). Die Kopien der alten Daten bleiben als Rückfallebene liegen. **Auf einem echten Host noch nicht gemessen** (Mock-Tests).

### Incus: Debian (Standard) oder Zabbly (Opt-in)

`host-setup.sh` installiert standardmäßig **Debians Incus 6.0.4**. Container-Workloads aus OCI-Images ([ADR-0028](../decisions/adr-0028-container-workloads.md)) brauchen ein neueres Incus; dafür gibt es die **ausdrückliche Option `--incus-source zabbly`**. Sie wird nie automatisch gewählt und gilt nur für Hosts, die Sie bewusst umstellen.

Was `--incus-source zabbly` tut (`pkgs.zabbly.com/incus/lts-7.0`, Suite = `trixie`):

- **LTS-Kanal, keine laufende Version:** der Kanal ist die Konstante `ZABBLY_CHANNEL="lts-7.0"`. Der laufende Kanal `stable` ist nicht wählbar (das Skript prüft `lts-X.Y` und bricht sonst ab).
- **Exakte Version:** `ZABBLY_INCUS_VERSION` (aktuell `1:7.0.2-debian13-202611302340`) wird installiert und per apt-Pin auf Priorität 1001 festgehalten. **Es gibt keine automatischen Incus-Aktualisierungen**: ein `apt upgrade` ändert nichts. Eine neue Version ist eine bewusste, vorher auf einer Wegwerf-VM geprobte Änderung dieser Konstante. Stand der Version: am 2026-12-04 aus dem Packages-Index der Quelle gelesen, **unverifiziert** bis zur Phase-0-Probe.
- **Nur drei Pakete aus Zabbly:** `incus`, `incus-base`, `incus-client` (alles andere, was sie brauchen, etwa `libseccomp2`, kommt aus Debian). `/etc/apt/preferences.d/zabbly-incus` setzt diese drei in der geprüften Version auf 1001, alles andere aus Zabbly (auch `incus-extra`, `incus-ui-canonical`, andere Versionen) auf -1 und `incus*` aus Debian auf -1. `incus-ui-canonical` wird nicht installiert.
- **Schlüssel gepinnt:** `key.asc` (nur https) wird bei jedem Lauf gegen den Fingerabdruck `4EFC 5906 96CB 15B8 7C73 A3AD 82CC 8797 C838 DCFD` geprüft (Quelle: README von github.com/zabbly/incus); der Schlüssel liegt in `/usr/share/keyrings/zabbly-incus.asc`, die Quelle verweist per `Signed-By` nur darauf.
- **Prüfungen nach der Installation (sonst Abbruch):** installierte Version == Pin; `incus.service` und `incus-startup.service` existieren und die OpenNexus-Drop-ins (`10-opennexus.conf`, Zellen-Firewall vor Incus) wirken; der Daemon antwortet; `incus query /1.0` meldet die API-Erweiterung `instance_oci` (Incus 7.0.2 hat keine Digest-Erweiterung; der Start per `repo@sha256:…` funktioniert trotzdem, auf Incus 7.0.2 gemessen; OCI-Unterstützung wird daran erkannt, nicht an der Versionsnummer; `incus --version` ≥ 6.17 ist nur die Zweitprüfung).

#### Bestehender Host mit Instanzen

Der Wechsel ist eine **Aktualisierung an Ort und Stelle** (`/var/lib/incus` bleibt, keine Neu-Initialisierung), aber **ohne Rückweg**: ein Downgrade der Incus-Datenbank wird nicht unterstützt, und `--incus-source debian` wird auf einem Zabbly-Host verweigert.

- **Hosts mit Echtdaten-Marke** (`/var/lib/opennexus/real-data` oder `/etc/opennexus/production`, dieselbe Prüfung wie bei `--dev-redeploy`): der Wechsel wird **immer verweigert**, auch mit `--allow-incus-upgrade`.
- **Andere Hosts mit Instanzen:** nur mit `--allow-incus-upgrade`; ohne die Option bricht das Skript vor jeder Änderung ab (auch im Trockenlauf).
- Vorher: Sicherung von `/var/lib/incus` (Snapshot/Kopie) und `incus admin sql global .dump`. Das Skript legt den SQL-Auszug zusätzlich unter `/root/incus-sql-vor-umstieg-<zeit>.sql` ab (0600) und bricht ab, wenn er scheitert. Kopie ausserhalb des Hosts aufbewahren.
- Probe vor jedem echten Wechsel: `sudo bash scripts/spike/incus-migration-rehearsal.sh --throwaway-vm` auf einer frischen Wegwerf-VM (Debian-Incus 6.0.4, Instanzen jedes Typs, Wechsel mit der Logik von `host-setup.sh`, Bericht zu Überleben der Instanzen, Einheitennamen, AppArmor, lxcfs). Phase-0-Nachweise zur Sicherheit von OCI-Containern: `scripts/spike/oci-spike.sh`.
- **Ausnahme Test-Host mit VM-Snapshot:** Kann keine Wegwerf-VM angelegt werden (z. B. VirtualBox ohne verschachtelte Virtualisierung), laufen beide Skripte mit `--on-this-host-with-vm-snapshot` auch auf einem OpenNexus-**Test**-Host – nur nachdem ein Snapshot der ganzen VM im Hypervisor angelegt wurde, und erst nach Eingabe des Hostnamens im Terminal. Die Umstiegsprobe ist dann der echte Umstieg dieses Hosts (Rückweg nur über den Snapshot); bestehende Instanzen werden nicht angefasst, nur vorher/nachher verglichen. Hosts mit Echtdaten-Marke (`/var/lib/opennexus/real-data`, `/etc/opennexus/production`) werden immer verweigert. Danach braucht jeder `host-setup.sh`-Lauf `--incus-source zabbly`.

Ein zweiter Lauf ändert nichts, wenn Zabbly schon richtig eingerichtet ist (Schlüssel, Quelle, Pin, Version). Rückbau: `host-uninstall.sh --remove-packages` entfernt auch die Zabbly-Quelle, den Pin und den Schlüssel.

### Kernelmodule: seltene Protokolle sind gesperrt

`host-setup.sh` schreibt `/etc/modprobe.d/opennexus-blocklist.conf` (BC-30, Entscheidung des Betreibers 2026-12-06). Der Kernel lädt das Modul einer Socket-Familie oder eines Protokolls beim ersten `socket()`-Aufruf selbst nach, ohne Capability; die Seccomp-Sperre von nexusd deckt das für 32-Bit-Programme nicht ab (siehe [Prüfbericht](../security/reviews/2026-12-pruefpunkt-b-c-container.md), BC-30). Darum gilt hostseitig für jede ABI und jede Zelle: **was ein Hosting-Host nie braucht, lässt sich nicht mehr nachladen.**

- **Form:** `install <modul> /bin/false` (nicht nur `blacklist`: das hielte nur Alias-Ladevorgänge auf, ein ausdrückliches `modprobe <modul>` ginge durch). Jedes Modul steht einzeln, auch abhängige.
- **Gesperrt:** `af_alg`/`algif_*` (AF_ALG), **vsock und seine Transporte (immer)**, RDS, TIPC, SCTP, DCCP, L2TP, X.25, AX.25/NET/ROM/ROSE, AppleTalk, IPX, `llc2` (AF_LLC), PPPoE/PPTP/`pppox`, ATM, CAN, PHONET, IEEE 802.15.4, CAIF, NFC, KCM, SMC, RXRPC, QRTR, MCTP, Bluetooth. **Die Liste steht in einer Datei:** `components/nexusd/internal/modblock/blocklist.txt` (Gruppen `core`, `af_alg`, `vsock`). `host-setup.sh` schreibt daraus die Sperrdatei, nexusd prüft aus derselben (eingebetteten) Datei; es gibt keine zweite Liste.
- **Nie gesperrt**, weil Incus, nftables, WireGuard, Bridge, overlay, btrfs/zfs, veth, tun, Mail und DNS sie brauchen: `bridge`, `llc` und `stp` (die Bridge hängt an `llc`; gesperrt ist nur `llc2`), `veth`, `tun`, `overlay`, `btrfs`, `zfs`, `nf_*`/`nft_*`/`xt_*`, `nfnetlink`, `br_netfilter`, `wireguard`, `vxlan`, `af_packet`, `af_key`/`xfrm_*` (IPsec-Gateways), `fuse`, `loop`.
- **vsock wird immer gesperrt (BC-40, Entscheidung des Betreibers 2026-12-06).** Es gibt keine automatische Ausnahme mehr, auch nicht auf einer VM mit virtio-vsock-Gerät: vsock kennt keine Netz-Namespaces, ein Container erreichte damit den Hypervisor und lauschende vsock-Dienste des Hosts an nftables vorbei. Vor dem ersten Lauf auf einer VM prüfen, ob etwas vsock nutzt: `ss --vsock -ln`, `systemctl list-sockets | grep -i vsock`. **Ausdrücklicher Opt-out** für einen Host, der den Hypervisor-Kanal wirklich braucht: `host-setup.sh ... --allow-vsock`. Das ist eine bewusste Betreiber-Entscheidung (Eintrag in der Risikoliste R-38 mit Datum): die Option trägt `vsock` in `/etc/opennexus/kmod-exceptions` ein, lässt die vsock-Gruppe aus der Sperrdatei weg, und die Basisprüfung `kernel.modules_blocked` bleibt grün, **nennt die Ausnahme aber sichtbar** (`EXCEPTION recorded by the operator, group not blocked: vsock`). Ohne die Option sperrt jeder Lauf vsock und nimmt die Ausnahme wieder zurück.
- **Initramfs:** `update-initramfs` kopiert `modprobe.d` in die Initramfs. `host-setup.sh` führt nach einer geänderten Sperrdatei `update-initramfs -u` aus, wenn initramfs-tools vorhanden ist (nur im echten Lauf, nicht im `--dry-run`). Wer die Datei von Hand ändert, muss das selbst tun.
- **Pflichtschritt Neustart (BC-39):** `install … /bin/false` hält nur das Nachladen auf. Was beim Lauf schon geladen ist (auf einem Host, auf dem die Spike-Probe lief, z. B. `af_alg`), bleibt bis zum **Neustart** (oder `rmmod`). Bis dahin ist die Basisprüfung `kernel.modules_blocked` rot und **nexusd verweigert Dienste aus Images** (`host.modules_not_blocked`, 409; laufende Dienste bleiben). Die Prüfung ist rot, wenn ein Modul der Liste (a) in der Sperrdatei fehlt, (b) in `/proc/modules` steht oder (c) in `/lib/modules/$(uname -r)/modules.builtin` steht (fest eingebaut, nicht sperrbar), oder wenn eine Quelle nicht lesbar ist.
- **Idempotent, im `--dry-run` sichtbar** (`wuerde schreiben: /etc/modprobe.d/opennexus-blocklist.conf`), `host-uninstall.sh` entfernt die Datei und `/etc/opennexus`.
- **Prüfen nach dem Neustart:** `modprobe -n -v af_alg` zeigt `install /bin/false`; `grep -E 'vsock|af_alg|algif' /proc/modules` bleibt leer; `node.baseline` (Sicherheitszentrale) zeigt `kernel.modules_blocked` grün; danach die Probe (`scripts/spike/oci-reduction-probe.sh`, Zusammenfassung „F2“: `i386-alg`, `i386-alg359`, `i386-vsock`, `i386-vsock359` = 97).
- **Einzelnes Modul wieder erlauben:** nicht in der Sperrdatei (die schreibt der nächste Lauf zurück und nexusd prüft die ganze Liste), sondern nur über die Ausnahmen (`--allow-vsock`, `--force-af-alg` weglassen) oder durch eine begründete Änderung von `blocklist.txt` im Quelltext.
- **Folgen:** SCTP-Dienste in Zellen (Telefonie) laufen auf diesem Host nicht.

### Host mit verschlüsselter Platte (LUKS, BC-43)

`af_alg`/`algif_*` nutzen auch Programme des Hosts (je nach Bauart `cryptsetup`/LUKS-Schlüsselplätze, strongSwan `af-alg`, `iwd`), und die Initramfs übernimmt `modprobe.d`. Das Skript erkennt LUKS/dm-crypt (`/etc/crypttab`-Einträge, `lsblk` mit Typ `crypt`, `dmsetup ls --target crypt`); dann **warnt es deutlich und sperrt `af_alg`/`algif_*` nicht** (Eintrag `af_alg` in `kmod-exceptions`, in der Basisprüfung sichtbar). Folge: für 32-Bit-Programme in Containern bleibt AF_ALG erreichbar (R-38). Trotzdem sperren: `--force-af-alg`, vorher auf einer Kopie oder mit Konsolenzugang den Neustart proben (Test-Öffnen bei gesperrtem Modul). **Rückweg** (Host bootet nicht mehr): Rettungssystem oder Konsole, `/etc/modprobe.d/opennexus-blocklist.conf` entfernen, `update-initramfs -u`, Neustart; danach `host-setup.sh` ohne `--force-af-alg` laufen lassen.

Siehe auch: [hetzner.md](hetzner.md) (Server, Volume, Firewall), [entwicklungs-host.md](entwicklungs-host.md), [umstieg-dev-auf-produktion.md](umstieg-dev-auf-produktion.md) (Test-VM mit Dev-Stack).
