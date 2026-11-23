# Servicepläne und Limits

Wie Sie Servicepläne als Vorlagen anlegen, welche Limits sie setzen und wie die Decke funktioniert.

> Stand: verfügbar (Entwicklungsstand) für Servicepläne, Limits und Obergrenzen. Die Anzeige der Kontingent-Auslastung je Abonnement ist im Entwicklungsstand eingeschränkt. CPU- und Speichermessung je Abonnement folgt.

## Worum geht es?

Ein **Serviceplan** ist eine Vorlage. Er legt fest, was ein Abonnement höchstens nutzen darf und wie lange Sicherungen bleiben. Beim Buchen eines Abonnements wird der Plan übernommen. Sie können Werte für das einzelne Abonnement anpassen, aber nur innerhalb der Obergrenze.

## Welche Limits es gibt

| Limit | Bedeutung |
|---|---|
| CPU (vCPU) | Rechenleistung, mindestens 0,1 Kerne. |
| Arbeitsspeicher (MB) | Mindestens 128 MB. |
| Speicher (GB) | Plattenplatz, mindestens 1 GB. |
| Services | Anzahl Services ohne Datenbanken. |
| Domains | Anzahl eigener Domains. |
| Datenbanken | Anzahl Datenbanken. |
| Sicherungs-Aufbewahrung (Tage) | Wie lange Sicherungen bleiben. |
| Projekte | Anzahl Projekte (ab Projektebene). |
| Umgebungen je Projekt | Staging und Vorschau zusammen, ohne Produktion. |
| Build-Limits | CPU, Speicher, Speicherplatz und Zeitlimit für Builds (maximal 240 Minuten). |

Builds laufen in Wegwerf-Zellen mit eigenen, festen Grenzen. So kann ein großer Build den Server nicht lahmlegen ([N8](../../vision/schwachstellen-matrix.md)).

## Die Decke

Das Prinzip heißt **Decke**: Der Server setzt die Obergrenze, das Abonnement darf nur enger sein, das Projekt wieder nur enger.

```text
Server (Decke)
  └── Abonnement   darf nur enger als der Server
        └── Projekt   darf nur enger als das Abonnement
              └── Umgebung   darf nur enger als das Projekt
```

Die wirksame Grenze ist immer der strengste Wert auf dem Weg von oben nach unten. Lockern geht nur über eine befristete, begründete und protokollierte Ausnahme ([Sicherheit](sicherheit.md)).

## Serviceplan anlegen oder ändern

1. Öffnen Sie **Servicepläne** und wählen Sie **Plan anlegen** (die Beschriftung kann abweichen).
2. Geben Sie einen Namen und die Limits ein.
3. Legen Sie die Sicherheitsstufe fest, die der Plan voraussetzt: Standard, Professionell oder Unternehmen.
4. Speichern Sie.

Änderungen an einem Plan wirken auf neue Abonnements. Für bestehende Abonnements gilt: Ihr Wert bleibt, bis Sie ihn ändern. Ein Wechsel auf einen anderen Plan prüft, ob die aktuelle Nutzung noch hineinpasst.

## Sicherheitsstufen

| Stufe | Inhalt |
|---|---|
| **Standard** | Grundschutz für alle, Zwei-Faktor-Anmeldung empfohlen. |
| **Professionell** | Zwei-Faktor-Pflicht für Admins, IP-Freigabeliste möglich, längere Audit-Aufbewahrung (24 Monate). |
| **Enterprise** | Zwei-Faktor-Pflicht für alle, IP-Freigabeliste, Audit-Aufbewahrung nach Vereinbarung, gehärtete Zellen oder eigener Server. |

Der Grundschutz (Isolation, sichere Standards, Sitzungsverwaltung, begrenzte Zugangsschlüssel) ist in jeder Stufe enthalten.

## Gut zu wissen

- Ein Plan, der noch von Abonnements genutzt wird, lässt sich nicht löschen.
- Plan-Limits sind Obergrenzen, keine Zusagen über Leistung. Die tatsächliche Leistung hängt vom Server ab.
- Preise und Rechnungen sind nicht Teil des Serviceplans selbst. Die Anbindung an die Abrechnung beschreibt [Abrechnung mit Stripe](abrechnung-stripe.md).

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| Plan wird verwendet | Er lässt sich nicht löschen. | Weisen Sie die Abonnements einem anderen Plan zu. |
| Limit unter aktueller Nutzung | Das neue Limit passt nicht. | Reduzieren Sie die Nutzung oder erhöhen Sie das Limit. |
| Obergrenze überschritten | Ein Wert liegt über dem Server-Limit. | Senken Sie den Wert auf die Obergrenze. |
| Kontingent erreicht | Ein Abonnement hat eine Grenze erreicht. | Wechseln Sie den Plan oder erhöhen Sie das Limit bewusst. |
