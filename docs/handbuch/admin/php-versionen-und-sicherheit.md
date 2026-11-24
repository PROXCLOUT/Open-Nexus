# PHP-Versionen, Einstellungen und Sicherheitsupdates

Wie Sie sehen, welche PHP-Version mit welchem Patchstand auf Ihrem Server läuft, bekannte Sicherheitslücken erkennen und Websites schnell aktualisieren.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11); die Incus-Umsetzung von `php.config.set` ist ein Gerüst.

## Worum geht es?

PHP-Fehler der Klasse **CVE-2024-4577** erlauben es Angreifern, über eine Webadresse Befehle auf dem Server auszuführen (Fernausführung von Code, „PHP zu Shell“). Behoben werden sie nur durch einen neueren **Patchstand** derselben PHP-Version (zum Beispiel 8.3.7 auf 8.3.8). Die Seite **System → PHP** zeigt deshalb für jede Website den genauen Patchstand und warnt, wenn er angreifbar ist.

OpenNexus OS betreibt PHP ausschließlich als **php-fpm** (oder FrankenPHP), nie als php-cgi. Der CGI-Weg ist der Angriffsweg dieser Fehlerklasse und wird nicht angeboten. Ein veralteter Patchstand bleibt trotzdem ein Risiko und sollte aktualisiert werden.

## Die Seite „PHP“ (Betreiber)

Sie finden sie unter **System → PHP** (auch in den Einstellungen unter „Hosting“).

- **Banner „Sicherheitsupdate verfügbar“:** Erscheint, sobald Websites einen Patchstand mit bekannter Lücke nutzen.
- **Versionen 8.1 bis 8.5:** Je Version das Image (`php:8.4`), der neueste Patchstand, Erscheinungs- und Support-Ende-Datum, der Sicherheitsstatus (sicher, angreifbar mit CVE-Kennung und Schweregrad, ohne Support) und die Websites, die sie nutzen.
- **Für Kunden wählbar:** Mit dem Schalter geben Sie Versionen frei oder sperren sie. Gesperrte Versionen sind nur für neue Auswahl nicht wählbar; laufende Websites behalten sie. Die Standardversion lässt sich nicht sperren, abgekündigte Versionen nicht freigeben.
- **Standardversion, automatische Patch-Updates, Basisliste gesperrter Funktionen** und die **Pause zwischen Websites** bei Sammel-Updates.
- **Richtlinie je Tarif:** eigene Standardversion, automatische Patch-Updates (Standard: an) und **gesperrte Einstellungen** mit Begründung. Kunden sehen eine gesperrte Einstellung mit dieser Begründung; Betreiber sind nicht gesperrt.

Die Sicherheitsdaten stammen aus dem Feed (siehe `feedAsOf` in der Oberfläche). **Jetzt prüfen** gleicht alle Websites ab und meldet jede angreifbare Website einmal je Patchstand (Ereignis `php.vulnerable_version`).

## Alle betroffenen aktualisieren

1. Auf **Alle betroffenen aktualisieren** klicken. Es passiert noch nichts: Sie sehen die **Vorschau** je Website (von → nach) und welche übersprungen werden.
2. Mit **Jetzt aktualisieren** bestätigen. Die Vorschau ist an einen Prüfwert gebunden; hat sich inzwischen etwas geändert, wird neu geplant.
3. Die Websites werden **nacheinander mit Pause** aktualisiert. Jede wird geprüft; **schlägt die Zustandsprüfung fehl, wird sie automatisch zurückgesetzt**. Ein Fehler stoppt die anderen nicht; der Auftrag zeigt am Ende, welche fehlgeschlagen sind.

Nebenversions-Sprünge (zum Beispiel 8.1 auf 8.4) gibt es nur einzeln je Website, mit Sicherung vorher.

## Automatische Patch-Updates

Im Wartungsfenster ([Updates und Wartung](updates-und-wartung.md)) spielt der Wartungslauf Patchstände innerhalb derselben Version automatisch ein, wenn der Tarif es erlaubt (Standard: an). Es ändern sich keine Funktionen, nie die Hauptversion. Jede Website wird geprüft und bei Fehlern zurückgesetzt. Ein fehlgeschlagenes Update desselben Patchstands wird nicht ständig wiederholt.

## PHP-Einstellungen einer Website (Reiter „PHP“)

Kunden und Entwickler finden den Reiter **PHP** bei jeder PHP-Website. Kunden in der einfachen Ansicht sehen die Version und drei Einstellungen (Speicherlimit, Upload-Größe, Laufzeit).

- **Version:** nur freigegebene; mit Hinweis bei bald oder nicht mehr unterstützten Versionen. Ein Versionswechsel legt vorher eine **Sicherung** an und zeigt einen Kompatibilitätshinweis.
- **Direktiven:** Speicherlimit, Upload- und POST-Größe, Laufzeit, Eingabefelder, Fehleranzeige und -stufe, Zeitzone, OPcache, Sitzungsdauer, `allow_url_fopen`. Jedes Feld erklärt sich mit Hinweis, Hilfe und Beispiel.
- **Erweiterungen** nur aus der Erlaubnisliste.
- **Gesperrte Funktionen (`disable_functions`):** Die Basisliste legt der Betreiber fest; Kunden können nur ergänzen, nichts entfernen.
- **`open_basedir`** ist fest auf das Verzeichnis der Umgebung gesetzt und nicht änderbar.
- **Prozess-Pool (FPM):** Modus, maximale Prozesse (höchstens Speicher der Umgebung geteilt durch 64 MB) und Anfragen je Prozess.
- **Erweitert:** weitere `php.ini`-Werte, aber nur aus einer festen Liste; andere Direktiven (zum Beispiel `auto_prepend_file`) werden abgelehnt.

Jede Änderung zeigt zuerst einen **Plan** mit Warnungen (zum Beispiel sichtbare Fehlermeldungen oder zu viel Speicherbedarf). Nach der Bestätigung lädt PHP **sanft neu**, ohne Neustart der Website. Besteht die Zustandsprüfung nicht, wird der vorige Stand wiederhergestellt (Ereignis `php.upgrade_failed`).

## Meldungen und Protokoll

- `php.vulnerable_version`: Website mit angreifbarem Patchstand (Kunde, Entwickler, Betreiber).
- `php.upgraded`, `php.upgrade_failed`: Ergebnis eines Updates.
- Abgekündigte Versionen melden `software.eol_reached`.
- Alle Änderungen stehen im [Audit-Protokoll](protokoll-und-audit.md) (`php.settings.changed`, `php.version.enabled`, `php.upgraded`, `php.config.updated`).

## Hinweis zum Stand

Die Feed-Daten (Patchstände, Lücken) sind eingebettet, bis der signierte Store-Feed und der CVE-Abgleich angebunden sind. Die Incus-Umsetzung der Operation `php.config.set` ist ein Gerüst; getestet ist sie gegen den Fake.
