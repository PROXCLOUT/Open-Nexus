# Dokumentation aufgeräumt (2026-12-02)

Prüfung der Dokumentation gegen Vertrag, Code, Makefile, Skripte und UI-Texte (Stand `main` ab 825d7e8, Changelog bis 2026-11-30). Nur Dokumentation und das Skript `scripts/feature-status.mjs` (Testlauf-Zeilen) geändert. Nicht angefasst: CHANGELOG.md, Code, `docs/handbuch/admin/team*.md`, `docs/handbuch/kunden/team-einladen.md`.

## Behobene Fehler

- **Zahlen:** Operationen 705 (Vertrag, `ContractTest`), 701 umgesetzt, 692 getestet, 4 offen (Selbstregistrierung); UI-Routen 47 / 41 mit echten Daten; nexusd 146 / 143. Veraltete Werte (682, 698, 688, 45, 46, 582, 699 usw.) in `status.md`, `github-bericht.md`, `feature-status.md`, `versions/1.2.md` ersetzt.
- **Testläufe:** letzte dokumentierte Läufe (PHPUnit 1069, Vitest 655, 2026-11-29) statt 699/402 (2026-11-25). Widerspruch zwischen Status- und Feature-Status-Seite beseitigt.
- **Befehle:** `make test` im Wurzelverzeichnis gibt es nicht. Korrekt ist `make -C components/nexusd test` bzw. `make test-go`; die CLI-Zeile im Feature-Status nennt jetzt `make -C components/cli test`.
- **Links:** In `github-bericht.md` führten 11 relative Links ins Leere (Pfade ohne `../`). Alle 173 Markdown-Dateien unter `docs/` werden auf Dateilinks und Anker geprüft; jetzt 0 defekte Links.
- **Veraltete Aussagen:** Incus-Zellen und Caddy-Edge als „geplant“ beschrieben, obwohl sie auf der Test-VM laufen (Architektur, Multi-Server, Server verbinden, Glossar, FAQ). Sicherungs-Zeitplan als „noch nicht aktiv“ beschrieben (Richtlinien mit Zeitplan sind umgesetzt). Das KI-Gateway als „Platzhalter, 501“ beschrieben, obwohl `/ai/v1/models` und `/ai/v1/chat/completions` umgesetzt sind.
- **MCP:** `api/README.md` nannte den MCP-Server „eingebaut“; er ist für Stufe 4 vorgesehen und nicht im Code.
- **Komponenten:** Root-README und `docs/README.md` ergänzt um `edge-caddy` und `default-pages` (ohne eigenes README), CLI in der Liste der READMEs.
- **ADR-Index:** Reihenfolge korrigiert (ADR-0009 stand am Ende).
- **Entwicklung:** SQLite-Pragmas (`busy_timeout` 15 s, WAL) in `development.md` dokumentiert.
- **Startseite Handbuch:** Stand-Tabelle „Was heute tatsächlich läuft“ nachgezogen (Passwort-Links, KI-Assistent, Mail/DNS, Abrechnung).

## Neu

- `docs/handbuch/kunden/passwort-zuruecksetzen.md`: „Passwort vergessen“ und Passwort-Links für Kunden (Ablauf, Gültigkeit, Fehlermeldungen). Die Seite „Erste Schritte“ verweist darauf statt „Details folgen“.

## Bereits vorhanden (geprüft, nicht geändert)

- KI-Assistent mit Reitern, @-Erwähnungen, Handbuch-Quellen und Rechte-Matrix: `kunden/ki-nutzen.md`, `admin/ki-verwalten.md`, ADR-0009 (Nachtrag 2026-11-30).
- Personen und Passwort-Link im Betreiber-Teil: `admin/kunden-und-abonnements.md`.
- Freigabeseite, Einzelbetrieb, System-Terminal, Löschrichtlinie, Store-Updates, KIWI-Stack, Cloudflare-DNS, Monitoring, Sammelaktionen: je eine Handbuchseite.

## Offen / bewusst nicht geändert

- `docs/handbuch/kunden/team-einladen.md` und `docs/handbuch/admin/team*.md`: gehören zur parallelen UI-Arbeit. Dort wird die Passwort-Link-Beschreibung ggf. gegengeprüft.
- `docs/store/kiwi-entwickler-anleitung.md`: Stand 2026-11-25; der Testlauf bis `core:install` ist in `status.md` dokumentiert, die Anleitung selbst nicht neu geprüft.
- `docs/qualitaet/*`, `docs/superpowers/*`, `docs/security/reviews/*`: historische Protokolle, bewusst unverändert (ihre Zahlen gelten für ihren Tag).
- `docs/handbuch/betrieb/entwicklungsumgebung.md` und `docs/development.md` überschneiden sich. Beide sind konsistent geprüft; eine Zusammenführung war nicht nötig.
- Zahlen zu Testanzahlen sind aus den letzten dokumentierten Läufen übernommen, nicht neu gemessen (keine Vollläufe in dieser Sitzung).
- Die Hardware-Angaben der Test-VM (10,6 GB RAM, 4 GB Swap) in `status.md` und `development.md` sind nicht verifiziert.

## Prüfungen

- Link- und Ankerprüfung über `docs/` (0 defekte Links).
- `node scripts/build-docs.mjs --repo`: 120 Handbuchseiten, 705 Operationen, `llms.txt` und `llms-full.txt` neu erzeugt.
- `cd components/ui && npx vitest run src/tests/docs.test.ts`: 19 Tests grün.
- `node scripts/feature-status.mjs` neu erzeugt.
