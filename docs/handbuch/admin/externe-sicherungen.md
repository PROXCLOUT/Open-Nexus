# Externe Sicherungen: Ziele, Richtlinien und Wiederherstellung

So sichern Sie Ihre Server und Kundenprojekte auf einen anderen Ort (zum Beispiel einen FTPS-, SFTP- oder S3-Server) und stellen sie bei Bedarf wieder her.

> Stand: verfügbar (Entwicklungsstand) mit simuliertem nexusd. Der Lauf gegen echte restic-Ziele und echte FTPS-/SFTP-Server ist noch nicht abgenommen.

## Worum geht es?

Eine Sicherung auf demselben Server schützt nicht vor einem Serverausfall. Darum legen Sie **Sicherungsziele** an (wohin gesichert wird) und **Richtlinien** (was, wann und wie lange). Die Daten werden **immer auf dem Server verschlüsselt**, bevor sie das Ziel erreichen (restic). Das Ziel sieht nur verschlüsselte Blöcke.

## Welche Ziele gibt es?

S3-kompatibel, Backblaze B2, Azure, Google Cloud, Swift, **SFTP**, **FTPS**, restic REST-Server, lokal oder zweiter Server, und rclone-Dienste als zusätzliche Ziele.

**Empfehlung:** Nehmen Sie **SFTP**, wenn Ihr Anbieter es anbietet (zum Beispiel Hetzner Storage Box). Es ist verschlüsselt, prüft den Server-Fingerabdruck und lässt sich auf einen eigenen Benutzer beschränken. Nehmen Sie **FTPS**, wenn es nur FTP gibt.

### FTP gibt es nur verschlüsselt

Unverschlüsseltes FTP wird **nie** angeboten, auch nicht als Option: Zugangsdaten und Dateinamen würden im Klartext durch das Netz laufen. Zur Wahl stehen **FTPS mit explizitem TLS** (Standard, Port 21) und **FTPS mit implizitem TLS** (Port 990). Wenn Ihr Server nur Klartext-FTP kann, nutzen Sie ein anderes Ziel.

Technisch läuft FTP über rclone unter restic (`restic -r rclone:…`); die Zugangsdaten stehen nur kurz in einer Datei im Arbeitsspeicher des Servers.

### Warum FTP nur eingeschränkt sicher gegen Löschen ist

Ein gutes Ziel erlaubt dem Sicherungs-Zugang nur **Anhängen**, nicht Löschen: Wer den Server übernimmt, kann dann auch die Sicherungen nicht löschen. FTP kann das **nicht erzwingen**. Beim Prüfen zeigt das System darum die Warnung „Dieses Ziel kann Löschen nicht verhindern“. Sie haben zwei Möglichkeiten:

1. Regeln Sie die Aufbewahrung **serverseitig** beim Anbieter (Schnappschüsse des Speichers) oder wählen Sie ein Ziel mit Nur-Anhängen (restic REST-Server mit `--append-only`, SFTP mit eingeschränktem Benutzer, S3 mit Objektsperre).
2. Bestätigen Sie das Risiko mit „Ich weiß, dass dieses Ziel Löschen nicht verhindern kann“. Das Ziel gilt dann als **eingeschränkt** (gelb) und zählt trotzdem als externe Kopie.

## Ziel anlegen

1. Öffnen Sie **System → Sicherungsziele → Ziel hinzufügen**.
2. Wählen Sie die Art und füllen Sie die Felder aus (jedes Feld hat einen Hilfetext mit Beispiel).
3. Das System **prüft** das Ziel: erreichbar, schreiben, lesen, Löschen verweigert, Objektsperre, Antwortzeit.
4. Das Repository wird angelegt. Sie sehen einmalig den **Notfallschlüssel** und laden ihn herunter. **Ohne diesen Schlüssel sind die Sicherungen verloren, wenn die Control Plane verloren geht.** Bewahren Sie ihn getrennt vom Server auf (Passwortmanager, Safe).

Zugangsdaten werden verschlüsselt gespeichert und nie wieder angezeigt.

## Richtlinie anlegen

Eine Richtlinie legt fest:

- **Bereich:** ganzer Server (nur Betreiber), Abonnement, Projekt oder Umgebung.
- **Zeitplan:** stündlich, täglich, wöchentlich, monatlich oder als Cron-Ausdruck. Die Vorschau zeigt die nächsten Läufe.
- **Aufbewahrung:** wie viele stündliche, tägliche, wöchentliche, monatliche und jährliche Sicherungen bleiben. Beispiel: „Sie behalten: 7 tägliche, 4 wöchentliche und 6 monatliche Sicherungen.“ Pro Zeitraum bleibt die jeweils neueste.
- **Ziele:** mindestens eines außerhalb des Servers.
- **Datenbanken und E-Mail:** Datenbanken werden als konsistenter Dump mitgesichert (Standard an), Postfächer auf Wunsch.
- **Wiederherstellungstest:** standardmäßig **monatlich**.

Das System zeigt die **3-2-1-Regel**: drei Kopien (Livedaten, lokaler Schnappschuss, Kopie am Ziel), zwei Orte, eine Kopie außerhalb des Servers. Ziele mit Warnstatus „ungeprüft“ zählen nicht als externe Kopie.

Wenn Sie die Aufbewahrung **verkürzen**, werden vorhandene Sicherungen gelöscht. Die Vorschau zeigt vorher, wie viele bleiben und wie viele entfallen; Sie müssen es ausdrücklich bestätigen.

Kunden sehen nur Ziele, die Sie freigegeben haben (ohne Adresse und Zugangsdaten), und bleiben innerhalb der Aufbewahrung ihres Tarifs.

## Läufe

Unter **Läufe** sehen Sie jeden Lauf mit Beginn, Dauer, neu gespeicherter Größe, neuen und geänderten Dateien, Zustand und Protokoll. Fehlschläge melden wir beim zweiten Mal in Folge.

## Wiederherstellen

Wählen Sie eine Sicherung und dann:

- **Ganze Umgebung** an Ort und Stelle (vorher entsteht automatisch eine Sicherung des jetzigen Standes),
- **in eine neue Umgebung** (die laufende bleibt unberührt, ideal zum Prüfen),
- **einzelne Dateien oder Ordner** (Sie blättern durch die Sicherung; bestehende Dateien werden nicht überschrieben, die Kopie bekommt die Endung `.restored`, außer Sie erlauben Überschreiben),
- **nur Datenbanken**.

Dateien und Datenbanken lassen sich nur aus einem externen Ziel wiederherstellen. Das System zeigt immer zuerst einen Plan, was passiert und was verloren geht.

## Wiederherstellungstest

Eine Sicherung zählt erst, wenn sie sich wiederherstellen lässt. Darum stellt das System regelmäßig (Standard monatlich) eine Stichprobe in eine **temporäre Kopie** wieder her, prüft, dass Dateien da sind und die Datenbank startet und antwortet, und verwirft die Kopie. Das Ergebnis steht unter **Wiederherstellungstests**; Sie können ihn auch sofort starten. Fehlschläge lösen eine Benachrichtigung aus.

## Betrieb

Der Planer läuft über `bin/console nexus:backup:run` (jede Minute per Cron oder Timer). Schritte und Fehlercodes: [Fehlerbehebung](fehlerbehebung.md), Hintergrund: [Datensicherung und Wiederherstellung](../betrieb/datensicherung-und-wiederherstellung.md).

## Bekannte Grenzen

- Die tatsächliche Bereinigung alter Sicherungen (`restic forget`) braucht die zweite Signatur und läuft nicht automatisch; bis dahin gilt die Aufbewahrung des Ziels (Lebenszyklus-Regeln) oder die Vorschau dient als Richtwert.
- Wiederherstellungstests laufen für Umgebungen, nicht für den Bereich „ganzer Server“.
