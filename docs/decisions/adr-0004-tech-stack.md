# ADR-0004: Technologie-Stack (Kern)

| | |
|---|---|
| Status | angenommen (Frontend-Annahme offen) |
| Datum | 2026-11-23 |
| Konfidenz | gemischt — siehe Tabelle |
| Quelle | Gesamtkonzept Kap. 0.1, 5–8 |

## Entscheidung

| Schicht | Wahl | Konfidenz |
|---|---|---|
| OS-Basis | Debian 13, mkosi, A/B, dm-verity | `[Wahrscheinlich]` |
| Virtualisierung | Incus (Proxmox optionaler Adapter) | `[Wahrscheinlich]` |
| Zustand | ZFS | `[Wahrscheinlich]` (Lizenz prüfen) |
| Agent | Go (`nexusd`) | `[Wahrscheinlich]` |
| Control Plane | Symfony, PostgreSQL (+ Messenger als Queue) | `[Wahrscheinlich]` |
| UI | Vue 3 + TypeScript, nur öffentliche API | `[Geraten]` / Annahme — Alternative Twig+UX offen |
| Edge | Caddy + Coraza | `[Wahrscheinlich]` |
| Mail | Postfix + Dovecot + Rspamd (Stalwart als Alternative, ADR-0014) | `[Sicher]` Existenz / `[Wahrscheinlich]` Vorsicht 1.0 |
| Observability | VictoriaMetrics + VictoriaLogs | `[Wahrscheinlich]` |
| Lizenz | AGPL-3.0 | `[Wahrscheinlich]` |

## Konsequenzen

Schlanke Ein-Node-Defaults; schwere Bausteine (OpenBao, externes IdP, Multi-Node) erst wenn nötig. Frontend-Entscheidung vor Stufe-1-UI finalisieren — siehe [open-decisions.md](open-decisions.md).
