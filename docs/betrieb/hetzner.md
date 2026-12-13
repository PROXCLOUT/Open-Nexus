# Hetzner Cloud: OpenNexus OS auf einem VPS betreiben

Praktisches Runbook, um **einen** Hetzner-Cloud-Server (Debian 13, x86) für OpenNexus OS vorzubereiten und einzurichten. Es ergänzt [entwicklungs-host.md](entwicklungs-host.md) (Host-Setup im Detail) und ändert nichts an den Verträgen.

> **Stand der Software:** Das Host-Setup und das Incus-Backend sind auf einem echten Host bisher nur teilweise abgenommen (Q20/Q21, [Version 1.2](../versions/1.2.md)). Ein VPS ist damit ein **früher Produktivversuch**, kein erprobter Betrieb. Keine Kundendaten, bevor die Abnahmetests T-xx bestanden sind ([ADR-0017](../decisions/adr-0017-pruefpunkt-1-entscheidungen.md)). Das **OS-Image** (A/B-Updates) wurde nie gebaut und gebootet; auf Hetzner läuft heute **Debian 13 mit `host-setup.sh`**, nicht das Image.

> **Quellenstand:** Alle Hetzner-Angaben wurden am **2026-11-25** gegen die offiziellen Seiten geprüft; die URL steht jeweils dabei. Preise netto (ohne USt.), Hetzner ändert sie. Was ich nicht bestätigen konnte, ist als **ungeprüft** markiert. Vor der Bestellung die Console gegenprüfen.

## 1. Hetzner-Fakten (geprüft)

| Thema | Befund | Quelle |
|---|---|---|
| Servertypen x86 | Kostenoptimiert **CX23** (2 vCPU, 4 GB, 40 GB, 5,99 €), **CX33** (4/8 GB/80 GB, 8,99 €), **CX43** (8/16 GB/160 GB, 16,49 €), **CX53** (16/32 GB/320 GB, 29,99 €); Preise der Seite am 2026-11-25. **Zum Abrufzeitpunkt waren alle CX/CAX als „currently unavailable“ markiert**: Verfügbarkeit je Standort in der Console prüfen. | https://www.hetzner.com/cloud/cost-optimized |
| Regular Performance (CPX, AMD x86, NVMe) | **CPX22** 2 vCPU/4 GB/80 GB (NBG1 19,99 €), **CPX32** 4/8 GB/160 GB (NBG1 35,99 €, HEL1 30,49 €), **CPX42** 8/16 GB/320 GB (NBG1 69,99 €), 20 TB Traffic inklusive in der EU | https://www.hetzner.com/cloud/regular-performance |
| Arm (CAX) | gibt es (Ampere), aber **unsere Binaries sind nur amd64**: CAX nicht verwenden | https://www.hetzner.com/cloud/cost-optimized |
| Shared vs. dedicated | Die Seiten ordnen: Cost-Optimized und Regular Performance = geteilte Ressourcen, „General Purpose“ = dedizierte vCPU. Dass CX geteilt ist, folgt aus der Beschreibung („variable CPU-Leistung“); die Seite sagt es nicht wörtlich. Typen, vCPU und Preise der dedizierten Reihe habe ich **nicht geprüft**. | https://docs.hetzner.com/cloud/servers/overview/ und https://www.hetzner.com/cloud/cost-optimized |
| IPv4 / IPv6 | Cloud-Server haben keine öffentliche Schnittstelle ohne Primary IP. **Primary IPv4: 0,50 €/Monat**, **Primary IPv6: kostenlos**. Bei der Server-Anlage: zwei öffentliche IPs, nur eine, oder keine (dann privates Netz nötig). Die Regular-Performance-Preise sind „incl. IPv4“ ausgewiesen. | https://docs.hetzner.com/cloud/servers/primary-ips/overview ; https://docs.hetzner.com/cloud/servers/getting-started/creating-a-server/ |
| Debian 13 als Cloud-Image | **Ungeprüft.** Keine offizielle Cloud-Seite nennt Versionen; die Seiten sagen nur „Ubuntu, Debian, Fedora …“. Debian 13 gibt es nach Hetzners Robot-Dokumentation und im Paket-Mirror (dedizierte Server). In der Console beim Anlegen oder mit `hcloud image list --type system --architecture x86` nachsehen. Fehlt es, **nicht** stillschweigend Debian 12 hochziehen: Rescue-System verwenden oder auf das Image warten (Abschnitt 11). | https://docs.hetzner.com/robot/dedicated-server/operating-systems/standard-images/ (nur dediziert) |
| Port 25/465 ausgehend | **Standardmäßig auf allen Cloud-Servern gesperrt.** Aufhebung per **Limit-Anfrage in der Console**, frühestens nach **einem Monat Kundschaft und bezahlter erster Rechnung**, Einzelfallentscheidung mit Angabe des Verwendungszwecks. **Port 587 ist nicht gesperrt.** | https://docs.hetzner.com/cloud/servers/faq/ |
| Reverse DNS (PTR) | Console: Server → Reiter **Networking** → rDNS-Eintrag neben der IP bearbeiten. Für Mail **FCrDNS**: der Name muss wieder auf dieselbe IP auflösen. IPv6: nur den Interface-Teil eintragen (z. B. `::1`). Hetzner rät von automatisch erzeugten Namen ab (Spam-Filter). | https://docs.hetzner.com/cloud/servers/cloud-server-rdns |
| Cloud-Firewall | Kostenlos; ohne Regel ist **eingehend alles gesperrt, ausgehend alles erlaubt**; Zuordnung per Server oder Label-Selector; bis 5 Firewalls je Server, bis 500 Regeln je Firewall. Ob sie zustandsbehaftet ist und was von der Filterung ausgenommen ist, steht auf der Seite nicht (**ungeprüft**). | https://docs.hetzner.com/cloud/firewalls/overview/ |
| Volumes | 10 GB bis 10 TB (1-GB-Schritte), bis 16 je Server, nur an **einen** Server, NVMe-basiert, online **vergrößerbar** (nie verkleinerbar; danach `resize2fs`/`xfs_growfs`). Jeder Block liegt auf drei physischen Servern, ist aber **kein Backup**. Richtpreis 0,44 €/10 GB (Übersicht; nicht mit der Preisseite abgeglichen). Ob ein Volume am Standort des Servers liegen muss, sagt die FAQ nicht (**ungeprüft**; praktisch: gleicher Standort wählen). | https://docs.hetzner.com/cloud/volumes/faq/ ; https://docs.hetzner.com/cloud/volumes/overview |
| Backups/Snapshots | Backups: automatisch täglich, höchstens 7. Snapshots: manuell, unbegrenzte Zahl. **Beide enthalten keine angehängten Volumes.** Preise stehen nicht auf der Doku-Seite. | https://docs.hetzner.com/cloud/servers/backups-snapshots/overview/ |
| Storage Box | SFTP, SCP, rsync, BorgBackup, Rclone über **Port 23**; keine interaktive Shell, nur eine feste Befehlsliste; **restic läuft nativ über das SFTP-Backend**; bis 100 Unterkonten, jedes mit eigenem Verzeichnis; Unterkonto-Verzeichnis kann **schreibgeschützt** sein; manuelle und automatische **Snapshots** (je Tarif 10 bis 40 Plätze); max. 10 gleichzeitige Verbindungen. OpenSSH-Schlüsselformat auf Port 23, RFC4716 auf Port 22. | https://docs.hetzner.com/storage/storage-box/general/ ; https://docs.hetzner.com/storage/storage-box/access/access-ssh-rsync-borg/ |
| Verschachtelte Virtualisierung | **Auf Cloud-Servern nicht möglich** (Hetzner-FAQ). Incus-**Systemcontainer** brauchen sie nicht; Incus-**VMs** würden sie brauchen und gehen hier nicht. OpenNexus nutzt nur Systemcontainer (Zelle = Container). | https://docs.hetzner.com/cloud/servers/faq/ |
| Rescue-System | Debian-basiert, per PXE ins RAM gebootet, rührt die Platten nicht an; für Reparatur, Zugriff auf Daten, Sicherungen und Neuinstallation. Nach einem Rescale muss die Partition manuell vergrößert werden. | https://docs.hetzner.com/cloud/servers/faq/ |
| Eigene Images | Die Console nimmt ISO-Links per Support-Formular („Miscellaneous“) an (gleiche Architektur wie der Server). Die API kann keine Disk-Images hochladen; üblicher Weg: Snapshot eines Servers. Das Drittwerkzeug `hcloud-upload-image` automatisiert das (nicht von Hetzner, kostet temporären Server und Snapshot). | https://docs.hetzner.com/cloud/servers/faq/ ; https://apricote.github.io/hcloud-upload-image/ |
| cloud-init | Feld „Cloud config“ beim Anlegen, **höchstens 32 KiB**. Ein SSH-Schlüssel lässt sich in der Console nach dem Anlegen **nicht** nachtragen. | https://docs.hetzner.com/cloud/servers/getting-started/creating-a-server/ |
| IPv6-only | Technisch möglich (eine öffentliche IP genügt). Hetzner-Dokumentation zu Einschränkungen: **nicht gefunden**. Praktisch: ein reiner IPv6-Server erreicht IPv4-only-Ziele nicht (GitHub, viele Mail-Server, Cloudflare-Pakete). **Für OpenNexus ungeeignet**, Mail und Nameserver brauchen IPv4. | https://hetzner.com/news/06-22-flexibles-networking ; https://github.com/vitobotta/hetzner-k3s/discussions/356 (Erfahrung, nicht offiziell) |

## 2. Größe, Standort, Adressen

OpenNexus braucht auf dem Host: Incus, nexusd, Relay, cloudflared, dazu Plattformzellen (laut Docs): `p-panel` (Control Plane, ADR-0022, vom Parallelauftrag), `p-edge` (Caddy, WAF), `p-mail` (**2 CPU, 2 GB RAM, 20 GB**, ClamAV allein rund 1 GB, [mail.md](../platform/mail.md)), optional `p-dns`, `p-ssh`, `p-scan`. Dazu die Kundenzellen. Der **Arbeitsspeicher** ist der Engpass, nicht die CPU.

| Setup | Empfehlung | Warum |
|---|---|---|
| **Klein** (Test, Panel + Edge + 2 bis 5 kleine Seiten, **ohne** Mail) | **CX33** (4 vCPU, 8 GB, 80 GB) oder, falls nicht lieferbar, **CPX32** | Panel, Edge und Zellen passen in 8 GB; Reserve für Updates (`apt`/`npm` in Zellen) |
| **Klein mit Mail** (`p-mail` samt ClamAV) | **CPX32** (8 GB) mindestens, besser **CX43/CPX42** (16 GB) | `p-mail` allein bindet 2 GB; ClamAV-Signaturen laden zusätzlich beim Start |
| **Mittel** (10 bis 30 Seiten, Mail, DNS, Scans) | **CX43** oder **CPX42** (8 vCPU, 16 GB), bei dauerhaft hoher Last die dedizierte „General Purpose“-Reihe (Typen **ungeprüft**) | geteilte vCPU schwanken; Zellen-Limits ([Serviceplan](../handbuch/admin/serviceplaene-und-limits.md)) sollten in die Summe passen |

Die lokale Disk (40 bis 160 GB) nur für Betriebssystem, Panel-Datenbank und Logs; **Zellen und Pool auf ein Volume** (Abschnitt 4).

- **Standort:** Nürnberg (NBG1), Falkenstein (FSN1) oder Helsinki (HEL1) für EU-Kunden und DSGVO; HEL1 ist laut Preisseite günstiger. Die US-Standorte haben **nur 1 bis 5 TB** Traffic inklusive und sind deutlich teurer (https://www.hetzner.com/cloud/regular-performance).
- **Adressen:** **IPv4 + IPv6** bestellen. IPv4 wird für Mail (PTR, Reputation), Nameserver und Zertifikatsprüfung gebraucht. Beim Anlegen die Primary IP **behalten** (eine Primary IP lässt sich als Ressource getrennt von Servern halten; so bleibt die Adresse, wenn man den Server neu aufbaut: **ungeprüft**, vor dem Verlass auf diese Eigenschaft in der Doku nachlesen).
- **Image:** Debian 13, **x86** (nicht Arm).

## 3. Entscheidungshilfe: Tunnel oder Direktbetrieb?

| | **Cloudflare Tunnel** (Standard in [entwicklungs-host.md](entwicklungs-host.md)) | **Direkt** (öffentliche IP) |
|---|---|---|
| Eingehend offen | nur 22 (Admin-IPs) | 22 (Admin), 80, 443 tcp/udp |
| TLS | endet bei Cloudflare, DNS-01 für Platzhalter | Let's Encrypt HTTP-01 in `p-edge` |
| Ursprungs-IP | verborgen | öffentlich |
| Abhängigkeit | Cloudflare (Konto, Token, Ausfall) | keine |
| Stand im Code | auf echtem Host abgenommen (Q20) | Q5/Q21, **auf echtem Host ungetestet**: DNAT 80/443 nach `p-edge` über `node.ports.set` |

**Empfehlung:** Mit dem **Tunnel** beginnen (abgenommener Pfad, kleinste Angriffsfläche, kein Port 80/443 offen, Cloudflare-DDoS-Schutz davor). Die Mail- und DNS-Ports brauchen **so oder so** die öffentliche IP und stehen im Tunnel-Betrieb trotzdem in der Firewall. Auf **Direkt** wechseln, sobald Q5/Q21 auf dem Host bestanden sind und man die Cloudflare-Abhängigkeit loswerden will; dann entfallen Tunnel-Token und `cloudflared` nicht automatisch, `host-setup.sh` installiert es weiter, es bleibt nur ohne Token inaktiv.

## 4. Server und Volume anlegen

1. **SSH-Schlüssel** in der Hetzner-Console hinterlegen (ein neuer Ed25519-Schlüssel nur für dieses Projekt).
2. **Firewall zuerst** anlegen (Abschnitt 5), damit der Server nie ungeschützt im Netz steht.
3. **Server** anlegen: Standort, Typ (Abschnitt 2), Image Debian 13 x86, IPv4+IPv6, SSH-Schlüssel, Firewall, und im Feld **Cloud config** den Inhalt von [`scripts/hetzner/cloud-init.yaml`](../../scripts/hetzner/cloud-init.yaml) mit ersetzten Platzhaltern (`@@ADMIN_SSH_PUBKEY@@`, `@@REPO_URL@@`).
4. **Volume** anlegen und an den Server hängen, am besten **mit dem Server im selben Standort**. Größe: Pool plus Reserve plus Zustand von nexusd (Anfang 100 GB; später online vergrößerbar). **Hetzners automatisches Einhängen nicht nutzen**: wir hängen es selbst unter `/var/lib/opennexus` ein. Backups/Snapshots des Servers **erfassen das Volume nicht** (Abschnitt 1), also zählt nur restic (Abschnitt 9).

Nach dem ersten Anmelden (`ssh nexusadmin@<ip>`):

```bash
lsblk -o NAME,SIZE,TYPE,MOUNTPOINT      # das Volume erscheint als /dev/sdb o. ä.; Gerätename vor dem Formatieren GENAU prüfen
ls -l /dev/disk/by-id/ | grep -i volume  # stabiler Pfad, Namensschema laut Console-Anzeige prüfen
sudo mkfs.ext4 -L opennexus /dev/disk/by-id/<volume>       # zerstört vorhandene Daten
sudo mkdir -p /var/lib/opennexus
echo 'LABEL=opennexus /var/lib/opennexus ext4 defaults 0 2' | sudo tee -a /etc/fstab
sudo mount /var/lib/opennexus
```

Bewusst **ohne** `nofail`: fehlt das Volume beim Start, soll der Server nicht mit leerem Zustand und Pool auf der Systemplatte hochkommen. Nach einer Vergrößerung in der Console: `sudo resize2fs /dev/disk/by-id/<volume>`.

**Warum `/var/lib/opennexus`?** `host-setup.sh` legt den Loop-Pool (`pool.img`, btrfs) dort ab (`STATE_DIR`); damit liegen **Pool und nexusd-Zustand** auf dem Volume. `--pool-driver btrfs` fest vorgeben (ZFS braucht auf einem VPS einen DKMS-Build, lohnt nicht); `--pool-size` kleiner als das Volume (Reserve etwa 15 %, mindestens 5 GB). Ob die Leistung eines Loop-Pools auf einem Netzwerk-Volume genügt, ist **ungemessen**; vor Kundendaten einen Schreibtest machen.

## 5. Hetzner Cloud Firewall

Die Cloud Firewall ist die **äußere** Schicht; die Host-Firewall (`inet opennexus_host`, nftables) bleibt die zweite, unabhängige. Eingehend gilt ein **Positivmodell**: nicht genannt = gesperrt. Ausgehend lassen wir alles offen (Hetzner-Standard); die Zellen-Egress-Regeln macht nexusd.

| Port | Zweck | Tunnel | Direkt | Quelle |
|---|---|---|---|---|
| 22/tcp | SSH Administration | ja | ja | **nur Admin-IPs** |
| ICMP | Diagnose | ja | ja | nur Admin-IPs |
| Freigabeseite (z. B. 18730/tcp) | nexusd-Freigabeseite (zweite Signatur), `host-setup.sh --approval-listen` | ja | ja | **nur Admin-IPs**, nie öffentlich |
| 80/tcp, 443/tcp, 443/udp | Web (Edge) | **nein** | ja | alle |
| 25, 465, 587, 993/tcp | Mail (`p-mail`) | nur mit Mail | nur mit Mail | alle |
| 53/tcp+udp | Nameserver (`p-dns`, `--public-dns`) | nur wenn öffentlich | nur wenn öffentlich | alle |
| 2222/tcp | SSH-Gateway `p-ssh` für Kunden | nur wenn genutzt | nur wenn genutzt | alle |

Anlegen mit [`scripts/hetzner/hcloud-firewall.sh`](../../scripts/hetzner/hcloud-firewall.sh) (Token nur im `hcloud`-Kontext, nie im Skript; erst mit `--dry-run`):

```bash
export ADMIN_IPS=203.0.113.7/32                     # eure feste Admin-Adresse(n), kommagetrennt
bash scripts/hetzner/hcloud-firewall.sh --mode tunnel --mail --approval-port 18730 --dry-run
bash scripts/hetzner/hcloud-firewall.sh --mode tunnel --mail --approval-port 18730 --server <servername>
```

Das Skript hat keine Entsprechung für Regeländerungen: später in der Console oder mit `hcloud firewall add-rule/delete-rule` ändern. Die `hcloud`-Flags vor dem ersten echten Lauf mit `--help` abgleichen (nicht auf einem Hetzner-Konto getestet).

> Wechselt eure Admin-Adresse (dynamische IP), sperrt ihr euch aus. Ausweg: Regel in der Console ändern oder das Rescue-System (Abschnitt 11).

## 6. SSH-Härtung

`cloud-init.yaml` setzt in `/etc/ssh/sshd_config.d/01-opennexus-access.conf` die **Zugangsregeln**: kein Root-Login, kein Passwort, nur Schlüssel, `AllowUsers nexusadmin`, `MaxAuthTries 3`, kein X11-/Agent-Forwarding. Die **Verfahren** (nur PQ-Hybrid-Kex `mlkem768x25519-sha256`/`sntrup761x25519-sha512`, AEAD-Chiffren, Etm-MACs) schreibt erst `host-setup.sh` in `/etc/ssh/sshd_config.d/00-opennexus-hardening.conf` (HP-06); sshd nimmt je Schlüsselwort den ersten Wert, beide Dateien widersprechen sich nicht. Passwort-Anmeldung ist `no` in der cloud-init-Datei; das `00-`-Drop-in setzt sie seit 2026-12-13 nicht mehr (Abschalten ist Opt-in, siehe [Installation](installation.md)). Server, die mit einer älteren Fassung angelegt wurden, haben stattdessen `00-opennexus.conf` mit denselben Zugangsregeln; das ist gleichwertig. Der Admin-Benutzer hat ein **gesperrtes Passwort** und `sudo` ohne Passwort; der Schutz ist allein der Schlüssel (Schlüssel mit Passphrase, Agent auf dem Laptop). Prüfen: `sudo sshd -T | grep -Ei 'permitrootlogin|passwordauth|allowusers'`. `AllowTcpForwarding` bleibt **an**, damit ihr Panel oder Freigabe per SSH-Tunnel testen könnt; abschalten, sobald nicht mehr gebraucht.

Dazu: Das SSH-Gateway für Kunden (`p-ssh`, Port 2222) ist ein **anderer** Dienst als `sshd` auf 22; es gibt keinen Kunden-Zugang zum Host.

## 7. Host-Setup, Panel, DNS

Als `nexusadmin` (cloud-init hat das Repository nach `/opt/opennexus-os` geklont, **nicht** eingerichtet). Variablen dieses Abschnitts: `panel.example.com` = Anmelde-Herkunft, `freigabe.example.com` = **eigener** Hostname der Freigabeseite (ADR-0017: andere Herkunft/rpId als die Anmeldung).

1. **Gebaute Binaries:** nexusd und `nexus-relay` bauen (Go, mehrere hundert MB RAM) und den Edge-Caddy ([edge.md](../platform/edge.md), braucht **mehrere GB RAM**) lieber **nicht** auf dem VPS: auf einer Entwicklungsmaschine bauen und signiert hochladen, oder vorübergehend zu einem größeren Typ wechseln.
2. **Schlüsselpaar der Control Plane** außerhalb des Repo-Baums (B-17), nur den **öffentlichen** Teil dem Host geben: `bin/nexusd keygen --out /etc/opennexus-cp`.
3. **Erst ansehen, dann ausführen:**

```bash
sudo bash /opt/opennexus-os/scripts/host-setup.sh --dry-run \
  --trust-key <oeffentlicher-schluessel.pem> \
  --login-origin https://panel.example.com \
  --pool-driver btrfs --pool-size 80 \
  --no-nexusd-tcp \
  --approval-listen 0.0.0.0:18730 --approval-origin https://freigabe.example.com \
  --approval-tls-cert /etc/opennexus/approval.crt --approval-tls-key /etc/opennexus/approval.key \
  --image-fingerprint <sha256 von images:debian/13> \
  --ssh-gateway-port 2222
# Mail/DNS/Direkt zusaetzlich: --allow-tcp 25 --allow-tcp 465 --allow-tcp 587 --allow-tcp 993  /  --public-dns  /  --allow-tcp 80 --allow-tcp 443
```

Dann ohne `--dry-run`. Hinweise zu den Optionen:

- `--login-origin` ist Pflicht; die **Genehmiger-Passkeys** müssen eine andere Herkunft haben (`--approval-origin`, eigener Hostname, ein Name, keine IP).
- Die Freigabeseite lauscht auf `0.0.0.0:18730` und **host-setup.sh öffnet den Port im Host** (nicht in der Hetzner-Firewall). Dort nur für Admin-IPs freigeben (Abschnitt 5). Zertifikat: ein von Browsern vertrautes (z. B. DNS-01-Zertifikat für `freigabe.…`); ohne Zertifikat nur hinter einem Terminator, den ihr selbst betreibt. Port **nicht 7720**: den belegt der Relay (Loopback).
- `--no-nexusd-tcp`: nexusd nur auf dem Unix-Socket (B-12). Die Control Plane muss dann `NEXUSD_URL=unix:///run/nexusd/nexusd.sock` nutzen (das richtet `install-panel.sh` ein; siehe unten).
- `--image-fingerprint`: erwarteter Fingerabdruck von `images:debian/13` (B-15). **Bewusst ermitteln**, nicht blind vom ersten Abruf übernehmen. Ohne Angabe pinnt nexusd beim ersten Abruf, die Baseline meldet `image.verified` rot.
- `--pool-driver btrfs --pool-size`: siehe Abschnitt 4.
- Mail: Ports 25/465/587/993 mit `--allow-tcp` im Host öffnen oder erst über das Panel (`node.ports.set` leitet sie nach `p-mail`; Details [mail.md](../platform/mail.md)).
- Der Setup-Benutzer kommt in die Gruppe `opennexus`: danach **neu anmelden**. Prüfen: `curl -s --unix-socket /run/nexusd/nexusd.sock http://localhost/v1/health`.

**Abkürzung:** `scripts/install.sh` erledigt Host-Setup und Panel in einem Lauf ([installation.md](installation.md); mit `--dry-run` erst ansehen). Die Einzelschritte hier bleiben der Weg für Sonderfälle (Freigabeseite mit Zertifikat, Mail-Ports, Volume-Optionen).

4. **Control Plane installieren:** `scripts/install-panel.sh` (ADR-0022, Zelle `p-panel`). Das macht der Parallelauftrag; dieses Runbook ändert nichts daran. Reihenfolge: **erst** `host-setup.sh`, **dann** `install-panel.sh`.
5. **Cloudflare / DNS** (Tunnel-Betrieb): Tunnel im Cloudflare-Dashboard anlegen und das Token nur auf dem Host eintragen, nie im Chat ([entwicklungs-host.md](entwicklungs-host.md), Abschnitt Cloudflare). DNS-Einträge `panel.example.com` und `freigabe.example.com` zeigen auf den Tunnel (Freigabe: ggf. direkt auf die IP, siehe oben). **Direkt-Betrieb:** A/AAAA auf die Primary IPs des Servers.
6. **Server-Domain** im Panel anlegen ([server-domains.md](../handbuch/admin/server-domains.md), Platzhalter nur eine Ebene).
7. **Öffentliche Adresse** im Panel eintragen (*System, Server, Öffentliche Adresse*): IPv4, IPv6 und Hostname; die Seite braucht Mail und DNS, Web im Tunnel nicht ([entwicklungs-host.md](entwicklungs-host.md), Abschnitt Mail).
8. **PTR setzen** (Abschnitt 8) und Mail-Server im Panel einrichten.

## 8. Mail auf Hetzner

1. **Reverse DNS:** Console, Server, **Networking**, PTR neben **IPv4 und IPv6** auf den **Mail-Hostnamen** (`mail.<Basisdomain>`). Der A-/AAAA-Eintrag dieses Namens muss auf dieselbe IP zeigen (FCrDNS), sonst lehnen viele Empfänger ab. Standard-Namen von Hetzner (`static.….clients.your-server.de`) **nicht** lassen.
2. **Ausgehend Port 25:** Hetzner sperrt 25 **und 465** auf Cloud-Servern. Zwei Wege:
   - **Entsperrung beantragen:** Console, Limit-Anfrage, Verwendungszweck angeben (eigener Mail-Server für Hosting-Kunden, SPF/DKIM/DMARC/PTR gesetzt, Abuse-Kontakt). Voraussetzung laut Hetzner: **ein Monat Kunde und erste Rechnung bezahlt**; Einzelfallentscheidung. Bis dahin Weg 2.
   - **Smarthost** (Relay, nur ausgehend): `p-mail`, *Ausgehend: smarthost* mit **Port 587** (nicht 465: der ist ebenfalls gesperrt). Zugangsdaten nur in der Zelle (`/etc/postfix/relay_passwd`, 0600). Eingehend (25 von außen, 993) funktioniert über die öffentliche IP trotzdem; die Sperre gilt **ausgehend**.
3. **Eingehend:** Firewall (Abschnitt 5) mit `--mail`; `node.ports.set` im Panel leitet die Ports nach `p-mail`.
4. **Zertifikat:** zunächst selbstsigniert ([mail.md](../platform/mail.md)); Mail-Programme warnen.
5. **Prüfen:** `mail.selftest`, dazu ein externer Test (SPF, DKIM, DMARC, Blacklist). Neue IPs haben keine Reputation: erst wenig versenden.

## 9. Backups auf eine Storage Box

Eine Sicherung auf demselben Server schützt nicht vor dessen Verlust; Hetzner-Server-Backups/-Snapshots **erfassen das Volume nicht**. Darum: **restic** zu einer **Storage Box** (anderer Standort als der Server, wenn möglich). Zielverwaltung: [externe-sicherungen.md](../handbuch/admin/externe-sicherungen.md). Die Daten sind schon vor dem Versand von restic verschlüsselt; die Box sieht nur Blöcke.

1. Storage Box bestellen; in der Console **SSH-Unterstützung** (Port 23) einschalten.
2. **Unterkonto** für OpenNexus mit eigenem Verzeichnis anlegen (nie das Hauptkonto). Unterkonten haben ihr eigenes Verzeichnis; der Host-Schlüssel der Box wird beim Anlegen des Ziels im Panel geprüft (Fingerabdruck).
3. **Eigenes SSH-Schlüsselpaar** für diesen Zweck erzeugen, den öffentlichen Teil im OpenSSH-Format (Port 23) hinterlegen, das Passwort des Unterkontos nicht für den Betrieb verwenden.
4. Im Panel ein Sicherungsziel **SFTP** auf `uXXXXX-subY@uXXXXX-subY.your-storagebox.de`, **Port 23**. (Hostname des Unterkontos: laut Hetzner-Seite gibt es `uXXXXX-subX.your-storagebox.de`; das Doku-Kapitel zum Zugriff nennt keinen eigenen Namen: im Console-Eintrag des Unterkontos nachsehen, **ungeprüft**.)
5. **Wiederherstellung testen**: ein Backup zählt erst nach dem Restore-Test (Konzeptregel).

**Warum Nur-Anhängen (append-only) wichtig ist (N5):** Wer den Host übernimmt, hat die Zugangsdaten zum Backup-Ziel. Kann er damit löschen oder überschreiben, löscht ein Angreifer (oder ein Verschlüsselungstrojaner) auch die Sicherungen. Das Löschen alter Stände (`restic forget`) braucht bei uns darum die **zweite Signatur** und läuft nicht automatisch.

**Ehrlich zum Stand bei Hetzner:**

- Ein **schreibgeschütztes** Unterkonto-Verzeichnis (Hetzner-Funktion) verbietet Löschen **und** Schreiben: für den **Schreiber** (restic) unbrauchbar, nur für einen Prüf-/Restore-Benutzer sinnvoll.
- **Hartes append-only** gibt es bei der Storage Box **nicht als offizielle Funktion**. Hetzner beschreibt `borg --append-only`, nennt aber selbst, dass ein eingeschränkter Client Archive nur als gelöscht **markieren** kann. Für restic ist ein Eintrag `command="rclone serve restic --stdio --append-only <Repo>"` in `authorized_keys` auf Port 23 **nur aus Community-Quellen** belegt (gist.github.com/mildsunrise/743b17d376c4d416aee238034edbbe36), **nicht von Hetzner dokumentiert**; Hetzners Seite nennt zwar restic über Rclone/SSH, aber keine Befehlsbeschränkung. Vor Einsatz: Verhalten mit der eigenen Rclone-Version testen und **Restore prüfen**.
- **Verlässlich** ist die zweite Schicht: **Storage-Box-Snapshots** (manuell oder automatisch, je Tarif 10 bis 40 Plätze). Snapshots lassen sich in der Console/API verwalten, nicht über die Sitzung des Schreibers (Folgerung aus der fehlenden Shell, **ungeprüft**). Also: nächtlich restic, danach (Zeitplan der Box) Snapshots, mehrere Generationen.
- Wer mehr braucht: ein **zweites Ziel** bei einem anderen Anbieter mit Objektsperre (S3 Object Lock), wie in [externe-sicherungen.md](../handbuch/admin/externe-sicherungen.md) beschrieben.

## 10. Überwachung und Updates

- **Überwachung:** Panel (Prüfungen, Alarme, Baseline `node.baseline`), dazu **extern**: Uptime-Prüfung der Panel-URL und der Mail-Ports von einem anderen Anbieter, damit auch der Ausfall des ganzen Servers auffällt. In Hetzner: Console-Graphen (CPU, Disk, Netz) und optional Benachrichtigung per E-Mail.
- **System-Updates:** `unattended-upgrades` (cloud-init) holt Debian-Sicherheitsupdates **ohne Neustart**. Kernel-Updates verlangen einen Neustart: monatlich im Wartungsfenster, vorher Zellen-Snapshots/Backup prüfen. `needrestart`/`/var/run/reboot-required` beachten.
- **OpenNexus-Updates:** Software-Update-Center im Panel ([software-update-center.md](../handbuch/admin/software-update-center.md)), Zellen-Updates über nexusd. Den nexusd-Austausch auf einem echten Host **nicht** mit `--dev-redeploy` machen (Wegwerf-Host-Option, siehe [entwicklungs-host.md](entwicklungs-host.md)).
- **Hetzner-Backups/Snapshots:** als zusätzliche Sicherheit für die **Systemplatte** sinnvoll (Snapshot vor großen Änderungen), aber **ohne Volume** und deshalb nie Ersatz für restic.
- **Vergrößern:** Server-Rescale und Volume-Vergrößerung sind möglich; nach einem Rescale muss die Partition der Systemplatte im Rescue-System vergrößert werden (laut Hetzner-FAQ).

## 11. Später: das OS-Image auf Hetzner

[`components/os-image`](../../components/os-image/README.md) (mkosi, dm-verity, UKI, A/B über `systemd-sysupdate`) ist **nie gebaut und gebootet**. Offene Fragen für Hetzner Cloud:

- Cloud-Server booten im Regelfall per BIOS/Standardimage von Hetzner. Ob ein **UKI mit Secure Boot und Verity** dort bootet, ist **ungeprüft**.
- Wege zu einem eigenen Image: **Rescue-System** (`components/os-image/installer/rescue-install.sh` schreibt das Image auf die Platte, **löscht alles**), **Snapshot** eines so vorbereiteten Servers als eigenes Image (Hetzner-API lädt keine Images hoch; Drittwerkzeug `hcloud-upload-image`), oder ISO-Wunsch beim Support.
- **Verschachtelte Virtualisierung** brauchen Incus-Systemcontainer nicht; ein Test des Images in einer VM **auf** Cloud geht nicht.

Bis dahin: Debian 13 plus `host-setup.sh`. Ein Wechsel auf das Image bedeutet Neuinstallation und Zurückspielen aus restic.

## Checkliste

1. [ ] Debian 13 x86 in der Console gesehen, Typ gewählt (Abschnitt 2), Standort gewählt
2. [ ] SSH-Schlüssel in der Console, Admin-IPs bekannt
3. [ ] Firewall angelegt (`hcloud-firewall.sh`, Modus, Mail, Freigabe-Port)
4. [ ] Server mit `cloud-init.yaml` (Platzhalter ersetzt) und Volume
5. [ ] Volume unter `/var/lib/opennexus` eingehängt, `fstab` gesetzt
6. [ ] `host-setup.sh --dry-run`, dann ausführen (Abschnitt 7), neu angemeldet, `health` ok
7. [ ] `install-panel.sh` (ADR-0022)
8. [ ] Cloudflare/DNS, Server-Domain, öffentliche Adresse im Panel
9. [ ] PTR für IPv4 und IPv6; Mail: Port-25-Antrag **oder** Smarthost auf 587
10. [ ] Storage-Box-Unterkonto, SFTP-Ziel, **Restore-Test**, Snapshots der Box
11. [ ] Überwachung extern, Update-Rhythmus festgelegt
12. [ ] Abnahmetests T-xx bestanden, **dann erst** Kundendaten
