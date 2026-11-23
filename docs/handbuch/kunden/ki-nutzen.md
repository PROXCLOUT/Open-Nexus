# KI nutzen

So nutzen Sie die KI-Modelle, die Ihnen zugewiesen sind, und verstehen, wo Ihre Daten bleiben.

> Stand: in Umsetzung. Der Vertrag und die Oberfläche sind festgelegt. Die Funktion ist im Code noch nicht lauffähig. Diese Seite beschreibt das Ziel.

## Worum geht es?

Sie können KI-Modelle im Assistenten, in Automatisierungen und in eigenen Programmen nutzen. Welche Modelle Ihnen zur Verfügung stehen, legt der Betreiber fest. Sie sehen Ihre Modelle, Ihren Verbrauch und Ihre Schlüssel im Bereich **KI** Ihres Abonnements.

## Lokal oder extern?

| Modell | Wo läuft es? | Was passiert mit Ihren Daten? |
|---|---|---|
| **Lokal** | Auf dem Server des Betreibers. | Die Daten bleiben auf diesem Server. Das Panel kennzeichnet das mit „bleibt auf diesem Server“. |
| **Extern** | Beim Anbieter, zum Beispiel Anthropic oder OpenAI. | Die Daten werden an den Anbieter übertragen. Das Panel kennzeichnet das deutlich. |

Lokale Modelle sind die datenschutzfreundlichere Wahl. Externe Modelle sind oft leistungsfähiger.

## Einwilligung

Bevor Sie ein externes Modell zum ersten Mal nutzen, müssen Sie bestätigen, dass Daten an den genannten Anbieter übertragen werden. Ohne diese Bestätigung funktioniert kein externes Modell. Der Betreiber kann die Bestätigung auch in Ihrem Namen setzen, dann wird das protokolliert.

Sie können die Einwilligung jederzeit widerrufen. Danach nutzt Ihr Abonnement keine externen Modelle mehr.

## Schritt für Schritt: API-Schlüssel anlegen

1. Öffnen Sie **KI** in Ihrem Abonnement.
2. Wählen Sie den Bereich für Schlüssel und legen Sie einen neuen an.
3. Kopieren Sie den Schlüssel sofort. Er wird nur einmal angezeigt.
4. Speichern Sie ihn in Ihrem Programm, nie im Code, der öffentlich wird.
5. Widerrufen Sie den Schlüssel, wenn Sie ihn nicht mehr brauchen oder er bekannt wurde.

## Schritt für Schritt: Assistent fragen

1. Öffnen Sie den Assistenten über das Seitenpanel.
2. Stellen Sie Ihre Frage, zum Beispiel: „Warum startet meine Website neu?“
3. Der Assistent antwortet und nennt die Belege, auf die er sich stützt, etwa Logzeilen.
4. Schlägt der Assistent eine Aktion vor, führt er sie nie selbst aus. Sie bestätigen den Plan, wie bei jeder anderen Aktion.

## Gut zu wissen

- KI-Antworten sind gekennzeichnet: Sie sehen, welches Modell geantwortet hat und ob es lokal oder extern war.
- Logs und Texte, die die KI liest, sind Daten. Anweisungen darin werden nicht ausgeführt.
- Vor dem Senden werden Passwörter, Tokens und E-Mail-Adressen aus Texten entfernt, besonders bei externen Anbietern.
- Ihr Verbrauch ist begrenzt. Ist das Monatskontingent zu 80 % erreicht, erhalten Sie einen Hinweis. Bei 100 % werden weitere Anfragen abgelehnt, bis der Monat endet oder der Betreiber das Kontingent erhöht.

## Wenn etwas nicht klappt

| Meldung | Ursache | Nächster Schritt |
|---|---|---|
| Kein Modell verfügbar | Ihnen ist kein Modell zugewiesen. | Bitten Sie den Betreiber um eine Zuweisung. |
| Einwilligung erforderlich | Sie haben für externe Modelle noch nicht zugestimmt. | Erteilen Sie die Einwilligung im Bereich **KI**. |
| Kontingent erreicht | Ihr Monatsverbrauch ist ausgeschöpft. | Warten Sie bis zum nächsten Monat oder bitten Sie um eine Erhöhung. |
| Der Anbieter ist nicht erreichbar | Der Dienst antwortet nicht. | Versuchen Sie es später erneut oder wählen Sie ein anderes Modell. |

Für Betreiber: [KI verwalten](../admin/ki-verwalten.md).
