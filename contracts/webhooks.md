# Vertrag: Webhooks und Benachrichtigungszustellung

Jede Benachrichtigung (Schlüssel + Parameter, siehe [i18n.md](i18n.md)) wird nach dem Anlegen zentral verteilt (`App\Notification\Dispatcher`, aufgerufen von `Notifier`). Kanäle:

| Kanal | Empfänger | Status |
|---|---|---|
| E-Mail | Benutzer, in der Sprache des Empfängers | umgesetzt |
| Webhook | Webhook-Endpunkt | umgesetzt |
| Push | Gerät | **nicht Teil dieses Stands** (braucht Geräteregistrierung und Zustelldienst) |

Zustellung läuft asynchron über Messenger (Transport `delivery`, Worker: `messenger:consume async delivery`) und ist **idempotent je (Benachrichtigung, Kanal, Empfänger)**.

## E-Mail

- Empfänger nach Zielgruppe: `operator` → Betreiber; `customer` → Inhaber des Projekts; `developer` → Mitglieder mit Fähigkeit `site.deploy`.
- Pro Benutzer: `GET/PUT /api/v1/me/notification-settings` (`email.enabled`, `email.minSeverity`, `quietHours`).
- **Ruhezeiten** (`start`, `end`, IANA-`timezone`, darf über Mitternacht gehen): Nachrichten mit Schweregrad `info`/`warning` werden bis zum Ende der Ruhezeit zurückgehalten; `critical` wird immer sofort gesendet.
- Betreff und Text kommen aus `notification.<schlüssel>.subject` und `.body` (Control Plane, `translations/messages.*.yaml`), Platzhalter `{param}`. Unbekannte Schlüssel fallen auf `notification.generic.*` zurück. Neuer Benachrichtigungsschlüssel = neue Einträge in allen vier Sprachen.

## Webhooks

Anlegen: `POST /api/v1/projects/{projectId}/webhooks` (Fähigkeit `project.manage`) bzw. plattformweit `POST /api/v1/system/webhooks` (Betreiber, `system.update`).

```json
{ "url": "https://example.org/hooks/nexus", "events": ["update.*", "maintenance.scheduled"] }
```

- `url`: nur `https`. Ziele in privaten, Loopback-, Link-Local- und reservierten Bereichen (inkl. IPv4-mapped IPv6 und 100.64.0.0/10) werden mit `422 webhook.url_forbidden` abgelehnt. Die Prüfung wird bei **jeder Zustellung** wiederholt; verbunden wird nur mit der geprüften IP (kein DNS-Rebinding), Weiterleitungen werden nicht verfolgt. Nur Entwicklung: `NEXUS_WEBHOOK_ALLOW_PRIVATE=1` erlaubt `http` und private Ziele (in `prod` wirkungslos).
- `events`: genauer Schlüssel (`update.applied`), Präfix (`update.*`) oder `*`.
- Antwort enthält einmalig `secret` (`whsec_…`). Es wird nie wieder ausgegeben.
- Projekt-Webhooks erhalten Ereignisse des Projekts, aber **keine** reinen Betreiber-Ereignisse; plattformweite erhalten alles, was sie abonnieren.

### Ereignis (CloudEvents 1.0, strukturierter JSON-Modus)

`POST` mit `Content-Type: application/cloudevents+json`:

```json
{
  "specversion": "1.0",
  "id": "01JD3…",
  "source": "urn:opennexus:control-plane",
  "type": "org.opennexus.maintenance.scheduled",
  "time": "2026-11-23T08:00:00Z",
  "datacontenttype": "application/json",
  "data": { "key": "maintenance.scheduled", "params": { "start": "2026-11-24T03:00:00Z" }, "severity": "info", "projectId": "01JD3…" }
}
```

`id` ist die Benachrichtigungs-ID und eignet sich zur Deduplizierung. `data.params` ist sprachneutral (Schlüssel + Parameter, keine Sätze). Weitere Header: `X-Nexus-Delivery` (= `id`), `X-Nexus-Signature`.

### Signatur prüfen

`X-Nexus-Signature: sha256=<hex>` ist HMAC-SHA256 über den **rohen Anfragetext** mit dem Webhook-Secret.

```php
$expected = 'sha256='.hash_hmac('sha256', $rawBody, $secret);
if (!hash_equals($expected, $_SERVER['HTTP_X_NEXUS_SIGNATURE'] ?? '')) { http_response_code(401); exit; }
```

```js
const expected = 'sha256=' + crypto.createHmac('sha256', secret).update(rawBody).digest('hex')
if (!crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(header))) return res.sendStatus(401)
```

### Zustellung und Wiederholung

- Zeitlimit 5 Sekunden; Erfolg ist jede 2xx-Antwort.
- Bei Fehler (Netzwerk, Zeitüberschreitung, Nicht-2xx) wiederholt Messenger mit wachsendem Abstand: nach 1 min, 5 min, 25 min, 2 h (insgesamt 5 Versuche). Nicht erlaubte Ziele werden nicht wiederholt.
- Der letzte Versuch steht am Webhook: `lastDelivery` = `{at, ok, httpStatus, error, consecutiveFailures}`; `error` ist ein technischer Code (`timeout`, `transport`, `http_<status>`, `url_forbidden`).
