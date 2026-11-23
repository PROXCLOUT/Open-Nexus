# Komponente: OS-Image

Unveränderliches OpenNexus-OS-Basisimage.

| | |
|---|---|
| Status | Geplant — Stufe 0 |
| Technik | Debian 13, mkosi, dm-verity, UKI, systemd-sysupdate A/B |
| Spezifikation | [docs/architecture/os-image.md](../../docs/architecture/os-image.md) |

## Geplante Artefakte

- ISO/USB
- Cloud-Image
- Rescue-Installer-Skript
- Signierte Update-Payloads für Kanäle `stable` / `candidate` / `edge`

## Akzeptanz Stufe 0

Image bootet in VM und auf Mietserver; A/B-Update mit erzwungenem Rollback nachweisbar.
