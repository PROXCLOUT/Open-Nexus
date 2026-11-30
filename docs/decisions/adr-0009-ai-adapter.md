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

## Nachtrag 2026-11-30: Wissen aus dem Handbuch und Rechte-Matrix (Prüfpunkt für Fable vormerken)

**Wissen:** Das Handbuch (und für Betreiber vier Vertragsseiten) wird nach Überschriften zerlegt (`nexus:ai:docs-index`, Cache-Aufwärmen), je Abschnitt mit Zielgruppe, Seite, Überschrift und Anker. Pro Frage wählt ein lexikalischer Bewerter (BM25-artig, ohne externen Dienst) höchstens 4 Abschnitte (höchstens 4800 Zeichen); der Zielgruppenfilter greift vor dem Bewerten. Die Antwort darf nur gegebene Abschnitte zitieren (`[D1]` und `/docs/…`-Links werden umgeschrieben oder entfernt); zitierte Abschnitte sind Belege `{source: "docs", text, link}`.

**Rechte (eine Stelle):** `AssistantScope` (aus den Grants der fragenden Person) entscheidet, was der Assistent überhaupt laden darf; `Assistant::prepare()` fragt dort zuerst, `ContextBuilder` lädt nur. Der Assistent weiß nie mehr, als die Person über die API lesen dürfte.

| Rolle | Übersicht und @-Erwähnungen | Service-Logs / Job | Sicherheitszentrale (`view: world`) | Handbuch |
|---|---|---|---|---|
| Betreiber `administrator` (Inhaber) | alle Kunden, Projekte, Services | ja (`content.access`, Zugriff wird protokolliert) | ja | alles |
| Betreiber `support`, `technician` | alle (nur Status und Namen) | Logs nur mit Support-Freigabe (`support.access_required`), Jobs ja | ja (`security.read`) | alles |
| Betreiber `readonly` | – (kein `ai.use`: 403, Anbieter wird nie aufgerufen) | – | – | – |
| Betreiber mit eigener Rolle | nur was die Rechte des Katalogs erlauben | wie `support`, plus `content.access` falls vergeben | nur mit `security.read` | alles |
| Kunde Inhaber/Admin | nur die eigenen Kunden-/Abo-Ressourcen | eigene Services; fremde IDs → 404 | nein (403), auch wenn `security.read` für die eigenen Ressourcen gilt | nur `kunden` |
| Kunde Entwickler/Redakteur (Abo-Mitglied) | nur das eigene Abo, nicht andere Abos desselben Kunden | eigene Services (Redakteur: `service.logs` ja) | nein | nur `kunden` |
| Kunde nur lesend / ohne Zugriff | – (403/409, Anbieter wird nie aufgerufen) | – | – | – |

Fremde IDs in `mentions` werden stillschweigend übersprungen (nie ein Fehler, der ihr Dasein bestätigt); fremde `serviceId`/`jobId`/`subscriptionId` im Kontext antworten 404. Behoben beim Prüfen: Die Sicherheitsansicht (`view: world`) lieferte Kunden mit `security.read` die plattformweiten offenen Befunde; jetzt nur noch Betreiber. Test: `AiAssistantScopeTest` (je Rolle, liest den Prompt am Fake-Anbieter).

**Chats (Reiter):** `AssistantConversation` (`/assistant/conversations`: listAssistantConversations, createAssistantConversation, getAssistantConversation, renameAssistantConversation, deleteAssistantConversation). Ein Chat gehört genau einer Person, Zugriff nur über `id` und `userId` (fremde ID = 404 wie unbekannt, auch für Betreiber, kein Betreiber-Zugriff); höchstens 10 je Person, höchstens 50 Nachrichten je Chat, 30 Tage nach der letzten Nachricht gelöscht. Der Server hängt Frage (geschwärzt wie beim Modell) und Antwort an, wenn `askAssistant`/`askAssistantStream` ein `conversationId` tragen; ein fremdes `conversationId` wird vor jeder Antwort mit 404 abgelehnt. **Für den nächsten Fable-Prüfpunkt vormerken:** `AssistantScope` und die Rechte-Matrix (`AiAssistantScopeTest`), Chat-Privatsphäre (`AiAssistantConversationTest`), Abruf der Doku nach Zielgruppe.
