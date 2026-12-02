# Sicherungen und Zeitreise

So sichern Sie Ihre Daten, prüfen die Sicherung und stellen einen früheren Stand wieder her.

> Stand: verfügbar (Entwicklungsstand) für Sicherungen, Wiederherstellung und Restore-Test. Die Zeitreise mit Vorschau ist in Umsetzung.

## Worum geht es?

Eine Sicherung ist eine Kopie Ihrer Daten zu einem bestimmten Zeitpunkt. Sie hilft nur, wenn Sie sie auch wiederherstellen können. Deshalb gilt bei uns: Eine Sicherung zählt erst, wenn ein Test der Wiederherstellung bestanden hat.

## Die Arten von Sicherungen

| Art | Wann entsteht sie |
|---|---|
| **Manuell** | Wenn Sie eine anlegen. |
| **Geplant** | Automatisch nach einem Zeitplan, den der Betreiber über eine Sicherungsrichtlinie festlegt. Ob und wann das bei Ihnen läuft, zeigt Ihnen die Sicherungsliste. |
| **Vor einem Deployment** | Automatisch, bevor eine neue Version eines Services ausgerollt wird. Sie dient als Rückfallposition. |
| **Vor einer Wiederherstellung** | Automatisch, bevor ein früherer Stand zurückgespielt wird. So geht der aktuelle Stand nicht verloren. |

## Schritt für Schritt: Sicherung anlegen

1. Öffnen Sie **Sicherungen**.
2. Wählen Sie die Umgebung oder das Abonnement, das gesichert werden soll.
3. Geben Sie der Sicherung eine Bezeichnung, zum Beispiel „vor Relaunch“.
4. Bestätigen Sie. Die Sicherung erscheint mit dem Status „wird erstellt“ und wechselt dann auf „bereit“.

## Schritt für Schritt: Wiederherstellung

1. Öffnen Sie **Sicherungen** und wählen Sie die Sicherung.
2. Prüfen Sie den Plan: Er zeigt, was passiert und was eventuell verloren geht. Das System sichert vorher den aktuellen Stand.
3. Bestätigen Sie. Für diese Aktion müssen Sie sich zusätzlich erneut bestätigen. Siehe [Sicherheit](sicherheit.md).
4. Warten Sie, bis der Auftrag abgeschlossen ist. Prüfen Sie danach Ihre Website.

## Schritt für Schritt: Restore-Test

1. Wählen Sie eine bereite Sicherung und starten Sie den **Restore-Test**.
2. Das System spielt die Sicherung in eine getrennte Umgebung zurück und prüft, ob die Anwendung antwortet.
3. Besteht der Test, erhält die Sicherung das Datum des letzten bestandenen Tests. Erst dann gilt sie als verlässlich.

## Zeitreise (in Umsetzung)

Die Zeitreise erlaubt es, auf den Stand von gestern 14:00 Uhr zurückzugehen. Vorher sehen Sie den früheren Stand unter einer temporären Adresse an. Erst nach Ihrer Entscheidung wird er übernommen. Einzelne Dateien oder einzelne Ressourcen sollen sich ebenfalls zurückholen lassen. Details folgen.

## Gut zu wissen

- **Aufbewahrung:** Wie lange eine Sicherung bleibt, hängt von Ihrem Serviceplan ab. Die Dauer sehen Sie in Ihrem Abonnement.
- **Datenbanken:** Eine Sicherung mit Konsistenz „Anwendung“ ruhigstellt Datenbanken vor dem Kopieren. Bei „Absturz“ wird der Stand gesichert, wie er gerade ist. Die erste Variante ist die sicherere.
- **Herunterladen:** Bei einer bereiten Sicherung finden Sie **Herunterladen**. Das Panel fragt zuerst nach Ihrem Passwort, erzeugt dann einen Link, der nur für Sie gilt, einmal benutzbar ist und nach 15 Minuten abläuft, und speichert die Datei (`.tar.gz`) im Browser. Die Prüfsumme (SHA-256) sehen Sie danach in der Meldung; damit prüfen Sie Ihre Kopie. Sehr große Sicherungen bietet das Panel nicht als Download an (Grenze: Einstellung `downloadLimitMB`, Standard 10 GB); dann stellen Sie über ein Sicherungsziel wieder her. Jeder Download steht im Protokoll (`backup.downloaded`).
- **Verlust:** Ein Zurückspielen überschreibt Neueres. Der Plan nennt das vorher.

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| Die Sicherung zeigt „fehlgeschlagen“. | Die Erstellung ist abgebrochen, oft wegen zu wenig Speicherplatz. | Prüfen Sie den Speicher und legen Sie die Sicherung erneut an. |
| Der Restore-Test ist fehlgeschlagen. | Die Sicherung ließ sich nicht sauber zurückspielen. | Legen Sie eine neue Sicherung an und testen Sie sie. Melden Sie den Fehler über [Hilfe anfordern](hilfe-anfordern.md). |
| Die letzte Sicherung ist nicht getestet. | Der Test fehlt. | Starten Sie den Restore-Test. |
