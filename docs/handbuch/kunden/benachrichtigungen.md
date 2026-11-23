# Benachrichtigungen

Welche Meldungen Sie bekommen, wie Sie sie einstellen und wann Sie nachts in Ruhe gelassen werden.

> Stand: verfügbar (Entwicklungsstand) für E-Mail, Benachrichtigungen im Panel und Ruhezeiten. Push-Nachrichten aufs Handy sind noch nicht vorhanden.

## Worum geht es?

Das System meldet Ihnen wichtige Vorgänge: ein ausgefallener Dienst, eine bestätigte Domain, eine fehlgeschlagene Sicherung. Sie entscheiden, welche Meldungen Sie per E-Mail erhalten und wann Sie nicht gestört werden möchten.

## Wo Sie Meldungen sehen

- In der **Glocke** oben im Panel: alle Meldungen, auch die älteren.
- Per **E-Mail**, in der Sprache Ihres Kontos.

Sie können eine Meldung als gelesen kennzeichnen. Ungelesene Meldungen zeigt die Glocke an.

## Schritt für Schritt: Einstellungen anpassen

1. Öffnen Sie Ihr Benutzermenü und wählen Sie **Benachrichtigungen** (die Beschriftung kann abweichen).
2. Schalten Sie E-Mails ein oder aus.
3. Wählen Sie die geringste Dringlichkeit, ab der Sie E-Mails erhalten möchten: alle Meldungen, Warnungen und Wichtiges oder nur Kritisches.
4. Richten Sie eine Ruhezeit ein. Geben Sie Beginn und Ende an, und Ihre Zeitzone.
5. Speichern Sie die Einstellungen.

## Ruhezeiten

In der Ruhezeit werden Meldungen mit geringer oder mittlerer Dringlichkeit zurückgehalten und erst am Ende gesendet. Kritische Meldungen kommen trotzdem sofort. Ein Beispiel: Ihre Ruhezeit läuft von 20:00 bis 07:00 Uhr. Eine Warnung um 23:00 Uhr kommt um 07:00 Uhr. Ein ausgefallener Dienst kommt sofort.

## Welche Meldungen Sie erhalten

Die Empfänger richten sich nach Ihrer Rolle und Ihrem Abonnement. Die wichtigsten Beispiele:

| Meldung | Wer erhält sie |
|---|---|
| Ein Dienst ist ausgefallen | Inhaber, Admins und Entwickler des Abonnements |
| Eine Domain wurde bestätigt | Inhaber und Admins |
| Eine Sicherung ist fehlgeschlagen | Inhaber, Admins und Entwickler |
| Eine Wartung ist geplant | Inhaber und Admins |
| Ihr Konto wurde über ein neues Gerät angemeldet | Sie selbst |
| Ein Support-Zugriff wurde erteilt, genutzt oder beendet | Inhaber und Admins |

Den vollständigen Katalog finden Sie im [Ereigniskatalog](../../../contracts/events.md).

## Gut zu wissen

- Kritische Meldungen werden von der Ruhezeit nicht zurückgehalten.
- Meldungen erscheinen in Ihrer Sprache. Ist eine Übersetzung nicht vorhanden, erscheint die englische Fassung.
- Entwickler können Ereignisse zusätzlich per Webhook an eigene Systeme schicken lassen. Siehe [Benachrichtigungen und Webhooks](../admin/benachrichtigungen-und-webhooks.md).

## Wenn etwas nicht klappt

- Sie bekommen keine E-Mails: Prüfen Sie den Spam-Ordner und die Einstellungen. Lassen Sie sich von Ihrem Betreiber bestätigen, dass Versand aktiv ist.
- Sie bekommen zu viele Meldungen: Erhöhen Sie die geringste Dringlichkeit oder richten Sie eine Ruhezeit ein.
- Eine Meldung erscheint ohne Text: Melden Sie es über [Hilfe anfordern](hilfe-anfordern.md).
