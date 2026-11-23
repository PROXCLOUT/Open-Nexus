# ADR-0002: Zelle pro Projekt inkl. eigener Container-Engine

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Quelle | Gesamtkonzept Kap. 6, 18.1 |

## Kontext

Linux-User + chroot + PHP-FPM-Pools und Shared-Docker-Sockets sind unzureichende Isolation. Ein Exploit oder `privileged: true` trifft Nachbarn bzw. den Host.

## Entscheidung

Jedes Projekt ist eine **Incus-Zelle** (Systemcontainer oder VM) mit eigenem Dataset, Netz, Limits. Compose läuft in einer **Engine pro Zelle**, nicht auf einem geteilten Daemon.

## Alternativen

- Linux-User/chroot (verworfen: Isolationsniveau 2010)
- Ein Docker-Daemon für alle (verworfen: Socket = Generalschlüssel)

## Konsequenzen

+ Schaden bleibt in der Zelle  
+ Staging/Snapshot/Migration über ZFS natürlich  
− RAM-Grundlast pro Zelle (`[Geraten]` 30–80 MB) — Stufe 0 misst; leichte Zellen + Schlafmodus  
