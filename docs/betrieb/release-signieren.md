# Release signieren und veröffentlichen

Ein Release besteht aus Dateien in `dist/` (Ergebnis von `scripts/build-release.sh`). Drei Schlüssel für drei Zwecke, **alle privat und nie im Repository**:

| Schlüssel | Format | Signiert | Wo der öffentliche Teil steht |
|---|---|---|---|
| **Release-Schlüssel** | OpenSSH Ed25519 | `SHA256SUMS` (damit jede Datei im Release) | **eingebettet in `scripts/install.sh`** (`RELEASE_PUBKEY`) |
| **Feed-Schlüssel** | Ed25519-PEM (PKCS#8) | `stable.json` und `vulnerabilities.json` (Update- und Schwachstellen-Feed, [update-feed.md](../../contracts/update-feed.md)) | `update-feed-pubkey.pem` im Release; vom Installer über die signierte `SHA256SUMS` geprüft und als `NEXUS_UPDATE_PUBKEY` im Panel abgelegt |
| **Store-Schlüssel** | Ed25519-PEM (PKCS#8) | den Panel-Eintrag (`.entry.json.sig`, [update-feed.md](../../contracts/update-feed.md)) | `store-pubkey.pem` im Release; vom Installer über die signierte `SHA256SUMS` geprüft und an `install-panel.sh` übergeben |

Die Vertrauenskette: `install.sh` (Schlüssel eingebettet) → `SHA256SUMS.sig` → `SHA256SUMS` → jede Datei (Host-Bundle, Panel-Tarball, `store-pubkey.pem`) → Panel-Signatur beim Einspielen in `p-panel`.

**Kurzweg:** `bash scripts/release-init.sh <org>/<repo>` erledigt die Schritte 1–3: Es erzeugt alle drei Schlüssel in `~/.opennexus-release-keys` (nur wenn sie fehlen), trägt Org, Repo und öffentlichen Schlüssel in `scripts/install.sh` ein und setzt die GitHub-Secrets per `gh`, falls die CLI angemeldet ist. Die privaten Schlüssel zeigt es nie an.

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

Das Ergebnis in `scripts/install.sh` bei `RELEASE_PUBKEY="…"` einsetzen, dazu `GH_ORG`/`GH_REPO`. Committen. `build-release.sh` bricht ab, wenn der eingebettete Schlüssel nicht zum Signierschlüssel passt (der Installer würde sonst jedes Release ablehnen). Den **Fingerabdruck** (`ssh-keygen -lf release-key.pub`) zusätzlich auf einem zweiten Weg veröffentlichen (Website, README, Release-Notes), damit man den Schlüssel in `install.sh` gegenprüfen kann.

## 3. GitHub-Secrets setzen

Repository → *Settings → Secrets and variables → Actions → New repository secret*:

| Secret | Inhalt |
|---|---|
| `OPENNEXUS_RELEASE_SIGNING_KEY` | der **ganze Inhalt** der Datei `release-key` (mit den `-----BEGIN/END-----`-Zeilen) |
| `NEXUS_STORE_SIGNING_KEY` | der ganze Inhalt von `store-key.pem` |
| `OPENNEXUS_UPDATE_FEED_SIGNING_KEY` | der ganze Inhalt von `update-feed-key.pem` (nur `feeds.yml` liest ihn) |

Dazu eine **Variable** (kein Secret; *Settings → Secrets and variables → Actions → Variables*): `OPENNEXUS_UPDATE_FEED_PUBKEY` = der öffentliche Teil des Feed-Schlüssels (`openssl pkey -in update-feed-key.pem -pubout`). `release-init.sh` setzt sie per `gh variable set` (wiederholbar, überschreibt). Der Release-Lauf bekommt den **privaten** Feed-Schlüssel nie, nur diesen öffentlichen Teil; er wird `update-feed-pubkey.pem` im Release.

Fehlt ein Secret oder die Variable, bricht der Signier-Job mit einer klaren Meldung ab. Der Workflow schreibt die Schlüssel in eine 0700-Temp-Datei und löscht sie auf jedem Ausgang wieder; sie erscheinen nie im Log (GitHub maskiert Secrets).

### Aufbau von `release.yml` und das Environment `release`

`release.yml` trennt Bauen und Signieren, damit kein Schlüssel in der Nähe von Fremdcode (npm, composer, `go build`, `make`) liegt:

1. **`build`** (ohne jedes Geheimnis, `contents: read`): Tests, UI, `scripts/build-release.sh --unsigned`; das ungesignte `dist/` geht als Artefakt an den nächsten Job.
2. **`sign`** (`environment: release`, `contents: read`): lädt das Artefakt und führt nur `scripts/build-release.sh --sign-only` aus (openssl, ssh-keygen, sha256sum; kein npm, composer, go, make). Dort liegen die zwei Signaturschlüssel. Geprüft wird vor dem Signieren, dass `install.sh` dem Commit entspricht und das Panel aus demselben Commit stammt.
3. **`publish`** (ohne Geheimnisse, `contents: write`): hängt das signierte `dist/` ans GitHub-Release.
4. **`feeds`**: ruft `feeds.yml` direkt danach auf (damit `stable.json` am neuen Release nur Minuten fehlt; Ereignisse des `GITHUB_TOKEN` lösen keine Workflows aus, ein `workflow_call` schon).

`workflow_dispatch` gibt es bei `release.yml` nicht mehr: ein Release entsteht nur durch einen `v*`-Tag. Alle fremden Actions sind auf einen vollen Commit-SHA festgelegt (Kommentar `# vX`); Aktualisierung bewusst und von Hand.

**Environment `release` (optional, empfohlen):** Der Job `sign` läuft im GitHub-Environment `release`; GitHub legt es beim ersten Lauf automatisch an. Der Workflow läuft auch ohne weitere Einstellung. Als Besitzer unter *Settings → Environments → release* zusätzlich: **Required reviewers** (jeder Signierlauf braucht dann eine Freigabe), **Deployment branches and tags** auf `v*` begrenzen, und die zwei Signatur-Secrets lieber als *Environment secrets* dort ablegen statt als Repository-Secrets. Dazu eine Tag-Regel (*Settings → Rules → Rulesets*), die `v*`-Tags nur Berechtigten erlaubt: wer ein Tag setzen kann, löst ein Release aus.

## 4. Release bauen

**Mit GitHub Actions** (empfohlen): `git tag v1.2.0 && git push origin v1.2.0`. `.github/workflows/release.yml` baut ohne Geheimnisse (Go-Tests, UI, Panel), signiert in einem eigenen Job und hängt `dist/*` dem GitHub-Release an (Aufbau oben). Danach funktioniert `https://github.com/<org>/<repo>/releases/latest/download/install.sh`.

**Von Hand** (ein Schritt mit allen Schlüsseln; `--unsigned` und `--sign-only` trennen Bauen und Signieren wie in CI; Build-Maschine mit Go, PHP 8.4 + composer, Node 20, einigen GB RAM):

```bash
OPENNEXUS_RELEASE_SIGNING_KEY=$PWD/release-key NEXUS_STORE_SIGNING_KEY=$PWD/store-key.pem \
  bash scripts/build-release.sh --version 1.2.0
ls dist/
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
