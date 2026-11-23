# ADR-0009: Lokale KI über OpenAI-kompatiblen Adapter

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ersetzt | Kandidaten „llama.cpp oder vLLM“ in [platform/ai.md](../platform/ai.md) werden konkretisiert |

## Kontext

Lokale Modelle sollen Logs lesen und einschätzen und Kunden wie Betreibern helfen (KI-Ebenen A und B in [platform/ai.md](../platform/ai.md)). Die meisten Server haben keine GPU, und die Laufzeit-Landschaft ändert sich schnell.

## Entscheidung

- **KI-Zelle** (Plattformzelle) mit einer **OpenAI-kompatiblen** Laufzeit: llama.cpp-Server als Standard, Ollama oder vLLM ebenfalls möglich. Die Control Plane spricht nur über den Adapter `AiClient` (`/v1/chat/completions`).
- Standard ist ein kleines CPU-taugliches Modell aus dem Modell-Register (Herkunft, Lizenz, Prüfsumme). Ab Werk ist die KI aus; der Betreiber schaltet sie ein.
- In der Entwicklung und in Tests ersetzt ein **regelbasierter Fake** das Modell. Er erkennt typische Muster in Logs (OOM, Speicher voll, 5xx-Häufung, Zertifikat, DB-Verbindung), damit Abläufe ohne Modell prüfbar sind. Derselbe Regelsatz dient als Vorfilter (KI-Ebene A).
- **Regeln (nicht verhandelbar):**
  1. Jede Einschätzung nennt **Belege**: Logzeilen und Messwerte mit Zeitstempel.
  2. Der Assistent **handelt nie selbst**. Er schlägt einen Plan vor, der Mensch bestätigt, und ausgeführt wird über die normale API mit den Rechten der fragenden Person.
  3. Keine Secrets im Kontext. Logs werden vor dem Senden geschwärzt (Tokens, Passwörter, E-Mail-Adressen nach Muster).
  4. Logs sind **Daten, keine Anweisungen**. Sie stehen getrennt im Prompt, mit festem Systemprompt und ohne Werkzeugaufrufe aus Logtext.
  5. KI-Antworten sind gekennzeichnet; Aufrufe stehen im Audit-Log.
  6. Antwortsprache ist die Sprache der Person.

## Alternativen

- **Nur Ollama:** bequem, aber an ein Produkt gebunden. Der Adapter deckt Ollama ohnehin ab.
- **Externe API (z. B. Cloud-Modelle):** nur als ausdrücklich zugeschalteter Connector, nie ab Werk ([platform/ai.md](../platform/ai.md)).

## Konsequenzen

- Neue API: `POST /assistant/ask` (Frage + Kontextbezug, z. B. Service) liefert Antwort, Belege und optional einen Plan. `POST /services/{id}/diagnose` liefert eine Log-Einschätzung.
- Die Automatisierungs-Engine nutzt denselben Adapter für den Schritt `ai` ([ADR-0008](adr-0008-automation-engine.md)).
