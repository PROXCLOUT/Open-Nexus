# Einzelbetrieb (nur mein Server, keine Kunden)

Wie Sie Kunden, Abonnements und Zahlung ausschalten, wenn der Server nur Ihnen gehört.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11-29): Einstellung, Sperren der ausgeblendeten Bereiche, direkte Projektanlage und Wiederherstellung sind getestet.

## Worum geht es?

OpenNexus OS ist ein Panel für Kunden, Abonnements und Zahlung. Läuft auf dem Server nur Ihr eigenes Hosting, brauchen Sie davon nichts. Im **Einzelbetrieb** verschwinden diese Bereiche, und Sie legen Projekte direkt an.

## Einschalten

1. Öffnen Sie **Einstellungen › Allgemein** (Betreiber).
2. Schalten Sie **Einzelbetrieb (nur mein Server, keine Kunden)** ein und speichern Sie.
3. Das Panel zeigt zuerst, was passiert, und fragt nach. Danach bestätigen Sie mit Ihrem Passwort oder Passkey (erneute Anmeldung).

Was dann geschieht:

- **Ausgeblendet** sind Kunden, Abonnements, Servicepläne, Abrechnung (Stripe), Store-Preise und die Kundenstandards in den Einstellungen. Auch aus der Übersicht und der Befehlspalette (`Strg K`) verschwinden sie.
- Das Panel legt **einmal** einen internen Kunden „Eigene Projekte“ mit einem **unbegrenzten, nie abgerechneten Abonnement** an. Sie sehen es nicht und müssen nichts auswählen.
- **Neues Projekt** legt das Projekt direkt an, ohne Abonnement-Auswahl.
- **Grenzen und Kapazität des Servers gelten weiter.** Ein neues Projekt bekommt, wenn Sie nichts anderes angeben, 2 CPU-Kerne, 2 GB Arbeitsspeicher und 20 GB Speicher; Sie ändern das später in den Projekteinstellungen. Reicht der Platz auf dem Server nicht, lehnt das Panel die Anlage ab (`capacity.exceeded`).

## Wann das Einschalten abgelehnt wird

Gibt es andere Kunden mit aktiven Abonnements, bleibt der Schalter aus. Das Panel nennt die Kunden mit der Zahl ihrer Abonnements (Fehler `system.single_owner_blocked`). Beenden Sie die Abonnements oder löschen Sie die Kunden, dann geht es. Es wird nichts gelöscht, nur weil Sie den Schalter drücken.

## Schnittstellen im Einzelbetrieb

Die Schnittstellen der ausgeblendeten Bereiche bleiben zum **Lesen** offen (zum Beispiel `GET /customers`, `GET /subscriptions`, `GET /plans`, `GET /system/billing`). Diese Aktionen antworten mit `409 system.single_owner_mode`:

- Kunde anlegen, Abonnement anlegen, Serviceplan anlegen
- Abrechnung: Einstellungen speichern, Verbindung prüfen, Preise zuordnen und abgleichen, Zahlungsseiten, Kundenportal

`GET /me` meldet `singleOwnerMode`, `GET /system/single-owner-mode` den Zustand mit den Kunden, die das Einschalten verhindern. Projekte entstehen mit `POST /projects` (nur im Einzelbetrieb; sonst `409 system.single_owner_mode_off`).

## Wieder ausschalten

Schalter aus, speichern, erneut anmelden. Alles ist wieder da. Der interne Kunde bleibt als **normaler, sichtbarer Kunde „Eigene Projekte“** erhalten, samt seinen Projekten; Sie können ihn umbenennen oder, wenn er leer ist, löschen. Wieder einschalten verwendet denselben Kunden (es wird nichts doppelt angelegt).

## Gut zu wissen

- Die Änderung ist im Protokoll (`settings.section.changed`, Feld `singleOwnerMode`).
- Der Einzelbetrieb ist keine Sicherheitsgrenze zwischen Kunden: Es gibt keine. Wollen Sie später Kunden aufnehmen, schalten Sie ihn aus.
- Siehe auch [Globale Einstellungen](globale-einstellungen.md), [Kunden und Abonnements](kunden-und-abonnements.md) und [Abrechnung mit Stripe](abrechnung-stripe.md).
