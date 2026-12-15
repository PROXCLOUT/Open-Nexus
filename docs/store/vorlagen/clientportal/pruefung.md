# Client Portal: Prüfung der Compose-Datei und der Angaben im README

Geprüft wurde `compose.opennexus.yaml` auf `main` (Commit `cbd208c`; der Branch `opennexus` enthält byte-gleich dieselbe Datei als `compose.yaml`, Commit `13d3910`) und `docs/opennexus.md` des privaten Repositories `PROXCLOUT/ClientPortal` gegen den **aktuellen Code** von nexusd (`internal/compose`, `internal/backend/incus`, `cmd/nexusd/stacks.go`). Die Datei selbst liegt nicht in diesem Repository (privat); geprüft wurde mit einer Kopie außerhalb des Repositories und dem echten Parser (`compose.Parse`).

> Stand: simuliert, nur Mock-Tests. Die Stack-Unterstützung von nexusd (ADR-0030, P1a/P1b) ist auf einem echten Host noch nie gelaufen, und das **Panel für Stacks (P2) gibt es noch nicht**. Dieser Bericht sagt, was die Datei besteht, was stimmt, was nicht, und was noch fehlt.

## Ergebnis in Kürze

| Punkt | Ergebnis |
|---|---|
| Compose-Datei gegen den Parser | **bestanden**: 0 Verstöße, 8 Dienste (Höchstwert 12), Hinweis „ignoriert“ nur für `name:` |
| Genau ein gerouteter Dienst | stimmt, `edge` mit `web.port 8080` ist der einzige |
| Mehrere Domains auf einer Route | im Code kein Hindernis, aber **nur über das Stacks-Panel (P2) einrichtbar, das fehlt** |
| `x-opennexus` | richtig benutzt |
| Egress und DNS | Beschreibung stimmt; ein echter-Host-Risikopunkt (öffentliche Keycloak-Domain aus dem Stack) |
| „Fehlende Variablen werden still leer“ | **war wahr**, ist jetzt behoben (fail-closed, siehe unten) |
| `opennexus stacks approve …` | Syntax **stimmt**, aber die **Reihenfolge der Schritte nicht** |
| Läuft das heute auf dem Ziel-VPS? | **nein**: Debian-Incus 6.0.4 ohne OCI, kein Stacks-Panel |

## 1. Die Datei gegen den Parser

Aufruf: `compose.Parse` mit der Datei, Ergebnis: keine `Violations`, kein Fehler; `CheckResult` `ok: true`.

- **Dienste und Reihenfolge:** `keycloak-db → keycloak → nextcloud-db → nextcloud-redis → nextcloud → portal-db → portal → edge` (Start in dieser topologischen Reihenfolge laut `depends_on`; Abweichung von der Reihenfolge im README („Datenbanken → Keycloak → Nextcloud → Portal → Edge“) gibt es nicht).
- **Healthchecks:** alle in der Form `["CMD", …]`; `depends_on … service_healthy` zeigt nur auf Dienste mit Healthcheck (Voraussetzung des Parsers erfüllt).
- **`expose`** wird angenommen (nur Deklaration), `ports` gibt es nicht (richtig: sie wären nur eine Deklaration öffentlicher Ports und gehören hier nicht hin).
- **Volumes:** sechs benannte Volumes, **jedes in genau einem Dienst** (Regel `compose.volume_shared`), Größen aus `x-opennexus.volumes` (1 bis 100 GiB, zusammen 163 GiB; Höchstwert je Volume 4096 GiB). Prüft vorher, ob der Server 163 GiB Platz im Pool und im Kontingent der Umgebung hat.
- **Bilder:** feste Tags, nur `ghcr.io` und `docker.io`; kein Digest nötig in der Datei, aber **jedes Image muss pro Server mit Digest freigegeben werden** (`image.not_approved`, sonst Deploy-Abbruch).
- **Interpolation:** nur `${NAME}` und `${NAME:-default}` in `environment`-Werten; keine Anker, keine verschachtelten `${…}`. `AUTH_URL: https://${PORTAL_DOMAIN}` (Text vor und nach der Variable) ist erlaubt.
- **`mem_limit: 128m`** beim Edge: wird gelesen und geprüft, **aber von nexusd beim Deploy nicht verwendet**: die Grenzen je Dienst kommen aus `stack.services.<name>.limits`, die die Control Plane setzt. Das README sagt es richtig („gelten dort nicht“); die ADR-0030 verspricht mehr („harte Grenzen der Instanz“), das ist erst mit P2 eingelöst (Vorschlag aus der Datei übernehmen).
- **Die CI im Client-Portal-Repository** (`grep` auf `CMD-SHELL`, `:latest`, `<<:` …) ist **kein** Ersatz für den Parser. Sie fängt die häufigsten Fehler, aber nicht zum Beispiel `compose.volume_shared`, Zyklen in `depends_on`, unbekannte Schlüssel oder Interpolation außerhalb von `environment`. Ein Aufruf von `compose.check` (nexusd) oder „Ref prüfen“ im Panel (`stack.inspect`) ist die verbindliche Prüfung.

## 2. Aussagen des README gegen den Code

| Aussage | Befund |
|---|---|
| „routet genau EINEN Dienst je Stack“ | stimmt. `workload.deploy` mit Stack lehnt mehr als einen Dienst mit `routePort` ab (`at most one service of a stack may have a routePort`). Die Route legt der Betreiber im Panel fest; `x-opennexus…web` ist nur ein Vorschlag. |
| „alle drei Domains zeigen auf `edge:8080`“ | Im Code gibt es kein Limit pro Stack: Jede Domain ist eine eigene Edge-Route auf denselben Upstream; Caddy gibt den **Host-Header unverändert** weiter, die Weiche im eigenen Edge arbeitet also wie beschrieben. **Aber:** es gibt heute keinen Weg, die drei Domains einem Stack zuzuordnen, weil die Control Plane Stacks (P2) noch nicht kennt. Das ist die offene Arbeit, kein Fehler der Datei. Auch nötig: für jede der drei Domains ein DNS-Eintrag auf den Server und ein Zertifikat der Edge. |
| `x-opennexus` (Größen, `web`, `health`) | richtig. Zahlen in Anführungszeichen (`port: "8080"`) werden angenommen. `health` wird von nexusd von außen geprüft (HTTP oder TCP auf die Adresse der Instanz), nicht im Container, es braucht dort kein `wget`. |
| „Im Stack löst DNS nur Namen auf, die im Egress stehen“ | stimmt (ADR-0030, 4: eigenes dnsmasq je Stack, `no-resolv`, Weiterleitung nur für Domains der Egress-Liste, sonst `NXDOMAIN`; Dienstnamen und Aliase sind Host-Einträge). Ausgang ist `strict`: nur die Liste des Stacks, Port 25 nie. **Hinweis:** Namen werden beim Schreiben der Regeln auf **IPv4-Adressen** aufgelöst; bei Hosts mit wechselnden CDN-Adressen (`github.com`, `objects.githubusercontent.com`, `apps.nextcloud.com`) kann eine Regel später veralten (Neu-Auflösung bei der nächsten Änderung der Regeln). Für die einmalige Installation der App `user_oidc` unkritisch. Wildcards (`*.example.com`) kann nftables nicht: der Apex wird aufgelöst, schmaler als gewünscht. |
| Egress `<SMTP_HOST>:587` | gehört in die Egress-Liste des **Stacks**, nicht in die Zelle. Port 25 wird nie freigegeben. |
| „Fehlende Variablen werden von OpenNexus stillschweigend leer eingesetzt, es gibt keine Pflichtprüfung“ | **war richtig** (`compose.Interpolate`: „A name that lookup does not know is empty, as in Compose“). **Jetzt behoben**, siehe Abschnitt 3. |
| Variablen „im Variablenspeicher des Stacks“ | Der Speicher ordnet jede Variable **bestimmten Diensten** zu (`assignedTo`, ADR-0030, 5): nexusd bekommt `env` je Dienst und liest nur dort. `PORTAL_DOMAIN` muss also **drei** Diensten zugeordnet sein (edge, portal, keycloak). Die Tabelle unten nennt je Dienst die 13 Pflichtvariablen. |
| „Ressourcen je Dienst im Panel setzen“ | stimmt (siehe `mem_limit`). Die Richtwerte (Keycloak 1,5 GB, Portal 1 GB, Nextcloud 1 GB, 3 × 512 MB DB, Rest 128 MB, zusammen rund 5,4 GB) müssen ins Kontingent der Umgebung passen. |
| „Images freigeben (je Digest): `sudo opennexus images approve …`“ | Syntax stimmt (`opennexus images approve '<registry/name@sha256:…>'`, mehrere Schlüssel auf einmal). Der Schlüssel ist `Registry/Name@sha256:…`; für Docker Hub ist `postgres@sha256:…` dasselbe wie `docker.io/library/postgres@sha256:…` (nexusd normalisiert, der Tag spielt keine Rolle). Die Befehlszeile zeigt das Panel (P2) nach „Ref prüfen“; ohne Panel müssen die Digests von Hand aufgelöst werden. Tags (`1.0.1`) lösen nexusd/Control Plane zu Digests auf. |
| Proxy-Verhalten (`X-Forwarded-*`, Nextcloud `TRUSTED_PROXIES 10/8, 172.16/12, 192.168/16`) | plausibel: das Stack-Netz ist ein privates Netz, die Edge verbindet von dort. Nicht auf einem echten Host gemessen. |

### Variablen je Dienst (Pflicht ohne Standardwert)

Fehlt eine davon im Speicher, **lehnt nexusd den Deploy jetzt ab** (Meldung nennt `dienst.NAME`):

| Dienst | Pflichtvariablen |
|---|---|
| `edge` | `PORTAL_DOMAIN`, `KEYCLOAK_DOMAIN`, `FILES_DOMAIN` |
| `portal` | `PORTAL_DOMAIN`, `KEYCLOAK_DOMAIN`, `FILES_DOMAIN`, `AUTH_SECRET`, `BOOTSTRAP_ADMIN_EMAIL`, `PORTAL_DB_PASSWORD`, `PORTAL_CLIENT_SECRET`, `NEXTCLOUD_SERVICE_PASSWORD` |
| `portal-db` | `PORTAL_DB_PASSWORD` |
| `keycloak` | `PORTAL_DOMAIN`, `KEYCLOAK_DOMAIN`, `FILES_DOMAIN`, `KEYCLOAK_DB_PASSWORD`, `KEYCLOAK_ADMIN_PASSWORD`, `PORTAL_CLIENT_SECRET`, `NEXTCLOUD_OIDC_SECRET` |
| `keycloak-db` | `KEYCLOAK_DB_PASSWORD` |
| `nextcloud` | `FILES_DOMAIN`, `KEYCLOAK_DOMAIN`, `NEXTCLOUD_DB_PASSWORD`, `NEXTCLOUD_ADMIN_PASSWORD`, `NEXTCLOUD_OIDC_SECRET`, `NEXTCLOUD_SERVICE_PASSWORD` |
| `nextcloud-db` | `NEXTCLOUD_DB_PASSWORD` |

Alle anderen Variablen der Datei haben einen Standardwert (`${NAME:-…}`) und gelten auch ohne Eintrag als gesetzt (leer, wenn der Standard leer ist, zum Beispiel `SMTP_HOST`). Wer eine Variable bewusst leer setzen will, trägt einen **leeren Wert** ein: ein vorhandener leerer Wert gilt als gesetzt.

## 3. Behoben: fehlende Variablen sind kein stilles „leer“ mehr

Ein `${NAME}` ohne Standardwert, das der Variablenspeicher des Dienstes nicht kennt, lehnt jetzt den **ganzen Deploy** ab (auch `workload.restart` mit neuer Umgebung), **bevor** Netz, Volumes oder Instanzen angelegt werden:

- Fehler `stack.variables_missing` (HTTP 422), `params.variables` = alle fehlenden Namen auf einmal als `dienst.NAME,dienst.NAME` (nie Werte). Beispiel: `app.DB_PASSWORD,db.DB_PASSWORD`.
- Ein ausdrücklich **leer gesetzter** Wert gilt als gesetzt; `${NAME:-default}` ist nie fehlend (und auch nicht, wenn der Wert leer ist: dann gilt der Standard, wie in Compose).
- Wirkt in `compose.Interpolate` (unverändert, für die Vorschau) und neu in `compose.InterpolateStrict` (Deploy und Neustart). Tests: `TestInterpolateStrictReportsOnlyNamesWithoutDefaultThatAreNotProvided`, `TestStackEnvReportsVariablesThatAreNotProvided`, `TestStackDeployRefusesVariablesTheStoreLacks`.
- Folge für das Client Portal: die Zuordnung der 13 Pflichtvariablen zu den Diensten (Tabelle oben) muss stimmen, sonst bricht der Deploy mit genau dieser Liste ab. Das ist gewollt: ein vergessenes `PORTAL_DB_PASSWORD` würde sonst ein leeres Datenbankpasswort ergeben.

## 4. `opennexus stacks approve`: Befehl und Reihenfolge

Der Befehl im README (`sudo opennexus stacks approve <stackId> --repo ssh://git@github.com/PROXCLOUT/ClientPortal.git --ref refs/heads/opennexus`) hat die **richtige Form** und entspricht `nexusd stacks approve` (Kurzform `opennexus`, `docs/betrieb/opennexus-befehl.md`):

- `<stackId>` ist die Kennung `st-<ulid, klein>`, die die Control Plane vergibt (nicht ein frei gewählter Name).
- `--repo` nur `ssh://git@github.com/<owner>/<repo>.git` (oder `git@github.com:<owner>/<repo>.git`, wird normalisiert).
- `--ref` ist `refs/heads/<Zweig>`, `refs/tags/<Muster>` oder ein 40-stelliger Commit. Optional `--signers` (signierte Commits), `--comment`, `--yes`.
- Der Befehl zeigt Repository, Ref und Fingerabdruck und verlangt das Eintippen der **letzten 8 Zeichen des Satz-Hashes** (oder `--yes` in Skripten). Nur als root.

**Die Reihenfolge im README ist falsch herum.** Es steht: erst `approve`, dann „den angezeigten Deploy-Key in GitHub eintragen“. Bei uns ist es umgekehrt, weil `approve` den Fingerabdruck **aus der Schlüsseldatei des Servers liest**:

1. Im Panel (P2) „Deploy-Key erzeugen“ (`stack.key.create`); der Server erzeugt das Ed25519-Paar, der private Teil verlässt ihn nie.
2. Den öffentlichen Schlüssel in GitHub unter *Settings → Deploy keys* eintragen, **nur lesend**.
3. Erst dann `sudo opennexus stacks approve …`. Ohne Schlüssel antwortet der Befehl: „this server has no deploy key for st-… create it in the panel first“.
4. Im Panel „Ref prüfen“ (`stack.inspect`), Images freigeben, deployen.

**Empfehlung zur Ref:** `refs/heads/opennexus` folgt dem Kopf des Zweigs, den eine CI bei **jedem Push auf `main`** neu schreibt. Wer auf `main` schreiben kann, bestimmt damit, was (nach manuellem „Deployen“) auf dem Server läuft. Besser: `refs/tags/v*` mit signierten Tags (`--signers`) oder ein fester Commit.

## 5. Was noch fehlt

1. **Ein Host mit OCI-Unterstützung.** Stacks laufen als OCI-Instanzen (Incus 7.0.2, ADR-0028/0030). Der Ziel-VPS hat Debians Incus 6.0.4 **ohne OCI**; `host-setup` verweigert den Wechsel auf Zabbly-Incus auf einem Datenhost ohne Probe an einer Kopie. Bis dahin kann das Client Portal dort **nicht** laufen. Auch Docker Compose selbst gibt es nie (kein Daemon).
2. **Das Stacks-Panel (P2): seit 2026-12-15 gebaut** (Mock-getestet, [Handbuch](../../../handbuch/admin/eigene-compose-stacks.md)); die folgende Liste war der Stand davor und ist jetzt umgesetzt: Stack anlegen (Kennung vergeben), Deploy-Key erzeugen und anzeigen, „Ref prüfen“, Image-Freigabe als Befehl zum Kopieren, Variablenspeicher mit Zuordnung zu Diensten, Route und Domains, Ressourcen je Dienst, Deploy und Rückfall. nexusd kann alles (Mock-Tests); die Control Plane hat jetzt den Weg dorthin (auf einem echten Host nicht geprüft).
3. **Freigaben auf dem Server** (einmalig, als root): `opennexus images approve` für die sechs Images (vier eigene, `postgres`, `redis`) mit den Digests, `opennexus stacks approve` wie oben.
4. **Egress des Stacks** wie im README (inklusive der öffentlichen Login-Domain). Namen müssen exakt sein; `*.…`-Muster gibt es nicht.
5. **Echter-Host-Tests, die nur dort gehen:**
   - **Nextcloud erreicht die öffentliche Keycloak-Domain** (`KEYCLOAK_DISCOVERY` ist eine `https://<KEYCLOAK_DOMAIN>/…`-Adresse): der Weg führt aus dem Stack-Netz zur eigenen öffentlichen Adresse des Servers. Stack-Netze sprechen laut ADR weder mit dem Host noch mit Plattformzellen; ob dieser Rückweg über die Edge (Hairpin) funktioniert, ist ungeklärt. Fällt er aus, `KEYCLOAK_DISCOVERY` auf die interne Adresse (`http://keycloak:8080/realms/portal/.well-known/openid-configuration`) stellen; `KC_HOSTNAME_BACKCHANNEL_DYNAMIC` ist dafür schon gesetzt.
   - Images starten ohne Root: Postgres, Redis, Nextcloud und Keycloak wechseln beim Start teils per `su`/`gosu` den Benutzer; unter `no_new_privs` geht das nicht. Gegebenenfalls `user: "<uid>:<gid>"` je Dienst (ADR-0030, `user` nur numerisch).
   - Startzeit: Nextcloud braucht beim ersten Start mehrere Minuten (`start_period: 300s`), Keycloak bis zu 2 Minuten.
6. **Sinnvoll im Client-Portal-Repository:** die CI-Prüfung um einen Aufruf des echten Parsers ersetzen oder ergänzen (wir können `compose.check` als kleines Werkzeug bereitstellen, wenn gewünscht), und die Schritte 3 und 4 des README-Abschnitts „In OpenNexus einrichten“ vertauschen (Schlüssel vor `approve`).
