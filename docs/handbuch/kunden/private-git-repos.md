# App aus einem privaten GitHub-Repository bereitstellen

So stellen Sie einen Dienst aus einem privaten GitHub-Repository bereit, ohne ein Passwort oder Token weiterzugeben.

> Stand: verfügbar (Entwicklungsstand, auf einem echten Host noch nicht geprüft). Die Funktion ist im Standard **aus**: Der Betreiber muss „Private Git-Repos“ erlauben, und Ihr Abonnement braucht den Zugangsschalter „Private Git-Repos“. Sehen Sie den Schalter „Privates Repository“ nicht, bitten Sie den Betreiber darum.

## Worum geht es?

Für jeden Dienst erzeugt der Server einen eigenen **Deploy-Key**: ein Schlüsselpaar, das nur lesen darf und nur für ein einziges Repository bei GitHub eingetragen wird. Den privaten Teil bekommen Sie nie zu sehen und er verlässt den Server nicht; er gelangt auch nicht in Ihren Dienst. Sie tragen nur den **öffentlichen Schlüssel** bei GitHub ein.

**Zugangsdaten in der Git-Adresse (`https://benutzer:token@github.com/...`) sind nicht mehr erlaubt.** Sie landen sonst in Protokollen und Fehlermeldungen.

## Schritt für Schritt

1. Legen Sie einen Dienst „App aus Git“ (oder eine Website mit Git-Quelle) an und tragen Sie die Adresse Ihres Repositories ein, zum Beispiel `https://github.com/firma/projekt` oder `git@github.com:firma/projekt.git`. Nur GitHub wird unterstützt.
2. Schalten Sie **Privates Repository** ein und legen Sie den Dienst an.
3. Auf der Dienst-Seite erscheint die Karte **Deploy-Key**. Kopieren Sie den öffentlichen Schlüssel mit dem Kopier-Knopf.
4. Öffnen Sie bei GitHub: Ihr Repository → **Settings** → **Deploy keys** → **Add deploy key**. Fügen Sie den Schlüssel ein. **Lassen Sie „Allow write access“ ausgeschaltet.** Der Fingerabdruck bei GitHub muss mit dem in der Karte übereinstimmen.
5. Klicken Sie auf **Verbindung prüfen**. Bei „Verbindung erfolgreich“ können Sie bereitstellen. Die erste Bereitstellung schlägt fehl, solange der Schlüssel bei GitHub fehlt (Meldung „GitHub hat den Deploy-Key nicht akzeptiert“).

## Schlüssel erneuern oder löschen

- **Erneuern:** Der alte Schlüssel gilt sofort nicht mehr. Tragen Sie den neuen bei GitHub ein und entfernen Sie den alten dort. Bis dahin schlagen Bereitstellungen fehl.
- **Löschen:** Der Schlüssel wird auf dem Server gelöscht, der Dienst wird nicht mehr als privat geführt, und die nächste Bereitstellung braucht ein öffentliches Repository oder einen neuen Schlüssel. Entfernen Sie den Eintrag auch bei GitHub. Löschen Sie den Dienst, wird der Schlüssel automatisch gelöscht.

## Wenn etwas nicht klappt

| Meldung | Bedeutung |
|---|---|
| GitHub hat den Deploy-Key nicht akzeptiert | Schlüssel bei GitHub nicht eingetragen, falsches Repository oder frisch erneuert. |
| Das Repository enthält diesen Branch oder Tag nicht | Branch oder Tag in den Dienst-Einstellungen prüfen. |
| Die gespeicherte Git-URL enthält Zugangsdaten | Ältere Dienste: Adresse ohne Zugangsdaten eintragen und das alte Token bei GitHub widerrufen. Die Bereitstellung bleibt gesperrt, bis die Adresse geändert ist. |
| Server-Schlüssel von github.com stimmt nicht überein | Der Abruf wurde zur Sicherheit abgebrochen. Informieren Sie den Betreiber. |
| Private Git-Repositories sind nicht freigeschaltet | Der Betreiber hat die Funktion aus. |
