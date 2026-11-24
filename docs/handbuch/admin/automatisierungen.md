# Automatisierungen

Wie Sie Abläufe automatisieren, die auf Ereignisse, Webhooks oder einen Zeitplan reagieren, und wie Freigaben dabei funktionieren.

> Stand: verfügbar (Entwicklungsstand). Engine, Läufe, Freigaben, eingehende Webhooks und der visuelle Editor sind umgesetzt und mit gespielten Antworten getestet (Fake-Backend, keine echten Anbieter). Nicht enthalten: Geheimnisse in Schritten, das Warten auf das Ende eines gestarteten Auftrags. Siehe „Grenzen“ unten und [ADR-0008](../../decisions/adr-0008-automation-engine.md).

## Worum geht es?

Eine Automatisierung führt Schritte aus, wenn etwas passiert. Beispiel: „Wenn eine Website ausfällt, die Logs von der KI einschätzen lassen, bei einem kritischen Befund eine Freigabe einholen und dann den Service neu starten.“ Die Engine ist in die Plattform eingebaut, kein eigener Dienst. Sie finden sie unter **Automatisierungen**.

## Der Editor

Der Editor zeigt den Ablauf als Diagramm: oben der Auslöser, darunter die Schritte. Bedingungen verzweigen in „ja“ und „nein“. Sie können das Diagramm verschieben und zoomen, einen Schritt anklicken, um ihn rechts zu bearbeiten, und über das Plus auf einer Linie einen Schritt einfügen. Wer lieber eine Liste möchte, schaltet auf „Liste“ um (mit Pfeilen zum Umsortieren).

Beim Einfügen öffnet sich der **Katalog**: Er nennt jede mögliche Aktion in einfachen Worten, mit einem Beispiel. Mehr gibt es nicht. Es gibt bewusst keinen Schritt für eigenen Programmcode.

Unter dem Diagramm erscheint, was noch fehlt (leeres Pflichtfeld, Aktion ohne Freigabe davor). Mit **Testen** geben Sie Beispieldaten ein und sehen den Plan, ohne dass etwas ausgeführt wird, oder starten einen echten Lauf mit diesen Daten.

## Auslöser

| Auslöser | Wann er startet |
|---|---|
| **Ereignis** | Ein Plattform-Ereignis passiert, zum Beispiel `service.health_failed`. Muster wie `service.*` und Gleichheitsfilter auf die Werte des Ereignisses sind möglich. Die Schlüssel stehen im [Ereigniskatalog](../../../contracts/events.md). |
| **Webhook** | Ein Fremdsystem sendet eine signierte Anfrage (siehe unten). |
| **Zeitplan** | Ein Cron-Ausdruck mit Zeitzone, etwa jeden Montag um 06:00 Uhr. Häufiger als alle 5 Minuten ist nicht erlaubt. |
| **Eingehende Route** | Ein anderes System ruft eine Route einer [Integration](integrationen.md) auf und die Anfrage wurde geprüft. Auch für Automatisierungen eines Abonnements, dann nur mit passender Zuordnung. |
| **Manuell** | Sie starten die Automatisierung selbst (auch wenn sie ausgeschaltet ist). |

Eine Automatisierung eines Abonnements sieht nur Ereignisse dieses Abonnements. Eine plattformweite Automatisierung (nur Betreiber) sieht alle. Jedes Ereignis startet je Automatisierung höchstens einen Lauf.

## Der Katalog der Schritte

| Schritt | Was er tut |
|---|---|
| **Service neu starten, starten, stoppen** | Wirkt auf einen Service. Meist der Service aus dem Auslöser. |
| **Deployment starten** | Baut und veröffentlicht die aktuelle Version; vorher entsteht automatisch eine Sicherung. |
| **Auf früheren Stand zurücksetzen** | Setzt Code und Daten zurück. Braucht einen Freigabe-Schritt davor. |
| **Sicherung anlegen** | Sichert eine Umgebung. |
| **Cron-Job jetzt ausführen** | Startet einen geplanten Befehl einmal sofort. |
| **Anfrage nach außen senden** (`http`) | Nur `https`, ohne interne Ziele, ohne Weiterleitungen, mit Zeit- und Größenlimit. |
| **Aktion einer Integration** (`integration_action`) | Ruft eine benannte Abfrage einer [Integration](integrationen.md) auf (nur plattformweite Automatisierungen). Eine schreibende Aktion braucht davor einen genehmigten Freigabe-Schritt, außer sie ist als „ohne Freigabe nutzbar“ markiert. Weitergegeben werden nur die ausgewerteten Felder. |
| **Externe Kennung nachschlagen** (`lookup_ref`) | Findet die Ressource in OpenNexus zu einer Kennung im anderen System. Kein Treffer ist kein Fehler: weiter mit einer Bedingung auf `found`. |
| **KI fragen** (`ai`) | Logs eines Services einschätzen oder einen Text zusammenfassen. Nutzt das Modell, das Ihnen mit dem Zweck „Automatisierungen“ zugewiesen ist. Die Antwort ist nur Information. |
| **Benachrichtigen** (`notify`) | Eine Nachricht an Besitzer, Mitglieder oder (nur plattformweit) Betreiber. |
| **Freigabe einholen** (`approval`) | Hält den Lauf an, bis ein Mensch entscheidet. |
| **Bedingung prüfen** (`condition`) | Vergleicht Werte und springt vorwärts oder beendet den Ablauf. |
| **Warten** (`wait`) | Pausiert 10 Sekunden bis 24 Stunden. Andere Läufe werden dadurch nicht blockiert. |

Schritte laufen der Reihe nach, höchstens 30 je Automatisierung. Schleifen gibt es nicht; Sprünge gehen nur vorwärts. Pro Schritt legen Sie fest, ob ein Fehler den Lauf beendet (**stoppen**) oder der nächste Schritt trotzdem läuft (**weitermachen**).

## Platzhalter und Bedingungen

Werte in Schritten dürfen auf Daten des Auslösers und früherer Schritte verweisen:

- `{{trigger.params.serviceId}}` oder `{{trigger.eventKey}}` für den Auslöser,
- `{{steps.<id>.output.<pfad>}}` für das Ergebnis eines früheren Schritts.

Es wird nur nachgeschlagen, nie gerechnet oder ausgeführt. Ein Wert, der nur aus einem Platzhalter besteht, behält seinen Typ. Bedingungen vergleichen mit `==`, `!=`, `<`, `>`, `<=`, `>=`, `in`, verknüpfen mit `and`, `or`, `not` und Klammern, zum Beispiel `steps.diagnose.output.severity == 'critical'`. Funktionen gibt es nicht.

## Freigaben

Ein `approval`-Schritt hält den Lauf an und legt eine Freigabe an. Wer sie sehen und entscheiden darf, ist `approval.decide` im Abonnement (Betreiber, Inhaber, Administratoren, Entwickler; für plattformweite Automatisierungen nur Betreiber). Die Benachrichtigung „Freigabe erforderlich“ erreicht Kunden und Entwickler des Abonnements bzw. die Betreiber. Unter **Automatisierungen → Freigaben** sehen Sie, was der folgende Schritt tun würde, und können mit einem Kommentar freigeben oder ablehnen.

- **Freigeben:** Der Lauf macht weiter.
- **Ablehnen:** Der Lauf endet mit `approval.rejected` (oder macht weiter, wenn der Schritt „weitermachen“ hat).
- **Ablaufen:** Nach der eingestellten Zeit (5 Minuten bis 7 Tage, Standard 24 Stunden) endet die Freigabe mit `approval.expired`.

Eine Aktion, deren Aufruf erst einen Plan liefert (Zurücksetzen), läuft nur nach einem genehmigten Freigabe-Schritt davor. Das ist eine feste Regel. Ein Mensch, der freigibt, ersetzt nicht die Rechteprüfung: Der Schritt handelt weiter mit den Rechten des Besitzers.

## Läufe

Jeder Lauf zeigt je Schritt Status, Dauer, Eingabe, Ausgabe und Fehler. Geheimnisse und lange Texte sind geschwärzt bzw. gekürzt. Laufende Läufe aktualisieren sich selbst. Sie können einen Lauf **abbrechen** (offene Freigaben werden abgelehnt, bereits gestartete Aktionen laufen weiter) und einen fehlgeschlagenen Lauf **wiederholen**: Der neue Lauf nutzt dieselben Auslöserdaten und die Version des Originals. Ein Lauf behält die Version, mit der er gestartet ist, auch wenn Sie die Automatisierung inzwischen ändern.

Fehlgeschlagene Läufe erzeugen das Ereignis `automation.run_failed`. Erfolgreiche erzeugen keines.

## Wer handelt?

Eine Automatisierung handelt mit den Rechten ihres **Besitzers**, und zwar mit denen, die er zum Zeitpunkt jedes Schritts hat. Besitzer ist, wer die Definition zuletzt gespeichert hat: Ein Entwickler, der die Schritte eines Administrators ändert, wird damit selbst zum Besitzer, die Schritte laufen dann nur noch mit seinen Rechten. Verliert der Besitzer den Zugang, schlagen die Schritte fehl. Die Aktionen laufen durch die echte API, alle Prüfungen gelten unverändert. Eine Automatisierung eines Abonnements darf nur Ressourcen dieses Abonnements berühren.

## Schutz vor Endlosschleifen und Überlast

- Ein Ereignis, das eine Automatisierung selbst ausgelöst hat, startet sie nicht noch einmal.
- Ketten über mehrere Automatisierungen werden nach Tiefe 3 abgebrochen (`automation.loop_detected`).
- Eine Automatisierung darf höchstens 30 Läufe pro Stunde starten (manuelle ausgenommen); darüber hinaus werden Läufe als `automation.loop_detected` aufgezeichnet, ab 60 nicht mehr angelegt. Dieser Abbruch erzeugt keine Benachrichtigung, damit er sich nicht selbst anfeuert.
- Je Abonnement sind 25 Automatisierungen möglich, plattformweit 100.
- Ein Schritt, der aus vorübergehenden Gründen scheitert (Zeitüberschreitung, 5xx, KI-Anbieter nicht erreichbar), wird bis zu dreimal mit wachsendem Abstand wiederholt.

## Vorlagen

Der Katalog enthält Vorlagen (Neustart bei Gesundheitsfehler, KI-Diagnose, Benachrichtigung bei fehlgeschlagenem Deployment, wöchentliche Sicherung, Zurücksetzen nur nach Freigabe, Limit-Warnung; für Betreiber: Server offline, fehlgeschlagenes Update weiterleiten). Sie legen daraus eine ausgeschaltete Automatisierung an und füllen Platzhalter wie `ENVIRONMENT_ID` aus.

## Eingehende Webhooks

Die Adresse einer Automatisierung mit Webhook-Auslöser sieht so aus: `/api/v1/hooks/{token}`. Das Secret (`whsec_…`) wird einmalig beim Anlegen oder bei **Secret erneuern** angezeigt. Der Absender signiert `Zeitstempel + "\n" + Body` mit HMAC-SHA256 und sendet `X-Nexus-Timestamp` und `X-Nexus-Signature: sha256=…`. Der Server lehnt Zeitstempel mit mehr als 5 Minuten Abweichung ab; dieselbe Signatur innerhalb von 10 Minuten wird als Duplikat verworfen. Der JSON-Body steht im Lauf unter `trigger.params.body`. Ein unbekannter Token und eine ausgeschaltete Automatisierung antworten gleich (404). Details und Beispiele: [Benachrichtigungen und Webhooks](benachrichtigungen-und-webhooks.md).

## Grenzen (Stand Entwicklungsstand)

- **Keine Geheimnisse in Schritten:** `{{secret:NAME}}` wird abgelehnt, solange es keinen Geheimnisspeicher für Besitzer gibt. Tragen Sie Zugangsdaten für `http`-Schritte nicht in die Definition ein, wenn andere sie lesen dürfen; sie werden in Läufen zwar geschwärzt, stehen aber in der Definition.
- **Aktionen warten nicht auf das Ende des Auftrags:** Ein Schritt „Service neu starten“ ist beendet, sobald der Auftrag angenommen ist. Ob er gelingt, steht beim Auftrag.
- **„Skalieren“ gibt es nicht** (Services haben keine einstellbare Anzahl).
- **E-Mail als Kanal** folgt den Benachrichtigungseinstellungen der Empfänger, es gibt keinen erzwungenen Versand.
- Schritte aus Integrationen (`integration_action`, `lookup_ref`) und der Auslöser `integration_route` sind erst mit den Integrationen verfügbar.
- Lauf gegen echte KI-Anbieter und echte externe Ziele ist nicht erprobt.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `automation.invalid` (422) | Ein Schritt ist unvollständig oder falsch. | Die Meldung nennt Schritt und Grund; korrigieren Sie ihn im Editor. |
| `automation.version_conflict` (409) | Jemand hat die Automatisierung inzwischen geändert. | Neu laden und erneut ändern. |
| `automation.trigger_invalid` (409) | Das Secret gibt es nur bei Webhook-Auslösern. | Auslöser prüfen. |
| `automation.approval_required` | Eine Aktion mit Plan hat keinen genehmigten Freigabe-Schritt davor. | Freigabe-Schritt davor einfügen. |
| `automation.out_of_scope` | Die Ressource gehört nicht zum Abonnement der Automatisierung. | Ziel korrigieren. |
| `automation.loop_detected` | Die Automatisierung hat sich selbst oder zu oft ausgelöst. | Auslöser und Filter prüfen. |
| `automation.http_url_forbidden` | Ziel nicht erlaubt (nur https, keine internen Adressen). | Anderes Ziel wählen. |
| `approval.expired` / `approval.rejected` | Niemand hat rechtzeitig freigegeben bzw. jemand hat abgelehnt. | Lauf wiederholen. |
| `hook.signature_invalid` (401) | Die Signatur stimmt nicht. | Secret und Berechnung des Absenders prüfen. |
| `hook.timestamp_stale` (401) | Der Zeitstempel ist zu alt. | Uhr des Absenders synchronisieren. |
