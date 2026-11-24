# Verträge (Contracts)

Verbindliche Schnittstellen zwischen den Komponenten. Änderungen hier **zuerst**, dann im Code.

| Datei | Zwischen | Inhalt |
|---|---|---|
| [openapi.yaml](openapi.yaml) | UI/CLI ↔ Control Plane | Öffentliche REST-API v1 (Kunden, Abonnements, Projekte, Umgebungen, Services, Domains, Sicherheitszentrale, Audit, Store, Server, Automatisierungen, KI, KI-Gateway, globale Einstellungen, Software-Update-Center, Sammelaktionen, Abrechnung, Integrationen und Dienstkonten, Metriken, DNS, Zertifikate, Mail, Laufzeiten mit Dateimanager/Terminal/SSH, Erweiterungsbibliothek, Ingress, WAF, Einbruchsabwehr, Schadsoftware-Scan, WordPress-Toolkit, Sicherungsziele und -richtlinien, Überwachung, Schwachstellen, Sicherheits-Lagezentrum) — einzige Quelle; UI-Typen werden daraus generiert |
| [nexusd-ops.md](nexusd-ops.md) | Control Plane ↔ nexusd (je Node) | Signierte, typisierte Host-Operationen mit Akteur und zweiter Signatur; Quarantäne, Ausgangssperre, Compose-Prüfung, Ereignisstrom; Node verbinden; Zellen-Umzug; Plattform-Zellen (`p-edge|dns|mail|ssh`), Edge-/DNS-/Mail-/Ingress-Operationen, Laufzeiten, Pakete, Dateien, Terminal, SSH-Gateway, feste Argumentvektoren |
| [update-feed.md](update-feed.md) | Update-Server ↔ Control Plane | Signierter Update-Feed, Kanäle, Benachrichtigung |
| [vulnerability-feed.md](vulnerability-feed.md) | Vendor ↔ Control Plane | Signierter Schwachstellen-Feed (OSV, KEV, EPSS), Abgleich, Befunde |
| [events.md](events.md) | Control Plane intern, Webhooks, Automatisierungen | Ereigniskatalog: eine Liste für Benachrichtigungen, Webhooks und Automatisierungs-Auslöser |
| [webhooks.md](webhooks.md) | Control Plane ↔ Kunden-Systeme | Zustellung: E-Mail, ausgehende Webhooks (CloudEvents, Signatur), Ruhezeiten; eingehende Webhooks (HMAC) |
| [i18n.md](i18n.md) | alle | Mehrsprachigkeit: Schlüssel statt Text |
| [security-rules.md](security-rules.md) | Control Plane, nexusd, UI | Die 31 festen Sicherheitsregeln (Schichten, Modi, Ausnahmen) |
| [audit-events.md](audit-events.md) | Control Plane, nexusd | Versioniertes Ereignisformat, Prüfsummen-Kette, Schwärzen („nie protokolliert“), Kopie außerhalb |
| [billing.md](billing.md) | Control Plane ↔ Abrechnungs-Connector (Stripe zuerst) ↔ Zahlungsanbieter | Generischer Billing-Vertrag: Preise, Abonnement-Zustände, Mahnablauf, Webhook-Regeln, PCI SAQ-A, Selbstregistrierung ([ADR-0012](../docs/decisions/adr-0012-billing-stripe-connector.md)) |
| [integrations.md](integrations.md) | Control Plane ↔ Fremdsysteme (Plane, Client-Portal, …) | Integrationen ([ADR-0013](../docs/decisions/adr-0013-integrations.md)): eingehende Routen (Verifikation, Deduplizierung, Zustellprotokoll), ausgehende Aktionen, Ereignis-Abonnements, Datenkarten, `externalRefs`, Portal-Anmeldung (JWT), Dienstkonten, Vorlagen, Sicherheit |
| [metrics.md](metrics.md) | UI ↔ Control Plane ↔ Metrikspeicher | Verlaufsdaten für Diagramme: Metriken und Einheiten, Downsampling, Aufbewahrung, Quellen, Regel „keine Kundeninhalte“ |
| [capacity.md](capacity.md) | UI ↔ Control Plane | Kapazitätszuteilung je Node: zuteilbar, zugeteilt, genutzt; Was-wäre-wenn-Vorschau, Warnungen, Überschreiten nur per Ausnahme, anonymisierte Kundensicht |
| [support-access.md](support-access.md) | UI/CLI ↔ Control Plane | Support-Freigaben und „Als Kunde ansehen“ (Impersonation): Ablauf, Modi `view`/`act`, nie mehr Rechte als der Zielbenutzer, verbotene Aktionen, Audit, Einstellungen |
| [software-and-bulk.md](software-and-bulk.md) | UI/CLI ↔ Control Plane | Update-Center (N12), Sammelaktionen (Plan, Eltern-/Kind-Jobs), globale Einstellungen |
| [security-ops.md](security-ops.md) | UI/CLI ↔ Control Plane ↔ nexusd | Sicherheits-Betrieb ([ADR-0016](../docs/decisions/adr-0016-security-ops-stack.md)): Fähigkeiten, WAF (Coraza/CRS, eigene SecLang-Regeln), Einbruchsabwehr (CrowdSec/Fail2Ban), ClamAV-/YARA-Scan mit Berichtsschema, Messwerten und Anpassung, Ressourcenhinweise, WordPress, Sicherungsziele (restic, 3-2-1), Überwachung, CVE-Abgleich, Lagezentrum (Karte, Live-Strom, Lagebericht) |
| [error-states.md](error-states.md) | Control Plane, UI | Fehlerzustände: Ursache, Beleg, nächster Schritt (`diagnosis`) |

## Konventionen der API

- Basis `/api/v1`; das KI-Gateway für Kunden liegt bei `/ai/v1` (außerhalb, Bearer = KI-Schlüssel).
- Alle Sammlungen: `page`, `perPage` (≤ 100), `q`, `sort` und Antwort `{items, total, page, perPage}`.
- Zerstörende Aktionen: „Planen, dann bestätigen“ (`confirm`); Fehler: problem+json mit stabilem `code`. Ausnahme (sofort wirksam, ohne Plan, weil sie nur Zugriff beenden und nichts zerstören): Sitzung beenden, andere Sitzungen beenden, API-Token widerrufen, Support-Freigabe widerrufen, Join-Token widerrufen; ebenso Löschen unbenutzter Pläne und Modellregistrierungen (nur bei 0 Verweisen). Projekte und Umgebungen werden zuerst nur markiert (`pending_deletion`).
- Sicherheits-Erweiterungen je Operation: `x-reauth` (Header `X-Nexus-Reauth`), `x-content` (Support-Freigabe für Betreiber), `x-approval` (zweite Signatur, von nexusd geprüft); siehe [control-plane.md](../docs/architecture/control-plane.md).
- Kennungen statt Namen: nexusd adressiert Zellen und Services nur über `c-<ulid>` bzw. `s-<ulid>`.
- `AuditEvent` und WebAuthn-JSON behalten ihre vorgegebenen Schlüsselschreibweisen (snake_case bzw. W3C); alle anderen API-Objekte sind camelCase.
- Weitere Erweiterungen: `x-item-capability` (Fähigkeit je Aktion/Elementart bei Sammelaktionen, wird je Element geprüft); `x-reauth` an Operationen mit mehreren Feldern/Aktionen ist **bedingt** (Beschreibung nennt, wann). Sammelaktionen: höchstens 200 Elemente, `planHash` bindet Plan und Bestätigung.
- Jede Operation hat `x-capability` (nötige Fähigkeit); Zuordnung Rolle → Fähigkeit: [control-plane.md](../docs/architecture/control-plane.md).
- Linting: `npx -y @redocly/cli@1 lint contracts/openapi.yaml` (nur Stilwarnungen erlaubt).

## Ports (lokale Entwicklung)

| Dienst | Adresse |
|---|---|
| nexusd | `127.0.0.1:7701` (Produktion: Unix-Socket `/run/nexusd/nexusd.sock`) |
| Control Plane | `127.0.0.1:8080` |
| UI (Vite) | `127.0.0.1:5173`, leitet `/api` an `:8080` weiter |
