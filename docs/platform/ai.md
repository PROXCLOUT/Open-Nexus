# Eingebaute KI

Quelle: Gesamtkonzept Kapitel 7.11.

**Grundsatz:** KI läuft lokal in eigener KI-Zelle. Externe Anbieter (Claude, OpenAI, externe Ollama-Server) kann der Admin hinzufügen und Kunden zuweisen; ab Werk ist alles aus. Details: [ADR-0009](../decisions/adr-0009-ai-adapter.md). System bleibt ohne Assistent voll bedienbar.

## Was „trainieren“ heißt

| Art | Lokal? | Hardware |
|---|---|---|
| Klassische Modelle von null | Ja | CPU |
| Wissensbasis (ohne Training) | Ja | CPU, schneller mit GPU |
| Offenes Sprachmodell anpassen (Adapter) | Ja | GPU |
| Eigenes Grundmodell von null | **Nein** | Rechenzentrum |

`[Sicher]` Vision: „jeder Kunde bekommt sein angepasstes Modell“ — nicht „wir bauen ein GPT“.

## Drei Ebenen

| Ebene | Inhalt | Wann |
|---|---|---|
| **A – Plattform-Intelligenz** | Betriebsdaten: Normalverkehr, Anomalien, Bots, Kapazität | Immer an, ohne GPU; speist Bot-Schutz |
| **B – Assistent** | Studio/Workbench/Operator; Plan → Mensch bestätigt; Rechte der fragenden Person | Stufe 4; ohne GPU kleines CPU-Modell oder aus |
| **C – Kundenprodukt** | Inferenz-Endpunkt (OpenAI-kompatibel), Wissensbasis, Training, GPU-Zuweisung | Stufe 5 |

## Fähigkeiten

`ki.nutzen` · `ki.inferenz` · `ki.trainieren` · `ki.daten.freigeben` · `ki.gpu` · `ki.modell.verwalten`

## Nicht verhandelbare Regeln

1. Ab Werk nichts freigegeben — ausdrückliche Freigabe pro Quelle
2. Basismodelle geteilt/read-only; Gelerntes gehört dem Projekt (verschlüsselt im Dataset)
3. Adapter von Kunde A antwortet nie Kunde B
4. Projekt löschen löscht das Gelernte
5. Ebene A nur Betriebsmerkmale, nie Inhalte
6. Training in Wegwerf-Zellen ohne Internet
7. Assistent sieht keine Secrets; Logs = Daten, keine Anweisungen

## Betrieb

- Node-Rolle „KI“ bei GPU; Inferenz vor Training; Training bevorzugt nachts
- Modell-Register: Herkunft, Lizenz, Prüfsumme, Signatur
- KI-Antworten gekennzeichnet; Aktionen im Audit
- Kandidaten `[Geraten]`: llama.cpp oder vLLM hinter Adapter

`[Wahrscheinlich]` Wert zuerst in A/B; C ist teuer (GPU-Auslastung).
