# Sicherheit

OpenNexus OS ist als Hosting-Betriebssystem ein attraktives Angriffsziel. Sicherheit ist Kernversprechen, kein Extra.

## Schwachstellen melden

Bitte **keine** öffentlichen Issues für Sicherheitslücken.

Bis ein eigener Sicherheitskontakt steht:

1. Melde vertraulich an die Projektbetreuung (Kanal folgt in [docs/governance/README.md](docs/governance/README.md)).
2. Beschreibe Betroffene Version/Komponente, Auswirkungen und reproduzierbare Schritte so knapp wie möglich.
3. Erwarte eine erste Rückmeldung innerhalb weniger Werktage, sobald der Prozess aktiv ist.

Geplant vor Version 1.0: externer Sicherheitsaudit und Bug-Bounty — siehe Gesamtkonzept Kapitel 12 und 19.

## Sicherheitsmodell (Kurz)

| Ebene | Maßnahme |
|---|---|
| Lieferkette | Reproduzierbare Images, Signaturen, SBOM |
| Boot & System | Secure Boot, Nur-Lese-Root, A/B mit Rollback |
| Host | `nexusd` mit fester Operationsliste, kein SSH als Orchestrierung |
| Mandanten | Zelle pro Projekt, getrenntes Netz |
| Daten | Verschlüsselte Datasets und Backups |
| Edge | WAF, Rate-Limits, Bot-Schutz ab Werk |
| KI | Freigabe pro Quelle, Trennung pro Projekt, Assistent ohne Secret-Zugriff |

Ausführlich: [docs/security/README.md](docs/security/README.md)

## Verantwortungsgrenze

Die Plattform sichert System und Isolation. Veraltete Anwendungscode in einer Zelle (z. B. WordPress-Plugin) bleibt unsicher — der Schaden soll aber in der Zelle bleiben. Scans und verständliche Meldungen sind Teil des Produkts.
