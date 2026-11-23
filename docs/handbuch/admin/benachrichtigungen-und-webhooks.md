# Benachrichtigungen und Webhooks

Wie Meldungen an Personen und Fremdsysteme verteilt werden, welche Empfänger es gibt und wie Sie einen Webhook sicher prüfen.

> Stand: verfügbar (Entwicklungsstand) für E-Mail, Webhooks, Ruhezeiten und die Wiederholung von Zustellungen. Push-Nachrichten sind noch nicht vorhanden. Eingehende Webhooks für Automatisierungen sind in Umsetzung.

## Worum geht es?

Jedes Ereignis im System kann an Personen (E-Mail und Panel) und an Fremdsysteme (ausgehende Webhooks) gehen. Alle drei Wege nutzen denselben Ereigniskatalog. Ein Ereignis hat einen Schlüssel, Parameter, einen Schweregrad und eine Zielgruppe ([Vertrag](../../../contracts/events.md)).

## Zielgruppen

| Zielgruppe | Empfänger |
|---|---|
| **Betreiber** | Betreiber des Servers. |
| **Kunde** | Inhaber und Admins des betroffenen Kunden. |
| **Entwickler** | Mitglieder des Abonnements mit dem Recht zum Deployen. |

Ereignisse ohne Zielgruppe gehen nur an Webhooks. Das betrifft zum Beispiel reine Plattformmeldungen, die kein Mensch lesen muss.

## E-Mail

- Jeder Benutzer stellt Versand, geringste Dringlichkeit und Ruhezeit selbst ein.
- Betreff und Text kommen aus Übersetzungsdateien. Fehlt ein Schlüssel, greift ein allgemeiner Text.
- Die Sprache richtet sich nach dem Konto des Empfängers.
- Der Versandweg ist `MAILER_DSN`. Für Tests dient `null://null`. In Produktion brauchen Sie einen echten Versandweg.

### Ruhezeiten

Ruhezeiten halten Meldungen mit Schweregrad Info oder Warnung bis zum Ende zurück. Kritische Meldungen gehen sofort. Eine Ruhezeit darf über Mitternacht gehen und hat eine Zeitzone.

## Ausgehende Webhooks

Ein Webhook ist eine HTTP-Anfrage an ein Fremdsystem, wenn ein Ereignis passiert.

### Anlegen

Abonnement-Webhooks legen Entwickler oder Kunden mit dem Recht `webhook.manage` an. Plattformweite Webhooks legen Sie als Betreiber an.

```json
{ "url": "https://example.org/hooks/nexus", "events": ["update.*", "maintenance.scheduled"] }
```

- `url`: nur `https`. Adressen in privaten, lokalen oder reservierten Netzen werden abgelehnt (`webhook.url_forbidden`). Die Prüfung wird bei jeder Zustellung wiederholt. Weiterleitungen werden nicht verfolgt.
- `events`: ein genauer Schlüssel (`update.applied`), ein Präfix (`update.*`) oder `*` für alles.
- Die Antwort enthält das Secret (`whsec_…`) **einmalig**.

Abonnement-Webhooks erhalten nur Ereignisse ihres Abonnements. Plattformweite Webhooks erhalten, was sie abonnieren.

### Format

Zugestellt wird im CloudEvents-Format 1.0 (strukturiertes JSON):

```json
{
  "specversion": "1.0",
  "id": "01JD3…",
  "source": "urn:opennexus:control-plane",
  "type": "org.opennexus.maintenance.scheduled",
  "time": "2026-11-23T08:00:00Z",
  "datacontenttype": "application/json",
  "data": { "key": "maintenance.scheduled", "params": { "start": "2026-11-24T03:00:00Z" }, "severity": "info", "ids": { "customerId": "01JD3…" } }
}
```

Die `id` eignet sich zur Deduplizierung. Der Header `X-Nexus-Delivery` enthält dieselbe ID. Die Parameter sind sprachneutral, es gibt keine fertigen Sätze.

### Signatur prüfen

Der Header `X-Nexus-Signature` hat die Form `sha256=<hex>`. Er ist HMAC-SHA256 über den rohen Anfragetext mit dem Secret. Prüfen Sie immer den **rohen** Text, nicht das bereits geparste Objekt. Vergleichen Sie mit einer zeitkonstanten Funktion.

**PHP:**

```php
$raw = file_get_contents('php://input');
$expected = 'sha256=' . hash_hmac('sha256', $raw, $secret);
$given = $_SERVER['HTTP_X_NEXUS_SIGNATURE'] ?? '';
if (!hash_equals($expected, $given)) {
    http_response_code(401);
    exit;
}
```

**Node.js:**

```js
const crypto = require('crypto')
const expected = 'sha256=' + crypto.createHmac('sha256', secret).update(rawBody).digest('hex')
const given = req.get('X-Nexus-Signature') || ''
const ok = expected.length === given.length &&
  crypto.timingSafeEqual(Buffer.from(expected), Buffer.from(given))
if (!ok) return res.sendStatus(401)
```

### Wiederholung

- Der Empfänger hat 5 Sekunden Zeit. Jede 2xx-Antwort gilt als Erfolg.
- Bei Fehlern wiederholt das System nach etwa 1, 5, 25 und 120 Minuten. Das ergibt insgesamt fünf Versuche.
- Der letzte Versuch steht am Webhook: Zeitpunkt, Ergebnis, HTTP-Status und Fehlercode (`timeout`, `transport`, `http_<status>`, `url_forbidden`).

## Eingehende Webhooks (Automatisierungen)

Eingehende Webhooks starten Automatisierungen. Der Absender signiert mit einem Zeitstempel (`X-Nexus-Timestamp`) und `X-Nexus-Signature`, berechnet über `Zeitstempel + "\n" + Body`. Die Abweichung darf höchstens 5 Minuten betragen. Details: [Automatisierungen](automatisierungen.md). Stand: in Umsetzung.

## Gut zu wissen

- Ein Webhook-Secret wird nie wieder angezeigt. Verlieren Sie es, erneuern Sie es.
- Schlägt ein Webhook wiederholt fehl, bleibt er angelegt. Prüfen Sie seinen letzten Versuch.
- Eine Zustellung läuft asynchron über den Worker. Ohne laufenden Worker kommen keine E-Mails und keine Webhooks an.

## Wenn etwas nicht klappt

| Symptom | Ursache | Nächster Schritt |
|---|---|---|
| `url_forbidden` | Das Ziel liegt in einem gesperrten Netz oder ist kein `https`. | Verwenden Sie eine öffentliche `https`-Adresse. |
| `http_401` beim Empfänger | Die Signatur wird nicht akzeptiert. | Prüfen Sie das Secret und die Prüfung auf dem Empfänger. |
| `timeout` | Der Empfänger antwortet nicht in 5 Sekunden. | Antworten Sie sofort und verarbeiten Sie im Hintergrund. |
| Keine E-Mails | Worker läuft nicht, oder der Versandweg ist falsch. | Prüfen Sie den Worker und `MAILER_DSN`. |
