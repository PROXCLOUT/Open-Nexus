# Umgebungsvariablen

Variablen, die **alle Services einer Umgebung** erhalten: Umgebung › Variablen. Einzelne Services können sie überschreiben.

> Stand: verfügbar (Entwicklungsstand).

## Wirksamer Wert und Quelle

Ein Service erhält die Summe aus drei Quellen, in dieser Rangfolge:

1. **System:** vom Panel verwaltet (Datenbankverbindung, `DB_<NAME>_*`, Katalogeingaben). Nicht überschreibbar.
2. **Service:** eigene Variablen unter Service › Umgebung. Sie gewinnen gegen die Umgebung.
3. **Umgebung:** gemeinsame Variablen.

Service › Umgebung zeigt unter „Wirksame Umgebung“ jeden Wert mit seiner Quelle. Datenbanken und Compose-Apps erhalten keine gemeinsamen Variablen.

## Namen

`A-Z`, `0-9` und `_`, beginnt mit einem Buchstaben, höchstens 128 Zeichen. Gesperrt sind `DATABASE_URL`, `PATH`, `HOME`, `USER`, `SHELL`, `PWD`, `HOSTNAME`, `PORT`, `IFS`, `PHPRC`, `PHP_INI_SCAN_DIR`, `TERM`, `LANG` und die Anfänge `DB_`, `NEXUS_`, `OPENNEXUS_`, `LD_`.

## Geheime Werte

Als „geheim“ markierte Werte werden verschlüsselt gespeichert, **nie angezeigt** (auch nicht in Antworten oder im Audit-Protokoll, dort steht nur der Name) und nur geschrieben bzw. ersetzt.

## Ändern: erst der Plan

Jede Änderung zeigt zuerst einen Plan mit den **Services, die neu starten**. Nach der Bestätigung werden die Werte gespeichert und die laufenden betroffenen Services mit der neuen Umgebung neu gestartet (kein neuer Build). Gestoppte Services übernehmen die Werte beim Start. Ein Service, der alle geänderten Schlüssel selbst überschreibt, ist nicht betroffen.

## .env importieren

„.env importieren“ nimmt den Inhalt einer `.env`-Datei (Kommentare, `export`, Anführungszeichen erlaubt). Eine Vorschau zeigt je Zeile: neu, wird geändert, unverändert oder Fehler (ungültiger oder gesperrter Name, doppelt). Bei Fehlern ist der Import gesperrt. Optional werden alle Werte als geheim gespeichert.

## Klonen

Beim Klonen einer Umgebung (Staging) werden gemeinsame Variablen kopiert; geheime Werte kommen **ohne Wert** an und müssen neu gesetzt werden.
