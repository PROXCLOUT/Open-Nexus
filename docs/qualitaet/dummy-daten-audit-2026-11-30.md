# Audit: erfundene Daten im Produkt (2026-11-30)

Auftrag Betreiber: keine Dummy-Daten. Maßstab: **Das Produkt** (Panel gegen den echten nexusd, `NEXUS_REAL_NEXUSD=1`, und Produktion) zeigt nie erfundene Daten. Testdoppel in `tests/` und der Fake-nexusd (`make -C components/nexusd run-dev`, `scripts/dev.sh` ohne Real-Modus) bleiben als Testumgebung, sind im Real-Modus aber nicht erreichbar.

Real-Modus erkennt die Control Plane in `App\Support\FakeBackendGuard`: Umgebung `prod`, `NEXUS_REAL_NEXUSD=1` oder `NEXUSD_URL` ungleich dem Fake (`http://127.0.0.1:7701`). Demo-Daten sind nur erlaubt in `APP_ENV=test` und in `dev` auf dem Fake-nexusd. Die UI schaltet Demo über `VITE_NEXUS_DEMO=1` (setzt nur `scripts/dev.sh` ohne Real-Modus).

## Befunde

| # | Ort | Was der Nutzer sieht | Im Real-Modus erreichbar? | Maßnahme |
|---|---|---|---|---|
| 1 | `control-plane/src/Console/SeedCommand.php` (`nexus:dev:seed`) | Konten `admin/kunde/agentur/dev@example.test` mit Passwörtern `admin`, `kunde` …, Kunden „Bäckerei Müller“, „Agentur Nord“, Demo-Zellen, Demo-WAF-/IPS-Treffer. Sperre nur für `APP_ENV=prod` | **Ja** (Dev-Stack mit echtem nexusd = `APP_ENV=dev`) | behoben: verweigert, sobald ein echter nexusd konfiguriert ist (`FakeBackendGuard`); `dev.sh` ruft ihn im Real-Modus ohnehin nicht auf |
| 2 | `nexus:waf:simulate`, `nexus:ips:simulate` (`WafEventSimulator`, `IpsSimulator`) | erfundene WAF-Treffer und Sperren, Admin `admin@example.test` | **Ja** (Befehl von Hand) | behoben: verweigern im Real-Modus |
| 3 | `control-plane/src/Store/Store.php`: 4 Erweiterungen (Uptime Probe, „Slack Notify“ von „Acme GmbH“ als *verifiziert*, „Log Export“, System Agent) mit erfundenem Quell-Repo `example.org`, errechneten Digests | Store › Erweiterungen zeigt Einträge, die es nicht gibt und die installierbar wirken | **Ja** (Katalog für alle) | behoben: als `demo` markiert, im Real-Modus aus `StoreCatalog` ausgeblendet; ehrlicher Leerzustand „Noch keine Erweiterungen im Store“ (de/en/fr/es) |
| 4 | `components/ui` Weltansicht: `useWorld`, `views/world/demo.ts`, `components/world/data/demo.ts` (Zufallsgenerator `rng`, Demo-Topologie, Bedrohungskarte, Anomalien, Kapazität, KI-Antworten, Live-Feed, „Demo“-Banner) | erfundene Server, Angriffe, Länder, Metriken | **Ja, aber nur** mit Schalter `?demo=1` in `npm run dev` (der Dev-Stack auf dem Test-Host ist Vite-Dev); Produktionsbuild nie | behoben: zusätzlich nur mit `VITE_NEXUS_DEMO=1` (nur Fake-nexusd). Ohne Demo: „Daten folgen“ (501) bzw. Fehler mit Wiederholen |
| 5 | `control-plane/config/services.yaml` `when@test` (FakeAiRuntimeDriver, FakeAiHttp für Stripe/KI/Automationen/Integrationen, FakeFleet, FakeStreamRelay, FakeExportReader, FakeDnsResolver, FakeLookup in `services_test.yaml`) | – | **Nein**: nur in `APP_ENV=test` verdrahtet; Standard-Alias ist `NexusdAiRuntimeDriver`. Nicht konfigurierte Integrationen melden `*_not_configured` (409) | geprüft, keine Änderung. `FakeAiRuntimeDriver.php` liegt in `src/`, wird aber nur im Test-Container verwendet (Produktentscheidung offen: nach `tests/` verschieben) |
| 6 | `UI WafRuleEditor`/`wafUtils.ts` `DEFAULT_SAMPLES`, `RULE_TEMPLATE` | drei vorbelegte Probe-Anfragen („harmless“, „sqli“, „xss“) für den Regel-Probelauf | Ja | bleibt: Prüfeingaben des Probelaufs, im Editor als künstliche Beispielanfragen beschriftet, keine Daten |
| 7 | `Integration/Templates.php`, `Automation/Templates.php` (`plane.example.org`, `portal.example.org`, `https://example.com/hooks/PATH`) | Vorlagen füllen Formularfelder vor | Ja | bleibt: Vorlagen-Hinweise, die der Nutzer ersetzen muss (Formular-Beispiel, keine Daten) |
| 8 | UI Beispiele/Platzhalter (`customers.name_example` „Muster GmbH“, `apps.example.com` im Server-Domain-Assistenten als „Ergebnis-Beispiel“, `colorSample`) | Hinweistexte in Feldern | Ja | bleibt (Auftrag: Hinweise sind keine Daten) |
| 9 | `useApi.ts`/`LoadState.vue`/`DomainRenameDialog.vue`/`TerminalPanel.vue` „Bald verfügbar“ | ruhiger Zustand bei 501 (Funktion nicht gebaut) | Ja | bleibt: ehrlich, zeigt keine Daten |
| 10 | `Store.php` Vorlagen (WordPress, Nextcloud …) mit `PLACEHOLDER`-Compose (nur `image:`), `ui/utils/temporary.ts` `Math.random` | Vorlagen sind echte Images, aber ohne getestete Compose-Dateien; `Math.random` nur für Zufallsnamen temporärer Adressen und Fallback-IDs | Ja | **Produktentscheidung**: Vorlagen bleiben bis die geprüften Compose-Dateien (Store Stufe 4) da sind; Zufall ist echte Funktion |
| 11 | Metriken, Sparklines, Alarme, Kapazität, Monitoring | echte Werte aus nexusd (`metrics.sample`), Leerzustände bei fehlenden Daten | – | geprüft: kein Zufall, keine Konstanten (`Math.random` nur Obiges) |
| 12 | Migrationen | keine `INSERT`-Seeds | – | geprüft |

## Hinweise für den Betreiber

- Der Dev-Stack auf der Test-VM läuft mit echtem nexusd; falls dort früher `nexus:dev:seed` gelaufen ist, liegen Demo-Konten (`*@example.test`) und Demo-WAF-/IPS-Zeilen in `var/data.db`. Sie bleiben (wir löschen keine Daten), sollten aber vor echten Kundendaten entfernt oder die Datenbank neu angelegt werden.
- Die Fake-Treiber bleiben ausdrücklich Test-Harness. Neue Fakes dürfen nur in `when@test` verdrahtet werden.
