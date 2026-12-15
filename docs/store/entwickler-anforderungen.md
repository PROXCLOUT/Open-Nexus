# Eure App auf OpenNexus OS – was ihr liefern müsst

Kurzfassung für Entwicklerteams, deren Software auf einem OpenNexus-Server laufen soll. Es gibt **zwei Wege**. Weg A läuft heute auf jedem OpenNexus-Server. Weg B (Docker Compose) braucht einen Server mit OCI-Unterstützung und ist noch nicht im Panel freigeschaltet.

## Was es auf OpenNexus nicht gibt (beide Wege)

- **Kein Traefik, kein eigener Reverse-Proxy, kein Let's Encrypt in der App.** Domains, TLS-Zertifikate, HTTP/3 und WAF macht der Edge von OpenNexus. Eure App spricht **nur HTTP auf einem internen Port**. TLS endet vor der App: Die App muss `X-Forwarded-Proto: https` vertrauen (Nextcloud: `overwriteprotocol` = `https`, `trusted_proxies` setzen).
- **Kein Docker-Daemon, kein `/var/run/docker.sock`.** Nichts, was Container startet oder den Socket braucht (Traefik, Portainer, Watchtower), läuft hier.
- **Kein root zur Laufzeit, kein `sudo`, kein `apt`** in Skripten. Was an Systempaketen fehlt, meldet ihr uns (nur Pakete aus der festen Plattform-Liste, siehe unten).
- **Port 25 ausgehend ist gesperrt.** Mails über einen SMTP-Relay (Port 587/465) mit Zugangsdaten.
- **Ausgehendes Netz nur auf Freigabe.** Liefert uns **jede** Adresse, die die App erreicht (`host:port`): Paketquellen, APIs, Lizenzserver, SMTP.

## Weg A – ohne Docker (läuft heute)

### PHP-Anwendung (z. B. Symfony, Laravel, Nextcloud)

OpenNexus legt die **PHP-Website** (PHP-FPM + Caddy) und die **Datenbank** (MariaDB oder PostgreSQL) selbst an und reicht die Verbindung als `DATABASE_URL` an eure Skripte.

Im Repository einen Ordner `opennexus/` mit:

| Datei | Zweck | Pflicht |
|---|---|---|
| `install.sh` | Erstinstallation. **Wiederholbar**: ein zweiter Lauf zerstört nichts, legt nichts doppelt an, behält Geheimnisse wie `APP_SECRET`. | ja |
| `update.sh` | Update. In `/srv/project/www.tmp` bauen, dann atomar umschalten. Bei Fehler Exit ≠ 0, **bevor** die laufende Version kaputt ist. | ja |
| `uninstall.sh` | Aufräumen außerhalb des Webroots (Caches, Cron). Daten **nicht** löschen. | ja |
| `healthcheck.sh` | Prüft in wenigen Sekunden, ob die App läuft. Exit 0 = gesund. | ja |
| `INSTALL.md` | Eingaben, Netzfreigaben, Startverzeichnis, PHP-Version und -Erweiterungen. | ja |
| `cron` | Regelmäßige Aufgaben (Ausdruck + Befehl). | falls nötig |

Regeln:
- Schreiben nur unter `/srv/project` (Webroot `/srv/project/www/<startverzeichnis>`) und `$HOME` (`/home/project`).
- Composer ist nicht vorinstalliert: `composer.phar` im Skript laden.
- Keine Hintergrundprozesse, die das Skript überleben (Worker als Cron oder eigener Dienst).
- Fehler verständlich ausgeben (`echo "Datenbank nicht erreichbar" >&2; exit 1`).
- Am Ende `printf 'ok\n' > /srv/project/www/<startverzeichnis>/.opennexus-health`.

Ausführliches Beispiel: [KIWI-Anleitung](kiwi-entwickler-anleitung.md), Abschnitte 2 bis 6.

### Node.js-App

Über „App aus Git“, ohne Store-Skripte:
- `package.json` mit **`npm start`** als Startbefehl. OpenNexus startet die App als Dienst mit `NODE_ENV=production`.
- Die App lauscht auf **`process.env.PORT`**.
- Abhängigkeiten werden mit `npm ci --ignore-scripts` installiert (ohne `postinstall`). **Frontend-Builds vorgebaut** ins Repository oder Release legen.
- Node.js kommt aus Debian 13. Braucht ihr eine bestimmte Version, sagt es uns.
- Konfiguration nur über Umgebungsvariablen. Der Betreiber trägt sie im Panel ein.
- Ein Gesundheits-Endpunkt (z. B. `GET /health` → 200) wird empfohlen.

**Fertig gebaute App als ZIP** („ZIP hochladen“, `source.type: upload`): ein Node-Prozess, ein Anschluss, Start z. B. `node apps/server/dist/server.mjs` (leer = Erkennung im ZIP, siehe [Node-App als ZIP hochladen](../handbuch/entwickler/node-app-als-zip.md)). Node 20, 22 oder 24. Das System setzt **drei Variablen selbst**, sie sind im Panel nur lesbar und lassen sich nicht überschreiben (`422 env.platform_managed`):
- **`PORT`**: der eingestellte Anschluss, nie fest eintragen.
- **`PUBLIC_URL`**: `https://<Hauptadresse>`; wird Ihre eigene Domain später die Hauptadresse, folgt der Wert und die App startet neu.
- **`TRUST_PROXY=1`**: TLS endet am Rand des Systems, die App sieht HTTP; sie muss dem Proxy vertrauen (Express: `app.set('trust proxy', 1)`).

### Node-App mit eigenen Skripten (Store-Vorlage)

Wollt ihr die App selbst in der Zelle bauen (npm ci, npm run build, Browser-Download), geht das als **Store-Vorlage mit App-Dienst**: euer Ordner `opennexus/` mit `install.sh`, `update.sh`, `uninstall.sh`, `healthcheck.sh` und einer `start.sh` als Startbefehl (`sh /srv/project/app/opennexus/start.sh`; nur diese Form mit `sh`, ohne Optionen, ein absoluter Pfad unter `/srv/project`). Das Skript baut, der Betreiber-Eintrag startet den Dienst; `PORT`, `PUBLIC_URL` und `TRUST_PROXY=1` setzt OpenNexus. Systembibliotheken (zum Beispiel für Chromium) kommen aus einer **festen Liste der Plattform**, die der Eintrag wählt, nie aus eurem Skript; fehlt euch ein Paket, meldet es uns. Ausführlich am Beispiel: [WWWAnalyzer](wwwanalyzer-rueckmeldung.md); Betreiberseite: [Store-Vorlagen mit Stack](../handbuch/admin/store-stack-vorlagen.md). Das Standard-Netz der Zelle erlaubt 80/443 zu jeder öffentlichen Adresse, **andere Ports** (Monitore, SMTP 587) nur mit Freigabe je `host:port`.

### Privates GitHub-Repository

- **Keine Tokens in URLs.** OpenNexus lehnt `https://user:token@…` ab.
- „App aus Git“ mit Schalter **„Privates Repository“**. OpenNexus erzeugt einen **Deploy-Key**, den ihr im Repository unter *Settings → Deploy keys* einfügt, **nur lesend** (kein Schreibzugriff anhaken). Repository-Adresse im Format `git@github.com:<org>/<repo>.git`.
- Für Store-Vorlagen mit eigenen Skripten (PHP-Weg) bleibt die Eingabe `GITHUB_TOKEN` (fine-grained, nur *Contents: read*). Das Token darf nie in Dateien, Remotes oder Logs landen.
- Empfehlung: Kunden bekommen **Release-Tags**, nicht `main`.

## Weg B – Docker Compose (später; Server mit OCI-Unterstützung)

Jeder Compose-Dienst wird ein eigener, stark eingeschränkter Container ohne Docker-Daemon. Die Compose-Datei wird **streng** geprüft: Was nicht ausdrücklich erlaubt ist, wird abgelehnt.

**Erlaubt:** `image`, `build` (`context`, `dockerfile`, `args` ohne Geheimnisse, `target`), `environment` (mit `${VAR}`; Werte trägt der Betreiber ein), `command`, `entrypoint`, `user`, `working_dir`, `depends_on` (auch `service_healthy`), `healthcheck` **nur** als `["CMD", …]`, benannte `volumes`, `restart`, `ports` (der Betreiber legt öffentliche Ports und Routen im Panel fest).

**Abgelehnt:**
- `privileged`, `cap_add`, `security_opt`, `sysctls`, `ulimits`, `devices`, `gpus`, `shm_size`, `tmpfs`
- `network_mode`, `pid`, `ipc`, `userns_mode`, `extra_hosts`, `hostname`, `links`, `dns`
- **Bind-Mounts** (`./x:/y`, `/host:/y`) und der Docker-Socket. Nur **benannte Volumes**, jedes Volume in **genau einem** Dienst.
- `healthcheck` mit `CMD-SHELL`
- `secrets`, `configs`, `profiles`, `extends`, `include`
- `deploy.replicas` > 1, `platform` ≠ `linux/amd64`
- Labels für Traefik und Watchtower (sie werden ignoriert, Traefik als Dienst wird abgelehnt)

**Weitere Regeln:**
- Images nur aus `docker.io`, `ghcr.io`, `registry.gitlab.com` oder `quay.io`, mit **fester Version** (z. B. `postgres:16.6`, nie `latest`). Der Betreiber gibt jedes Image per Digest frei.
- **Nicht als root laufen**, wo es geht (`user: "1000:1000"`). setuid funktioniert nicht (`no_new_privs`). Images, die beim Start mit `su`/`gosu` den Benutzer wechseln, vorher mit uns testen.
- Höchstens 12 Dienste je Stack, Namen klein (`^[a-z][a-z0-9-]{0,30}$`).
- Datenbanken **nie** mit `ports:` veröffentlichen. Dienste erreichen sich über den Dienstnamen (`db:5432`).
- Optional am Ende der Datei:
  ```yaml
  x-opennexus:
    volumes:
      data: { size: "20GiB" }
    services:
      app:
        web: { port: 8080 }              # dieser Port bekommt die Domain
        health: { http: "/health", port: 8080 }
  ```

### Beispiel: Nextcloud mit Traefik umbauen

Aus der Compose-Datei **streichen**: den Traefik-Dienst, alle `traefik.*`-Labels, das Mount von `/var/run/docker.sock`, die Netze für Traefik und alle Bind-Mounts. Stattdessen:

```yaml
services:
  app:
    image: nextcloud:30.0.4-apache
    environment:
      POSTGRES_HOST: db
      POSTGRES_DB: nextcloud
      POSTGRES_USER: nextcloud
      POSTGRES_PASSWORD: ${DB_PASSWORD}
      REDIS_HOST: redis
      OVERWRITEPROTOCOL: https
      TRUSTED_PROXIES: 10.0.0.0/8
      NEXTCLOUD_TRUSTED_DOMAINS: ${DOMAIN}
    volumes: [ "html:/var/www/html" ]
    depends_on:
      db: { condition: service_healthy }
      redis: { condition: service_started }
  db:
    image: postgres:16.6
    environment: { POSTGRES_DB: nextcloud, POSTGRES_USER: nextcloud, POSTGRES_PASSWORD: "${DB_PASSWORD}" }
    volumes: [ "db:/var/lib/postgresql/data" ]
    healthcheck: { test: ["CMD", "pg_isready", "-U", "nextcloud"], interval: 10s, retries: 5 }
  redis:
    image: redis:7.4
volumes: { html: {}, db: {} }
x-opennexus:
  volumes: { html: { size: "50GiB" }, db: { size: "10GiB" } }
  services: { app: { web: { port: 80 }, health: { http: "/status.php", port: 80 } } }
```

Der Nextcloud-Cron (`cron.php` alle 5 Minuten) läuft nicht über einen zweiten Container mit geteiltem Volume (ein Volume nur in einem Dienst). Bitte als Webcron oder als Cron des Betreibers einplanen.

## Was ihr uns schickt

1. Repository-Adresse und den Weg (A oder B).
2. Bei Weg A: `opennexus/`-Ordner wie oben. Bei Weg B: die bereinigte `compose.yaml`.
3. Liste der Eingaben (Name, Pflicht, geheim ja/nein, Bedeutung).
4. **Vollständige Liste der ausgehenden Ziele** (`host:port`).
5. Startverzeichnis, PHP-Version und -Erweiterungen (PHP) bzw. Node-Version (Node).
6. Gesundheitsprüfung (Pfad oder Befehl) und die erwartete Startzeit.
