# API, CLI, MCP

Quelle: Gesamtkonzept Kapitel 11.

| Schnittstelle | Inhalt |
|---|---|
| **REST-API** | Versioniert; OpenAPI ist Quelle; UI wird daraus generiert |
| **Ereignisse** | Webhooks, CloudEvents, signiert, mit Wiederholung |
| **CLI `nexus`** | Kunde → Abonnement → Projekt → Umgebung → Services, Domains, Sicherungen, Jobs, Betrieb; Plan/Bestätigen, Reauth, persönliche Tokens (`/me/tokens`), MFA-Anmeldung; zweite Signatur (`x-approval`) und Passkey-Anmeldung nur im Panel — lauffähig, siehe [components/cli](../../components/cli/README.md) und [Handbuch](../handbuch/entwickler/cli.md) |
| **Projekt als Code** | `nexus.yaml`; Terraform/OpenTofu-Provider |
| **MCP-Server** | Geplant (Stufe 4), noch nicht im Code — vierte Oberfläche |
| **Standards** | OIDC, SCIM, ACME, S3, SFTP, IMAP/JMAP, Prometheus, OTel |
| **Tokens** | Pro Projekt und Fähigkeit, Ablauf, widerrufbar |

## MCP-Sicherheitsmodell

1. Standard nur lesen; Schreiben ausdrücklich freigeben
2. Planen, dann bestätigen (UI oder Passkey)
3. Zerstörendes nie ohne Mensch
4. Secrets für MCP unsichtbar (setzen/rotieren ja, lesen nein)
5. Alles im Audit („durch Agent im Auftrag von …“)
6. Eingebauter Assistent = **derselbe** Weg, kein Sonderzugang
7. Logs/Fehler = Daten, keine Anweisungen (Prompt-Injection-Schutz)

OpenAPI-Spezifikation und CLI sind im Entwicklungsstand vorhanden (Stufe 2 baut sie aus); MCP folgt in Stufe 4.
