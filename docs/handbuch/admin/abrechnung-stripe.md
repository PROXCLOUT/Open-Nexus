# Abrechnung mit Stripe

Wie Sie den Zahlungsdienst Stripe anbinden, Preise zuordnen, Webhooks einrichten und den Zahlungsverzug steuern.

> Stand: in Umsetzung. Im Repository gibt es derzeit keine Stripe-Anbindung. Die Architekturentscheidung dazu (ADR-0012) ist noch nicht im Hauptzweig. Die Schritte unten beschreiben das Ziel. Details folgen.

## Worum geht es?

Ihre Kunden zahlen Abonnements über einen Zahlungsdienst. OpenNexus OS hält nur den Plan, den Status und die Zuordnung. Die Zahlung selbst, Rechnungen und Belege liegen beim Zahlungsdienst. Kartendaten verlassen den Dienst nie und gelangen nie auf Ihre Server.

## Grundsätze

- **Connector statt Nachbau:** Abrechnung ist ein Fachsystem. Die Anbindung läuft als Connector ([Gesamtkonzept, Grundsatz 9](../../vision/gesamtkonzept-volltext.md)).
- **Zahlungsstatus nur aus geprüfter Quelle:** Der Status kommt vom Zahlungsdienst, nicht aus einem Klick im Panel.
- **Keine Datenlöschung bei Zahlungsverzug:** Eine Sperre hält Dienste an, sie löscht nichts ([Festung, Schicht 2](../../vision/festung-build-store.md)).

## Einrichtung (Ziel)

1. Im Zahlungsdienst ein Testkonto anlegen und den Testmodus einrichten.
2. Im Panel die Stripe-Anbindung für den Testmodus hinterlegen. Die Schlüssel werden verschlüsselt gespeichert und danach nicht mehr angezeigt.
3. Preise der Serviceplane den Preisen im Zahlungsdienst zuordnen.
4. Den Webhook-Endpunkt im Zahlungsdienst eintragen. Die Signatur wird geprüft.
5. Einen Testkunden mit Testzahlung durchspielen.
6. Erst danach auf den Livemodus umschalten und dieselben Schritte mit Livedaten ausführen.

## Preise zuordnen

Jeder Serviceplan soll einem Preis im Zahlungsdienst zugeordnet werden. Wie Preisänderungen für bestehende Abonnements wirken, legt das Konzept noch fest. Details folgen.

## Webhooks

Der Zahlungsdienst meldet Zahlungsereignisse an das Panel. Das Panel prüft jede Nachricht über die Signatur und verarbeitet sie nur einmal. Ist die Signatur ungültig, wird die Nachricht verworfen.

## Ablauf bei ausbleibender Zahlung (Zielbild)

Die genauen Fristen legt die Betreiberseite fest. Die Reihenfolge steht hier.

```text
Zahlung schlägt fehl (Webhook des Zahlungsdienstes)
    │
    ▼
Kunde erhält Hinweis mit Link zur Zahlung
    │
    ▼
Zahlungsfrist läuft
    │   Daten bleiben vollständig, Dienste laufen weiter
    │
    ▼ Frist abgelaufen, keine Zahlung eingegangen
Abonnement wird gesperrt (customer.suspended, Grund: Zahlung)
    │   • keine neuen Anlagen
    │   • Dienste werden angehalten, nicht gelöscht
    │   • Sicherungen bleiben erhalten
    │
    ▼ Zahlung geht ein (Webhook)
Abonnement wird entsperrt (subscription.resumed)
```

Eine endgültige Löschung ist davon getrennt. Sie verlangt eine eigene, angekündigte Frist, Plan-und-Bestätigen und die zweite Signatur.

## Abgleich

Ein regelmäßiger Abgleich zwischen Panel und Zahlungsdienst ist vorgesehen. Er soll Abweichungen melden und nicht still korrigieren. Details folgen.

## Was Sie tun müssen

- Die Einrichtung im Testmodus abschließen, bevor Sie Kunden anlegen.
- Den Webhook-Endpunkt und die Signatur regelmäßig prüfen.
- Gesperrte Abonnements im Blick behalten und Kunden auf Zahlungswege hinweisen.

## Wenn etwas nicht klappt

| Symptom | Ursache | Nächster Schritt |
|---|---|---|
| Der Status im Panel weicht vom Zahlungsdienst ab. | Ein Webhook ist nicht angekommen oder ungültig. | Prüfen Sie den Webhook-Endpunkt und die Signatur. Der Abgleich holt den Stand nach. |
| Ein Abonnement ist gesperrt, obwohl bezahlt wurde. | Die Zahlung ist noch nicht verbucht. | Warten Sie auf den Abgleich, dann prüfen Sie den Zahlungsdienst. |

Die Sicht des Kunden: [Rechnungen und Zahlung](../kunden/rechnungen-und-zahlung.md).
