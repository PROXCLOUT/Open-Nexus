# Plane (Community Edition) als Betreiber-Stack

Projektmanagement-Software [Plane](https://plane.so/self-hosted) (Community Edition, Version **v1.5.1**, Veröffentlichung 2026-11-25 laut Releases von `makeplane/plane`) als **Compose-Stack nach ADR-0030**. Dateien: `compose.yaml` (diese Vorlage). Es ist ein Betreiber-Stack, keine Store-Vorlage für Kunden.

> **Ehrlicher Stand:** `compose.yaml` besteht den strengen Parser von nexusd ohne Verstoß (Test `TestPlaneComposePassesTheStrictParser`), mehr nicht. Plane **läuft heute nirgends**: Es braucht (1) einen Host mit OCI-Unterstützung und (2) das Stacks-Panel (P2: seit 2026-12-15 gebaut und Mock-getestet, siehe [Eigene Compose-Stacks](../../../handbuch/admin/eigene-compose-stacks.md); auf einem echten Host nicht geprüft). Auf dem Ziel-VPS (Debian 13 mit Debians Incus 6.0.4, ohne OCI) ist beides nicht erfüllt, und `host-setup` verweigert den Wechsel auf Zabbly-Incus auf einem Datenhost ohne Probe an einer Kopie. Plane hat keine Installation ohne Docker; es gibt also keinen anderen Weg (kein Store-Skript, keine Node-App).

## Was an der offiziellen Compose-Datei geändert wurde

Quelle: `deployments/cli/community/docker-compose.yml` und `variables.env` im Tag `v1.5.1` von `makeplane/plane`. nexusd nimmt nur eine strenge Teilmenge an; deshalb:

| Offiziell | Hier | Grund |
|---|---|---|
| `image: …:${APP_RELEASE:-stable}` | feste Tags `v1.5.1`, `postgres:15.7-alpine`, `valkey/valkey:7.2.11-alpine`, `rabbitmq:3.13.6-management-alpine`, `pgsty/silo:RELEASE.2026-09-16T00-00-00Z` | Interpolation gibt es nur in `environment`; Images müssen fest sein und je Digest freigegeben werden |
| YAML-Anker `x-*-env` und `<<:` | jede Umgebung je Dienst ausgeschrieben | keine Anker, keine Merge-Schlüssel |
| `DATABASE_URL: ${DATABASE_URL:-postgresql://${POSTGRES_USER:-…}…}` | `postgresql://plane:${POSTGRES_PASSWORD}@plane-db:5432/plane` | keine verschachtelten `${…}`; Benutzer, Datenbank, Port sind fest |
| `deploy.replicas`, `deploy.restart_policy` | `restart: unless-stopped` | nexusd kennt keine Replikate |
| `proxy` mit `ports: 80/443` | `expose: 80`, `SITE_ADDRESS=":80"`, **einziger gerouteter Dienst** | OpenNexus terminiert TLS und routet genau einen Dienst (Edge, Zertifikate) |
| Dienst `migrator` (Einmal-Job) | aufgegangen in `api`: `bash -c "./bin/docker-entrypoint-migrator.sh && exec ./bin/docker-entrypoint-api.sh"` | höchstens 12 Dienste, keine Einmal-Jobs; die Startskripte des Images sind unverändert |
| Volumes `logs_migrator` | entfällt | gehört zum `migrator` |
| `CERT_EMAIL`, `CERT_ACME_DNS`, `LISTEN_*` | entfallen | TLS macht die Edge |
| Standardpasswörter (`plane`, `access-key`, `change-this-key-on-deployment`) | **Pflichtvariablen ohne Standardwert** | ein vergessener Wert bricht den Deploy ab (`stack.variables_missing`) statt ein bekanntes Passwort zu benutzen |

**Der Proxy bleibt.** Plane braucht Pfad-Routing auf verschiedene Dienste (`/api`, `/auth`, `/static` → `api`; `/spaces` → `space`; `/god-mode` → `admin`; `/live` → `live`; `/uploads` → MinIO; alles andere → `web`). Ein Stack darf nur **einen** gerouteten Dienst haben, deshalb ist der Caddy-Proxy von Plane (`makeplane/plane-proxy`) der eine Eingang, genau wie `edge` beim Client Portal. Hinter der OpenNexus-Edge stehen damit zwei Proxys; `NUM_PROXIES=2` und `TRUSTED_PROXIES=private_ranges` sind darauf eingestellt (Client-Adresse für die Ratenbegrenzung).

**MinIO / Silo:** Plane nutzt für Dateien einen S3-kompatiblen Speicher; die Vorlage bringt `pgsty/silo` (ein MinIO-Fork, wie in der offiziellen Datei) mit. Er hat **einen** Datenträger (`uploads`) und genau einen Dienst: die Regel „ein Volume, ein Dienst“ ist erfüllt. Wer externen S3-Speicher nimmt, entfernt den Dienst `plane-minio` samt Datenträger `uploads`, `AWS_S3_ENDPOINT_URL` und `MINIO_ROOT_*` (in der Datei im Dienst `api`, `worker`, `beat-worker` bearbeiten) und trägt den Host in die Egress-Liste ein.

## Dienste, Datenträger, Ressourcen

12 Dienste (Höchstwert 12): `proxy`, `web`, `space`, `admin`, `live`, `api`, `worker`, `beat-worker`, `plane-db`, `plane-redis`, `plane-mq`, `plane-minio`.

| Datenträger | Größe (`x-opennexus`) | Dienst |
|---|---|---|
| `pgdata` | 10 GiB | plane-db |
| `uploads` | 20 GiB | plane-minio |
| `rabbitmq_data` | 2 GiB | plane-mq |
| `redisdata`, `logs_api`, `logs_worker`, `logs_beat_worker`, `proxy_config`, `proxy_data` | je 1 GiB | je ein Dienst |

Zusammen **37 GiB**. Die `mem_limit`-Werte der Datei (zusammen rund 4,5 GB; Plane nennt 4 GB RAM und 2 vCPU als Untergrenze) sind **Vorschläge**: nexusd liest sie, setzt beim Deploy aber nur die Grenzen, die das Panel je Dienst vorgibt (Contract `stack.services.<name>.limits`). Die Summe muss ins Kontingent der Umgebung passen.

## Variablen

Pflicht, ohne Standardwert. Jede Variable muss im Variablenspeicher des Stacks **den genannten Diensten zugeordnet** sein (nexusd bekommt die Umgebung je Dienst; fehlt eine Zuordnung, lehnt der Deploy ab und nennt `dienst.NAME`). Passwörter und Schlüssel nur aus `[A-Za-z0-9]` (sie stehen in Adressen): `openssl rand -hex 32`.

| Variable | Geheim | Dienste |
|---|---|---|
| `APP_DOMAIN` | nein | `proxy`, `api`, `worker`, `beat-worker` (z. B. `plane.example.com`, ohne `https://`) |
| `SECRET_KEY` | ja | `api`, `worker`, `beat-worker` |
| `LIVE_SERVER_SECRET_KEY` | ja | `api`, `worker`, `beat-worker`, `live` |
| `POSTGRES_PASSWORD` | ja | `plane-db`, `api`, `worker`, `beat-worker` (nach dem ersten Start nicht mehr ändern) |
| `RABBITMQ_PASSWORD` | ja | `plane-mq`, `api`, `worker`, `beat-worker` |
| `AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY` | ja | `plane-minio`, `api`, `worker`, `beat-worker` (Zugang zum Datei-Speicher; MinIO nimmt sie als Root-Zugang, mindestens 8 bzw. 12 Zeichen) |

Optional (Standardwert in der Datei, gilt auch ohne Eintrag): `FILE_SIZE_LIMIT` (5242880, in `proxy`, `api`, `worker`, `beat-worker`), `TRUSTED_PROXIES` (`private_ranges`, `proxy`), `GUNICORN_WORKERS` (2), `NUM_PROXIES` (2), `MINIO_ENDPOINT_SSL` (1), `API_KEY_RATE_LIMIT`, `AUTHENTICATION_RATE_LIMIT`, `WEBHOOK_ALLOWED_IPS`, `WEBHOOK_ALLOWED_HOSTS`, `AWS_REGION` (jeweils in `api`, `worker`, `beat-worker`). Die Zuordnung aller Pflichtvariablen ist durch den Test `TestPlaneRequiredVariablesAreExactlyTheDocumentedOnes` an die Datei gebunden.

`MINIO_ENDPOINT_SSL=1` und `NUM_PROXIES=2` sind **Annahmen** für den Betrieb hinter TLS und zwei Proxys (die offizielle Datei hat `0` und leer). Auf dem echten Host prüfen: ein Bild in einer Aufgabe hochladen (Adresse der Datei beginnt mit `https://`?) und eine Anmeldung mit falschem Passwort (Ratenbegrenzung zählt die richtige Client-Adresse?). Stimmt es nicht, die Variable ändern (nur Neustart, kein neuer Build).

## Netz (Egress)

Der Ausgang eines Stacks ist `strict`: nur die Liste des Betreibers, Port 25 nie; DNS löst nur diese Namen auf. **Ohne Eintrag läuft Plane vollständig**, nichts davon ist Pflicht:

| host:port | wofür | nötig |
|---|---|---|
| `<SMTP-Host>:587` | Einladungen, Benachrichtigungen (in `/god-mode/` eingerichtet) | für Mails |
| `api.github.com:443` | Prüfung auf eine neue Version beim Start (`register_instance`) | nein; ob ein Fehlen still bleibt, ist nicht geprüft |
| `github.com:443`, `accounts.google.com:443` u. a. | Anmeldung mit GitHub oder Google | nur wenn aktiviert |
| `api.unsplash.com:443`, `images.unsplash.com:443` | Titelbilder | nur wenn aktiviert |

Telemetrie: Plane kann Messwerte (OTLP) senden. Welche Adresse und ob es abgeschaltet ist, ist **nicht geprüft**; die geschlossene Egress-Liste verhindert den Versand ohnehin. In `/god-mode/` unter den Einstellungen ausschalten.

## Einrichten (wenn Host und Panel da sind)

Die Schritte sind der Ablauf aus ADR-0030; die Befehle stimmen mit `nexusd stacks` und `nexusd images` überein.

1. **Repository:** `compose.yaml` aus diesem Ordner in ein eigenes, privates Git-Repository legen, **in die Wurzel** (nexusd liest nur `compose.yaml` aus der Wurzel), und dort einen Tag setzen (z. B. `plane-1.5.1`). Nur Repositories bei GitHub, Zugang per Deploy-Key.
2. **Panel (Bereich „Stacks“):** Stack anlegen, **Deploy-Key erzeugen**, den öffentlichen Schlüssel in GitHub unter *Settings → Deploy keys* eintragen (nur lesend).
3. **Auf dem Server (root), erst nach Schritt 2:** `sudo opennexus stacks approve st-<ulid> --repo ssh://git@github.com/<owner>/<repo>.git --ref refs/tags/plane-*` (Tag-Muster oder fester Commit; ein Zweig folgt jedem Push). Den Satz-Hash am Ende bestätigen.
4. **Panel:** „Ref prüfen“ (`stack.inspect`): zeigt Commit, Verstöße (keine) und die Images mit Digest.
5. **Images freigeben** (je Server, root): `sudo opennexus images approve '<registry/name@sha256:…>'` für alle 10 verschiedenen Images der Datei (`makeplane/plane-backend` ist einmal freizugeben, es dient den drei Diensten `api`, `worker` und `beat-worker`).
6. **Variablen** setzen und **den Diensten zuordnen** (Tabelle oben). Domain `APP_DOMAIN` im DNS auf den Server zeigen lassen.
7. **Route:** nur `proxy`, Port 80, auf `APP_DOMAIN`. **Ressourcen** je Dienst setzen. **Egress** nach Bedarf. Deployen.
8. Beim ersten Aufruf öffnet sich `https://<APP_DOMAIN>/god-mode/`: Instanz-Administrator anlegen (das ist der erste Benutzer, nicht in der Datei).

## Aktualisieren und Sichern

- **Neue Version:** `compose.yaml` mit neuen Tags in einen neuen Tag des Repositories, im Panel „Ref prüfen“, neue Digests freigeben, deployen. Die Datenbank-Migrationen laufen beim Start von `api` (der frühere `migrator`). Vor dem Wechsel nur kleine Versionssprünge lesen (Release Notes von Plane); nexusd macht vor dem Austausch einen Snapshot der Datenträger, Daten werden bei einem Rückfall **nicht** automatisch zurückgesetzt.
- **Sicherung:** Die Datenträger des Stacks gehören zur Sicherung der Umgebung (Snapshot, dann restic). Der Weg ist in ADR-0030 als `[Geraten]` markiert und auf keinem echten Host gemessen. Vor produktivem Einsatz **eine Wiederherstellung üben**.

## Nicht geprüft (alles echter-Host-Arbeit)

- Ob die Images ohne Root und ohne `su`/`gosu` starten (Postgres, Valkey, RabbitMQ, Silo, die Plane-Images laufen teils als `root` und wechseln den Benutzer selbst; unter `no_new_privs` kann das scheitern). Falls ja, je Dienst `user: "<uid>:<gid>"` setzen.
- Ob `bash` und die Skripte `./bin/docker-entrypoint-*.sh` im Arbeitsverzeichnis des Images so liegen (aus dem Quelltext des Tags abgelesen, nicht ausgeführt) und ob die zusammengelegte Migration beim ersten Start in der Zeit liegt, die die Beobachtung des Deploys erlaubt.
- Pfad-Routing durch beide Proxys (Cookies, WebSocket für `/live`, Datei-Upload über `/uploads`).
- Speicherbedarf der zwölf Dienste in der Größe der `mem_limit`-Vorschläge.
