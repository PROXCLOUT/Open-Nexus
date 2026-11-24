# ADR-0018: Bearbeitbarer Store mit Installationsskripten

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-24 |
| Konfidenz | `[Wahrscheinlich]` (Incus-Umsetzung nur gegen den Mock getestet) |
| Ergänzt | [ADR-0015](adr-0015-extension-library.md) (Erweiterungsbibliothek), [ADR-0017](adr-0017-pruefpunkt-1-entscheidungen.md) Nr. 2 (geschützte Schnappschüsse), [Begleitdokument 1](../vision/festung-build-store.md) Kap. 5 (Manifest, Vertrauensstufen) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml) (`/system/store/items`, Tag `StoreAdmin`), [nexusd-ops.md](../../contracts/nexusd-ops.md) (`store.script.run`) |

## Kontext

Der Store-Katalog war bisher Teil des Images. Betreiber wollen eigene Einträge anlegen, ändern, deaktivieren und löschen und dazu **Installationsskripte** hinterlegen (zum Beispiel „Paket X aus dem eigenen Repository holen, konfigurieren, Dienst anlegen“). Skripte sind ausführbarer Betreibercode: Sie dürfen weder den Host noch fremde Zellen erreichen, und ihre Wirkung muss nachvollziehbar und umkehrbar bleiben.

## Entscheidung

1. **Eigene Einträge des Betreibers** haben Vertrauensstufe `local` (neu in `TrustLevel`, nur für Betreiber-Einträge). Sie erscheinen im Kunden-Store (`GET /store`) nur, wenn sie `published` sind und die Sichtbarkeit (`all` | `plans` | `operators`) den Kunden einschließt. Katalogeinträge des Images (`official`, `verified`, `community`) sind unveränderlich und im Editor nur lesbar.
2. **Versionen.** Jede Änderung an codewirksamen Feldern (`source`, `scripts`, `permissions`, `egress`, `resources`, `inputs`) erzeugt eine neue, **unveränderliche Version** (Versionsnummer `x.y.z`: der Betreiber nennt sie im `PATCH`, sonst zählt der Server die Patch-Stelle der letzten Version hoch, erste Version `1.0.0`; eine Nummer wird nie wiederverwendet, `409 storeitem.version_immutable`). Reine Textänderungen (Name, Beschreibung, Symbol, Kategorie, Sichtbarkeit) ändern keine Version. Jede Version trägt eine Prüfsumme (`digest` = SHA-256 über die kanonische Form). Installationen bleiben auf ihrer Version **gepinnt**, bis jemand bewusst aktualisiert; der Plan zeigt den Unterschied einschließlich Rechten und Netzzielen. Wachsen Rechte oder Netzziele, ist das Update nie automatisch und verlangt `acceptPermissions`/`acceptEgress` (wie bei Erweiterungen, N1).
3. **Lebenszyklus:** `draft` → `published` → `disabled` (nicht installierbar, bestehende Installationen laufen weiter, Wiederaktivierung per `enable`) → gelöscht. **Löschen** nur ohne Installationen (`409 storeitem.in_use`, `params.installations`); Löschen und Deaktivieren laufen über Plan, dann bestätigen. Veröffentlichen verlangt eine gültige Version (Skriptprüfung ohne Fehler, mindestens ein Testlauf wird empfohlen, nicht erzwungen).
4. **Skripte** je Version: `install`, `update`, `uninstall`, optional `healthcheck`. POSIX-`sh`, höchstens 64 KiB je Skript, UTF-8. Umgebungsvariablen stammen aus den **Eingaben** des Eintrags (Typ `password` = Geheimnis: nur über die Umgebung, nie im Log, im Job-Ergebnis oder im Audit; im Ausgabetext durch `***` ersetzt). Sie deklarieren ihre Netzziele (`egress`, `host:port`); Obergrenze und Regeln (Port 25 nie, keine privaten Adressen) gelten wie überall. `timeoutSeconds` höchstens 1800, `runAs` nur `project`.
5. **Ausführung nur in der Zielzelle**, nie auf dem Host, nie in einer anderen Zelle. Neue nexusd-Operation `store.script.run {cell, service|null, itemId, version, phase, script, scriptSha256, env, secretKeys, timeoutSeconds}`: Die Control Plane schickt den **Skriptinhalt** im signierten Body (nexusd holt nichts nach), nexusd prüft `sha256(script) == scriptSha256` und `phase ∈ {install, update, uninstall, healthcheck}`, legt das Skript unter `/opt/opennexus/store/<item>/<version>/<phase>.sh` an (Eigentümer root, Modus 0755: der Projektbenutzer kann es lesen und ausführen, nicht ändern) und startet per Incus-Exec den **festen Argumentvektor** `["/usr/bin/timeout","-k","10","<sekunden>","/bin/sh","-eu","<pfad>"]` als **unprivilegierten Projektbenutzer** mit der Umgebung des Eintrags. Ausgabe (stdout, stderr) ist auf je 64 KiB gekürzt, um bekannte Geheimniswerte geschwärzt und kommt als Ergebnis zurück; die Control Plane hängt sie ans Job-Protokoll. Vor `uninstall` legt nexusd selbst einen **geschützten Schnappschuss** an (ADR-0017 Nr. 2).
6. **Zweite geprüfte Ausnahme** zu „nexusd startet keine Shell“, neben dem Terminal (Begründung wie dort: die Zelle ist die eigene, isolierte Umgebung des Kunden, Ausgangssperre, kein Zugriff auf Host, Verwaltungsverbindung und Nachbarzellen). Der Aufrufer bestimmt weder Argumentvektor noch Benutzer noch Pfad: nur Skriptinhalt (per Prüfsumme gebunden), Umgebungswerte und Sekunden. Der Quelltext-Test von nexusd bleibt scharf; die einzige Datei mit dem Interpreter-Namen ist `internal/backend/incus/storescript.go`, ihr Aufbau ist per Test festgenagelt.
7. **Prüfung vor dem Veröffentlichen:** Größen- und Formregeln hart; `shellcheck` falls auf der Control-Plane-Maschine vorhanden (optional, nie erzwungen); Warnungen (nicht blockierend) für offensichtlich riskante Muster (`curl|sh`, `wget|sh` von nicht deklarierten Hosts, `rm -rf /`, Zugriff auf `/proc/1/…`). Ein **Testlauf** („Dry Run“) führt das Skript in einer **Wegwerf-Kopie (Staging-Klon) einer gewählten Umgebung** aus und zeigt die Ausgabe; die Kopie wird danach gelöscht.
8. **Audit und Ereignisse:** `store.item.created|updated|published|disabled|deleted`, `store.script.run_failed`. Audit trägt nur Metadaten (Eintrag, Version, Phase, Zelle, Prüfsumme, Exit-Code), nie Skriptinhalt-Ausgabe mit Geheimnissen.
9. **Rechte:** Fähigkeit `store.manage` (Betreiber), Lesen `store.read` (Betreiber). Kunden bleiben bei `GET /store` und `extension.manage` am Projekt.

## Alternativen

- **Skripte auf dem Host:** bricht ADR-0001 und die Isolation. Nein.
- **Skriptinhalt aus dem Katalog durch nexusd nachladen:** zweite Vertrauensquelle, Ausfallpfad, Versionsabweichung. Nein: Inhalt im signierten Body, durch Prüfsumme gebunden.
- **Mutable Einträge ohne Versionen:** Installationen würden unbemerkt ihr Verhalten ändern. Nein.
- **Beliebige Befehle statt Skripte:** das wäre ein Terminal ohne Sitzung und Audit. Nein.

## Konsequenzen

- Vertrag: Tag `StoreAdmin`, Pfade `/system/store/items…`, Schemas `StoreItemAdmin*`, `StoreScripts`, `StoreScriptRun`; `TrustLevel` erhält `local`; `StoreItem.source` darf zusätzlich `{type: script}` tragen (Quelle ist dann das Installationsskript, die Pakete holt es selbst).
- Fehler: `storeitem.in_use` (409), `storeitem.not_editable` (409, Katalogeintrag des Images), `storeitem.invalid_state` (409), `storeitem.script_invalid` (422, `params.phase`, `params.reason`), `storeitem.version_immutable` (409), `storeitem.id_exists` (409), `store.script_failed` (409, Job), nexusd `store.script_hash_mismatch` (400).
- Ereignisse: siehe Abschnitt 8.
- Tests: Versionspinning, Rechtezuwachs braucht Zustimmung, Löschen bei Nutzung gesperrt, Skript geht nie an eine fremde Zelle, Geheimnisse nie im Log, Hash-Abweichung abgelehnt.
- Offen: Schlüsselbasiertes Signieren der Skripte durch einen zweiten Betreiber (Vier-Augen) für Einträge mit Sichtbarkeit `all`; Vorlagen (`kind: template`) als Betreiber-Einträge (heute nur `kind: extension`); `shellcheck`-Bündelung im Image.
