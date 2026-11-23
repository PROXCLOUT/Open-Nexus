# Logs und Diagnose

Wie Sie Logzeilen lesen, den Zustand eines Services prüfen und die Diagnose durch die KI nutzen.

> Stand: verfügbar (Entwicklungsstand) für Logs, Gesundheit und Fehlerzustände mit nächstem Schritt. Die Diagnose durch die KI ist in Umsetzung.

## Worum geht es?

Wenn ein Service nicht läuft, finden Sie die Ursache meist in den Logs. Das System zeigt Ihnen die Logzeilen, den Gesundheitszustand und, wenn es einen bekannten Fehler erkennt, Ursache, Beleg und nächsten Schritt.

## Logs lesen

1. Öffnen Sie den Service und wählen Sie **Logs** (Reiter).
2. Die neuesten Zeilen stehen unten. Sie können die Anzahl der Zeilen wählen.
3. Über die CLI verfolgen Sie Logs live: `nexus logs <service> -n 200 -f`. Mit Strg+C beenden Sie.

Logtext wird von Steuerzeichen gereinigt. Logs sind Daten. Sie werden nie als Anweisung gelesen.

## Gesundheit

Die Gesundheit zeigt, ob die Zustandsprüfung des Services antwortet:

| Anzeige | Bedeutung |
|---|---|
| **gesund** | Die Prüfung besteht. |
| **ungesund** | Die Prüfung schlägt fehl. Nach mehreren Fehlschlägen in Folge erhalten Sie eine Meldung. |
| **unbekannt** | Der Dienst startet gerade. Die Prüfung läuft noch nicht. |

## Fehlerzustand und nächster Schritt

Wenn das System einen bekannten Fehler erkennt, zeigt der Service eine Diagnose mit drei Teilen:

```json
{
  "state": "deployment.restart_loop",
  "causeKey": "error_state.deployment.restart_loop.cause",
  "params": { "restarts": 5, "seconds": 60 },
  "evidence": [
    { "source": "service:logs", "time": "2026-11-23T12:00:03Z", "text": "Error: connect ECONNREFUSED db:5432" }
  ],
  "nextStep": { "actionId": "service.rollback", "key": "error_state.deployment.restart_loop.next" }
}
```

- **Ursache:** ein Satz, zum Beispiel „Die neue Version startet immer wieder neu.“
- **Beleg:** die Logzeile oder der Messwert, auf den sich die Ursache stützt.
- **Nächster Schritt:** eine Aktion, zum Beispiel ein Rollback. Wo es eine Aktion gibt, führt sie die normale Anfrage mit Plan und Bestätigung aus. Es gibt keine versteckten Befehle.

Der Katalog der Zustände steht im [Vertrag für Fehlerzustände](../../../contracts/error-states.md). Die Zustände sind in Ihrer Sprache beschrieben.

## Diagnose durch die KI (in Umsetzung)

Die KI kann Logs einschätzen und eine Erklärung schreiben. Dabei gilt:

- Jede Einschätzung nennt die Belege, auf die sie sich stützt.
- Die KI führt nichts aus. Sie schlägt höchstens einen Plan vor.
- Geheimnisse in den Logs sind vorher geschwärzt.
- Die Antwort kennzeichnet das verwendete Modell und ob es lokal oder extern lief.

Für die Einrichtung der Modelle siehe [KI-Gateway](ki-gateway.md) und [KI verwalten](../admin/ki-verwalten.md).

## Gut zu wissen

- Die meisten Probleme zeigen sich als Neustart-Schleife, Speichermangel oder fehlgeschlagene Zustandsprüfung. Achten Sie auf die Anzahl der Neustarts.
- Eine Zeile wie `connect ECONNREFUSED` heißt meist: Die Datenbank ist nicht erreichbar. Prüfen Sie Adresse und Name des Datenbank-Dienstes.
- Ein Service, der aus Speichermangel endet, braucht mehr Speicher im Plan oder eine schlankere Anwendung.

## Wenn etwas nicht klappt

| Symptom | Nächster Schritt |
|---|---|
| Keine Logzeilen. | Der Dienst läuft vielleicht nicht. Starten Sie ihn oder prüfen Sie den Status. |
| Die Diagnose nennt eine Ursache, die Sie nicht verstehen. | Melden Sie den Zustand über [Hilfe anfordern](../kunden/hilfe-anfordern.md). |
| Der Zustand `unknown` erscheint. | Das System kennt den Fehler noch nicht. Schreiben Sie mit der Fehlermeldung und der Zeit an den Betreiber. |
