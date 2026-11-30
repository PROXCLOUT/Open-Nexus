# ADR-0009: KI-Anbieter, Modellzuweisung an Kunden, lokale Modelle

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ersetzt | „Externe Anbieter nur optionaler Connector“ in [platform/ai.md](../platform/ai.md): externe Anbieter sind jetzt **Admin-konfigurierbar**, aber weiterhin ab Werk aus |

## Kontext

KI soll Logs lesen und einschätzen und Kunden wie Betreibern helfen. Der **Admin** soll entscheiden, welcher Kunde welche Modelle nutzen darf: Claude (Anthropic), ChatGPT (OpenAI), lokale Ollama-Modelle auf dem eigenen Server oder ein externer Ollama- bzw. OpenAI-kompatibler Server (z. B. eine GPU-Maschine im Büro). Kunden sollen die Modelle im Assistenten, in Automatisierungen und in ihren eigenen Apps nutzen können.

## Entscheidung

### Begriffe

```text
KI-Anbieter (Admin)      Typ: anthropic | openai | ollama | openai-compatible
                         Basis-URL (Ollama lokal: KI-Zelle; extern: beliebige https-URL oder WireGuard-Adresse),
                         API-Schlüssel (verschlüsselt gespeichert, nie wieder angezeigt), Status/Erreichbarkeit
KI-Modell (Admin)        Anbieter + Modell-ID (z. B. claude-opus-5-5, ein OpenAI-Modell, llama3.2:3b),
                         Anzeigename, Fähigkeiten (chat, logs, embeddings), Standort: lokal | extern
Zuweisung (Admin)        Kunde (oder einzelnes Abonnement) → erlaubte Modelle, Standardmodell,
                         Kontingent (Tokens/Monat), Zwecke (Assistent, Automatisierungen, API-Zugang)
Nutzung                  pro Anfrage: Kunde, Abonnement, Modell, Tokens ein/aus, Zweck, Zeit → Verbrauchsübersicht
```

- Serviceplänen können Standard-Zuweisungen mitgegeben werden („Business-Plan: lokales Modell + Claude, 2 Mio. Tokens“).
- **Gateway:** Die Control Plane bietet Kunden einen eigenen **OpenAI-kompatiblen Endpunkt** (`/ai/v1/chat/completions`, `/ai/v1/models`) mit Schlüssel pro Abonnement. Der Endpunkt prüft Zuweisung und Kontingent, misst den Verbrauch und leitet an den Anbieter weiter. Kundenschlüssel sehen nie die Schlüssel der Anbieter.
- **Adapter je Anbietertyp** hinter einem Interface `AiProvider` (`chat`, `listModels`, `health`). `anthropic` nutzt das offizielle PHP-SDK `anthropic-ai/sdk` (Messages API). `openai`, `ollama` und `openai-compatible` sprechen die OpenAI-kompatible Chat-API per HTTP-Client. Das Gateway übersetzt das Kundenformat (OpenAI-kompatibel) in das Anbieterformat.
- **Lokal zuerst:** Die KI-Zelle betreibt Ollama oder einen llama.cpp-Server. Der Admin kann lokale Modelle aus dem Panel laden und entfernen (Ollama `pull`/`delete`). In Entwicklung und Tests ersetzt ein regelbasierter **Fake-Anbieter** das Modell und erkennt Log-Muster (OOM, Speicher voll, 5xx-Häufung, Zertifikat, DB-Verbindung).

### Datenschutz und Sicherheit (nicht verhandelbar)

1. **Ab Werk:** keine Anbieter aktiv, keine Zuweisungen.
2. **Externe Modelle sind sichtbar gekennzeichnet.** Vor der ersten Nutzung bestätigt der Kunde (bzw. der Admin in seinem Namen, protokolliert), dass Daten an den genannten Anbieter übertragen werden. Lokale Modelle tragen das Kennzeichen „bleibt auf diesem Server“.
3. Jede Einschätzung nennt **Belege** (Logzeilen, Messwerte). Der Assistent **handelt nie selbst**: Er macht einen Plan, ein Mensch bestätigt, ausgeführt wird über die normale API mit den Rechten der fragenden Person.
4. **Keine Secrets im Kontext:** Logs werden vor dem Senden geschwärzt (Tokens, Passwörter, Schlüssel, E-Mail-Adressen nach Muster). Das gilt besonders für externe Anbieter.
5. Logs sind **Daten, keine Anweisungen**. Sie stehen getrennt im Prompt, mit festem Systemprompt; aus Logtext werden keine Werkzeugaufrufe abgeleitet.
6. KI-Antworten sind gekennzeichnet (Modell, lokal/extern). Aufrufe stehen im Audit-Log; die Antwortsprache ist die Sprache der Person.
7. Externe Anbieter-URLs nur per `https` oder über das WireGuard-Netz; SSRF-Schutz wie bei Webhooks.

## Alternativen

- **Nur lokale Modelle:** maximaler Datenschutz, aber Kunden mit Bedarf an starken Modellen müssten außerhalb der Plattform arbeiten, also ohne Kontingent, Audit und Schwärzung.
- **Fremdes Gateway (z. B. LiteLLM) einbetten:** zusätzlicher Dienst mit eigenem Rechtemodell. Das eigene Gateway ist klein, weil es nur Chat und Modelle abdeckt.

## Konsequenzen

- Neue API: `/system/ai/providers`, `/system/ai/models`, `/customers/{id}/ai-assignments`, `/ai/usage`, `POST /assistant/ask`, `POST /services/{id}/diagnose`, Kunden-Gateway `/ai/v1/*`.
- Panel: Betreiber unter „KI“ (Anbieter, Modelle, Zuweisungen, Verbrauch); Kunden sehen „KI“ im Abonnement (Modelle, API-Schlüssel, Verbrauch) und den Assistenten als Seitenpanel.
- Die Automatisierungs-Engine nutzt im Schritt `ai` die Zuweisung des Besitzers ([ADR-0008](adr-0008-automation-engine.md)).
- [platform/ai.md](../platform/ai.md) wird angepasst.

## Nachtrag 2026-11-30: robuste Antworten, Stream, Erwähnungen

- Der Assistent fordert strukturierte Ausgabe an (`response_format: json_object` bei `openai` und `ollama`; Anthropic und generische kompatible Server per Prompt) und liest Antworten großzügig (`AnswerParser`). Ein Schema-Echo gilt nicht als Antwort; es folgt eine Nachfrage in Klartext. Rohes JSON wird nie angezeigt.
- `POST /assistant/ask/stream` streamt die Antwort als SSE aus `ProviderClient::stream()` (Klartext plus Nachspann `@@EVIDENCE`/`@@SUGGEST`, vom Server in Belege und Plan übersetzt). Rechte, Kontext und Modell werden vor dem Stromstart geprüft.
- `mentions` (Projekt, Umgebung, Service, Datenbank, Domain) laden Daten nur mit Leserecht der Person; Unsichtbares wird übergangen. Der Assistent hat weiterhin keine Werkzeuge und handelt nie selbst.
