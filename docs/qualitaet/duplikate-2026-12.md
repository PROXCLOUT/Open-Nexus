# Duplikate und toter Code, Dezember 2026

Messung mit einem strukturellen Fensterabgleich (normalisierte Zeilen, Fenster 6 bis 12 Zeilen, ohne Tests, Vendor und generierte Dateien) sowie `go vet` und `staticcheck`. `dupl`, `phpcpd` und `jscpd` sind lokal nicht installiert und wurden nicht nachinstalliert.

## Umfang

| Komponente | Zeilen (ca.) | Duplikat-Treffer |
| --- | --- | --- |
| nexusd (Go) | 78 000 inkl. Tests | 6 Cluster ab 10 Zeilen, alle 10 bis 22 Zeilen |
| Control Plane (PHP) | 94 500 | keiner ab 8 Zeilen ausserhalb von Entity; Entity-Getter/Setter-Boilerplate (je Entity 4 bis 16 Fenster à 6 Zeilen) |
| UI (Vue/TS) | 105 500 | `useBulk.ts` / `useBulkDelete.ts` (ca. 20 Zeilen), `OperatorDrawer.vue` / `PersonDrawer.vue` (ca. 14), `TerminalPanel.vue` / `SystemShellPanel.vue` (ca. 12), `NodeCapacityBars.vue` / `KapazitaetView.vue` (ca. 12) |

## Go: Cluster und Entscheidung

| Cluster | Zeilen | Entscheidung |
| --- | --- | --- |
| `caddy.SetSession` / `SetPrefixSession` (Kind-Allowlist, Route, PATCH dann PUT) | 2 x 25 | konsolidiert in `putSessionRoute`, netto -25 Zeilen, Verhalten identisch |
| `ops.dnsLabel` / `ops.zoneLabel` (identische Regex) | 2 | zusammengelegt |
| `ops.sshSlugRe` (ungenutzt) | 1 | entfernt |
| `incus/ai.go` Schleife durch `append(...)` ersetzt (staticcheck S1011) | 3 | erledigt |
| `fake` und `incus` `EdgePagesSet`, `MalwareScanReport`, Canary-Deploy in `binary.go` / `workload.go` | je 10 bis 25 | bewusst belassen: Fake spiegelt das echte Backend absichtlich, Deploy-Pfade haben unterschiedliche Rollback-Schritte (Sicherheitsrelevanz, Drift-Risiko bei Zusammenlegung) |
| `fake/files.go` (2 interne Kopien, 22 Zeilen) | 22 | belassen, reiner Testdouble-Code |

Weitere staticcheck-Funde liegen nur in `_test.go` (ungenutzte Felder, `SA4006`) und wurden nicht angefasst.

## Moegliche Abweichungen (Drift) in sicherheitsrelevantem Code

Keine Verhaltensaenderung vorgenommen, nur zur Pruefung gemeldet:

1. Ed25519-Public-Key-Parser existieren in vier Varianten mit unterschiedlicher Strenge: `api/keys.go` (`ParseKeys`: prueft Blocktyp `PUBLIC KEY`, mehrere Bloecke erlaubt), `node/join.go` (`publicKeyPEM`: Blocktyp und kein Rest), `approval/approval.go` (`ParsePublicKey`: zusaetzlich ECDSA P-256), `edgebuild/edgebuild.go` (`verify`: prueft weder Blocktyp noch Resttext). Die Abweichung in `edgebuild` ist wahrscheinlich unkritisch (Schluessel kommt aus vertrauter Konfiguration), sollte aber vom Sicherheits-Review bewertet werden; eine Vereinheitlichung wuerde die Strenge aendern und ist deshalb nicht erfolgt.
2. Viele feldspezifische Namens-Regexe (`ops/*.go`) sind bewusst verschieden und wurden nicht zusammengefuehrt (`portName`/`volumeName` sind identisch, haben aber verschiedene Semantik).

## Toter Code

- Go: `sshSlugRe` (entfernt). Rest nur in Tests.
- UI: keine ungenutzte `.vue`-Komponente gefunden. `scripts/i18n-unused.mjs` meldet 1336 moegliche ungenutzte Schluessel, vorwiegend Fehlalarme (serverseitige und berechnete Familien); i18n-Schluessel wurden auftragsgemaess nicht angefasst.
- PHP: keine Klasse ohne Referenz in `src`, `config` oder `tests`.

## Bewusst nicht angefasst

- `useBulk` / `useBulkDelete`: genehmigungspflichtiger Ablauf, gemeinsamer Anteil klein, Risiko groesser als Nutzen.
- Entity-Boilerplate: Doctrine-Mapping, Auslagerung in Traits wuerde Mapping und Migrationen beruehren.
- Performance: Regex-Kompilierung pro Aufruf in `ops/ssh.go` und `ops/restic.go` auf Paketebene gehoben (5 Muster, Verhalten identisch). Weitere Treffer nur in `fake/waf.go` (Testdouble) und `hostexec` (einmalige Tabelle).
