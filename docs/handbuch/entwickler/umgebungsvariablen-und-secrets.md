# Umgebungsvariablen und Secrets

Wie Sie Konfiguration und Zugangsdaten an einen Service übergeben, ohne dass sie in Protokollen, im Repository oder in der Oberfläche auftauchen.

> Stand: verfügbar (Entwicklungsstand). Variablen gehören zu einem Service. Die Umgebungsebene (Staging ohne Produktiv-Secrets) folgt mit den Projekten.

## Worum geht es?

Ihre Anwendung braucht Einstellungen beim Start: Datenbankzugang, API-Schlüssel, Modi. Diese Werte heißen Umgebungsvariablen. Einige davon sind geheim, zum Beispiel Passwörter. Für beide Arten gilt: Sie liegen verschlüsselt im System, und nur der Dienst selbst erhält sie.

## Regeln

1. **Pro Service.** Eine Variable gehört genau einem Service. Zwei Services teilen keine Variable, auch nicht unbemerkt.
2. **Geheimnisse sind nur schreibbar.** Nach dem Speichern sehen Sie nur, dass ein Wert gesetzt ist, nicht den Wert selbst.
3. **Nie im Repository.** Checken Sie keine Werte in den Code ein. Ein Scan prüft das (Regel `secrets.repo_scan`).
4. **Nie in Protokollen.** Werte erscheinen nicht in Logs, Meldungen oder Labels. Das System verhindert es beim Entstehen des Eintrags.

## Schritt für Schritt: Variable setzen

1. Öffnen Sie den Service und wählen Sie **Umgebung** (Reiter).
2. Tragen Sie Name und Wert ein. Markieren Sie den Wert als Geheimnis, wenn er geheim ist.
3. Speichern Sie.
4. Der Dienst wird mit der neuen Konfiguration neu gestartet. Dafür entsteht keine neue Revision.

Die Variablen werden als vollständiger Satz gespeichert. Wenn Sie eine Variable entfernen, fehlt sie danach.

## Schritt für Schritt: Geheimnis erneuern

Ein Datenbankpasswort erneuern Sie unter der Datenbank (Plan-und-Bestätigen). Das neue Passwort erscheint **einmalig** im Ergebnis des Auftrags. Verbundene Services erhalten es über verwaltete Variablen. Notieren Sie es nicht im Klartext in Ihrem Code.

## Gut zu wissen

- Einmal gezeigte Werte erscheinen nie wieder. Verlieren Sie einen Wert, setzen Sie ihn neu.
- Wenn Sie ein Mitglied entfernen, das Geheimnisse kannte, erneuern Sie die betroffenen Werte. Das System stößt das an.
- Ein Geheimnis darf in Vorschau-Umgebungen nie Produktionswerte erhalten.
- Im Protokoll steht nur der Name der Variable und dass es ein Geheimnis ist.

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| `service.secret_missing` | Ein Geheimnis ist leer, etwa nach dem Kopieren eines Services. | Wert setzen. |
| Der Dienst startet nicht nach einer Änderung. | Ein Pflichtwert fehlt oder ist falsch. | Logs lesen, Wert prüfen. |
| Der Wert erscheint nicht mehr. | Er war ein Geheimnis und ist nur schreibbar. | Setzen Sie ihn neu. |

Siehe auch [Logs und Diagnose](logs-und-diagnose.md) und [Sicherheit](../admin/sicherheit.md) für die Regel „Secrets nie in Protokollen“.
