# ADR-0006: Frontend Vue 3 + TypeScript, mehrsprachig per Schlüssel

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ersetzt | Annahme „Frontend offen“ in [ADR-0004](adr-0004-tech-stack.md), offene Entscheidung #5 |

## Kontext

Drei Sichten (Studio, Workbench, Operator) sollen ausschließlich über die öffentliche API arbeiten. Die Oberfläche muss von Beginn an mehrsprachig sein (Deutsch zuerst, Englisch parallel) und Benachrichtigungen, etwa zu Updates, in der Sprache des Benutzers zeigen.

## Entscheidung

- **Vue 3 + TypeScript + Vite** als eigenständige Single-Page-App, ohne Komponenten-Framework und mit einem eigenen, kleinen CSS-Design-System.
- API-Typen werden aus [`contracts/openapi.yaml`](../../contracts/openapi.yaml) generiert (`openapi-typescript`). Es gibt keine versteckten Endpunkte.
- **Mehrsprachigkeit über Schlüssel:** Server senden `code`/`key` + `params`, nie fertige Sätze. Die Übersetzung passiert in der UI (vue-i18n). Regeln: [`contracts/i18n.md`](../../contracts/i18n.md).
- Mitgeliefert werden `de`, `en`, `fr` und `es`. Eine weitere Sprache braucht nur eine neue Datei je Komponente.

## Alternativen

- **Twig + Symfony UX:** kürzere Build-Kette, aber API-first wäre nur Disziplin und nicht technisch erzwungen. Außerdem wäre die Übersetzung über zwei Schichten verteilt.

## Konsequenzen

- Zweite Build-Kette (Node), aber nur für die Entwicklung; ausgeliefert werden statische Dateien.
- Für Sprachen gilt dieselbe Regel in Mail, CLI und MCP: Schlüssel + Parameter, Darstellung am Rand.
