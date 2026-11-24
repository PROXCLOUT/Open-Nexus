# Schwachstellen (CVE) erkennen und beheben

Wie Sie sehen, welche bekannten Sicherheitslücken auf Ihrem Server und bei Ihren Kunden vorkommen, wie Sie sie beheben, abschwächen oder befristet akzeptieren und wie Sie regelmäßig davon erfahren.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11). Der Bestand kommt aus den Daten der Control Plane (PHP-Patchstände, Basispakete der Laufzeit-Images, Erweiterungen). Pakete **innerhalb** der Zellen (apt, npm, composer) kommen mit dem nexusd-Inventar `inventory.collect`, das noch fehlt.

## Worum geht es?

Eine **CVE** ist eine veröffentlichte Sicherheitslücke in einer Software mit einer festen Kennung (zum Beispiel CVE-2024-4577). OpenNexus OS gleicht den Bestand täglich mit einer **signierten Datenquelle** im OSV-Format ab. Die Quelle trägt außerdem, ob eine Lücke bereits **aktiv ausgenutzt** wird (CISA KEV) und wie wahrscheinlich das ist (EPSS). Das Panel schickt keine Anfragen an Fremddienste.

## Wo Sie es sehen

**Sicherheit → Schwachstellen.** Kunden sehen denselben Reiter unter **Sicherheit → Sicherheitslücken**, in einfachen Worten („Für Ihre Website gibt es ein wichtiges Sicherheitsupdate“), und nur das Eigene.

- **Kacheln:** offene kritische und hohe Schwachstellen, aktiv ausgenutzte, Stand des Abgleichs.
- **Liste:** je CVE Schweregrad, Priorität, Zahl der Betroffenen, behobene Version und Zustand. Filter nach Zustand, Schweregrad, „aktiv ausgenutzt“ und „Update verfügbar“.
- **Einzelansicht:** Beschreibung, betroffene Komponenten mit Versionsbereich, die betroffenen Ressourcen mit installierter und behobener Version, Fälligkeit und die Wege zur Lösung.

Die **Priorität** ist *dringend* bei aktiver Ausnutzung (KEV) oder hoher EPSS-Wahrscheinlichkeit, sonst *hoch* (kritisch/hoch), *normal* oder *niedrig*. **Fällig** ist ein Fund nach 1 Tag (kritisch), 7 (hoch), 30 (mittel); aktiv ausgenutzte nach 4 Stunden. Die Fristen stellen Sie in den Einstellungen ein.

## Drei Wege, eine Schwachstelle zu erledigen

1. **Update einspielen.** Der Knopf **Update einspielen** öffnet den Plan des Software-Update-Centers (siehe [Software-Updates](software-update-center.md)). Nach dem Update gleicht der nächste Lauf neu ab; der Fund wird *behoben*.
2. **Abschwächen** (Betreiber, Entwickler). Wenn die Ressource anders geschützt ist (Plugin abgeschaltet, Zugriff gesperrt, WAF-Regel), halten Sie das mit einer Begründung (mindestens 20 Zeichen) und einem **Prüftermin** (höchstens 90 Tage) fest. Der Fund bleibt sichtbar; nach dem Termin ist er wieder fällig.
3. **Risiko übernehmen** (nur Betreiber, erneute Anmeldung nötig). Es entsteht eine **befristete Ausnahme** der Regel „Sicherheitsupdates eingespielt“ (sichtbar unter Sicherheit → Ausnahmen, mit CVE-Kennung) mit Besitzer, Begründung und Ablauf. Höchstens 90 Tage; bei **aktiv ausgenutzten** Schwachstellen höchstens **14 Tage** und nur mit ausdrücklicher Bestätigung. Die Ausnahme verlängert sich nie von selbst; Sie können sie jederzeit widerrufen. Die Meldung „wird ausgenutzt“ bleibt trotzdem sichtbar.

## Regelmäßig informiert werden

- **Sofort:** neue kritische Funde (`vulnerability.new_critical`) und jeder Treffer mit aktiver Ausnutzung (`vulnerability.kev_affected`) gehen an Betreiber und die Betroffenen, je CVE und Abonnement einmal. Das lässt sich nicht abschalten.
- **Zusammenfassung:** Jede Person stellt unter **Sicherheit → Schwachstellen → Meine Zusammenfassung** ein, wie oft (aus, täglich, wöchentlich), ab welchem Schweregrad und um welche Uhrzeit (UTC) sie eine E-Mail mit den **neuen** Funden ihres Bereichs möchte. Ohne Neues kommt keine Mail (einstellbar).
- **Datenquelle gestört:** Ist die Quelle länger als zwei Zeitplan-Zyklen nicht abgleichbar, erhalten Betreiber einmal täglich `vulnerability.feed_failed`.

## Datenquellen und Zeitplan (Betreiber)

Unter **Sicherheit → Schwachstellen → Datenquellen** sehen Sie je Quelle Zustand (aktuell, veraltet, Fehler, aus), letzten Abgleich und Zahl der Einträge. Zeitplan: stündlich, täglich (Standard 03:30 Uhr) oder wöchentlich. **Jetzt abgleichen** startet einen Lauf (höchstens alle 10 Minuten).

Die Datei ist wie der Update-Feed **signiert**. Bei ungültiger Signatur, zu altem oder älterem als dem zuletzt geladenen Stand ändert sich nichts; der Fehler steht an der Quelle. Quellen: OSV (Hauptquelle), CISA KEV, EPSS. Der Debian Security Tracker und der WordPress-Fremddienst (standardmäßig aus; es würden nur Plugin-Kennungen abgefragt, nie Kundenadressen) sind einstellbar, liefern in dieser Version aber noch keine Daten.

## Grenzen

- Der Debian-Abgleich vergleicht die **Upstream-Nummer** (Epoche und Revision abgeschnitten). Ein Sicherheits-Backport der Distribution mit gleicher Nummer gilt bis zur Quelle „Debian Security Tracker“ noch als betroffen.
- Ressourcen ohne Kunden (Server, Images) erscheinen erst mit dem nexusd-Inventar.
