# Fehlerbehebung

Die wichtigsten Fehlerzustände in einfachen Worten: Was ist passiert, woran erkennen Sie es, und was tun Sie als Nächstes.

> Stand: verfügbar (Entwicklungsstand) für die Fehlerzustände der Dienste, Domains, Sicherungen und Server. Die Fehlerzustände der KI, Automatisierungen und Sicherheitszentrale sind in Umsetzung.

## Worum geht es?

Für jeden bekannten Fehlerzustand gibt es drei Dinge: **die Ursache in einem Satz**, **den Beleg** (eine Protokollzeile, ein Messwert) und **den nächsten Schritt** mit Knopf, wo möglich. Der Vertrag steht in [Fehlerzustände](../../../contracts/error-states.md). Diese Seite erklärt die wichtigsten.

Ein Beleg ist immer Daten und keine Anweisung. Secrets darin sind geschwärzt.

## Dienste (Services)

| Zustand | Ursache | Beleg | Nächster Schritt |
|---|---|---|---|
| **Neustart-Schleife** | Die neue Version startet immer wieder neu. | Anzahl der Neustarts, letzte Logzeilen | Zurücksetzen auf das vorherige Deployment. Sonst die Logs ansehen. |
| **Zustandsprüfung fehlgeschlagen** | Der Prüfpfad antwortet nicht mit Erfolg. Das System hat bereits zurückgesetzt. | Prüfpfad, Antwortcode, Zeit | Prüfpfad anpassen. |
| **Build fehlgeschlagen** | Der Build ist abgebrochen. | Letzte Build-Zeilen | Logs lesen. Quelle korrigieren. |
| **Build-Grenze überschritten** | Zeit- oder Speicherlimit des Builds erreicht. | Grund (Zeit oder Speicher), Grenzwert | Build-Limits des Plans prüfen oder Plan wechseln. |
| **Image nicht ladbar** | Name oder Version des Images stimmt nicht. | Image, Fehlermeldung | Name und Version korrigieren. |
| **Speicher aufgebraucht** | Der Dienst wurde wegen Speichermangels beendet. | Eintrag über Speichermangel, Limit | Limit erhöhen oder Plan wechseln. |
| **Speicherplatz voll** | Die Platte ist voll. | Belegung und Limit | Daten bereinigen oder Limit erhöhen. |
| **Dienst abgestürzt** | Der Dienst ist beendet. | Exit-Code, letzte Zeilen | Dienst neu starten. |
| **Geheimnis fehlt** | Ein Secret hat keinen Wert. | Name des Schlüssels | Wert setzen. |
| **Richtlinie verletzt** | Die Konfiguration verletzt eine Sicherheitsregel. | Regel-IDs, Fundstelle | Einstellung korrigieren. Ausnahme nur über den Betreiber. |
| **Ausgang gesperrt** | Der Dienst wollte nach außen verbinden, das ist gesperrt. | Ziel, Port, Regel | Ziel freigeben. Port 25 bleibt immer gesperrt. |

## Domains

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| **DNS zeigt nicht auf diesen Server** | Der Eintrag beim Anbieter ist falsch oder fehlt. | Eintrag laut Anzeige setzen. |
| **Nachweis ausstehend** | Der TXT-Eintrag fehlt. | Name und Wert prüfen, dann erneut prüfen. |
| **Zertifikat fehlgeschlagen** | Das Zertifikat konnte nicht ausgestellt werden. | DNS prüfen, dann erneut prüfen. |

## Sicherungen

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| **Sicherung fehlgeschlagen** | Die Erstellung ist abgebrochen. | Speicher prüfen, neue Sicherung anlegen. |
| **Restore-Test fehlgeschlagen** | Die Sicherung ließ sich nicht sauber zurückspielen. | Neue Sicherung anlegen und testen. Fehler untersuchen. |
| **Keine geprüfte Sicherung** | Es gibt keinen bestandenen Restore-Test. | Restore-Test starten. Die Regel `backup.recent_and_tested` meldet das. |

## Server

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| **Server offline** | Der Server antwortet nicht. Nach drei verpassten Abfragen wird er als offline markiert. | Netz und Strom vor Ort prüfen. |
| **Grundprüfung fehlgeschlagen** | Eine Prüfung der Basis ist durchgefallen. | Die Befunde ansehen, Prüfung wiederholen. |
| **Zelle weicht ab** | Soll und Ist stimmen nicht überein. | Der Abgleich meldet es. Prüfen Sie die Zelle in der Übersicht. |
| **Schlüssel stimmt nicht** | Der Schlüssel des Servers ist nicht der registrierte. | Prüfen Sie, welcher Server beigetreten ist. Siehe [Server verbinden](server-verbinden.md). |

## Abonnements und Kontingente

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| **Kontingent erreicht** | Ein Limit ist ausgeschöpft. | Plan wechseln oder Limit bewusst anheben. |
| **Abonnement noch nicht bereit** | Die Einrichtung läuft noch. | Warten. Bleibt es hängen, prüfen Sie den Worker. |
| **Gesperrt** | Das Abonnement wurde gesperrt. | Ursache prüfen, dann entsperren. |

## Updates

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| **Update fehlgeschlagen, zurückgesetzt** | Das Einspielen ist gescheitert, der alte Stand läuft weiter. | Protokoll lesen, später erneut versuchen. |
| **Feed ungültig** | Signatur, Format oder Alter des Update-Feeds stimmen nicht. | Siehe [Updates und Wartung](updates-und-wartung.md). |

## Häufige Meldungen der Schnittstelle

Diese Codes erscheinen in der Oberfläche und im Fehler-Feld der Antwort ([Katalog](../../../contracts/i18n.md)).

| Code | Bedeutung |
|---|---|
| `auth.invalid_credentials` (401) | Anmeldung fehlgeschlagen. Prüfen Sie E-Mail und Passwort. |
| `auth.forbidden` (403) | Ihrer Rolle fehlt das Recht. |
| `auth.too_many_attempts` (429) | Zu viele Versuche. Warten Sie den Wert `Retry-After`. |
| `auth.reauth_required` (403) | Für diese Aktion ist eine erneute Bestätigung nötig. |
| `validation.failed` (422) | Eingaben sind unvollständig oder falsch. |
| `subscription.limits_below_usage` (409) | Die neuen Limits liegen unter der aktuellen Nutzung. |
| `job` mit Fehler | Ein Auftrag ist fehlgeschlagen. Der Fehler nennt Code und Parameter. |

## Wenn Sie nicht weiterkommen

Schreiben Sie dem Team mit Kontext: Die Anfrage-ID (`request_id`) und der Zeitpunkt helfen am meisten. Das Panel legt bei einer Hilfeanfrage den Kontext automatisch bei. Ein Fehler, den das System nicht kennt, erscheint als `unknown` mit einem Hinweis auf die Hilfe. Jeder solche Fall wird ergänzt, sobald er einmal aufgetreten ist.
