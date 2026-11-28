# Vertrag: Metriken (Verlaufsdiagramme)

Schemas und Operationen: [openapi.yaml](openapi.yaml), Tag `Metrics` (`GET /metrics/series`, `GET /metrics/summary`). Die Oberfläche zeichnet daraus Diagramme (uPlot): CPU, Speicher, Platte, Netzwerk, Anfragen, Antwortzeit, Fehler über die Zeit.

## Metriken

| Name | Einheit (`unit`) | Bedeutung | Bereiche (`scope`) |
|---|---|---|---|
| `cpu` | `percent` | CPU-Nutzung; 100 = eine volle CPU-Zeit je zugeteiltem Kern (Obergrenze = Kernzahl × 100 bzw. Limit) | node, subscription, project, environment, service |
| `memory` | `bytes` | belegter Arbeitsspeicher (ohne Dateicache) | alle |
| `disk` | `bytes` | belegter Speicherplatz | alle |
| `net_in`, `net_out` | `bytes_per_second` | Netzwerkdurchsatz | alle |
| `load` | `load` | Lastmittel des Hosts (1 Minute, aus `/proc/loadavg`) | node |
| `requests` | `per_second` | HTTP-Anfragen (vom Edge gezählt) | environment, service (Domains eines Services) |
| `latency_p95` | `milliseconds` | 95. Perzentil der Antwortzeit am Edge | environment, service |
| `errors` | `per_second` | Antworten mit 5xx am Edge | environment, service |
| `ai_tokens` | `count` | verbrauchte KI-Tokens je Intervall (nur Zahlen, nie Inhalte) | subscription, project |

Nicht jede Metrik gilt für jeden Bereich; sonst `422 metrics.metric_unsupported`. Aggregation nach oben (Abonnement, Projekt, Umgebung) ist die Summe der enthaltenen Services/Zellen (bei `latency_p95`: Maximum der Teile, nicht der Durchschnitt). `limit` an einer Reihe ist die wirksame Obergrenze in derselben Einheit (Decke aus Server, Abonnement, Projekt; bei Node die Gesamtkapazität), sonst weggelassen.

## Antwort

`GET /metrics/series`: Zeitraum `from`+`to` (RFC 3339) oder `range` (`1h`, `24h`, `7d`, `30d`; Standard `24h`). Punkte `[unixSeconds, wert|null]`, aufsteigend; `null` = keine Messung (Lücke, nie 0 erfinden). **Serverseitig verkleinert (LTTB, Largest-Triangle-Three-Buckets)**, sodass keine Reihe `maxPoints` überschreitet (Standard 500, höchstens 2000); `stepSeconds` ist der mittlere Abstand der gelieferten Punkte, mindestens die Auflösung der genutzten Aufbewahrungsstufe. `summary` (`current`, `min`, `max`, `avg`) wird aus den **ungekürzten** Daten des Zeitraums berechnet, damit Spitzen nicht verschwinden. Reihen mit gleichen Zeiten teilen die x-Werte nicht zwingend. `truncated: true`, wenn der Zeitraum länger als die Aufbewahrung ist.

`GET /metrics/summary`: je Metrik `current`, `previous` (gleich langer Zeitraum davor), `changePct` (null bei fehlendem oder 0-Vorwert), `sparkline` (höchstens 30 Werte).

## Berechtigung

| `scope` | Fähigkeit |
|---|---|
| `node` | `system.read` (nur Betreiber) |
| `subscription` | `subscription.read` |
| `project`, `environment` | `project.read` |
| `service` | `service.read` |

Kunden sehen nur eigene Bereiche (sonst `404`); Betreiber sehen alle. Metriken sind **Betriebsdaten**, keine Kundeninhalte; deshalb keine Support-Freigabe nötig (`x-content` nicht gesetzt).

## Aufbewahrung (Stufen)

| Stufe | Auflösung | Aufbewahrung |
|---|---|---|
| roh | 15 s (je Quelle) | 2 Tage |
| 5 Minuten | Mittel/Max | 30 Tage |
| 1 Stunde | Mittel/Max | 13 Monate |

Die Control Plane wählt die gröbste Stufe, die den Zeitraum mit `maxPoints` abbildet. In der Entwicklung darf weniger aufbewahrt werden (Abweichung nur nach unten); die Antwort bleibt gleich (`truncated`).

## Quellen

- **Produktion:** VictoriaMetrics in der Metrik-Plattformzelle (eigene Zelle des Betreibers, nicht in Kundenzellen), gespeist von Exportern von nexusd und den Zellen (Node-Zähler, je Zelle und Service CPU/Speicher/Platte/Netz) sowie vom Edge (Anfragen, Antwortzeit, Fehler). Zugriff der Control Plane nur lesend über eine feste Abfrageschicht mit vorbereiteten Abfragen je Metrik (keine frei weitergegebenen Abfragen des Benutzers, keine PromQL im API).
- **Entwicklung:** Die Control Plane fragt periodisch (Standard 15 s) nexusd `metrics.sample` (siehe [nexusd-ops.md](nexusd-ops.md)) und `node.info`/`workload.status` ab, bildet aus den kumulativen Zählern Raten und legt sie in einem kleinen lokalen Speicher ab (Zeitreihentabelle, Aufbewahrung wie oben oder kürzer). Anfragen, Antwortzeit und Fehler fehlen dort, wenn kein Edge-Zähler vorhanden ist (Reihen leer, nicht erfunden).
- Fällt die Quelle aus: `503 metrics.unavailable` bzw. Reihen mit `null`-Lücken; Seiten laden weiter (Fehlerzustand `metrics.unavailable`, [error-states.md](error-states.md)).

## nexusd: `metrics.sample`

Nur lesend, `{cells?: [name]}`. Liefert Node-Werte und je Zelle und Service **kumulative Zähler** (CPU-Sekunden, Netzbytes) und Momentwerte (Speicher, Platte); die Control Plane bildet Raten und erkennt Zählerrücksetzer. Siehe die Zeile in [nexusd-ops.md](nexusd-ops.md).

## Regel: keine Kundeninhalte in Metriken

Metriken bestehen nur aus Zahlen, Zeitstempeln und festen Bezeichnern (`c-<ulid>`, `s-<ulid>`, Node-ID). **Nie** als Bezeichner, Label oder Wert: Pfade, URLs, Hostnamen von Kunden-Domains, Query-Strings, Benutzer-IDs oder -Namen, IP-Adressen von Besuchern, Header, Logzeilen, Fehlertexte, KI-Fragen und -Antworten (bei KI nur Token-Zahlen). Kardinalität ist begrenzt (keine Labels aus Eingaben). Ein Test im Build prüft, dass die Metrikschema-Labels aus einer festen Liste stammen.

## Schwellwert-Ereignis

`metrics.threshold_exceeded` ([events.md](events.md)) ist optional und je Bereich abschaltbar: Parameter `scope`, `metric`, `value`, `threshold`, `name`, `duration`; höchstens einmal je Bereich und Metrik pro Stunde. Nur Ereignis für Automatisierungen und Webhooks (Zielgruppe `–`).

## i18n

`metrics.metric.<name>` (je `.simple`), `metrics.unit.<einheit>`, `metrics.range.<…>`, `metrics.scope.<bereich>`, `metrics.limit_line` ([i18n.md](i18n.md)).

## Live-Auslastung (`GET /metrics/live`)

Server-Sent Events für Übersichten: alle `intervalSeconds` (Standard 5) ein `sample` je Bereich mit aktuellem Wert, Grenze, Prozent und Status (`ok` · `warning` ab `warnAtPct` aus den Kapazitätseinstellungen · `critical` ab 95 %). Ohne `ids` bekommen Betreiber alle Nodes. Höchstens 3 Verbindungen je Benutzer (Fehler `metrics.live_limit`, 429). Fallback ohne SSE: `GET /metrics/summary` im gleichen Takt.

## Betreiber-Monitoring (`GET /metrics/monitoring`)

Fähigkeit `metrics.system.read` (nur Betreiber; Kunden `403`, Betreiberrollen ohne die Fähigkeit `403`). Eine Ebene der Hierarchie **Kunde → Abonnement → Projekt → Umgebung → Service** (`level`, `parentId` für das Eingrenzen auf ein Element der Ebene darüber): je Zeile CPU, Arbeitsspeicher, Platte, Netzwerk ein/aus und Requests (nur mit Edge-Messung, sonst `null`) mit aktuellem Wert, Durchschnitt, Spitze, Grenze, `pct` (an der Grenze der Zeile), **`pctOfServer`** (an der Kapazität aller Nodes) und LTTB-Mini-Verlauf. Summen bilden die Control Plane aus den Messwerten je Zelle (Umgebung); Services zählen aus den systemd-Einheiten der Zelle. `sort` + `top` liefern „Top n“. **Objekte in Löschung** (Zeile oder ein Elternelement `pending_deletion`/`deleting`) stehen getrennt in `pendingItems`, fehlen in den Summen ihrer Elternzeilen (`pendingEnvironments`) und in `totals`. Platte je Umgebung ist seit dem Nachtrag zu `metrics.sample` (nexusd-ops.md) die belegte Größe der Dateien (`du`), nicht mehr nur der exklusive btrfs-Anteil.
