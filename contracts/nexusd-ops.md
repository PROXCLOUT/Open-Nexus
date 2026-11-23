# Vertrag: nexusd-Operationen

`nexusd` nimmt ausschließlich **signierte, typisierte** Operationen an. Kein Shell-Durchreichen, keine Geschäftslogik.

## Transport

- `POST /v1/ops` — HTTP/1.1, JSON. Produktion: Unix-Socket `/run/nexusd/nexusd.sock`; Entwicklung: `127.0.0.1:7701`.
- `GET /v1/health` — unsigniert, liefert `{"ok":true}` (nur Lebenszeichen, keine Daten).

### Anfrage

```json
{ "requestId": "01J…", "op": "cell.create", "args": { … }, "approval": null }
```

`approval` ist ab dem ersten Format vorgesehen (N5, siehe „Zweite Signatur“) und darf `null` sein oder fehlen, außer bei Operationen mit Vermerk „zweite Signatur“.

Header:

| Header | Inhalt |
|---|---|
| `X-Nexus-Timestamp` | Unix-Sekunden |
| `X-Nexus-Actor` | Wer handelt: `<typ>:<id>[;obo=<id>]`, `typ` aus `user`, `automation`, `agent`, `extension`, `support`, `system` (z. B. `user:01J…`, `support:01J…;obo=01J…`, `system:reconciler`); höchstens 128 ASCII-Zeichen. Pflicht bei jeder Operation (`401 actor.invalid` sonst). |
| `X-Nexus-Signature` | Base64(Ed25519-Signatur über `timestamp + "\n" + actor + "\n" + rohBody`) |

Der Akteur ist **Teil der Signatur**: nexusd kann ihn nicht vom Aufrufer unterschieben lassen und schreibt ihn in jedes Ereignis. Bei `GET`-Aufrufen (`/v1/events`) steht statt `rohBody` die rohe Anfrage-URI (Pfad plus Query).

Prüfung in nexusd:

1. Signatur gegen konfigurierte öffentliche Schlüssel (`trusted_keys`, PEM/SPKI).
2. Zeitstempel max. ±60 s Abweichung.
3. `requestId` (max. 64 Zeichen) wird 10 min gemerkt, gebunden an den SHA-256 des rohen Bodys: gleiche `requestId` + gleicher Body → gespeicherte Antwort erneut (Idempotenz, Replay-Schutz); gleiche `requestId` + anderer Body → `request.conflict` (409). Antworten mit Status 5xx (z. B. `backend.error`) werden nicht gemerkt, der Retry wird erneut ausgeführt.
4. Unbekannte `op`, unbekannte Felder oder Daten nach dem JSON-Objekt (Envelope und `args`) → Fehler `op.invalid`. Jedes Argument wird gegen ein festes Muster geprüft (N4): Kennungen, Pfade, Hostnamen, Zahlenbereiche; es gibt keinen freien Text, der an eine Shell gelangen könnte.
5. Bei Operationen mit zweiter Signatur: `approval` prüfen (nächster Abschnitt).
6. Bei zerstörenden Operationen: Ratenbegrenzung (nächster Abschnitt).

Aufrufer SOLLTEN die `requestId` pro logischem Schritt deterministisch ableiten (die Control Plane nutzt `<jobId>:<step>:<attempt-independent>`, also ohne Versuchszähler), damit Wiederholungen idempotent sind.

**Pflicht ab Stufe 0 (N4):** Schema und Zufallstest (Fuzzing) für jede Operation in jedem Build; ein Test im Build stellt sicher, dass nexusd keine Shell aufruft (kein `os/exec` mit `sh -c`, keine Zeichenketten-Befehle). Ein neuer `op` ohne beides wird nicht aufgenommen.

### Antwort

```json
{ "ok": true,  "result": { … }, "event": { … } }
{ "ok": false, "error": { "code": "cell.not_found", "message": "cell 'c-01j…' not found" }, "event": { … } }
```

Jede Antwort (auch Fehler, außer `401`/`op.invalid` vor der Prüfung) trägt ein `event` im Teilformat des Audit-Schemas ([audit-events.md](audit-events.md)):

```json
{ "event_id": "nev_01J…", "seq": 1042, "prev_hash": "sha256:…", "hash": "sha256:…", "timestamp": "2026-11-23T12:00:00Z",
  "layer": "server", "severity": "info", "category": "resource", "action": "nexusd.cell.create", "result": "success",
  "actor": { "type": "user", "id": "01J…", "on_behalf_of": null }, "node_id": "node_…", "request_id": "01J…",
  "resource": { "type": "cell", "id": "c-01j…" }, "metadata": { } }
```

`action` ist `nexusd.<op>`, `result` ist `success`, `failure` oder `denied` (Signatur-, Akteur-, Zweit-Signatur- oder Ratenfehler), `metadata` enthält nur Kennungen und Zahlen, nie `env`, Passwörter oder Tokens.

Fehlercodes dieser Operationen: `service.not_found` (404), `workload.busy` (409), `database.exists` (409), `database.not_found` (404), `export.not_found` (404), `node.not_joined` (409), `actor.invalid` (401), `approval.required` (403), `approval.invalid` (403), `approval.unknown_credential` (403), `destructive.rate_limited` (429), `egress.port25_forbidden` (400), `egress.invalid` (400), `policy.violation` (400, `params.rules`), `cell.quarantined` (409), `cell.not_quarantined` (409), `cell.pending_deletion` (409), `cell.not_pending_deletion` (409), `cell.grace_period_active` (409), `build.timeout` (200 mit `outcome`), `build.queue_full` (409), `events.after_invalid` (400).

`error.code` ist ein stabiler Schlüssel (siehe [i18n.md](i18n.md)); `message` ist nur für Logs (Englisch).
HTTP-Status: 200 bei `ok`, 400 Validierung, 401 Signatur, 404 unbekannte Ressource, 409 Konflikt, 500 Backend.

## Namen und Kennungen (N14)

Kein Bestandteil verlässt sich auf einen Namen: Zellen, Services und Netze werden über **stabile, aus der Kennung der Control Plane abgeleitete Namen** adressiert; Anzeigenamen (`name`, `slug` des Projekts, Umgebungsname, Servicename) sind reine Anzeige und **umbenennbar, ohne dass nexusd, Routen, Netze oder Volumes etwas merken**. Ein Test in der Control Plane und in nexusd belegt das (Umbenennen, dann alles weiter erreichbar).

| Ding | Name in nexusd | Regel |
|---|---|---|
| Zelle (je Umgebung) | `c-<ulid>` | `<ulid>` = ULID der **Umgebung**, kleingeschrieben; Muster `^c-[0-9a-hjkmnp-tv-z]{26}$` (28 Zeichen) |
| Service in der Zelle | `s-<ulid>` | `<ulid>` = ULID des Services; Muster `^s-[0-9a-hjkmnp-tv-z]{26}$` |
| Build | `b-<ulid>` | Wegwerf-Zelle eines `build.run` |
| Netze, Volumes, Container-Namen | abgeleitet von Zell- und Servicekennung | nie von Anzeigenamen |

Menschliche Namen reisen nur als **Markierungen** (`label`, optional, höchstens 64 Zeichen, nur Anzeige und Logs) mit: `cell.create`, `workload.deploy`, `database.create` nehmen `label` an und geben es in Listen zurück; nexusd verwendet es nie zur Adressierung. Muster `^[A-Za-z0-9 ._-]{0,64}$`.

Pro Projekt gibt es **eine Zelle je Umgebung** (Produktion, Staging, Vorschau); alle auf dem Node des Projekts. Zellen verschiedener Umgebungen und Projekte haben kein gemeinsames Netz (auch nicht dasselbe Projekt: Staging erreicht die Produktion nicht). Der Umzug bewegt alle Zellen eines Projekts gemeinsam. Die Zuordnung `Umgebung → Zellkennung` steht in der Control Plane (`Environment.cellId`); Hostnamen: gültiger DNS-Name in Kleinbuchstaben. `source.git`: nur `https://…` oder `ssh://…` mit Host (kein `file:`, `ext::`, lokale Pfade, kein führendes `-`); `source.ref`: nicht leer, kein führendes `-`, keine Leerzeichen/Steuerzeichen, kein `..`.

## Operationen

`cell`, `service`, `name` in den Argumenten sind Kennungen nach „Namen und Kennungen“. „**2. Signatur**“ = verlangt `approval`; „**zerstörend**“ = zählt zur Ratenbegrenzung.

| op | args | result |
|---|---|---|
| `host.info` | – | `{hostname, version, channel, uptimeSeconds, cpuCount, memoryTotalMB, memoryUsedMB, backend}` |
| `host.health` | – | `{ok, checks:[{name, ok, detail}]}` |
| `node.baseline` | – | `{ok, checkedAt, checks:[{id, ok, detail}]}` (Ids siehe unten) |
| `cell.create` | `{name, label?, isolation:"standard"\|"hardened"\|"dedicated", limits:{cpu, memoryMB, diskGB}}` | `Cell` |
| `cell.clone` | `{name, label?, from:{cell, snapshotId}, limits?:{cpu, memoryMB, diskGB}, copyData:bool}` | `Cell` (für Staging-Klon und Wiederherstellung aus Quarantäne; Secrets gehören nie zum Klon, `env` der Services wird nicht übernommen) |
| `cell.update_limits` | `{name, limits:{cpu, memoryMB, diskGB}}` | `Cell` (wirkt ohne Neustart, wo das Backend es kann; sonst kurzer Neustart, im Ergebnis `restarted: bool`) |
| `cell.delete` | `{name}` | `{state:"pending_deletion", purgeAfter}` (**markiert nur**; zerstörend; Zelle gestoppt, ohne Netz, Daten bleiben) |
| `cell.undelete` | `{name}` | `Cell` (nur in der Karenzzeit; `cell.not_pending_deletion`) |
| `cell.purge` | `{name}` | `{}` (**2. Signatur**, zerstörend; erst nach `purgeAfter`, sonst `cell.grace_period_active`) |
| `cell.start` / `cell.stop` | `{name}` | `Cell` (`cell.quarantined`/`cell.pending_deletion` bei gesperrtem Zustand) |
| `cell.list` | – | `{cells:[Cell]}` |
| `cell.egress.set` | `{name, mode:"default"\|"strict", allow:["host:port", …]}` | `{name, mode, allow, appliedAt}` |
| `cell.quarantine` | `{name, evidence:{memory:bool}}` | `{snapshotId, memoryDumpRef\|null, quarantinedAt}` |
| `cell.compare` | `{name, other}` | `{added, removed, modified, truncated, paths:[{path, change}]}` (höchstens 1000 Pfade, nur Metadaten, nie Inhalte) |
| `cell.release` | `{name, replacement?}` | `{cell:Cell, retired:string\|null}` |
| `route.set` | `{host, cell, service, port}` | `Route` |
| `route.delete` | `{host}` | `{}` |
| `route.list` | – | `{routes:[Route]}` |
| `snapshot.create` | `{cell, label, quiesce:bool}` | `Snapshot` (mit `consistency:"application"\|"crash"`) |
| `snapshot.list` | `{cell}` | `{snapshots:[Snapshot]}` |
| `snapshot.diff` | `{cell, id}` | `{since, changedFiles, newFiles, removedFiles, databases:[{service, newRows\|null}]}` (Auswirkung eines Zurückspielens, N2) |
| `snapshot.restore` | `{cell, id}` | `{preRestoreSnapshotId}` (legt **immer zuerst** einen Schnappschuss des jetzigen Stands an) |
| `snapshot.delete` | `{cell, id}` | `{}` (**2. Signatur**, zerstörend) |
| `cell.export` | `{name, snapshotId}` | `{exportId, sizeBytes, sha256, transferToken, expiresAt}` |
| `cell.import` | `{name, label?, isolation, limits:{cpu, memoryMB, diskGB}, from:{address, exportId, transferToken, sha256}}` | `Cell` |
| `build.run` | `{buildId, cell, source:{git, ref}, dockerfile?, limits:{cpu, memoryMB, diskGB, timeoutSeconds}}` | `{buildId, outcome:"succeeded"\|"failed"\|"timeout"\|"oom", imageDigest\|null, sbomRef\|null, durationSeconds}` |
| `compose.check` | `{spec: string (Compose-YAML, ≤ 256 KiB), exceptions:[ruleId]}` | `{ok, violations:[{rule, service, path}]}` |
| `workload.deploy` | `{cell, service, label?, kind, runtime, source:{git, ref}\|null, image:{name, tag, digest?}\|null, catalog:{id, inputs}\|null, port (1–65535)\|null, env:{KEY:value}, healthCheck:{path, expectedStatus, timeoutSeconds, observeSeconds}\|null, exclusiveVolume:bool, policyExceptions:[ruleId]}` | `{revision, startedAt, finishedAt, outcome:"switched"\|"rolled_back", verified:bool, observedFor, restarts}` |
| `workload.logs` | `{cell, service, lines (1–1000), since?}` | `{lines:[{time, stream, text}]}` |
| `workload.start` / `workload.stop` | `{cell, service}` | `WorkloadStatus` |
| `workload.restart` | `{cell, service, env?:{KEY:value}}` | `WorkloadStatus` (siehe unten) |
| `workload.status` | `{cell, service}` | `WorkloadStatus` |
| `workload.delete` | `{cell, service, purgeData:bool}` | `{}` (zerstörend) |
| `database.create` | `{cell, service, label?, engine:"mariadb"\|"postgres", version, database}` | `{host, port, database, username, password}` |
| `database.delete` | `{cell, service}` | `{}` (zerstörend) |
| `database.rotate_password` | `{cell, service}` | `{password, rotatedAt}` |
| `node.info` | – | `NodeInfo` |
| `metrics.sample` | `{cells?: [name]}` (leer = alle Zellen des Nodes) | `{time, node:{cpuPercent, memoryUsedBytes, memoryTotalBytes, diskUsedBytes, diskTotalBytes, netInBytes, netOutBytes}, cells:[{cell, cpuSeconds, memoryUsedBytes, memoryLimitBytes\|null, diskUsedBytes, diskLimitBytes\|null, netInBytes, netOutBytes, services:[{service, cpuSeconds, memoryUsedBytes, restarts}]}]}` (nur lesend; kumulative Zähler `*Bytes`/`cpuSeconds` seit Zellenstart, die Rate bildet der Aufrufer; keine Inhalte, siehe [metrics.md](metrics.md)) |
| `node.isolate` | `{evidence:{memory:bool}}` | `{cells:[{name, snapshotId, memoryDumpRef\|null}], isolatedAt}` |
| `node.release` | `{}` | `{releasedAt}` (nur nach bestandenem `node.baseline`, sonst `node.baseline_failed`) |
| `node.decommission` | `{}` | `{}` (**2. Signatur**, zerstörend: löscht Vertrauensschlüssel und WireGuard-Konfiguration; Daten bleiben bis zur Übergabe) |
| `host.keys.rotate` | `{add:[pem], remove:[pem]}` | `{trustedKeys:int}` (**2. Signatur**, zerstörend; mindestens ein Schlüssel muss bleiben) |
| `system.update.apply` | `{version}` | `{previous, staged, rebootRequired}` |

`GET /v1/events?after=<seq>&limit=<n>` (signiert, siehe „Ereignisstrom“) ist keine Operation, sondern ein lesender Zugriff.

### workload.* und database.*

`kind` ist `website`, `app` oder `catalog` (Datenbanken laufen über `database.*`, nicht über `workload.deploy`). Pflichtfelder von `workload.deploy` je Art; alle nicht genannten Felder müssen `null` sein (sonst `op.invalid`):

| `kind` | `runtime` | Quelle | weitere Felder |
|---|---|---|---|
| `website` | `static`, `php`, `php-legacy` | `source` oder `null` (leere Website) | `port` = `null` (vom Edge direkt bzw. vom Runtime-Image bestimmt) |
| `app` | `dockerfile`, `compose`, `auto` (nexusd erkennt Dockerfile bzw. Compose-Datei) oder `image` | `source` (Git) bei `dockerfile`/`compose`/`auto`; `image` bei `image` | `port` Pflicht |
| `catalog` | `compose` | `catalog:{id, inputs}` | `port` Pflicht |

- `env` enthält die Umgebung des Services (inkl. Geheimnisse) im signierten Body und wird in der Zelle abgelegt; nexusd schreibt sie nie in Logs oder Antworten.
- `workload.deploy` ist idempotent über `requestId` und ersetzt die laufende Revision (Neustart mit neuer Revision). Ein zweites `deploy` für denselben `service` während eines laufenden: `workload.busy` (409).
- `workload.delete` entfernt Container und Konfiguration des Services; mit `purgeData: true` auch dessen Daten im Zellen-Dataset. Datenbanken werden mit `database.delete` entfernt (immer inklusive Daten).
- `database.create` legt Datenbankdienst, Datenbank und Benutzer in der Zelle an und erzeugt ein Passwort; die Antwort ist die **einzige** Stelle, an der nexusd das Passwort ausgibt. Die Control Plane speichert es verschlüsselt und leitet es als verwaltete Umgebungsvariable an Services weiter. `host` ist der Servicename (nur innerhalb der Zelle auflösbar). `database.rotate_password` setzt ein neues Passwort und startet den Datenbankdienst nicht neu.
- `workload.status`/`start`/`stop`/`restart` gelten für `workload.*`-Services und Datenbanken gleichermaßen.
- **Umgebungsvariablen ändern = `workload.restart` mit `env`** (Entscheidung): ist `env` gesetzt, **ersetzt** es die gesamte Umgebung des Services (wie bei `deploy`, vollständiger Satz, nie ein Teil), nexusd legt sie in der Zelle ab und startet den Service neu, ohne neue Revision; fehlt `env`, bleibt sie unverändert. So muss kein Build laufen, um ein Secret zu drehen. `env` wird nie geloggt oder in Ereignissen gespeichert. Compose-Apps: jeder Compose-Dienst erhält nur die ihm zugewiesenen Variablen (N7); die Zuordnung steckt in der Control Plane (`assignedTo`), nexusd bekommt `env` je Compose-Dienst als verschachtelten Schlüssel `{"<dienst>": {KEY: value}}`, wenn `kind: app` und `runtime: compose`.
- **Deployment ist erst bei bestandener Prüfung erfolgreich (N10):** `workload.deploy` startet die neue Revision **neben** der alten, prüft `healthCheck` (Standard: `GET /` auf `port`, erwartet `2xx`/`3xx`), beobachtet `observeSeconds` (Standard 60) und schaltet **erst danach** die Route um. Neustart-Schleife, Fehlschlag oder Zeitüberschreitung: die alte Revision läuft unverändert weiter, Ergebnis `outcome: rolled_back`, `verified: false` (kein Aussetzer). `exclusiveVolume: true`: die alte Revision wird vor der neuen gestoppt (kurzer, von der Oberfläche vorher angekündigter Aussetzer); bei Fehlschlag startet nexusd die alte Revision erneut.
- **Compose- und Container-Regeln (`policy.violation`):** `workload.deploy` führt dieselbe Prüfung wie `compose.check` selbst aus (jede Schicht hält allein), unabhängig davon, ob die Control Plane vorab geprüft hat. Regeln: `compose.no_privileged`, `compose.no_host_network`, `compose.no_host_mounts` (Einhängungen außerhalb des Projekts, auch `/var/run/docker.sock`), `compose.no_added_caps`, `compose.no_public_db_ports`. `policyExceptions` enthält ausschließlich von der Control Plane mitgesendete, gültige Ausnahmen (sie stehen im signierten Body und im Ereignis).
- **Builds (N8):** `build.run` läuft in einer Wegwerf-Zelle `b-<buildId>` mit harten Grenzen (`cpu`, `memoryMB`, `diskGB`, `timeoutSeconds`), niedriger Priorität (`nice`/CPU-Gewicht, I/O-Klasse „idle“) und ohne Zugriff auf Secrets der Laufzeit; Builds laufen in einer Warteschlange pro Node (Standard: ein Build gleichzeitig, `build.queue_full` bei Überlauf). Zeit- oder Speicherüberschreitung beendet nur den Build (`outcome: timeout|oom`), nie andere Zellen; der Test „speicherfressendes Projekt baut, Websites antworten weiter“ ist Pflicht ab Stufe 0. Das Ergebnis (`imageDigest`, `sbomRef`) füllt `Deployment.provenance`; `workload.deploy` referenziert das Image dann mit `image.digest`.
- **Schnappschüsse (N6):** `snapshot.create` mit `quiesce: true` beruhigt laufende Datenbanken über den mitgelieferten Haken der Dienstart (MariaDB: `FLUSH TABLES WITH READ LOCK`-gleichwertig, PostgreSQL: Backup-Modus) für die Dauer des Schnappschusses; ohne Haken oder bei Fehlschlag entsteht ein Schnappschuss mit `consistency: "crash"`. Der Restore-Test der Control Plane prüft auf einer temporären Zelle, dass die Datenbank startet und antwortet.

### Node verbinden und mehrere nexusd

Die Control Plane spricht mit **einer nexusd-Instanz je Node**. Der lokale Node (auf dem die Control Plane läuft) nutzt den Unix-Socket (`NEXUS_NEXUSD_URL`), jeder verbundene Worker eine HTTP-URL im WireGuard-Netz (`http://<wg-ip>:7701`, gespeichert als `Node.address`; nexusd lauscht dort nur auf der WireGuard-Schnittstelle). Die Anfragen werden mit demselben Control-Plane-Schlüssel signiert (Abschnitt „Anfrage“); jeder Node hat die öffentlichen Schlüssel der Control Plane in `trusted_keys`. `requestId`-Idempotenz gilt je Instanz; die Control Plane leitet `requestId` aus `<jobId>:<step>` ab, Schritte gegen verschiedene Nodes haben dadurch verschiedene Schritte. Zellkennungen sind plattformweit eindeutig (ULID); der Platzierungs-Soll steht in der Control Plane (`Project.nodeId`), nexusd kennt nur seine eigenen Zellen.

Ablauf „Node verbinden“ (ohne SSH, [ADR-0003](../docs/decisions/adr-0003-agent-not-ssh.md)):

1. Betreiber erzeugt ein Einmal-Token (`POST /api/v1/system/nodes/join-tokens`: Rollen, Ablauf, Standard 60 min). Die Antwort enthält Token und Installationsbefehl einmalig; gespeichert wird nur der Hash.
2. Auf dem neuen Server (gleiches Image im Modus „Worker“) läuft `nexusd join --panel <https-url> --token <token>`. Das ist ein lokales Kommando, **keine** signierte Operation. nexusd erzeugt lokal ein Ed25519-Schlüsselpaar (Identität) und ein WireGuard-Paar; private Schlüssel verlassen den Node nie.
3. nexusd ruft `POST /api/v1/nodes/register` (TLS zur Control Plane, ohne Bearer) mit Token, öffentlichem Ed25519-Schlüssel, öffentlichem WireGuard-Schlüssel, optional Endpoint und Host-Infos.
4. Die Control Plane verbraucht das Token atomar (einmalig, nicht abgelaufen), legt den Node an (Status `joining`), **fügt den öffentlichen Ed25519-Schlüssel des Nodes zur Liste vertrauter Node-Identitäten hinzu**, vergibt eine WireGuard-Adresse und antwortet mit WireGuard-Konfiguration, dem öffentlichen Control-Plane-Schlüssel und der Adresse, auf der nexusd lauschen soll.
5. nexusd konfiguriert WireGuard, trägt den Control-Plane-Schlüssel in `trusted_keys` ein (einziger Moment, in dem Vertrauen über TLS statt über Signatur entsteht) und startet den Listener auf der WireGuard-Adresse.
6. Die Control Plane ruft `node.info` über WireGuard auf, vergleicht `publicKey` mit dem registrierten Schlüssel (Pinning; Abweichung: Node bleibt `joining`, Ereignis `node.offline` mit `reason: key_mismatch`), setzt den Node auf `online` und löst `node.joined` aus. Danach pollt die Control Plane `host.health` regelmäßig; keine Antwort über 3 Intervalle → `offline` und `node.offline`.

`node.info` liefert die Identität des Hosts. Als einzige Operation darf sie auch ein noch nicht verbundener Worker beantworten (nur gegenüber dem Schlüssel, der beim `join` eingetragen wurde).

### Zellen-Umzug

`project.move` (je Zelle des Projekts) nutzt `snapshot.create` auf dem Quell-Node, `cell.export` (Quell-nexusd stellt den Snapshot als Datenstrom unter `GET /v1/exports/{exportId}` bereit; Header `X-Nexus-Transfer-Token`, Einmal-Token, Ablauf 1 h, nur über WireGuard), `cell.import` auf dem Ziel (zieht den Strom, prüft `sha256`, legt Zelle an), `route.set` auf dem Ziel, `route.delete`/`cell.delete` auf der Quelle. `GET /v1/exports/{exportId}` ist die einzige nicht über `POST /v1/ops` laufende Datenverbindung und die einzige Ausnahme von der Signaturpflicht (Autorisierung durch das Transfer-Token).

Typen:

```text
Cell     {name, label, state:"running"|"stopped"|"sleeping"|"quarantined"|"pending_deletion", isolation, limits:{cpu, memoryMB, diskGB}, egress:{mode, allow}, purgeAfter\|null, createdAt}
Route    {host, cell, service, port, tls:"pending"|"active"}
WorkloadStatus {service, label, kind:"website"|"app"|"catalog"|"database", state:"running"|"stopped"|"starting"|"failed"|"absent", health:"healthy"|"unhealthy"|"unknown", revision, startedAt, restarts}
NodeInfo {hostname, version, channel, backend, publicKey (Ed25519, SPKI-PEM), wireguardPublicKey, mode:"standalone"|"worker", joined:bool, cpuCount, memoryTotalMB, uptimeSeconds}
Snapshot {id, cell, label, createdAt, sizeBytes, consistency:"application"|"crash"}
```

Zeitangaben: RFC 3339, UTC.

### Ausgangssperre (`cell.egress.set`)

- `mode: "default"`: ausgehend nur Web (80/443) und DNS, dazu die Einträge aus `allow`. `mode: "strict"`: nur `allow` (und der interne Resolver).
- `allow`-Einträge: `host:port` (DNS-Name, `*.name` oder IP/CIDR plus Port 1–65535), höchstens 100. **Port 25 wird nie zugelassen**: ein Eintrag mit Port 25, ein Bereich, der 25 enthält, oder ein Platzhalterport wird mit `egress.port25_forbidden` (400) abgelehnt, **unabhängig** davon, was die Control Plane vorab geprüft hat. Auch im Modus `default` ist Port 25 gesperrt (nftables-Regel der Zelle); Mailversand läuft über die Mail-Zelle.
- Verwaltungsnetz und Nachbarzellen sind nie erreichbar, egal welcher `allow`-Eintrag.

### Quarantäne und Freigabe

- `cell.quarantine` (idempotent): (1) Netz der Zelle trennen, Routen der Zelle zeigen auf eine neutrale Wartungsseite, (2) Zelle einfrieren, (3) Schnappschuss des Dateisystems (`snapshotId`, Kennzeichen `evidence`, nicht durch Aufbewahrungsregeln löschbar) und bei `evidence.memory: true` ein Speicherabbild (`memoryDumpRef`, im Beweisspeicher des Nodes, nie in der Zelle). Zustand `quarantined`; `cell.start`/`cell.stop`/`workload.*` liefern `cell.quarantined` (409).
- Ein sauberer Stand entsteht mit `cell.clone` (aus einem Schnappschuss vor dem Vorfall) in eine **neue** Zelle; `cell.compare` listet Unterschiede (Pfade und Zahlen).
- `cell.release {name, replacement}`: atomar übernimmt die Ersatzzelle die Routen der alten; die alte Zelle bleibt als `quarantined` erhalten (Name `<alte Kennung>` wird nicht wiederverwendet, die Ersatzzelle behält ihre eigene Kennung, die Control Plane trägt sie als neue `Environment.cellId` ein) und `retired` nennt sie. Ohne `replacement` hebt die Operation nur die Sperre auf (Fehlalarm). Beides erst nach der Freigabe durch eine berechtigte Person in der Control Plane.
- `node.isolate` setzt alle Zellen des Nodes in Quarantäne und trennt den Nutzdatenverkehr; die Verwaltungsverbindung zur Control Plane bleibt. `node.release` verlangt zuvor ein bestandenes `node.baseline`.

### Basisprüfung (`node.baseline`)

`checks[].id`: `ports.expected` (nur deklarierte Ports offen; `detail` nennt unerwartete), `image.verified` (Image-Prüfsumme/dm-verity-Zustand), `ssh.absent` (kein SSH-Daemon, keine Login-Shell), `egress.default_deny` (Standard „alles zu“ ausgehend), `management.isolated` (nexusd lauscht nur auf Socket/WireGuard), `time.synced`, `keys.pinned` (Control-Plane-Schlüssel entsprechen der Konfiguration). Die Control Plane platziert keine Zellen auf einem Node, dessen letzte Basisprüfung fehlgeschlagen ist (Ereignis `node.baseline_failed`), außer per Ausnahme.

### Zweite Signatur (N5)

Die Control Plane allein darf nichts Unumkehrbares. Zerstörende Operationen mit Vermerk „2. Signatur“ (`cell.purge`, `snapshot.delete`, `node.decommission`, `host.keys.rotate`) tragen im Envelope:

```json
"approval": { "type": "webauthn", "credentialId": "…", "clientDataJSON": "…", "authenticatorData": "…", "signature": "…", "nonce": "…", "notAfter": "2026-11-23T12:10:00Z" }
```

Alle Binärfelder Base64url. **nexusd prüft sie selbst** und vertraut dabei nicht der Control Plane:

1. `credentialId` gehört zu einem **registrierten Genehmiger** (`approvers` in der Node-Konfiguration, siehe unten), sonst `approval.unknown_credential`.
2. `clientDataJSON`: `type` = `webauthn.get`, `origin` = konfigurierter `approver_origin`, `challenge` = Base64url(SHA-256(`op` + `"\n"` + Ziel + `"\n"` + `nonce` + `"\n"` + `notAfter`)) — `notAfter` exakt wie im Umschlag (RFC 3339), damit die Control Plane die Gültigkeit nicht verlängern kann; Ziel = die Kennung aus `args` (`cell`, `cell/id` bzw. `node` und Schlüssel-Fingerabdruck). So gilt die Signatur nur für diese Aktion auf diesem Ziel.
3. `authenticatorData`: `rpIdHash` passt zur konfigurierten `rp_id`, Flags UP und UV gesetzt, `signCount` größer als der gemerkte (Schutz gegen geklonte Schlüssel).
4. `signature` über `authenticatorData || SHA-256(clientDataJSON)` mit dem öffentlichen Schlüssel des Genehmigers.
5. `notAfter` nicht überschritten (höchstens 10 Minuten), `nonce` noch nie verwendet (nexusd merkt sie).

Fehler: `approval.required` (fehlt), `approval.invalid` (Prüfung fehlgeschlagen), alle als `denied`-Ereignis. **Registrierung der Genehmiger** nur über die Node-Konfiguration (`/etc/nexusd/approvers.json`: `[{name, credentialId, publicKey (SPKI-PEM), rpId, origin}]`) bzw. das lokale Kommando `nexusd approver add` (Konsole, nie über eine Operation und nie über die Control Plane); Änderungen erzeugen ein Ereignis. Die Control Plane vermittelt nur: `POST /auth/approval-challenge` erzeugt die Challenge, der Passkey des Menschen signiert, die Antwort wandert unverändert in `approval`.

**Löschen ist erst Markieren:** `cell.delete` setzt `pending_deletion` und `purgeAfter` (Standard 7 Tage, konfigurierbar, nie unter 24 Stunden); `cell.undelete` macht es rückgängig; endgültig löscht nur `cell.purge` mit zweiter Signatur nach der Frist.

**Ratenbegrenzung (von nexusd selbst durchgesetzt):** zerstörende Operationen (`cell.delete`, `cell.purge`, `snapshot.delete`, `database.delete`, `workload.delete` mit `purgeData`, `node.decommission`, `host.keys.rotate`) höchstens 10 je Stunde und Node (Konfiguration, nur herabsetzbar ohne Neustart-Freigabe); darüber `destructive.rate_limited` (429), Ereignis mit Schwere `critical` und Alarm. Die Control Plane kann das Limit nicht per Operation ändern.

**Sicherungsziele:** Die Zugangsdaten zum externen Sicherungsziel liegen auf dem Node und erlauben **nur Schreiben und Lesen, nie Löschen** (write-only gegenüber der Löschfunktion des Ziels, z. B. S3-Object-Lock im Compliance-Modus). Die Control Plane kennt sie nicht und kann Offsite-Sicherungen nicht vernichten; deren Ablauf regelt die Aufbewahrungsregel des Ziels.

### Ereignisstrom und lokales Protokoll

nexusd führt ein **eigenes, nur anfügendes, per Prüfsumme verkettetes Protokoll** (`events.log`; `hash = SHA-256(prev_hash || kanonisches JSON)`; Dateirechte nur für nexusd; kein Löschen, Rotation erst nach Übernahme **und** Export). `GET /v1/events?after=<seq>&limit=<1–1000>` (signiert, `X-Nexus-Actor: system:ingest`) liefert `{events:[…], lastSeq, headHash}`; `after` jenseits von `lastSeq`: `events.after_invalid`. Die Control Plane übernimmt die Ereignisse in ihre Kette ([audit-events.md](audit-events.md): `layer: server`, `node_id`), prüft die lokale Kette und alarmiert bei Lücke oder Hash-Bruch (`audit.chain_broken`). Zusätzlich zu den Antworten enthält das Protokoll Ereignisse ohne Aufruf (Neustart, Schlüssel-/Genehmiger-Änderung, Ratenlimit, Basisprüfung, Selbstschutz).

## Klarstellungen (aus der Umsetzung, verbindlich)

| Thema | Regel |
|---|---|
| `nexusd join` | Flag `--panel <Basis-URL ohne /api/v1>` (Alias `--control-plane`); `http://` nur mit `--insecure-dev`, sonst Abbruch vor jeder Anfrage |
| Nicht beigetretener Worker | Hat noch keine vertrauten Schlüssel → beantwortet alles mit `401`. Nach dem Join antwortet ein Worker vor Abschluss der Einrichtung auf alles außer `node.info` mit `node.not_joined` (409) |
| WireGuard | nexusd schreibt nur `wireguard.json`; das Basis-Image wendet es an (keine Hilfsprogramme in nexusd) |
| Exporte | Nur über WireGuard erreichbar – erzwungen durch die Listen-Adresse, nicht durch nexusd selbst |
| `cell.import.from.address` | `host:port` oder `http(s)://host:port`, ohne Pfad |
| `route.set` für unbekannten Service | `service.not_found` (404) – erst deployen, dann routen |
| Datenbanken | `database.create` auf einen belegten Service-Namen → `database.exists`; `workload.delete`/`deploy` auf eine Datenbank → `args.invalid` (dafür `database.delete`) |
| Kennungen | Zellen `c-<ulid>`, Services `s-<ulid>`; Anzeigenamen nie als Schlüssel (N14) |
| Health beim Start | `state: starting` meldet `health: unknown` |
| Freigabe-Ziele (Challenge) | `cell.purge` → Zellname · `snapshot.delete` → `<cell>/<id>` · `node.decommission` → `node` · `host.keys.rotate` → `node/add:<fp,…>;remove:<fp,…>` (Fingerabdrücke sortiert, je 32 Hex-Zeichen von SHA-256 über das DER des Schlüssels) |
| `signCount` | muss größer als der gemerkte Wert sein – außer beide sind 0 (Passkeys ohne Zähler) |
| Genehmiger | `origin` und `rpId` je Genehmiger in `approvers.json` (kein globaler Wert) |
| `GET /v1/events` | Antwort auf oberster Ebene `{ok, events, lastSeq, headHash}`; nur für Akteur `system:ingest` |
| Abgelehnte Signaturen | `401` ohne `event` in der Antwort; nexusd schreibt `denied`-Ereignisse ins lokale Log (höchstens 30/min) |
| Weitere Fehlercodes | `node.baseline_failed` (409), `node.isolated` (409; gesperrt: `cell.create|clone|import|release`, `build.run`), `snapshot.evidence_protected` (409), `cell.quarantined` (409 bei `cell.delete` einer Zelle in Quarantäne) |
| Soft-Delete | `cell.undelete` ist bis zum tatsächlichen Purge möglich, nicht nur bis `purgeAfter` |
| Compose-Prüfung beim Deploy | prüft die Compose-Datei aus der Quelle (Git) bzw. der Katalog-Vorlage; zusätzlich gelten absolute `devices`-Pfade und `driver_opts.device` als `compose.no_host_mounts`; nicht sicher lesbares YAML (Anker, Aliase, Merge-Keys, Duplikate, Tabs) → `args.invalid`, nie „keine Verstöße“ |

## Backends

| Backend | Zweck | Status |
|---|---|---|
| `fake` | Entwicklung und Tests; Zustand als JSON-Datei | lauffähig |
| `incus` | Zellen über Incus-REST (Unix-Socket), Snapshots über ZFS/Incus | Gerüst, ungetestet bis Stufe 0 auf echtem Host |
| `caddy` | Routen über Caddy-Admin-API | Gerüst, ungetestet |
