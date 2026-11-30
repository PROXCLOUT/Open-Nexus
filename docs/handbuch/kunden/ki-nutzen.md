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

1. Öffnen Sie den Assistenten über den Stern-Knopf in der Kopfzeile. Auf der Seite eines Services, Projekts, einer Umgebung, Domain oder eines Abonnements kennt er diesen Kontext (steht unter den Fragevorschlägen).
2. Wählen Sie einen **Fragevorschlag** über dem Eingabefeld (er hängt von der Seite ab, z. B. „Warum ist der Service langsam?“ auf einem Service, „Wie viele Projekte gibt es?“ überall) oder tippen Sie Ihre eigene Frage. **Enter** sendet, **Umschalt+Enter** macht eine neue Zeile, **Esc** schließt das Fenster.
3. Mit **@** (oder dem @-Knopf) erwähnen Sie Projekte, Umgebungen, Services, Datenbanken und Domains, die Sie sehen dürfen: Die Liste lässt sich nach Art filtern und durchsuchen, Pfeiltasten und Enter wählen. Der Assistent bekommt dann deren Status und Aufbau mit. Fremde oder nicht sichtbare Einträge werden ignoriert.
4. Die Antwort erscheint **Wort für Wort**, während das Modell schreibt; **Stopp** bricht ab. Lokale Modelle auf der CPU brauchen bis zu einer Minute, die Verbindung bleibt dabei offen. Danach folgen die **Belege** (einklappbar), das Modell mit der Kennzeichnung lokal/extern und ein Kopieren-Knopf. Schlägt etwas fehl, steht der echte Grund da, mit **Nochmal versuchen**.
5. Schlägt der Assistent eine Aktion vor (zum Beispiel „Service neu starten“), führt er sie nie selbst aus. Sie prüfen und bestätigen den Plan, wie bei jeder anderen Aktion.

### Chats (Reiter oben)

Oben im Assistenten stehen Ihre offenen Chats als Reiter. **+** legt einen neuen Chat an (höchstens 10 gleichzeitig), ein Doppelklick oder der Stift benennt den Reiter um, **×** schließt ihn und löscht seinen Verlauf. Ohne eigenen Namen heißt der Chat wie Ihre erste Frage. Jeder Reiter behält seinen eigenen Verlauf, seinen Entwurf und seine @-Erwähnungen. Die Chats liegen auf dem Server, also auch nach dem Neuladen und auf einem anderen Gerät da. Sie gehören nur Ihnen: Kein anderer Benutzer und kein Betreiber kann sie lesen. Chats ohne neue Nachricht werden nach 30 Tagen gelöscht.

### Was der Assistent kann (Knopf „Tools“)

Er hat keine eigenen Werkzeuge: Der Server liest die Daten mit Ihren Rechten und gibt sie ihm mit der Frage mit. Das sind: eine **Übersicht** (Anzahl und Namen Ihrer Projekte, Umgebungen, Services; was Aufmerksamkeit braucht), die mit **@** gewählten Dinge, auf der Seite eines **Services** zusätzlich Status, Gesundheit, letzte Deployments und die letzten Logzeilen (Zugangsdaten geschwärzt), und ein Neustart-Vorschlag. Messwerte, Verläufe und Ereignisse liest er nicht, Daten anderer Kunden sieht er nie.

**Handbuch durchsuchen:** Zu Fragen wie „Wie richte ich eine Domain ein?“ sucht der Server die passenden Abschnitte im Kundenhandbuch (höchstens vier, gekürzt) und gibt sie dem Assistenten mit. Er zitiert sie als Link in der Antwort; die zitierten Abschnitte stehen auch unter **Belege** und führen zur Handbuchseite. Er zitiert nur, was er bekommen hat. Steht die Antwort nicht im Handbuch, sagt er das. Betreiberseiten des Handbuchs bekommen Kunden nie. Der Assistent kennt grundsätzlich nur, was Sie selbst sehen dürfen: Ihre Abonnements, Projekte, Umgebungen und Services, nie Daten anderer Kunden und nie Daten des Servers oder der Sicherheitszentrale.

Kleine lokale Modelle halten sich manchmal nicht an das Antwortformat. Die Plattform fordert strukturierte Ausgabe an, liest Antworten großzügig und fragt notfalls einmal in Klartext nach; rohes JSON sehen Sie nie.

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
