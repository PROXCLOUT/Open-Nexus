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

## Abonnement buchen

1. Öffnen Sie **Abonnements** und wählen Sie **neu anlegen** (die Beschriftung kann abweichen).
2. Wählen Sie den Kunden und den Serviceplan.
3. Legen Sie die Sicherheitsstufe und die Isolation fest. Siehe [Servicepläne und Limits](serviceplaene-und-limits.md).
4. Bestätigen Sie. Das Abonnement wird eingerichtet und wechselt auf „aktiv“, sobald die Einrichtung abgeschlossen ist.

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
