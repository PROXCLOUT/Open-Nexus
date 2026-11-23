# Vertrag: Kapazitätszuteilung

Schemas: [openapi.yaml](openapi.yaml) (`GET /system/nodes/{nodeId}/capacity`, `POST /capacity/preview`, Einstellungsabschnitt `capacity`). Zweck: Überall, wo Limits gesetzt werden (Abonnement oder Projekt anlegen, Plan wechseln, Limit-Überschreibungen, Projekt auf anderen Node verschieben), zeigt die Oberfläche je Ressource einen gestapelten Balken: **Systemreserve | andere Abonnements/Projekte | diese Auswahl | frei**, dazu eine Marke der tatsächlichen Nutzung und Warnungen.

## Rechnung (je Node und Ressource)

Ressourcen: `cpu` (Kerne), `memory` (MB), `disk` (GB), `build_cpu` (Kerne), `build_memory` (MB). Build-Ressourcen sind ein eigener Pool derselben Hardware (Build-Zellen, niedrige Priorität).

```text
allocatable = total × overcommitRatio − systemReserved
allocated   = Summe der wirksamen Limits aller Projekte auf dem Node (Minimum aus Server, Abonnement, Projekt)
free        = allocatable − allocated            (kann negativ sein)
pctAfter    = allocatedAfter / allocatable × 100
status      = ok (< warnAtPct) · warning (≥ warnAtPct) · critical (≥ 100)
```

- `overcommitRatio` und `warnAtPct` kommen aus den Einstellungen (Abschnitt `capacity`): Standard `cpu: 4`, `memory: 1`, `disk: 1`, `warnAtPct: 80`. Arbeitsspeicher und Platte werden nicht überbucht (Faktor 1), CPU vierfach.
- `systemReserved`: berechneter Standard (Betriebssystem, nexusd, Control Plane, Metrik- und Proxy-Zellen) oder Überschreibung `capacity.systemReserved.<ressource>`.
- `used` ist die tatsächliche Nutzung aus den Metriken ([metrics.md](metrics.md)); fehlen Messwerte, ist `used: null` und die Vorschau trägt die Warnung `capacity.no_measurements`. Die Zuteilung (`allocated`) entscheidet über Warnung und Sperre, **nie** `used`.
- Zuteilung beim Verschieben: Projekt zählt auf dem Zielnode nach dem Umzug und auf dem Quellnode nicht mehr.

## Vorschau (`POST /capacity/preview`)

Rechnet eine Änderung, ohne etwas zu ändern: `{nodeId?, subscriptionId?, projectId?, change: {limits | planId | targetNodeId}}`. Je Ressource: `allocatedBefore`, `allocatedAfter`, `selection` (Zuteilung des Elements nach der Änderung), `others`, `systemReserved`, `free`, `used`, `pctAfter`, `status`, `warnings[{code, params}]`. Die UI ruft sie beim Bearbeiten der Limits (entprellt) und im Bestätigungsdialog auf; `plan.capacity_warning` erscheint dort als Planschritt, wenn eine Ressource `warning` oder `critical` wird.

- **Berechtigung:** die der zugrunde liegenden Änderung (`subscription.limits`, `project.manage`, `project.move`, `subscription.create`, `project.create`).
- **Kunden:** nur aggregierte, anonymisierte Zahlen („Server-Auslastung“): `anonymized: true`, `nodeId: null`, Werte als Prozent der zuteilbaren Kapazität (`unit: percent`), nie Namen, Einzelwerte oder Kundenzahlen anderer. Ein Kunde mit Selbstbedienung (Planwahl) sieht damit nur „genug frei“ oder „knapp“.
- **Betreiber:** `?breakdown=true` liefert je Ressource `breakdown`: die zehn größten anderen Zuteilungen und „Rest“ (`rest: true`).
- **Warnungen** (`warnings[].code`, Text `capacity.warning.<code>` und `.simple`): `capacity.near_limit` (`pct`), `capacity.exceeded` (`over` in der Einheit), `capacity.no_measurements`, `capacity.build_pool_tight`.

## Überschreiten (> 100 %)

Eine Zuteilung, die `allocatable` überschreitet, wird mit `422 capacity.exceeded` abgelehnt (`params.nodeId` nur für Betreiber, `params.resource`, `params.over`; für Kunden ohne Node-Angabe) — **es sei denn**, eine **befristete Ausnahme** besteht (`/system/policy-exceptions`, `ruleId: capacity.allocatable`, Bereich `node`, `subscription` oder `project`, höchstens 90 Tage, wie alle Ausnahmen). Der Plan zeigt dann `plan.capacity_warning` und verweist auf die Ausnahme. Ereignisse `capacity.warning` und `capacity.critical` ([events.md](events.md)) benachrichtigen den Betreiber beim Überschreiten von `warnAtPct` bzw. 100 %.

Der Fehlerzustand `capacity.exceeded` ([error-states.md](error-states.md)) zeigt Ursache, Beleg (Zahlen) und nächsten Schritt: Limit senken, anderen Node wählen (`previewCapacity` mit `targetNodeId`), Ausnahme beantragen bzw. Kapazität erweitern.

## Einstellungen

Abschnitt `capacity` (`settings.read|manage`, Erneute Bestätigung bei Änderung von `overcommit`): `overcommit {cpu, memory, disk}`, `warnAtPct`, `systemReserved {cpu, memory, disk}`. Gilt sofort für Vorschau und Prüfung neuer Zuteilungen; bestehende Zuteilungen werden nicht verändert, lösen aber bei Überschreitung `capacity.warning|critical` aus.

## i18n

`capacity.resource.<ressource>` (je `.simple`: „Rechenleistung“, „Arbeitsspeicher“, „Speicherplatz“, „Build-Leistung“, „Build-Speicher“), `capacity.segment.<system_reserved|others|selection|free|used>` (je `.simple`: „Reserviert für das System“, „Andere Projekte“, „Diese Auswahl“, „Frei“, „Aktuell genutzt“), `capacity.status.<ok|warning|critical>`, `capacity.warning.<code>` (je `.simple`), `capacity.unit.<cores|MB|GB|percent>`, `plan.capacity_warning` (`resource`, `pctAfter`, `status`), Einstellungsfelder `settings.capacity.<feldpfad>.label|hint|help|example`.
