# Unveränderliches Basis-Image

Quelle: Gesamtkonzept Kapitel 5.

## Basis

| Baustein | Entscheidung | Konfidenz |
|---|---|---|
| Basis | Debian 13 „Trixie“, minimal | `[Wahrscheinlich]` |
| Image-Bau | Reproduzierbar mit **mkosi**, signiert | `[Wahrscheinlich]` |
| Root-FS | Nur lesbar, **dm-verity** | `[Sicher]` |
| Boot | Unified Kernel Image, Secure Boot, TPM-gebundene Schlüssel | `[Wahrscheinlich]` |
| Updates | A/B-Partitionen, **systemd-sysupdate**, Rollback bei fehlgeschlagenem Health-Check | `[Wahrscheinlich]` |
| Zustand | Nur auf **ZFS**: Dataset pro Projekt, verschlüsselt, Quota | `[Wahrscheinlich]` |
| Kanäle | `stable`, `candidate`, `edge` | |
| Shell | Standard keine; Break-Glass zeitlich begrenzt, protokolliert | `[Wahrscheinlich]` |

## Installationswege

1. ISO/USB (eigene Hardware)
2. Cloud-Image (VPS)
3. **Rescue-Installer** (wichtigster Weg für Mietserver)
4. Ersteinrichtung im Browser (&lt; 10 Minuten: Passkey, Hostname, Domain, Backup-Ziel)

**Bewusst nicht:** Installation als Paket auf bestehendes Debian.

## Risiko ZFS

`[Sicher]` ZFS steht unter CDDL und ist nicht im Linux-Kernel. Praktisch etabliert (Ubuntu, Proxmox), rechtlich vor Veröffentlichung prüfen. Ausweichlösung: btrfs mit weniger Funktionsumfang.

## Konkretes Layout (Stand Q9, Konfiguration — nie gebaut, nie gebootet)

Quelle: `components/os-image/`. x86-64, Debian 13 aus einem **gepinnten** `snapshot.debian.org`-Stand (`pins.json`), `SOURCE_DATE_EPOCH` = Snapshot-Tag.

| Partition (GPT-Typ) | Inhalt |
|---|---|
| `esp` (512 MiB) | systemd-boot, UKIs unter `/EFI/Linux/opennexus-os_<version>+<tries>-<done>.efi` |
| `usr` Slot A / `usr-verity` / `usr-verity-sig` | `/usr` (erofs, nur lesbar), dm-verity-Hashbaum, Signatur des Wurzelhashs |
| `usr` Slot B / `usr-verity` / `usr-verity-sig` | zunächst `_empty`, wird von `systemd-sysupdate` beschrieben |
| `root` (ext4, wächst) | `/etc`, `/var`, Incus-Daten, Knotenschlüssel; ein ZFS-Pool pro Projekt folgt separat (Lizenzfrage oben) |

Das UKI enthält Kernel, Initrd, Kommandozeile und den Verity-Wurzelhash; es wird für Secure Boot signiert. **Schlüssel (Secure Boot, Verity, GPG des Herausgebers) liegen nie im Repository**, sondern kommen zur Bauzeit aus der Umgebung (`build.sh`). Kein sshd, kein sudo, kein apt im Betrieb.

**Inhalt:** Incus, nftables, systemd-sysupdate/-repart/-boot/-ukify, cloudflared (aus Cloudflares Quelle, nur dieses Paket, Version und Schlüssel-Fingerabdruck gepinnt wie in `scripts/host-setup.sh`), `nexusd` und `nexus-relay` (aus dem Repo gebaut), der Edge-Caddy als **signiertes Artefakt** (`components/edge-caddy`; `build.sh stage` prüft Signatur und Hash und bricht sonst ab). Units: `nexusd.service` (Härtung wie Stufe A/B), `opennexus-cell-firewall.service` vor `incus.service` (sicher geschlossen), `opennexus-firstboot`, `opennexus-health-gate`.

### Updates (A/B)

Vier Transfers in `/usr/lib/sysupdate.d/` (`/usr`, Verity, Verity-Signatur, UKI) mit `Verify=yes` und `ProtectVersion=%A`; `InstancesMax=2` (laufende + neue/vorherige Version). Kanäle `stable`/`candidate`/`edge` sind Drop-ins, die `opennexus-set-channel` nach `/etc/sysupdate.d/` schreibt; Standard `stable`. **Zwei Signaturen:** der Update-Feed ([contracts/update-feed.md](../../contracts/update-feed.md), Ed25519, Control Plane) kündigt die Version an; `systemd-sysupdate` kann nur GPG und prüft `SHA256SUMS.gpg` des Kanalverzeichnisses. Beide stammen vom selben Herausgeber, `build.sh publish` erzeugt das Kanalverzeichnis; ob ein Schlüssel beide Rollen übernimmt, ist offen. `system.update.apply` (nexusd) löst `systemd-sysupdate update` aus und startet im Wartungsfenster neu — diese Verdrahtung in nexusd ist **noch nicht implementiert**.

### Rollback

1. sysupdate schreibt das neue UKI als `…+3.efi` (Boot-Counting, 3 Versuche).
2. systemd-boot zählt bei jedem Start herunter und bootet zuerst das neue UKI.
3. `opennexus-health-gate.service` (Pflicht von `boot-complete.target`) prüft bis zu 180 s: Zellen-Firewall geladen (`nft list table inet opennexus`), Incus und nexusd laufen. Ein noch nicht eingerichteter Knoten braucht nur die Firewall.
4. Bestanden: `systemd-bless-boot` entfernt den Zähler. Nicht bestanden: der Zähler bleibt, das Tor startet bei aktivem Boot-Counting neu; nach 3 Versuchen sortiert systemd-boot das UKI als „bad“ und startet das vorherige (anderer `/usr`-Slot).

Test-Haken: steht die `IMAGE_VERSION` des laufenden Systems in `/etc/opennexus/force-gate-fail`, scheitert das Tor genau für diese Version (kann es nur schließen).

### Erstboot und Installationswege

`systemd-repart` legt fehlende Slots an und lässt `root` wachsen; `opennexus-firstboot` liest `node.conf` (Credential `opennexus.node-conf` oder ESP `/opennexus/node.conf`: `LOGIN_ORIGIN` Pflicht, optional Control-Plane-Schlüssel, Hostname, Netz), legt die geschlossene Firewall-Grundsperre an und schreibt `nexusd.env`; die Knotenschlüssel erzeugt `nexusd` beim ersten Start (privat bleiben sie auf dem Knoten). `opennexus-issue` zeigt Fingerabdruck sowie Beitritts- und Genehmiger-Befehle auf der Konsole.

| Weg | Ergebnis |
|---|---|
| ISO/USB | `opennexus-os.raw` (GPT, UEFI-bootfähig) per `dd` auf den Stick; ein echtes ISO-Format gibt es nicht |
| Cloud-Image | `opennexus-os.raw` bzw. `qemu-img convert -O qcow2`; `node.conf` per Credential |
| Rescue-Installer | `installer/rescue-install.sh` (Prüfsumme, Trockenlauf ohne `--yes-wipe`) |

## Komponente

Implementierung, Bau und VM-Abnahme: [components/os-image/README.md](../../components/os-image/README.md)
