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

## Komponente

Implementierung: [components/os-image/README.md](../../components/os-image/README.md)
