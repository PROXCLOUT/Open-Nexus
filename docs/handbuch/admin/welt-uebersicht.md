# Welt-Übersicht

Die Welt-Übersicht zeigt Ihnen, wie Server, Zellen und Abonnements zusammenhängen.

> Stand: in Umsetzung. Der Endpunkt für die Topologie existiert im Vertrag. Die Oberfläche und ihre Ansichten sind noch nicht festgelegt. Details folgen.

## Worum geht es?

Ein Betreiber braucht einen Gesamtblick: Welche Server laufen, wie viele Zellen liegen darauf, welche Abonnements sind dort platziert und wo gibt es Auffälligkeiten. Die Welt-Übersicht soll diesen Blick liefern.

## Was die Ansicht zeigen soll

- Alle Server mit Status, Rolle, Versionsstand und Auslastung.
- Die Zellen je Server, mit Soll- und Ist-Zustand.
- Die Zuordnung Abonnement zu Server.
- Auffälligkeiten: Server offline, Abweichungen zwischen Soll und Ist, Quarantänen.

Die Daten liefert die Topologie-Schnittstelle der API (`/system/topology`) als reiner Lesezugriff. Die Oberfläche verwendet nur diese öffentliche Schnittstelle.

## Soll und Ist

Die Datenbank beschreibt, was laufen soll. Der Abgleich prüft regelmäßig, was tatsächlich läuft. Weicht etwas ab, erscheint eine Meldung „Zelle weicht ab“ mit Soll- und Ist-Wert. Der Abgleich korrigiert nicht selbst, er meldet nur. Die Korrektur entscheiden Sie.

## Gut zu wissen

- Die Welt-Übersicht ist nur für Betreiber. Kunden sehen nur ihre eigenen Abonnements.
- Für einzelne Server verwenden Sie bis dahin [Server verbinden](server-verbinden.md), den Abschnitt Server und die Listen der Zellen.

## Wenn etwas nicht klappt

Abweichungen zwischen Soll und Ist erklärt [Fehlerbehebung](fehlerbehebung.md) unter „Zelle weicht ab“.
