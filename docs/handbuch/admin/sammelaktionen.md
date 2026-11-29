# Sammelaktionen

Wie Sie viele Abonnements, Services, Domains oder Kunden auf einmal ändern: mit Vorschau je Element, gestaffelter Ausführung, Ergebnis je Element und Abbruch.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11). Nicht alle Aktionen des Vertrags sind schon freigeschaltet (siehe unten).

## So geht es

1. Setzen Sie in einer Liste (Abonnements, Services, Domains, Kunden) Häkchen. Es erscheint eine **Leiste oben**, die beim Scrollen sichtbar bleibt: „3 ausgewählt“. Mit **Alle N passenden** wählen Sie alles, was dem Filter entspricht (höchstens 200 je Aktion).
2. Wählen Sie eine **Aktion** (nur Aktionen, die Sie überhaupt ausführen dürften, werden angeboten) und füllen Sie die Parameter aus.
3. **Plan:** je Element *wird geändert*, *übersprungen* mit Grund (zum Beispiel „bereits angehalten“) oder *nicht erlaubt*. Der Plan führt dieselben Prüfungen aus wie die Einzelaktion; was die Einzelaktion ablehnt, wird auch hier nie ausgeführt.
4. **Bestätigen.** Die Elemente laufen **gestaffelt** (bis zu 5 gleichzeitig, Gruppen im Abstand von 5 Sekunden). Sie sehen den Fortschritt je Element und, bei Fehlern, Ursache und nächsten Schritt.
5. **Abbrechen** stoppt, was noch nicht gestartet ist; Laufendes wird zu Ende geführt, nichts bricht mittendrin ab. **Fehlgeschlagene wiederholen** legt eine neue Sammelaktion nur für diese Elemente an; Rechte und Zustand werden neu geprüft.

Einstellbar: **Bei Fehler weitermachen** (Standard) oder **anhalten** (die übrigen Elemente werden *abgebrochen*). Eine Wiederholung mit demselben `idempotencyKey` liefert dieselbe Sammelaktion.

## Aktionen

| Liste | Aktionen |
|---|---|
| Abonnements | Tarif wechseln, anhalten, fortsetzen, Limits überschreiben, Update-Richtlinie setzen |
| Services | starten, stoppen, neu starten, neu ausrollen, Software aktualisieren (PHP-Patchstand) |
| Domains | Eigentumsnachweis erneut prüfen |
| Kunden (Betreiber) | anhalten, fortsetzen |
| Software-Updates | siehe [Software-Update-Center](software-update-center.md) |

Noch nicht freigeschaltet (Antwort `bulk.action_not_allowed`): Abonnements auf anderen Server verschieben, Sicherheitsstufe setzen, Mitglied hinzufügen, Einstellungen anwenden, Löschen markieren; Kunden: Standardtarif setzen. Das Löschen mehrerer Dinge (auch „sofort endgültig“, mit einer Unterschrift je Server) ist eine eigene Sammelaktion mit eigenem Plan: [Endgültig löschen › Mehrfachauswahl](endgueltig-loeschen.md).

## Grenzen und Schutz

- Höchstens 200 Elemente je Anfrage, 10 bestätigte Sammelaktionen pro Minute und Person, 3 gleichzeitig laufende.
- Jede Elementaktion läuft mit Ihren Rechten und wird einzeln im Protokoll festgehalten (mit der Kennung der Sammelaktion).
- Sammelaktionen setzen keine Schutzregeln außer Kraft; Elemente in Quarantäne werden übersprungen.
- Ihre Sammelaktionen finden Sie unter **System → Protokoll → Sammelaktionen**; Betreiber sehen alle.
