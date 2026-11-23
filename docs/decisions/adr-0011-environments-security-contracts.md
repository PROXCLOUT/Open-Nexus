# ADR-0011: Umgebung = Zelle, Store-Form, Identitäts- und Zugriffsmodell der Festung

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ergänzt | [ADR-0010](adr-0010-project-layer-fortress.md); Quelle: Begleitdokument „Festung“, Schwachstellen-Matrix N1–N14 |

## Entscheidung

1. **Jede Umgebung ist eine eigene Zelle** (`c-<ulid der Umgebung>`). Produktion existiert immer; Staging ist ein Klon der Produktion (Plan und Bestätigung, Secrets werden nie kopiert); Vorschau gehört zu einem Branch. Ein Projekt ist die Platzierungs- und Isolationseinheit (alle Zellen auf einem Node), Umgebungen untereinander haben kein gemeinsames Netz. Begründung: Staging kann die Produktion nicht erreichen; Nachteil: mehr Zellen, mehr Speicher (Klon per ZFS ist billig).
2. **Kennungen statt Namen (N14):** nexusd adressiert nur `c-<ulid>`/`s-<ulid>`. Namen und `slug` sind Anzeige.
3. **Store:** ein Katalog `/store` mit `kind: template` (die bisherigen Einmalklick-Dienste, weiter als Service `kind: catalog`) und `kind: extension` (Manifest, Klassen `declarative`, `connector`, `system`). Templates sind keine Erweiterungen, weil sie als Service in der Zelle des Kunden laufen und nicht mit Rechten ausgestattet sind; beide teilen Signatur, Vertrauensstufe und Aktualitätsmeldungen.
4. **Umgebungsvariablen ändern = `workload.restart` mit `env`** (vollständiger Satz, keine neue Revision). Variablen gehören genau einem Service (N7).
5. **Support-Zugriff:** Betreiber verwalten (sperren, Limits, löschen markieren, Quarantäne), lesen aber Kundeninhalte nur mit befristeter, begründeter, für den Kunden sichtbarer Freigabe (`x-content`). Der Kunde kann sie widerrufen; ein Betreiber kann sie im Störungsfall selbst anlegen (sichtbar, Stufe `enterprise` optional mit Bestätigung durch den Kunden).
6. **Erneute Bestätigung** (`x-reauth`) für sensible Aktionen; **zweite Signatur** (`x-approval`, WebAuthn, von nexusd geprüft) für Unumkehrbares; Löschen ist erst Markieren mit Karenzzeit; nexusd begrenzt zerstörende Operationen pro Stunde selbst (N5).
7. **Deployment** gilt erst als erfolgreich nach bestandener Zustandsprüfung plus Beobachtungszeit; der Verkehr wechselt erst danach, Fehlschlag setzt zurück (N10). Zurückspielen nennt vorher den Verlust (`Plan.impact`) und sichert immer den jetzigen Stand (N2).
8. **Offen:** Mitgliedschaft auf Projektebene; Schlüsselverwaltung für Audit-Prüfpunkte und Update-Kette (Stufe 1); Aufbewahrungsfristen (rechtlich).

## Konsequenzen

- API-Vertrag wächst von 150 auf rund 240 Operationen; Code von Control Plane, UI und nexusd folgt in der Umsetzungsphase (bricht bis dahin: Services/Domains/Sicherungen hängen an Umgebungen, `Subscription.slug/nodeId` entfallen).
- Pro Regel und Operation sind Tests Pflicht (Regel-Verstoß und Normalfall; nexusd allein; Fuzzing, N4).
