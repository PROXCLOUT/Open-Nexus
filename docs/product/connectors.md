# Kunden-Hub und Connectoren

Quelle: Gesamtkonzept Kapitel 10.

## Grundsatz

OpenNexus ist **vollständig eigenständig**. Jeder Fachbereich: kleiner eingebauter Standard + Connector-Steckplatz. Aktiver Connector ersetzt den Standard; Kundensicht bleibt gleich.

| Bereich | Ohne Connector | Mit Connector |
|---|---|---|
| Kunden & Organisationen | Eigene Verwaltung | Clientportal / CRM |
| Verträge | Plan + Kontingente, PDF | Clientportal-Verträge im Studio |
| Projekte (Agentur) | Hosting-Projekte | Portal-Projekte verknüpft |
| Rechnungen & Zahlung | Keine Abrechnung; Pläne manuell | Invoice Ninja |
| Dateien | SFTP + minimaler Manager | Nextcloud |
| Aufgaben & Support | E-Mail/Webhook-Anfragen | Plane |
| Passwörter | – | Vaultwarden |
| Login | Eingebauter OIDC | Externer IdP |

## Clientportal-Connector

| Modus | Beschreibung |
|---|---|
| **A – Hub** (Empfehlung) | Studio ist die Kundenoberfläche; Connector liefert Karten |
| **B – Eingebettet** | Portal bleibt Hülle; OpenNexus als Web Components + API, SSO |

Technisch derselbe Connector. Offene Entscheidung: [open-decisions.md](../decisions/open-decisions.md).

## Connector-Vertrag

Eigener Prozess in eigener Zelle:

- **Liefert:** Karten, Listen, Deep-Links, Zustände
- **Empfängt:** Ereignisse (`project.created`, `deployment.finished`, `quota.exceeded`, …)
- **Darf anfordern:** eng begrenzte Aktionen mit eigenem Token
- Webhooks: Signatur, Dedup, Retry, Abgleich bei Lücken

Regeln: ein führendes System pro Datenart; Zahlungsstatus nur per API; vor Sperre abgleichen; nie sofort löschen; Connector-Ausfall stoppt keine Workloads.

`[Wahrscheinlich]` Connectoren als eigene Prozesse — nicht In-Prozess-Plugins mit Panel-Rechten.
