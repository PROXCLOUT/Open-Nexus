# Release signieren und veröffentlichen

Ein Release besteht aus Dateien in `dist/` (Ergebnis von `scripts/build-release.sh`). Drei Schlüssel für drei Zwecke, **alle privat und nie im Repository**:

| Schlüssel | Format | Signiert | Wo der öffentliche Teil steht |
|---|---|---|---|
| **Release-Schlüssel** | OpenSSH Ed25519 | `SHA256SUMS` (damit jede Datei im Release) | **eingebettet in `scripts/install.sh`** (`RELEASE_PUBKEY`) |
| **Feed-Schlüssel** | Ed25519-PEM (PKCS#8) | `stable.json` und `vulnerabilities.json` (Update- und Schwachstellen-Feed, [update-feed.md](../../contracts/update-feed.md)) | `update-feed-pubkey.pem` im Release; vom Installer über die signierte `SHA256SUMS` geprüft und als `NEXUS_UPDATE_PUBKEY` im Panel abgelegt |
| **Store-Schlüssel** | Ed25519-PEM (PKCS#8) | den Panel-Eintrag (`.entry.json.sig`, [update-feed.md](../../contracts/update-feed.md)) | `store-pubkey.pem` im Release; vom Installer über die signierte `SHA256SUMS` geprüft und an `install-panel.sh` übergeben |

Die Vertrauenskette: `install.sh` (Schlüssel eingebettet) → `SHA256SUMS.sig` → `SHA256SUMS` → jede Datei (Host-Bundle, Panel-Tarball, `store-pubkey.pem`) → Panel-Signatur beim Einspielen in `p-panel`.

**Kurzweg:** `bash scripts/release-init.sh <org>/<repo>` erledigt die Schritte 1–3: Es erzeugt alle drei Schlüssel in `~/.opennexus-release-keys` (nur wenn sie fehlen), trägt Org, Repo und öffentlichen Schlüssel in `scripts/install.sh` ein, schreibt den öffentlichen Feed-Schlüssel nach `release/update-feed-pubkey.pem`, legt per `gh api` die Environments `release` und `feeds` samt Tag-Regeln an und setzt die Secrets als **Environment-Secrets**, falls die CLI angemeldet ist (danach löscht es alte Repository-Secrets). Die privaten Schlüssel zeigt es nie an.

## 1. Schlüssel erzeugen (einmal, auf einem sicheren Rechner)

```bash
# Release-Schluessel (OpenSSH). Passphrase optional; in CI braucht der Schluessel keine.
ssh-keygen -t ed25519 -N '' -C release@opennexus -f release-key
# Store-Schluessel (Panel-Eintrag)
openssl genpkey -algorithm ed25519 -out store-key.pem
# Feed-Schluessel (stable.json, vulnerabilities.json)
openssl genpkey -algorithm ed25519 -out update-feed-key.pem
```

`release-key`, `store-key.pem` und `update-feed-key.pem` sind **privat**: Passwortmanager, Offline-Kopie, nie in Git, nie in Chat. Verlust = keine Releases mehr, die vorhandene Installationen akzeptieren; Diebstahl = jeder kann „offizielle“ Releases bauen. Bei Verdacht Schlüssel tauschen (neuer Schlüssel in `install.sh`, neue Release-Version; vorhandene Hosts brauchen dann einen neu heruntergeladenen Installer).

## 2. Öffentlichen Schlüssel in `install.sh` eintragen

```bash
awk '{print $1" "$2}' release-key.pub      # ssh-ed25519 AAAA...  (ohne Kommentar)
```

Das Ergebnis in `scripts/install.sh` bei `RELEASE_PUBKEY="…"` einsetzen (im Projekt-Repository ist das geschehen, ebenso `GH_ORG`/`GH_REPO` = `PROXCLOUT`/`Open-Nexus`; nur ein Fork mit eigenen Releases setzt eigene Werte). Committen. `build-release.sh` bricht ab, wenn der eingebettete Schlüssel nicht zum Signierschlüssel passt (der Installer würde sonst jedes Release ablehnen). Den **Fingerabdruck** (`ssh-keygen -lf release-key.pub`) zusätzlich auf einem zweiten Weg veröffentlichen (Website, README, Release-Notes), damit man den Schlüssel in `install.sh` gegenprüfen kann.

## 3. Environments und Secrets setzen

Die Schlüssel liegen **nur als Environment-Secrets**, nie als Repository-Secrets (diese sähe jeder Workflow-Lauf, auch von Branches). `bash scripts/release-init.sh <org>/<repo>` erledigt alles unten per `gh` (wiederholbar); von Hand: *Settings → Environments → New environment*, dort *Environment secrets*:

| Environment | Secret | Inhalt | Bereitstellungsregel |
|---|---|---|---|
| `release` | `OPENNEXUS_RELEASE_SIGNING_KEY` | der **ganze Inhalt** der Datei `release-key` | nur Tags `v*` |
| `release` | `NEXUS_STORE_SIGNING_KEY` | der ganze Inhalt von `store-key.pem` | |
| `feeds` | `OPENNEXUS_UPDATE_FEED_SIGNING_KEY` | der ganze Inhalt von `update-feed-key.pem` (nur `feeds.yml` liest ihn) | Standard-Branch und Tags `v*` |

`release-init.sh` legt die Environments mit `gh api -X PUT repos/<repo>/environments/<name>` an, setzt die Regeln über `…/deployment-branch-policies` (schlägt das fehl, etwa wegen fehlender Rechte, nennt es die Handschritte: *Deployment branches and tags → Selected branches and tags → Add rule*) und löscht die **alten Repository-Secrets** (und die frühere Variable `OPENNEXUS_UPDATE_FEED_PUBKEY`) erst, nachdem die Environment-Secrets gesetzt sind. Es gibt aus, was es getan hat.

Der **öffentliche** Feed-Schlüssel steht als Datei `release/update-feed-pubkey.pem` im Repository (kein veränderlicher Repository-Wert mehr): `release-init.sh` schreibt sie, **du committest sie**. Der Signier-Job liest sie aus dem Tag-Stand und bricht klar ab, wenn sie fehlt; sie wird `update-feed-pubkey.pem` im Release.

Fehlt ein Secret, bricht der Job mit einer klaren Meldung ab. Der Workflow schreibt die Schlüssel in eine 0700-Temp-Datei und löscht sie auf jedem Ausgang wieder; sie erscheinen nie im Log (GitHub maskiert Secrets).

### Schritte für dich, wenn du auf diesen Stand umstellst

1. `bash scripts/release-init.sh <org>/<repo>` erneut ausführen (mit angemeldetem `gh`; vorhandene Schlüssel bleiben, es legt Environments und Environment-Secrets an und löscht die alten Repository-Secrets).
2. `git add release/update-feed-pubkey.pem scripts/install.sh` (`install.sh` nur, wenn sich dort etwas geändert hat), committen, pushen. Ohne diese Datei im getaggten Stand scheitert der Signier-Job.
3. Optional: *Settings → Environments → release → Required reviewers* (jeder Signierlauf braucht dann deine Freigabe) und eine Tag-Regel (*Settings → Rules → Rulesets*), die `v*`-Tags nur Berechtigten erlaubt: wer ein Tag setzen kann, löst ein Release aus.
4. Prüfen: *Settings → Secrets and variables → Actions* zeigt unter „Repository secrets“ keine der drei Schlüssel mehr.

### Aufbau von `release.yml`

`release.yml` trennt Bauen und Signieren, damit kein Schlüssel in der Nähe von Fremdcode (npm, composer, `make`) liegt:

1. **`build`** (ohne jedes Geheimnis, `contents: read`, kein Paketmanager-Cache): Tests, UI, Panel, `scripts/build-release.sh --unsigned --panel-only`; das ungesignte `dist/` geht als Artefakt an den nächsten Job.
2. **`sign`** (`environment: release`, `contents: read`; **kein npm, composer, make**, nur das Go-Werkzeug über `setup-go` mit `cache: false`): lädt das Artefakt **zuerst und nach `$RUNNER_TEMP`** (es kann `scripts/` des Checkouts nie überlagern), danach der Checkout des Tags. `scripts/build-release.sh --sign-only --version <Tag ohne v> --from <Artefakt>`:
   - Version aus dem Tag (`GITHUB_REF_NAME`), streng `n.n.n`; `VERSION` im Artefakt muss übereinstimmen.
   - **Erlaubnisliste:** im Artefakt dürfen nur die erwarteten Dateinamen liegen (Panel-Tarball, sein Eintrag, `install.sh`, `install.sh.sha256`, `VERSION`, Host-Bundles); jede zusätzliche Datei, Punktdatei, jedes Unterverzeichnis und jeder Symlink bricht ab.
   - Übernommen wird **nur der Panel-Tarball**. Das **Host-Bundle** (nexusd, nexus-relay, CLI, `scripts/`) wird im Signier-Job aus dem Tag-Checkout **neu gebaut**: nur Go, `-trimpath`, keine Abhängigkeiten (kein `go.sum`), deterministischer Tarball. `install.sh` und `VERSION` kommen ebenfalls aus dem Checkout.
   - Der **Panel-Eintrag (`.entry.json`) wird neu erzeugt** (`build-panel-release.sh entry`), nicht der des Artefakts signiert; `kind`, `name`, `role`, `installPath` kommen aus `deploy/pins.json`, `version` aus dem Tag, `directory`, `sha256` aus dem Tarball, `commit` muss `GITHUB_SHA` sein.
   - Signiert wird mit den zwei Schlüsseln aus dem Environment `release`.
3. **`publish`** (ohne Geheimnisse, `contents: write`): prüft das signierte `dist/` **erneut** (`scripts/release-verify-dist.sh`: `ssh-keygen -Y verify` mit dem im Repository eingebetteten `RELEASE_PUBKEY`, `sha256sum -c`, keine Datei, die nicht in `SHA256SUMS` steht) und hängt es ans GitHub-Release.
4. **`feeds`**: ruft `feeds.yml` direkt danach auf (damit `stable.json` am neuen Release nur Minuten fehlt; Ereignisse des `GITHUB_TOKEN` lösen keine Workflows aus, ein `workflow_call` schon). Der Feed-Schlüssel kommt aus dem Environment `feeds` im aufgerufenen Job.

**Restrisiko (bewusst):** Der **Panel-Tarball** wird im Build-Job gebaut (npm, composer) und im Signier-Job nicht neu gebaut; er ist „trust on build“. Ein bösartiges `postinstall` könnte also Inhalt des Panels verändern, nicht aber das Host-Bundle, `install.sh`, den Eintrag oder die Signierskripte. Gegenmittel: Lock-Dateien mit festgenagelten Hashes (`pins.json`), Review von Abhängigkeitsänderungen, optional Pflicht-Reviewer am Environment `release` (sie sehen vor der Freigabe die Build-Logs). Ein reproduzierbarer Panel-Bau im Signier-Job würde einen Paketmanager dort erfordern und wurde deshalb nicht gewählt.

`workflow_dispatch` gibt es bei `release.yml` nicht mehr: ein Release entsteht nur durch einen `v*`-Tag. Alle fremden Actions sind auf einen vollen Commit-SHA festgelegt (Kommentar `# vX`); Aktualisierung bewusst und von Hand.

**Environments:** `release` (Release- und Store-Schlüssel; nur Tags `v*`) und `feeds` (Feed-Schlüssel; Standard-Branch und Tags `v*`) legt `release-init.sh` an. Optional am Environment `release` *Required reviewers*; der Workflow läuft auch ohne.

## 4. Release bauen

**Mit GitHub Actions** (empfohlen): `git tag v1.2.0 && git push origin v1.2.0`. `.github/workflows/release.yml` baut ohne Geheimnisse (Go-Tests, UI, Panel), signiert in einem eigenen Job (Host-Bundle dort neu gebaut) und hängt `dist/*` dem GitHub-Release an (Aufbau oben). Danach funktioniert `https://github.com/<org>/<repo>/releases/latest/download/install.sh`.

**Von Hand** (ein Schritt mit allen Schlüsseln; `--unsigned` und `--sign-only` trennen Bauen und Signieren wie in CI; Build-Maschine mit Go, PHP 8.4 + composer, Node 20, einigen GB RAM):

```bash
OPENNEXUS_RELEASE_SIGNING_KEY=$PWD/release-key NEXUS_STORE_SIGNING_KEY=$PWD/store-key.pem \
  bash scripts/build-release.sh --version 1.2.0
ls dist/
# oder getrennt wie in CI:
bash scripts/build-release.sh --version 1.2.0 --unsigned --panel-only --out unsigned
OPENNEXUS_RELEASE_SIGNING_KEY=$PWD/release-key NEXUS_STORE_SIGNING_KEY=$PWD/store-key.pem OPENNEXUS_UPDATE_FEED_PUBKEY_FILE=release/update-feed-pubkey.pem \
  bash scripts/build-release.sh --sign-only --version 1.2.0 --from unsigned --out dist
```

`dist/` (mit `OPENNEXUS_UPDATE_FEED_PUBKEY_FILE=<pem>` oder `OPENNEXUS_UPDATE_FEED_SIGNING_KEY` zusätzlich `update-feed-pubkey.pem`): `install.sh`, `install.sh.sha256`, `opennexus-host-<v>-linux-{amd64,arm64}.tar.gz`, `opennexus-panel-<v>.tar.gz` (+ `.entry.json`, `.entry.json.sig`), `store-pubkey.pem`, `VERSION`, `SHA256SUMS`, `SHA256SUMS.sig`. Das Skript prüft am Ende selbst Signatur und Summen.

## 5. Prüfen wie ein Anwender

```bash
cd "$(mktemp -d)" && for f in SHA256SUMS SHA256SUMS.sig; do curl -fsSLO <url>/$f; done
printf 'release@opennexus namespaces="opennexus-release" %s\n' "ssh-ed25519 AAAA…" > allowed_signers
ssh-keygen -Y verify -f allowed_signers -I release@opennexus -n opennexus-release -s SHA256SUMS.sig < SHA256SUMS
```

Ausgabe `Good "opennexus-release" signature …` = echt. (Änderungen an `SHA256SUMS` liefern `incorrect signature`: getestet.)

## 6. Auf eigenem Webserver

`dist/` unverändert hochladen; HTTPS ist Pflicht (der Installer lehnt `http://` ab). Download-Adresse = `OPENNEXUS_RELEASE_URL`. Ältere Versionen unter eigenen Verzeichnissen vorhalten, wenn `--version` genutzt werden soll (auf GitHub übernehmen das die Tag-Adressen `…/releases/download/v<version>/`).

## 7. Update- und Schwachstellen-Feed

`.github/workflows/feeds.yml` veröffentlicht `stable.json` und `vulnerabilities.json` (je mit `.sig`) am **neuesten Release**; er läuft nach jedem Release-Tag, täglich um 04:17 UTC und per *Actions → feeds → Run workflow*. Ohne tägliche Erneuerung würden alle Panels den Feed nach 14 Tagen als veraltet verwerfen.

- **Release-Text und Sicherheitsmarke:** `git tag -a v1.2.0` mit deutschem Text; optional eine Zeile `---en---` und der englische Text; `[security]` markiert ein Sicherheitsupdate (Panels spielen es im Wartungsfenster automatisch ein).
- **Eigene Adresse:** Panels lesen `NEXUS_UPDATE_FEED=https://github.com/<org>/<repo>/releases/latest/download`; `install.sh` trägt es ein (`OPENNEXUS_UPDATE_FEED=https://…` im Aufruf für eine andere Quelle).
- **Bestehende Installation:** den Feed-Schlüssel anlegen (`bash scripts/release-init.sh <org>/<repo>` ergänzt nur das Fehlende), ein neues Release taggen (es bringt `update-feed-pubkey.pem` mit), dann auf dem Host `install.sh` erneut ausführen: fehlende Zeilen in `panel.env` werden ergänzt, `update.pub` wird aus dem verifizierten Release erneuert (so erreicht ein **rotierter Feed-Schlüssel** die Hosts), php-fpm und Worker starten nur bei einer Änderung neu.
- **Prüfen:** `curl -fsSL <feed>/stable.json | jq .generatedAt`; im Panel verschwinden die Meldungen „Update-Feed ungültig“ und „Schwachstellen-Quelle nicht abgleichbar“ nach der nächsten Prüfung (stündlich, oder *Updates → Jetzt prüfen*).
