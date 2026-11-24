# E2E-Hosting Cloudflare + Store-CMS Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Auf der Debian-13-VM einen echten Lauf ermöglichen: temporäre Domains über Cloudflare, Contao- und KIWI-Store-Vorlagen, SFTP und phpMyAdmin — ohne integrierte Mail.

**Architecture:** Vier parallele Tracks nach Spec `docs/superpowers/specs/2026-11-24-e2e-hosting-cloudflare-design.md`. Zuerst Incus-Lücken schließen (`database.*`, `dbadmin.*`, `p-ssh`/`ssh.*`), dann Host aufsetzen, Cloudflare verbinden, Store-Skripte publizieren, Abnahme.

**Tech Stack:** Go (nexusd/Incus), PHP Symfony (Control Plane), Vue UI, Incus, Cloudflare Tunnel + DNS API, MariaDB in Projektzellen, POSIX-`sh` Store-Skripte.

## Global Constraints

- Keine Mail-Zelle, kein Port 25, kein PowerDNS in diesem Plan.
- Kein Klartext-FTP; FTPS default aus.
- Tokens (Cloudflare, GitHub) nie ins Repo, nie in Chat-Logs.
- Server-Domain-Form: `apps.<domain>` (einstufig).
- Store-Skripte nur in der Zielzelle; Secrets geschwärzt (ADR-0018).
- Fake-`dev.sh` und echtes nexusd nicht parallel auf denselben Node-Zustand.
- Commits auf Deutsch im Repo-Stil (`feat:` / `Doku:` / `fix:`).

## File map (neu / ändern)

| Pfad | Verantwortung |
|---|---|
| `components/nexusd/internal/backend/incus/database.go` | `database.create\|delete\|rotate_password` in der Projektzelle |
| `components/nexusd/internal/backend/incus/dbadmin.go` | echte `dbadmin.start\|stop` (phpMyAdmin) |
| `components/nexusd/internal/ops/ssh.go` | Ops-Typen `ssh.user.set\|delete`, `ssh.gateway.set` |
| `components/nexusd/internal/backend/incus/ssh.go` | `p-ssh` provisionieren + User/Gateway |
| `components/nexusd/internal/backend/fake/ssh.go` | Fake für CP-Tests |
| `components/nexusd/internal/backend/incus/platform.go` | Role `ssh` nicht mehr `notImplemented` |
| `components/control-plane/src/Store/LocalStore.php` | lokales `kind: template` erlauben |
| `components/control-plane/tests/Api/StoreAdminTest.php` | Template-Kind Tests |
| `docs/betrieb/entwicklungs-host.md` | Abnahme-Checkliste E2E verlinken |
| Store-Inhalte | Contao/KIWI als lokale Store-Einträge (über API/UI, nicht im Image-Katalog) |

---

### Task 1: Incus `database.create` / `delete` / `rotate_password`

**Files:**
- Create: `components/nexusd/internal/backend/incus/database.go`
- Create: `components/nexusd/internal/backend/incus/database_test.go`
- Modify: `components/nexusd/internal/backend/incus/incus.go` (Stubs entfernen, die nach `database.go` wandern)

**Interfaces:**
- Consumes: `ops.DatabaseCreateArgs`, `ops.ServiceRef`, bestehendes `exec`/`apt`/`ensureBase`/`saveMeta`
- Produces: `DatabaseCreateResult{Host, Port, Database, Username, Password}` — Passwort nur einmal; Meta in Zellen-Config wie andere Services

- [ ] **Step 1: Failing test (Mock-Incus)**

In `database_test.go` analog zu `hosting_test.go` / `workload`-Tests:

```go
func TestDatabaseCreateMariaDB(t *testing.T) {
	b, ctx := testBackend(t) // gleiches Setup wie hosting_test
	cell := createRunningCell(t, b, ctx)
	res, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: "s-db01h000000000000000000001", Engine: "mariadb", Version: "11", Database: "app",
	})
	if err != nil {
		t.Fatal(err)
	}
	if res.Host == "" || res.Port != 3306 || res.Password == "" || res.Database != "app" {
		t.Fatalf("got %+v", res)
	}
	if _, err := b.DatabaseCreate(ctx, ops.DatabaseCreateArgs{
		Cell: cell, Service: "s-db01h000000000000000000001", Engine: "mariadb", Version: "11", Database: "app",
	}); err == nil {
		t.Fatal("expected database.exists")
	}
}
```

- [ ] **Step 2: Test muss fehlschlagen**

Run: `cd components/nexusd && go test ./internal/backend/incus/ -run TestDatabaseCreateMariaDB -count=1`  
Expected: FAIL (`notImplemented` oder compile missing)

- [ ] **Step 3: Implementierung**

`database.go` Kernverhalten (MariaDB zuerst; Postgres analog Port 5432):

1. Zelle running + `ensureBase`
2. Service-Name frei, sonst `database.exists`
3. Pakete einmalig: `mariadb-server` (Marker-Datei wie `apt()` in `workload.go`)
4. systemd Unit in der Zelle starten; DB+User mit generiertem Passwort (`rand` wie Fake)
5. Meta `kind=database` speichern; Passwort **nicht** in Meta/Logs
6. Return `{Host: serviceName, Port: 3306, Database, Username, Password}`
7. `DatabaseDelete`: stoppen, Datenverzeichnis entfernen, Meta löschen
8. `DatabaseRotatePassword`: neues Passwort setzen, einmal zurückgeben

- [ ] **Step 4: Tests grün**

Run: `cd components/nexusd && go test ./internal/backend/incus/ -run 'TestDatabase' -count=1`  
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add components/nexusd/internal/backend/incus/database.go components/nexusd/internal/backend/incus/database_test.go components/nexusd/internal/backend/incus/incus.go
git commit -m "$(cat <<'EOF'
feat(nexusd): MariaDB database.* auf Incus umsetzen

Ermöglicht echte DB-Services in Projektzellen für Contao/KIWI.
EOF
)"
```

---

### Task 2: Incus `dbadmin.start` / `dbadmin.stop` (phpMyAdmin)

**Files:**
- Modify: `components/nexusd/internal/backend/incus/dbadmin.go`
- Create: `components/nexusd/internal/backend/incus/dbadmin_test.go`
- Reference: `components/nexusd/internal/backend/fake/dbadmin.go`, Kommentarblock in aktuellem `dbadmin.go`

**Interfaces:**
- Consumes: `ops.DbAdminStartArgs` (`Tool`, `SessionToken`, `TTLSeconds`, `IdleSeconds`, `CredentialRef` = `cell-secret:<service>/DB_PASSWORD`)
- Produces: `{ListenPort, StartedAt}` — Edge routet `/dbadmin/<token>/` (CP setzt Session-URL)

- [ ] **Step 1: Failing test**

```go
func TestDbAdminStartRequiresDatabase(t *testing.T) {
	b, ctx := testBackend(t)
	cell := createRunningCell(t, b, ctx)
	_, err := b.DbAdminStart(ctx, ops.DbAdminStartArgs{
		Cell: cell, Service: "s-missing", Tool: "phpmyadmin",
		SessionToken: strings.Repeat("a", 43), TTLSeconds: 600, IdleSeconds: 120,
		CredentialRef: "cell-secret:s-missing/DB_PASSWORD",
	})
	if err == nil {
		t.Fatal("expected database.not_found")
	}
}
```

- [ ] **Step 2: Run — expect FAIL (scaffold error)**

Run: `cd components/nexusd && go test ./internal/backend/incus/ -run TestDbAdminStartRequiresDatabase -count=1`

- [ ] **Step 3: Implement minimum viable phpMyAdmin**

Laut Kommentar in `dbadmin.go`:

1. Service muss DB `mariadb`/`mysql` und running sein
2. phpMyAdmin aus Debian-Paket **oder** festes Vendor-Artefakt im Image-Pfad der Zelle (kein Download zur Session-Zeit)
3. Signon-Config 0600; Passwort nur aus Cell-Secret laut `CredentialRef`
4. `php -S <cell-ip>:<freePort>` nur auf Zellenadresse; Token-Pfad prüfen
5. TTL/Idle: Timer stoppt Tool und löscht Config
6. Zweites `start` ersetzt erstes; `stop` ist idempotent

Edge-Route: Control Plane `DatabaseAdminSessions` erzeugt URL — wenn Host-Pfad schon `/dbadmin/{token}` erwartet, Route in `p-edge` setzen analog bestehender CP-Logik (`DatabaseAdminSessions` + ggf. `route.set`). Falls CP nur Dev-Relay hat (`DbAdminDevRelay`), für Incus-Pfad echte Route dokumentieren und in CP anbinden falls fehlend.

- [ ] **Step 4: Tests**

Run: `cd components/nexusd && go test ./internal/backend/incus/ -run TestDbAdmin -count=1`  
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add components/nexusd/internal/backend/incus/dbadmin.go components/nexusd/internal/backend/incus/dbadmin_test.go
git commit -m "$(cat <<'EOF'
feat(nexusd): phpMyAdmin-Sitzungen auf Incus

dbadmin.start/stop für kurzlebige DB-Admin-URLs in der Zelle.
EOF
)"
```

---

### Task 3: SSH-Gateway Ops + Incus `p-ssh`

**Files:**
- Create: `components/nexusd/internal/ops/ssh.go`, `components/nexusd/internal/ops/ssh_test.go`
- Create: `components/nexusd/internal/backend/incus/ssh.go`, `.../ssh_test.go`
- Create: `components/nexusd/internal/backend/fake/ssh.go`
- Modify: `components/nexusd/internal/ops/registry.go` (Ops registrieren)
- Modify: `components/nexusd/internal/api/api.go` (Handler binden)
- Modify: `components/nexusd/internal/backend/backend.go` (Interface)
- Modify: `components/nexusd/internal/backend/incus/platform.go` (Role `ssh` provisionieren)

**Interfaces:**
- Consumes: Vertrag `contracts/nexusd-ops.md` Abschnitt SSH (`ssh.user.set`, `ssh.user.delete`, `ssh.gateway.set`)
- Produces: Gateway lauscht auf Host-Port (nftables/`node.ports` bzw. Setup `--ssh-gateway-port`); Login `user@slug` → SFTP in Zellen-`root`

- [ ] **Step 1: Ops-Validierungstests**

```go
func TestSSHUserSetValidate(t *testing.T) {
	a := validSSHUserSet()
	if err := a.Validate(); err != nil {
		t.Fatal(err)
	}
	a.Login = "bad"
	if err := a.Validate(); err == nil {
		t.Fatal("expected invalid login")
	}
}
```

Login-Muster und Key-Regeln exakt wie `nexusd-ops.md` (ed25519/ecdsa/rsa≥3072, keine `command=`-Optionen → `ssh.key_invalid`).

- [ ] **Step 2: Run — FAIL bis Typen existieren**

Run: `cd components/nexusd && go test ./internal/ops/ -run TestSSH -count=1`

- [ ] **Step 3: Ops + Fake implementieren**

Fake speichert User-Map und Gateway-Config im Speicher (wie andere Fake-Ops). Registry + API binden.

- [ ] **Step 4: Incus `platform.cell.ensure` Role `ssh`**

In `platform.go` die Ablehnung von `ssh` entfernen; `provisionSSH`:

1. Zelle `p-ssh` mit fester IP (Kommentar: `.2 edge, .3 dns, …` — nächste freie Plattform-IP laut `platformIP`)
2. OpenSSH-Server in Zelle; nur Gateway-Port; ForceCommand/`internal-sftp` je User
3. `ssh.gateway.set` schreibt `sshd_config` + Host-Keys stabil unter `/var/lib/opennexus/...`
4. `ssh.user.set` schreibt authorized_keys / passwordHash; `shell:false` → chroot + internal-sftp

- [ ] **Step 5: Tests Ops + Fake + Incus-Mock**

Run: `cd components/nexusd && go test ./internal/ops/ ./internal/backend/fake/ ./internal/backend/incus/ -count=1`  
Expected: PASS (bestehende Tests bleiben grün; `PlatformCellEnsure` Role ssh nicht mehr `notImplemented`)

- [ ] **Step 6: Commit**

```bash
git add components/nexusd/internal/ops/ssh.go components/nexusd/internal/ops/ssh_test.go \
  components/nexusd/internal/backend/fake/ssh.go \
  components/nexusd/internal/backend/incus/ssh.go components/nexusd/internal/backend/incus/ssh_test.go \
  components/nexusd/internal/backend/incus/platform.go \
  components/nexusd/internal/ops/registry.go components/nexusd/internal/api/api.go \
  components/nexusd/internal/backend/backend.go
git commit -m "$(cat <<'EOF'
feat(nexusd): SSH/SFTP-Gateway und p-ssh

Kunden-SFTP über Plattformzelle; Klartext-FTP bleibt aus.
EOF
)"
```

---

### Task 4: Lokale Store-Vorlagen `kind: template`

**Files:**
- Modify: `components/control-plane/src/Store/LocalStore.php` (hardcodiertes `'extension'` → Feld `kind` aus Content/`template|extension`)
- Modify: `components/control-plane/tests/Api/StoreAdminTest.php`
- Modify: `components/control-plane/src/Store/StoreItemJobs.php` / Installationspfad falls Templates `ServiceCreator` `kind: catalog` brauchen

**Interfaces:**
- Consumes: ADR-0018 + `Store::template()` / `ServiceCreator` für `catalog`
- Produces: lokaler Store-Eintrag mit `kind: template`, `source.type: script`, erscheint in `GET /store` als installierbare Vorlage

- [ ] **Step 1: Failing API-Test**

```php
public function testLocalTemplateAppearsAsTemplateKind(): void
{
    $this->loginOperator();
    $id = $this->createLocalStoreItem([
        'name' => 'Contao Test',
        'kind' => 'template',
        'source' => ['type' => 'script'],
        'scripts' => ['install' => "#!/bin/sh\necho ok\n"],
    ]);
    $item = $this->getJson('/api/v1/store/'.$id);
    self::assertSame('template', $item['kind']);
}
```

(An `StoreAdminTest`-Hilfsmethoden anpassen.)

- [ ] **Step 2: Run — expect FAIL (kind immer extension)**

Run: `cd components/control-plane && ./vendor/bin/phpunit tests/Api/StoreAdminTest.php --filter testLocalTemplate`

- [ ] **Step 3: LocalStore anpassen**

- Beim Anlegen/Patch `kind` ∈ `{extension, template}` speichern
- `catalogItem` / View: echtes `kind` statt hardcoded `extension`
- Publish-Regeln: Template braucht `install`-Skript (wie ADR-0018)
- Installation: Template → Service `kind: catalog` über bestehenden `ServiceCreator`-Pfad; Extension bleibt Projekt-Extension

- [ ] **Step 4: Tests**

Run: `cd components/control-plane && ./vendor/bin/phpunit tests/Api/StoreAdminTest.php tests/Api/StoreTest.php`  
Expected: PASS

- [ ] **Step 5: Commit**

```bash
git add components/control-plane/src/Store/LocalStore.php \
  components/control-plane/src/Store/StoreItemJobs.php \
  components/control-plane/tests/Api/StoreAdminTest.php
git commit -m "$(cat <<'EOF'
feat(store): lokale Vorlagen mit kind template

Contao/KIWI können als Ein-Klick-Vorlagen mit Skriptquelle liegen.
EOF
)"
```

---

### Task 5: Host-Setup auf OpenNexusReal (Track H)

> **Stand Q4 (Arbeitsplan, Version 1.2): Was der Host-Lauf schon vorfindet.** Im echten nexusd (nur gegen Incus-Mock getestet, **auf echtem Host ungetestet**) gibt es jetzt: `php`/`node` in `workload.deploy` (kein `op.invalid` mehr für den Control-Plane-Payload), `cron.set`/`cron.run`, `edge.pages.set` mit Fehlerroute und `route.set page`, die Edge-Route `/dbadmin/<token>/` (kommt mit `dbadmin.start`, Task 2 ist damit auch auf der Edge-Seite fertig), `terminal.open`, `files.download.prepare`, `files.upload.prepare` und den Stream-Relay `nexus-relay` (Setup: `docs/betrieb/entwicklungs-host.md`, „Terminal und binärer Datei-Up-/Download“; **zusätzlich zu Step 4**: `nexus-relay` starten, Panel-Proxy `/ws/*` und `/stream/*`, `RELAY_URL` in der Control Plane). Beim ersten Lauf zuerst beobachten: Pool-Datei `php_admin_value` (PHP-Version 8.4 im Debian-13-Image), `cron.service` in der Zelle, Edge-Caddy-JSON (`errors`, Seitenroute), Exec-WebSocket des Terminals, Upload/Download großer Dateien durch den Tunnel.

**Files:**
- Runbook: `scripts/host-setup.sh`, `docs/betrieb/entwicklungs-host.md`
- Config: Control-Plane `.env` / `NEXUSD_URL=http://127.0.0.1:7710` (nicht committen mit Secrets)

**Interfaces:**
- Produces: systemd `nexusd`, Incus, `curl http://127.0.0.1:7710/v1/health` → `{"ok":true}`, `p-edge` running

- [ ] **Step 1: Fake-Stack stoppen**

```bash
# Ctrl+C auf laufendes scripts/dev.sh bzw. zugehörige PIDs beenden
ss -tlnp | grep -E '7701|8080|5173' || true
```

- [ ] **Step 2: nexusd bauen + Keys**

```bash
cd /home/patrickscortex/opennexus-os
(cd components/nexusd && make build)
(cd components/nexusd && bin/nexusd keygen --out /tmp/opennexus-cp-keys)  # oder bestehendes Paar außerhalb Repo
```

- [ ] **Step 3: host-setup**

```bash
# CLOUDFLARE_KEY_FPR in scripts/host-setup.sh gegen Cloudflare-Doku prüfen
sudo bash scripts/host-setup.sh --dry-run \
  --trust-key /tmp/opennexus-cp-keys/nexusd-client.pub \
  --login-origin https://panel.apps.EXAMPLE  # echte Panel-Origin einsetzen
sudo bash scripts/host-setup.sh \
  --trust-key /tmp/opennexus-cp-keys/nexusd-client.pub \
  --login-origin https://panel.apps.EXAMPLE \
  --dev-redeploy
```

Expected: `curl -s http://127.0.0.1:7710/v1/health` → `{"ok":true}`

- [ ] **Step 4: CP auf Incus-Backend**

`NEXUSD_URL=http://127.0.0.1:7710`, Signatur-Key = privater Schlüssel zum Trust-Key. API/UI starten (nicht Fake-nexusd).

- [ ] **Step 5: Edge-Zelle + Smoke-Website**

Über CP/Operator oder signierten Op-Call:

1. `platform.cell.ensure` role `edge`
2. Projektzelle + `workload.deploy` kind `website` runtime `php` oder `static`
3. `route.set` für Test-Host

- [ ] **Step 6: Commit nur Doku-Fortschritt (kein Secret)**

```bash
git add docs/betrieb/entwicklungs-host.md docs/superpowers/plans/2026-11-24-e2e-hosting-cloudflare.md
git commit -m "$(cat <<'EOF'
Doku: Host-Track Abnahmehinweise für E2E-Lauf
EOF
)"
```

---

### Task 6: Cloudflare + Server-Domain (Track D)

**Files:** keine Secrets committen. Nutzen: UI Server-Domains, `CloudflareDns.php`, Ingress-Settings.

**Interfaces:**
- Consumes: Zone beim Registrar → Cloudflare NS; Tunnel-Token; API-Token Zone DNS Edit + Zone Read
- Produces: Server-Domain `apps.<domain>` ready genug für `https://<temp>.apps.<domain>/`

- [ ] **Step 1: Zone + NS**

Cloudflare-Zone anlegen; Nameserver beim Registrar setzen; warten bis aktiv.

- [ ] **Step 2: Tunnel**

Zero Trust → Tunnel anlegen. Token **nur** in CP Ingress (`ingress.tunnel.set`, Origin `http://127.0.0.1:18080`).  
Prüfen: `ingress.tunnel.status` → connected.

- [ ] **Step 3: DNS-Anbieter in CP**

Anbieter Typ Cloudflare, API-Token eintragen, `POST .../test` ok.

- [ ] **Step 4: Wildcard Hostname**

Tunnel Public Hostname `*.apps.<domain>` → `http://127.0.0.1:18080`.

- [ ] **Step 5: Server-Domain verbinden**

UI: Server → Domains → `apps.<domain>`, Anbieter Cloudflare, bestätigen.  
Wildcard CNAME proxied. TLS darf Origin `pending` sein.

- [ ] **Step 6: Abnahme**

```bash
curl -sI "https://<auto-or-issued-temp>.apps.<domain>/"
# Expected: HTTP/2 200 (Platzhalterseite)
```

Kein Commit mit Tokens.

---

### Task 7: Store-Vorlage Contao

**Files:** Inhalt über Store-Admin-API/UI (persistiert in CP-DB). Referenzskript lokal zum Review:

- Optional Create: `docs/superpowers/specs/store-scripts/contao-install.sh` (Dokumentation, kein Secret)

**Interfaces:**
- Consumes: Task 1 (MariaDB), Task 4 (`kind: template`), PHP-Website in Zelle
- Produces: published Store-Item Contao

- [ ] **Step 1: Install-Skript (POSIX sh)**

```sh
#!/bin/sh
set -eu
# Env from store inputs: CONTAO_VERSION, ADMIN_EMAIL, ADMIN_PASSWORD, DB_* from platform
cd /srv/project/www
if [ ! -f composer.json ]; then
  composer create-project contao/managed-edition:"${CONTAO_VERSION:-5.3.*}" . --no-interaction
fi
# database URL from injected env; contao-console contao:setup / doctrine migrations as required by version
php vendor/bin/contao-console contao:migrate --no-interaction || true
printf '%s\n' "ok" > /srv/project/www/.opennexus-health
```

Egress deklarieren: `repo.packagist.org:443`, `github.com:443`, Debian mirrors.  
Inputs: `CONTAO_VERSION` (string), `ADMIN_EMAIL`, `ADMIN_PASSWORD` (password).  
Healthcheck: `test -f /srv/project/www/.opennexus-health`.  
Uninstall: App-Dateien unter www entfernen (DB-Purge optional separat).

- [ ] **Step 2: Store-Item anlegen, Testlauf, Publish**

Über `/system/store/items`: kind `template`, source script, scripts setzen, `checkStoreScripts`, `test-run` auf Staging-Klon, dann publish.

- [ ] **Step 3: Install auf echter Umgebung**

Temporäre Adresse prüfen: Contao-Backend-Login.

- [ ] **Step 4: Commit nur Doku-Skript (ohne Passwörter)**

```bash
git add docs/superpowers/specs/store-scripts/contao-install.sh
git commit -m "$(cat <<'EOF'
Doku: Contao Store-Install-Skript als Referenz
EOF
)"
```

---

### Task 8: Store-Vorlage KIWI (privates GitHub)

**Files:** optional `docs/superpowers/specs/store-scripts/kiwi-install.sh`

**Interfaces:**
- Consumes: Input `GITHUB_TOKEN` (password), `REPO_URL`, `REPO_REF`
- Produces: published KIWI-Template

- [ ] **Step 1: Skript**

```sh
#!/bin/sh
set -eu
: "${GITHUB_TOKEN:?}" "${REPO_URL:?}"
REF="${REPO_REF:-main}"
cd /srv/project
rm -rf www.tmp
git clone --depth 1 --branch "$REF" "https://x-access-token:${GITHUB_TOKEN}@${REPO_URL#https://}" www.tmp
# build steps according to KIWI README (composer/npm) — adjust when repo URL known
rsync -a --delete www.tmp/ www/
rm -rf www.tmp
# configure DB from env; run migrations if present
printf '%s\n' "ok" > /srv/project/www/.opennexus-health
```

Egress: `github.com:443` (+ Packagist falls nötig). Token nur Env, nie echo.

- [ ] **Step 2: Item + Testlauf + Publish** (wie Contao)

- [ ] **Step 3: Install + `https://<temp>.apps.<domain>/`**

- [ ] **Step 4: Commit Referenzskript ohne Token**

```bash
git add docs/superpowers/specs/store-scripts/kiwi-install.sh
git commit -m "$(cat <<'EOF'
Doku: KIWI Store-Install-Skript als Referenz
EOF
)"
```

---

### Task 9: Zugang abnehmen (Track A) + Gesamt-Checkliste

> **Stand Q4:** Für „In phpMyAdmin öffnen“ legt nexusd die Edge-Route selbst an (siehe Task 5, Stand Q4). Zusätzlich abnehmbar, sobald der Relay läuft: Terminal in der Umgebung öffnen (`echo $USER` → `project`, `pwd` → Wurzel des Services), eine Binärdatei (Bild, ZIP > 5 MiB) hoch- und wieder herunterladen und per `sha256sum` vergleichen, einen Cron-Job „Jetzt ausführen“.

**Files:** Doku-Update in Spec/Plan-Checkboxen.

- [ ] **Step 1: SFTP-User**

Umgebung → SSH/SFTP-User anlegen (Schlüssel; Passwort wenn `allowPasswordAuth`).  
`sftp -P 2222 user@slug@<host>` → Contao/KIWI-Dateien sichtbar; Schreibtest.

- [ ] **Step 2: phpMyAdmin**

„In phpMyAdmin öffnen“ → Tabellen der Installation sichtbar; Session endet nach TTL.

- [ ] **Step 3: Gesamt-Checkliste (Spec)**

1. nexusd + Incus gesund  
2. temporäre URL 200  
3. Contao Store + Login  
4. KIWI Store + Token  
5. SFTP R/W  
6. phpMyAdmin  

- [ ] **Step 4: Doku-Stand**

`docs/versions/1.2.md` / `docs/feature-status.md` nur aktualisieren, wenn wirklich E2E grün — ehrlicher Status, kein „simuliert“ mehr für die geschlossenen Lücken.

```bash
git add docs/versions/1.2.md docs/feature-status.md docs/superpowers/specs/2026-11-24-e2e-hosting-cloudflare-design.md
git commit -m "$(cat <<'EOF'
Doku: E2E-Hosting Abnahmestand nach Cloudflare-Lauf
EOF
)"
```

---

## Self-review (Plan vs Spec)

| Spec-Anforderung | Task |
|---|---|
| Host Incus/nexusd/Edge | 5 |
| Cloudflare Tunnel + Server-Domain `apps.<domain>` | 6 |
| Contao Store-Vorlage öffentlich | 4, 7 |
| KIWI privat + Token | 4, 8 |
| SFTP/SSH Gateway, kein Klartext-FTP | 3, 9 |
| phpMyAdmin Session | 2, 9 |
| Keine Mail / kein PowerDNS | Global Constraints |
| Parallele Tracks | Tasks 1–4 Code parallelisierbar; 6–8 nach H (Task 5) |

**Bewusste Reihenfolge:** Code-Lücken (1–4) vor Host (5), Domain/Store (6–8) parallel nach Edge-Smoke, Abnahme (9) zuletzt.
