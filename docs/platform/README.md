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
| Öffentliche Ports von Diensten (Spieleserver) | [service-ports.md](service-ports.md) | 1 |
| Build | [build.md](build.md) | 2 |
| KI | [ai.md](ai.md) | 4 (A/B), 5 (C) |

Regel: Bausteine hinter **Adaptern**, Rückfallebene benannt (siehe Gesamtkonzept Risiken „Junge Bausteine“).

## Plattformzellen auf der Test-VM

Adressen aus der Zellenbrücke `10.77.0.0/24` (Gateway `.1`, Plattformzellen `.2` bis `.9`, Projektzellen ab `.10`; Stand 2026-11-29, Details in [status.md](../status.md)):

| Zelle | Adresse | Aufgabe | Stand auf der Test-VM |
|---|---|---|---|
| `p-edge` | .2 | Caddy, Eingang über Cloudflare Tunnel | läuft |
| `p-ssh` | .5 | SSH/SFTP-Gateway ([ADR-0023](../decisions/adr-0023-ssh-gateway-reverse-proxy.md)) | Gateway neu gebaut, auf dem Host noch nicht abgenommen |
| `p-scan` | .6 | ClamAV und YARA | läuft, Signatur-Update geprüft |
| `p-panel` | .7 | Produktions-Panel (Caddy, PHP-FPM, Worker, PostgreSQL, [ADR-0022](../decisions/adr-0022-control-plane-production.md)) | nicht installiert; auf der Test-VM läuft der Dev-Stack |
| `p-ai` | .8 | lokale KI, Ollama ([ADR-0026](../decisions/adr-0026-lokale-ki-plattformzelle-p-ai.md)) | ab Werk aus; auf dem Host eingerichtet, Modell geladen |

`p-dns` (.3, PowerDNS, [dns.md](dns.md)) und `p-mail` (Postfix, Dovecot, Rspamd, [mail.md](mail.md)) sind weitere Plattformzellen; `p-mail` hat keine feste Adresse in den Unterlagen.
