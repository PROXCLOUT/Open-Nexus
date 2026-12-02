# Datensicherung und Wiederherstellung

Wie Sicherungen entstehen, wann eine Sicherung als verlässlich gilt, wie Aufbewahrung und Kopie außerhalb des Servers zusammenhängen und wie Sie eine Wiederherstellung durchführen.

> Stand: verfügbar (Entwicklungsstand) für Sicherungen, Restore-Tests und Aufbewahrung. Zeitgesteuerte Sicherungen, die Zeitreise mit Vorschau und die Kopie der Sicherungen auf externe Ziele sind in Umsetzung.

## Worum geht es?

Eine Sicherung ist nur so viel wert wie ihre Wiederherstellung. Deshalb gilt der Grundsatz: **Ein Backup zählt erst nach getestetem Restore** ([Grundsatz 8](../../vision/principles.md)). Das Panel zeigt das an, indem es den Zeitpunkt des letzten bestandenen Tests führt.

## Arten

| Art | Auslöser | Zweck |
|---|---|---|
| `manual` | Ein Benutzer legt sie an. | Vor einer größeren Änderung. |
| `scheduled` | Ein Zeitplan aus einer Sicherungsrichtlinie. | Regelmäßige Sicherung. |
| `pre-deploy` | Automatisch vor einem Deployment, bezogen auf den Service. | Rückfallposition für einen Rollback. |
| `pre-restore` | Automatisch vor einer Wiederherstellung. | Der jetzige Stand bleibt erhalten. |

## Konsistenz

- **application:** Datenbanken werden vor dem Kopieren ruhig gestellt. Der Stand ist konsistent.
- **crash:** Der Stand wird gesichert, wie er ist. Das ist schneller, aber die Konsistenz der Datenbank ist nicht garantiert. Das Ereignis `backup.crash_consistent` weist darauf hin.

Ein Snapshot erfasst das gesamte Projekt, nicht einzelne Services. Der Dateisystem-Schnappschuss ist zusätzlich die Grundlage der Zelle (ZFS auf echter Hardware).

## Restore-Test

Ein Restore-Test spielt eine Sicherung in eine getrennte Umgebung zurück. Danach prüft er Schritte wie „Datenbank antwortet“. Das Ergebnis steht mit den einzelnen Prüfpunkten am Backup:

- `restoreTestedAt`: Zeitpunkt des letzten bestandenen Tests. Leer bedeutet: noch nicht bewiesen.
- `restoreTestResult`: `passed` oder `failed`.
- `restoreTestChecks`: die einzelnen Prüfpunkte mit Ergebnis.

Die Regel `backup.recent_and_tested` verlangt eine Sicherung innerhalb der Frist **und** einen bestandenen Test. Ist eines davon nicht erfüllt, erscheint ein Befund.

## Aufbewahrung

Die Aufbewahrungsdauer in Tagen hängt am Serviceplan (`backupRetentionDays`). Ein Reconciler löscht abgelaufene Sicherungen. Sicherungen mit Beweischarakter, etwa aus einer Quarantäne, werden nicht durch Aufbewahrungsregeln gelöscht.

## Kopie außerhalb des Servers

Die Sicherungen auf dem Server schützen vor Fehlern, nicht unbedingt vor einem Verlust des Servers. Für externe Ziele gilt:

- Die Zugangsdaten zum Ziel liegen auf dem Node. Die Control Plane kennt sie nicht.
- Die Zugangsdaten erlauben Schreiben und Lesen, **nie Löschen**. Bei S3 setzen Sie Object Lock im Compliance-Modus.
- Die Kopie ist in Umsetzung. Die Zielvorgabe steht in [nexusd-Operationen](../../../contracts/nexusd-ops.md).

## Wiederherstellen: Schritt für Schritt

1. Prüfen Sie, ob die Sicherung einen bestandenen Restore-Test hat.
2. Lesen Sie den Plan. Er nennt, was verloren geht (`impact`) und dass eine Sicherung des jetzigen Stands entsteht.
3. Bestätigen Sie mit erneuter Bestätigung. Die Wiederherstellung läuft als Auftrag.
4. Prüfen Sie den Dienst nach dem Abschluss unter seiner Adresse.
5. Der Vorgang steht im Protokoll, mit Verweis auf die Anfrage.

Wiederherstellen in eine neue Zelle und Vergleich mit dem Ist-Zustand gehören zur Quarantäne. Dort ist der Vergleich Pflicht.

## Zeitreise (in Umsetzung)

Die Zeitreise soll einen früheren Stand zunächst unter einer temporären Adresse zeigen. Erst nach Ihrer Entscheidung wird er übernommen. Die Vorschau ersetzt den Restore-Test nicht.

## Gut zu wissen

- Prüfen Sie Restore-Tests regelmäßig, nicht nur nach einem Vorfall.
- Ein Restore kann Neueres überschreiben. Der Plan warnt davor.
- Der Speicher wächst durch Sicherungen. Das Plan-Limit für Speicher gilt auch dafür.

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| `backup.failed` | Erstellung abgebrochen, oft Speicher voll. | Speicher prüfen, neue Sicherung anlegen. |
| `backup.restore_test_failed` | Die Sicherung lässt sich nicht sauber zurückspielen. | Neue Sicherung anlegen, Restore-Test wiederholen, Ursache untersuchen. |
| `backup.in_progress` (409) | Eine Sicherung läuft schon. | Warten, dann erneut versuchen. |
| `backup.last_verified` (409) | Die letzte geprüfte Sicherung darf nicht gelöscht werden. | Legen Sie zuerst eine neue geprüfte Sicherung an. |

Externe Ziele, Richtlinien, Läufe und Restore-Tests: [Externe Sicherungen](../admin/externe-sicherungen.md).
