# Rechnungen und Zahlung

Wie Ihr Abonnement bezahlt wird, wo Sie Rechnungen finden und was bei einer ausbleibenden Zahlung passiert.

> Stand: umgesetzt, bisher nur gegen simulierte Antworten des Zahlungsdienstes getestet (Entwicklungsstand 2026-11). Die Seite gibt es nur, wenn Ihr Betreiber die Abrechnung eingerichtet hat; sonst steht dort ein Hinweis, dass Ihr Hosting manuell abgerechnet wird.

## Worum geht es?

Ihr Abonnement kostet einen festen Betrag je Monat oder Jahr. Bezahlt wird über den Zahlungsdienst Stripe. Im Panel sehen Sie Ihren Plan, die nächste Rechnung, Ihre Rechnungen und den Zahlungsstatus. Rechnungen, Steuern und Belege stammen vom Zahlungsdienst; das Panel zeigt sie nur an.

## Was Sie sehen

- Je Abonnement den **Plan**, den **Preis**, das **Datum der nächsten Rechnung** und ob die Zahlung in Ordnung ist.
- Ihre **Rechnungen** mit Nummer, Datum, Betrag, Status und Links zum PDF und zur Online-Ansicht.
- Eine Zusammenfassung Ihrer **Zahlungsart** (Marke, letzte vier Ziffern, Ablauf). Mehr speichert das Panel nie.
- Den Hinweis, ob der Stand frisch ist. Antwortet der Zahlungsdienst gerade nicht, sehen Sie den zuletzt gespeicherten Stand mit einem Hinweis; Ihre Websites laufen weiter.

## Rechnungsadresse und USt-IdNr.

Auf Ihrer Rechnung stehen Ihre Anschrift und, wenn Sie eine haben, Ihre USt-IdNr. Unter **Abrechnung** sehen Sie die Karte **Rechnungsadresse**; mit **Bearbeiten** ändern Sie sie selbst, als Inhaber oder Administrator Ihres Kontos.

1. Tragen Sie Straße, Postleitzahl, Ort und Land ein, zum Beispiel „Musterstraße 1“, „1010“, „Wien“, Österreich.
2. Tragen Sie die USt-IdNr. mit Länderkürzel ein, zum Beispiel `ATU12345678`. Leerzeichen und Punkte sind egal. Das Kürzel muss zum Land der Adresse passen (Griechenland: `EL`).
3. Speichern Sie. Das Panel prüft das Format, fragt aber nicht online bei der EU nach.

Das Panel gibt die Angaben an den Zahlungsdienst weiter. Neue Rechnungen zeigen sie; bereits gestellte Rechnungen ändern sich nicht. Klappt die Übertragung nicht, steht neben der Karte „Nicht übertragen“; Ihre Angaben sind trotzdem gespeichert, und beim nächsten Speichern wird es erneut versucht.

## Schritt für Schritt: Plan kaufen oder wechseln

1. Öffnen Sie **Abrechnung** und wählen Sie **Plan kaufen oder wechseln**.
2. Wählen Sie Plan und Intervall (Monat oder Jahr). Für einen neuen Kauf geben Sie dem Abonnement einen Namen. Möchten Sie ein bestehendes Abonnement wechseln, wählen Sie es aus.
3. Sie wechseln zur **Seite des Zahlungsdienstes** und bezahlen dort. Kartendaten geben Sie nie im Panel ein.
4. Sie kommen zurück ins Panel. Die Seite sagt „Wir prüfen Ihre Zahlung“ und fragt den bestätigten Stand ab. Das Abonnement erscheint erst, wenn der Zahlungsdienst die Zahlung bestätigt hat, meist nach wenigen Sekunden. Ein Klick oder die Adresse beim Zurückkommen ändern nichts.

Planwechsel eines bezahlten Abonnements bestätigen Sie auf der Seite des Zahlungsdienstes; die neuen Limits gelten, sobald der Zahlungsdienst den neuen Preis bestätigt hat.

## Schritt für Schritt: Zahlungsart ändern oder kündigen

1. Öffnen Sie **Abrechnung** und wählen Sie **Zahlung und Rechnungen verwalten**.
2. Sie gelangen in das **Kundenportal des Zahlungsdienstes**. Dort ändern Sie Karte, Rechnungsadresse oder kündigen zum Ende des bezahlten Zeitraums.
3. Zurück im Panel aktualisiert sich der Stand.

Das dürfen Inhaber und Administratoren Ihres Kunden. Mitarbeiter des Betreibers öffnen diese Seiten nie in Ihrem Namen.

## Ablauf bei ausbleibender Zahlung

```text
Zahlung schlägt fehl
    │   Sie erhalten eine Nachricht mit Link zur Zahlung; oben im Panel erscheint ein Hinweis
    ▼
Karenzzeit läuft (Standard 14 Tage)   ──► Ihre Daten bleiben vollständig, Ihre Websites laufen weiter
    │   Erinnerungen an den eingestellten Tagen, eine Vorwarnung kurz vor dem Ende
    ▼ Karenzzeit abgelaufen
Der Betreiber fragt beim Zahlungsdienst nach, ob wirklich nicht bezahlt wurde
    │   bezahlt → nichts passiert
    ▼ nicht bezahlt
Abonnement wird pausiert
    │   • Websites werden angehalten, Domains zeigen eine Hinweisseite
    │   • Daten, Sicherungen und Einstellungen bleiben erhalten
    ▼ Zahlung geht ein
Abonnement wird wieder freigegeben
```

Eine ausbleibende Zahlung führt nie zu Datenverlust. Eine Löschung braucht immer eine eigene, angekündigte Frist. Eine Pause durch den Betreiber oder durch Sie selbst hebt eine Zahlung nicht auf.

## Gut zu wissen

- Der Zahlungsstatus kommt nur vom Zahlungsdienst (bestätigte Meldung oder aktive Abfrage), nie aus einem Klick im Panel.
- Kartendaten gelangen nie auf unsere Server.
- Steuern berechnet der Zahlungsdienst; das Panel zeigt sie nur an.

## Wenn etwas nicht klappt

| Problem | Nächster Schritt |
|---|---|
| Die Zahlung wurde abgelehnt. | Öffnen Sie **Zahlung und Rechnungen verwalten** und hinterlegen Sie eine andere Zahlungsart. |
| Nach dem Bezahlen fehlt das Abonnement. | Warten Sie eine Minute; die Rückkehrseite fragt weiter nach. Dauert es länger, melden Sie sich über [Hilfe anfordern](hilfe-anfordern.md) mit dem Zahlungsbeleg. |
| Ihr Abonnement ist pausiert, obwohl Sie bezahlt haben. | Die Freigabe folgt, sobald der Zahlungsdienst die Zahlung meldet. Sonst [Hilfe anfordern](hilfe-anfordern.md). |
| Sie finden keine Rechnung. | Prüfen Sie den Zeitraum. Rechnungen stehen auch im Kundenportal des Zahlungsdienstes. |
| „Es läuft schon ein Bezahlvorgang.“ | Schließen Sie den offenen Bezahlvorgang ab oder warten Sie bis zu 30 Minuten. |

Für Betreiber: [Abrechnung mit Stripe](../admin/abrechnung-stripe.md).
