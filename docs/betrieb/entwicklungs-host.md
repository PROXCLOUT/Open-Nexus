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

**Image-Volume (OCI-Images, Compose):** `host-setup.sh` legt im Pool das Volume `opennexus-images` mit Größenlimit an und setzt `storage.images_volume`. nexusd entpackt Container-Images als root und lädt **nur** in ein Volume mit Quota (BC-06, Schutz vor Dekompressionsbomben); ohne diesen Schritt scheitert jeder Pull, also jeder Containerdienst und jeder Compose-Stack. `--images-volume-size <GB|auto>`: auto = 15 % des Pools, mindestens 10, höchstens 100 GB. Ein bestehendes Volume wächst nur, schrumpft nie; ohne Quota bekommt es eins. Zeigt `storage.images_volume` schon auf ein anderes Volume, bleibt es und die Ausgabe warnt, falls dort das Quota fehlt. `opennexus-status` prüft den Schlüssel und das Quota (rot: „Container-Images können nicht geladen werden“).

## Ausführen

```bash
(cd components/nexusd && make build)                    # Binary bauen (Go, PATH=$HOME/.local/bin:$PATH)
(cd components/nexusd && bin/nexusd keygen --out .dev)  # nur falls du noch keinen Control-Plane-Schluessel hast

sudo bash scripts/host-setup.sh --dry-run --trust-key <pub> --login-origin https://panel.example.com   # erst ansehen
sudo bash scripts/host-setup.sh           --trust-key <pub> --login-origin https://panel.example.com   # dann ausfuehren
```

`<pub>` ist der öffentliche Schlüssel der Control Plane. **Für echte Daten ein neues Schlüsselpaar außerhalb des Repo-Baums** (B-17): `bin/nexusd keygen --out /etc/opennexus-cp` (Besitzer: der eigene Systembenutzer der Control Plane, Datei `0600`), nicht den Dev-Schlüssel aus `components/nexusd/.dev/`. Zum Ausprobieren auf einer Wegwerf-VM genügt `components/nexusd/.dev/nexusd-client.pub`.

Wichtige Optionen: `--login-origin <url>` (**Pflicht**), `--pool-size <GB>`, `--images-volume-size <GB|auto>` (Quota des Image-Volumes, s. u.), `--pool-driver auto|zfs|btrfs`, `--bridge-addr`, `--allow-tcp <port>` (wiederholbar), `--ssh-gateway-port <p>` (Standard 2222, vorbereitet), `--replace-trust-key`, `--cloudflared-version <v>`, `--no-nexusd-tcp` (kein TCP-Listener, B-12), `--approval-listen`/`--approval-origin`/`--approval-tls-cert`/`--approval-tls-key` (Freigabeseite, B-04), `--expected-ports`, `--image-fingerprint <h>` (B-15), `--dev-redeploy` (nur Wegwerf-Host, siehe unten).

**`--trust-key`** ist der **öffentliche** Schlüssel, mit dem die Control Plane ihre Anfragen an nexusd signiert (PEM, Ed25519). Ein privater Schlüssel wird abgelehnt. Er liegt danach in `/var/lib/opennexus/nexusd/trusted-keys.pem` (für `host.keys.rotate` beschreibbar); ein zweiter Lauf **ersetzt eine vorhandene Datei nicht** (dafür `--replace-trust-key`). Die Genehmiger (`/etc/opennexus/approvers.json`) liegen dagegen unter `/etc`, wo nexusd nur lesen darf: nexusd kann seine eigenen Genehmiger nie ändern.

**`--login-origin`** ist die Herkunft, unter der sich Menschen an der Control Plane anmelden. Genehmiger-Passkeys (zweite Signatur) müssen eine **andere** Herkunft und `rpId` haben (ADR-0017); `nexusd approver add` lehnt sonst ab. Die Control Plane in `prod` braucht außerdem ein eigenes `APP_SECRET` (siehe Handbuch, Installation).

Die Firewall sperrt **eingehend** alles außer Antworten, Loopback, ICMP, **SSH (22)** und den Optionen oben (diese Ports gelten **nicht** für die Zellenbruecke: eine Zelle erreicht weder sshd noch die Dev-Oberfläche des Hosts). Von der Zellenbruecke sind nur DHCP und DNS erlaubt. 22 bleibt absichtlich offen, damit du dich auf einer entfernten VM nicht aussperrst. Web (80/443) muss **nicht** offen sein: der Tunnel verbindet ausgehend.

`cloudflared` kommt aus Cloudflares apt-Quelle (Drittquelle). Das Setup legt `/etc/apt/preferences.d/cloudflare` an: aus dieser Quelle wird **nur** das Paket `cloudflared` angenommen (alle anderen Priorität −1); der Schlüssel-Fingerabdruck wird bei jedem Lauf geprüft. **Ein Mensch** gleicht `CLOUDFLARE_KEY_FPR` in `scripts/host-setup.sh` vor dem ersten Lauf mit der Cloudflare-Dokumentation ab (developers.cloudflare.com → cloudflared → Downloads → Linux/apt). Mit `--cloudflared-version` wird die Version festgehalten und nur bewusst angehoben.

Der Lauf ist idempotent. Der Benutzer, der `sudo` aufgerufen hat, kommt in die Gruppe `opennexus` (**nicht** in `incus-admin`) und muss sich neu anmelden. Prüfen: `curl -s http://127.0.0.1:7710/v1/health` → `{"ok":true}`.

## Control Plane verbinden

nexusd lauscht auf `/run/nexusd/nexusd.sock` (Gruppe `opennexus`, Modus 0660) und auf `127.0.0.1:7710` (einstellbar mit `--nexusd-port`; 7701 bleibt dem simulierten Dev-Stack). Die Control Plane auf dem Host nimmt eines von beiden, z. B. `NEXUSD_URL=http://127.0.0.1:7710` oder (empfohlen, dann mit `--no-nexusd-tcp` ohne jeden TCP-Listener, B-12) `NEXUSD_URL=unix:///run/nexusd/nexusd.sock`, und signiert mit dem privaten Schlüssel zum `--trust-key` (Vertrag: `contracts/nexusd-ops.md`, Abschnitt Anfrage). Läuft die Control Plane auf einer anderen Maschine (Entwicklungsrechner), tunnele den Port per `ssh -L 7710:127.0.0.1:7710 <host>`; nexusd selbst öffnet 7710 nie nach außen.

### Produktion: die Control Plane in `p-panel`

Für einen echten Server läuft die Control Plane nicht auf dem Host und nicht über `scripts/dev.sh`, sondern in der Plattformzelle `p-panel` ([ADR-0022](../decisions/adr-0022-control-plane-production.md)): `scripts/install-panel.sh keygen` vor dem Setup (Schlüssel in `/etc/opennexus-cp`, Besitzer uid 2000), dann `host-setup.sh --trust-key /etc/opennexus-cp/nexusd-client.pub --no-nexusd-tcp …`, dann `scripts/install-panel.sh --release … --pubkey … --domain …`. nexusd hängt die Zelle mit zwei Proxy-Geräten (nexusd-Socket, Relay `127.0.0.1:7720`) und dem nur lesend eingehängten Schlüsselordner an; `NEXUSD_URL` in der Zelle ist `unix:///run/nexusd/nexusd.sock`. Mit `--panel-egress host:port` erlaubt `host-setup.sh` der Zelle zusätzliche Ziele (SMTP-Relay), sonst darf sie nur Web und DNS. Schritt für Schritt: [Handbuch, Installation](../handbuch/admin/installation-und-ersteinrichtung.md).

## Neues nexusd einspielen (Entwicklung)

**Nur auf einem Wegwerf-Host ohne echte Daten.** Mit `--dev-redeploy` installiert das Setup `/usr/local/sbin/opennexus-dev-redeploy` und eine sudoers-Datei, die **nur diesen einen Befehl** ohne Passwort für den Setup-Benutzer erlaubt. Die Option ist doppelt abgesichert (B-25): Sie wird **verweigert**, wenn `/var/lib/opennexus/real-data` oder `/etc/opennexus/production` existiert (diese Markerdatei legst du an, sobald der Host echte Daten trägt), sie zeigt einen roten Hinweis und verlangt, dass du den Satz `DIES IST EIN WEGWERF-HOST` an einem Terminal tippst. Ein Lauf **ohne** `--dev-redeploy` entfernt Skript und sudoers-Eintrag wieder.

```bash
(cd components/nexusd && make build) && sudo opennexus-dev-redeploy
```

> **Warnung:** Der Befehl kopiert ein Binary aus deinem (benutzerbeschreibbaren) Repo und startet es als root. Wer ihn ausführen darf, hat damit **faktisch root**. Das ist eine Bequemlichkeit für diese Test-VM und darf **nie** in einer Produktionsumgebung existieren. Ohne `--dev-redeploy` gibt es weder Skript noch sudoers-Eintrag; manuell: `sudo install -m 0755 components/nexusd/bin/nexusd /usr/local/libexec/opennexus/nexusd && sudo systemctl restart nexusd`.

## Die erste Website

Alle Schritte laufen als signierte Operationen (die Control Plane macht das; zum Ausprobieren ohne Oberfläche tut es ein kleines Signierskript gegen `127.0.0.1:7710`).

1. **Edge-Zelle anlegen:** `platform.cell.ensure {role:"edge", version:"1.0.0", image:{digest:"sha256:…"}}`. nexusd importiert `images:debian/13` einmal, **merkt sich den Fingerabdruck** (`/var/lib/opennexus/nexusd/incus-images.json`), legt `p-edge` an, installiert Caddy aus den Debian-Paketen und konfiguriert es (Admin-API nur über einen Unix-Socket auf dem Host). Das dauert beim ersten Mal einige Minuten (Image, `apt`). Der `digest` wird im Entwicklungs-Host nur aufgezeichnet, nicht gegen einen Store geprüft.
2. **Projektzelle:** `cell.create {name:"c-<ulid>", isolation:"standard", limits:{…}}`.
3. **Website deployen:** `workload.deploy {cell, service:"s-<ulid>", kind:"website", runtime:"static"|"php", source:{git,ref}|null, …}`. Beim ersten Deploy richtet nexusd die Zelle ein (Benutzer `project`, `git`, Caddy, bei PHP `php-fpm` aus Debian). Ohne `source` entsteht eine Platzhalterseite. Der Deploy wird erst nach bestandener Gesundheitsprüfung wirksam; sonst Rückfall (`outcome: rolled_back`).
   PHP-Einstellungen: das Feld `php` (`version`, `engine`, `workerMode`, `settings`, `extensions`) wird streng geprüft (gleiche Muster wie `php.config.set`, Erweiterungs-Allowlist, sonst `args.invalid`/`runtime.extension_forbidden`) und als `php_admin_value[...]` in den FPM-Pool der Zelle geschrieben (bleibt bei `workload.restart` erhalten). Debian 13 liefert nur PHP 8.4 (andere Version: `runtime.version_unavailable`); `frankenphp` wird vorerst von php-fpm bedient, `workerMode` geht nicht. **Auf echtem Host ungetestet** (nur Incus-Mock).
   Node.js: `kind:"app"`, `runtime:"auto"`, `source`, `port` — nexusd erkennt `package.json`, führt `npm ci --ignore-scripts` aus und startet `npm start` als Systemdienst mit `PORT=<port>`. Einen freien Startbefehl gibt es nicht (Vertrag: Argumentlisten über `runtime.install`, noch nicht umgesetzt).
4. **Route:** `route.set {host, cell, service, port}` (Website: Port 80, App: der Deploy-Port). Caddy in `p-edge` leitet nach Host-Header an `<Zellenadresse>:<port>`.
5. **Dateien:** `files.list|read|write|…` arbeiten in `/srv/project` der Zelle (Website: `/srv/project/www`). Binärer Up-/Download und das Terminal laufen über den Stream-Relay (siehe unten).
6. **Cron:** `cron.set {cell, jobs}` schreibt `/etc/cron.d/nexus` **in der Zelle** (Paket `cron`, Wrapper `/usr/local/bin/nexus-cron`, Jobs als Projektbenutzer); `cron.run {cell, jobId}` startet denselben Wrapper mit festem Argumentvektor. Der Befehl kommt nie vom Aufrufer von `cron.run`, nur aus den gespeicherten Jobs. **Auf echtem Host ungetestet.**
7. **Standardseiten:** `edge.pages.set` kopiert die Seiten nach `p-edge` (`/usr/share/opennexus/default-pages`) und installiert die Fehlerroute (502/503/504 → `error-502`); `route.set` mit `page` (`maintenance`, `suspended`, `service-stopped`) liefert die Seite statt Weiterleitung. **Auf echtem Host ungetestet** (die Caddy-JSON ist gegen die Admin-API nur als Mock geprüft).

### Datenbank-Admin im Browser (Edge)

`dbadmin.start` startet phpMyAdmin oder Adminer **nur auf der Zellenadresse** und liefert `{listenPort, startedAt}`. Die Control Plane gibt dem Nutzer eine kurzlebige URL unter **`/dbadmin/<sessionToken>/`**.

| Umgebung | Weiterleitung |
|---|---|
| **Produktion** | Caddy in **`p-edge`** muss Anfragen mit Pfad `/dbadmin/<token>/` an **`<zellen-ip>:<listenPort>`** der Datenbank-Zelle weiterleiten (Token-Gate wie im PHP-Router der Sitzung). Das ist **nicht** derselbe Mechanismus wie der Vite-Dev-Relay der Control Plane. |
| **Entwicklung (UI)** | **`DbAdminDevRelay`** in der Control Plane — nur lokale Oberfläche/Hinweisseite, kein echter Incus-Pfad. |
| **Incus-Host** | nexusd legt mit `dbadmin.start` die Route im Edge-Caddy an (`nexus-session.dbadmin.<zelle>.<service>`: Pfad `/dbadmin/<token>/*` auf jeder Host-Adresse → `<zellen-ip>:<listenPort>`, vor den Kundenrouten, nach der Sperre für das Zellennetz) und entfernt sie bei `dbadmin.stop`, Ablauf und Leerlauf. Den Token-Hash prüft der Router in der Zelle. **Auf echtem Host ungetestet.** Die gleiche Mechanik (`/webmail/<token>/`) ist für Roundcube vorbereitet; es gibt noch keine Operation dafür (Mail-Zelle, Q10). |

Ohne laufende Edge-Zelle (`p-edge`) gibt es keine Route; dann ist das Werkzeug nur auf der Zellenadresse erreichbar.

### Terminal und binärer Datei-Up-/Download (Stream-Relay)

Der Browser spricht nie mit nexusd. `terminal.open`, `files.download.prepare` und `files.upload.prepare` geben Einmal-Tickets aus (60 s); die Bytes fließen über **`nexus-relay`** (zweites Programm des nexusd-Moduls, `make build` baut es nach `components/nexusd/bin/nexus-relay`). Der Relay führt nichts aus und berührt kein Dateisystem; Dateien gehen Stück für Stück in die Zelle (Incus-Datei-API), das Terminal ist ein Incus-Exec-WebSocket mit festem Argumentvektor `["/bin/bash","-l"]` als Projektbenutzer **in der Zelle**. Begründung, warum der Relay ein eigenes Programm im nexusd-Modul ist (und nicht PHP oder nexusd): `contracts/nexusd-ops.md`, Abschnitt „Stream-Relay“.

Einrichten (Control Plane und Relay auf derselben Maschine, nexusd per Unix-Socket oder `127.0.0.1:7710`):

0. **Seit Q21 richtet `scripts/host-setup.sh` den Relay als Dienst ein** (`nexus-relay.service`: eigener Benutzer `nexus-relay`, Gruppe `opennexus` für den nexusd-Socket, nur `127.0.0.1:7720`, `--relay-port` ändert den Port, `--no-relay` lässt ihn weg; gehärtet: keine Fähigkeiten, `ProtectSystem=strict`, Systemaufruf-Filter, `IPAddressDeny=any` mit Ausnahme von Loopback und privaten Netzen; Voraussetzung: `make build` in `components/nexusd` hat `bin/nexus-relay` gebaut; Schlüssel und erlaubte Herkunft kommen aus `--trust-key` und `--login-origin`). Mock-/`bash -n`-geprüft, **auf echtem Host ungetestet**. Von Hand:
1. Den **öffentlichen** Schlüssel der Control Plane (derselbe wie `--trust-key` für nexusd) als Datei bereitstellen und den Relay starten: `nexus-relay --trusted-keys /etc/nexus-relay/trusted-keys.pem --listen 127.0.0.1:7720` (Umgebung `NEXUS_RELAY_LISTEN`, `NEXUS_RELAY_TRUSTED_KEYS`; `--allowed-origin https://panel.example.com`, wenn die Oberfläche von einer anderen Adresse kommt; ohne Option gilt nur die eigene Adresse). Der Relay hört bewusst nur auf Loopback; **7720**, weil 7710 nexusd gehört.
2. Das Panel-Reverse-Proxy (bzw. in der Entwicklung der Vite-Proxy, schon eingetragen) leitet **`/ws/*`** (mit WebSocket-Upgrade) und **`/stream/*`** an den Relay. Beim Cloudflare Tunnel gehört der Pfad zur selben Hostname-Route wie das Panel.
3. In der Control Plane `RELAY_URL=http://127.0.0.1:7720` setzen (leer = kein Relay: signierte Adressen und Text-Upload als Rückfall). Der Knoten wird dem Relay als `unix:/run/nexusd/nexusd.sock` oder `http://<ip>:<port>` genannt (nur Adressen aus Loopback/privaten Bereichen, keine Namen).

Entwicklung ohne Host: `make run-dev` und `make run-dev-relay` in `components/nexusd`, die Control Plane mit `RELAY_URL=http://127.0.0.1:7720` — das fake-Backend liefert eine simulierte Shell und echte Dateien der Sandbox. **Auf echtem Host ungetestet:** Terminal (Exec-WebSocket), Upload/Download gegen die echte Incus-Datei-API, WebSocket über Reverse-Proxy und Tunnel.

## Domain über den Cloudflare Tunnel

Hinter einem Tunnel gibt es **kein** Let's-Encrypt-HTTP-01 (kein öffentlicher Port 80). TLS-Matrix:

| Eingang | TLS | Stand |
|---|---|---|
| **Tunnel** (dieser Host) | endet bei Cloudflare (deren Zertifikat; optional Cloudflare-Origin-CA für „Full (strict)“). Zwischen `cloudflared` und Edge-Zelle: HTTP über Loopback | umgesetzt (`Route.tls = active`, sobald ein Token installiert ist) |
| Direkt (öffentliche IP) | Let's Encrypt HTTP-01 in der Edge-Zelle (`edge.acme.set`, `edge.route.set`) | umgesetzt in Q5, Mock-getestet, **auf echtem Host ungetestet**; das Weiterleiten der Ports 80/443 in die Zelle fehlt (`node.ports.set`) |
| DNS-01 über Cloudflare (Platzhalter, Hosts hinter dem Tunnel) | braucht das gebaute Caddy mit Cloudflare-DNS-Modul (Debians Paket hat es nicht), siehe „Edge-Caddy mit WAF und DNS-01“ unten | umgesetzt in Q5, **ungetestet auf echtem Host**; ohne das gebaute Caddy bleibt das Zertifikat `pending` |

Was **du** im Cloudflare-Konto tust (nie Tokens im Chat oder in Befehlszeilen nennen):

1. Im Cloudflare-Dashboard unter *Zero Trust → Networks → Tunnels* einen Tunnel **anlegen** (Connector-Typ „Cloudflared“). Das Dashboard zeigt einen Installationsbefehl mit **Token** — den Befehl **nicht** ausführen, das Token nur in die Control Plane eintragen (Einstellung „Ingress/Tunnel“; sie ruft `ingress.tunnel.set {enabled:true, tunnelToken, originUrl:"http://127.0.0.1:18080"}` auf). nexusd schreibt das Token nach `/etc/cloudflared/token` (0600), richtet die Weiterleitung `127.0.0.1:18080` → Edge-Zelle Port 80 ein und startet `cloudflared.service`. Das Token wird nie zurückgegeben oder protokolliert.
2. Im Tunnel unter *Public Hostnames* den Hostnamen (z. B. `www.beispiel.de`) auf **Service `http://127.0.0.1:18080`** legen (die Control Plane kann das später über die Cloudflare-API; bis dahin von Hand). Der DNS-Eintrag (CNAME auf den Tunnel) entsteht dabei automatisch, wenn die Domain bei Cloudflare liegt.
3. Prüfen: `ingress.tunnel.status` (`connected`, `connections > 0`) und `curl -I https://www.beispiel.de`.

(Alternative mit `cloudflared tunnel login/create` auf der Kommandozeile: das erzeugt ein lokal verwaltetes Tunnel-Zertifikat unter deinem Benutzer. Der Vertrag sieht den ferngesteuerten Tunnel mit Token vor; bleib dabei.)

## Cloudflare-Domain als Server-Domain verbinden

Einzelne Hostnamen wie `www.beispiel.de` legst du wie oben im Tunnel an. Für **viele kurzlebige Adressen** (`blue-fox-4f2a.apps.beispiel.de`, eine je Service oder Vorschau) verbindest du stattdessen **eine** Domain als **Server-Domain** ([ADR-0019](../decisions/adr-0019-server-domains-temporary-addresses.md)). Sie ist einstufig, weil ein Platzhalter-Zertifikat nur **ein** Label abdeckt. **Achtung Cloudflare:** das kostenlose Universal SSL deckt nur die Zone selbst und **eine** Ebene darunter ab (`beispiel.de`, `*.beispiel.de`). `*.apps.beispiel.de` liegt zwei Ebenen unter der Zone und braucht bei Cloudflare ein bezahltes Zertifikat (Advanced Certificate Manager). Kostenlos geht: die Zone selbst als Server-Domain (`blue-fox-4f2a.beispiel.de`) oder eine **eigene Zone nur für Apps** (z. B. `beispiel-apps.de`, wie `vercel.app`). Deshalb gab `shop.shop.nexus.localhost` (zwei Ebenen unter der Basisdomain) nie ein gültiges TLS.

Was **du** tust (nie Tokens im Chat oder in Befehlszeilen nennen):

1. **API-Token anlegen** (Cloudflare → *My Profile → API Tokens*): Berechtigung *Zone → DNS → Edit* und *Zone → Zone → Read* nur für die Zone `beispiel.de`. In der Control Plane unter *DNS → Anbieter* einen Anbieter **Cloudflare** mit diesem Token anlegen (er wird nur verschlüsselt gespeichert).
2. **Tunnel-Hostname:** Im Tunnel (*Public Hostnames*) den Platzhalter `*.apps.beispiel.de` auf **Service `http://127.0.0.1:18080`** legen. Cloudflare legt dazu den proxied CNAME auf `<tunnelId>.cfargotunnel.com` an; setzt du `NEXUS_EDGE_HOSTNAME` auf diesen Namen, schreibt die Control Plane denselben Eintrag selbst (`dnsTarget`).
3. **Domain verbinden:** *Server → (dein Host) → Domains → Domain verbinden*, Domain `apps.beispiel.de`, Anbieter Cloudflare, Plan prüfen, bestätigen. Das System prüft den Token, setzt `*.apps.beispiel.de` (CNAME, proxied) und fordert das Platzhalter-Zertifikat per DNS-01 an. **Im Tunnel-Betrieb** endet TLS bei Cloudflare (Universal SSL deckt `*.<zone>`, aber **nicht** `*.apps.<zone>` – dafür Advanced Certificate Manager oder eine eigene Zone für Apps, siehe oben); das Zertifikat der Edge-Zelle ist dann nur für „Full (strict)“ nötig. DNS-01 auf dem Host braucht das gebaute Caddy mit Cloudflare-DNS-Modul (siehe „Edge-Caddy mit WAF und DNS-01“); ohne es bleibt das Zertifikat `pending` und die Domain `configuring`, die Adressen funktionieren trotzdem über Cloudflares eigenes Zertifikat. Der Token für DNS-01 geht über `edge.acme.set` an nexusd (0600, nie in Befehlszeilen oder Protokollen); die Control Plane ruft es mit dem Token des DNS-Anbieters auf.
4. **Prüfen:** Domain steht auf *Bereit*; ein neuer Service bekommt automatisch eine Adresse darunter; `curl -I https://blue-fox-4f2a.apps.beispiel.de`.

Der Standard `NEXUS_BASE_DOMAIN=nexus.localhost` bleibt für Panel und Rückfall; ohne Server-Domain bekommen neue Services weiterhin die alte Adresse `<service>.<projekt>.nexus.localhost`.

## Edge-Caddy mit WAF und DNS-01 (Q5)

Debians Caddy hat weder Coraza noch ein DNS-Modul. Der Entwicklungs-Host bekommt deshalb ein **fertig gebautes, signiertes** Caddy; **gebaut wird nicht auf dem Host** (der Linker braucht mehrere GB RAM). Ablauf:

1. **Bauen** (Build-Maschine oder CI, nicht die Test-VM): im Repository `components/edge-caddy` mit der in `pins.json` festgelegten Go-Version `make build` (das prüft zuerst `pins.json` gegen `go.mod`/`go.sum`/`main.go`, dann `go mod verify`, dann kompilieren), `make sign` mit `NEXUS_STORE_SIGNING_KEY` (Ed25519-PEM, nur dort). Ergebnis in `out/`: `caddy`, `caddy.entry.json`, `caddy.entry.json.sig`. Siehe [platform/edge.md](../platform/edge.md).
2. **Auf den Host kopieren:** die drei Dateien nach `/var/lib/opennexus/edge-caddy/` (root, Binary 0755) und den öffentlichen Store-Schlüssel nach `/etc/nexusd/store-pubkey.pem`. Prüfen kann man dort mit `NEXUS_STORE_PUBKEY=/etc/nexusd/store-pubkey.pem ./build.sh verify <Verzeichnis>`.
3. **nexusd starten mit** `--edge-caddy-binary /var/lib/opennexus/edge-caddy/caddy --edge-caddy-pubkey /etc/nexusd/store-pubkey.pem` (oder `NEXUSD_EDGE_CADDY_BINARY`, `NEXUSD_EDGE_CADDY_PUBKEY`). nexusd prüft beim Start Signatur und Hash und bricht bei einem Fehler ab.
4. **Edge-Zelle (neu) anlegen:** `platform.cell.ensure {role:"edge", …}`. Mit dem gebauten Caddy installiert nexusd nur `ca-certificates` per `apt`, schiebt das geprüfte Binary nach `/usr/local/bin/caddy`, legt Benutzer `caddy`, die Einheit `caddy.service` (ohne `--environ`) und `/etc/opennexus/caddy.env` (0600) an. Eine **bereits mit Debians Caddy** angelegte `p-edge` wird nicht umgebaut: `cell.delete` + `cell.purge` der Plattformzelle und neu anlegen (die Routen schreibt die Control Plane beim nächsten Abgleich neu).
5. **ACME einrichten:** `edge.acme.set` mit E-Mail, `staging: true` zum Üben, `dns01 {provider:"cloudflare", apiToken}` (Token mit *Zone → DNS → Edit* nur für die Zone), `renewBeforeDays: 30`. Danach `edge.cert.status`; die Platzhalter-Zertifikate der Server-Domain (`*.apps.beispiel.de`) fordert die Control Plane beim Verbinden der Domain an. Staging-Zertifikate sind nicht vertrauenswürdig: für den echten Betrieb `staging: false`.
6. **WAF:** `waf.config.set` (über *System → Sicherheit → WAF*). Ereignisse erscheinen im Ereignisstrom als `nexusd.waf.event`.

Ohne gebautes Caddy läuft alles wie bisher (Debians Caddy); `edge.acme.set` mit Cloudflare und `waf.config.set` antworten dann mit einer klaren Fehlermeldung. **Auf echtem Host ungetestet** ist alles in diesem Abschnitt; siehe die Liste in [platform/edge.md](../platform/edge.md#was-nur-ein-echter-host-beweist).

## Mail-Server (Q10)

**Auf echtem Host ungetestet** (nur Incus-Mock). Mail braucht öffentliche Ports, die der Cloudflare Tunnel **nicht** durchreicht (er kennt nur HTTP/HTTPS).

**Was der Betreiber bereitstellen muss:**

| Was | Wofür |
|---|---|
| Öffentliche IPv4-Adresse des Hosts (oder eine, die per NAT auf ihn zeigt), optional IPv6 und ein Hostname, eingetragen auf der Server-Seite (*System → Server → Öffentliche Adresse*, Umgebungsvariablen `NEXUS_PUBLIC_IPV4/IPV6` nur als Ersatz) | Annahme von Mail (25) und Abruf (993); Mail-Hostname, A/AAAA-Einträge, SPF `ip4:`/`ip6:` und das Ziel eigener Domains im direkten Modus kommen daraus |
| Weiterleitung am Router/Hoster auf den Host: TCP **25, 465, 587, 993** | Der Host leitet sie über `node.ports.set` (Rolle `mail`) nur an `p-mail` weiter; 110, 143 und 995 gibt es nicht |
| DNS: `A`-Eintrag `mail.<Domain>` auf diese IP (ohne Cloudflare-Proxy, „nur DNS“), `MX` der Kundendomains auf diesen Namen | Zustellung; SPF, DKIM, DMARC setzt die Control Plane in die eigene Zone |
| **PTR** (Reverse-DNS) der IP auf den Mail-Hostnamen | Viele Empfänger lehnen sonst ab. Den PTR setzt nur der Anbieter der IP |
| Port 25 **ausgehend** frei | Direktzustellung; Heim- und viele Cloud-Anschlüsse sperren ihn |

**Öffentliche Adresse eintragen (Mail und DNS, nicht Web):** Webseiten laufen über den Cloudflare Tunnel und brauchen keine öffentliche Adresse; Mail (25/465/587/993) und DNS (53) schon. Tragen Sie auf der Server-Seite (`/system/nodes/<id>`, Karte *Öffentliche Adresse*) IPv4, optional IPv6 und den öffentlichen Hostnamen ein (`PATCH /system/nodes/{id}`: `publicIPv4`, `publicIPv6`, `publicHostname`; private, Loopback-, CGNAT- und reservierte Bereiche werden abgelehnt, die Änderung steht im Audit als `node.public_address.changed`). **Prüfen** (`POST /system/nodes/{id}/public-address/check`) fragt nur DNS ab: zeigt der Hostname (A/AAAA) auf die Adresse, und zeigt der Rückwärtseintrag (PTR) auf den Hostnamen. Die Control Plane nutzt die Adresse für den Mail-Hostnamen (Vorgabe beim Einrichten), die A/AAAA-Einträge des Mail-Hostnamens in der eigenen Zone (bei Cloudflare ausdrücklich `proxied: false`), SPF (`v=spf1 mx ip4:… ip6:… ~all`) und die Anleitung der Mail-Domain. Fehlt der Eintrag am Server, gelten `NEXUS_PUBLIC_IPV4/IPV6` weiter.

**Entweder** öffentliche IP mit Portweiterleitung (eingehend und ausgehend direkt) **oder** ein Relay (Smarthost, nur ausgehend; siehe unten). Beides zusammen ist üblich: eingehend über die öffentliche Adresse, ausgehend über das Relay, wenn Port 25 ausgehend gesperrt ist oder kein PTR gesetzt werden kann. Das Relay stellt man beim Mail-Server unter *Ausgehendes Relay (Smarthost)* ein (Modus, Host, Verschlüsselung STARTTLS Port 587 oder implizites TLS Port 465, Benutzername, Passwort write-only). **Testmail über das Relay** (`POST /mail/servers/{id}/relay/test`) prüft Zugang und Verschlüsselung; das Passwort steht weder in Antworten noch im Audit (`mail.relay.updated` nur mit `passwordChanged`). Die Benachrichtigungs-Mails des Panels können dasselbe Relay nutzen (*Einstellungen → E-Mail → Gleiches Relay wie der Mail-Server verwenden*).

**Einrichten:** Seite *E-Mail* → **Mail-Server einrichten** (nur Betreiber), oder `POST /api/v1/mail/servers/local`. Der Job legt `p-mail` an (Pakete aus Debian, mehrere Minuten, danach läuft `freshclam` im Hintergrund), setzt Hostname und ein **selbstsigniertes** Zertifikat und veröffentlicht die vier Ports. Danach unter *Mail-Server → Prüfen* die Ergebnisse ansehen (`smtp_listening`, `submission`, `imaps`, `tls_valid`, `rspamd`, `outbound25`).

**Ohne öffentliche IP / Portweiterleitung / PTR** läuft nur der **ausgehende** Versand über ein Relay: beim Mail-Server unter *Ausgehend* `smarthost` mit Host, Port 587 oder 465 und Zugangsdaten des Relay-Anbieters (`SettingsMail`/Server-Einstellung `relay`), dazu Webmail (sobald gebaut, siehe unten). Eingehende Mail kommt dann nicht an (kein MX erreicht den Host), Postfächer lassen sich nur über ein anderes Konto/Weiterleitung nutzen. Für Tests der Zustellung braucht es die öffentliche IP.

**Was das Zertifikat angeht:** selbstsigniert; Mail-Programme fragen nach. Ein echtes Zertifikat (ACME DNS-01 für `mail.<Domain>`) ist der nächste Schritt. **Ressourcen:** die Zelle bekommt 2 CPU, 2 GB RAM, 20 GB (ClamAV lädt rund 1 GB Signaturen); auf der 8-GB-Test-VM zählt das mit. **Noch nicht gebaut:** Webmail (Roundcube) und Kalender/Kontakte (Radicale), Replikation. Siehe [E-Mail](../platform/mail.md).

## Fehlersuche

| Symptom | Prüfen |
|---|---|
| Setup bricht beim Fingerabdruck ab | Cloudflare hat den Schlüssel gewechselt? Fingerabdruck in der Cloudflare-Dokumentation prüfen, dann bewusst `CLOUDFLARE_KEY_FPR` anpassen |
| `incus storage create` schlägt fehl | `systemctl status incus`, `journalctl -u incus`; Loop-Mount: `findmnt /var/lib/opennexus/pool`; `btrfs subvolume list /var/lib/opennexus/pool` |
| nexusd startet nicht | `journalctl -u nexusd -e`; häufig: `--trusted-keys` leer/falsch, Incus-Socket fehlt (`ls /var/lib/incus/unix.socket`), `nft`-Fehler beim Wiederherstellen der Firewall |
| Zelle hat kein Netz / `apt` hängt | `nft list table inet opennexus` (Regeln der Zellen), `incus network show nexusbr0`, `sudo nft list table inet opennexus_host`; in der Zelle: `getent hosts deb.debian.org`; nexusd bricht nach 90 s mit „has no network“ ab |
| `platform.cell.ensure` meldet Caddy-Admin antwortet nicht | `incus exec p-edge -- systemctl status caddy`, `ls -l /run/nexusd/caddy-admin.sock` |
| Route gesetzt, Seite nicht erreichbar | `incus list`, `incus exec p-edge -- curl -s -H 'Host: <host>' http://127.0.0.1`; Zellen sind nur über die Edge erreichbar (Port-Isolation) |
| Zellen starten nicht: `security.ipv6_filtering requires bridge netfilter` | Modul fehlt: `sudo modprobe br_netfilter` (das Setup trägt es seit 2026-11-24 in `/etc/modules-load.d/opennexus.conf` ein) |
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
- **Host-Firewall:** eingehend zu außer 22 und den gewählten Ports (nie aus der Zellenbruecke). Zellen: Ausgang nur 80/443/DNS (plus `cell.egress.set`, das private, Loopback-, Link-Local-, CGNAT- und Wildcard-Ziele ablehnt), **Port 25 für alle gesperrt außer `p-mail`**, von außen wird nichts in die Bruecke weitergeleitet.
- **Zellenregeln unabhängig von nexusd, sicher geschlossen (B-01, ADR-0017 Nr. 3):** nexusd prüft die Regeln (`nft -c`) und legt sie atomar in `/var/lib/opennexus/nexusd/nft-opennexus.nft` ab. `opennexus-cell-firewall.service` lädt genau diese Datei **vor** `incus.service`; Incus hängt per Drop-in (`Requires=`, `After=`, `ExecStartPre=nft list table inet opennexus`) daran. Fehlt die Datei oder scheitert das Laden, startet Incus nicht und damit **keine Zelle**: nie läuft eine Zelle ohne Regeln. Ein Ausfall von nexusd nimmt laufende Websites nicht vom Netz. Auf einem frischen Host legt `nexusd firewall init` die geschlossene Grundsperre an. **Nicht** `systemctl restart opennexus-cell-firewall` (würde über `Requires=` Incus neu starten), sondern `systemctl reload`.
- **Gestoppte Zellen bleiben gestoppt (B-07):** `cell.stop` und `cell.delete` setzen `boot.autostart=false`, `cell.start` stellt es wieder her. Der Rückbau (`host-uninstall.sh`) stoppt alle Zellen, bevor die Firewall fällt.
- **MAC-/IP-Filter (B-02):** Jedes Zellen-NIC trägt `security.mac_filtering`, `security.ipv4_filtering`, `security.ipv6_filtering`; ältere Zellen bekommen sie beim nächsten Start.
- **Edge (B-10):** `p-edge` antwortet Anfragen aus dem Zellennetz nie (403); Kundenverkehr kommt über den Tunnel von Loopback.
- **Geschützte Schnappschüsse (B-03):** vor jeder Datenvernichtung (`files.delete`, überschreibendes `files.write`/`files.move`/`files.copy`, `files.extract`, `workload.delete` mit `purgeData`, `database.delete`, `snapshot.restore`) legt nexusd selbst einen Schnappschuss `auto:<op>` an; löschen geht nur mit zweiter Signatur, nach `--protected-snapshot-grace` (Standard 7 Tage) räumt nexusd ihn selbst auf. **Betrieb:** das braucht Platz (Platzalarm einplanen).
- **Ereignisprotokoll (B-20):** ist `events.log` nicht schreibbar oder fast voll (< 4 MiB), lehnt nexusd alle ändernden Operationen ab (Lesen geht weiter). **Platzalarm nötig.**
- **Zweite Signatur (ADR-0017 Nr. 1):** Genehmiger werden nur lokal registriert (`nexusd approver add --login-origin …`), mit eigener Herkunft/`rpId`. Die Challenge enthält die Node-Kennung (`node.info.nodeId`): eine Freigabe gilt nur auf dem einen Server. Ein Anmelde-Passkey wird abgelehnt. **Freigabeseite (B-04, Stufe B):** nexusd liefert auf eigener Herkunft eine kleine Seite aus (`--approval-listen`, `--approval-origin https://freigabe.example.com`, besser mit `--approval-tls-cert/-key` direkt von nexusd). Sie zeigt Aktion, Ziel, **Server (von nexusd selbst, nicht aus dem Link)** und Ablauf, berechnet die Challenge selbst und liefert die Freigabe als Text, den der Mensch in der Verwaltungsoberfläche einfügt; die Control Plane reicht ihn nur weiter (`NEXUSD_APPROVAL_URL` der Control Plane erzeugt den Link). Genehmiger registrierst du auf **derselben Seite** (`https://freigabe.example.com/approve#register`) und trägst sie mit dem dort ausgegebenen Befehl `nexusd approver add …` ein. Die Seite ist nur so vertrauenswürdig wie ihr Weg zum Browser: **nicht** über einen Cloudflare-Tunnel eines Kontos ausliefern, dem du nicht traust (der Tunnel-Benutzer darf nach B-12 nexusd auch nicht erreichen). Ohne Seite warnt nexusd beim Start.
- **Anfragen an einen Node gebunden (B-05/B-16):** die Control Plane signiert jede Anfrage mit der Node-Kennung (`X-Nexus-Node`, Teil der Signatur); das incus-Backend verlangt sie. Anfragen, die vor dem Start von nexusd signiert wurden, werden abgelehnt (kein Wiederholen nach einem Neustart).
- **Tunnel-Benutzer (B-12):** eine Ausgangsregel (`chain output` in `host.nft`) lässt `cloudflared` auf Loopback nur den Ursprung (Ports 18000–18999, `ingress.tunnel.set` akzeptiert nur diesen Bereich), seinen Metrik-Port und DNS erreichen; Zellen, private Netze und der Metadatendienst sind für ihn gesperrt.
- **Prozess- und I/O-Grenzen (B-14):** jede Container-Zelle bekommt `limits.processes=2048` und `limits.disk.priority=3`; `security.guestapi=false` (die Zelle sieht `user.opennexus.*` nicht). Ältere Zellen werden beim Start nachgerüstet; ein vom Betreiber gesetzter `limits.processes` bleibt.
- **Image (B-15):** wird das Image aus dem Cache entfernt und der Alias liefert danach einen anderen Fingerabdruck, **lehnt nexusd ab** (Pin-Datei bewusst löschen, um neu zu pinnen). `node.baseline` meldet `image.verified` rot, solange kein `--image-fingerprint` gesetzt ist.
- **Vorfallreaktion (B-22):** `cell.quarantine` (Netz der Zelle per nft in beide Richtungen gesperrt, Zelle eingefroren, Beweis-Schnappschuss, der nur mit zweiter Signatur gelöscht werden kann), `cell.release` (ohne Ersatzzelle) und `node.baseline` (`egress.default_deny`, `management.isolated`, `ports.expected`, `image.verified`, `dev.no_redeploy`) laufen im incus-Backend. **Nicht umgesetzt:** Speicherabbild (`evidence.memory`, wird vor jeder Änderung abgelehnt), Übergabe der Routen an eine Ersatzzelle, Wartungsseite für die Routen der Zelle (der Edge antwortet 502), `cell.compare`/`cell.clone`/`node.isolate`/`node.release`.
- **Zellen untereinander:** Bruecken-Port-Isolation (Projektzellen erreichen nur nicht isolierte Ports, d. h. Plattformzellen), kein gemeinsames Netz.
- **Kein SSH-Zugang für Kunden auf dem Host**; das Terminal ist eine Shell **in der Zelle** (Ausnahme im Vertrag, `internal/nosh` pinnt sie), SSH-Gateway auf dem Host; Mail ist seit Q10 (Mock-getestet) umgesetzt, siehe oben.
- **Jeder, der in der Gruppe `opennexus` ist,** darf mit nexusd sprechen — Operationen verlangen aber eine Ed25519-Signatur der Control Plane. Die Gruppe schützt nur vor lokalen Fremden.
- **`--dev-redeploy`** = faktisch root für den Setup-Benutzer (siehe oben). Nie auf einem Host mit echten Daten; das Setup verweigert es dort (Markerdateien) und räumt es bei einem Lauf ohne die Option wieder weg.
- **Cloudflare-Token** nur in der Control Plane eingeben; nexusd legt es in `/etc/cloudflared/token` (0600) ab.
- **Image:** `images:debian/13` wird beim ersten Mal nach Fingerabdruck gemerkt (TOFU). Optional `--image-fingerprint` (Dienst-Option) für einen erwarteten Wert.
- **Vertrag/Umsetzung:** `platform.image_unverified` wird nicht erzwungen (kein signierter Store auf dem Entwicklungs-Host); `systemctl` statt D-Bus (siehe oben).

## Noch nicht umgesetzt (Stand dieses Schritts)

`terminal.open` (Incus-Exec-WebSocket, feste Argumentliste), SSH-Gateway (`p-ssh`, `ssh.user.*`, `ssh.gateway.set`), `files.download.prepare`, `platform.cell.ensure` für `dns` und `ssh`, `node.ports.set`, `edge.cert.custom.set`, DNS, `runtime.*`, `package.*`, Datenbanken, `cell.clone`/Export/Import, `cell.compare`, `node.isolate`/`node.release`, Speicherabbild der Quarantäne. Diese Operationen antworten `backend.error` bzw. `op.invalid` (Operation unbekannt). `terminal.open` braucht einen eng gefassten, geprüften Test-Ausnahmefall für den Argumentvektor `["/bin/bash","-l"]`, weil der N4-Test Shell-Zeichenketten verbietet; das ist bewusst noch nicht gebaut.

SSH-Gateway (`p-ssh`, `ssh.user.*`, `ssh.gateway.set`) nur als Mock-getestetes Gerüst, `platform.cell.ensure` für `dns` und `ssh`, `node.ports.set`, `edge.cert.custom.set`, DNS, Webmail (keine Operation, auch nicht die Sitzungsroute) und Mail-Replikation (Rest von Mail: Q10), `runtime.*`, `package.*`, `workload.deploy` mit `runtime: "node"` und freien Startbefehlen, `cell.clone`/Export/Import, Quarantäne, `node.baseline`. Diese Operationen antworten `backend.error` bzw. `op.invalid` (Operation unbekannt).

Seit Q4 (Mock-getestet, **auf echtem Host ungetestet**): `php` in `workload.deploy`, `cron.set`/`cron.run`, `edge.pages.set` mit Fehlerroute und Seitenroute, Sitzungsroute `/dbadmin/<token>/`, `terminal.open`, `files.download.prepare`, `files.upload.prepare` und der Stream-Relay.

Seit Q5 (Mock-getestet, **auf echtem Host ungetestet**): `edge.acme.set`, `edge.route.set`, `edge.cert.status`, `edge.cert.renew`, `edge.cert.delete` (HTTP-01, DNS-01 über Cloudflare, Platzhalter für Server-Domains), `waf.config.set` mit Coraza im Edge-Caddy und WAF-Ereignisse; beides nur mit dem gebauten Caddy (siehe „Edge-Caddy mit WAF und DNS-01“).
