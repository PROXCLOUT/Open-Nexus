# Komponente: nexusd

Host-Agent — einziger privilegierter Prozess. Eine statische Go-Binärdatei, nur Standardbibliothek.

| | |
|---|---|
| Status | Stufe 0 — `fake`-Backend lauffähig, `incus`/Caddy-Gerüst ungetestet |
| Vertrag | [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md) (verbindlich) |
| Architektur | [docs/architecture/agent-nexusd.md](../../docs/architecture/agent-nexusd.md) |

## Zweck

Nimmt **signierte, typisierte** Operationen über `POST /v1/ops` an (Zellen, Routen, Snapshots, Deploy, Logs, Systemupdate) und führt sie über ein Backend aus. `GET /v1/health` ist unsigniert und liefert nur `{"ok":true}`.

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

## Backends

| Backend | Status |
|---|---|
| `fake` | lauffähig, getestet; Zustand als JSON-Datei (atomar geschrieben), Routen sofort `tls: active`, `system.update.apply` simuliert den Neustart |
| `incus` | Gerüst, **ungetestet** bis Stufe 0 auf echtem Host; `workload.deploy`, `workload.logs`, `system.update.apply` liefern noch `backend.error` |
| Caddy-Routen | Gerüst, **ungetestet**; erwartet einen Caddy-HTTP-Server `nexus`, Zellen erreichbar als `<zelle>.incus` |

## Sicherheit

- Jede Anfrage trägt `X-Nexus-Timestamp` und `X-Nexus-Signature` (Base64-Ed25519 über `timestamp + "\n" + rohBody`); geprüft wird gegen alle Schlüssel aus `trusted-keys`, zuerst die Signatur, dann der Zeitstempel.
- Zeitfenster ±60 s (`auth.stale_timestamp`).
- `requestId` (max. 64 Zeichen) wird 10 min gemerkt; eine Wiederholung liefert die gespeicherte Antwort ohne erneute Ausführung (Idempotenz, Replay-Schutz). Der Cache liegt im Speicher und geht beim Neustart verloren — das Zeitfenster begrenzt das Restrisiko.
- Unbekannte `op` oder unbekannte Felder werden abgelehnt (`op.invalid`); Argumente werden strikt dekodiert und validiert (`args.invalid`). Body max. 1 MiB.
- Operationen laufen serialisiert; es wird nie eine Shell gestartet.
- Signaturen und Schlüssel werden nicht geloggt (JSON-Logs über `log/slog`).
- Produktion: Unix-Socket (Modus `0660`); nicht auf einer öffentlichen Schnittstelle lauschen.
