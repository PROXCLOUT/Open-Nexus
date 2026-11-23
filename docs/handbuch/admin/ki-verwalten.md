# KI verwalten

Wie Sie KI-Anbieter einrichten, Modelle freigeben, Kunden zuweisen und den Verbrauch überwachen.

> Stand: in Umsetzung. Die Schnittstellen für Anbieter, Modelle, Zuweisungen und Verbrauch sind festgelegt. Im Code sind sie derzeit Platzhalter, die `501 feature.not_available` antworten. Diese Seite beschreibt das Ziel nach [ADR-0009](../../decisions/adr-0009-ai-adapter.md).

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
3. Geben Sie die Basis-Adresse an. Lokal ist das die KI-Zelle, extern eine `https`-Adresse oder eine Adresse im WireGuard-Netz.
4. Geben Sie den API-Schlüssel ein. Er wird verschlüsselt gespeichert und danach nie mehr angezeigt.
5. Prüfen Sie die Erreichbarkeit. Der Status zeigt, ob der Anbieter antwortet.

Externe Adressen müssen `https` nutzen oder im WireGuard-Netz liegen. Andere Adressen werden abgewiesen (`ai.provider_url_forbidden`).

## Lokale Modelle

Mit Ollama können Sie Modelle direkt aus dem Panel laden und wieder entfernen. Lokale Modelle bleiben auf dem Server. Sie sind daher die datenschutzfreundliche Wahl. Ein Modell von der Platte zu löschen, braucht Plan-und-Bestätigen.

## Modelle freigeben

Ein Modell gehört zu einem Anbieter und trägt Anzeigename, Fähigkeiten und Standort. Der Standort ist wichtig: `lokal` bedeutet, dass die Daten den Server nicht verlassen. `extern` bedeutet, dass Daten an den Anbieter übertragen werden. Externe Modelle werden für Kunden deutlich gekennzeichnet.

## Zuweisungen an Kunden

Pro Kunde oder Abonnement legen Sie fest:

- erlaubte Modelle,
- ein Standardmodell,
- ein Monatskontingent in Tokens,
- die Zwecke: Assistent, Automatisierungen, API-Zugang.

Ein Serviceplan kann Standardzuweisungen mitgeben, etwa „lokales Modell plus Claude, 2 Mio. Tokens“.

## Einwilligung

Bevor ein Kunde ein externes Modell nutzt, muss die Einwilligung vorliegen. Sie bestätigt, dass Daten an den genannten Anbieter übertragen werden. Der Kunde erteilt sie selbst. Sie können sie in seinem Namen setzen, dann wird das protokolliert. Ohne Einwilligung antwortet der Server mit `ai.consent_required`.

## Schutz der Daten

- Logs werden vor dem Senden an einen Anbieter geschwärzt: Tokens, Passwörter, Schlüssel und E-Mail-Adressen nach Muster.
- Logs sind Daten, keine Anweisungen. Aus Logtext werden keine Aktionen abgeleitet.
- Der Assistent handelt nie selbst. Er schlägt einen Plan vor, und ein Mensch bestätigt ihn.
- Jede Einschätzung nennt die Belege.
- KI-Antworten sind gekennzeichnet (Modell, lokal oder extern). Aufrufe stehen im Protokoll, Inhalte nicht.

## Kontingente und Verbrauch

Das Gateway prüft bei jeder Anfrage Zuweisung und Kontingent. Bei 80 % erhält der Kunde eine Warnung. Bei 100 % antwortet das Gateway mit `429 ai.quota_exceeded`. Den Verbrauch sehen Sie unter **KI**, aufgeteilt nach Kunde, Abonnement, Modell und Zweck.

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
