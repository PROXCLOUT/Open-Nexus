# Kunden und Abonnements

So legen Sie Kunden an, buchen Abonnements, sperren und entsperren sie und verwalten Mitglieder.

> Stand: verfügbar (Entwicklungsstand) für Kunden, Abonnements, Sperren, Plan wechseln und Team. Mehrfachauswahl und Massenaktionen sind in Umsetzung.

## Worum geht es?

Ein **Kunde** ist eine Firma oder eine Person. Ein Kunde hat ein oder mehrere **Abonnements**. Das Abonnement ist die Grenze für Rechte, Kontingente und Abrechnung ([ADR-0010](../../decisions/adr-0010-project-layer-fortress.md)). Projekte, Services und Sicherungen hängen am Abonnement.

## Kunde anlegen

1. Öffnen Sie **Kunden** und legen Sie einen neuen Kunden an.
2. Geben Sie Name, Art (Firma oder Person), Kontakt-E-Mail und Sprache an.
3. Speichern Sie. Der Kunde ist aktiv.
4. Laden Sie den Inhaber ein: **Einladung per E-Mail senden** oder **Link kopieren** (wenn noch kein Mail-Versand eingerichtet ist). Der Inhaber öffnet den Link und legt sein Passwort fest. Sie können sich danach mit dem Kundenkonto anmelden oder ohne Anmeldung **Als Kunde ansehen** nutzen.

Interne Notizen sehen nur Betreiber. Der Kunde sieht sie nicht.

## Adresse und USt-IdNr. pflegen

Zu jedem Kunden können Sie eine **Rechnungsadresse** und die **USt-IdNr.** hinterlegen. Alles ist freiwillig.

1. Öffnen Sie den Kunden und wählen Sie **Bearbeiten**. Der Abschnitt **Adresse & Steuer** steht unter den Stammdaten (beim Anlegen ebenfalls).
2. Tragen Sie Straße (z. B. „Musterstraße 1“), Postleitzahl („1010“), Ort („Wien“), gegebenenfalls Region und das **Land** ein. Bei Firmen gibt es zusätzlich einen **Firmennamen für Rechnungen**, falls er vom Namen abweicht. Eine abweichende **Rechnungs-E-Mail** ersetzt die Kontakt-E-Mail nur für Rechnungen.
3. Tragen Sie die **USt-IdNr.** ein, z. B. `ATU12345678`. Leerzeichen, Punkte und Bindestriche entfernt das Panel, Kleinbuchstaben werden groß.
4. Speichern Sie. Die Adresse steht danach auf der Seite des Kunden in der Karte **Rechnungsadresse**. In der Kundenliste können Sie über **Land und USt-IdNr. anzeigen** zwei weitere Spalten einblenden (standardmäßig aus).

So wird die USt-IdNr. geprüft:

- Für die 27 EU-Staaten und Nordirland (`XI`) prüft das Panel das **Format** des jeweiligen Landes (Beispiele: `ATU12345678`, `DE123456789`; **Griechenland beginnt mit `EL`**, nicht `GR`). Es fragt **nicht online** bei der EU (VIES) nach, ob die Nummer wirklich vergeben ist; das wäre später als Option denkbar.
- Liegt die Adresse in einem EU-Staat, muss das Länderkürzel der Nummer dazu passen. Eine deutsche Nummer bei einer österreichischen Adresse wird abgelehnt (`customer.vat_country_mismatch`). Auch wer nur das Land ändert, wird erneut geprüft.
- Außerhalb der EU nimmt das Panel freien Text bis 32 Zeichen an.

Wer darf das ändern: Betreiber mit dem Recht „Kunden ändern“ und der **Inhaber** und **Administratoren des Kunden** selbst (siehe [Rechnungen und Zahlung](../kunden/rechnungen-und-zahlung.md)). Fremde Kunden sind nicht erreichbar (404), Mitglieder nur eines Abonnements dürfen es nicht. Im Protokoll steht `customer.updated` mit den geänderten Feldnamen, nicht mit den Werten.

**Abrechnung mit Stripe:** Ist die Abrechnung aktiv und der Kunde schon beim Zahlungsdienst angelegt, überträgt das Panel Name, Rechnungs-E-Mail, Adresse und USt-IdNr. (Steuer-ID-Art `eu_vat`) im Hintergrund (Auftrag `billing.sync_customer`). Eine geänderte Nummer ersetzt die alte, eine gelöschte entfernt sie dort; andere Steuer-IDs, die der Kunde selbst im Portal eintrug, bleiben. Ein Fehler beim Zahlungsdienst verhindert das Speichern nicht: auf der Kundenseite und unter **Abrechnung** steht „Nicht übertragen“ mit dem Grund; erneutes Speichern versucht es noch einmal. Freitext-Nummern außerhalb der EU bleiben im Panel. Rechnungen stellt der Zahlungsdienst aus und druckt dabei die dort hinterlegte Adresse und Nummer; das Panel erzeugt selbst keine Rechnungen. Im Einzelbetrieb sind die Felder bearbeitbar, es gibt aber keine Übertragung.

## Abonnement buchen

1. Öffnen Sie **Abonnements** und wählen Sie **neu anlegen** (die Beschriftung kann abweichen).
2. Wählen Sie den Kunden und den Serviceplan.
3. Legen Sie die Sicherheitsstufe und die Isolation fest. Siehe [Servicepläne und Limits](serviceplaene-und-limits.md).
4. Bestätigen Sie. Das Abonnement wird eingerichtet und wechselt auf „aktiv“, sobald die Einrichtung abgeschlossen ist.

### Einrichtung hängt oder ist fehlgeschlagen

Bleibt ein Abonnement auf „wird eingerichtet“ oder steht es auf „Fehler“ (zum Beispiel weil der Hintergrunddienst den Auftrag nach allen Wiederholungen verworfen hat, `job.lost`), zeigt die Abonnementseite den Hinweis „Die Einrichtung ist fehlgeschlagen.“ bzw. „Die Einrichtung hängt.“ mit der Schaltfläche **Einrichtung erneut starten**. Sie stellt den Einrichtungsauftrag mit den ursprünglichen Angaben (auch dem ersten Projekt) neu ein; der Auftrag ist wiederholbar. Solange noch ein Einrichtungsauftrag läuft, geht das nicht (`409 subscription.not_ready`). Ein hängendes Abonnement lässt sich außerdem über „Endgültig löschen“ entfernen (Betreiber) oder normal löschen.

## Plan wechseln, Limits anpassen

- **Plan wechseln:** Wählen Sie den neuen Serviceplan und bestätigen Sie den Plan. Der Plan zeigt, ob Ihre aktuelle Nutzung in den neuen Plan passt. Passt sie nicht, wird der Wechsel abgelehnt.
- **Limits überschreiben:** Für einzelne Abonnements können Sie Werte anpassen. Die Anpassung darf die Obergrenze des Plans nicht überschreiten. Sie darf nur enger sein.

Beide Aktionen laufen nach dem Prinzip Plan-und-Bestätigen.

## Sperren und entsperren

| Aktion | Wirkung | Was bleibt erhalten |
|---|---|---|
| **Kunde sperren** | Der Kunde kann nichts Neues anlegen, bestehende Dienste werden angehalten. | Alle Daten und Sicherungen. |
| **Abonnement sperren** | Dieses Abonnement kann nichts Neues anlegen. | Alle Daten und Sicherungen. |
| **Entsperren** | Der Betrieb läuft wieder an. | – |

Eine Sperre löscht nie Daten. Das gilt auch bei Zahlungsverzug. Die Sperre wird im Protokoll festgehalten. Dabei wird vermerkt, ob der Betreiber oder der Kunde selbst gesperrt hat.

## Team verwalten

Im Abonnement sehen Sie alle Mitglieder mit Rolle. Sie können:

- Mitglieder einladen,
- Rollen ändern (Entwickler, Redakteur, Lesezugriff),
- Mitglieder entfernen. Dabei beendet das System alle Zugänge der Person und stößt die Erneuerung geteilter Secrets an.

Kundenbenutzer (Inhaber und Admins) verwalten Sie unter dem Kunden.

## Mehrfachauswahl und Massenaktionen

Sie möchten mehrere Kunden oder Abonnements gleichzeitig sperren oder einem Plan zuweisen? Diese Funktion ist in Umsetzung. Bis dahin wiederholen Sie die Aktion je Eintrag. Jede Aktion läuft einzeln durch Plan-und-Bestätigen, damit Sie nichts übersehen.

## Gut zu wissen

- Ein Kunde mit Abonnements lässt sich nicht löschen. Das System verhindert es.
- Ein Serviceplan, der noch von Abonnements verwendet wird, lässt sich nicht löschen.
- Kunden sehen nur ihre eigenen Abonnements. Diese Trennung prüft der Server bei jeder Anfrage.
- Betreiber sehen alle Abonnements. Daten innerhalb eines Abonnements sehen Sie nur mit einer Support-Freigabe. Siehe [Sicherheit](sicherheit.md).

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| Abonnement noch nicht bereit | Die Einrichtung läuft noch. | Warten Sie oder prüfen Sie den Worker. |
| Plan wird noch genutzt | Der Plan lässt sich nicht löschen. | Wechseln Sie die Abonnements auf einen anderen Plan. |
| Limit liegt unter aktueller Nutzung | Die Nutzung passt nicht in das neue Limit. | Reduzieren Sie die Nutzung oder wählen Sie einen größeren Plan. |
| Kunde hat noch Abonnements | Ein Kunde mit Abonnements lässt sich nicht löschen. | Löschen Sie zuerst die Abonnements. |
| Letzter Inhaber | Der letzte Inhaber kann nicht entfernt werden. | Benennen Sie zuerst einen zweiten Inhaber. |

## Personen eines Kunden

Unter **Kunden › Benutzer** sehen Sie die Personen eines Kunden. Ein Klick auf die Zeile öffnet die Person (Rolle, Status, zweiter Faktor, letzte Anmeldung) mit Namen und Rolle ändern, deaktivieren/reaktivieren, **Passwort-Link senden/kopieren** und entfernen; mit den Häkchen bearbeiten Sie mehrere zugleich. Wie bei allen Kundenbenutzern brauchen Betreiber ohne Kundeninhalts-Recht die Support-Freigabe; der Vorgang steht im Protokoll und ist für den Kunden sichtbar. Für Betreiber selbst gibt es **Einstellungen › Team und Rollen**: Ein Klick auf die Zeile eines Betreibers öffnet ihn im Seitenfenster (Rolle, Status, zweiter Faktor, letzte Anmeldung) mit Rolle ändern, **deaktivieren/reaktivieren** (Zugang sofort gesperrt, Konto und Rolle bleiben), **Passwort-Link** und **entfernen** (nimmt nur die Betreiberrolle, das Konto bleibt); mit den Häkchen deaktivieren oder entfernen Sie mehrere zugleich. Ändern dürfen nur Administratoren. **Der letzte aktive Administrator kann nie deaktiviert, entfernt oder herabgestuft werden, und niemand deaktiviert oder entfernt sich selbst**; bei Sammelaktionen werden diese Zeilen übersprungen. Jede Änderung steht im Protokoll (`operator.status.changed`, `operator.removed`, `operator.role.assigned`). Den Link erzeugt, wer das Recht zur Benutzerverwaltung hat; er nützt nur der Person, die ihn öffnet, und ersetzt keinen zweiten Faktor.
