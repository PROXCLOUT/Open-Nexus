# Plattformdienste

Jeder Dienst läuft in einer **eigenen Plattformzelle** und wird ausschließlich über seine API gesteuert.

| Dienst | Dokument | Stufe (Roadmap) |
|---|---|---|
| Edge (Caddy, Coraza, Cache, Bot-Schutz) | [edge.md](edge.md), [cache-bot-protection.md](cache-bot-protection.md) | 0–1 |
| DNS (PowerDNS + Adapter) | [dns.md](dns.md) | 3 |
| E-Mail (Stalwart) | [mail.md](mail.md) | 3 |
| Datenbanken | [databases.md](databases.md) | 1 |
| Dateien / Objektspeicher | [storage.md](storage.md) | 1 / später S3 |
| Backups | [backups.md](backups.md) | 1 |
| Secrets | [secrets.md](secrets.md) | 1 / Cluster |
| Identität | [identity.md](identity.md) | 1 |
| Beobachtbarkeit | [observability.md](observability.md) | 1+ |
| SSH/SFTP | [ssh.md](ssh.md) | 1 |
| Build | [build.md](build.md) | 2 |
| KI | [ai.md](ai.md) | 4 (A/B), 5 (C) |

Regel: Bausteine hinter **Adaptern**, Rückfallebene benannt (siehe Gesamtkonzept Risiken „Junge Bausteine“).
