# Automatisierungen

Wie Sie Abläufe automatisieren, die auf Ereignisse, Webhooks oder einen Zeitplan reagieren, und wie Freigaben dabei funktionieren.

> Stand: in Umsetzung. Die Schnittstellen für Automatisierungen, Läufe, Freigaben und eingehende Webhooks sind festgelegt. Im Code antworten sie derzeit mit `501 feature.not_available`. Diese Seite beschreibt das Ziel nach [ADR-0008](../../decisions/adr-0008-automation-engine.md).

## Worum geht es?

Eine Automatisierung führt Schritte aus, wenn etwas passiert. Beispiel: „Wenn eine Website ausfällt, Logs prüfen, eine Einschätzung erstellen und den Verantwortlichen benachrichtigen.“ Die Engine ist bewusst klein gehalten. Sie ist in die Plattform eingebaut, nicht als eigener Dienst.

## Auslöser

| Auslöser | Wann er startet |
|---|---|
| **Ereignis** | Ein Plattform-Ereignis passiert, zum Beispiel `service.health_failed`. Die Schlüssel stehen im [Ereigniskatalog](../../../contracts/events.md). |
| **Webhook** | Ein Fremdsystem sendet eine signierte Anfrage an die Automatisierung. |
| **Zeitplan** | Ein Cron-Ausdruck mit Zeitzone, etwa jeden Montag um 06:00 Uhr. |
| **Manuell** | Sie starten die Automatisierung selbst. |

## Schritte

Schritte laufen der Reihe nach, höchstens 30 je Automatisierung. Es gibt diese Arten:

| Schritt | Wofür |
|---|---|
| **api** | Eine Aktion der öffentlichen API, mit den Rechten des Besitzers. |
| **http** | Eine Anfrage nach außen. Nur `https`, mit Schutz vor internen Zielen. |
| **notify** | Eine Benachrichtigung oder E-Mail. |
| **ai** | Ein KI-Schritt: Logs lesen, einschätzen, zusammenfassen. Nutzt die Zuweisung des Besitzers. |
| **approval** | Wartet auf die Bestätigung eines Menschen. |

Bedingungen (wenn und sonst) verzweigen den Ablauf. Schleifen und eigener Code sind bewusst nicht vorgesehen. Wer mehr braucht, nutzt einen Dienst aus dem Katalog.

## Platzhalter

Werte in Schritten dürfen auf Daten des Auslösers und früherer Schritte verweisen:

- `{{trigger.params.serviceId}}` oder `{{trigger.eventKey}}` für den Auslöser,
- `{{steps.<id>.output.<pfad>}}` für das Ergebnis eines früheren Schritts,
- `{{secret:NAME}}` für ein Geheimnis des Besitzers.

Geheimnisse erscheinen nie im Klartext. Ein Wert, der nur aus einem Platzhalter besteht, behält seinen Typ.

## Freigaben

Ein `approval`-Schritt hält den Lauf an und erzeugt eine Freigabe. Berechtigte Personen sehen sie unter **Freigaben** und können sie erteilen oder ablehnen.

Zerstörende API-Aktionen laufen nur mit einer genehmigten Freigabe davor. Das ist eine feste Regel. Eine Automatisierung handelt nie mit mehr Rechten als ihr Besitzer.

## Vorlagen

Der Katalog enthält mitgelieferte Vorlagen. Sie legen eine Automatisierung aus einer Vorlage an und passen Auslöser und Schritte an.

## Testen und Läufe

- **Trockenlauf:** Zeigt, was ein Lauf tun würde, ohne etwas auszuführen.
- **Manueller Lauf:** Startet die Automatisierung sofort.
- **Läufe:** Jeder Lauf protokolliert Eingabe, Ausgabe, Dauer und Fehler je Schritt.
- **Wiederholen:** Ein fehlgeschlagener Lauf lässt sich erneut starten.

Erfolgreiche Läufe erzeugen keine Ereignisse. Fehlgeschlagene Läufe erzeugen `automation.run_failed`.

## Eingehende Webhooks

Die Adresse einer Automatisierung mit Webhook-Auslöser sieht so aus: `/api/v1/hooks/{token}`. Der Absender signiert seine Anfrage mit einem Zeitstempel und einer HMAC-Signatur. Der Server lehnt Anfragen ab, deren Zeitstempel mehr als 5 Minuten abweicht. Dieselbe Signatur innerhalb von 10 Minuten wird als Duplikat verworfen. Details und Beispiele: [Benachrichtigungen und Webhooks](benachrichtigungen-und-webhooks.md).

## Sicherheit

- Eine Automatisierung handelt mit den Rechten ihres Besitzers.
- Logs und KI-Ausgaben sind Daten. Sie werden nie als Anweisung gelesen.
- Secrets werden nur referenziert.
- Eingehende Webhooks sind je Token auf 60 Anfragen pro Minute begrenzt.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `automation.invalid` (422) | Ein Schritt ist unvollständig oder falsch. | Prüfen Sie die Schrittnummer in der Fehlermeldung. |
| `automation.trigger_invalid` (409) | Der Auslöser passt nicht zur Definition. | Korrigieren Sie den Auslöser. |
| `automation.approval_required` | Eine zerstörende Aktion braucht eine Freigabe. | Ergänzen Sie einen `approval`-Schritt davor. |
| `hook.signature_invalid` (401) | Die Signatur stimmt nicht. | Prüfen Sie das Secret und die Berechnung des Absenders. |
| `hook.timestamp_stale` (401) | Der Zeitstempel ist zu alt. | Synchronisieren Sie die Uhr des Absenders. |
