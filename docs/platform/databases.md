# Datenbanken

Quelle: Gesamtkonzept Kapitel 7.4.

- **MariaDB** und **PostgreSQL** als verwaltete Ressourcen
- **Valkey** als Cache `[Wahrscheinlich]` (klare BSD-Lizenz statt Redis)
- Nie öffentlich erreichbar; außen nur Freigabeliste oder Tunnel
- Zeitpunktgenaue Wiederherstellung (Binlog/WAL), automatische Dumps, Restore in neue DB zum Vergleichen
- Zugangsdaten nie anzeigen — Injektion in die Zelle; Rotation per Klick
