# Komponente: nexusd

Host-Agent — einziger privilegierter Prozess. Eine statische Go-Binärdatei, nur Standardbibliothek.

| | |
|---|---|
| Status | Stufe 0 — `fake`-Backend lauffähig (Entwicklung); `incus`-Backend läuft auf der Test-VM (Debian 13), Abnahme der einzelnen Bausteine laut [docs/status.md](../../docs/status.md) |
| Vertrag | [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md) (verbindlich) |
| Architektur | [docs/architecture/agent-nexusd.md](../../docs/architecture/agent-nexusd.md) |

## Zweck

Nimmt **signierte, typisierte** Operationen über `POST /v1/ops` an (Zellen, Routen, Snapshots, Services, Datenbanken, Export/Import, Node-Identität, Systemupdate) und führt sie über ein Backend aus. `GET /v1/health` ist unsigniert und liefert nur `{"ok":true}`. `GET /v1/exports/{exportId}` ist die einzige weitere Verbindung (Zellen-Umzug, Transfer-Token statt Signatur).

## Operationen

Verbindlich ist [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md); hier die Übersicht.

| Gruppe | Operationen | Hinweise |
|---|---|---|
| Host | `host.info`, `host.health`, `node.info` | `node.info`: Identität (Ed25519-Schlüssel SPKI-PEM, WireGuard-Schlüssel, `mode`, `joined`) |
| Zellen | `cell.create`, `cell.delete`, `cell.start`, `cell.stop`, `cell.list` | |
| Routen | `route.set`, `route.delete`, `route.list` | je **Service**: `{host, cell, service, port}`; unbekannter Service → `service.not_found` |
| Snapshots | `snapshot.create`, `.list`, `.restore`, `.delete` | im fake-Backend enthält ein Snapshot den Service-Zustand der Zelle |
| Umzug | `cell.export`, `cell.import`, `GET /v1/exports/{id}` | Transfer-Token: einmalig, 1 h gültig, Header `X-Nexus-Transfer-Token` |
| Services | `workload.deploy` (`service`, `kind`: website/app/catalog), `.logs`, `.start`, `.stop`, `.restart`, `.status`, `.delete` | mehrere Services je Zelle, jeweils eigener Zustand und eigene Logs |
| Datenbanken | `database.create`, `.delete`, `.rotate_password` | Passwort nur in der Antwort von `create` bzw. `rotate_password`, nie in Logs/Status |
| Datenbank im Browser | `dbadmin.start`, `dbadmin.stop` | phpMyAdmin/Adminer je Datenbank in der Zelle; Token nur als Hash gemerkt, nie das Datenbank-Passwort im Op (nur `credentialRef`); Fake-Backend lauffähig, Incus-Backend Gerüst, ungetestet |
| System | `system.update.apply` | |
| Terminal und Dateiströme | `terminal.open`, `files.download.prepare`, `files.upload.prepare` | Einmal-Tickets (60 s, nur SHA-256 gemerkt); die Bytes laufen unsigniert (Ticket statt Signatur) über `GET /v1/terminal/{ticket}` (WebSocket), `GET`/`PUT /v1/files/{ticket}` an den Stream-Relay (`nexus-relay`, siehe unten). Terminal = Incus-Exec-WebSocket, fester Argumentvektor `["/bin/bash","-l"]`, Projektbenutzer, in der Zelle (zweite Shell-Ausnahme, vom Build-Test gepinnt). Incus nur gegen den Mock getestet |
| Store-Skripte (ADR-0018) | `store.script.run` | zweite geprüfte Ausnahme zu „keine Shell“ (neben dem Terminal): Skriptinhalt samt SHA-256 im signierten Body, root-eigene Datei 0755 in der Zelle, fester Argumentvektor als Projektbenutzer, Ausgabe geschwärzt und gekürzt, `uninstall` mit geschütztem Schnappschuss. Incus-Umsetzung nur gegen den Mock getestet. Lange Skripte: `store.script.start` / `.status` / `.cancel` (abgelöst in der Zelle, Zustand im Laufverzeichnis, idempotent über `runId`, hält die Sperre nicht) |

### Stream-Relay (`nexus-relay`)

Zweites Programm desselben Go-Moduls (`cmd/nexus-relay`, Paket `internal/relay`; teilt Signaturprüfung, Schlüsselformat und den WebSocket-Baustein `internal/ws` mit nexusd), das neben der Control Plane läuft: Terminal-WebSocket und binärer Datei-Up-/Download zwischen Browser und nexusd. Es führt **nichts** aus und berührt **kein Dateisystem**. Die Control Plane meldet jeden Strom signiert an (`POST /v1/streams`: Art, **SHA-256 des Browser-Tokens**, Knotenadresse, nexusd-Ticket, Grenzen); der Browser ruft `GET /ws/terminal/<token>`, `GET /stream/download/<token>` oder `POST /stream/upload/<token>` auf (einmalig, 60 s). Grenzen: Upload `maxBytes` (Relay und nexusd), Origin-Prüfung, nur Adressen aus Loopback/privaten Bereichen oder Unix-Sockets als Knoten. Verbindlich: [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md), Abschnitt „Stream-Relay“. Starten: `make run-dev-relay` (Port 7720). Auf echtem Host ungetestet.

Neue Fehlercodes: `service.not_found` (404), `database.not_found` (404), `export.not_found` (404), `workload.busy` (409), `database.exists` (409), `node.not_joined` (409). Zusätzlich `auth.invalid_transfer_token` (401) am Export-Endpunkt.

## Festung (Phase 3)

Alles Folgende ist im `fake`-Backend vollständig umgesetzt und getestet; `incus` läuft auf der Test-VM; nicht alle Operationen sind dort gleich weit (offener Stand: [docs/status.md](../../docs/status.md), Abschnitt 5).

| Thema | Umsetzung |
|---|---|
| Namen (N14) | Zellen `c-<ulid>`, Services `s-<ulid>`, Builds `b-<ulid>`; `label` (Muster `^[A-Za-z0-9 ._-]{0,64}$`) nur Anzeige. Alte Anzeigenamen als Kennung führen zu `args.invalid` |
| Akteur | `X-Nexus-Actor` (`<typ>:<id>[;obo=<id>]`) steckt in der Signatur: `ts \n actor \n body` (bei `GET`: Request-URI); fehlt oder ungültig: `401 actor.invalid` |
| Ereignisse | jede Antwort trägt `event`; lokales, per SHA-256 verkettetes Protokoll `<state-dir>/events.log`; `GET /v1/events?after=&limit=` (nur `system:ingest`, Antwort `{ok, events, lastSeq, headHash}`); `nexusd events verify` prüft die Kette |
| Zweite Signatur (N5) | WebAuthn-Prüfung (ECDSA P-256 / Ed25519) für `cell.purge`, `snapshot.delete`, `node.decommission`, `host.keys.rotate`; Genehmiger über `approvers.json` bzw. `nexusd approver add\|list\|remove` (lokal, nie per Operation) |
| Ratenbegrenzung | zerstörende Operationen höchstens 10/h/Node, persistiert (`destructive-ratelimit.json`); `--destructive-limit` kann nur senken |
| Löschen | `cell.delete` markiert nur (`pending_deletion`, `purgeAfter`, Standard 7 Tage, `--purge-grace`, mindestens 24 h); `cell.undelete`; `cell.purge` erst danach |
| Festungs-Ops | `cell.egress.set` (Port 25 immer `egress.port25_forbidden`), `cell.quarantine`/`release`, `cell.update_limits`, `cell.clone`, `cell.compare`, `compose.check`, `node.baseline`/`isolate`/`release`, `snapshot.diff`, `snapshot.create` mit `quiesce`, `build.run` (Warteschlange, Grenzen), `workload.restart` mit `env`, Deploy-Prüfung (N10), `host.keys.rotate` |
| N4 | Schema und Fuzz-Ziel je Op (`FuzzArgs_<op>`), Build-Test `internal/nosh` (kein `os/exec`, keine Shell) |

Befehle (lokal, Konsole):

```text
nexusd approver add --name Alice --credential-id <id> --public-key key.pem --rp-id panel.example.com --origin https://panel.example.com
nexusd approver list
nexusd approver remove --credential-id <id>
nexusd events verify --state-dir /var/lib/nexusd
```

Entwicklung: `NEXUSD_FAKE_FAIL_SERVICE=<cell>/<service>` lässt die Deploy-Prüfung dieses Services scheitern (`rolled_back`); die Build-Refs `fake-oom`, `fake-timeout`, `fake-fail` simulieren Ausgänge von `build.run`.

Tests: `make test` (vet, alle Tests inklusive Fuzz-Seed-Korpora, 1 s Fuzzing je Ziel); `make fuzz FUZZTIME=10s` fuzzt länger; `make fuzz-gen` erzeugt Fuzz-Ziele und Korpus neu (nach einer neuen Op).

## Was nexusd bewusst nicht tut

- Keine Shell, keine freien Kommandos, kein SSH — jede Operation ist ein fester Typ mit validierten Argumenten.
- Keine Geschäftslogik (Tarife, Nutzer, Abrechnung, Entscheidungen) — die liegt im Control Plane.
- Keine eigene Benutzerverwaltung; Authentifizierung ausschließlich per Signaturprüfung.
- Kein Hilfsbefehl zum Signieren von Anfragen.

## Bauen, starten, testen

```sh
make build      # bin/nexusd (CGO_ENABLED=0)
make test       # go vet + go test
make run-dev    # erzeugt Schlüssel in ./.dev/, startet fake-Backend auf 127.0.0.1:7701
```

Schlüsselpaar erzeugen (Ed25519; privater Schlüssel PKCS#8-PEM, öffentlicher SPKI-PEM — direkt mit PHP `openssl_sign` nutzbar):

```sh
nexusd keygen --out <dir>    # nexusd-client.key + nexusd-client.pub; überschreibt nie
```

Den öffentlichen Schlüssel in die `trusted-keys`-Datei legen (mehrere PEM-Blöcke erlaubt); den privaten Schlüssel erhält das Control Plane.

## Node verbinden (`nexusd join`)

Ein frischer Worker wird **ohne SSH** verbunden: ein lokales Kommando (keine signierte Operation) tauscht ein Einmal-Token gegen Vertrauen.

```sh
nexusd join --control-plane https://panel.example.com --token nxjt_…
nexusd --mode worker          # lauscht danach auf der zugewiesenen WireGuard-Adresse
```

Optionen: `--state-dir`, `--trusted-keys`, `--hostname`, `--endpoint`, `--insecure-dev` (erlaubt `http://`, **nur Entwicklung**; ohne Flag wird `http://` abgelehnt, bevor etwas gesendet oder erzeugt wird). `--panel` ist ein Alias für `--control-plane`; das Token kann auch über `NEXUSD_JOIN_TOKEN` kommen. Die URL ist die Basis ohne `/api/v1`.

```text
 Betreiber (Panel)            Control Plane                 neuer Worker (nexusd)
 ─────────────────            ─────────────                 ─────────────────────
 Join-Token erzeugen ───────► Token (nur Hash gespeichert)
 Token + Befehl anzeigen ◄───
                                                            nexusd join --control-plane … --token …
                                                            1. Ed25519- und WireGuard-Schlüssel erzeugen (falls fehlend)
                              POST /api/v1/nodes/register ◄─ 2. Token + öffentliche Schlüssel + Host-Infos (HTTPS)
                              Token atomar verbrauchen,
                              Node anlegen (joining),
                              Node-Schlüssel vertrauen
                              201 {nodeId, wireguard,        ─► 3. Control-Plane-Schlüssel → trusted-keys.pem,
                                   controlPlanePublicKey,          nodeId → <state-dir>/node.json,
                                   nexusdListen}                   WireGuard-Parameter → wireguard.json
                                                            nexusd --mode worker (Listener auf nexusdListen)
                              node.info über WireGuard ────► Schlüssel-Pinning, Node → online
```

Im State-Verzeichnis liegen `node.key`/`node.pub` (Ed25519), `wireguard.key` (privat, 0600), `wireguard.json` und `node.json` (existiert erst nach erfolgreichem Join). Private Schlüssel verlassen den Node nie; das Token wird nicht gespeichert und nicht geloggt. WireGuard selbst richtet das Host-Image anhand von `wireguard.json` ein (nexusd startet keine Hilfsprogramme).

Im Modus `worker` beantwortet ein nicht verbundener Node nur `node.info`; alle anderen Operationen liefern `node.not_joined` (409).

## Mehrere Nodes in der Entwicklung

```sh
make run-dev          # Node 1: 127.0.0.1:7701, Zustand in ./.dev/state
make run-dev-node2    # Node 2: 127.0.0.1:7702, Zustand in ./.dev/node2, vertraut demselben Dev-Client-Schlüssel
```

Beide laufen mit dem fake-Backend und je eigener Identität. Ein Zellen-Umzug lässt sich damit durchspielen: `cell.export` auf Node 1 liefert `exportId`, `transferToken`, `sha256`; `cell.import` auf Node 2 mit `from.address` `127.0.0.1:7701` zieht den Strom.

## Konfiguration

Flag oder Umgebungsvariable (Flag gewinnt).

| Flag | Variable | Standard |
|---|---|---|
| `--listen` | `NEXUSD_LISTEN` | `127.0.0.1:7701` (auch `unix:/run/nexusd/nexusd.sock`) |
| `--backend` | `NEXUSD_BACKEND` | `fake` (`fake` \| `incus`) |
| `--state-dir` | `NEXUSD_STATE_DIR` | `/var/lib/nexusd` (fake: `state.json`) |
| `--trusted-keys` | `NEXUSD_TRUSTED_KEYS` | `/etc/nexusd/trusted-keys.pem` |
| `--incus-socket` | `NEXUSD_INCUS_SOCKET` | `/var/lib/incus/unix.socket` |
| `--caddy-admin` | `NEXUSD_CADDY_ADMIN` | `http://127.0.0.1:2019` |
| `--mode` | `NEXUSD_MODE` | `standalone` (`standalone` \| `worker`) |

Ist der Node verbunden und weder `--listen` noch `NEXUSD_LISTEN` gesetzt, lauscht nexusd auf der von der Control Plane zugewiesenen Adresse (`node.json`).

## Backends

| Backend | Status |
|---|---|
| `fake` | lauffähig, getestet; Zustand als JSON-Datei (atomar geschrieben), Routen sofort `tls: active`, `system.update.apply` simuliert den Neustart. Services mit eigenem Zustand und Logs (append-only Ringpuffer, 1000 Zeilen, echte Zeitstempel, neue Zeilen nur bei Ereignissen wie Deploy/Start/Stop — dadurch stabil für `logs -f`). Nach Deploy/Start 2 s `starting`, danach `running`/`healthy`. Datenbankpasswörter werden nur als Hash gespeichert. Exporte liegen im Speicher (JSON-Schnappschuss des Zellenzustands). |
| `incus` | Zellen, Egress (nftables über `internal/hostexec`), Plattform-Edge (Caddy), Tunnel-Ingress, Workloads (static, php, Node.js), Dateimanager, Schnappschüsse; **nur gegen einen Incus-Mock getestet**, Abnahme = erster Lauf auf dem Host. Seit Q4 zusätzlich (ebenfalls nur Mock-getestet): `php` in `workload.deploy` (FPM-Pool), `cron.set`/`cron.run` (Crontab und Wrapper in der Zelle), `edge.pages.set` (Seiten und Fehlerroute in `p-edge`, `route.set` mit `page`), Sitzungsrouten `/dbadmin/<token>/` (und vorbereitet `/webmail/<token>/`) im Edge, `terminal.open` und die Dateiströme. Nicht umgesetzt: Export/Import, Klonen, Quarantäne, DNS, Mail, `edge.*` (Zertifikate), `runtime.*`, `package.*`, freie Startbefehle für Node. Siehe [docs/betrieb/entwicklungs-host.md](../../docs/betrieb/entwicklungs-host.md) |
| Caddy-Routen | Caddy in der Plattformzelle `p-edge` (Debian-Paket), Admin-API über Unix-Socket auf dem Host; Upstream `<Zellenadresse>:<Port>` |

### Fehlerfall simulieren (nur Entwicklung)

Über Operationen gibt es bewusst keinen Weg, einen Fehler zu erzwingen. Das fake-Backend liest dafür die Umgebungsvariable `NEXUSD_FAKE_FAIL_SERVICE=<zelle>/<service>`; dieser Service meldet nach der Startphase `state: failed`, `health: unhealthy`. **Nur für die Entwicklung**, nicht für Produktion oder Tests gegen echte Backends:

```sh
NEXUSD_FAKE_FAIL_SERVICE=p-shop/web make run-dev
```

## Sicherheit

- Jede Anfrage trägt `X-Nexus-Timestamp` und `X-Nexus-Signature` (Base64-Ed25519 über `timestamp + "\n" + rohBody`); geprüft wird gegen alle Schlüssel aus `trusted-keys`, zuerst die Signatur, dann der Zeitstempel.
- Zeitfenster ±60 s (`auth.stale_timestamp`).
- `requestId` (max. 64 Zeichen) wird 10 min gemerkt; eine Wiederholung liefert die gespeicherte Antwort ohne erneute Ausführung (Idempotenz, Replay-Schutz). Der Cache liegt im Speicher und geht beim Neustart verloren — das Zeitfenster begrenzt das Restrisiko.
- Unbekannte `op` oder unbekannte Felder werden abgelehnt (`op.invalid`); Argumente werden strikt dekodiert und validiert (`args.invalid`). Body max. 1 MiB.
- Operationen laufen serialisiert; es wird nie eine Shell gestartet.
- Signaturen und Schlüssel werden nicht geloggt (JSON-Logs über `log/slog`).
- Produktion: Unix-Socket (Modus `0660`); nicht auf einer öffentlichen Schnittstelle lauschen.
