# Komponente: OS-Image

Unveränderliches OpenNexus-OS-Basisimage (Debian 13, mkosi, dm-verity, UKI, systemd-sysupdate A/B).

| | |
|---|---|
| Status | Konfiguration und Build-Skripte vorhanden, statisch geprüft. **Nie gebaut, nie gebootet.** |
| Spezifikation | [docs/architecture/os-image.md](../../docs/architecture/os-image.md) (Layout, Update, Rollback) |

## Inhalt

| Pfad | Zweck |
|---|---|
| `mkosi.conf`, `pins.json` | Debian-Snapshot, Pakete, UKI/Verity/Secure Boot, gepinnte Versionen |
| `mkosi.repart/` | Partitionen beim Bau (ESP, `usr` A + Verity + Signatur, `usr` B leer, `root`) |
| `mkosi.pkgmngr/` | apt-Quelle und Pin für cloudflared |
| `rootfs/` | Dateien im Image: Units, sysupdate-Transfers, Kanäle, Laufzeit-`repart.d`, Skripte (`health-gate`, `firstboot`, `set-channel`, `issue`) |
| `build.sh` | `check`, `stage`, `build`, `publish <kanal>` |
| `installer/rescue-install.sh` | Rescue-Installer für Mietserver |
| `validate_test.go` | statische Prüfung (kein Root) |

## Prüfen ohne Root

`make check` (go vet, Tests): parst mkosi-, repart-, sysupdate- und Unit-Dateien (Pflichtschlüssel, gepinnte Versionen, Snapshot = `SOURCE_DATE_EPOCH`, cloudflared-Fingerabdruck wie in `scripts/host-setup.sh`, GPT-Typen, Muster von Quelle und Ziel, Kanäle gleich `contracts/update-feed.md`, Härtung von `nexusd.service`, Firewall vor Incus, Gesundheitstor an `boot-complete.target`), sucht Geheimnisse/Schlüsseldateien und führt `bash -n` aus. Das beweist Konsistenz, **nicht** dass das Image baut oder bootet.

## Bauen (Maschine mit Root, mkosi >= 25, Netz)

1. Edge-Caddy bauen und signieren: `make -C ../edge-caddy build sign`.
2. Schlüssel bereitstellen (nie ins Repo): `OPENNEXUS_SB_KEY/_CERT`, `OPENNEXUS_VERITY_KEY/_CERT`, `NEXUS_STORE_PUBKEY`, `OPENNEXUS_VERSION=0.3.0`.
3. `sudo -E ./build.sh build`. Erwartete Ausgaben in `build/out/`: `opennexus-os.raw(.zst)` (Gesamtimage), `.efi` (UKI), `.usr-x86-64*.raw` (Slot-Inhalte), `.roothash`, Manifest (JSON).
4. Kanal veröffentlichen: `OPENNEXUS_GPG_KEY=<id> ./build.sh publish candidate`; Verzeichnis hochladen, danach den Feed-Eintrag signieren (Update-Feed-Vertrag).
5. USB: `dd if=opennexus-os.raw of=/dev/sdX bs=4M conv=fsync`; Cloud: `qemu-img convert -O qcow2`; Mietserver: `installer/rescue-install.sh`.

Vor dem ersten Bau zu prüfen: die gepinnte cloudflared-Version (`pins.json`), Optionsnamen von mkosi (`--source-date-epoch`, `--verity-key`, `--extra-tree`) und das Verhalten von `Label=usr_%A`/`@u` bei sysupdate; nichts davon ließ sich ohne Root prüfen. Die Update-Domain `updates.opennexus.example` ist ein Platzhalter.

## Abnahme in einer VM (offen)

1. **Boot:** Image in QEMU/OVMF (Secure Boot mit eigenem Schlüssel) starten; `veritysetup status usr`, `bootctl status`, `nft list table inet opennexus`, `systemctl is-active nexusd incus`; Konsole zeigt Fingerabdruck und Beitritts-Anleitung.
2. **Update A→B:** Kanal-Verzeichnis (Version N+1) lokal per HTTPS bereitstellen; `systemd-sysupdate update`; neuer Slot B und UKI `…+3.efi`; Neustart bootet N+1, Gesundheitstor besteht, Zähler verschwindet (`bootctl list`), `os-release` zeigt N+1.
3. **Erzwungenes Rollback:** in N+1 vor dem Update `echo <N+1> > /etc/opennexus/force-gate-fail` (oder nexusd stoppen und maskieren); nach Update und Neustart scheitert das Tor, nach 3 Versuchen bootet N (Slot A) von selbst; `bootctl list` zeigt N+1 als bad.
4. **Manipulation:** ein Byte in Slot B ändern: der Start dieses Slots scheitert an dm-verity, Rollback wie oben.
