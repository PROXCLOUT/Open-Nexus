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

`error.code` ist ein stabiler Schlüssel (siehe [i18n.md](i18n.md)); `message` ist nur für Logs (Englisch).
HTTP-Status: 200 bei `ok`, 400 Validierung, 401 Signatur, 404 unbekannte Ressource, 409 Konflikt, 500 Backend.

## Namen

Zellnamen: `^[a-z][a-z0-9-]{0,39}[a-z0-9]$` (2–41 Zeichen, kein Bindestrich am Ende). Hostnamen: gültiger DNS-Name in Kleinbuchstaben. `source.git`: nur `https://…` oder `ssh://…` mit Host (kein `file:`, `ext::`, lokale Pfade, kein führendes `-`); `source.ref`: nicht leer, kein führendes `-`, keine Leerzeichen/Steuerzeichen, kein `..`.

## Operationen

| op | args | result |
|---|---|---|
| `host.info` | – | `{hostname, version, channel, uptimeSeconds, cpuCount, memoryTotalMB, memoryUsedMB, backend}` |
| `host.health` | – | `{ok, checks:[{name, ok, detail}]}` |
| `cell.create` | `{name, isolation:"standard"\|"hardened"\|"dedicated", limits:{cpu, memoryMB, diskGB}}` | `Cell` |
| `cell.delete` | `{name}` | `{}` |
| `cell.start` / `cell.stop` | `{name}` | `Cell` |
| `cell.list` | – | `{cells:[Cell]}` |
| `route.set` | `{host, cell, port}` | `Route` |
| `route.delete` | `{host}` | `{}` |
| `route.list` | – | `{routes:[Route]}` |
| `snapshot.create` | `{cell, label}` | `Snapshot` |
| `snapshot.list` | `{cell}` | `{snapshots:[Snapshot]}` |
| `snapshot.restore` | `{cell, id}` | `{}` |
| `snapshot.delete` | `{cell, id}` | `{}` |
| `workload.deploy` | `{cell, runtime:"static"\|"php"\|"php-legacy"\|"compose", source:{git, ref}\|null}` | `{revision, startedAt, finishedAt}` |
| `workload.logs` | `{cell, lines (1–1000)}` | `{lines:[{time, stream, text}]}` |
| `system.update.apply` | `{version}` | `{previous, staged, rebootRequired}` |

Typen:

```text
Cell     {name, state:"running"|"stopped"|"sleeping", isolation, limits:{cpu, memoryMB, diskGB}, createdAt}
Route    {host, cell, port, tls:"pending"|"active"}
Snapshot {id, cell, label, createdAt, sizeBytes}
```

Zeitangaben: RFC 3339, UTC.

## Backends

| Backend | Zweck | Status |
|---|---|---|
| `fake` | Entwicklung und Tests; Zustand als JSON-Datei | lauffähig |
| `incus` | Zellen über Incus-REST (Unix-Socket), Snapshots über ZFS/Incus | Gerüst, ungetestet bis Stufe 0 auf echtem Host |
| `caddy` | Routen über Caddy-Admin-API | Gerüst, ungetestet |
