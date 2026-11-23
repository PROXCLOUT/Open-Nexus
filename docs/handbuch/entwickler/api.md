# API

So sprechen Sie die öffentliche REST-API an: Anmeldung, Tokens, Plan-und-Bestätigen, Listen, Fehler und Webhooks prüfen.

> Stand: verfügbar (Entwicklungsstand) für Anmeldung, Tokens, Listen, Aufträge, Benachrichtigungen und Webhooks. Die Verwaltung von Automatisierungen, KI und Sicherheitszentrale ist in Umsetzung.

## Worum geht es?

Die API ist die einzige Schnittstelle. Das Panel, die CLI und jede Ihrer Anwendungen nutzen dieselben Endpunkte. Es gibt keine versteckten Wege. Die vollständige Beschreibung ist die [OpenAPI-Datei](../../../contracts/openapi.yaml). Sie können sie in jedem Werkzeug öffnen, das OpenAPI versteht.

## Grundlagen

| Thema | Regel |
|---|---|
| Basis-Adresse | `https://<panel>/api/v1` |
| Format | JSON, Zeiten in RFC 3339, UTC |
| Kennungen | ULIDs, 26 Zeichen, Großbuchstaben |
| Authentifizierung | `Authorization: Bearer <token>` |
| Fehler | RFC 9457, `application/problem+json`, mit stabilem `code` |

Nicht sichtbare Ressourcen liefern `404`. Sichtbare, aber nicht erlaubte Aktionen liefern `403 auth.forbidden`.

## Anmelden und Token

```sh
curl -sS -X POST https://panel.example.org/api/v1/auth/login \
  -H 'Content-Type: application/json' \
  -d '{"email":"dev@example.org","password":"…"}'
```

Die Antwort enthält ein Token. Es gilt nur für diesen Zugang und hat eine begrenzte Lebensdauer (höchstens 90 Tage). Erstellen Sie für Programme eigene API-Tokens in Ihren Benutzereinstellungen und widerrufen Sie sie, wenn Sie sie nicht mehr brauchen. Ein Token erscheint nur einmal.

Die Anmeldung ist bei vielen Fehlversuchen gebremst (`429 auth.too_many_attempts`, mit `Retry-After`).

## Listen

Jede Sammlung akzeptiert:

| Parameter | Bedeutung |
|---|---|
| `page` | Seite, ab 1. |
| `perPage` | Einträge je Seite, Standard 25, höchstens 100. |
| `q` | Freitextsuche. |
| `sort` | Feld aufsteigend, `-feld` absteigend. |

Die Antwort hat diese Form:

```json
{ "items": [ … ], "total": 42, "page": 1, "perPage": 25 }
```

```sh
curl -sS "https://panel.example.org/api/v1/services?perPage=50&sort=-createdAt" \
  -H "Authorization: Bearer $NEXUS_TOKEN"
```

## Plan, dann bestätigen

Zerstörende oder weitreichende Aktionen laufen in zwei Schritten.

1. Senden Sie die Anfrage **ohne** `confirm` oder mit `"confirm": false`. Die Antwort (`200`) enthält einen **Plan**. Nichts passiert.
2. Senden Sie dieselbe Anfrage mit `"confirm": true`. Die Antwort (`202`) enthält einen **Auftrag** und den Header `Location: /api/v1/jobs/{id}`.

```sh
# Plan
curl -sS -X POST https://panel.example.org/api/v1/services/$SERVICE/rollback \
  -H "Authorization: Bearer $NEXUS_TOKEN" -H 'Content-Type: application/json' \
  -d '{"deploymentId":"01J…","confirm":false}'

# Bestätigen
curl -sS -X POST https://panel.example.org/api/v1/services/$SERVICE/rollback \
  -H "Authorization: Bearer $NEXUS_TOKEN" -H 'Content-Type: application/json' \
  -H "X-Nexus-Reauth: $REAUTH" \
  -d '{"deploymentId":"01J…","confirm":true}'
```

Bei Aktionen mit Versionsbindung, etwa Updates, verlangt die Bestätigung zusätzlich das Feld `version` aus dem Plan.

## Erneute Bestätigung

Sensible Aktionen verlangen den Header `X-Nexus-Reauth`. Den Wert holen Sie mit `POST /auth/reauth`. Er gilt nur kurz und nur für Ihre Sitzung. Fehlt er, antwortet der Server mit `403 auth.reauth_required`.

## Aufträge

Asynchrone Arbeit liefert `202` mit einem Auftrag. Den Status fragen Sie ab mit `GET /jobs/{id}`. Ein fehlgeschlagener Auftrag nennt im Feld `error` den Code und die Parameter. Einmalig lesbare Geheimnisse (etwa ein neues Datenbankpasswort) stehen im Ergebnis nur beim ersten Abruf.

## Fehler

```json
{
  "type": "about:blank",
  "title": "Kontingent erreicht",
  "status": 409,
  "code": "limit.exceeded",
  "params": { "limit": "maxServices", "max": 3 }
}
```

Verlassen Sie sich auf `code`, nicht auf `title`. Der Titel ist übersetzt und kann sich ändern. Eine Liste der Codes steht im [Katalog](../../../contracts/i18n.md) und in der [Fehlerbehebung](../admin/fehlerbehebung.md).

## Webhooks prüfen

Ein ausgehender Webhook ist signiert. Prüfen Sie den rohen Anfragetext mit dem Secret. Beispiele in PHP und Node.js stehen in [Benachrichtigungen und Webhooks](../admin/benachrichtigungen-und-webhooks.md#signatur-prüfen). Das Beispiel dort gilt für alle Ereignisse, der Ablauf ist überall gleich:

```text
1. Rohen Body lesen (nicht vorher parsen)
2. HMAC-SHA256 mit dem Secret berechnen
3. Mit "sha256=<hex>" aus X-Nexus-Signature zeitkonstant vergleichen
4. Bei Abweichung 401, sonst 2xx sofort antworten
5. Verarbeitung im Hintergrund, Duplikate über die id erkennen
```

## Gut zu wissen

- Die UI nutzt nur diese API. Jede Funktion, die Sie im Panel sehen, ist auch hier verfügbar.
- Geheimnisse (Passwörter, Tokens, Schlüssel) erscheinen nur einmal. Speichern Sie sie sofort.
- Das KI-Gateway hat eine eigene Basis-Adresse, siehe [KI-Gateway](ki-gateway.md).

## Wenn etwas nicht klappt

| Antwort | Bedeutung | Nächster Schritt |
|---|---|---|
| `401 auth.unauthorized` | Token fehlt oder ist abgelaufen. | Neu anmelden oder neues Token erstellen. |
| `403 auth.reauth_required` | Erneute Bestätigung fehlt. | Holen Sie den Wert über `POST /auth/reauth`. |
| `422 validation.failed` | Eingabe ist ungültig. | Das Feld `params` nennt das betroffene Feld. |
| `429` | Zu viele Anfragen. | Warten Sie den Wert `Retry-After`. |
| `501 feature.not_available` | Die Funktion ist noch nicht umgesetzt. | Siehe den Stand auf der jeweiligen Seite. |
