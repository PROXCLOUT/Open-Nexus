# Roadmap — Stufen 0–5

Quelle: Gesamtkonzept Kapitel 17.

Jede Stufe endet mit einem System, das jemand wirklich benutzt.

| Stufe | Inhalt | Fertig, wenn … |
|---|---|---|
| **0 – Beweis** | Image bootet, A/B + Rollback, nexusd erzeugt Zelle, Caddy routet, PHP-Site + Compose-Stack, Dichte mit 100 Zellen | Kernthese auf Mietserver gemessen trägt |
| **1 – Web** | Control Plane, Studio + Operator, Websites (PHP modern/Legacy, statisch), Domains, Zertifikate, MariaDB, SFTP, Snapshots + externes Backup, Restore-Test, Passkeys, Cache-/Bot-Profile ab Werk | Laie in 10 Min. Website + Domain online und zurücksetzen |
| **2 – Entwickler** | Git, Dockerfile/Compose, Previews, Logs, Rollback mit Daten, Dienste-Katalog, API vollständig, CLI | Coolify-Nutzer vermisst nichts Wesentliches |
| **3 – Mail & DNS** | Mail-Zelle, Postfächer, Zustellbarkeits-Ampel, PowerDNS + Adapter, Webmail | 30 echte Postfächer, 4 Wochen ohne Zustellprobleme |
| **4 – Umzug & Connectoren** | Plesk-Importer, Connector-Vertrag, Clientportal, Invoice Ninja, Nextcloud, Plane, MCP, KI A+B | Realer Plesk-Server vollständig abgelöst |
| **5 – Größe** | Multi-Node, Replikation, Failover, VMs, GPU-Nodes, KI C, White-Label, Terraform, Marktplatz | Node-Ausfall ohne Datenverlust überstanden |

## Zeitrahmen `[Wahrscheinlich]`

- 2–3 Personen: Stufe 0–2 ≈ 12 Monate; 3–4 im zweiten Jahr
- Allein/nebenbei: nur 0–1 in einem Jahr

**Abweichung Concept v1.0:** Geschäfts-Integrationen hinter Mail und Importer — zuerst ohne Portal überzeugen.

Nächster konkreter Plan: [first-30-days.md](first-30-days.md).

Ideen ohne Stufe: [backlog.md](backlog.md).
