# API, CLI, MCP

Quelle: Gesamtkonzept Kapitel 11.

| Schnittstelle | Inhalt |
|---|---|
| **REST-API** | Versioniert; OpenAPI ist Quelle; UI wird daraus generiert |
| **Ereignisse** | Webhooks, CloudEvents, signiert, mit Wiederholung |
| **CLI `nexus`** | Alles aus der API (`deploy`, `logs`, `restore`, …) — lauffähig, siehe [components/cli](../../components/cli/README.md) |
| **Projekt als Code** | `nexus.yaml`; Terraform/OpenTofu-Provider |
| **MCP-Server** | Eingebaut — vierte Oberfläche |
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
