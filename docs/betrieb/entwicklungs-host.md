# Entwicklungs-Host (Debian 13): echte Websites mit OpenNexus OS

Diese Anleitung richtet **eine** Debian-13-Maschine als Testserver ein: nexusd mit dem Incus-Backend, Zellen als Incus-Systemcontainer, Caddy in einer Edge-Zelle, Domains über einen **Cloudflare Tunnel**. Sie ist ausdrücklich für Entwicklung und Test, nicht für Produktion (siehe „Sicherheit“).

> **Stand:** Das Incus-Backend wurde ohne Root-Zugriff und ohne laufendes Incus geschrieben. Anfrageformen, Firewall-Skript und Abläufe sind gegen einen Mock der Incus-API getestet; **der erste Lauf auf dem echten Host ist die Abnahme.** Rechne mit Nacharbeit (Abschnitt „Fehlersuche“).

## Was das Setup installiert

`scripts/host-setup.sh` installiert **nur**:

| Was | Woher | Zweck |
|---|---|---|
| `incus` | Debian 13 | Zellen (Systemcontainer), Speicherpool, Bruecke |
| `nftables` | Debian 13 | Host-Firewall; nexusd pflegt Zellen-Regeln |
| `btrfs-progs` | Debian 13 | Loop-Pool (wenn kein ZFS) |
| `cloudflared` | **Cloudflares apt-Repo (Drittquelle)** | ausgehender Tunnel |
| `nexusd` + systemd-Dienst | dieses Repo | privilegierter Host-Agent (läuft als root) |

Dazu: Gruppe `opennexus`, Benutzer `cloudflared`, Pool, Bruecke `nexusbr0` (10.77.0.1/24, nur IPv4, NAT), Firewall-Tabelle `inet opennexus_host`.

**Nicht auf dem Host:** PHP, Node.js, Caddy, PowerDNS, Postfix, Dovecot. Sie laufen in Zellen; nexusd installiert sie dort bei Bedarf (`apt` in der Zelle). Der Host bleibt klein.

**Drittquelle Cloudflare:** `pkg.cloudflare.com` ist nicht Debian. Der Paketschlüssel wird mit gepinntem Fingerabdruck geprüft (`CLOUDFLARE_KEY_FPR` im Skript, am 2026-11-23 aus dem Schlüssel gelesen: `CC94B39C77AE7342A68B89628A682D308D4E5E73`, „CloudFlare Software Packaging 2025“). **Prüfe ihn vor dem ersten Lauf gegen die Cloudflare-Dokumentation**; bei Abweichung bricht das Skript ab.

**Speicherpool:** ZFS nur, wenn das Modul sich schon laden lässt (`modprobe zfs`) oder du `--pool-driver zfs` erzwingst (DKMS-Build aus `contrib`, braucht Kernel-Header). Sonst eine **btrfs-Loop-Datei** `/var/lib/opennexus/pool.img` (Standard 20 GB, `--pool-size`), per fstab eingehängt. Das Skript nennt die Wahl (`>>> Gewaehlt: ...`).

## Ausführen

```bash
(cd components/nexusd && make build)                    # Binary bauen (Go, PATH=$HOME/.local/bin:$PATH)
(cd components/nexusd && bin/nexusd keygen --out .dev)  # nur falls du noch keinen Control-Plane-Schluessel hast

sudo bash scripts/host-setup.sh --dry-run --trust-key components/nexusd/.dev/nexusd-client.pub   # erst ansehen
sudo bash scripts/host-setup.sh           --trust-key components/nexusd/.dev/nexusd-client.pub   # dann ausfuehren
```

Wichtige Optionen: `--pool-size <GB>`, `--pool-driver auto|zfs|btrfs`, `--bridge-addr`, `--allow-tcp <port>` (wiederholbar), `--ssh-gateway-port <p>` (Standard 2222, vorbereitet), `--dev-redeploy`.

**`--trust-key`** ist der **öffentliche** Schlüssel, mit dem die Control Plane ihre Anfragen an nexusd signiert (PEM, Ed25519). Ein privater Schlüssel wird abgelehnt.

Die Firewall sperrt **eingehend** alles außer Antworten, Loopback, ICMP, DHCP, **SSH (22)**, den Optionen oben und DNS/DHCP von der Zellenbruecke. 22 bleibt absichtlich offen, damit du dich auf einer entfernten VM nicht aussperrst. Web (80/443) muss **nicht** offen sein: der Tunnel verbindet ausgehend.

Der Lauf ist idempotent. Der Benutzer, der `sudo` aufgerufen hat, kommt in die Gruppe `opennexus` (**nicht** in `incus-admin`) und muss sich neu anmelden. Prüfen: `curl -s http://127.0.0.1:7710/v1/health` → `{"ok":true}`.

## Control Plane verbinden

nexusd lauscht auf `/run/nexusd/nexusd.sock` (Gruppe `opennexus`, Modus 0660) und auf `127.0.0.1:7710` (einstellbar mit `--nexusd-port`; 7701 bleibt dem simulierten Dev-Stack). Die Control Plane auf dem Host nimmt eines von beiden, z. B. `NEXUSD_URL=http://127.0.0.1:7710`, und signiert mit dem privaten Schlüssel zum `--trust-key` (Vertrag: `contracts/nexusd-ops.md`, Abschnitt Anfrage). Läuft die Control Plane auf einer anderen Maschine (Entwicklungsrechner), tunnele den Port per `ssh -L 7710:127.0.0.1:7710 <host>`; nexusd selbst öffnet 7710 nie nach außen.

## Neues nexusd einspielen (Entwicklung)

Mit `--dev-redeploy` installiert das Setup `/usr/local/sbin/opennexus-dev-redeploy` und eine sudoers-Datei, die **nur diesen einen Befehl** ohne Passwort für den Setup-Benutzer erlaubt:

```bash
(cd components/nexusd && make build) && sudo opennexus-dev-redeploy
```

> **Warnung:** Der Befehl kopiert ein Binary aus deinem (benutzerbeschreibbaren) Repo und startet es als root. Wer ihn ausführen darf, hat damit **faktisch root**. Das ist eine Bequemlichkeit für diese Test-VM und darf **nie** in einer Produktionsumgebung existieren. Ohne `--dev-redeploy` gibt es weder Skript noch sudoers-Eintrag; manuell: `sudo install -m 0755 components/nexusd/bin/nexusd /usr/local/libexec/opennexus/nexusd && sudo systemctl restart nexusd`.

## Die erste Website

Alle Schritte laufen als signierte Operationen (die Control Plane macht das; zum Ausprobieren ohne Oberfläche tut es ein kleines Signierskript gegen `127.0.0.1:7710`).

1. **Edge-Zelle anlegen:** `platform.cell.ensure {role:"edge", version:"1.0.0", image:{digest:"sha256:…"}}`. nexusd importiert `images:debian/13` einmal, **merkt sich den Fingerabdruck** (`/var/lib/opennexus/nexusd/incus-images.json`), legt `p-edge` an, installiert Caddy aus den Debian-Paketen und konfiguriert es (Admin-API nur über einen Unix-Socket auf dem Host). Das dauert beim ersten Mal einige Minuten (Image, `apt`). Der `digest` wird im Entwicklungs-Host nur aufgezeichnet, nicht gegen einen Store geprüft.
2. **Projektzelle:** `cell.create {name:"c-<ulid>", isolation:"standard", limits:{…}}`.
3. **Website deployen:** `workload.deploy {cell, service:"s-<ulid>", kind:"website", runtime:"static"|"php", source:{git,ref}|null, …}`. Beim ersten Deploy richtet nexusd die Zelle ein (Benutzer `project`, `git`, Caddy, bei PHP `php-fpm` aus Debian). Ohne `source` entsteht eine Platzhalterseite. Der Deploy wird erst nach bestandener Gesundheitsprüfung wirksam; sonst Rückfall (`outcome: rolled_back`).
   Node.js: `kind:"app"`, `runtime:"auto"`, `source`, `port` — nexusd erkennt `package.json`, führt `npm ci --ignore-scripts` aus und startet `npm start` als Systemdienst mit `PORT=<port>`. Einen freien Startbefehl gibt es nicht (Vertrag: Argumentlisten über `runtime.install`, noch nicht umgesetzt).
4. **Route:** `route.set {host, cell, service, port}` (Website: Port 80, App: der Deploy-Port). Caddy in `p-edge` leitet nach Host-Header an `<Zellenadresse>:<port>`.
5. **Dateien:** `files.list|read|write|…` arbeiten in `/srv/project` der Zelle (Website: `/srv/project/www`).

## Domain über den Cloudflare Tunnel

Hinter einem Tunnel gibt es **kein** Let's-Encrypt-HTTP-01 (kein öffentlicher Port 80). TLS-Matrix:

| Eingang | TLS | Stand |
|---|---|---|
| **Tunnel** (dieser Host) | endet bei Cloudflare (deren Zertifikat; optional Cloudflare-Origin-CA für „Full (strict)“). Zwischen `cloudflared` und Edge-Zelle: HTTP über Loopback | umgesetzt (`Route.tls = active`, sobald ein Token installiert ist) |
| Direkt (öffentliche IP) | Let's Encrypt HTTP-01/TLS-ALPN in der Edge-Zelle | **nicht** umgesetzt (`edge.*`-Operationen fehlen) |
| DNS-01 über Cloudflare | braucht ein Caddy mit Cloudflare-DNS-Modul (Debians Paket hat es nicht; ein zentraler `xcaddy`-Build ist nicht Teil dieses Schritts) | offen |

Was **du** im Cloudflare-Konto tust (nie Tokens im Chat oder in Befehlszeilen nennen):

1. Im Cloudflare-Dashboard unter *Zero Trust → Networks → Tunnels* einen Tunnel **anlegen** (Connector-Typ „Cloudflared“). Das Dashboard zeigt einen Installationsbefehl mit **Token** — den Befehl **nicht** ausführen, das Token nur in die Control Plane eintragen (Einstellung „Ingress/Tunnel“; sie ruft `ingress.tunnel.set {enabled:true, tunnelToken, originUrl:"http://127.0.0.1:18080"}` auf). nexusd schreibt das Token nach `/etc/cloudflared/token` (0600), richtet die Weiterleitung `127.0.0.1:18080` → Edge-Zelle Port 80 ein und startet `cloudflared.service`. Das Token wird nie zurückgegeben oder protokolliert.
2. Im Tunnel unter *Public Hostnames* den Hostnamen (z. B. `www.beispiel.de`) auf **Service `http://127.0.0.1:18080`** legen (die Control Plane kann das später über die Cloudflare-API; bis dahin von Hand). Der DNS-Eintrag (CNAME auf den Tunnel) entsteht dabei automatisch, wenn die Domain bei Cloudflare liegt.
3. Prüfen: `ingress.tunnel.status` (`connected`, `connections > 0`) und `curl -I https://www.beispiel.de`.

(Alternative mit `cloudflared tunnel login/create` auf der Kommandozeile: das erzeugt ein lokal verwaltetes Tunnel-Zertifikat unter deinem Benutzer. Der Vertrag sieht den ferngesteuerten Tunnel mit Token vor; bleib dabei.)

## Fehlersuche

| Symptom | Prüfen |
|---|---|
| Setup bricht beim Fingerabdruck ab | Cloudflare hat den Schlüssel gewechselt? Fingerabdruck in der Cloudflare-Dokumentation prüfen, dann bewusst `CLOUDFLARE_KEY_FPR` anpassen |
| `incus storage create` schlägt fehl | `systemctl status incus`, `journalctl -u incus`; Loop-Mount: `findmnt /var/lib/opennexus/pool`; `btrfs subvolume list /var/lib/opennexus/pool` |
| nexusd startet nicht | `journalctl -u nexusd -e`; häufig: `--trusted-keys` leer/falsch, Incus-Socket fehlt (`ls /var/lib/incus/unix.socket`), `nft`-Fehler beim Wiederherstellen der Firewall |
| Zelle hat kein Netz / `apt` hängt | `nft list table inet opennexus` (Regeln der Zellen), `incus network show nexusbr0`, `sudo nft list table inet opennexus_host`; in der Zelle: `getent hosts deb.debian.org`; nexusd bricht nach 90 s mit „has no network“ ab |
| `platform.cell.ensure` meldet Caddy-Admin antwortet nicht | `incus exec p-edge -- systemctl status caddy`, `ls -l /run/nexusd/caddy-admin.sock` |
| Route gesetzt, Seite nicht erreichbar | `incus list`, `incus exec p-edge -- curl -s -H 'Host: <host>' http://127.0.0.1`; Zellen sind nur über die Edge erreichbar (Port-Isolation) |
| Tunnel `connecting` | `journalctl -u cloudflared`, Token vorhanden? `ls -l /etc/cloudflared/token` (0600, Besitzer cloudflared) |
| Deploy `rolled_back` | `workload.logs` der Zelle; Health-Check-Pfad und Port stimmen? |
| Image-Import schlägt fehl | Host erreicht `images.linuxcontainers.org`? Incus-Remote-Cache: `incus image list` |
| Ungewöhnliches Incus-Verhalten (VM-Zellen) | `hardened`/`dedicated` erzeugen virtuelle Maschinen (KVM nötig); auf der Test-VM meist nicht verfügbar → `standard` verwenden |

## Rückbau

```bash
sudo bash scripts/host-uninstall.sh --dry-run
sudo bash scripts/host-uninstall.sh                      # Dienste, Konfiguration, Firewall, sudoers, Gruppe
sudo bash scripts/host-uninstall.sh --purge-data --yes   # zusaetzlich ALLE Zellen, Bruecke, Pool, /var/lib/opennexus
sudo bash scripts/host-uninstall.sh --remove-packages    # zusaetzlich incus, cloudflared, Cloudflare-Quelle
```

## Sicherheit und bewusste Abweichungen (nur Entwicklung)

- **nexusd läuft als root.** Das ist der einzige privilegierte Prozess; er ist hart typisiert (kein Shell-Durchreichen). Zellen laufen als unprivilegierte Container mit **eigenem uid-Bereich je Zelle** (`security.idmap.isolated`).
- **Ausnahme vom „kein `os/exec`“ (N4):** das Paket `internal/hostexec` ist die **einzige** Stelle, die einen Prozess startet. Erlaubt sind nur `/usr/sbin/nft` (`-f -`, `-c -f -`, Tabelle `opennexus` anzeigen/löschen), `systemctl {start|stop|restart|enable|disable|is-active} cloudflared.service`, `systemctl daemon-reload` und `cloudflared --version`, mit festem Argumentvektor, fester Umgebung, ohne Shell; Regelskripte entstehen nur aus getypten Werten (IP-Adressen, Portzahlen, geprüfter Brückenname). Gründe: nftables hat ohne Netlink-Bibliothek keine Standardbibliothek-Schnittstelle, und für systemd-D-Bus (was der Vertrag für `cloudflared` nennt) fehlt ein D-Bus-Client. Der Build-Test (`internal/nosh`) lässt `os/exec` nur in `internal/hostexec/run.go` zu und prüft, dass dort genau ein Aufruf steht, dem die Allowlist-Prüfung vorausgeht. Eingabe an `nft` ist **Text** über stdin, nicht JSON (ohne Root nicht prüfbar; die Sicherheitsargumente sind gleich).
- **Host-Firewall:** eingehend zu außer 22 und den gewählten Ports. Zellen: Ausgang nur 80/443/DNS (plus `cell.egress.set`), **Port 25 für alle gesperrt außer `p-mail`**, private Netze und Verwaltungsnetz nie erreichbar, von außen wird nichts in die Bruecke weitergeleitet. Die zuletzt angewandten Zellenregeln liegen in `/var/lib/opennexus/nexusd/nft-opennexus.nft`; `nexusd.service` läuft **vor** `incus.service` und lädt sie, bevor Zellen automatisch starten. Fällt nexusd aus, bevor eine Zelle starten kann, laufen Zellen ohne diese Regeln.
- **Zellen untereinander:** Bruecken-Port-Isolation (Projektzellen erreichen nur nicht isolierte Ports, d. h. Plattformzellen), kein gemeinsames Netz.
- **Kein SSH-Zugang für Kunden auf dem Host**; Terminal, SSH-Gateway, DNS und Mail sind noch nicht umgesetzt.
- **Jeder, der in der Gruppe `opennexus` ist,** darf mit nexusd sprechen — Operationen verlangen aber eine Ed25519-Signatur der Control Plane. Die Gruppe schützt nur vor lokalen Fremden.
- **`--dev-redeploy`** = faktisch root für den Setup-Benutzer (siehe oben). Nie in Produktion.
- **Cloudflare-Token** nur in der Control Plane eingeben; nexusd legt es in `/etc/cloudflared/token` (0600) ab.
- **Image:** `images:debian/13` wird beim ersten Mal nach Fingerabdruck gemerkt (TOFU). Optional `--image-fingerprint` (Dienst-Option) für einen erwarteten Wert.
- **Vertrag/Umsetzung:** `platform.image_unverified` wird nicht erzwungen (kein signierter Store auf dem Entwicklungs-Host); `systemctl` statt D-Bus (siehe oben).

## Noch nicht umgesetzt (Stand dieses Schritts)

`terminal.open` (Incus-Exec-WebSocket, feste Argumentliste), SSH-Gateway (`p-ssh`, `ssh.user.*`, `ssh.gateway.set`), `files.download.prepare`, `platform.cell.ensure` für `dns` und `ssh` (`mail` legt nur die Zelle an), `node.ports.set`, `edge.*` (Zertifikate, ACME, Custom-Zertifikate), DNS, Mail, `runtime.*`, `package.*`, Datenbanken, `cell.clone`/Export/Import, Quarantäne, `node.baseline`. Diese Operationen antworten `backend.error` bzw. `op.invalid` (Operation unbekannt). `terminal.open` braucht einen eng gefassten, geprüften Test-Ausnahmefall für den Argumentvektor `["/bin/bash","-l"]`, weil der N4-Test Shell-Zeichenketten verbietet; das ist bewusst noch nicht gebaut.
