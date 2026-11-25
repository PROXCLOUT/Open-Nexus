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
| `X-Nexus-Node` | Kennung des Nodes, für den die Anfrage bestimmt ist (`node.info.nodeId`). **Teil der Signatur**, wenn gesetzt. Beim Backend `incus` Pflicht für jede Operation außer `node.info` (die dem Client die Kennung nennt) und für `GET /v1/events` (`401 auth.node_mismatch` sonst). Eine Anfrage für einen anderen Node: `401 auth.node_mismatch`. |
| `X-Nexus-Signature` | Base64(Ed25519-Signatur über `timestamp + "\n" + actor + "\n" + [ "node:" + nodeId + "\n" ] + rohBody`); die Zeile `node:` steht nur bei gesetztem `X-Nexus-Node` |

Der Akteur ist **Teil der Signatur**: nexusd kann ihn nicht vom Aufrufer unterschieben lassen und schreibt ihn in jedes Ereignis. Bei `GET`-Aufrufen (`/v1/events`) steht statt `rohBody` die rohe Anfrage-URI (Pfad plus Query).

Prüfung in nexusd:

1. Signatur gegen konfigurierte öffentliche Schlüssel (`trusted_keys`, PEM/SPKI).
2. Zeitstempel max. ±60 s Abweichung **und** nicht vor dem Start dieser nexusd-Instanz (`auth.stale_timestamp`): ein vor einem Neustart mitgeschnittener Auftrag lässt sich nicht wiederholen, obwohl der Wiederholungsspeicher (Schritt 3) leer ist. Ein Client mit nachgehender Uhr bekommt in der ersten Sekunde `auth.stale_timestamp` und wiederholt mit frischem Zeitstempel (B-16).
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

Fehlercodes dieser Operationen: `service.not_found` (404), `workload.busy` (409), `database.exists` (409), `database.not_found` (404), `export.not_found` (404), `node.not_joined` (409), `actor.invalid` (401), `approval.required` (403), `approval.invalid` (403), `approval.unknown_credential` (403), `destructive.rate_limited` (429), `egress.port25_forbidden` (400), `egress.invalid` (400), `policy.violation` (400, `params.rules`), `cell.quarantined` (409), `cell.not_quarantined` (409), `cell.pending_deletion` (409), `cell.not_pending_deletion` (409), `cell.grace_period_active` (409), `build.timeout` (200 mit `outcome`), `build.queue_full` (409), `events.after_invalid` (400), `auth.node_mismatch` (401).

`error.code` ist ein stabiler Schlüssel (siehe [i18n.md](i18n.md)); `message` ist nur für Logs (Englisch).
HTTP-Status: 200 bei `ok`, 400 Validierung, 401 Signatur, 404 unbekannte Ressource, 409 Konflikt, 500 Backend.

## Namen und Kennungen (N14)

Kein Bestandteil verlässt sich auf einen Namen: Zellen, Services und Netze werden über **stabile, aus der Kennung der Control Plane abgeleitete Namen** adressiert; Anzeigenamen (`name`, `slug` des Projekts, Umgebungsname, Servicename) sind reine Anzeige und **umbenennbar, ohne dass nexusd, Routen, Netze oder Volumes etwas merken**. Ein Test in der Control Plane und in nexusd belegt das (Umbenennen, dann alles weiter erreichbar).

| Ding | Name in nexusd | Regel |
|---|---|---|
| Zelle (je Umgebung) | `c-<ulid>` | `<ulid>` = ULID der **Umgebung**, kleingeschrieben; Muster `^c-[0-9a-hjkmnp-tv-z]{26}$` (28 Zeichen) |
| Service in der Zelle | `s-<ulid>` | `<ulid>` = ULID des Services; Muster `^s-[0-9a-hjkmnp-tv-z]{26}$` |
| Build | `b-<ulid>` | Wegwerf-Zelle eines `build.run` |
| Plattformzelle | `p-edge`, `p-dns`, `p-mail`, `p-ssh` | je Node höchstens eine je Rolle, nur über `platform.cell.ensure`; Muster `^p-(edge\|dns\|mail\|ssh\|scan)$` (`scan` seit ADR-0016) |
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
| `route.set` | `{host, cell, service, port, redirect?:{to:"https://<neuer Host>", status:301, until:RFC3339}, page?:"maintenance"\|"suspended"\|"service-stopped"}` | `Route` (mit `page`: der Edge liefert statt der Weiterleitung an den Service die gleichnamige Standardseite mit ihrem Status, siehe „Standardseiten“; mit `redirect`: der Host antwortet nur noch mit `301` auf `to` bis `until`, danach entfernt ihn die Control Plane per `route.delete`; ältere Edges ohne Weiterleitung antworten `args.invalid`, die Control Plane entfernt dann die alte Route) |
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
| `metrics.sample` | `{cells?: [name]}` (leer = alle Zellen des Nodes) | `{time, node:{cpuPercent, memoryUsedBytes, memoryTotalBytes, diskUsedBytes, diskTotalBytes, netInBytes, netOutBytes}, cells:[{cell, cpuSeconds, memoryUsedBytes, memoryLimitBytes\|null, diskUsedBytes, diskLimitBytes\|null, netInBytes, netOutBytes, services:[{service, cpuSeconds, memoryUsedBytes, restarts}]}]}` (nur lesend; kumulative Zähler `*Bytes`/`cpuSeconds` seit Zellenstart, die Rate bildet der Aufrufer; keine Inhalte, siehe [metrics.md](metrics.md); Incus: `services` aus den systemd-Units der Dienste in der laufenden Zelle, ein `systemctl show` mit festem Argumentvektor je Zelle) |
| `node.isolate` | `{evidence:{memory:bool}}` | `{cells:[{name, snapshotId, memoryDumpRef\|null}], isolatedAt}` |
| `node.release` | `{}` | `{releasedAt}` (nur nach bestandenem `node.baseline`, sonst `node.baseline_failed`) |
| `node.decommission` | `{}` | `{}` (**2. Signatur**, zerstörend: löscht Vertrauensschlüssel und WireGuard-Konfiguration; Daten bleiben bis zur Übergabe) |
| `host.keys.rotate` | `{add:[pem], remove:[pem]}` | `{trustedKeys:int}` (**2. Signatur**, zerstörend; mindestens ein Schlüssel muss bleiben) |
| `system.update.apply` | `{version}` | `{previous, staged, rebootRequired}` (Incus: nur auf dem OpenNexus-OS-Image, siehe „Systemupdate auf Incus“ unten; sonst `update.unsupported_host`) |

`GET /v1/events?after=<seq>&limit=<n>` (signiert, siehe „Ereignisstrom“) ist keine Operation, sondern ein lesender Zugriff.

### Systemupdate auf Incus

`system.update.apply` ruft auf dem **OpenNexus-OS-Image** (`/usr/lib/os-release` mit `IMAGE_ID=opennexus-os`; `host.info.version` ist dort `IMAGE_VERSION`) über `hostexec` genau `systemd-sysupdate update <x.y.z>` auf: das nächste `/usr`-Image samt Verity-Baum und Signatur kommt aus dem signierten Kanal (`/etc/sysupdate.d`, `Verify=yes`) in den freien A/B-Slot, ein neuer Boot-Eintrag mit Zähler entsteht. **Kein `--reboot`**: das laufende System bleibt unberührt, das Ergebnis meldet `rebootRequired: true`, der Neustart ist ein eigener, angekündigter Schritt (`systemd-bless-boot` und das Gesundheitstor des Images schalten bei Misserfolg auf den alten Slot zurück). Die Positivliste kennt nur diese eine Form (`update` und eine Version `n.n.n`; kein `--reboot`, `--root`, `--definitions`, `vacuum`, `reboot`). Der Aufruf kann länger dauern als eine Anfrage (140 s): er läuft abgekoppelt (Grenze 30 Minuten), die Anfrage wartet; läuft sie vorher ab, antwortet sie `update.in_progress` (409), und derselbe Aufruf erneut hängt sich an den laufenden Vorgang an und liefert dessen Ergebnis (nie ein zweiter Prozess; eine andere Version während des Laufs ebenfalls `update.in_progress`). Entspricht `version` der laufenden Version, geschieht nichts (`rebootRequired: false`). Auf jedem anderen Host (Entwicklungs-Host) läuft nichts: `update.unsupported_host` (409). Das Fake-Backend simuliert weiter. Nur mit `hostexec`-Fake getestet; der Image-Bau und das Verhalten von `sysupdate` sind **nicht** erprobt.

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
NodeInfo {nodeId, hostname, version, channel, backend, publicKey (Ed25519, SPKI-PEM), wireguardPublicKey, mode:"standalone"|"worker", joined:bool, cpuCount, memoryTotalMB, uptimeSeconds}
Snapshot {id, cell, label, createdAt, sizeBytes, consistency:"application"|"crash", protected:bool, expiresAt:string|null}
```

Zeitangaben: RFC 3339, UTC.

### Ausgangssperre (`cell.egress.set`)

- `mode: "default"`: ausgehend nur Web (80/443) und DNS, dazu die Einträge aus `allow`. `mode: "strict"`: nur `allow` (und der interne Resolver).
- `allow`-Einträge: `host:port` (DNS-Name, `*.name` oder IP/CIDR plus Port 1–65535), höchstens 100. **Port 25 wird nie zugelassen**: ein Eintrag mit Port 25, ein Bereich, der 25 enthält, oder ein Platzhalterport wird mit `egress.port25_forbidden` (400) abgelehnt, **unabhängig** davon, was die Control Plane vorab geprüft hat. Auch im Modus `default` ist Port 25 gesperrt (nftables-Regel der Zelle); Mailversand läuft über die Mail-Zelle.
- Verwaltungsnetz und Nachbarzellen sind nie erreichbar, egal welcher `allow`-Eintrag. **nexusd lehnt jeden Eintrag ab (`egress.invalid`, 400), dessen IP/CIDR einen dieser Bereiche schneidet:** `0.0.0.0/8`, `10.0.0.0/8`, `100.64.0.0/10` (CGNAT), `127.0.0.0/8`, `169.254.0.0/16` (Link-Local, Metadatendienst), `172.16.0.0/12`, `192.0.0.0/24`, `192.168.0.0/16`, `198.18.0.0/15`, `224.0.0.0/3` (Multicast und reserviert) sowie IPv6 `::`, `::1`, `::ffff:0:0/96`, `64:ff9b::/96`, `100::/64`, `fc00::/7`, `fe80::/10`, `ff00::/8`. Ein Präfix, das einen davon nur teilweise überdeckt (`0.0.0.0/0`, `8.0.0.0/5`), zählt als Schnitt. DNS-Namen werden beim Laden der Regeln aufgelöst; aufgelöste Adressen in diesen Bereichen erhalten **keine** Regel. Ausnahmen gibt es nur über die Node-Konfiguration, nie über eine Operation (Prüfung B-06).
- Die Regeln sind **sicher geschlossen**: nexusd schreibt sie nach `nft -c` atomar nach `<state-dir>/nft-opennexus.nft`; der systemd-Dienst `opennexus-cell-firewall.service` lädt genau diese Datei vor `incus.service` (`Requires=`/`After=` im Incus-Drop-in, zusätzlich `ExecStartPre=nft list table inet opennexus`). Fehlt oder scheitert sie, startet Incus nicht, also keine Zelle. Auf einem frischen Host legt `nexusd firewall init` die geschlossene Grundsperre an (nichts verlässt die Brücke, Port 25 gesperrt). Ein Ausfall von nexusd nimmt laufende Zellen nicht vom Netz (ADR-0017 Nr. 3).
- Jede Zelle bekommt am NIC `security.mac_filtering`, `security.ipv4_filtering` und `security.ipv6_filtering` (Adress- und MAC-Übernahme durch root in der Zelle ist damit am Bridge-Port verworfen); ältere Zellen erhalten sie beim nächsten Start. `cell.stop` und `cell.delete` setzen `boot.autostart=false`, `cell.start` (und `cell.undelete` einer laufenden Zelle) setzen es zurück: eine gestoppte oder zum Löschen markierte Zelle kehrt nach einem Neustart nicht wieder.
- Der Edge-Caddy beantwortet Anfragen mit einer Quelladresse aus dem Zellennetz nie (erste Route `nexus-deny-cells`, 403): Zellen erreichen die Dienste anderer Kunden nicht am Rand-Schutz vorbei.

### Quarantäne und Freigabe

- Im Backend `incus` (B-22): Netz = beide Richtungen der Zellenadresse in der nexusd-Tabelle gesperrt (vor `established`), Einfrieren = Incus `freeze`, der Beweis-Schnappschuss hat kein Ablaufdatum (nur `snapshot.delete` mit zweiter Signatur), `boot.autostart=false`. **Nicht** umgesetzt: `evidence.memory` (wird vor jeder Änderung mit `backend.error` abgelehnt), `cell.release` mit `replacement`, die Wartungsseite für die Routen (der Edge antwortet 502), `cell.compare`, `node.isolate`, `node.release`. `cell.start`/`cell.stop`/`cell.delete` und jede Operation in der Zelle (`files.*`, `workload.*`) liefern `cell.quarantined`.
- `cell.quarantine` (idempotent): (1) Netz der Zelle trennen, Routen der Zelle zeigen auf eine neutrale Wartungsseite, (2) Zelle einfrieren, (3) Schnappschuss des Dateisystems (`snapshotId`, Kennzeichen `evidence`, nicht durch Aufbewahrungsregeln löschbar) und bei `evidence.memory: true` ein Speicherabbild (`memoryDumpRef`, im Beweisspeicher des Nodes, nie in der Zelle). Zustand `quarantined`; `cell.start`/`cell.stop`/`workload.*` liefern `cell.quarantined` (409).
- Ein sauberer Stand entsteht mit `cell.clone` (aus einem Schnappschuss vor dem Vorfall) in eine **neue** Zelle; `cell.compare` listet Unterschiede (Pfade und Zahlen).
- `cell.release {name, replacement}`: atomar übernimmt die Ersatzzelle die Routen der alten; die alte Zelle bleibt als `quarantined` erhalten (Name `<alte Kennung>` wird nicht wiederverwendet, die Ersatzzelle behält ihre eigene Kennung, die Control Plane trägt sie als neue `Environment.cellId` ein) und `retired` nennt sie. Ohne `replacement` hebt die Operation nur die Sperre auf (Fehlalarm). Beides erst nach der Freigabe durch eine berechtigte Person in der Control Plane.
- `node.isolate` setzt alle Zellen des Nodes in Quarantäne und trennt den Nutzdatenverkehr; die Verwaltungsverbindung zur Control Plane bleibt. `node.release` verlangt zuvor ein bestandenes `node.baseline`.

### Basisprüfung (`node.baseline`)

`checks[].id`: `ports.expected` (nur deklarierte Ports offen; `detail` nennt unerwartete), `image.verified` (Image-Prüfsumme/dm-verity-Zustand), `ssh.absent` (kein SSH-Daemon und keine Login-Shell **auf dem Host**; der SSH-Gateway läuft in `p-ssh`), `egress.default_deny` (Standard „alles zu“ ausgehend), `management.isolated` (nexusd lauscht nur auf Socket/WireGuard), `time.synced`, `keys.pinned` (Control-Plane-Schlüssel entsprechen der Konfiguration), `dev.no_redeploy` (`/etc/sudoers.d/opennexus-dev-redeploy` fehlt, B-25), `host.no_hosting_software` (kein Caddy, PowerDNS, Postfix, Dovecot, PHP, Node.js, sshd auf dem Host, ADR-0014), `ports.platform_only` (offene Ports entsprechen genau `node.ports.set`; Port 25 nur zu `p-mail`). Das Backend `incus` prüft `egress.default_deny` (jede Zelle und die Brücke haben ein Standard-Drop in der **geladenen** Tabelle), `management.isolated` (nur Unix-Socket/Loopback als Listener, die Host-Tabelle `opennexus_host` mit `policy drop` ist geladen), `ports.expected` (nur 22, 53 und `--expected-ports` lauschen auf Nicht-Loopback-Adressen), `image.verified` (Pin gleich `--image-fingerprint`; ohne diese Option rot) und `dev.no_redeploy`; die übrigen Kennungen liefert es noch nicht. Die Control Plane platziert keine Zellen auf einem Node, dessen letzte Basisprüfung fehlgeschlagen ist (Ereignis `node.baseline_failed`), außer per Ausnahme.

### Zweite Signatur (N5)

Die Control Plane allein darf nichts Unumkehrbares. Zerstörende Operationen mit Vermerk „2. Signatur“ (`cell.purge`, `snapshot.delete`, `node.decommission`, `host.keys.rotate`) tragen im Envelope:

```json
"approval": { "type": "webauthn", "credentialId": "…", "clientDataJSON": "…", "authenticatorData": "…", "signature": "…", "nonce": "…", "notAfter": "2026-11-23T12:10:00Z" }
```

Alle Binärfelder Base64url. **nexusd prüft sie selbst** und vertraut dabei nicht der Control Plane:

1. `credentialId` gehört zu einem **registrierten Genehmiger** (`approvers` in der Node-Konfiguration, siehe unten), sonst `approval.unknown_credential`.
2. `clientDataJSON`: `type` = `webauthn.get`, `origin` = konfigurierter `approver_origin`, `challenge` = Base64url(SHA-256(`op` + `"\n"` + `nodeId` + `"\n"` + Ziel + `"\n"` + `nonce` + `"\n"` + `notAfter`)) — `notAfter` exakt wie im Umschlag (RFC 3339), damit die Control Plane die Gültigkeit nicht verlängern kann; Ziel = die Kennung aus `args` (`cell`, `cell/id` bzw. `node` und Schlüssel-Fingerabdruck); `nodeId` = die Kennung **dieses** Nodes (`node.info.nodeId`, ADR-0017 Nr. 1). So gilt die Signatur nur für diese Aktion auf diesem Ziel **auf diesem Server**; ein anderer Node lehnt sie mit `approval.invalid` ab. `clientData.crossOrigin = true` wird abgelehnt.
3. `authenticatorData`: `rpIdHash` passt zur konfigurierten `rp_id`, Flags UP und UV gesetzt, `signCount` größer als der gemerkte (Schutz gegen geklonte Schlüssel).
4. `signature` über `authenticatorData || SHA-256(clientDataJSON)` mit dem öffentlichen Schlüssel des Genehmigers.
5. `notAfter` nicht überschritten (höchstens 10 Minuten), `nonce` noch nie verwendet (nexusd merkt sie).

Fehler: `approval.required` (fehlt), `approval.invalid` (Prüfung fehlgeschlagen), alle als `denied`-Ereignis. **Registrierung der Genehmiger** nur über die Node-Konfiguration (`/etc/nexusd/approvers.json`: `[{name, credentialId, publicKey (SPKI-PEM), rpId, origin}]`) bzw. das lokale Kommando `nexusd approver add` (Konsole, nie über eine Operation und nie über die Control Plane); Änderungen erzeugen ein Ereignis. **Genehmiger sind keine Anmelde-Passkeys (ADR-0017 Nr. 1):** Der Node kennt die Herkunft der Control-Plane-Anmeldung (`--login-origin`/`NEXUSD_LOGIN_ORIGIN`, bei `--backend incus` Pflicht). Ein Genehmiger, dessen `origin` gleich der Anmelde-Herkunft ist oder dessen `rpId` mit dem Host der Anmelde-Herkunft übereinstimmt oder dazu in Eltern-/Kind-Beziehung steht, wird bei `nexusd approver add` abgelehnt; eine Assertion mit so einer Herkunft ist `approval.invalid`. Genehmiger brauchen deshalb ein eigenes Credential mit eigener Herkunft (eigene Genehmigungsseite, Stufe B). Der Zustand der Zweitsignatur (`approval-state.json`: verbrauchte Nonces, Zähler) ist ein Sicherheitszustand: **fehlende Datei = leer, unlesbare oder defekte Datei = `backend.error` (Ereignis `critical`), nie stilles Zurücksetzen.**

Die Control Plane vermittelt nur: `POST /auth/approval-challenge` erzeugt die Challenge, der Passkey des Menschen signiert, die Antwort wandert unverändert in `approval`.

**Freigabeseite von nexusd (B-04, Stufe B).** Damit der Mensch sieht, was er signiert, liefert nexusd selbst eine kleine statische Seite aus (`--approval-listen <host:port>`, `--approval-origin https://<eigener Hostname>`, optional `--approval-tls-cert`/`--approval-tls-key`; die Herkunft darf nicht (und nicht verwandt mit) der Anmelde-Herkunft sein, sonst startet nexusd nicht). Ihr Hostname ist die `rpId` der Genehmiger. Die Seite:

- `GET /approve` (HTML), `/approve/app.js`, `/approve/app.css` und `GET /approve/info` (`{nodeId, rpId, origin, credentials:[{id, name}]}` — die Genehmiger **dieser** Herkunft). Sonst nichts: kein `POST`, keine Operation, kein Geheimnis. Antwort-Köpfe: `Content-Security-Policy: default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'`, `X-Frame-Options: DENY`, `Cache-Control: no-store`, `Referrer-Policy: no-referrer`.
- Die Anfrage steht im **Fragment** der URL (`/approve#op=…&target=…&nonce=…&notAfter=…`, wird von keinem Server gesehen). Die Seite zeigt Aktion, Ziel, **Server (aus `/approve/info`, also von nexusd selbst, nie aus dem Link)** und Ablauf, lehnt Unvollständiges, Abgelaufenes und mehr als 10 Minuten Gültigkeit ab, berechnet die Challenge selbst (`SHA-256(op "\n" nodeId "\n" target "\n" nonce "\n" notAfter)`), führt `navigator.credentials.get` mit `rpId` und den registrierten Genehmigern aus (UV erforderlich) und zeigt als Ergebnis den `approval`-Umschlag (JSON, Felder wie oben) zum Kopieren.
- `/approve#register` erzeugt einen neuen Passkey für diese Herkunft und gibt den öffentlichen Schlüssel (SPKI-PEM) und den Befehl `nexusd approver add …` aus; eingetragen wird er nur auf der Konsole.
- Die Control Plane liefert beim Anlegen der Challenge (`ApprovalChallenge.approvalUrl`, wenn `NEXUSD_APPROVAL_URL` gesetzt ist) den Link und nimmt den Umschlag als `ApprovalAssertion.envelope` entgegen; sie prüft nur, dass er zu ihrer eigenen Challenge (Operation, Ziel, Nonce, Ablauf, ein Benutzer, einmalig) gehört, und reicht ihn unverändert weiter. nexusd prüft alles selbst.

Die Seite ist nur so vertrauenswürdig wie ihr Weg zum Browser: nicht über ein Anbieter-Konto ausliefern, dem der Betreiber nicht traut (Tunnel-Benutzer: Ausgangsregel, B-12).

**Geschützte Schnappschüsse (ADR-0017 Nr. 2):** Vor `files.delete`, `files.write`/`files.move`/`files.copy` mit `overwrite: true`, `files.extract`, `workload.delete` mit `purgeData: true` und `database.delete` legt nexusd selbst einen Schnappschuss `auto:<op>` an, **bevor** die Operation läuft; scheitert er, läuft die Operation nicht (`backend.error`, nichts geändert). `snapshot.restore` legt davor den geschützten Schnappschuss `auto:snapshot.restore` an (`preRestoreSnapshotId`). Das Ereignis der Operation nennt `metadata.protected_snapshot` und `protected_until`. Ein geschützter Schnappschuss hat `protected: true` und `expiresAt` (Standard 7 Tage nach Anlage, Node-Konfiguration `--protected-snapshot-grace`, mindestens 24 Stunden). Er lässt sich **nur mit `snapshot.delete` samt zweiter Signatur** löschen; nach `expiresAt` entfernt ihn nexusd selbst ohne Freigabe (stündliche Bereinigung, Ereignis `nexusd.snapshot.expired`, nur wenn das Protokoll schreibbar ist). Endgültig verloren ist damit nur, was durch `cell.purge` oder `snapshot.delete` mit zweiter Signatur fällt oder deren Frist überlebt.

**Ereignisprotokoll:** Eine Operation, die etwas ändert, wird abgelehnt (`backend.error`, Ereignis `critical`), solange das Protokoll nicht schreibbar ist (Datei nicht anfügbar oder weniger als 4 MiB frei). Lesende Operationen laufen weiter. Schlägt das Schreiben des Ereignisses nach der Operation fehl, antwortet nexusd mit `backend.error`, nie mit Erfolg ohne Nachweis (B-20).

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
| Freigabe-Ziele (Challenge) | `cell.purge` → Zellname · `snapshot.delete` → `<cell>/<id>` · `node.decommission` → `node` · `host.keys.rotate` → `node/add:<fp,…>;remove:<fp,…>` (Fingerabdrücke sortiert, je 32 Hex-Zeichen von SHA-256 über das DER des Schlüssels) · `mail.purge` → `<mailCell>/<domain>` (Papierkorb einer Domain) bzw. `<mailCell>/<domain>/<localPart>` (Postfach); `<mailCell>` ist `p-mail` (Plattformzelle), `domain` in der kleingeschriebenen ASCII-Form (Punycode), `localPart` kleingeschrieben |
| Mehrere Zellen mit zweiter Signatur | Löscht eine Aktion der Control Plane mehrere Zellen auf einmal (`purgeProject` mit mehreren Umgebungen), ist jede `cell.purge`-Anfrage einzeln gesichert: **eine Freigabe je Zelle**, Ziel = Zellname. nexusd kennt keine Sammelfreigabe; die Control Plane legt je Zelle eine Challenge an (`POST /auth/approval-challenge`, Ziel `{type: environment, id}`), die UI lässt den Menschen nacheinander signieren und sendet `approvals: [ApprovalAssertion]` (eine je Zelle), die Control Plane ordnet sie über das Ziel der Challenge zu und reicht jede unverändert an ihr `cell.purge` weiter. Plan: Schritt `plan.second_signature_per_cell` (`cells`), Fehler `403 approval.required` mit `params.cell`. |
| `signCount` | muss größer als der gemerkte Wert sein – außer beide sind 0 (Passkeys ohne Zähler) |
| Genehmiger | `origin` und `rpId` je Genehmiger in `approvers.json` (kein globaler Wert) |
| `GET /v1/events` | Antwort auf oberster Ebene `{ok, events, lastSeq, headHash}`; nur für Akteur `system:ingest` |
| Abgelehnte Signaturen | `401` ohne `event` in der Antwort; nexusd schreibt `denied`-Ereignisse ins lokale Log (höchstens 30/min) |
| Weitere Fehlercodes | `node.baseline_failed` (409), `node.isolated` (409; gesperrt: `cell.create|clone|import|release`, `build.run`), `snapshot.evidence_protected` (409), `cell.quarantined` (409 bei `cell.delete` einer Zelle in Quarantäne) |
| Soft-Delete | `cell.undelete` ist bis zum tatsächlichen Purge möglich, nicht nur bis `purgeAfter` |
| Store-Skripte (ADR-0018) | `store.script.run` trägt den Skriptinhalt im signierten Body (nexusd lädt nichts nach); Prüfsumme, Phase und Größen werden vor jeder Wirkung geprüft; Ausgabe ist geschwärzt (`secretKeys`) und auf 64 KiB je Strom gekürzt; `exitCode ≠ 0` ist ein Ergebnis, kein Fehler; `uninstall` legt zuerst einen geschützten Schnappschuss an; Ereignis-Metadaten enthalten nie `env` oder Skriptinhalt |
| Compose-Prüfung beim Deploy | prüft die Compose-Datei aus der Quelle (Git) bzw. der Katalog-Vorlage; zusätzlich gelten absolute `devices`-Pfade und `driver_opts.device` als `compose.no_host_mounts`; nicht sicher lesbares YAML (Anker, Aliase, Merge-Keys, Duplikate, Tabs) → `args.invalid`, nie „keine Verstöße“ |

### Standardseiten (Edge und Website-Zellen)

Mit nexusd werden **eingebaute Standardseiten** ausgeliefert (Quelle `components/default-pages`, gebaut von `scripts/build-default-pages.mjs`: eine Vorlage, je Seite und Sprache eine Datei, reines HTML mit eingebettetem CSS, ohne Skript und ohne externe Anfragen, unter 30 KB, hell/dunkel per `prefers-color-scheme`). Die Control Plane kann sie mit `edge.pages.set` durch gebrandete Fassungen ersetzen; ohne diesen Aufruf gelten die eingebauten Seiten mit der Marke „OpenNexus“.

| Seite | Wer liefert sie | Status | Weitere Kopfzeilen |
|---|---|---|---|
| `empty-site` | die **Website-Zelle** (`kind: website`, `static`, `php`, `php-legacy`) für `/` und Verzeichnisanfragen **ohne** `index.html`, `index.htm`, `index.php` | `200` | `X-Robots-Tag: noindex, nofollow`, `Cache-Control: no-store` |
| `not-connected` | der Edge für einen Host, der auf diesen Node zeigt, aber keine Route hat | `404` | `X-Robots-Tag`, `Cache-Control: no-store` |
| `service-stopped` | der Edge für eine Route mit `page: "service-stopped"` (Service pausiert oder gestoppt) | `503` | `Retry-After: 300` |
| `maintenance` | der Edge für eine Route mit `page: "maintenance"` | `503` | `Retry-After: 600` |
| `suspended` | der Edge für eine Route mit `page: "suspended"` (Abonnement gesperrt; neutral formuliert, nennt weder Grund noch Kunde) | `503` | `Retry-After: 3600` |
| `error-502` | der Edge, wenn der Upstream einer Route ausfällt (`502`, `503`, `504`); für `kind: app` **die einzige** Standardseite | `502` | `X-Robots-Tag`, `Cache-Control: no-store` |

- **Nie überschreiben:** Die Rückfallseite der Website-Zelle erscheint nur, wenn die Anfrage auf ein Verzeichnis (`…/`) zielt und dort keine Einstiegsdatei liegt. Vorhandene Dateien, vorhandene Einstiegsdateien und PHP-Skripte werden nie ersetzt; sobald der Inhaber eine `index.*` hochlädt, gilt sie sofort (kein Neustart, keine Konfigurationsänderung). Eine leere Website erhält **keine** Platzhalterdatei mehr.
- **Sprache:** nach `Accept-Language` (erste passende von `de`, `en`, `fr`, `es`; Rückfall `de`). `{{hostname}}` ersetzt der Edge bzw. die Website-Zelle je Anfrage durch den **HTML-maskierten** Host; in der Website-Zelle geschieht das über Caddys `templates` mit `{{.Req.Host | html}}`, jedes andere `{{` in der Seite wird vorher maskiert (kein Vorlagen-Aufruf aus gelieferten Texten). Die Seite nennt keine Pfade, Versionen, Kundennamen oder internen Adressen.
- **Platzhalter der Vorlage:** `{{hostname}}`, `{{panelUrl}}`, `{{productName}}`, `{{logo}}`, `{{brandCss}}`, `{{customText}}`. Die Control Plane setzt alle außer `{{hostname}}` ein, bevor sie die Seiten sendet; `panelUrl: null` entfernt den Block „Zum Panel“ (`<!--panel-->…<!--/panel-->`).
- **Ablage:** nexusd speichert die gesendeten Seiten auf dem Node (`edge-pages.json`) und schreibt `empty-site` bei jedem `workload.deploy` einer Website nach `/usr/share/opennexus/default-pages/` der Zelle (root, 0644, für das Projekt nur lesbar). Ohne gesendete Seiten rendert nexusd die eingebauten Seiten ohne Panel-Link.
- **Caddy (Incus-Backend):** Die Website-Zelle erhält ein Caddyfile mit `@noindex { path */; not file { try_files {path}index.html {path}index.htm {path}index.php } }` und einem `handle @noindex`, der `/empty-site.<sprache>.html` mit `templates` ausliefert; der Edge nutzt `handle_errors` für `502|503|504` und je Route-`page` einen eigenen Handler (Quelltext der Vorlagen: `internal/defaultpages/caddy.go`). **Incus-Umsetzung:** `edge.pages.set` (und die Bereitstellung des Edge) kopiert jede Seite außer `empty-site` in jeder Sprache fertig als Caddy-Vorlage nach `p-edge:/usr/share/opennexus/default-pages/<seite>.<sprache>.html` (root, 0644) und legt über die Admin-API die Fehlerroute des Servers `nexus` an (`errors.routes`: Status 502/503/504 → `error-502`, Sprache aus `Accept-Language` per `map`-Handler, Status 502); `route.set` mit `page` schreibt statt `reverse_proxy` eine Route mit `vars`/`map`/`rewrite`/`headers`/`templates`/`file_server` (Status und `Retry-After` aus der Seitenbeschreibung) und `route.list` zeigt sie mit `page` (der Port ist dort nicht bekannt, `0`). **Auf echtem Host ungetestet** (Admin-API-Mock); die JSON-Form folgt den dokumentierten Modulen.
- **Betreiber-Anpassung:** Die Control Plane hält Marke (Name, Akzentfarbe, bereinigtes Logo) und eigene Zusatztexte je Seite und Sprache (`GET|PUT /system/default-pages`) und sendet nach jeder Änderung (Job `default_pages.apply`) die fertigen Seiten an **alle** Nodes. Die Seiten tragen immer den Hinweis auf `{{productName}}`; der Akzent färbt nur Flächen (Schaltfläche, Ring), die Textfarbe darauf wird nach Kontrast (mindestens 4,5:1) gewählt.

## Plattform-Zellen und Hosting-Operationen (ADR-0014, ADR-0015)

Alle Operationen dieses Abschnitts sind **additiv**, typisiert, idempotent über `requestId`, ohne freien Text, der an eine Shell gelangen könnte (N4). Jede hat Schema und Zufallstest. Geheimnisse (`apiToken`, `tsigSecret`, `passwordHash`, `keyPem`, `tunnelToken`, `accountKeyPem`) stehen nur im signierten Body, werden in der Zelle bzw. in Dateien mit Modus 0600 abgelegt und **nie** in Antworten, Ereignissen (`metadata`), Logs oder Fehlermeldungen wiedergegeben (Schwärzung an der Quelle, Test im Build).

### Plattform-Zellen

Plattformdienste laufen in **Plattformzellen**, nicht auf dem Host. Namen: `p-edge`, `p-dns`, `p-mail`, `p-ssh` (Muster `^p-(edge|dns|mail|ssh)$`, je Node höchstens eine je Rolle; keine ULID, weil sie keiner Umgebung gehören). `cell.list` liefert sie mit zusätzlichem Feld `role` (`edge|dns|mail|ssh`, bei Projektzellen `null`); `cell.create/clone/import/delete/purge` und `workload.*` lehnen Plattformzellen ab (`platform.cell_protected`, 409), sie entstehen und ändern sich nur über `platform.cell.ensure`. Plattformzellen sind von Projektzellen netzwerkgetrennt; sie erreichen Projektzellen nur auf den freigegebenen Wegen (Edge zu Service-Port der Route).

| op | args | result |
|---|---|---|
| `platform.cell.ensure` | `{role:"edge"\|"dns"\|"mail"\|"ssh", version, image:{digest}, limits?:{cpu, memoryMB, diskGB}}` | `{cell, role, version, imageDigest, state, changed:bool, restarted:bool}` (legt die Zelle an oder bringt sie auf `version`; `image.digest` Pflicht und gegen den signierten Store-Eintrag geprüft: `platform.image_unpinned` (400), `platform.image_unverified` (400); Update ersetzt die Zelle **neben** der alten und schaltet erst nach `host`-seitiger Gesundheitsprüfung um (Rückfall wie N10); Daten liegen in einem eigenen Volume und überleben das Update) |
| `platform.cell.status` | `{role?}` | `{cells:[{cell, role, version, state, health, restarts, startedAt}]}` (lesend) |
| `node.ports.set` | `{forwards:[{role:"edge"\|"dns"\|"mail"\|"ssh", proto:"tcp"\|"udp", hostPort, cellPort, from?:[cidr]}]}` | `{forwards, appliedAt}` (setzt die **gesamte** Liste, ersetzt die alte; nur Plattformrollen, nur die Paare der Tabelle unten, sonst `ports.forbidden` (400); alles andere bleibt zu) |

**Erlaubte Portweiterleitungen** (Host-Port → Zellen-Port; `hostPort` darf abweichen nur, wo „frei“ steht):

| Rolle | Ports (proto) | Hinweis |
|---|---|---|
| `edge` | 80, 443 (tcp), 443 (udp, HTTP/3) | entfällt im Modus Tunnel (dann nur loopback für `cloudflared`) |
| `dns` | 53 (tcp, udp) | nur wenn der Node die Nameserver-Adresse trägt; Zonenübertragung (AXFR) nur an konfigurierte Sekundäre (`dns.secondary.set`) |
| `mail` | **25 (tcp)** eingehend, 465, 587, 993 (tcp) | 25 **nur** zu `p-mail`; 110/143/995 (unverschlüsselt/POP3) nie |
| `ssh` | `hostPort` frei (Standard 2222) → 22 (tcp) | das Host-System hat kein SSH (`ssh.absent` der Basisprüfung gilt für den Host; der Gateway läuft in `p-ssh`) |

**Umsetzung auf Incus (`node.ports.set`, Q21):** nexusd besitzt eine zweite nftables-Tabelle `inet opennexus_ports` (neben `inet opennexus` der Zellen) und lädt sie über die `hostexec`-Positivliste (`nft -c -f -`, dann `nft -f -`, Skript nur aus getypten Werten). Sie enthält je Weiterleitung **eine DNAT-Regel** im `prerouting`-Haken: Pakete, die weder aus der Zellenbrücke noch von `lo` kommen, an `<Host>:<hostPort>` (optional nur von den IPv4-Netzen aus `from`) gehen als `<Adresse der Plattformzelle>:<cellPort>` weiter und tragen die Conntrack-Marke `0x6f6e`. Die Tabelle `inet opennexus_host` des Host-Setups (`policy drop` im Eingang) bleibt unberührt: weitergeleitete Pakete erreichen den Eingangshaken des Hosts nie, es öffnet sich also genau, was in der Liste steht (ein Proxy-Gerät mit lauschendem Socket bräuchte eine Annahmeregel in der Host-Tabelle, die nexusd nicht schreiben darf; ein Proxy auf `:53` scheitert zudem am dnsmasq der Brücke). Die Weiterleitungstabelle der Zellen (`inet opennexus`) lässt neue Verbindungen in die Brücke **nur** mit dieser Marke zu (nach den Quarantäneregeln; eine Zelle kann die Marke nicht setzen). Die Plattformzelle sieht die echte Client-Adresse (Edge-WAF, Einbruchsabwehr, Mail-Reputation). Nur IPv4 (das Zellennetz hat kein IPv6); `from` nimmt nur IPv4-CIDRs. Zusätzlich zur Tabelle der Pfade lehnt `ports.forbidden` für `ssh` Host-Ports unter 1024, 7700–7799 (nexusd, Entwicklungsstack), 18000–18999 (Tunnel-Ursprung), 20241 und 5173 ab, weil das DNAT auch Verbindungen zu eigenen Diensten des Hosts auf diesem Port abfangen würde. Die Liste liegt in `<state-dir>/ports.json` (Prüfung beim Laden wie bei einem neuen Aufruf) und wird beim Start von nexusd wieder geladen; die Regeldatei liegt daneben (`nft-opennexus-ports.nft`). Eine leere Liste lädt eine leere Tabelle (alles zu). **Mock- und Fake-getestet, auf echtem Host ungetestet** (offen: DNAT von außen, Marke in der Weiterleitungstabelle, UDP/443, Verhalten nach Neustart).

**Ausgangsregeln, konsistent mit „Ausgangssperre“:** Port 25 **ausgehend** ist für **alle** Zellen gesperrt, **außer** `p-mail` (Ausgang zu beliebigen Zielen, Zustellung); bei `relay.mode: smarthost` (Port 587/465) darf `p-mail` zusätzlich nur den Smarthost erreichen. `p-mail` darf sonst nur DNS, die ACME-/Spiegelziele und die Replikation (WireGuard-Peer) erreichen. `cell.egress.set` verhält sich für Projektzellen unverändert; ein Eintrag mit Port 25 bleibt `egress.port25_forbidden`. Die Regel gilt unabhängig von der Control Plane (nftables auf dem Node); ein Test pro Rolle belegt „25 aus Projektzelle: gesperrt, aus `p-mail`: erlaubt, ein: nur zu `p-mail`“.

### Edge (Caddy in `p-edge`)

Caddy wird über seine **Admin-API** (Unix-Socket innerhalb der Zelle) mit einer von nexusd aus typisierten Argumenten erzeugten JSON-Konfiguration gesteuert; kein Caddyfile aus freiem Text.

| op | args | result |
|---|---|---|
| `edge.route.set` | `{host, cell, service, port, tls:{issuer:"letsencrypt"\|"letsencrypt-staging"\|"custom"\|"cloudflare-origin"\|"none", challenge:"http-01"\|"dns-01"\|null, wildcard:bool}}` | `Route` mit `tls` (`pending`\|`active`\|`failed`) |
| `edge.cert.status` | `{host?}` | `{certs:[{host, issuer, challenge, status:"pending"\|"issued"\|"renewing"\|"failed"\|"expired", notBefore, notAfter, lastError:{code, detail}\|null}]}` (lesend; `lastError.code` aus: `acme.dns_not_pointing`, `acme.rate_limited`, `acme.caa_forbids`, `acme.dns01_failed`, `acme.unauthorized`, `acme.unreachable`, `acme.other`) |
| `edge.cert.renew` | `{host}` | `{status}` (stößt Ausstellung an; Ratenbegrenzung des Ausstellers wird vorab geprüft) |
| `edge.cert.custom.set` | `{host, certPem, keyPem, issuer:"custom"\|"cloudflare-origin"}` | `{notAfter}` (prüft Schlüssel-Zertifikat-Paar, Hostname, Ablauf; Schlüssel nur in der Zelle) |
| `edge.cert.delete` | `{host}` | `{}` |
| `edge.acme.set` | `{email, staging:bool, accountKeyPem?, dns01:{provider:"cloudflare"\|"pdns"\|null, apiToken?}, renewBeforeDays}` | `{accountKeyFingerprint}` (ACME-Konto; **gemeinsamer Konto-Schlüssel** aller Nodes, DNS-01-Anbieter für Platzhalter und Hosts hinter dem Tunnel; PowerDNS-Anbieter nutzt den lokalen HTTP-API-Schlüssel der Zelle `p-dns`) |
| `edge.pages.set` | `{pages:{"<seite>.<sprache>":{html, sha256}}, branding:{productName, accent:"#rrggbb"\|null, logoSvg:string\|null}, panelUrl:"https://…"\|null}` | `{pages, bytes, appliedAt}` (setzt die **gesamte** Menge der Standardseiten des Nodes, ersetzt die alte; `{}` = nur die eingebauten Seiten, siehe „Standardseiten“; `seite` ∈ `empty-site`, `not-connected`, `service-stopped`, `maintenance`, `suspended`, `error-502`, `sprache` ∈ `de`, `en`, `fr`, `es`; je Seite höchstens 64 KiB, `sha256` über den UTF-8-Text, kein `<script>`, `<iframe>`, Ereignis-Attribut oder `javascript:` (`args.invalid`); `logoSvg` höchstens 16 KiB, reines `<svg>` ohne Skript, `foreignObject`, Bilder, Verweise, Animation oder externe Adressen; `productName` 1–60 Zeichen ohne Markup; ändert den Node, ist also nicht „nur lesend“) |

`route.set` bleibt gültig und ist gleich `edge.route.set` mit `tls:{issuer:"letsencrypt", challenge:null, wildcard:false}` (Challenge automatisch). `route.delete`/`route.list` unverändert. `issuer: "none"` (nur Tunnel-Modus: TLS endet bei Cloudflare, Cloudflare ↔ Edge intern über Loopback/HTTP). `challenge: "http-01"` ohne öffentlichen Port 80 liefert `route.challenge_unavailable` (400).

**Server-Domains (ADR-0019): keine neue Operation.** Das Platzhalter-Zertifikat `*.<domain>` reserviert die Control Plane mit `edge.route.set {host:"*.<domain>", cell:"p-edge", service:"-", port:0, tls:{issuer:"letsencrypt", challenge:"dns-01", wildcard:true}}` (`service:"-"`/`port:0` = nur Zertifikat, keine Route; der Edge legt sie nicht als Route an) und liest den Stand mit `edge.cert.status {host:"*.<domain>"}`; `edge.cert.delete` entfernt es beim Trennen. Der Platzhalter-Eintrag geht über den DNS-Anbieter (API) oder `dns.record.set`. Temporäre Adressen sind gewöhnliche `route.set`/`route.delete` je Hostname; der Edge bedient jeden Host, auf den ein geladenes Platzhalter-Zertifikat passt, damit (kein Zertifikat je Name). Der DNS-01-Anbieter dafür kommt aus `edge.acme.set`.

**Incus-Umsetzung (Q5, Mock-getestet, auf echtem Host ungetestet; Einzelheiten in [docs/platform/edge.md](../docs/platform/edge.md)):** Caddy ist das gebaute Binary aus `components/edge-caddy` (nexusd: `--edge-caddy-binary` mit signiertem Eintrag; ohne es Debians Caddy ohne WAF und DNS-01). `edge.acme.set` speichert Token und Konto-Schlüssel nur in nexusds Zustand (0600) und in einer Umgebungsdatei der Zelle; die Caddy-Konfiguration trägt Platzhalter. Fehlercodes: `acme.not_configured` (409, vor `edge.acme.set`), `acme.rate_limited` (409, `edge.cert.renew` bei gemeldeter Ratenbegrenzung), `route.challenge_unavailable` (400), `platform.image_unverified` (400, Binary passt nicht zum signierten Eintrag). `edge.cert.custom.set` ist nicht umgesetzt (`backend.error`); `edge.acme.set {dns01.provider:"pdns"}` ebenso (kein PowerDNS-Modul im Build); `edge.cert.status` ist nur lesend. `waf.config.set` auf Incus gibt statt eines Probelaufs mit Beispielanfragen die Warnung `waf.dryrun_unavailable`, bei abweichender `crsVersion` `waf.crs_version_pinned` und für nicht darstellbare Ausnahmen `waf.exclusion_unsupported`. WAF-Treffer erscheinen als Ereignis `nexusd.waf.event` (Host, Methode, Pfad ohne Query, Client, Status, Aktion, Regel-IDs mit fester Meldung; nie Body, Query, Cookies oder Treffer-Daten).

### DNS (PowerDNS in `p-dns`)

nexusd spricht die **PowerDNS-HTTP-API** der Zelle (nur Loopback in der Zelle, API-Schlüssel von nexusd erzeugt und nie ausgegeben). Zonen und Einträge sind **Soll-Zustand der Control Plane**; nexusd schreibt nur.

| op | args | result |
|---|---|---|
| `dns.zone.set` | `{zone:hostname, kind:"primary"\|"secondary", nameservers:[hostname], soaContact:hostname, defaultTtl, dnssec:bool, masters?:[ip], notify?:[ip], tsigKey?:name}` | `{zone, serial, dnssec:{status:"off"\|"active", dsRecords:[{keyTag, algorithm, digestType, digest}]}}` (idempotent; `kind: secondary` zieht per AXFR von `masters`, nur mit `tsigKey`) |
| `dns.zone.delete` | `{zone}` | `{}` (**zerstörend**, zählt zur Ratenbegrenzung; der Soll-Zustand liegt in der Control Plane, daher ohne zweite Signatur) |
| `dns.zone.status` | `{zone?}` | `{zones:[{zone, kind, serial, dnssec, lastNotifyAt, lastTransferAt, lagSeconds\|null}]}` (lesend, für Abgleich und `dns.sync_lag`) |
| `dns.record.set` | `{zone, rrsets:[{name, type:"A"\|"AAAA"\|"CNAME"\|"MX"\|"TXT"\|"SRV"\|"CAA"\|"NS", ttl, records:[string]}]}` (höchstens 100 RRsets, ersetzt je `name`+`type` den ganzen RRset) | `{zone, serial}` |
| `dns.record.delete` | `{zone, rrsets:[{name, type}]}` | `{zone, serial}` (zerstörend, Ratenbegrenzung; SOA und die NS am Apex sind nicht löschbar: `dns.record_invalid`) |
| `dns.secondary.set` | `{tsigKeyName, tsigSecret (Base64, write-only), algorithm:"hmac-sha256", allowAxfrFrom:[cidr], notifyTo:[ip]}` | `{tsigKeyName, appliedAt}` (Node-weit: Primär erlaubt AXFR nur mit TSIG und nur von den Adressen der Sekundären (WireGuard); Sekundär hinterlegt den Schlüssel; Schlüsselwechsel ersetzt ihn atomar) |

Inhaltsprüfung je Typ in nexusd (Hostnamen ohne Schlusspunkt, IPs, TXT in Teilen ≤ 255 Byte, CAA-Format, SRV-Felder); sonst `dns.record_invalid` (400, `params.rrset`). Fehlerzonen: `dns.zone_not_found` (404), `dns.zone_exists` (409). Reload ist nicht nötig (HTTP-API). **Umsetzung (Q8):** DNSSEC (Schlüssel anlegen/löschen, DS-Einträge) läuft ebenfalls über die HTTP-API (`cryptokeys`), nexusd ruft dafür kein `pdnsutil` auf; die Einträge der Tabelle „Erlaubte Befehle“ für `p-dns` bleiben ungenutzt. Festgelegte Grenzen: `ttl`/`defaultTtl` 30–86400, höchstens 50 Einträge je RRset, `name` ist der volle Name in der Zone (Kleinbuchstaben, ohne Schlusspunkt, `*` nur als erstes Label, `_`-Labels erlaubt), Ziele von CNAME/NS/MX/SRV mit oder ohne Schlusspunkt (gespeichert mit), CNAME einzeln und nie am Apex, `allowAxfrFrom` mindestens /16 (IPv4) bzw. /48 (IPv6) ohne Hostbits, `tsigSecret` 16–128 Byte. `dns.zone.set` ist idempotent (unveränderter Aufruf ändert die Seriennummer nicht), `dns.record.set`/`delete` schreiben nur tatsächlich geänderte RRsets. Einträge einer Sekundärzone: `dns.record_invalid`; eine Sekundärzone mit unbekanntem `tsigKey`: `args.invalid` (erst `dns.secondary.set`). PowerDNS meldet keine Zeitpunkte: `lastNotifyAt` (von nexusd gesendet) und `lastTransferAt` (Seriennummer hat sich geändert) merkt sich nexusd im Speicher, `lagSeconds` ist `null`.

### Mail (Postfix, Dovecot, Rspamd in `p-mail`)

Konfigurationsdateien (Postfix-Maps, Dovecot-Benutzerdatei, Sieve, Rspamd-Einstellungen) erzeugt nexusd aus **festen Vorlagen** mit typisierten, geprüften Werten (Lokalteil `^[a-z0-9]([a-z0-9._+-]{0,62}[a-z0-9])?$`, Domains als Hostnamen, Zahlen im Bereich); es gibt keinen Weg, freien Text in eine Konfiguration zu schreiben. Texte der Abwesenheitsnotiz sind Daten und werden in die Sieve-Vorlage maskiert eingesetzt (Länge begrenzt).

| op | args | result |
|---|---|---|
| `mail.domain.set` | `{domain, dkim:{selector, generate:bool}, catchAll:address\|null, maxMessageMB, relay:{mode:"direct"\|"smarthost", host?, port?, username?, password?}, spam:{level:"relaxed"\|"balanced"\|"strict"\|"custom", score?:number, action:"mark"\|"junk_folder"\|"reject", allowList:[…], blockList:[…], virusScan:bool}, sendLimitPerHour, dmarcReports:bool, greylisting:bool, antivirus:{enabled, action:"reject"\|"quarantine"\|"tag"}, quarantineRetentionDays}` | `{domain, dkim:{selector, publicKey, dnsName, dnsValue}}` (**privater DKIM-Schlüssel entsteht in der Zelle** (`rspamadm dkim_keygen`) und verlässt sie nie; bei Replikation wandert er direkt zwischen den nexusd-Instanzen) |
| `mail.domain.delete` | `{domain}` | `{state:"pending_deletion", purgeAfter}` (**zerstörend**: Annahme und Versand stoppen, Postfachdaten bleiben im Papierkorb-Dataset der Zelle) |
| `mail.mailbox.set` | `{domain, localPart, passwordHash?:string, quotaMB, enabled:bool, sendLimitPerHour\|null, displayName?, forward?:[address], forwardKeepCopy?:bool, autoresponder?:{enabled, subject, body, from?, until?}}` | `{address, usedMB, state}` (`passwordHash` im Dovecot-Format `{ARGON2ID}$…`; fehlt er, bleibt das Passwort unverändert; **nexusd erhält nie ein Klartextpasswort und loggt den Hash nie**: `mail.password_hash_invalid` (400) bei fremdem Schema; Konten ohne Hash können sich nicht anmelden) |
| `mail.mailbox.delete` | `{domain, localPart}` | `{state:"pending_deletion", purgeAfter}` (zerstörend; Maildir wird in den Papierkorb verschoben) |
| `mail.purge` | `{domain, localPart?}` | `{purged}` (**2. Signatur**, zerstörend; löscht Papierkorb einer Domain oder eines Postfachs endgültig, erst nach `purgeAfter`, sonst `mail.grace_period_active` (409); Freigabe-Ziel `<mailCell>/<domain>` bzw. `<mailCell>/<domain>/<localPart>`, siehe „Klarstellungen“) |
| `mail.alias.set` | `{domain, source:localPart\|"*", destinations:[address], keepCopy:bool}` | `{address}` |
| `mail.alias.delete` | `{domain, source}` | `{}` |
| `mail.dkim.rotate` | `{domain, selector}` | `{selector, publicKey, dnsName, dnsValue}` (neuer Schlüssel; **alter Selektor bleibt aktiv**, bis die Control Plane `mail.domain.set` mit dem neuen `selector` schickt; kein automatisches Umschalten) |
| `mail.queue.status` | `{}` | `{active, deferred, oldestAgeSeconds, topDeferReasons:[{reason, count}], replication:{role, status, lagSeconds\|null}}` (lesend, Zahlen und Kurzcodes, nie Adressen oder Inhalte) |
| `mail.selftest` | `{hostname}` | `{checks:[{id, ok, detail}]}` (`smtp_listening`, `submission`, `imaps`, `tls_valid`, `rspamd`, `outbound25`; Ausgangstest verbindet nur zu einer festen, in nexusd eingebauten Liste öffentlicher Test-MX) |
| `mail.cert.sync` | `{hostname}` | `{notAfter}` (kopiert Zertifikat und Schlüssel des Mail-Hostnamens **innerhalb des Nodes** aus dem Caddy-Speicher von `p-edge` in `p-mail` und lädt Postfix/Dovecot neu; der Schlüssel läuft nie über die Control Plane) |
| `mail.replication.set` | `{role:"none"\|"primary"\|"standby", peer:{address, nodeKey}\|null, domains:[domain]}` | `{role, status}` (Dovecot-Replikation `dsync` über WireGuard, TLS; DKIM-Schlüssel der `domains` werden zum Standby übertragen; `standby` nimmt keine Mail an und versendet nicht; `peer.nodeKey` = gepinnter Ed25519-Schlüssel des Partners) |
| `mail.queue.list` | `{status:"all"\|"active"\|"deferred"\|"held", limit, offset}` | `{total, messages:[{id, from, to:[address], sizeBytes, queuedAt, status, reason\|null, attempts}]}` (lesend, `postqueue -j`; **kein Betreff, kein Inhalt**; `reason` ist ein Kurzcode, nie der Freitext des Partnerservers; höchstens 200 je Aufruf) |
| `mail.queue.action` | `{action:"retry"\|"hold"\|"release"\|"delete"\|"flush", ids:[queueId]}` | `{affected}` (`postqueue -i`, `postsuper -h/-H/-d`, `postqueue -f`; `ids` höchstens 100 und je `^[A-Za-z0-9]{6,30}$`; `flush` ohne `ids`; die Control Plane verlangt für `delete` und `flush` die Bestätigung des Plans) |
| `mail.quarantine.list` | `{domain, reason:"all"\|"spam"\|"virus", limit, offset}` | `{total, retentionDays, items:[{id, from, to, subject\|null, reason, score\|null, virusName\|null, receivedAt}]}` (lesend; Betreff auf 120 Zeichen gekürzt, bei Viren leer; Inhalt nie) |
| `mail.quarantine.release` | `{domain, id}` | `{released:bool}` (stellt die Nachricht dem Empfänger zu, `rspamc`-Neueinlieferung ohne erneute Prüfung; `mail.quarantine_not_found` (404)) |
| `mail.quarantine.delete` | `{domain, id}` | `{}` (zerstörend, nur diese Nachricht) |
| `mail.spam.stats` | `{domain\|null, days}` | `{days:[{date, ham, spam, virus}]}` (lesend, Zähler aus Rspamd-Statistik; `domain: null` = alle Domains der Zelle; `days` 1 bis 90) |
| `mail.webmail.set` | `{enabled:bool, hostname\|null, calendar:bool, contacts:bool, productName, logoUrl\|null}` | `{state:"off"\|"online", version, hostname}` (Webmail-Dienste in `p-mail`, ADR-0020: Roundcube (festgeschriebene Version, Image-Digest aus `platform.cell.ensure`), Radicale für CalDAV/CardDAV, `nexus_sso`-Plugin; Konfiguration aus festen Vorlagen, `productName` 1 bis 40 Zeichen ohne Steuerzeichen, `logoUrl` nur `https`; **Roundcube und Radicale laufen nie in Kundenzellen**; die Edge leitet `hostname` an `p-mail` weiter) |
| `mail.webmail.login.set` | `{tokenHash, address, expiresInSeconds}` | `{}` (hinterlegt den **SHA-256 (Hex) eines Einmal-Tokens** für das `nexus_sso`-Plugin; `expiresInSeconds` 30 bis 300; das Plugin löst ihn genau einmal ein und meldet per Dovecot-Master-Benutzer an, **das Postfach-Passwort kommt nie vor**; der Master-Schlüssel liegt nur in der Zelle; abgelaufene Einträge räumt nexusd auf; `mail.mailbox_not_found` (404)) |

### Ingress (`cloudflared`)

| op | args | result |
|---|---|---|
| `ingress.tunnel.set` | `{enabled:bool, tunnelToken?, originUrl:"http://127.0.0.1:<port>"}` | `{enabled, state:"connected"\|"connecting"\|"stopped"\|"error", connections, version}` (schreibt `/etc/cloudflared/token` (0600) und die Ursprungsadresse; ferngesteuerter Tunnel: Hostnamen veröffentlicht die Control Plane über die Cloudflare-API, **nicht** nexusd; Start/Stopp von `cloudflared.service` über die systemd-D-Bus-Schnittstelle mit fester Einheit, kein Prozessaufruf; Token wird nie zurückgegeben) |
| `ingress.tunnel.status` | `{}` | `{state, connections, version, lastConnectedAt}` (lesend) |

`originUrl` darf nur auf Loopback (`127.0.0.1`/`::1`) zeigen und nur auf einen Port **18000–18999** (`ingress.origin_forbidden`, 400); die Host-Firewall lässt den Benutzer `cloudflared` auf Loopback genau diesen Bereich, seinen Metrik-Port und DNS erreichen (B-12, B-26); `tunnelToken` hat das Muster `^[A-Za-z0-9_=-]{20,2048}$`.

### Laufzeiten und Pakete (in Projektzellen)

| op | args | result |
|---|---|---|
| `runtime.install` | `{cell, service, kind:"php"\|"node", version, settings}` | `{kind, version, storeDigest, restarted:bool}` (hängt die Laufzeit aus dem Node-Store (`/store/<prüfsumme>`, nur lesend, Begleitdokument 5.2) in die Zelle ein und wendet Einstellungen an) |
| `php.config.set` | `{cell, service, version:"8.1"\|…\|"8.5", ini:{<schluessel>:<zeichenkette>}, fpm:{pm:"dynamic"\|"ondemand"\|"static", maxChildren, maxRequests}, extensions:[…], disableFunctions:[…]}` | `{version (genaue Patchversion, z. B. "8.3.28"), handler:"php-fpm", validated:bool, reload:"graceful", appliedAt}` (schreibt Pool-Datei und ini-Drop-in des Dienstes aus typisierten Werten, prüft mit festem `php-fpm<ver> -t` und lädt **nur bei bestandener Prüfung** sanft nach (`systemctl reload`); eine fehlgeschlagene Prüfung lässt die vorige Konfiguration aktiv. Nur `website` mit Laufzeit `php`/`php-legacy`, sonst `op.invalid`) |
| `package.resolve` | `{cell, service, source:"npm"\|"apt", name, version\|null, snapshot?}` | `{resolved:{name, version, integrity\|sha256, license}, tree:[{name, version, integrity\|sha256, license, hasInstallScript:bool}], totalBytes}` (**nur lesend**: npm `install --package-lock-only --ignore-scripts` in einem leeren Arbeitsverzeichnis, apt `install --simulate`; führt keinen Paketcode aus und legt nichts im Service ab) |
| `package.install` | `{cell, service, source:"npm"\|"apt", name, version, integrity (npm: sha512-…) \| sha256 (apt), snapshot? (apt, Pflicht), allowScripts:bool, dev?:bool}` | `{resolved:[{name, version, integrity}], scriptsSkipped:[name], installedAt}` |
| `package.remove` | `{cell, service, source, name}` | `{removed:[name]}` (zerstörend; nur für deaktivierte Pakete zulässig: `package.not_deactivated` (409)) |
| `package.list` | `{cell, service, source?}` | `{packages:[{source, name, version, integrity\|sha256, enabled, scriptsAllowed}]}` (lesend) |

`php.config.set`: Die ini-Schlüssel stammen aus einer **festen Allowlist** (`memory_limit`, `upload_max_filesize`, `post_max_size`, `max_execution_time`, `max_input_vars`, `max_input_time`, `max_file_uploads`, `display_errors`, `log_errors`, `error_reporting`, `date.timezone`, `opcache.enable`, `opcache.validate_timestamps`, `opcache.memory_consumption`, `session.gc_maxlifetime`, `session.cookie_samesite`, `session.use_strict_mode`, `allow_url_fopen`, `short_open_tag`, `default_charset`, `realpath_cache_size`, `realpath_cache_ttl`, `output_buffering`, `zlib.output_compression`); Werte werden je Schlüssel geprüft (Größen `^[0-9]{1,5}M$`, Zahlenbereiche, Wahrheitswerte `"0"`/`"1"`), Zeilenumbrüche und alles andere sind `args.invalid`. **Nie angeboten:** `php-cgi` (Klasse CVE-2024-4577: Argument-Einschleusung über CGI; nur php-fpm und FrankenPHP), freie ini-Zeilen, `open_basedir` (fest auf das Web-Wurzelverzeichnis der Umgebung) und `disable_functions` als ini-Wert (eigene Liste `disableFunctions`; die Basisliste der Plattform kommt immer dazu). Der Aufruf ist idempotent (gleiche Werte → gleiche Dateien); Versionswechsel innerhalb der Nebenversion ziehen den neuesten Patchstand aus dem Node-Store (`runtime.install` zuvor).

`runtime.install` und `package.*` sind **Zellen-Operationen**: sie wirken nur im Dataset und Dateisystem der angegebenen Zelle. Es gibt keine Operation, die `apt`/`npm` auf dem Host oder in einer Plattformzelle ausführt (`platform.cell_protected`). Regeln:

- **npm:** immer `--ignore-scripts`; mit Lockfile (`npm ci` bzw. `pnpm install --frozen-lockfile`, `yarn install --frozen-lockfile`) beim Deploy; `integrity` muss zur Registry-Antwort **und** zur Lockfile-Zeile passen (`package.integrity_mismatch`, 409). `allowScripts: true` führt anschließend `npm rebuild <name>` **ohne Netz** aus (Ausgangssperre `strict` mit leerer Liste für die Dauer). Pakete kommen aus dem **Node-Spiegel** (`registry` ist fest die Spiegeladresse aus nexusd-Konfiguration, kein Argument; die Zelle erreicht für die Dauer der Installation nur diesen Spiegel).
- **apt:** nur in Projektzellen, nur aus dem **Snapshot** (`snapshot` Pflicht, `package.snapshot_unknown` (400), wenn nicht gespiegelt); nexusd schreibt `/etc/apt/sources.list.d/nexus-snapshot.sources` aus typisierten Werten (`Signed-By` auf den fest hinterlegten Archiv-Schlüsselring, `check-valid-until` aus), `apt-get` läuft mit `AllowUnauthenticated=false` und ohne Empfehlungen; `sha256` des Pakets wird gegen den Snapshot-Index geprüft. `Pin-Priority` erlaubt nur dieses Paket und seine Abhängigkeiten.
- **Maintainer-Skripte** (apt) laufen in der Zelle als root der **Zelle** (nicht des Hosts) mit Ausgangssperre `strict`; die Zelle ist die Isolationsgrenze (ADR-0002).
- Befehle in `settings` bei `node`: `installCommand`, `buildCommand`, `startCommand` kommen als **Argumentlisten** an (`["npm","ci"]`), nie als Zeichenkette; das erste Element muss in `{node, npm, npx, pnpm, yarn}` liegen, jedes Argument erfüllt `^[A-Za-z0-9._:/@=,+-]{1,200}$`, sonst `runtime.command_invalid` (400). Die Control Plane zerlegt Eingaben nach einer strengen Grammatik (Leerzeichen trennen, keine Anführungszeichen, keine Operatoren).
- `workload.deploy` wird additiv erweitert: `kind: app` mit `runtime: "node"` und Feld `node:{version, packageManager, installCommand:[…], buildCommand:[…]\|null, startCommand:[…], requireLockfile:bool, workingDirectory, nodeEnv}`; `kind: website` mit `runtime: "php"\|"php-legacy"` und Feld `php:{version, engine, workerMode, settings:{memoryLimit, uploadMaxFilesize, postMaxSize, maxExecutionTime, maxInputVars, opcache:{enabled, validateTimestamps}}, extensions:[…]}`. Nicht passende Felder müssen `null` sein bzw. fehlen (`op.invalid`). `php` wird **streng** wie `php.config.set` geprüft: `version` 8.1–8.5, `engine` ∈ `frankenphp`, `php-fpm`, `apache-fpm`, `workerMode` nur mit `frankenphp`, die Werte aus `settings` mit denselben Mustern und Bereichen wie die ini-Schlüssel (`memory_limit`, `upload_max_filesize`, `post_max_size` als `^[0-9]{1,5}M$`, `max_execution_time` 1–600, `max_input_vars` 100–100000, `opcache.enable`, `opcache.validate_timestamps`; sonst `args.invalid`), unbekannte Felder `op.invalid`. Das Incus-Backend schreibt die Werte als `php_admin_value[…]` in den FPM-Pool der Zelle (feste Schlüssel, keine freien Zeilen; sie bleiben bei `workload.restart` mit `env` erhalten), installiert Erweiterungen außerhalb des Grundsatzes als Debian-Pakete (`bcmath`, `pgsql`/`pdo_pgsql`, `redis`, `imagick`, `apcu`) und liefert `runtime.version_unavailable` (404), wenn die Zelle die gewünschte Nebenversion nicht hat (Debian 13: 8.4). Die Engine `frankenphp` wird im Incus-Backend vorerst von php-fpm bedient, `workerMode` ist dort `backend.error`; `node` wird akzeptiert (Befehle als Argumentlisten, `runtime: "node"`), das Incus-Backend führt Node-Apps aber noch nur mit `runtime: "auto"` aus (`backend.error` für `runtime: "node"`). Erweiterungen müssen in der Allowlist des Store-Eintrags der Laufzeit liegen (`runtime.extension_forbidden`, 400). EOL-Versionen: `runtime.version_eol` für neue Zellen; `runtime.version_unavailable` (404), wenn sie nicht im Node-Store liegt.

### Dateien (Dateimanager, ohne Shell)

Alle `files.*` wirken **in der Zelle** über die Incus-Datei-API (kein Prozessaufruf, kein Shell); `root` ist das Web-/App-Wurzelverzeichnis des Services bzw. der Umgebung, das nexusd aus Zelle und Service **selbst** ableitet (kein Argument). Pfadregeln, von nexusd unabhängig von der Control Plane durchgesetzt: relativ zu `root`, normalisiert, höchstens 1024 Zeichen, kein `..`, kein NUL, keine Steuerzeichen; **Symlinks werden in der Zelle aufgelöst** (`realpath`) und der aufgelöste Pfad muss unter `root` liegen (`files.path_invalid`, 400); die Sperrliste gilt für den **angefragten und den aufgelösten** Pfad (ein Link auf `.releases` oder `.git/config` öffnet nichts, B-23). Das Auflösen und das Öffnen sind **nicht atomar** (die Incus-Datei-API kennt kein `RESOLVE_BENEATH`; ein Prozess der Zelle kann den Pfad dazwischen austauschen): die Zelle ist die Sicherheitsgrenze, der Fehlerfall bleibt in ihr (nexusd liest oder schreibt als root der Zelle eine Datei der Zelle, kein Weg auf den Host). Ein fester Helfer in der Zelle mit `openat2(RESOLVE_BENEATH)` ist nicht gebaut; versteckte Systempfade sind verboten (`files.path_denied`, 403: u. a. `/.nexus/**`, `.git/config`, die Umgebungsdatei des Services, Pfade außerhalb von `root`). Größen sind begrenzt.

| op | args | result |
|---|---|---|
| `files.list` | `{cell, service\|null, path, limit (1–1000)}` | `{entries:[{name, type:"file"\|"dir"\|"symlink", size, mtime, mode, owner, linkTarget\|null}], truncated}` |
| `files.stat` | `{cell, service\|null, path}` | `{type, size, mtime, mode, owner}` |
| `files.read` | `{cell, service\|null, path, maxBytes (≤ 5 242 880)}` | `{content (UTF-8)\|null, binary:bool, size, mtime}` (Binär oder zu groß: `content: null`; Ausgabe über `files.download.prepare`) |
| `files.write` | `{cell, service\|null, path, content, expectedMtime\|null, mode?, overwrite:bool}` | `{mtime, size}` (`content` ≤ 5 MiB; schreibt atomar (temporäre Datei + Umbenennen im selben Verzeichnis); weicht `mtime` von `expectedMtime` ab: `files.conflict` (409) mit aktueller `mtime`; `expectedMtime: null` und Datei existiert: `files.exists` (409); Modus ohne setuid/setgid) |
| `files.move` | `{cell, service\|null, from:[path], to, overwrite:bool}` | `{moved}` |
| `files.copy` | `{cell, service\|null, from:[path], to, overwrite:bool, recursive:bool}` | `{copied, bytes}` |
| `files.delete` | `{cell, service\|null, paths:[path], recursive:bool}` | `{deleted, bytes}` (zerstörend, zählt zur Ratenbegrenzung; `root` selbst nie: `files.path_denied`) |
| `files.mkdir` | `{cell, service\|null, path, parents:bool}` | `{}` |
| `files.chmod` | `{cell, service\|null, paths:[path], mode:"0644", recursive:bool}` | `{changed}` (Modus `^0?[0-7]{3}$`, ohne setuid/setgid/sticky: `files.mode_invalid`) |
| `files.extract` | `{cell, service\|null, archive:path, target:path, format:"zip"\|"tar"\|"tar.gz", limits:{maxBytes, maxFiles}}` | `{files, bytes}` (**Zip-Slip-Schutz:** jeder Eintragspfad wird vor dem Schreiben gegen `target` geprüft; absolute Pfade, `..`, Symlinks und Hardlinks aus dem Archiv heraus, Geräte-Dateien und überschreitende Grenzen (Zip-Bombe: Größe, Anzahl, Verschachtelung) brechen ab, vorher Geschriebenes bleibt erhalten und wird gemeldet: `files.archive_unsafe` (400)) |
| `files.compress` | `{cell, service\|null, paths:[path], target:path, format:"zip"\|"tar.gz"}` | `{bytes}` (Grenze `maxBytes`) |
| `files.download.prepare` | `{cell, service\|null, path, maxBytes}` | `{ticket, size, expiresAt}` (Einmal-Ticket, 60 s; nexusd liefert den Strom unter `GET /v1/files/{ticket}` über die Verwaltungsverbindung an den **Stream-Relay**, der ihn an den Browser weiterreicht (siehe „Stream-Relay“); wie bei Exporten ist die Signaturpflicht durch das Ticket ersetzt; nur reguläre Dateien, größer als `maxBytes`: `files.too_large` 413) |
| `files.upload.prepare` | `{cell, service\|null, dir, name, maxBytes (≤ 2 GiB), overwrite:bool}` | `{ticket, expiresAt}` (**eine** Datei `name` in das Verzeichnis `dir`; Einmal-Ticket, 60 s; nexusd nimmt den rohen Inhalt unter `PUT /v1/files/{ticket}` entgegen: Incus-Datei-API in eine temporäre Datei neben dem Ziel (Besitzer `project`, 0644), danach atomares Umbenennen; mehr als `maxBytes` Bytes: Abbruch, die temporäre Datei wird entfernt, `files.too_large` 413; vorhandene Datei ohne `overwrite`: `files.exists` 409; `name` ist **ein** Segment (`^[A-Za-z0-9._@%+=,~-][A-Za-z0-9._ @%+=,~-]{0,254}$`), `dir` folgt den Pfadregeln; mit `overwrite: true` legt nexusd vorher den geschützten Schnappschuss an wie bei `files.write`) |

Die **Schnappschüsse vor dem Speichern** (N3) legt nexusd **selbst** an (ADR-0017 Nr. 2, Abschnitt „Geschützte Schnappschüsse“); die Control Plane muss und kann das nicht übernehmen oder auslassen. Zusätzliche Schnappschüsse der Control Plane über `snapshot.create` bleiben möglich. Fehlercodes: `files.path_invalid` (400), `files.path_denied` (403), `files.not_found` (404), `files.conflict` (409), `files.exists` (409), `files.too_large` (413), `files.not_text` (415), `files.archive_unsafe` (400), `files.mode_invalid` (400).

### Cron (`cron.*`)

| op | args | result |
|---|---|---|
| `cron.set` | `{cell, jobs:[{id, schedule, timezone, command, service\|null, enabled, timeoutSeconds}]}` | `{installed, active}` |
| `cron.run` | `{cell, jobId}` | `{exitCode, durationMs, output, startedAt}` (`output`: die letzten 8 KiB; `exitCode` 124 = Zeitüberschreitung; unbekannte `jobId`: `cron.not_found` 404) |

`cron.set` ersetzt die **gesamte** Liste der Jobs der Zelle (leere Liste entfernt die Crontab). nexusd validiert: höchstens 100 Jobs, `id` 8–32 Buchstaben/Ziffern, `schedule` genau fünf numerische Felder (Zahlen, Listen, Bereiche, Schritte; keine Namen, keine `@`-Makros) mit **Abstand von mindestens 5 Minuten** zwischen zwei Starts (`args.invalid`), `timezone` ein IANA-Name, `command` eine Zeile (1–2000 Zeichen, keine Steuerzeichen), `timeoutSeconds` 1–3600, `service` (falls gesetzt) ein Service der Zelle: sein Wurzelverzeichnis ist das Arbeitsverzeichnis.

**Keine Ausnahme von „keine Shell“ auf dem Host:** nexusd führt **nichts** aus. `cron.set` schreibt `/etc/cron.d/nexus` **in der Zelle** (eine Zeile je Job im Aufbau `<schedule> project nexus-cron <id> <timeout> <tz> -- '<command>'`, der Befehl als **ein** einfach angeführtes Argument; ausgeschaltete Jobs als Kommentar). Den Befehl führt der **Cron-Dienst der Zelle** als unprivilegierter Projektbenutzer aus; der Wrapper `nexus-cron` setzt die Zeitzone, erzwingt die Zeitüberschreitung und meldet das Ergebnis. `cron.run` stößt denselben Wrapper für einen **bereits gespeicherten** Job an („jetzt ausführen“); der Aufrufer sendet nur die `jobId`, nie einen Befehl. Das Fake-Backend schreibt die Crontab in `<state-dir>/cells/<zelle>/.nexus/crontab` (über `files.*` nicht erreichbar) und simuliert Läufe (`exit N` im Befehl gibt Exit-Code N, `sleep` gibt 124); das Incus-Backend setzt es so um: Paket `cron` in der Zelle, `/etc/cron.d/nexus` (root, 0644, dieselbe Crontab wie im fake), der Wrapper `/usr/local/bin/nexus-cron` (root, 0755; setzt `TZ`, wechselt in `/etc/nexus-cron/cwd.d/<id>` = Wurzel des Services, erzwingt die Zeitüberschreitung mit `timeout -k 10`, führt die Zeile einmal mit der Shell der Zelle aus), `/etc/nexus-cron/jobs.json` (gespeicherte Jobs; `cron.run` nimmt den Befehl nur von hier) und `systemctl enable|start cron.service`. `cron.run` startet den Wrapper mit dem **festen Argumentvektor** `["/usr/local/bin/nexus-cron","<id>","<timeout>","<tz>","--","<befehl>"]` als Projektbenutzer (uid 1000, nie root); `output` ist Standardausgabe plus Fehlerausgabe (letzte 8 KiB), unbekannte `jobId` oder noch keine Jobs: `cron.not_found` (404). Ein `service`, der in der Zelle nicht existiert, ist `service.not_found`. **Auf echtem Host ungetestet** (Incus-Mock).

### Terminal (Web-Shell in der Zelle)

| op | args | result |
|---|---|---|
| `terminal.open` | `{cell, service\|null, cols (20–500), rows (5–200), maxMinutes (1–60), idleMinutes (1–60), record:bool}` | `{ticket, expiresAt}` (Einmal-Ticket, 60 s; der **Stream-Relay** verbindet seinen WebSocket mit `GET /v1/terminal/{ticket}` von nexusd über die Verwaltungsverbindung und reicht Frames durch, siehe „Stream-Relay“) |

**Begründung der Ausnahme „Shell“:** nexusd führt **keine Shell auf dem Host** aus und nimmt keine Befehle entgegen. `terminal.open` startet über den **Incus-Exec-WebSocket** der Zelle einen interaktiven Prozess mit **festem Argumentvektor** `["/bin/bash","-l"]`, **festem Benutzer** (unprivilegierter Projektbenutzer, uid/gid der Zelle, nie root), **fester Umgebung** (`TERM=xterm-256color`, `HOME`, `LANG`, `PATH`; keine Variablen vom Aufrufer) und Arbeitsverzeichnis `root` des Services. Das ist erlaubt, weil (1) die Zelle die eigene, isolierte Umgebung des Kunden ist (ADR-0002; Befehle im Terminal sind so wirksam wie ein `RUN` im Dockerfile des Kunden), (2) der Host, die Verwaltungsverbindung, Geheimnisse anderer Projekte und Nachbarzellen von der Zelle aus nicht erreichbar sind (Ausgangssperre, kein gemeinsames Netz), (3) Zugang nur mit erneuter Bestätigung, Berechtigung, Laufzeitgrenze und Audit besteht. Verboten bleibt jede Variante, bei der Eingaben des Aufrufers Argumente, Benutzer oder Umgebung des gestarteten Prozesses bestimmen. Frames: binäre PTY-Daten, JSON für `resize`/`ping`; Leerlauf-Timeout und harte Obergrenze trennt nexusd selbst (`closed`-Frame mit `reason`). Mitschnitt nur mit `record: true` (in den Beweisspeicher des Nodes, nie in Logs). `terminal.open` auf eine Zelle in Quarantäne: `cell.quarantined`.

**Umsetzung (Incus):** `terminal.open` prüft Zelle und Service und merkt sich Wurzelverzeichnis, Größe und Grenzen unter einem Ticket (nur dessen SHA-256 im Speicher, 60 s, einmalig). Erst `GET /v1/terminal/{ticket}` (WebSocket-Upgrade, **ohne Signatur**; das Ticket ist die Berechtigung) startet den Prozess: ein Incus-Exec mit `wait-for-websocket`/`interactive`, Argumentvektor `["/bin/bash","-l"]`, Benutzer/Gruppe 1000, Umgebung `TERM`, `HOME`, `LANG`, `PATH`, Arbeitsverzeichnis = Wurzel. Binärrahmen sind PTY-Bytes in beide Richtungen; Textrahmen: `{"type":"resize","cols","rows"}` (nur 20–500 × 5–200, sonst ignoriert), `{"type":"ping"}` (Antwort `{"type":"pong"}`) und von nexusd `{"type":"warning","key":"terminal.idle_warning","params":{"seconds":60}}` (60 s vor dem Leerlauf-Ende, einmal je Leerlaufphase) sowie `{"type":"closed","reason":"idle"|"max_time"|"closed_by_user"}` (`closed_by_user`: die Shell wurde beendet; der Relay ergänzt `node_offline`, wenn die Verbindung zu nexusd ohne `closed` abbricht; Namen wie im Schema `TerminalSession`; der Relay beantwortet das Unterprotokoll `nexus.terminal.v1`). Die Datei `internal/backend/incus/terminal.go` ist die **einzige** Stelle mit dem Literal `/bin/bash`; der Build-Test `internal/nosh` (`TestTerminalIsNarrow`) legt Vektor, Benutzer und Umgebung fest und verbietet in dieser Datei jeden anderen Prozessstart. Das fake-Backend liefert eine simulierte Shell (`echo`, `pwd`, `ls`, `whoami`, `exit`). **Auf echtem Host ungetestet** (gegen den Incus-Mock getestet).

### Stream-Relay (Terminal und binäre Dateien im Browser)

Der Browser spricht nie mit nexusd. Terminal-WebSocket, Datei-Download und -Upload laufen über den **Stream-Relay** (`nexus-relay`, `components/nexusd/cmd/nexus-relay`): ein zweites Programm des nexusd-Moduls (gemeinsame Signaturprüfung, Schlüsselformat und WebSocket-Baustein), das neben der Control Plane läuft und **nichts ausführt** – es kopiert nur Bytes zwischen Browser und den Stream-Endpunkten von nexusd (`GET /v1/terminal/{ticket}`, `GET|PUT /v1/files/{ticket}`). Weder PHP (Anfragemodell) noch nexusd (nie vom Browser erreichbar, kleine Verwaltungsfläche) sind der richtige Ort. Dateien und Terminalausgaben berühren kein Dateisystem von Relay oder Host: Downloads und Uploads werden Stück für Stück durchgereicht und landen nur in der Zelle (Incus-Datei-API).

Ablauf: Die Control Plane ruft `terminal.open` / `files.download.prepare` / `files.upload.prepare` an nexusd auf (Ticket), erzeugt für den Browser ein **zufälliges Token** (32 Byte) und meldet den Strom beim Relay mit `POST /v1/streams` an (Ed25519-signiert wie bei nexusd: `X-Nexus-Timestamp`, `X-Nexus-Actor`, `X-Nexus-Signature` über `ts \n actor \n body`, ±60 s):

```json
{"kind":"terminal|download|upload","tokenHash":"<sha256 hex des Tokens>","node":"http://10.77.0.2:7701"|"unix:/run/nexusd/nexusd.sock","ticket":"<Ticket von nexusd>","maxBytes":0,"fileName":""}
```

Das Token selbst sieht der Relay erst im Browser-Aufruf und merkt sich nur den Hash (60 s, einmalig, im Speicher; ein Neustart verwirft alle Anmeldungen). `node` ist eine **Adresse** (IP-Literal in Loopback-/privaten Bereichen oder ein Unix-Socket ohne `..`), nie ein Name. Unbekannte Felder, falsche Art oder Größen: `400`; doppeltes Token: `409`; ungültige Signatur oder Zeit: `401`.

| Browser-Aufruf | Wirkung |
|---|---|
| `GET /ws/terminal/<token>` | WebSocket; Ursprung (`Origin`) muss die eigene Adresse oder `--allowed-origin` sein; der Relay verbindet sich mit nexusd und reicht Rahmen unverändert durch (≤ 1 MiB je Nachricht) |
| `GET /stream/download/<token>` | `200` mit `Content-Type: application/octet-stream`, `Content-Disposition: attachment; filename*=UTF-8''…`, `X-Content-Type-Options: nosniff`, `Cache-Control: no-store`, `Content-Length` der Datei |
| `POST\|PUT /stream/upload/<token>` | roher Inhalt (`application/octet-stream`); `Content-Length` über `maxBytes`: `413`; ohne Längenangabe schneidet der Relay bei `maxBytes` ab; Antwort `{ok, result:{size}}` oder der Fehler von nexusd (`files.too_large` 413, `files.exists` 409, …); Fremd-`Origin`: `403` |

Alles andere (falsches Token, abgelaufen, falsche Art, schon benutzt): `401 auth.invalid_token`; nexusd nicht erreichbar: `502 node.unreachable`. Die Control Plane steuert den Relay über `RELAY_URL`; ohne Relay bleibt sie bei den signierten Adressen und beim Text-Upload (Rückfall). Die UI nutzt den binären Upload, wenn `POST /environments/{id}/files/upload-link` einen Link liefert (`409 files.stream_unavailable` → Rückfall auf `POST …/files/upload`). **Auf echtem Host ungetestet** (gegen nexusd mit fake-Backend und Incus-Mock getestet).

### Store-Skripte (`store.script.run`, ADR-0018)

| op | args | result |
|---|---|---|
| `store.script.run` | `{cell, service\|null, itemId, version, phase:"install"\|"update"\|"uninstall"\|"healthcheck", script (UTF-8, 1 Byte–64 KiB), scriptSha256 (hex), env:{NAME:wert} (höchstens 64, Namen `^[A-Z][A-Z0-9_]{0,63}$`, nicht `PATH`/`HOME`/`IFS`/`ENV`/`LD_*`/`NEXUS_*` u. a.; Wert höchstens 8 KiB), secretKeys:[NAME] (Teilmenge von `env`), timeoutSeconds (1–1800)}` | `{exitCode, stdout, stderr (je höchstens 64 KiB, Ende bleibt), truncated, timedOut, durationMs, scriptPath}` |

Ein von 0 verschiedener `exitCode` ist **kein** Operationsfehler: die Control Plane entscheidet (Job schlägt fehl, `store.script.run_failed`). Die Operation ist `async` (hält die globale Sperre nicht) und nicht lesend. Vor `phase: "uninstall"` legt nexusd selbst einen geschützten Schnappschuss `auto:store.script.run` an (ADR-0017 Nr. 2).

**Begründung der zweiten Ausnahme „Shell“ (neben dem Terminal):** nexusd führt keine Shell auf dem Host aus. `store.script.run` prüft `sha256(script) == scriptSha256` (`store.script_hash_mismatch`, 400), schreibt das Skript über die Incus-Datei-API nach `/opt/opennexus/store/<itemId>/<version>/<phase>.sh` (Eigentümer root, Modus 0755: lesbar und ausführbar, für den Projektbenutzer nicht änderbar) und startet über Incus-Exec in der Zelle den **festen Argumentvektor** `["/usr/bin/timeout","-k","10","<timeoutSeconds>","/bin/sh","-eu","<pfad>"]` als **unprivilegierten Projektbenutzer** (uid/gid der Zelle, nie root) mit der Umgebung des Aufrufers (nur die validierten `env`-Einträge zusätzlich zu `HOME`, `PATH`, `LC_ALL`; keine Variablen, die Shell oder Lader beeinflussen). Erlaubt, weil (1) die Zelle die eigene, isolierte Umgebung des Kunden ist (ADR-0002), (2) Host, Verwaltungsverbindung und Nachbarzellen von dort nicht erreichbar sind (Ausgangssperre), (3) der Inhalt per Prüfsumme an die vom Betreiber veröffentlichte Version gebunden und in der Control Plane auditiert ist. Verboten bleibt jede Variante, bei der Eingaben Argumentvektor, Benutzer, Pfad oder Interpreter bestimmen. Werte aus `secretKeys` ersetzt nexusd in `stdout`/`stderr` durch `***`; sie erscheinen nie im Ereignis (Metadaten: `cell`, `service`, `item_id`, `phase`, `script_sha256`, `exit_code`, `timed_out`, `duration_ms`). Die Incus-Umsetzung ist bisher nur gegen den Mock getestet.

### SSH-Gateway (`p-ssh`)

Ein Gateway auf **einem** Port leitet Anmeldungen **nach Schlüssel und Anmeldename** `<benutzer>@<umgebungs-slug>` an die richtige Zelle. Der Slug ist nur eine **Anmeldebezeichnung**, keine Adresse (N14): nexusd führt die Zuordnung `login → Zelle` aus `ssh.user.set` (Schlüssel: Zellenkennung); wird ein Slug umbenannt, schickt die Control Plane `ssh.user.set` mit neuem `login` (Reconciler gleicht ab), Zellen und Pfade ändern sich nicht. Passwort-Anmeldung nur für Benutzer mit `passwordHash` (Einstellung `ssh.allowPasswordAuth`; Fehlversuche speist das Gateway in die Einbruchsabwehr), unverschlüsseltes FTP ist immer aus.

| op | args | result |
|---|---|---|
| `ssh.user.set` | `{cell, service\|null, login:"user@slug", username, publicKeys:[openssh-line], passwordHash:string|null (yescrypt/sha512-crypt, nie das Klartext-Passwort; nexusd loggt ihn nie), shell:bool, enabled:bool}` | `{login, fingerprints:[sha256], state}` (`publicKeys`: ssh-ed25519, ecdsa-sha2-nistp256/384/521, ssh-rsa ≥ 3072 Bit, einzeilig, ohne Optionen (`command=`, `from=`, `permitopen=` werden **abgelehnt**: `ssh.key_invalid`), höchstens 10; `shell: false` = nur `internal-sftp`, eingesperrt (chroot) in `root` des Services; `shell: true` = Anmeldeshell wie bei `terminal.open` als Projektbenutzer in der Zelle, nie auf dem Host) |
| `ssh.user.delete` | `{cell, login}` | `{}` (beendet laufende Sitzungen) |
| `ssh.gateway.set` | `{enabled:bool, port (1–65535), allowedKeyTypes:["ed25519"\|"ecdsa"\|"rsa"], rsaMinBits:3072\|4096, ftps:{enabled:bool, port?}}` | `{port, hostKeyFingerprints:[sha256], appliedAt}` (der Host-Schlüssel des Gateways wird einmal erzeugt und bleibt über Updates stabil; `ftps.enabled` nur mit `settings.ssh.ftpLegacy`, nie unverschlüsseltes FTP) |

### Erlaubte Befehle in Zellen (feste Argumentvektoren)

Dienste in Plattform- und Projektzellen werden über die **Incus-API** (`POST /1.0/instances/{name}/exec`, nicht über eine Shell auf dem Host) mit **festem Argumentvektor** (`command: [argv…]`, `record-output`, `interactive: false`, feste Umgebung, kein `sh -c`) gestartet, neu geladen oder geprüft. Das ist **kein Shell-Durchreichen**: Es gibt keine Zeichenkette, die ein Parser auslegt; jeder Vektor stammt aus der Tabelle, Platzhalter `<…>` sind typisierte, mustergeprüfte Werte (ein Argument pro Platzhalter, nie mit Leerzeichen oder Metazeichen, nie mit führendem `-`). Alles andere wird nicht gestartet (`exec.forbidden`, 400). Ein Test stellt sicher, dass nexusd keinen Vektor außerhalb dieser Tabelle erzeugt.

| Zelle | Zweck | Argumentvektor |
|---|---|---|
| `p-edge` | Konfiguration prüfen | `["caddy","validate","--config","/etc/caddy/nexus.json"]` (Anwenden über die Admin-API, kein Aufruf) |
| `p-dns` | Zone prüfen, DNSSEC | `["pdnsutil","check-zone","<zone>"]`, `["pdnsutil","secure-zone","<zone>"]`, `["pdnsutil","disable-dnssec","<zone>"]`, `["pdnsutil","show-zone","<zone>"]`, `["pdns_control","notify","<zone>"]` |
| `p-mail` | Dienste neu laden | `["postfix","reload"]`, `["postmap","/etc/postfix/vmailbox"]`, `["postmap","/etc/postfix/virtual"]`, `["postmap","/etc/postfix/relay_passwd"]`, `["doveadm","reload"]`, `["rspamadm","configtest"]`, `["rspamadm","control","reload"]` |
| `p-mail` | Warteschlange, Replikation (lesend) | `["postqueue","-j"]`, `["doveadm","replicator","status"]`, `["doveadm","replicator","replicate","-f","<domain>"]` |
| `p-mail` | DKIM erzeugen | `["rspamadm","dkim_keygen","-s","<selector>","-d","<domain>","-k","/var/lib/rspamd/dkim/<domain>.<selector>.key"]` (Pfad aus validierten Werten zusammengesetzt, ein Argument) |
| `p-mail` | Selbsttest | `["doveadm","service","status"]`, `["postconf","-n"]` (lesend) |
| Projektzelle | PHP | `["systemctl","reload","php<8.1\|8.2\|8.3\|8.4>-fpm.service"]`, `["systemctl","reload","frankenphp.service"]`, `["php-fpm<ver>","-t"]`, `["frankenphp","validate","--config","/etc/frankenphp/Caddyfile"]` |
| Projektzelle | Node.js (Build, Start über Dienst-Einheit) | `["npm","ci","--ignore-scripts","--no-audit","--no-fund"]`, `["pnpm","install","--frozen-lockfile","--ignore-scripts"]`, `["yarn","install","--frozen-lockfile","--ignore-scripts"]`, `["npm","install","--save-exact","--ignore-scripts","--no-audit","--no-fund","--package-lock-only","--","<name>@<version>"]` (nur `package.resolve`), `["npm","install","--save-exact","--ignore-scripts","--no-audit","--no-fund","--","<name>@<version>"]`, `["npm","rebuild","--","<name>"]` (nur mit `allowScripts`, ohne Netz), `["npm","uninstall","--ignore-scripts","--","<name>"]`, `["npm","ls","--json","--all"]`; Build- und Startbefehle des Kunden als Argumentliste mit erstem Element aus `{node, npm, npx, pnpm, yarn}` und Mustern wie oben |
| Projektzelle | apt (nur Snapshot, nur Zelle) | `["apt-get","update","-o","Dir::Etc::sourcelist=/dev/null","-o","Dir::Etc::sourceparts=/etc/apt/sources.list.d/nexus-snapshot.sources.d"]` (Pfade fest), `["apt-get","install","-y","--no-install-recommends","--","<name>=<version>"]`, `["apt-get","install","--simulate","--no-install-recommends","--","<name>=<version>"]`, `["apt-get","remove","-y","--","<name>"]`, `["dpkg-query","-W","-f=${Package} ${Version}\n","<name>"]` |
| beliebige Zelle | Dienststatus | `["systemctl","is-active","<unit>"]`, `["systemctl","restart","<unit>"]` mit `<unit>` aus `^(nexus-s-[0-9a-hjkmnp-tv-z]{26}|php8\.[1-4]-fpm|frankenphp|caddy|pdns|postfix|dovecot|rspamd|sshd)\.service$` |

**Host-Dienste:** `cloudflared.service` (Entwicklungs-Host) steuert nexusd über die systemd-D-Bus-Schnittstelle (`StartUnit`/`StopUnit`/`RestartUnit` auf diese eine, feste Einheit), nicht über einen Prozessaufruf. *Stand der Umsetzung (B-26):* der Entwicklungs-Host nutzt `systemctl` (feste Argumentvektoren in `hostexec`) und die Pfade `/etc/opennexus/…` (Genehmiger, `host.nft`) und `/var/lib/opennexus/nexusd/…` (Zustand, `trusted-keys.pem`) statt `/etc/nexusd/…`. Der Host führt sonst keine Hosting-Software aus (Basisprüfung `host.no_hosting_software`: kein Caddy, PowerDNS, Postfix, Dovecot, PHP, Node.js, sshd auf dem Host).

### Fehlercodes dieser Operationen

`platform.cell_protected` (409), `platform.image_unpinned` (400), `platform.image_unverified` (400), `platform.role_invalid` (400), `ports.forbidden` (400), `update.unsupported_host` (409), `update.in_progress` (409), `exec.forbidden` (400), `route.challenge_unavailable` (400), `dns.zone_not_found` (404), `dns.zone_exists` (409), `dns.record_invalid` (400), `mail.domain_not_found` (404), `mail.mailbox_not_found` (404), `mail.quarantine_not_found` (404), `mail.password_hash_invalid` (400), `mail.grace_period_active` (409), `ingress.origin_forbidden` (400), `runtime.version_unavailable` (404), `runtime.version_eol` (400), `runtime.extension_forbidden` (400), `runtime.command_invalid` (400), `package.integrity_mismatch` (409), `package.snapshot_unknown` (400), `package.not_deactivated` (409), `package.not_found` (404), `files.*` (siehe oben), `ssh.key_invalid` (400), `ssh.login_exists` (409), `terminal.limit` (409), `store.script_hash_mismatch` (400).

### Offene Fragen (Plattform-Zellen)

1. **Mail-Server einer Domain wechseln** (Umzug zwischen Nodes: `doveadm sync` plus MX-Umstellung) ist nicht Teil dieses Vertrags.
2. **Automatisches Failover** des Mail-Standby ist ausgeschlossen (doppelter Versand, geteilte Wahrheit); nur Betreiber-Aktivierung (späterer Vertrag).
3. **Reputation neuer Mail-IPs und PTR-Pflege** hängen vom Hoster ab (Entwicklungs-VM: oft kein PTR, Port 25 ausgehend gesperrt); `mail.port25_blocked` und der Smarthost-Modus sind der Weg.
4. **Tunnel-Hostnamen** (Veröffentlichung über die Cloudflare-API) liegen bei der Control Plane, nicht bei nexusd; bei Ausfall der API bleiben bestehende Routen erhalten.
5. **Terminal-Mitschnitt**: Speicherort, Aufbewahrung und Einsicht (Rechtsfrage) sind offen; Standard bleibt aus.
6. **Gateway-Technik** (OpenSSH mit Zuordnungsschicht oder eigener Go-Proxy) ist Implementierungsentscheidung; der Vertrag fixiert nur Anmeldeverhalten, Schlüssel- und Chroot-Regeln.

## Sicherheits-Betrieb: WAF, Einbruchsabwehr, Schadsoftware, WordPress, restic, Inventar (ADR-0016)

Alle Operationen sind **additiv**, typisiert, idempotent über `requestId`, mit festem Argumentvektor und ohne freien Text, der an eine Shell gelangen könnte (N4); jede hat Schema und Zufallstest. Geheimnisse (restic-Passphrase, S3/B2/Azure/GCS/SFTP/rclone-Zugangsdaten, Konsolenschlüssel, WordPress-Passwörter) stehen nur im signierten Body, werden **pro Aufruf** übergeben, nur in einer Datei mit Modus 0600 im Arbeitsspeicher-Dateisystem (`tmpfs`) der ausführenden Zelle bzw. als Umgebung des einen Prozesses abgelegt, danach entfernt, und erscheinen **nie** in Antworten, Ereignissen, Logs oder Fehlermeldungen (Schwärzung an der Quelle, Test im Build). **Neue Plattformrolle `scan`:** Zelle `p-scan` (Muster jetzt `^p-(edge|dns|mail|ssh|scan)$`, je Node höchstens eine; nur auf Nodes mit Rolle `scanner`), ClamAV (`clamd`) und YARA; **ohne** Netz außer dem Signatur-Spiegel des Nodes; sie hängt Schnappschüsse von Projektzellen **nur lesend** unter `/scan/<cell>` ein und schreibt nie in Projektzellen. `platform.cell.ensure` akzeptiert `role: "scan"`; `platform.role.scan` in i18n.

### WAF (Edge, Coraza in `p-edge`)

| op | args | result |
|---|---|---|
| `waf.config.set` | `{sites:[{host, mode:"off"\|"detect"\|"block", paranoia (1–4), exclusions:[{ruleId?\|ruleIdRange?\|ruleTag?, target:{pathPrefix?, variable?, name?}, expiresAt}]}], crsVersion, anomalyThreshold:{inbound, outbound}, bodyLimits:{requestKb, uploadMb}, customRules:[{id, mode:"detect"\|"block", secLang (≤ 16 KiB), scope:{host\|null}}], validateOnly:bool, dryRun:{secLang, paranoia, includeCrs, samples:[{method, path, headers, body}]}\|null}` | `{applied:bool, hash, errors:[{ruleId\|null, line, code}], warnings, results\|null, coreVersion, reloadedAt}` |

- Erzeugt die **gesamte** WAF-Konfiguration (Coraza-Direktiven `SecRuleEngine`, `SecAction` zur Paranoia, `ctl:ruleRemoveById` je Ausnahme, eigene Regeln) aus typisierten Feldern und lädt sie über die Caddy-Admin-API; Ausnahmen mit abgelaufenem `expiresAt` werden nie geschrieben. Ersetzt immer den Gesamtzustand; schlägt Prüfung oder Laden fehl, bleibt die **vorige Konfiguration aktiv** (`waf.apply_failed`, 409).
- **SecLang nur von Admins** (`customRules[].secLang`): Verbotene Direktiven und Operatoren (`Include`, `IncludeOptional`, `SecRemoteRules`, `SecAuditLogDir`, `SecDataDir`, `SecTmpDir`, `SecRuleEngine`, `exec`, `@inspectFile`, Dateizugriff in `@rsub`, `SecRuleRemoveById` für CRS-IDs) lehnt nexusd ab (`waf.directive_forbidden`, 400), unabhängig von der Control Plane. IDs nur 9000000–9999999 (`waf.rule_id_conflict`).
- `validateOnly` prüft in einer getrennten Coraza-Instanz, ohne zu laden; `dryRun` läuft in einer eigenen Instanz mit den künstlichen Beispielen (≤ 50, Body ≤ 8 KiB), ohne Wirkung auf den Verkehr, und liefert `results` je Beispiel. Ausgabe der Regeln (`messageKey`, ID) enthält nie den Anfrage-Inhalt.
- WAF-Ereignisse (`blocked`/`detected`) liest die Control Plane aus dem Ereignisstrom (nur Zeit, Regel-ID, Host, Pfad **ohne Query**, Methode, Status, Quell-IP, Aktion); **kein** Header, Cookie oder Body wird je aus der Edge-Zelle übertragen oder gespeichert (Audit-Log der Coraza auf `RelevantOnly` mit Maskierung; Test im Build).

### Einbruchsabwehr (CrowdSec | Fail2Ban in `p-edge`)

Pro Node läuft **genau eine** Engine (`ips.config.set` erzwingt es: eine zweite wird zuerst gestoppt, `ips.engine_conflict`, 409). Sie liest die Edge-Logs, die Anmelde-Missbrauchsmeldungen der Control Plane (Zeitstempel, Quelle, Ergebnis) und die Logs der Plattformzellen `p-ssh` und `p-mail`; Sperren setzen der Edge-Bouncer (Caddy) und nftables auf dem Node (nur Eingang zu den veröffentlichten Ports aus `node.ports.set`).

| op | args | result |
|---|---|---|
| `ips.config.set` | `{engine:"crowdsec"\|"fail2ban", scenarios:[{id, enabled, maxRetry?, findTimeSeconds?, banDurationSeconds?}], banDurationSeconds, allowlist:[cidr], communityBlocklist:bool, shareSignals:bool, console:{enrollmentKey?, enabled}\|null, protectedServices:[…]}` | `{engine, version, applied, scenarios:[{id, enabled}], consoleEnrolled:bool}` (Wechsel nur nach Gesundheitsprüfung der neuen Engine; Erlaubnisliste enthält immer Betreiber- und Control-Plane-Adressen: `ips.allowlist_required`) |
| `ips.decisions.list` | `{active:bool, origin?, limit (1–1000), cursor?}` | `{decisions:[{id, target, origin, scenario, createdAt, expiresAt}], cursor}` (lesend) |
| `ips.ban` | `{target:ip\|cidr, durationSeconds, reason}` | `{decisionId, expiresAt}` (`ips.target_protected` 400 für Erlaubnisliste, Betreiber-IP, Control-Plane-Adressen; `reason` Muster `^[A-Za-z0-9 ._,:-]{1,200}$`) |
| `ips.unban` | `{decisionId}` | `{}` |

### Schadsoftware (`p-scan`, Quarantäne)

| op | args | result |
|---|---|---|
| `malware.scan.start` | `{scanId, cell, paths:[…] (relativ zur Zellenwurzel), exclude:[glob], maxFileSizeMb, maxScanSizeMb, maxFiles, timeoutSeconds, engines:["clamav"\|"yara"], onlyChangedSince?, concurrency}` | `{scanId, state:"running", snapshotId}` (legt einen **Schreibschutz-Schnappschuss** der Zelle an, hängt ihn nur lesend in `p-scan` ein; Pfade mit `..` oder außerhalb: `files.path_denied`; `malware.scanner_unavailable` 409 ohne `p-scan`) |
| `malware.scan.status` | `{scanId}` | `{state:"queued"\|"running"\|"completed"\|"failed"\|"canceled", filesScanned, percent\|null}` (lesend) |
| `malware.scan.report` | `{scanId, cursor?, limit (1–500)}` | `{measurements:{filesScanned, filesSkipped:{…}, bytesScanned, durationSeconds, infectedCount, peakMemoryBytes, cpuSeconds, errorCount}, signatures:[{engine, engineVersion, signatureVersion, signatureDate, signatureCount, ruleSets}], findings:[{path, signature, engine, sha256, sizeBytes, modifiedAt}], cursor}` (lesend; **nie Dateiinhalt**; Format: [security-ops.md](security-ops.md)) |
| `malware.scan.cancel` | `{scanId}` | `{state}` |
| `malware.signatures.update` | `{mirrorUrl?}` | `{clamav:{version, date, count}, yara:[{name, version, ruleCount}], changed:bool}` (freshclam gegen den Node-Spiegel oder angegebenen Spiegel, danach `clamd`-Neuladen ohne Scan-Abbruch; `malware.signature_source_invalid` 400) |
| `malware.quarantine.move` | `{cell, path, sha256, scanId}` | `{quarantineId, movedAt}` (**in der Zelle**: Datei wird in einen eigenen, **nicht in die Zelle eingehängten** Datensatz `<cell>/.quarantine` verschoben, Rechte 0000, Eigentümer root, Pfad und Rechte werden gemerkt; stimmt `sha256` nicht, `malware.hash_mismatch` 409; zerstörend wirkt nur auf den Web-Pfad) |
| `malware.quarantine.restore` | `{cell, quarantineId, keepNonExecutable:bool}` | `{path, restoredAt}` (`malware.restore_target_exists` 409; stellt Rechte ohne Ausführbarkeit wieder her, wenn `keepNonExecutable`) |
| `malware.quarantine.delete` | `{cell, quarantineId}` | `{}` (zerstörend, Ratenbegrenzung; **ohne zweite Signatur**, weil nur die bereits isolierte Kopie entfällt; Aufbewahrungsablauf löst `delete` automatisch aus) |

Mail-Scan läuft in `p-mail` (Rspamd-Antivirus-Modul gegen `clamd` in derselben Zelle; kein weiterer Aufruf): `mail.rspamd.set` (bestehend) wird um `antivirus:{enabled, action:"reject"\|"quarantine"\|"tag", maxMessageSizeMb}` erweitert (additiv).

### WordPress (WP-CLI in Projektzellen)

WP-CLI läuft **in der Projektzelle als Projektbenutzer** (nie als root, nie auf dem Host) im Verzeichnis der Installation; `--path` ist fest der erkannte, validierte Pfad (`^/[A-Za-z0-9._/-]{1,255}$`, ohne `..`). Kein `eval`, `shell`, `wp --exec`, `db query`, `package` oder Plugin-/Theme-Installation aus freien URLs: Updates holen Pakete aus dem Node-Spiegel (offizielle WordPress.org-Pakete mit Prüfsumme, Ausgangssperre `strict` für die Dauer, nur Spiegel). Argumente sind typisiert (Slug `^[a-z0-9][a-z0-9_-]{0,99}$`, Version `^[0-9A-Za-z.+_-]{1,40}$`). **Allowlist (Code: `internal/ops/wpargv.go`, geprüft vor jedem Start):** `core version|check-update|update|update-db|is-installed|verify-checksums`, `plugin list|update|activate|deactivate|verify-checksums`, `theme list|update`, `option get` (`siteurl`, `home`, `blogname`, `blog_public`, `WPLANG`), `option update` (nur `blog_public` mit `0`), `config get` (`DISALLOW_FILE_EDIT`, `WP_DEBUG`, `table_prefix`), `config set` (`DISALLOW_FILE_EDIT`, `WP_DEBUG` mit `true|false --raw`), `user list` (nur Felder ohne Passwort), `user reset-password|session destroy`, `maintenance-mode status|activate|deactivate`, `cache flush`, `search-replace` (feste Zeichenmuster). Alles andere (`eval`, `shell`, `db`, `package`, `--exec`, `--require`, `--url`, `--ssh`) ist nicht erreichbar. Nur lesende Aufrufe laufen mit `--skip-plugins --skip-themes`. Der Programmname steht in genau einer Datei (`internal/backend/incus/wordpress.go`; `TestWordpressIsNarrow` in `internal/nosh`). `wp.update` mit `dryRun` startet keine Aktualisierung; `wp.search_replace` ohne `dryRun` legt vorher einen geschützten Schnappschuss an (ADR-0017). `wp.clone` hängt `option update blog_public 0` an die Liste an (nur dieser Name, nur dieser Wert) und schreibt eine Datei mit festem Inhalt als Mail-Sperre (siehe unten).

| op | args | result |
|---|---|---|
| `wp.inventory` | `{cell, service, paths?:[path]}` | `{installs:[{path, version, siteUrl, multisite, locale, plugins:[{slug, version, active, updateVersion\|null, tested\|null}], themes:[…], core:{updateVersion\|null}, hardening:[{id, status}], maintenance}], scannedAt}` (nur lesend; Erkennung per `wp-config.php`/`wp-includes/version.php`; höchstens 20 Installationen; additiv je Installation `checksums` (`ok\|fail\|unknown`, `wp core verify-checksums`) und `core.updateType` (`major\|minor`); Prüfungen zusätzlich `table_prefix` (nur Hinweis); Erkennung per festem `find` nach `wp-includes/version.php` unterhalb des Dienst-Verzeichnisses) |
| `wp.update` | `{cell, service, path, mode:"core"\|"plugins"\|"themes"\|"plugin_state", core:{version}\|null, plugins:[slug], themes:[slug], state:{slug, active}\|null, dryRun:bool}` | `{updated:[{type, slug, from, to}], failed:[{slug, code}], dbUpdated:bool}` (`wp core update`, `wp plugin update`, `wp theme update`, `wp core update-db`, `wp plugin activate\|deactivate`; `dryRun` = `--dry-run`) |
| `wp.clone` | `{cell, service, path, fromSnapshot, targetUrl, discourageIndexing:bool, disableMail:bool}` | `{searchReplaced:int, options:{blog_public, mail}}` (läuft in der **Ziel-Zelle** nach `cell.clone`: `wp search-replace` serialisierungssicher, `blog_public=0`, Mail-Plugin/`wp_mail`-Sperre; Secrets nicht kopiert; `targetUrl` `^https?://<host>[:port]$` ohne Pfad, sonst `wp.argument_invalid`; `fromSnapshot` wird nur geprüft und im Ereignis festgehalten; `options.mail` ist `disabled` oder `enabled`) |
| `wp.maintenance` | `{cell, service, path, enabled:bool}` | `{enabled}` (`wp maintenance-mode activate\|deactivate`) |
| `wp.hardening` | `{cell, service, path, checks:[id], mode:"check"\|"apply"}` | `{results:[{id, status, changed:bool, undo}]}` (Dateirechte, `DISALLOW_FILE_EDIT` per `wp config set`, XML-RPC-Sperre als mu-Plugin-Datei mit festem Inhalt, Benutzer-Enumeration, `WP_DEBUG` aus) |
| `wp.admin.reset_password` | `{cell, service, path, userLogin?}` | `{userLogin, password}` (`wp user reset-password --skip-email --porcelain`; das von WP-CLI erzeugte Passwort steht **nur im Ergebnis**, nie in Ereignis, Log oder Argumenten; danach `wp user session destroy --all`) |
| `wp.search_replace` | `{cell, service, path, search, replace, tables:"prefix"\|"all", dryRun:bool}` | `{matches:int, replacements:int, perTable:[{table, count}]}` (`wp search-replace --skip-columns=guid --precise --report-changed-only`; `search`/`replace` Muster `^[A-Za-z0-9._~:/?#@!$&()*+,;=%-]{1,255}$`, kein führendes `-`: `wp.argument_invalid` 400) |

### restic (Sicherung auf Ziele)

nexusd führt `restic` mit festem Argumentvektor **auf dem Node** aus (Host-Werkzeug des Images, in einer Hilfszelle ohne Zugang zu Kundendaten außer dem eingehängten Schnappschuss, nur das Zielnetz erreichbar). Das Repository wird pro Aufruf aus `target` (typisierte Verbindung) und `credentials` (nur die für die Operation nötige Klasse) zusammengesetzt; **Passphrase und Zugangsdaten gehen nie als Argument, nie in die Prozessliste** (nur `RESTIC_PASSWORD_FILE` und Umgebung des einen Prozesses auf `tmpfs`).

| op | args | result |
|---|---|---|
| `backup.restic.init` | `{target:{type, config}, credentials:{write}, passphrase}` | `{repositoryId, version, created:bool}` (`restic init`; `backup.repository_exists` 409) |
| `backup.restic.backup` | `{target, credentials:{write}, passphrase, cell, snapshotId, tags:[…], excludes:[glob], limits:{uploadKbps, downloadKbps, connections}, hooks:[…], databases?:bool, mail?:bool}` | `{resticSnapshotId, filesNew, filesChanged, bytesAdded, bytesTotal, durationSeconds}` (`restic backup` **von einem Schreibschutz-Schnappschuss**; Konsistenz-Haken liefen vorher über `snapshot.create` mit `quiesce`; `databases` legt konsistente Datenbank-Dumps in den Schnappschuss, `mail` nimmt die Postfächer der Zelle mit; Bereich `system`: `cell: "platform"` und `snapshotId: null` sichern den Node-Zustand, die Plattformzellen und den Dump der Control-Plane-Datenbank) |
| `backup.restic.check` | `{target, credentials:{read}, passphrase, readData:"none"\|"subset"\|"all", subsetPercent}` | `{ok, errors:int, packsChecked, durationSeconds}` (`restic check [--read-data-subset=<n>%\|--read-data]`) |
| `backup.restic.restore` | `{target, credentials:{read}, passphrase, resticSnapshotId, to:{cell, mode:"in_place"\|"new_cell"\|"files"\|"databases", paths?:[…], services?:[…], overwrite:bool}}` | `{filesRestored, bytes, preRestoreSnapshotId\|null}` (`restic restore --target … [--include …]`; legt vorher `snapshot.restore`-Schnappschuss an, N2; Einzeldateien landen ohne `overwrite` mit Endung `.restored`; `databases` spielt nur die Datenbank-Dumps der `services` zurück) |
| `backup.restic.forget` | `{target, credentials:{maintenance}, passphrase, policy:{hourly, daily, weekly, monthly, yearly}, prune:bool, dryRun:bool}` | `{removedSnapshots, keptSnapshots, reclaimedBytes}` (**2. Signatur**, zerstörend; nur wenn `retentionExecutor: restic_forget`; `dryRun` ohne zweite Signatur; bei Objektsperre nur nicht gesperrte Objekte, `backup.object_locked` meldet Rest) |
| `backup.restic.status` | `{target, credentials:{read}, passphrase}` | `{snapshotCount, rawBytes, storedBytes, lastBackupAt, locks}` (lesend) |
| `backup.restic.snapshots` | `{target, credentials:{read}, passphrase, cell?}` | `{snapshots:[{resticSnapshotId, time, cell, tags:[…], bytes, files}]}` (`restic snapshots --json`, lesend) |
| `backup.restic.ls` | `{target, credentials:{read}, passphrase, resticSnapshotId, path, limit}` | `{entries:[{name, type:"file"\|"dir"\|"symlink", sizeBytes\|null, modifiedAt\|null}], truncated:bool}` (`restic ls --json <id> <pfad>`, nur eine Ebene; nur Namen und Metadaten, nie Inhalte) |
| `backup.restic.verify` | `{target, credentials:{read}, passphrase, resticSnapshotId, cell}` | `{ok, checks:[{id, ok, detail?}], durationSeconds}` (Wiederherstellungstest: stellt den Schnappschuss in eine **temporäre** Zelle wieder her, prüft Dateien, Datenbank-Start und -Antwort (N6), löscht die Kopie; `checks.id`: `restore`, `files`, `database.starts`, `database.answers`) |
| `backup.target.test` | `{target, credentials:{write, read?}, probe:true}` | `{reachable, write, read, deleteDenied\|null, objectLock:"none"\|"governance"\|"compliance"\|"unknown", latencyMs, throughputMbPerSecond:{up, down}, hostKeyFingerprint?}` (`appendOnlyEnforceable:bool` – bei `ftp` immer `false`; schreibt ein Probeobjekt `nexus-probe-<ulid>`, liest es, versucht es mit den **Schreib**-Zugangsdaten zu löschen; die Probe wird, wenn löschbar, entfernt, bei Sperre bleibt sie bis zum Fristablauf) |

Zieltypen und Zuordnung zu restic: `s3` → `s3:`-Backend (`provider` setzt Standardwerte wie Path-Style und Region), `b2` → `b2:`, `azure` → `azure:`, `gcs` → `gs:`, `swift` → `swift:`, `sftp` → `sftp:` (Host-Schlüssel-Abgleich gegen `hostKeyFingerprint`, **keine** Vertrauen-beim-ersten-Mal-Verbindung: `backup.host_key_mismatch` 409), `rest` → `rest:` (restic rest-server; `appendOnly` wird gemeldet, nicht erzwungen), `local`/`node` → Verzeichnis bzw. zweiter Node über die WireGuard-Verbindung (nexusd-zu-nexusd-Replikation von Repository-Dateien), `ftp` → `rclone:` mit **temporärer** `rclone.conf` des Typs `ftp` (`host`, `port`, `user`, Passwort verschleiert, `explicit_tls=true` für `ftpTls: explicit`, `tls=true` für `implicit`, `no_check_certificate` nur bei `ftpTlsVerify: false`); **nur verschlüsselt: FTPS `explicit` (Standard) oder `implicit`; `ftpTls: none` (Klartext) gibt es nicht und wird mit `backup.target_invalid` (400) abgelehnt**; FTP kann Nur-Anhängen nicht erzwingen, `backup.target.test` meldet `deleteDenied: false` und `appendOnlyEnforceable: false`; `rclone` → `rclone:` mit **temporärer** `rclone.conf` auf `tmpfs` (nur zusätzliche Ziele; i18n-Warnung; Backends `webdav`, `nextcloud`, `dropbox`, `onedrive`, `gdrive`, `ftp`). Ungültige Kombinationen: `backup.target_invalid` (400).

### Inventar für den Schwachstellen-Abgleich

| op | args | result |
|---|---|---|
| `inventory.collect` | `{scope:"node"\|"cell"\|"platform_cell", cell?, role?, include:["apt","npm","composer","sbom","wordpress"]}` | `{collectedAt, components:[{ecosystem:"debian"\|"npm"\|"packagist"\|"oci"\|"wordpress"\|"go", name, version, purl, source:"apt"\|"npm_lock"\|"composer_lock"\|"sbom"\|"wp", path\|null, debianRelease\|null, sourcePackage\|null}], sbomRefs:[{kind:"image"\|"build", digest}], truncated:bool}` (nur lesend; höchstens 50 000 Komponenten) |

- **apt:** `dpkg-query` mit festem Vektor (`["dpkg-query","-W","-f=${Package}\t${Version}\t${source:Package}\t${source:Version}\n"]`); **npm:** Lockfiles (`package-lock.json`, `pnpm-lock.yaml`, `yarn.lock`) im Arbeitsverzeichnis des Services werden gelesen und geparst (kein `npm`-Aufruf nötig; Eingabepfade wie `files.*` geprüft); **composer:** `composer.lock` ebenso; **sbom:** SBOM-Verweise (CycloneDX/SPDX) von Image und Build (`build.run` liefert `sbomRef`; für Compose-Vorlagen des Stores mit Image-Digest die im signierten Eintrag hinterlegte SBOM); **wordpress:** über `wp.inventory` (Kern, Plugins, Themes). Es werden nur Namen, Versionen und Pfade der Dateien übertragen, nie Inhalte.
- **Incus (Q21, Mock-getestet, auf echtem Host ungetestet):** `apt` ruft in der Zelle genau den obigen `dpkg-query`-Vektor auf (Pakete ohne Version, also entfernt mit Restkonfiguration, entfallen; `purl` `pkg:deb/debian/<name>@<version>?distro=debian-<VERSION_ID>`, `debianRelease` = `VERSION_CODENAME` aus `/etc/os-release` der Zelle). `npm`/`composer`: je Dienst ein `find` mit festem Vektor (Tiefe 4, ohne `node_modules` und `vendor`, nur Dateien unterhalb des Dienstverzeichnisses, höchstens 50) findet `package-lock.json` und `composer.lock`; gelesen werden sie über die Incus-Datei-API (höchstens 8 MiB je Datei, größere Dateien werden übersprungen und setzen `truncated`), geparst wird in Go (lockfileVersion 1 bis 3; kein `npm`/`composer`-Aufruf); `yarn.lock` und `pnpm-lock.yaml` werden noch nicht gelesen. `wordpress` ruft `wp.inventory` je Dienst auf (Kern, Plugins, Themes; `ecosystem` `wordpress`, `purl` `pkg:generic/wordpress-core|plugin/<slug>|theme/<slug>@<version>`). `sbom`: der Image-Digest einer Plattformzelle als `sbomRefs` (SBOM-Dokumente liegen auf dem Node noch nicht). Ergebnis nach Ökosystem, Name, Version, Pfad sortiert, höchstens 50 000. `scope: "node"` antwortet auf Incus mit einer leeren Liste (das Host-Image hat keinen Paketmanager; seine Pakete kommen aus der SBOM des Images, die der Node nicht kennt).
- `scope: "node"` liefert die Pakete des unveränderlichen Host-Images aus dessen SBOM (kein `apt` auf dem Host), `platform_cell` die der Plattformzellen (Image-SBOM).

### Argumentvektoren (Ergänzung zur Tabelle „Erlaubte Befehle in Zellen“)

| Zelle | Zweck | Argumentvektor |
|---|---|---|
| `p-edge` | WAF-Konfiguration prüfen | `["caddy","validate","--config","/etc/caddy/nexus.json"]` (bestehend; Coraza-Prüfung zusätzlich über die Admin-API) |
| `p-edge` | CrowdSec | `["cscli","decisions","list","-o","json"]`, `["cscli","decisions","add","--ip","<ip>","--duration","<dauer>","--reason","<grund>"]`, `["cscli","decisions","add","--range","<cidr>","--duration","<dauer>","--reason","<grund>"]`, `["cscli","decisions","delete","--id","<id>"]`, `["cscli","scenarios","install","<scenario>"]` (nur aus dem signierten Hub-Spiegel), `["cscli","console","enroll","<schlüssel>"]` (Schlüssel aus der Datei, nicht als Argument: Variante `["cscli","console","enroll","--name","nexus-<node>","--file","/run/nexus/enroll.key"]`) |
| `p-edge` | Fail2Ban | `["fail2ban-client","status"]`, `["fail2ban-client","set","<jail>","banip","<ip>"]`, `["fail2ban-client","set","<jail>","unbanip","<ip>"]`, `["fail2ban-client","reload"]`, `["fail2ban-client","get","<jail>","banned"]` |
| `p-scan` | Signaturen | `["freshclam","--config-file=/etc/clamav/freshclam.conf"]`, `["clamdscan","--reload"]` |
| `p-scan` | Scan | `["clamdscan","--fdpass","--multiscan","--no-summary","--infected","--file-list=/run/nexus/scan/<scanId>.list"]`, `["yr","scan","--recursive","--scan-list","/etc/yara/rules.yarc","/run/nexus/scan/<scanId>.list"]` (Dateiliste aus validierten Pfaden unter `/scan/<cell>`; **kein** Pfad als Shell-Argument) |
| Projektzelle | WP-CLI | `["wp","--path=<pfad>","core","version"]`, `["wp","--path=<pfad>","plugin","list","--format=json"]`, `["wp","--path=<pfad>","theme","list","--format=json"]`, `["wp","--path=<pfad>","core","check-update","--format=json"]`, `["wp","--path=<pfad>","core","update","--version=<version>"]`, `["wp","--path=<pfad>","plugin","update","<slug>"]`, `["wp","--path=<pfad>","plugin","update","--all"]`, `["wp","--path=<pfad>","theme","update","<slug>"]`, `["wp","--path=<pfad>","core","update-db"]`, `["wp","--path=<pfad>","plugin","activate\|deactivate","<slug>"]`, `["wp","--path=<pfad>","maintenance-mode","activate\|deactivate"]`, `["wp","--path=<pfad>","search-replace","--skip-columns=guid","--precise","--report-changed-only","[--dry-run]","--","<suche>","<ersetze>"]`, `["wp","--path=<pfad>","config","set","DISALLOW_FILE_EDIT","true","--raw"]`, `["wp","--path=<pfad>","user","reset-password","<login>","--skip-email","--porcelain"]` (das neue Passwort erzeugt WP-CLI selbst und gibt es nur auf der Standardausgabe aus; nie als Argument), `["wp","--path=<pfad>","user","session","destroy","<login>","--all"]` (mit Benutzer = Projektbenutzer der Zelle, Ausgangssperre `strict`) |
| Hilfszelle (restic) | Sicherung | `["restic","-r","<repo>","init"]`, `["restic","-r","<repo>","backup","--tag","<tag>","--exclude","<glob>","--limit-upload","<kbps>","--limit-download","<kbps>","--json","/snapshot"]`, `["restic","-r","<repo>","check","[--read-data-subset=<n>%\|--read-data]"]`, `["restic","-r","<repo>","restore","<id>","--target","<ziel>","[--include","<pfad>]"]`, `["restic","-r","<repo>","forget","--keep-hourly","<n>","--keep-daily","<n>","--keep-weekly","<n>","--keep-monthly","<n>","--keep-yearly","<n>","[--prune]","[--dry-run]"]`, `["restic","-r","<repo>","stats","--json"]`, `["restic","-r","<repo>","snapshots","--json"]` (Passphrase nur über `RESTIC_PASSWORD_FILE`; `<repo>` aus typisierten Werten; kein Vektor außerhalb dieser Zeilen) |

Neue Fehlercodes: `waf.apply_failed` (409), `waf.directive_forbidden` (400), `waf.rule_id_conflict` (400), `ips.engine_conflict` (409), `ips.allowlist_required` (400), `ips.target_protected` (400), `malware.scanner_unavailable` (409), `malware.hash_mismatch` (409), `malware.restore_target_exists` (409), `malware.signature_source_invalid` (400), `wp.argument_invalid` (400), `wp.install_not_found` (404), `wp.cli_failed` (409, `params.code` gekürzt), `backup.repository_exists` (409), `backup.target_invalid` (400), `backup.host_key_mismatch` (409), `backup.object_locked` (409), `backup.repository_corrupt` (409), `inventory.truncated` (kein Fehler, Feld).

### Offene Fragen (Sicherheits-Betrieb)

1. **Nur-Lese-Einhängen von Schnappschüssen in `p-scan`** bei ZFS-Clone vs. direkter Snapshot-Mount: Implementierungsentscheidung; der Vertrag fixiert nur „nur lesend, kein Netz, kein Schreiben in Projektzellen“.
2. **WordPress.org-Pakete aus dem Node-Spiegel** (Plugin-/Theme-Verzeichnis) brauchen eine Spiegelquelle und Signaturprüfung (Prüfsummen der API); bis dahin nur Core-Updates ohne Spiegel, Plugin-Updates `[Geraten]` über die offizielle API mit Prüfsumme.
3. **CrowdSec-Szenarien** kommen aus einem **eigenen signierten Hub-Spiegel**, nicht live aus dem Hub; Pflege der Aktualisierung über das Update-Center.
4. **Mail- und SSH-Sperren** (Logs aus `p-mail`, `p-ssh` in die Engine) sind für den ersten Schnitt `[Geraten]`; Pflicht bleibt das Edge-Ziel.

### Grenzen je Zelle und Fehlerausgabe (Prüfpunkt 1, Stufe B)

- Jede Container-Zelle: `limits.processes` (2048), `limits.disk.priority` (3), `security.guestapi=false` (B-14, B-26); ältere Zellen werden beim Start nachgerüstet, ein vom Betreiber gesetzter Wert bleibt. Virtuelle Maschinen: ohne `limits.processes` (gibt es dort nicht).
- Das Basis-Image wird nach dem ersten Abruf an den Fingerabdruck gebunden; ein erneuter Abruf mit anderem Fingerabdruck wird abgelehnt (B-15).
- Zugangsdaten in Fehlermeldungen von Werkzeugen der Zelle (URL mit `user:token@`, `Authorization`, `token=`, bekannte Token-Muster) werden entfernt, bevor nexusd sie loggt (B-24). `source.git` darf weiterhin Zugangsdaten in der URL tragen (siehe „Offene Entscheidungen“ im Prüfbericht).

### Incus-Backend: Export, Import, Klon und `p-scan` (Q19)

Gegen den Incus-Mock getestet, **nie auf einem echten Host**. Die Operationen und ihre Signaturen bleiben wie oben; hier steht, wie das Incus-Backend sie ausführt.

- **`cell.export`**: Incus exportiert Instanzen, keine Schnappschüsse. nexusd kopiert den Schnappschuss in eine kurzlebige, nie gestartete Hilfsinstanz `nxtmp-<hex>` (ohne Isolationsmarke, taucht in `cell.list` nicht auf), legt dort ein Backup an (`POST /1.0/instances/<n>/backups`, gzip, nur die Instanz) und lädt es (`GET …/backups/export/export`) in das Export-Verzeichnis von nexusd (`<state>/exports`, Verzeichnis 0700, Dateien 0600). Der Datenstrom wird beim Schreiben mit SHA-256 gehasht und auf `ExportMaxBytes` (8 GiB je Export) begrenzt; die Hilfsinstanz wird in jedem Fall gelöscht. Der Einmal-Token liegt nur als Hash neben der Datei. **Aufbewahrung:** ein Export gilt 1 Stunde; abgelaufene Dateien, verwaiste Dateien und – über `ExportMaxTotal` (24 GiB) hinaus – die ältesten Exporte werden bei jedem Export-/Abruf-Aufruf entfernt. `GET /v1/exports/<id>` **streamt** aus der Datei (`Content-Length`, kein Puffern im Speicher); nach vollständigem Lesen wird der Export gelöscht (ein abgebrochener Abruf kann bis zum Ablauf wiederholt werden). Der Quell-Schnappschuss wird nur gelesen (ADR-0017: nichts wird zerstört, kein geschützter Schnappschuss nötig).
- **`cell.import`**: der Strom wird in eine temporäre Datei geholt (Hash und Größe geprüft, `transfer.FetchTo`), dann wird der Tarball geprüft (gzip, nur Einträge unter `backup/`, keine absoluten oder `..`-Namen, keine Links aus dem Backup heraus, `backup/index.yaml` vorhanden, Instanztyp passt zur gewünschten `isolation`) und über die Incus-Import-API angelegt. Danach bekommt die Zelle neue Adresse, Isolationsmarke, Bezeichnung, Grenzen, gefilterte und portisolierte Netzwerkkarte; Löschmarke, Quarantäne und Schnappschuss-Marken der Quelle werden geleert. Existiert der Name, `cell.exists` (409) vor jedem Abruf.
- **`cell.clone`**: Incus-Kopie aus `<Zelle>/<Schnappschuss>` mit neuer Adresse/Bezeichnung/Grenzen (nur Projekt-Container). **Geheimnisse werden nie kopiert:** die Umgebungsdateien der Dienste (`/etc/opennexus/env`) werden entfernt; ohne `copyData` werden die Datenbankdienste der Kopie samt Daten gelöscht (`database.delete`). Die Kopie wird gestartet.
- **`platform.cell.ensure` Rolle `scan`**: Zelle `p-scan` (Adresse `.6`, Standardgrenzen 2 CPU, 2048 MB, 10 GB: ClamAV lädt die Signaturen in den Speicher) mit Debian-Paketen `clamav`, `clamav-freshclam`, `yara` (apt in der Zelle). Der Dienst `clamav-freshclam` prüft 24 Mal am Tag auf neue Signaturen; die erste Aktualisierung läuft bei der Einrichtung. Marker `/var/lib/opennexus/scan-ready`; erneuter Aufruf ändert nichts.
- **`malware.*`**: Die Dateien kommen über die **Incus-Datei-API** (Auflisten per `find` mit festem Argumentvektor in der Zielzelle, Lesen je Datei über `GET …/files`) in ein Verzeichnis je Scan in `p-scan` (`/var/lib/nexus-scan/<scanId>`, Dateinamen sind Zähler mit Endung, nie Pfade der Kunden); `clamscan`/`yara` lesen dort. Es wird **nichts** in `p-scan` eingehängt (kein gemeinsames Laufwerk, nichts auf dem Host), das Ziel wird nur gelesen, die Kopie wird am Ende gelöscht. Vor dem Scan entsteht ein geschützter Schnappschuss (`auto:malware.scan`, ADR-0017); `snapshotId` nennt ihn. Grenzen: Dateien über 64 MiB werden nicht gezogen (`filesSkipped.maxFileSize`), ein Scan zur Zeit (weitere `queued`, höchstens 16), Zeitüberschreitung beendet `clamscan`/`yara` in `p-scan`. Der Scanzustand liegt im Zustandsverzeichnis (`<state>/malware/<scanId>.json`) und übersteht einen Neustart (ein laufender Scan gilt danach als `failed`). YARA-Regeln: eingebaute Menge `opennexus-webshells`. **Quarantäne:** Hash prüfen (`malware.hash_mismatch`), Datei nach `p-scan:/var/lib/nexus-quarantine/<id>.blob` (0400, root) mit Metadaten (Zelle, Pfad, Rechte, Eigentümer), erst danach aus der Zelle entfernen; `restore` stellt Eigentümer und Rechte wieder her (ohne Ausführbarkeit bei `keepNonExecutable`, `malware.restore_target_exists`), `delete` löscht nur die Kopie in `p-scan`. `malware.quarantine.move` ist mit `Protect` registriert: nexusd legt vor dem Entfernen einen geschützten Schnappschuss an (ADR-0017). `malware.signatures.update`: `freshclam` in `p-scan` (mit `mirrorUrl`: eigene Konfigurationsdatei mit `DatabaseMirror`).
- Nicht umgesetzt: `concurrency` wirkt nicht (ein Scanprozess).

## Backends

| Backend | Zweck | Status |
|---|---|---|
| `fake` | Entwicklung und Tests; Zustand als JSON-Datei | lauffähig |
| `incus` | Zellen über Incus-REST (Unix-Socket), Snapshots über ZFS/Incus | Gerüst, ungetestet bis Stufe 0 auf echtem Host |
| `caddy` | Routen über Caddy-Admin-API | Gerüst, ungetestet |


## Datenbank-Verwaltung im Browser (`dbadmin.*`)

| op | args | result |
|---|---|---|
| `dbadmin.start` | `{cell, service, tool:"phpmyadmin"\|"adminer", sessionToken (32+ Zeichen, nur Hash wird gespeichert), ttlSeconds (≤ 28800), idleSeconds, readOnly:bool, credentialRef}` | `{listenPort, startedAt}` |
| `dbadmin.stop` | `{cell, service}` | `{}` |

Das Werkzeug läuft **in der Zelle der Umgebung** aus einem festgeschriebenen Image/Paket (Store, Prüfsumme), gebunden nur an die Zellenadresse. Die Edge leitet `/dbadmin/<token>/` an die Zelle weiter, nexusd legt die Route mit `dbadmin.start` im Edge-Caddy an (`@id nexus-session.dbadmin.<zelle>.<service>`, Pfad `/dbadmin/<token>/*` auf jeder Host-Adresse, Ziel `<zellenadresse>:<listenPort>`, **vor** den Kundenrouten und nach der Sperre für das Zellennetz) und entfernt sie mit `dbadmin.stop`, bei Ablauf oder Leerlauf. Die **Prüfung des Token-Hashes** macht der Router in der Zelle (er speichert nur den Hash und setzt ein Sitzungs-Cookie); die Edge versteckt das Werkzeug zusätzlich hinter dem nicht erratbaren Pfad. Der Pfad bleibt unverändert. Ohne laufende Edge-Zelle (Entwicklung) entfällt die Route. Dieselbe Mechanik (`/webmail/<token>/`, `@id nexus-session.webmail.…`) ist für die Roundcube-Sitzung der Mail-Zelle vorbereitet; es gibt noch **keine** Operation, die sie auslöst (Mail-Zelle: Arbeitsplan Q10). **Auf echtem Host ungetestet** (Admin-API-Mock). Weiterleitung für Terminal und Dateien: „Stream-Relay“. Die Anmeldung an der Datenbank setzt nexusd über die Konfiguration des Werkzeugs (`signon`/Login-Plugin) mit dem in der Zelle hinterlegten Dienstpasswort – das Passwort verlässt die Zelle nicht und steht nie im Op-Body. `readOnly` nutzt einen eigenen DB-Benutzer mit `SELECT`. Nach `idleSeconds` ohne Anfrage oder nach `ttlSeconds` beendet nexusd das Werkzeug selbst.
