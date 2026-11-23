# Komponente: CLI `nexus`

Kommandozeile für OpenNexus OS. Eine statische Go-Binärdatei, nur Standardbibliothek, keine Codegenerierung. Sie nutzt **ausschließlich** die öffentliche REST-API ([contracts/openapi.yaml](../../contracts/openapi.yaml)) — keine versteckten Endpunkte.

| | |
|---|---|
| Status | Lauffähig gegen den Entwicklungsstack (alle Befehle unten manuell verifiziert) |
| Vertrag | [contracts/openapi.yaml](../../contracts/openapi.yaml), [contracts/i18n.md](../../contracts/i18n.md) |
| Sprachen | de, en, fr, es (Rückfall en) |

## Bauen und installieren

```sh
export PATH="$HOME/.local/bin:$PATH"
make -C components/cli build      # erzeugt components/cli/bin/nexus
make -C components/cli test       # go vet + go test
install -m 0755 components/cli/bin/nexus ~/.local/bin/nexus
```

Go 1.24 oder neuer, keine weiteren Abhängigkeiten.

## Konfiguration

Die Datei `~/.config/nexus/config.json` (bzw. `$XDG_CONFIG_HOME/nexus/config.json`, Modus `0600`) enthält `server` und `token`. `nexus login` schreibt sie, `nexus logout` entfernt das Token.

| Quelle | Wirkung | Vorrang |
|---|---|---|
| `--server URL` | Server für diesen Aufruf | 1 |
| `NEXUS_SERVER`, `NEXUS_TOKEN` | überschreiben die Datei (CI, Skripte) | 2 |
| `config.json` | Standard nach `nexus login` | 3 |
| `NEXUS_LANG`, `LC_ALL`, `LANG` / `--lang` | Sprache der Ausgabe (`--lang` gewinnt, sonst `NEXUS_LANG`, `LC_ALL`, `LANG`; Rückfall `en`) | |

Als Server genügt die Basisadresse (`https://panel.example.org`); `/api/v1` wird ergänzt. Das CLI sendet `Accept-Language`, der Server übersetzt Fehlertitel.

### Anmelden

```sh
nexus login --server http://127.0.0.1:8080      # fragt E-Mail und Passwort (Passwort ohne Echo)
echo "$PASSWORT" | nexus login --email dev@example.test --password-stdin   # für Skripte
```

Das Passwort wird auf Linux/macOS/FreeBSD über das Terminal ohne Echo gelesen (nur Standardbibliothek, `termios`). Auf anderen Systemen warnt das CLI, dass die Eingabe sichtbar ist; dort `--password-stdin` verwenden. Passwörter gehören nie in Argumente.

## Planen, dann bestätigen

Zerstörende oder weitreichende Befehle (`delete`, `remove`, `rollback`, `restore`, `system updates apply`) rufen die API zuerst **ohne** `confirm` auf, zeigen den Plan und fragen nach:

```
Folgendes wird passieren:
  - Zuerst wird eine Sicherung des aktuellen Stands angelegt.
  - Die Website wird auf den Stand vom 2026-11-23 15:39:54 zurückgesetzt.
Das lässt sich nicht rückgängig machen.
Fortfahren? [j/N]
```

Erst nach Zustimmung folgt der Aufruf mit `confirm: true` (beim Einspielen eines Updates mit der im Plan genannten `version`). Antwort `j`/`ja` (auch `y`, `o`, `s`) bestätigt, alles andere bricht ab (Exit 3). Plan und Frage gehen auf **stderr**, stdout bleibt maschinenlesbar.

- `--yes` / `-y` überspringt die Frage.
- Ohne Terminal und ohne `--yes` verweigert das CLI die Ausführung (Exit 2).

## Befehle

Alle Befehle akzeptieren: `--json` (rohes API-JSON), `--yes`/`-y`, `--lang`, `--verbose`/`-v` (zeigt zusätzlich den stabilen Fehler-`code`), `--server`, `--project`/`-p`.

Websites, Projekte und Domains lassen sich per **ID oder Name** angeben (Projekte auch per Kürzel). Namen werden über die Listen aufgelöst; bei Mehrdeutigkeit mit `--project` eingrenzen oder die ID nehmen.

| Befehl | Wirkung | API |
|---|---|---|
| `login [--server URL] [--email E] [--password-stdin]` | Anmelden, Token speichern | `POST /auth/login` |
| `logout` | Token widerrufen und lokal löschen | `POST /auth/logout` |
| `whoami` | Benutzer, Rollen, Fähigkeiten | `GET /me` |
| `projects list` / `show <p>` | Projekte | `GET /projects`, `/projects/{id}` |
| `projects create <name> [--isolation standard\|hardened\|dedicated]` | Projekt anlegen | `POST /projects` |
| `projects delete <p>` | Projekt löschen (Plan, Bestätigung) | `DELETE /projects/{id}` |
| `sites list [project]` / `show <site>` | Websites | `GET /projects/{id}/sites`, `/sites/{id}` |
| `sites create <project> <name> --runtime R [--git-url U] [--branch B]` | Website anlegen | `POST /projects/{id}/sites` |
| `sites delete <site>` | Website löschen (Plan, Bestätigung) | `DELETE /sites/{id}` |
| `deploy <site> [--ref REF] [--no-wait]` | Deployment starten, auf den Job warten | `POST /sites/{id}/deployments` |
| `deployments <site>` | Deployment-Historie | `GET /sites/{id}/deployments` |
| `rollback <site> <deploymentId>` | Zurücksetzen (Plan, Bestätigung) | `POST /sites/{id}/rollback` |
| `logs <site> [-n 200] [-f]` | Logzeilen; `-f` fragt alle 2 s und druckt nur neue Zeilen | `GET /sites/{id}/logs` |
| `domains list [project]` | Domains | `GET /projects/{id}/domains` |
| `domains add <hostname> --site <site>` | Domain anlegen | `POST /projects/{id}/domains` |
| `domains remove <id\|hostname>` | Domain entfernen (Plan, Bestätigung) | `DELETE /domains/{id}` |
| `snapshots list [project]` | Snapshots | `GET /projects/{id}/snapshots` |
| `snapshots create <project> [--label L]` | Snapshot anlegen | `POST /projects/{id}/snapshots` |
| `restore <snapshotId>` | Wiederherstellen (Plan, Bestätigung) | `POST /snapshots/{id}/restore` |
| `jobs list [project]` / `show <id> [--wait]` | Jobs; `--wait` wartet bis zum Ende | `GET /jobs`, `/jobs/{id}` |
| `notifications [--unread]` / `notifications read <id>` | Benachrichtigungen aus Schlüssel + Parametern | `GET /notifications` |
| `system nodes` / `cells` / `audit [--limit N]` | Betrieb (Fähigkeit `system.read`) | `GET /system/…` |
| `system updates [check\|channel <c>\|apply]` | Update-Status, Prüfung, Kanal, Einspielen (Plan, Bestätigung) | `GET/POST/PUT /system/updates…` |
| `version` | Version des CLI | |

Befehle, die einen Job starten (`deploy`, `snapshots create`, alle Plan-Befehle), warten standardmäßig bis zum Ende; `--no-wait` gibt die Job-ID aus.

Zeiten erscheinen in lokaler Zeit; Logtext wird von Steuerzeichen bereinigt (Logs sind Daten, keine Anweisungen).

## Exit-Codes

| Code | Bedeutung |
|---|---|
| 0 | Erfolg |
| 1 | Fehler (API-Fehler mit lokalisiertem Titel, Netzwerk, nicht gefunden) |
| 2 | Aufruffehler (u. a. ohne Terminal und ohne `--yes`) |
| 3 | vom Benutzer abgebrochen |
| 4 | Job fehlgeschlagen |

## Beispiele

```sh
nexus login --server http://127.0.0.1:8080
nexus projects list
nexus deploy Shop --ref main              # wartet auf den Job
nexus logs Shop -n 100 -f                 # Strg+C beendet
nexus rollback Shop 01H…                  # Plan, dann "Fortfahren? [j/N]"
nexus snapshots create shop --label "vor Relaunch"
nexus restore 01H…
nexus system updates check
nexus system updates apply                # Betreiber
```

### Skripting mit `--json`

`--json` gibt die unveränderte API-Antwort aus (Felder bleiben erhalten); Planungsausgaben gehen auf stderr.

```sh
# Alle Websites, die nicht online sind
nexus sites list --json | jq -r '.[] | select(.status != "online") | .name'

# Deploy in CI: Exit-Code 4 bei fehlgeschlagenem Job
export NEXUS_SERVER=https://panel.example.org NEXUS_TOKEN=…
nexus deploy web --ref "$CI_COMMIT_SHA" --json > job.json || exit $?

# Zerstörendes ohne Terminal nur mit --yes
nexus domains remove www.example.org --yes
```

## Tests

`make -C components/cli test` startet `httptest`-Server und prüft u. a. Anmeldung und Dateirechte `0600`, Plan-und-Bestätigen (Ja, Nein, `--yes`, Verweigerung ohne Terminal), Warten auf Jobs (Exit 4), Log-Folgen ohne Doppelausgabe, Auflösung nach ID/Name, `--json`-Durchreichung und Sprachrückfall.

## Meldungen und Sprachen

Die Texte stehen in `internal/cli/messages_{de,en,fr,es}.json` (per `embed` eingebunden). Plan-Schritte, Benachrichtigungen und Job-Fehler werden aus Schlüssel und Parametern gerendert; unbekannte Schlüssel erscheinen als `schlüssel name=wert`. Die Schlüssel `plan.*`, `update.*` und `cell.drift` entsprechen der UI (siehe [contracts/i18n.md](../../contracts/i18n.md)), die Fehlertitel der Control Plane.

## Grenzen

- Projekt-Anlage wartet nicht auf die Bereitstellung (`projects list` zeigt `provisioning` → `ready`).
- Kein `nexus.yaml`, kein Terraform-Provider, kein MCP (spätere Stufen, siehe [docs/api/README.md](../../docs/api/README.md)).
