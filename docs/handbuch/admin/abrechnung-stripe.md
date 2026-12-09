# Abrechnung mit Stripe

Wie Sie den Zahlungsdienst Stripe anbinden, Preise zuordnen, Webhooks einrichten und den Zahlungsverzug steuern.

> Stand: umgesetzt, bisher nur gegen simulierte Stripe-Antworten getestet (Entwicklungsstand 2026-11); ein Lauf mit einem echten Stripe-Testkonto steht noch aus. Eine Selbstregistrierung gibt es nicht (seit 2026-12-06 entfernt, HP-10); Kunden legt der Betreiber an. Das Modul **Abrechnung** ist ab Werk aus (Einstellungen › Module); Rechnungsversand, Steuerregister und Mahnschreiben bleiben bei Stripe.

## Worum geht es?

Ihre Kunden zahlen Abonnements über Stripe. OpenNexus OS hält nur den Plan, den geprüften Zahlungsstatus und die Zuordnung. Zahlung, Rechnungen, Steuern und Belege liegen bei Stripe. Kartendaten berühren Ihr Panel nie: Karten werden nur auf den von Stripe gehosteten Seiten eingegeben.

## Grundsätze

- **Connector statt Nachbau:** Ohne aktivierte Anbindung gibt es keine Abrechnung; Pläne vergeben Sie dann von Hand.
- **Zahlungsstatus nur aus geprüfter Quelle:** Der Status kommt aus einem signierten Webhook oder aus einer aktiven Abfrage bei Stripe, nie aus der Adresse, mit der der Browser vom Bezahlen zurückkommt.
- **Sperren, nie löschen:** Zahlungsverzug hält Dienste an. Daten, Sicherungen und Einstellungen bleiben unbegrenzt erhalten.

## Einrichtung

1. Legen Sie in Stripe einen **eingeschränkten Schlüssel** (`rk_test_…`) an. Er braucht Schreibrechte für Kunden, Abonnements, Produkte, Preise, Checkout- und Portal-Sitzungen sowie Leserechte für Rechnungen und Zahlungsmittel.
2. Öffnen Sie **Abrechnung → Einstellungen**. Wählen Sie den Modus **Test**, tragen Sie Währung, Steuerverhalten und Rechnungspräfix ein und speichern Sie den Schlüssel. Er wird verschlüsselt abgelegt und danach nie wieder angezeigt, nur Anfang und die letzten vier Zeichen. Speichern verlangt Ihr Passwort erneut.
3. Tragen Sie in Stripe unter *Entwickler → Webhooks* die **Webhook-Adresse** aus den Einstellungen ein (`…/api/v1/billing/webhooks/stripe`). Abonnieren Sie genau diese Ereignisse: `checkout.session.completed`, `customer.subscription.created`, `.updated`, `.deleted`, `invoice.paid`, `invoice.payment_failed`, `invoice.finalized`, `customer.updated`. Kopieren Sie das **Signaturgeheimnis** (`whsec_…`) in die Einstellungen.
4. Aktivieren Sie in Stripe das **Kundenportal** (Zahlungsmittel ändern, Kündigung zum Periodenende, Planwechsel erlauben).
5. Klicken Sie **Verbindung prüfen**. Das Panel fragt `GET /v1/account` bei `api.stripe.com` ab und zeigt Konto und Modus.
6. Ordnen Sie unter **Preise** jedem Serviceplan einen Preis je Intervall zu (siehe unten).
7. Spielen Sie einen Testkauf mit einer Teststripe-Karte durch. Erst danach wechseln Sie auf **Live** und wiederholen die Schritte mit Live-Schlüsseln. Der Wechsel setzt alle Preiszuordnungen zurück, weil Test und Live getrennte Daten haben; im Testmodus zeigt die Oberfläche dauerhaft ein Kennzeichen.

Die Felder der Einstellungen: Schlüssel und Signaturgeheimnis (schreibgeschützt), Modus, Währung (z. B. `eur`), Steuerverhalten (Stripe Tax automatisch oder aus, Preise inklusive Steuer), Rechnungspräfix, Karenzzeit, Erinnerungstage, Vorwarnung und Abgleich-Intervall. Jedes Feld hat Hinweis, Hilfe und Beispiel direkt am Feld.

## Preise zuordnen

Je Serviceplan und Intervall (Monat, Jahr) gibt es einen Preis in Stripe. Zwei Wege:

- **Bestehenden Preis verknüpfen:** Preis-ID (`price_…`) eintragen. Das Panel prüft bei Stripe, dass der Preis aktiv, wiederkehrend, für das richtige Intervall und in der eingestellten Währung ist.
- **Neu anlegen lassen:** Betrag eintragen und Preis-ID leer lassen. Das Panel legt Produkt und Preis bei Stripe an und liest sie zur Kontrolle zurück. Bestehende Preise werden nie verändert.

Nur Pläne mit einem Preis im Status *ok* sind kaufbar. **Preise abgleichen** liest alle Preise erneut (archiviert, Währung geändert). Bestehende Abonnements ändern sich dadurch nicht.

## Wie Kunden kaufen und wechseln

- Der Kunde wählt Plan und Intervall und wird zur **Stripe-Bezahlseite** geleitet. Das Abonnement entsteht im Panel erst, wenn der **Webhook** die Zahlung bestätigt (oder der Abgleich sie nachholt). Das Panel prüft dabei Sitzung, Kunde, Plan und Preis gegen den eigenen Eintrag.
- **Planwechsel** eines bezahlten Abonnements geschehen im Kundenportal von Stripe (Anteilsberechnung nach Ihrer Portal-Konfiguration). Die Limits wechseln erst, wenn ein verifizierter Webhook den neuen Preis bestätigt.
- Löschen Sie ein bezahltes Abonnement, wird es bei Stripe **zum Periodenende gekündigt** (keine Rückerstattung, kein sofortiger Abbruch). Eine Kündigung durch den Kunden im Portal sperrt zum Periodenende.
- Manuelle Planänderungen durch Sie am bezahlten Abonnement sind erlaubt, erzeugen aber bei der nächsten Abstimmung eine Abweichung, damit Sie den Preis bei Stripe nachziehen.

## Webhooks

Jede Meldung wird geprüft: Signatur über den unveränderten Körper (HMAC-SHA256, Zeitstempel höchstens 5 Minuten alt, Vergleich in konstanter Zeit). Ungültige Meldungen werden mit 401 abgewiesen, zu viele ungültige je Adresse mit 429. Gültige Meldungen werden nach ihrer Ereignis-ID **nur einmal** verarbeitet; Wiederholungen antworten `duplicate`. Ältere Meldungen überschreiben nie einen neueren Stand. Das Panel liest das betroffene Objekt zusätzlich per API nach, bevor es etwas entscheidet. Der Körper wird nie gespeichert; **Abrechnung → Webhook-Ereignisse** zeigt nur Kennung, Art, Zeit und Ergebnis. Ein Geheimnis, das Sie ersetzen, gilt 24 Stunden parallel weiter (Rotation).

## Ablauf bei ausbleibender Zahlung

```text
invoice.payment_failed / Status past_due   → Benachrichtigung an Kunde und Betreiber, Karenzzeit beginnt
Erinnerungen an den eingestellten Tagen     → Vorwarnung vor Ablauf
Karenzzeit abgelaufen                       → aktive Abfrage bei Stripe (immer, vor jeder Folge)
   Stripe: bezahlt/aktiv                    → zurück auf aktiv, keine Folge
   Stripe: past_due oder unpaid             → Abonnement wird pausiert (Grund: Zahlung)
Zahlung geht ein (Webhook oder Abgleich)    → Abonnement wird wieder freigegeben
```

Pausieren bedeutet: Dienste stoppen, Domains zeigen eine Sperrseite; **nichts wird gelöscht**. Zahlung hebt nur eine Sperre aus Zahlungsgründen auf, nie eine Sperre durch Sie oder den Kunden. Ist Stripe nicht erreichbar oder der Schlüssel ungültig, wird **nicht** gesperrt (die Uhr ruht). Der Zeitgeber `nexus:billing:run` läuft alle paar Minuten und erledigt Erinnerungen, Vorwarnung, Abfrage und Sperre.

## Ihre Übersichten

- **Übersicht:** Umsatz je Monat (Näherung aus Stripe-Daten, jährliche Preise anteilig), Zahl der Abonnements je Status, Zahlungsverzug, Karenzzeiten, offene Abweichungen.
- **Kunden und Zahlungen:** Zahlungsstand je Kunde und Abonnement; oben die **Zahlungsausfälle** mit Karenzende. „Öffnen“ zeigt die Seite des Kunden (nur lesend: Sie öffnen keine Bezahlseiten im Namen von Kunden).
- **Abgleich:** liest alle verknüpften Abonnements und offene Bezahlsitzungen bei Stripe, korrigiert verpasste Ereignisse und meldet Unterschiede als Befund unter *Sicherheit → Befunde*. Eine Abweichung allein sperrt nie.

## Was Sie tun müssen

- Die Einrichtung im Testmodus abschließen, bevor Sie live gehen.
- Das Portal in Stripe aktivieren und die Webhook-Ereignisse genau wie oben abonnieren.
- Zahlungsausfälle regelmäßig ansehen und Befunde zur Abweichung bearbeiten.

## Wenn etwas nicht klappt

| Symptom | Ursache | Nächster Schritt |
|---|---|---|
| Verbindung prüfen zeigt „Schlüssel ungültig“. | Schlüssel widerrufen oder eingeschränkt. | Neuen Schlüssel mit den genannten Rechten anlegen und speichern. |
| „Modus passt nicht“. | `sk_live` im Testmodus oder umgekehrt. | Modus und Schlüssel angleichen. |
| Webhook-Ereignisse zeigen 401 in Stripe. | Falsches Signaturgeheimnis oder Uhr des Servers weicht ab. | Geheimnis neu kopieren; Serverzeit prüfen. |
| Kunde hat bezahlt, Abonnement fehlt. | Webhook nicht angekommen. | **Abgleich** starten; der Kunde kann auf der Rückkehrseite „Zahlung prüfen“ nutzen. |
| Plan „nicht kaufbar“. | Kein gültiger Preis zugeordnet. | Unter **Preise** zuordnen oder neu anlegen lassen. |
| Abonnement pausiert, obwohl bezahlt. | Zahlung noch nicht gemeldet. | **Abgleich** starten; die Freigabe folgt, sobald Stripe „bezahlt“ bestätigt. |

Die Sicht des Kunden: [Rechnungen und Zahlung](../kunden/rechnungen-und-zahlung.md).
