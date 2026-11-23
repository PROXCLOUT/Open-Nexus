# ADR-0008: Eingebaute Automatisierungen (eigene Engine), n8n/Activepieces im Katalog

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ersetzt | — |

## Kontext

Betreiber und Kunden wollen Abläufe automatisieren, ähnlich wie mit n8n: „Wenn die Seite ausfällt, Logs prüfen und Bescheid geben“ oder „Jeden Montag eine Staging-Kopie erstellen“. n8n steht unter der Sustainable Use License und ist damit nicht OSI-Open-Source; im AGPL-Kern darf es nicht eingebaut sein. Fremde Engines wie Activepieces bringen schwere Zusatzdienste mit und kennen die Rechte und das Plan-und-Bestätigen-Modell der Plattform nicht.

## Entscheidung

Eine **schlanke, eingebaute Engine** in der Control Plane:

```text
Automatisierung (gehört einem Abonnement oder der Plattform)
  Auslöser   Plattform-Ereignis (gleiche Schlüssel wie Benachrichtigungen, z. B. service.health_failed),
             eingehender Webhook (signiert), Zeitplan (Cron)
  Schritte   linear, mit Bedingungen (wenn/sonst):
             - api      Aktion der öffentlichen API (mit den Rechten des Besitzers)
             - http     Anfrage nach außen (nur https, SSRF-Schutz)
             - notify   Benachrichtigung / E-Mail
             - ai       KI-Schritt: Logs lesen, einschätzen, zusammenfassen (ADR-0009)
             - approval Mensch bestätigt den Plan (Pflicht vor zerstörenden API-Aktionen)
  Lauf       protokolliert pro Schritt (Eingabe, Ausgabe, Dauer, Fehler), wiederholbar
```

- Läuft auf Messenger (PostgreSQL-Queue); es gibt keinen zusätzlichen Dienst.
- Gespeichert wird JSON (Definition, versioniert). Der Editor ist ein visueller Schritt-Editor (Liste/Fluss) im Panel; Vorlagen werden mitgeliefert.
- Sicherheit: Eine Automatisierung handelt nie mit mehr Rechten als ihr Besitzer. Zerstörende Aktionen brauchen einen `approval`-Schritt. Secrets werden referenziert und nie im Klartext gezeigt. Logs und KI-Ausgaben sind Daten, keine Anweisungen.
- **n8n und Activepieces** stehen als 1-Klick-Services im Katalog bereit und nutzen die OpenNexus-API über Tokens. Sie sind für Power-User gedacht und kein Kernbestandteil.

## Alternativen

- **Nur n8n im Katalog:** wenig Code, aber nicht integriert (Rechte, Audit, Plan und Bestätigen) und nicht OSI-Open-Source.
- **Activepieces einbetten:** MIT, bringt aber Node, PostgreSQL und Redis als zusätzlichen Plattformdienst mit.

## Konsequenzen

- Neue API-Ressourcen `/automations` und `/automations/{id}/runs`, dazu Ereignistypen als öffentlicher Vertrag ([contracts/](../../contracts/README.md)).
- Der Funktionsumfang bleibt bewusst klein: keine Schleifen und keine Code-Schritte im Kern. Wer mehr braucht, nutzt den Katalog-Service.
