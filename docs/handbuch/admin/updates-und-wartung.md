# Updates und Wartung

Wie Sie Updates für die Plattform prüfen, einspielen, verschieben und automatisch im Wartungsfenster erlauben.

> Stand: in Umsetzung. Prüfung des Update-Feeds, Einspielen mit Plan und Bestätigung sowie das Wartungsfenster sind im Code angelegt. Das Update-Center im Panel, die Kanal-Auswahl in der Oberfläche und die Regeln für Kundenabonnements sind in Umsetzung.

Updates für Websites und Erweiterungen Ihrer Kunden behandelt das [Software-Update-Center](software-update-center.md); bekannte Sicherheitslücken die Seite [Schwachstellen](schwachstellen-und-cve.md).

## Worum geht es?

OpenNexus OS wird als unveränderliches Image gepflegt. Ein Update ersetzt das Basissystem als Ganzes, und bei Fehlern gibt es einen Rückweg. Updates kommen über einen signierten Feed. Sie entscheiden, wann sie eingespielt werden, außer bei Sicherheitsupdates.

## Der Update-Feed

- Pro Kanal gibt es eine Datei, signiert mit einem Schlüssel. Ihr Server prüft die Signatur mit dem öffentlichen Schlüssel `NEXUS_UPDATE_PUBKEY`.
- Jeder Feed trägt einen Zeitstempel. Ein älterer Feed wird verworfen, damit niemand einen früheren, verwundbaren Stand einschleusen kann.
- Feeds, die älter als 14 Tage sind, werden ebenfalls verworfen.
- Ist ein Feed ungültig, erscheint die Meldung `update.feed_invalid` mit dem Grund (Signatur, Format, veraltet, Herabstufung oder Verbindung).

## Kanäle

| Kanal | Inhalt | Empfehlung |
|---|---|---|
| **stable** | Geprüfte Versionen. | Für produktive Server. |
| **candidate** | Vorabversionen für einen Testserver. | Für einen Vorab-Server. |
| **edge** | Neueste Entwicklungsstände. | Nur zum Testen. |

Sie wechseln den Kanal über die Einstellungen. Ein Wechsel auf einen instabileren Kanal ist eine bewusste Entscheidung.

## Updates einspielen

1. Öffnen Sie **Updates & Wartung**. Dort sehen Sie die installierte und die verfügbare Version.
2. Prüfen Sie die Hinweise zu der Version. Sicherheitsupdates sind gekennzeichnet.
3. Wählen Sie **einspielen**. Der Plan zeigt, welche Version eingespielt wird und ob ein Neustart nötig ist.
4. Bestätigen Sie. Der Plan verlangt die konkrete Version. Hat sich die verfügbare Version inzwischen geändert, wird die Aktion abgelehnt. So bestätigen Sie nur, was Sie gesehen haben.
5. Der Auftrag läuft. Bei Fehlschlag wird auf den vorherigen Stand zurückgesetzt. Sie erhalten `update.applied` oder `update.failed`.

## Wartungsfenster und automatische Sicherheitsupdates

Ein Wartungsfenster legt fest, wann Updates einspielen dürfen. Der Standard ist täglich 03:00 Uhr, 60 Minuten, Zeitzone UTC. Empfehlenswert ist Ihre lokale Zeitzone, etwa `Europe/Berlin`.

```json
{
  "window": { "weekday": null, "start": "03:00", "durationMinutes": 60, "timezone": "Europe/Berlin" },
  "autoApplySecurity": true
}
```

- `weekday`: 1 bis 7 für Montag bis Sonntag, `null` für täglich.
- Das Fenster darf über Mitternacht gehen.
- Nur **Sicherheitsupdates** werden automatisch eingespielt. Alle anderen Updates bleiben manuell.

Ablauf bei einem Sicherheitsupdate:

```text
Sicherheitsupdate im Feed
    │
    ▼
Ankündigung an Betreiber (einmal je Version)  ──► Kunden erhalten „Wartung geplant“
    │
    ▼
Wartungsfenster beginnt
    │
    ▼
Update wird eingespielt  ──► Erfolg: update.applied
    │                   └──► Fehler: Rückkehr zum alten Stand, update.failed
    ▼
Ergebnis im Protokoll
```

## Verschieben

Sie können automatische Updates verschieben, etwa wenn ein wichtiges Ereignis ansteht. Eine Verschiebung ist befristet. Die maximale Dauer legt das System fest. Eine zu lange Verschiebung wird abgelehnt (`update.postpone_too_long`). Verschieben heißt nie, ein Sicherheitsupdate dauerhaft zu ignorieren. Die Regel `update.security_applied` meldet, wenn ein Sicherheitsupdate länger als sieben Tage offen ist.

## Regeln für Updates (N12)

Automatische Updates sollen vorhersehbar sein. Dafür gelten diese Regeln ([Schwachstellen-Matrix, N12](../../vision/schwachstellen-matrix.md)):

1. **Ankündigung:** Jeder Kunde, dessen Dienst betroffen ist, erhält vorher eine Meldung.
2. **Keine Überraschungen bei Laufzeiten:** Ein Sprung über eine Version, die Laufzeit oder Datenbank eines Kunden ändert, wird nie automatisch eingespielt. Er braucht einen Probelauf im Klon und die Freigabe durch den Kunden oder Entwickler.
3. **Ergebnis sichtbar:** Jedes Update ist im Protokoll nachvollziehbar.
4. **Rückweg:** Ein fehlgeschlagenes Update setzt auf den vorherigen Stand zurück.

## Gut zu wissen

- Die Plattform-Updates und die Updates von Erweiterungen sind getrennt. Erweiterungen erklärt [Store und Erweiterungen](store-und-erweiterungen.md).
- Ein Neustart nach einem Update ist möglich. Der Plan nennt ihn vorher.

## Wenn etwas nicht klappt

| Meldung | Ursache | Nächster Schritt |
|---|---|---|
| `update.feed_invalid`, Grund „signature“ | Die Signatur passt nicht zum Schlüssel. | Prüfen Sie `NEXUS_UPDATE_PUBKEY` und die Quelle des Feeds. |
| `update.feed_invalid`, Grund „stale“ | Der Feed ist veraltet. | Der Herausgeber muss den Feed neu signieren. |
| `update.version_changed` | Die verfügbare Version hat sich geändert. | Prüfen Sie die neue Version und bestätigen Sie erneut. |
| `update.failed` | Das Einspielen ist fehlgeschlagen und zurückgesetzt worden. | Prüfen Sie das Protokoll und versuchen Sie es später erneut. |
