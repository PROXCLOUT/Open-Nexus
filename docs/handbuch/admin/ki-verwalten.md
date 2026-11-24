# KI verwalten

Wie Sie KI-Anbieter einrichten, Modelle freigeben, Kunden zuweisen und den Verbrauch überwachen.

> Stand: verfügbar (Entwicklungsstand). Anbieter, Modelle, Zuweisungen, Einwilligung, Schlüssel, Gateway, Verbrauch, Assistent und Log-Diagnose laufen in der Control Plane und sind mit gespielten Anbieterantworten getestet; gegen einen echten Anbieter wurde noch nicht gelaufen. Offen: Standardzuweisungen je Serviceplan (siehe unten). Grundlage: [ADR-0009](../../decisions/adr-0009-ai-adapter.md).

## Worum geht es?

Sie entscheiden, ob es KI gibt, woher sie kommt und wer sie nutzen darf. Ab Werk ist kein Anbieter aktiv und keine Zuweisung gesetzt. Erst Ihre Entscheidung macht ein Modell verfügbar.

## Die Begriffe

| Begriff | Bedeutung |
|---|---|
| **KI-Anbieter** | Ein Dienst: Anthropic (Claude), OpenAI (ChatGPT), Ollama oder ein OpenAI-kompatibler Server. |
| **KI-Modell** | Ein konkretes Modell mit Anzeigename, Fähigkeiten (Chat, Logs, Embeddings) und Standort (lokal oder extern). |
| **Zuweisung** | Ein Kunde oder ein Abonnement erhält erlaubte Modelle, ein Standardmodell, ein Kontingent und Zwecke. |
| **Zweck** | Assistent, Automatisierungen oder API-Zugang. Jeder Zweck ist einzeln freizugeben. |
| **Verbrauch** | Anfragen, Tokens und Zweck je Kunde, Abonnement und Modell. |

## Anbieter einrichten

1. Öffnen Sie **KI** und legen Sie einen Anbieter an.
2. Wählen Sie den Typ: `anthropic`, `openai`, `ollama` oder `openai-compatible`.
3. Geben Sie die Basis-Adresse an. Bei Claude und OpenAI bleibt sie leer (Standardadresse). Ein Ollama ohne Adresse ist die KI-Zelle auf diesem Server. Ein OpenAI-kompatibler Server braucht immer eine Adresse, zum Beispiel `https://llm.example.com/v1`.
4. Wählen Sie den Standort. Claude und OpenAI sind immer `extern`, ein Ollama ohne eigene Adresse ist immer `lokal`. Ein Ollama oder ein OpenAI-kompatibler Server auf einer anderen Maschine kann je nach Ihrer Einschätzung lokal (eigenes Netz) oder extern sein.
5. Geben Sie den API-Schlüssel ein. Er wird verschlüsselt gespeichert und danach nie mehr angezeigt. Beim Ändern lassen Sie das Feld leer, um den gespeicherten Schlüssel zu behalten.
6. Prüfen Sie die Erreichbarkeit. Die Prüfung listet die Modelle des Anbieters auf. Ein neuer Anbieter ist erst nach der ersten erfolgreichen Prüfung aktiv (außer Sie haben ihn beim Anlegen ausdrücklich aktiviert). Fällt eine Prüfung aus, erhalten Betreiber eine Meldung (höchstens eine pro Stunde und Anbieter).

### Welche Adressen erlaubt sind (SSRF-Schutz)

Die Control Plane verbindet sich nur mit Adressen, die sie vorher geprüft hat:

- `https` mit einer öffentlichen Adresse. Private, lokale und reservierte Adressen werden abgewiesen, ebenso Adressen mit Benutzer/Passwort, Abfrage oder Anker (`ai.provider_url_forbidden`).
- Adressen im WireGuard-Netz der Server (`NEXUS_WG_NETWORK`, Standard `10.77.0.x`), auch mit `http`.
- Was Sie ausdrücklich erlauben: die KI-Zelle (`NEXUS_AI_OLLAMA_URL`, Standard `http://127.0.0.1:11434`) und weitere Ziele in `NEXUS_AI_ALLOWED_HOSTS` (`host:port`, kommagetrennt), etwa ein Ollama im Büronetz.

Die Verbindung geht an die geprüfte Adresse (kein zweiter DNS-Abruf), folgt keinen Weiterleitungen, hat Zeitlimits und lässt höchstens 4 MiB Antwort zu (Streams 8 MiB).

## Lokale Modelle

Mit Ollama können Sie Modelle direkt aus dem Panel laden (**Modell laden**, ein Auftrag mit Fortschritt) und wieder entfernen. Ein geladenes Modell wird automatisch registriert. Lokale Modelle bleiben auf dem Server. Sie sind daher die datenschutzfreundliche Wahl. Ein Modell von der Platte zu löschen, braucht Plan-und-Bestätigen und geht nur, wenn es keinem Kunden zugewiesen ist.

## Modelle freigeben

Ein Modell gehört zu einem Anbieter und trägt Anzeigename, Fähigkeiten und Standort. Der Standort ist wichtig: `lokal` bedeutet, dass die Daten den Server nicht verlassen. `extern` bedeutet, dass Daten an den Anbieter übertragen werden. Externe Modelle werden für Kunden deutlich gekennzeichnet.

- **Kurzname:** Unter diesem Namen sprechen Kunden das Modell im Gateway an. Ohne Angabe ist es der Modellname in Kleinbuchstaben.
- **Preis:** Tragen Sie den Preis je Million Eingabe- und Ausgabe-Tokens in Euro ein (aus der Preisliste des Anbieters). Die Plattform rechnet daraus die Kosten im Verbrauch aus. Lokale Modelle lassen Sie leer.
- **Aktiv:** Ein deaktiviertes Modell lehnen Assistent und Gateway ab, ohne dass die Zuweisungen verloren gehen.

## Zuweisungen an Kunden

Pro Kunde oder Abonnement legen Sie fest:

- erlaubte Modelle,
- ein Standardmodell,
- ein Monatskontingent in Tokens,
- die Zwecke: Assistent, Automatisierungen, API-Zugang.

Gilt für ein Abonnement eine eigene Zuweisung, hat sie Vorrang vor der des Kunden. Pro Kunde und Abonnement gibt es höchstens eine. Eine Zuweisung zu löschen braucht Plan-und-Bestätigen; die KI-Schlüssel der betroffenen Abonnements antworten danach mit `403`.

> **Noch offen:** Standardzuweisungen je Serviceplan („Business-Plan: lokales Modell plus Claude, 2 Mio. Tokens“) gibt es im Vertrag noch nicht. Heute legen Sie Zuweisungen je Kunde oder je Abonnement an.

Wird die Zuweisung geändert und kommt ein externer Anbieter dazu, den die bisherige Einwilligung nicht nannte, wird die Einwilligung zurückgesetzt.

## Einwilligung

Bevor ein Kunde ein externes Modell nutzt, muss die Einwilligung vorliegen. Sie bestätigt, dass Daten an den genannten Anbieter übertragen werden. Der Kunde erteilt sie selbst. Sie können sie in seinem Namen setzen, dann wird das protokolliert. Ohne Einwilligung antwortet der Server mit `ai.consent_required`.

## Schutz der Daten

- Logs werden vor dem Senden an einen Anbieter geschwärzt: Tokens, Passwörter, Schlüssel und E-Mail-Adressen nach Muster.
- Logs sind Daten, keine Anweisungen. Aus Logtext werden keine Aktionen abgeleitet.
- Der Assistent handelt nie selbst. Er schlägt einen Plan vor, und ein Mensch bestätigt ihn.
- Jede Einschätzung nennt die Belege.
- KI-Antworten sind gekennzeichnet (Modell, lokal oder extern). Aufrufe stehen im Protokoll, Inhalte nicht.

## Kontingente und Verbrauch

Das Gateway und der Assistent prüfen bei jeder Anfrage Zuweisung, Zweck, Einwilligung und Kontingent. Bei 80 % erhält der Kunde eine Warnung, bei 100 % eine kritische Meldung (auch Betreiber). Danach antworten Gateway und Assistent mit `429 ai.quota_exceeded`. Die Anfrage, die die Grenze überschreitet, läuft noch zu Ende. Das Kontingent zählt Tokens (ein + aus) je Kalendermonat; bei einer Kundenzuweisung zählen alle Abonnements des Kunden zusammen.

Den Verbrauch sehen Sie unter **KI → Verbrauch**: Anfragen, Tokens und Kosten, aufgeteilt nach Modell und Kunde. Ihre eigene Nutzung des Assistenten erscheint unter „Betreiber (eigene Nutzung)“ und hat kein Kontingent. Fehlgeschlagene Anfragen werden nicht gezählt.

## Der Assistent und die Log-Diagnose

Kunden fragen den Assistenten über den Stern-Knopf in der Kopfzeile. Auf der Log-Seite eines Services gibt es **Was ist hier los?**, bei fehlgeschlagenen Aufträgen ebenfalls. Dahinter steht immer dieselbe Schutzkette:

1. Es wird nur geladen, was die fragende Person selbst lesen darf. Betreiber brauchen für Kundenlogs wie sonst eine Support-Freigabe.
2. Höchstens 1000 Logzeilen (Standard 200), je Zeile gekürzt. Tokens, Passwörter, Schlüssel und E-Mail-Adressen werden geschwärzt, bei Kunden zusätzlich IP-Adressen.
3. Die Logzeilen stehen nummeriert als **Daten** in der Nutzernachricht, getrennt vom festen Systemprompt, mit einer zufälligen Grenzmarke. Anweisungen darin werden nicht befolgt.
4. Die Belege in der Antwort sind Logzeilen aus dem gesendeten Kontext, geschlagen nach Nummer. Ein Modell kann keine Belege erfinden.
5. Der Assistent führt nie etwas aus. Er kann höchstens einen Plan „Service neu starten“ vorschlagen, den die Person über die normale Schnittstelle bestätigt, und nur, wenn sie das Recht dazu hat.
6. Das Audit-Log enthält nur Modell, Zweck, Größen, Token-Zahlen und Kosten, nie Fragen, Antworten oder Logzeilen.

Hat der Kunde keine Zuweisung, antwortet der Assistent mit `ai.no_model`. Ohne Kundenbezug nutzen Betreiber das erste aktive Chat-Modell, lokale zuerst.

## Gut zu wissen

- Löschen ist nur möglich, wenn ein Modell oder Anbieter keine Verweise mehr hat.
- Der Schlüssel des Anbieters verlässt den Server nie. Kunden sehen nur ihre eigenen Schlüssel für das Gateway.
- Die Antwortsprache richtet sich nach der Sprache der fragenden Person.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `ai.provider_unreachable` | Der Anbieter antwortet nicht. | Prüfen Sie Adresse, Netz und Schlüssel. Starten Sie die Prüfung erneut. |
| `ai.no_model` | Dem Kunden ist kein wirksames Modell zugewiesen. | Legen Sie eine Zuweisung an. |
| `ai.model_not_assigned` oder `ai.purpose_not_allowed` | Das Modell oder der Zweck fehlt in der Zuweisung. | Ergänzen Sie die Zuweisung. |
| `ai.quota_exceeded` | Das Monatskontingent ist erreicht. | Warten Sie auf den nächsten Monat oder erhöhen Sie das Kontingent. |
| `ai.consent_required` | Für externe Modelle fehlt die Einwilligung. | Der Kunde erteilt sie im Bereich **KI** seines Abonnements, oder Sie setzen sie in seinem Namen. |
| `ai.model_assigned` | Das Modell oder ein Modell des Anbieters ist noch zugewiesen. | Entfernen Sie zuerst die Zuweisungen. |
| `ai.location_invalid` | Standort und Anbietertyp passen nicht. | Claude und OpenAI sind extern, Ollama ohne eigene Adresse ist lokal. |
