# Verträge (Contracts)

Verbindliche Schnittstellen zwischen den Komponenten. Änderungen hier **zuerst**, dann im Code.

| Datei | Zwischen | Inhalt |
|---|---|---|
| [openapi.yaml](openapi.yaml) | UI/CLI ↔ Control Plane | Öffentliche REST-API v1 — einzige Quelle; UI-Typen werden daraus generiert |
| [nexusd-ops.md](nexusd-ops.md) | Control Plane ↔ nexusd | Signierte, typisierte Host-Operationen |
| [update-feed.md](update-feed.md) | Update-Server ↔ Control Plane | Signierter Update-Feed, Kanäle, Benachrichtigung |
| [webhooks.md](webhooks.md) | Control Plane ↔ Kunden-Systeme | Benachrichtigungszustellung: E-Mail, Webhooks (CloudEvents, Signatur), Ruhezeiten |
| [i18n.md](i18n.md) | alle | Mehrsprachigkeit: Schlüssel statt Text |

## Ports (lokale Entwicklung)

| Dienst | Adresse |
|---|---|
| nexusd | `127.0.0.1:7701` (Produktion: Unix-Socket `/run/nexusd/nexusd.sock`) |
| Control Plane | `127.0.0.1:8080` |
| UI (Vite) | `127.0.0.1:5173`, leitet `/api` an `:8080` weiter |
