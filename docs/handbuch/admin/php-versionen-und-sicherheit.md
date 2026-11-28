# PHP-Versionen, Einstellungen und Sicherheitsupdates

Wie Sie sehen, welche PHP-Version mit welchem Patchstand auf Ihrem Server läuft, bekannte Sicherheitslücken erkennen und Websites schnell aktualisieren.

> Stand: umgesetzt gegen das Fake-Backend und den Incus-Mock (Entwicklungsstand 2026-11); `php.config.set` im Incus-Backend ist seit 2026-11-28 umgesetzt, auf dem echten Host aber noch nicht geprüft.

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
- **Tabelle der Einstellungen wie in Plesk,** in zwei Gruppen: **Performance & Sicherheit** (`memory_limit`, `max_execution_time`, `max_input_time`, `max_input_vars`, `post_max_size`, `upload_max_filesize`, `max_file_uploads`, OPcache, Pfad-Cache, `allow_url_fopen`, Sitzungen) und **Allgemein** (`display_errors`, `log_errors`, `error_reporting`, `date.timezone`, `short_open_tag`, Zeichensatz, Ausgabepuffer, Kompression). Jede Zeile zeigt den **Wert, der gerade läuft**, den **Systemstandard** des Betreibers und den Schalter **Standard verwenden**; Hinweis, „Was ist das?“ und Beispiel stehen dabei. `disable_functions` und `open_basedir` erscheinen als Zeilen **nur zur Anzeige**.
- **Standard verwenden:** Ist der Schalter an, folgt die Einstellung dem Systemstandard (siehe unten) und das Feld ist gesperrt. Schalten Sie ihn aus, bleibt der gezeigte Wert stehen und Sie können ihn ändern. Reihenfolge: **eigener Wert des Services, dann Systemstandard, dann der eingebaute PHP-Wert.**
- **Erweiterungen** nur aus der Erlaubnisliste (zum Beispiel `imagick`, `intl`, `redis`), ebenfalls mit „Standard verwenden“. Ist `imagick` an, prüft der Server nach dem Speichern, dass die Erweiterung im Terminal (`php -m`) **und** in der Website geladen ist; sonst meldet er einen Fehler und lädt nichts neu.
- **Zusätzliche Direktiven:** Feld für Zeilen der Form `schlüssel = wert`. Erlaubt sind **nur die Schlüssel der Tabelle**; andere (`open_basedir`, `auto_prepend_file`, `extension`, …) werden zeilenweise abgelehnt. Jede Zeile gilt als eigener Wert.
- **Wirksame php.ini:** Unter der Tabelle zeigt die Seite schreibgeschützt die Datei, die der Service tatsächlich bekommt (inklusive der Systemstandards).
- **Gesperrte Funktionen (`disable_functions`):** Die Basisliste legt der Betreiber fest; Kunden können nur ergänzen, nichts entfernen.
- **`open_basedir`** ist fest auf das Verzeichnis der Umgebung gesetzt und nicht änderbar.
- **Prozess-Pool (FPM):** Modus, maximale Prozesse (höchstens Speicher der Umgebung geteilt durch 64 MB) und Anfragen je Prozess.

> **Kein Reiter „PHP“?** Den Reiter gibt es nur bei **Websites mit PHP**. Statische Websites, Datenbanken, Apps und ältere Skript-Vorlagen (ohne eigene Website) haben keinen Webserver in der Zelle; **Einstellungen → Allgemein** erklärt dann, warum es kein Startverzeichnis und keine PHP-Einstellungen gibt. Bei einer älteren Skript-Vorlage steht dort außerdem der Hinweis, die neue Version mit Stack zu installieren, sobald der Store-Eintrag eine hat. Der Reiter ist unabhängig davon, auf welcher Seite des Services Sie gerade sind (Dateien, Terminal, Übersicht).

Jede Änderung zeigt zuerst einen **Plan** mit Warnungen (zum Beispiel sichtbare Fehlermeldungen oder zu viel Speicherbedarf). Nach der Bestätigung lädt PHP **sanft neu**, ohne Neustart der Website. Besteht die Zustandsprüfung nicht, wird der vorige Stand wiederhergestellt (Ereignis `php.upgrade_failed`).

## Standardwerte für alle PHP-Websites (Betreiber)

Auf der Seite **Einstellungen → PHP** (Karte „Standardwerte für alle PHP-Websites“) legen Sie fest, was „Standard verwenden“ bedeutet:

- **Standardversion** für neue Websites (Karte „Einstellungen“; je Tarif überschreibbar).
- **Standard-Erweiterungen** und ein **Standardwert für jede erlaubte Direktive** (gleiche Tabelle, gleiche Prüfungen wie beim Service). Ein Wert, der dem PHP-Wert entspricht, wird nicht gespeichert; **Zurücksetzen** stellt ihn wieder her.
- Neue Websites bekommen alles, was sie nicht selbst festlegen, als „Standard verwenden“.
- **Auf bestehende Services anwenden:** Gespeicherte Standardwerte wirken in der Zelle eines Services erst, wenn sie angewendet werden. **Vorschau der betroffenen Services** zeigt jeden Service, der etwas vom Standard übernimmt (und ob seine Zelle noch ältere Werte hat). Nach der Bestätigung entsteht ein Auftrag, der **nacheinander mit Pause** `php.config.set` je Service ausführt (sanftes Neuladen, Zustandsprüfung, Rückschritt bei Fehlern; Schrittprotokoll im Auftrag). Services mit eigenen Werten bleiben unberührt.

Jede Änderung wird im Audit-Protokoll geführt (`php.settings.changed`, `php.defaults.apply_started`).

## Meldungen und Protokoll

- `php.vulnerable_version`: Website mit angreifbarem Patchstand (Kunde, Entwickler, Betreiber).
- `php.upgraded`, `php.upgrade_failed`: Ergebnis eines Updates.
- Abgekündigte Versionen melden `software.eol_reached`.
- Alle Änderungen stehen im [Audit-Protokoll](protokoll-und-audit.md) (`php.settings.changed`, `php.version.enabled`, `php.upgraded`, `php.config.updated`).

## Hinweis zum Stand

Die Feed-Daten (Patchstände, Lücken) sind eingebettet, bis der signierte Store-Feed und der CVE-Abgleich angebunden sind. `php.config.set` ist im Incus-Backend umgesetzt und gegen den Incus-Mock getestet, **auf dem echten Host noch nicht**. Erweiterungen kommen als Debian-Pakete aus dem Debian-Archiv (`php-imagick` hängt auf Debian 13 von `php8.4-imagick` ab, das Modul wird für CLI und FPM aktiviert); ein Fremd-Repository (Sury) ist nicht nötig.
