# ADR-0010: Projekt-Ebene unter dem Abonnement; Festung vor KI und Automatisierungen

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ersetzt | In [ADR-0007](adr-0007-panel-structure.md) „Abonnement = Zelle“ |

## Kontext

Das verbindliche Begleitdokument [Festung, schlanker Build und Erweiterungs-Store](../vision/festung-build-store.md) legt das Ressourcenmodell `Organisation → Abonnement → Projekt → Umgebung → Ressource` fest. Die harte technische Grenze ist die **Zelle des Projekts**; das Abonnement ist die Berechtigungs- und Kontingentgrenze (Kapitel 2.0 und 10.4). ADR-0007 hatte Abonnement und Zelle gleichgesetzt. Dann könnten sich zwei Projekte desselben Kunden gegenseitig infizieren.

## Entscheidung

1. **Ressourcenmodell:** `Kunde → Abonnement → Projekt → Umgebung (Produktion/Staging/Vorschau) → Services, Domains, Sicherungen`. Das Projekt ist die Platzierungs- und Quarantäne-Einheit; jede Umgebung ist eine eigene Zelle (präzisiert in [ADR-0011](adr-0011-environments-security-contracts.md)). Die Plesk-Struktur bleibt: Ein Plesk-Abonnement entspricht einem Abonnement mit einem oder mehreren Projekten.
2. **Decken-Prinzip:** Server setzt die Obergrenze, das Abonnement darf nur enger, das Projekt nur noch enger. Lockern geht nur per befristeter, begründeter, protokollierter Ausnahme.
3. **Reihenfolge:**
   - Phase 2 läuft zu Ende.
   - **Phase 3:** Projekt-Ebene plus Software-Teil der Festung: Ereignisformat mit Prüfsummen-Kette, Schwärzen an der Quelle, Sitzungen/MFA/erneute Bestätigung, Ausgangssperre inklusive Port 25, Compose-Prüfung, Quarantäne mit Beweissicherung, rund 30 feste Regeln mit Ausnahmetabelle, Sicherheitszentrale.
   - **Phase 4:** KI und Automatisierungen.
4. **Unabhängige Prüfung:** An den Prüfpunkten aus Kapitel 6 prüft ein unabhängiger Agent auf dem Modell **Fable**. Er bekommt nur Konzept, Code und das laufende System, keine Begründungen der Erbauer. Er empfiehlt nur; die Freigabe erteilt ein Mensch.

## Alternativen

- **Laufende Arbeit stoppen und neu starten:** sauberer, verwirft aber die Phase-2-Arbeit.
- **Abonnement = Zelle beibehalten:** widerspricht Kapitel 10.4 des Begleitdokuments.

## Konsequenzen

- Vertrag und Code bekommen `/subscriptions/{id}/projects` und `/projects/{id}`. Services, Domains und Sicherungen hängen am Projekt (und an der Umgebung).
- Die Navigation bekommt den Bereich „Sicherheit“ (Sicherheitszentrale, Befunde, Sitzungen).
- Infrastruktur-Teile des Begleitdokuments (Image, dm-verity, nftables-Regeln am Host, sysext, TUF, bitgleicher Bau) gehören zu Stufe 0/1 auf echter Hardware. Die Software-Seite (nexusd-Operationen, Policies, Tests) wird jetzt vorbereitet.

Präzisierung und weitere Entscheidungen (Umgebung = Zelle, Store, Support-Zugriff): [ADR-0011](adr-0011-environments-security-contracts.md).
