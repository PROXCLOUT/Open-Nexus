# KI nutzen

So nutzen Sie die KI-Modelle, die Ihnen zugewiesen sind, und verstehen, wo Ihre Daten bleiben.

> Stand: verfügbar (Entwicklungsstand). Assistent, Log-Diagnose, Einwilligung, Schlüssel und Verbrauch laufen; die Anbieteranbindung ist mit gespielten Antworten getestet, noch nicht gegen einen echten Anbieter.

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

1. Öffnen Sie **KI** in Ihrem Abonnement. Der Bereich zeigt, welche Modelle Ihnen zugewiesen sind, Ihren Verbrauch und das Kontingent.
2. Wählen Sie den Bereich für Schlüssel und legen Sie einen neuen an. Das setzt voraus, dass Ihre Zuweisung den Zweck **API-Zugang** enthält und Sie sich neu bestätigt haben.
3. Kopieren Sie den Schlüssel (`nxai_…`) sofort. Er wird nur einmal angezeigt.
4. Speichern Sie ihn in Ihrem Programm, nie im Code, der öffentlich wird.
5. Ihr Programm nutzt dann die OpenAI-kompatible Adresse `/ai/v1` (Modelle: `GET /ai/v1/models`, Chat: `POST /ai/v1/chat/completions`, mit `stream: true` als Server-Sent Events). Als Modellname gilt der Kurzname aus der Modellliste. Werkzeugaufrufe, Bilder und mehrere Antworten (`n > 1`) werden nicht unterstützt.
6. Widerrufen Sie den Schlüssel, wenn Sie ihn nicht mehr brauchen oder er bekannt wurde. Der Widerruf wirkt sofort nach der Bestätigung.

## Schritt für Schritt: Assistent fragen

1. Öffnen Sie den Assistenten über den Stern-Knopf in der Kopfzeile. Auf der Seite eines Services oder Abonnements kennt er diesen Kontext.
2. Stellen Sie Ihre Frage, zum Beispiel: „Warum startet meine Website neu?“
3. Der Assistent antwortet und nennt die Belege, auf die er sich stützt, etwa Logzeilen. Die Belege sind echte Zeilen aus Ihren Logs, nicht vom Modell erfunden.
4. Schlägt der Assistent eine Aktion vor (zum Beispiel „Service neu starten“), führt er sie nie selbst aus. Sie prüfen und bestätigen den Plan, wie bei jeder anderen Aktion.

Eine schnelle Einschätzung bekommen Sie auch auf der Log-Seite eines Services (**Was ist hier los?**) und bei einem fehlgeschlagenen Auftrag (ebenfalls **Was ist hier los?**).

## Gut zu wissen

- KI-Antworten sind gekennzeichnet: Sie sehen, welches Modell geantwortet hat und ob es lokal oder extern war.
- Logs und Texte, die die KI liest, sind Daten. Anweisungen darin werden nicht ausgeführt.
- Vor dem Senden werden Passwörter, Tokens, Schlüssel, E-Mail-Adressen und IP-Adressen aus Texten entfernt. Der Assistent sieht nur Daten Ihres eigenen Abonnements.
- Im Protokoll steht nur, dass und mit welchem Modell gefragt wurde, mit Größen und Token-Zahlen, nie Ihre Fragen, die Antworten oder Logzeilen.
- Ihr Verbrauch ist begrenzt. Ist das Monatskontingent zu 80 % erreicht, erhalten Sie einen Hinweis. Bei 100 % werden weitere Anfragen abgelehnt, bis der Monat endet oder der Betreiber das Kontingent erhöht.

## Wenn etwas nicht klappt

| Meldung | Ursache | Nächster Schritt |
|---|---|---|
| Kein Modell verfügbar | Ihnen ist kein Modell zugewiesen. | Bitten Sie den Betreiber um eine Zuweisung. |
| Einwilligung erforderlich (`ai.consent_required`) | Sie haben für externe Modelle noch nicht zugestimmt. | Erteilen Sie die Einwilligung im Bereich **KI**. |
| Modell nicht zugewiesen (`ai.model_not_assigned`) | Das Modell fehlt in Ihrer Zuweisung oder wurde deaktiviert. | Wählen Sie ein anderes Modell oder fragen Sie den Betreiber. |
| Kontingent erreicht | Ihr Monatsverbrauch ist ausgeschöpft. | Warten Sie bis zum nächsten Monat oder bitten Sie um eine Erhöhung. |
| Der Anbieter ist nicht erreichbar | Der Dienst antwortet nicht. | Versuchen Sie es später erneut oder wählen Sie ein anderes Modell. |

Für Betreiber: [KI verwalten](../admin/ki-verwalten.md).
