# Verträge (Contracts)

Verbindliche Schnittstellen zwischen den Komponenten. Änderungen hier **zuerst**, dann im Code.

| Datei | Zwischen | Inhalt |
|---|---|---|
| [openapi.yaml](openapi.yaml) | UI/CLI ↔ Control Plane | Öffentliche REST-API v1 (Kunden, Abonnements, Services, Domains, Server, Automatisierungen, KI, KI-Gateway) — einzige Quelle; UI-Typen werden daraus generiert |
| [nexusd-ops.md](nexusd-ops.md) | Control Plane ↔ nexusd (je Node) | Signierte, typisierte Host-Operationen; Node verbinden; Zellen-Umzug |
| [update-feed.md](update-feed.md) | Update-Server ↔ Control Plane | Signierter Update-Feed, Kanäle, Benachrichtigung |
| [events.md](events.md) | Control Plane intern, Webhooks, Automatisierungen | Ereigniskatalog: eine Liste für Benachrichtigungen, Webhooks und Automatisierungs-Auslöser |
| [webhooks.md](webhooks.md) | Control Plane ↔ Kunden-Systeme | Zustellung: E-Mail, ausgehende Webhooks (CloudEvents, Signatur), Ruhezeiten; eingehende Webhooks (HMAC) |
| [i18n.md](i18n.md) | alle | Mehrsprachigkeit: Schlüssel statt Text |

## Konventionen der API

- Basis `/api/v1`; das KI-Gateway für Kunden liegt bei `/ai/v1` (außerhalb, Bearer = KI-Schlüssel).
- Alle Sammlungen: `page`, `perPage` (≤ 100), `q`, `sort` und Antwort `{items, total, page, perPage}`.
- Zerstörende Aktionen: „Planen, dann bestätigen“ (`confirm`); Fehler: problem+json mit stabilem `code`.
- Jede Operation hat `x-capability` (nötige Fähigkeit); Zuordnung Rolle → Fähigkeit: [control-plane.md](../docs/architecture/control-plane.md).
- Linting: `npx -y @redocly/cli@1 lint contracts/openapi.yaml` (nur Stilwarnungen erlaubt).

## Ports (lokale Entwicklung)

| Dienst | Adresse |
|---|---|
| nexusd | `127.0.0.1:7701` (Produktion: Unix-Socket `/run/nexusd/nexusd.sock`) |
| Control Plane | `127.0.0.1:8080` |
| UI (Vite) | `127.0.0.1:5173`, leitet `/api` an `:8080` weiter |
