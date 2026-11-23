# Vertrag: nexusd-Operationen

`nexusd` nimmt ausschließlich **signierte, typisierte** Operationen an. Kein Shell-Durchreichen, keine Geschäftslogik.

## Transport

- `POST /v1/ops` — HTTP/1.1, JSON. Produktion: Unix-Socket `/run/nexusd/nexusd.sock`; Entwicklung: `127.0.0.1:7701`.
- `GET /v1/health` — unsigniert, liefert `{"ok":true}` (nur Lebenszeichen, keine Daten).

### Anfrage

```json
{ "requestId": "01J…", "op": "cell.create", "args": { … } }
```

Header:

| Header | Inhalt |
|---|---|
| `X-Nexus-Timestamp` | Unix-Sekunden |
| `X-Nexus-Signature` | Base64(Ed25519-Signatur über `timestamp + "\n" + rohBody`) |

Prüfung in nexusd:

1. Signatur gegen konfigurierte öffentliche Schlüssel (`trusted_keys`, PEM/SPKI).
2. Zeitstempel max. ±60 s Abweichung.
3. `requestId` (max. 64 Zeichen) wird 10 min gemerkt, gebunden an den SHA-256 des rohen Bodys: gleiche `requestId` + gleicher Body → gespeicherte Antwort erneut (Idempotenz, Replay-Schutz); gleiche `requestId` + anderer Body → `request.conflict` (409). Antworten mit Status 5xx (z. B. `backend.error`) werden nicht gemerkt, der Retry wird erneut ausgeführt.
4. Unbekannte `op`, unbekannte Felder oder Daten nach dem JSON-Objekt (Envelope und `args`) → Fehler `op.invalid`.

Aufrufer SOLLTEN die `requestId` pro logischem Schritt deterministisch ableiten (die Control Plane nutzt `<jobId>:<step>:<attempt-independent>`, also ohne Versuchszähler), damit Wiederholungen idempotent sind.

### Antwort

```json
{ "ok": true,  "result": { … } }
{ "ok": false, "error": { "code": "cell.not_found", "message": "cell 'p-shop' not found" } }
```

Neue Fehlercodes dieser Operationen: `service.not_found` (404), `workload.busy` (409), `database.exists` (409), `database.not_found` (404), `export.not_found` (404), `node.not_joined` (409).

`error.code` ist ein stabiler Schlüssel (siehe [i18n.md](i18n.md)); `message` ist nur für Logs (Englisch).
HTTP-Status: 200 bei `ok`, 400 Validierung, 401 Signatur, 404 unbekannte Ressource, 409 Konflikt, 500 Backend.

## Namen

Zellnamen: `^[a-z][a-z0-9-]{0,39}[a-z0-9]$` (2–41 Zeichen, kein Bindestrich am Ende). **Servicenamen** (`service`, ein Service innerhalb einer Zelle) haben dieselbe Regel und sind nur innerhalb ihrer Zelle eindeutig. Ein Abonnement ist eine Zelle, jeder Service des Abonnements ein `service` in dieser Zelle. Hostnamen: gültiger DNS-Name in Kleinbuchstaben. `source.git`: nur `https://…` oder `ssh://…` mit Host (kein `file:`, `ext::`, lokale Pfade, kein führendes `-`); `source.ref`: nicht leer, kein führendes `-`, keine Leerzeichen/Steuerzeichen, kein `..`.

## Operationen

| op | args | result |
|---|---|---|
| `host.info` | – | `{hostname, version, channel, uptimeSeconds, cpuCount, memoryTotalMB, memoryUsedMB, backend}` |
| `host.health` | – | `{ok, checks:[{name, ok, detail}]}` |
| `cell.create` | `{name, isolation:"standard"\|"hardened"\|"dedicated", limits:{cpu, memoryMB, diskGB}}` | `Cell` |
| `cell.delete` | `{name}` | `{}` |
| `cell.start` / `cell.stop` | `{name}` | `Cell` |
| `cell.list` | – | `{cells:[Cell]}` |
| `route.set` | `{host, cell, service, port}` | `Route` |
| `route.delete` | `{host}` | `{}` |
| `route.list` | – | `{routes:[Route]}` |
| `snapshot.create` | `{cell, label}` | `Snapshot` |
| `snapshot.list` | `{cell}` | `{snapshots:[Snapshot]}` |
| `snapshot.restore` | `{cell, id}` | `{}` |
| `snapshot.delete` | `{cell, id}` | `{}` |
| `cell.export` | `{name, snapshotId}` | `{exportId, sizeBytes, sha256, transferToken, expiresAt}` |
| `cell.import` | `{name, isolation, limits:{cpu, memoryMB, diskGB}, from:{address, exportId, transferToken, sha256}}` | `Cell` |
| `workload.deploy` | `{cell, service, kind, runtime, source:{git, ref}\|null, image:{name, tag}\|null, catalog:{id, inputs}\|null, port (1–65535)\|null, env:{KEY:value}}` | `{revision, startedAt, finishedAt}` |
| `workload.logs` | `{cell, service, lines (1–1000)}` | `{lines:[{time, stream, text}]}` |
| `workload.start` / `workload.stop` / `workload.restart` | `{cell, service}` | `WorkloadStatus` |
| `workload.status` | `{cell, service}` | `WorkloadStatus` |
| `workload.delete` | `{cell, service, purgeData:bool}` | `{}` |
| `database.create` | `{cell, service, engine:"mariadb"\|"postgres", version, database}` | `{host, port, database, username, password}` |
| `database.delete` | `{cell, service}` | `{}` |
| `database.rotate_password` | `{cell, service}` | `{password, rotatedAt}` |
| `node.info` | – | `NodeInfo` |
| `system.update.apply` | `{version}` | `{previous, staged, rebootRequired}` |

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

### Node verbinden und mehrere nexusd

Die Control Plane spricht mit **einer nexusd-Instanz je Node**. Der lokale Node (auf dem die Control Plane läuft) nutzt den Unix-Socket (`NEXUS_NEXUSD_URL`), jeder verbundene Worker eine HTTP-URL im WireGuard-Netz (`http://<wg-ip>:7701`, gespeichert als `Node.address`; nexusd lauscht dort nur auf der WireGuard-Schnittstelle). Die Anfragen werden mit demselben Control-Plane-Schlüssel signiert (Abschnitt „Anfrage“); jeder Node hat die öffentlichen Schlüssel der Control Plane in `trusted_keys`. `requestId`-Idempotenz gilt je Instanz; die Control Plane leitet `requestId` aus `<jobId>:<step>` ab, Schritte gegen verschiedene Nodes haben dadurch verschiedene Schritte. Zellnamen sind plattformweit eindeutig (= `slug` des Abonnements); der Platzierungs-Soll steht in der Control Plane (`Subscription.nodeId`), nexusd kennt nur seine eigenen Zellen.

Ablauf „Node verbinden“ (ohne SSH, [ADR-0003](../docs/decisions/adr-0003-agent-not-ssh.md)):

1. Betreiber erzeugt ein Einmal-Token (`POST /api/v1/system/nodes/join-tokens`: Rollen, Ablauf, Standard 60 min). Die Antwort enthält Token und Installationsbefehl einmalig; gespeichert wird nur der Hash.
2. Auf dem neuen Server (gleiches Image im Modus „Worker“) läuft `nexusd join --panel <https-url> --token <token>`. Das ist ein lokales Kommando, **keine** signierte Operation. nexusd erzeugt lokal ein Ed25519-Schlüsselpaar (Identität) und ein WireGuard-Paar; private Schlüssel verlassen den Node nie.
3. nexusd ruft `POST /api/v1/nodes/register` (TLS zur Control Plane, ohne Bearer) mit Token, öffentlichem Ed25519-Schlüssel, öffentlichem WireGuard-Schlüssel, optional Endpoint und Host-Infos.
4. Die Control Plane verbraucht das Token atomar (einmalig, nicht abgelaufen), legt den Node an (Status `joining`), **fügt den öffentlichen Ed25519-Schlüssel des Nodes zur Liste vertrauter Node-Identitäten hinzu**, vergibt eine WireGuard-Adresse und antwortet mit WireGuard-Konfiguration, dem öffentlichen Control-Plane-Schlüssel und der Adresse, auf der nexusd lauschen soll.
5. nexusd konfiguriert WireGuard, trägt den Control-Plane-Schlüssel in `trusted_keys` ein (einziger Moment, in dem Vertrauen über TLS statt über Signatur entsteht) und startet den Listener auf der WireGuard-Adresse.
6. Die Control Plane ruft `node.info` über WireGuard auf, vergleicht `publicKey` mit dem registrierten Schlüssel (Pinning; Abweichung: Node bleibt `joining`, Ereignis `node.offline` mit `reason: key_mismatch`), setzt den Node auf `online` und löst `node.joined` aus. Danach pollt die Control Plane `host.health` regelmäßig; keine Antwort über 3 Intervalle → `offline` und `node.offline`.

`node.info` liefert die Identität des Hosts. Als einzige Operation darf sie auch ein noch nicht verbundener Worker beantworten (nur gegenüber dem Schlüssel, der beim `join` eingetragen wurde).

### Zellen-Umzug

`subscription.move` nutzt `snapshot.create` auf dem Quell-Node, `cell.export` (Quell-nexusd stellt den Snapshot als Datenstrom unter `GET /v1/exports/{exportId}` bereit; Header `X-Nexus-Transfer-Token`, Einmal-Token, Ablauf 1 h, nur über WireGuard), `cell.import` auf dem Ziel (zieht den Strom, prüft `sha256`, legt Zelle an), `route.set` auf dem Ziel, `route.delete`/`cell.delete` auf der Quelle. `GET /v1/exports/{exportId}` ist die einzige nicht über `POST /v1/ops` laufende Datenverbindung und die einzige Ausnahme von der Signaturpflicht (Autorisierung durch das Transfer-Token).

Typen:

```text
Cell     {name, state:"running"|"stopped"|"sleeping", isolation, limits:{cpu, memoryMB, diskGB}, createdAt}
Route    {host, cell, service, port, tls:"pending"|"active"}
WorkloadStatus {service, kind:"website"|"app"|"catalog"|"database", state:"running"|"stopped"|"starting"|"failed"|"absent", health:"healthy"|"unhealthy"|"unknown", revision, startedAt, restarts}
NodeInfo {hostname, version, channel, backend, publicKey (Ed25519, SPKI-PEM), wireguardPublicKey, mode:"standalone"|"worker", joined:bool, cpuCount, memoryTotalMB, uptimeSeconds}
Snapshot {id, cell, label, createdAt, sizeBytes}
```

Zeitangaben: RFC 3339, UTC.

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
| Service-Namen | gleiche Regel wie Zellnamen (2–41 Zeichen) |
| Health beim Start | `state: starting` meldet `health: unknown` |

## Backends

| Backend | Zweck | Status |
|---|---|---|
| `fake` | Entwicklung und Tests; Zustand als JSON-Datei | lauffähig |
| `incus` | Zellen über Incus-REST (Unix-Socket), Snapshots über ZFS/Incus | Gerüst, ungetestet bis Stufe 0 auf echtem Host |
| `caddy` | Routen über Caddy-Admin-API | Gerüst, ungetestet |
