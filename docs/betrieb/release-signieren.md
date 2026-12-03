# Release signieren und veröffentlichen

Ein Release besteht aus Dateien in `dist/` (Ergebnis von `scripts/build-release.sh`). Zwei Signaturen, zwei Schlüssel, **beide privat und nie im Repository**:

| Schlüssel | Format | Signiert | Wo der öffentliche Teil steht |
|---|---|---|---|
| **Release-Schlüssel** | OpenSSH Ed25519 | `SHA256SUMS` (damit jede Datei im Release) | **eingebettet in `scripts/install.sh`** (`RELEASE_PUBKEY`) |
| **Store-Schlüssel** | Ed25519-PEM (PKCS#8) | den Panel-Eintrag (`.entry.json.sig`, [update-feed.md](../../contracts/update-feed.md)) | `store-pubkey.pem` im Release; vom Installer über die signierte `SHA256SUMS` geprüft und an `install-panel.sh` übergeben |

Die Vertrauenskette: `install.sh` (Schlüssel eingebettet) → `SHA256SUMS.sig` → `SHA256SUMS` → jede Datei (Host-Bundle, Panel-Tarball, `store-pubkey.pem`) → Panel-Signatur beim Einspielen in `p-panel`.

**Kurzweg:** `bash scripts/release-init.sh <org>/<repo>` erledigt die Schritte 1–3: Es erzeugt beide Schlüssel in `~/.opennexus-release-keys` (nur wenn sie fehlen), trägt Org, Repo und öffentlichen Schlüssel in `scripts/install.sh` ein und setzt die GitHub-Secrets per `gh`, falls die CLI angemeldet ist. Die privaten Schlüssel zeigt es nie an.

## 1. Schlüssel erzeugen (einmal, auf einem sicheren Rechner)

```bash
# Release-Schluessel (OpenSSH). Passphrase optional; in CI braucht der Schluessel keine.
ssh-keygen -t ed25519 -N '' -C release@opennexus -f release-key
# Store-Schluessel (Panel-Eintrag)
openssl genpkey -algorithm ed25519 -out store-key.pem
```

`release-key` und `store-key.pem` sind **privat**: Passwortmanager, Offline-Kopie, nie in Git, nie in Chat. Verlust = keine Releases mehr, die vorhandene Installationen akzeptieren; Diebstahl = jeder kann „offizielle“ Releases bauen. Bei Verdacht Schlüssel tauschen (neuer Schlüssel in `install.sh`, neue Release-Version; vorhandene Hosts brauchen dann einen neu heruntergeladenen Installer).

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

Der Workflow schreibt sie in eine 0700-Temp-Datei, baut, und löscht sie wieder; sie erscheinen nie im Log (GitHub maskiert Secrets).

## 4. Release bauen

**Mit GitHub Actions** (empfohlen): `git tag v1.2.0 && git push origin v1.2.0`. `.github/workflows/release.yml` führt die Go-Tests, baut UI und Panel und ruft `scripts/build-release.sh` auf; `dist/*` wird dem GitHub-Release angehängt. Danach funktioniert `https://github.com/<org>/<repo>/releases/latest/download/install.sh`.

**Von Hand** (Build-Maschine mit Go, PHP 8.4 + composer, Node 20, einigen GB RAM):

```bash
OPENNEXUS_RELEASE_SIGNING_KEY=$PWD/release-key NEXUS_STORE_SIGNING_KEY=$PWD/store-key.pem \
  bash scripts/build-release.sh --version 1.2.0
ls dist/
```

`dist/`: `install.sh`, `install.sh.sha256`, `opennexus-host-<v>-linux-{amd64,arm64}.tar.gz`, `opennexus-panel-<v>.tar.gz` (+ `.entry.json`, `.entry.json.sig`), `store-pubkey.pem`, `VERSION`, `SHA256SUMS`, `SHA256SUMS.sig`. Das Skript prüft am Ende selbst Signatur und Summen.

## 5. Prüfen wie ein Anwender

```bash
cd "$(mktemp -d)" && for f in SHA256SUMS SHA256SUMS.sig; do curl -fsSLO <url>/$f; done
printf 'release@opennexus namespaces="opennexus-release" %s\n' "ssh-ed25519 AAAA…" > allowed_signers
ssh-keygen -Y verify -f allowed_signers -I release@opennexus -n opennexus-release -s SHA256SUMS.sig < SHA256SUMS
```

Ausgabe `Good "opennexus-release" signature …` = echt. (Änderungen an `SHA256SUMS` liefern `incorrect signature`: getestet.)

## 6. Auf eigenem Webserver

`dist/` unverändert hochladen; HTTPS ist Pflicht (der Installer lehnt `http://` ab). Download-Adresse = `OPENNEXUS_RELEASE_URL`. Ältere Versionen unter eigenen Verzeichnissen vorhalten, wenn `--version` genutzt werden soll (auf GitHub übernehmen das die Tag-Adressen `…/releases/download/v<version>/`).
