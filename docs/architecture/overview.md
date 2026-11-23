# Architektur-Übersicht

Quelle: Gesamtkonzept Kapitel 5 und 8.

## Schichten

```text
┌──────────────────────────────────────────────────────────────────┐
│ Studio (Kunde) · Workbench (Entwickler) · Operator (Betreiber)   │
│ API · CLI · MCP · Webhooks · Terraform                           │
├──────────────────────────────────────────────────────────────────┤
│ Control Plane (eigene Systemzelle)                               │
│ Symfony-API · PostgreSQL · Job-Worker · Reconciler · Identity    │
├──────────────────────────────────────────────────────────────────┤
│ Plattformzellen: Edge · DNS · Mail · KI · Backup · Metrik · Build│
├──────────────────────────────────────────────────────────────────┤
│ Projektzellen: [Projekt A] [Projekt B] [Projekt C] …             │
│ je eigenes Dateisystem, Netz, Limits, Container-Engine           │
├──────────────────────────────────────────────────────────────────┤
│ nexusd (Host-Agent) · Incus · ZFS · nftables · WireGuard         │
├──────────────────────────────────────────────────────────────────┤
│ Unveränderliches Basis-Image (Debian 13) · signiert · A/B        │
└──────────────────────────────────────────────────────────────────┘
```

## Kernentscheidungen

| Entscheidung | Wahl | Warum |
|---|---|---|
| Auslieferung | Eigenes OS-Image | Kein Drift, atomare Updates |
| Isolation | Zelle pro Projekt (Incus) | Nachbar darf nie sichtbar sein |
| Container | Engine **pro** Projektzelle | Kein geteilter Docker-Socket |
| Edge | Caddy (+ Coraza) | API-Konfiguration, ACME |
| Control Plane | Symfony + PostgreSQL | Produktlogik; Queue ohne Extra-Broker |
| Agent | `nexusd` in Go | Privilegien hart getrennt; typisierte Ops |
| UI | Vue 3, nur öffentliche API | API-first erzwungen |

## Ein Node und viele Nodes

- **Ein Node:** Normalfall — Control Plane, Plattform- und Projektzellen auf einer Maschine; muss perfekt sein.
- **Worker-Nodes:** gleiches Image, Modus „Worker“, Einmal-Token, WireGuard, nur signierte Operationen.
- **Rollen:** Web, Mail, DB, Backup, Build, KI (GPU).
- **HA:** erst nach getestetem Failover versprechen.

## Weiterlesen

- [os-image.md](os-image.md)
- [cells.md](cells.md)
- [control-plane.md](control-plane.md)
- [agent-nexusd.md](agent-nexusd.md)
