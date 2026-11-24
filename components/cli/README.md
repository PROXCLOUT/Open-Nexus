# Komponente: CLI `nexus`

Kommandozeile für OpenNexus OS. Eine statische Go-Binärdatei, nur Standardbibliothek, keine Codegenerierung. Sie nutzt **ausschließlich** die öffentliche REST-API ([contracts/openapi.yaml](../../contracts/openapi.yaml)) — keine versteckten Endpunkte.

| | |
|---|---|
| Status | Aktuell zum Modell Kunde → Abonnement → Projekt → Umgebung → Services/Domains/Sicherungen; getestet mit `httptest` |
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

**Für Skripte und CI empfohlen: persönliches Token** (`/me/tokens`). Es ist an einen Bereich (Abonnement/Projekt) und eine Teilmenge Ihrer Fähigkeiten gebunden und höchstens 90 Tage gültig. Es umgeht MFA nicht, braucht aber keine Passwörter in Skripten.

```sh
nexus login --server https://panel.example.org           # E-Mail, Passwort (ohne Echo), ggf. MFA-Code
nexus tokens create ci --cap service.deploy,service.read -s "Acme Hosting" --expires-days 30
echo "$TOKEN" | nexus login --server https://panel.example.org --token-stdin   # Token speichern
export NEXUS_SERVER=https://panel.example.org NEXUS_TOKEN=nxt_…                 # oder nur per Umgebung
```

- **MFA:** Verlangt das Konto einen zweiten Faktor, fragt `nexus login` nach dem TOTP-Code (`--mfa-method recovery` für einen Wiederherstellungscode, `--code C` für Skripte). Bei interaktiver Eingabe sind drei Versuche möglich.
- **Passkeys:** Konten, die nur Passkeys nutzen, können sich in der CLI nicht anmelden (WebAuthn braucht einen Browser). Das CLI erklärt das und verweist auf ein persönliches Token, das Sie im Panel erzeugen.
- Passwörter gehören nie in Argumente. `--password-stdin` liest die erste Zeile von stdin (danach ggf. den MFA-Code).

### Erneute Bestätigung (`x-reauth`)

Sensible Aktionen (Projekt/Service löschen, Token erzeugen, …) antworten ohne Header mit `403 auth.reauth_required`. Das CLI fragt dann das Passwort erneut (`--reauth totp` für einen TOTP-Code), ruft `POST /auth/reauth` auf und wiederholt die Anfrage einmal mit `X-Nexus-Reauth`. Das Token gilt 5 Minuten im selben Aufruf. Ohne Terminal verlangt das CLI `--password-stdin`; sonst bricht es mit Exit 2 ab.

### Zweite Signatur (`x-approval`)

Unumkehrbare Aktionen (`projects purge`, `envs purge`, `backups delete`) brauchen eine zweite Signatur per Passkey, die ein Terminal nicht geben kann. Das CLI zeigt den Plan und lehnt dann klar ab (Exit 2): „Bitte im Panel ausführen.“ Auch ein `403 approval.required` des Servers wird so erklärt.

## Planen, dann bestätigen

Zerstörende oder weitreichende Befehle rufen die API zuerst **ohne** `confirm` auf, zeigen den Plan (`PlanResponse`) und fragen nach:

```
Folgendes wird passieren:
  - Zuerst wird automatisch eine Sicherung angelegt.
  - Der Service wird auf den Stand vom 2026-11-23 15:39:54 (abc123) zurückgesetzt.
  - Seit 2026-11-23 15:39:54 gehen verloren: 12 geänderte Dateien, 40 neue Datenbankzeilen.
Das lässt sich nicht rückgängig machen.
Fortfahren? [j/N]
```

Die Zeile zum Verlust (`impact`) erscheint bei Rollback und Wiederherstellung; nicht messbare Zahlen (`null`) werden weggelassen. Erst nach Zustimmung folgt der Aufruf mit `confirm: true` (bei `system updates apply` mit der im Plan genannten `version`); die Antwort ist ein `202`-Job, auf den das CLI wartet. Antwort `j`/`ja` (auch `y`, `o`, `s`) bestätigt, alles andere bricht ab (Exit 3). Plan und Frage gehen auf **stderr**, stdout bleibt maschinenlesbar.

- `--yes` / `-y` überspringt die Frage.
- Ohne Terminal und ohne `--yes` verweigert das CLI die Ausführung (Exit 2).
- Schutzaktionen ohne Plan (API-Token widerrufen) wirken sofort.

## Befehle

Globale Optionen für alle Befehle: `--json` (rohes API-JSON), `--yes`/`-y`, `--lang`, `--verbose`/`-v` (zeigt den stabilen Fehler-`code`), `--server`, `--subscription`/`-s`, `--project`/`-p`, `--env`/`-e`, `--no-wait`, `--reauth password|totp`, `--password-stdin`.

Listen akzeptieren `--q`, `--sort`, `--page`, `--per-page`. Ohne `--page` holt das CLI alle Seiten (je 100); `--json` gibt dann eine Hülle `{items,total,page,perPage}` mit allen Elementen unverändert aus. Mit `--page` kommt genau die Seite des Servers.

**Auflösung von Namen:** Abonnements, Kunden, Projekte (ID, Kürzel oder Name), Umgebungen (ID, Name oder Art, z. B. `shop/staging`), Services, Domains, Sicherungen (Bezeichnung) und Tokens lassen sich per ID oder Namen angeben. Bei Mehrdeutigkeit mit `-s`, `-p`, `-e` eingrenzen oder die ID nehmen.

| Befehl | Wirkung | API |
|---|---|---|
| `login [--email E] [--password-stdin\|--token-stdin] [--mfa-method totp\|recovery] [--code C]` | Anmelden (ggf. MFA), Token speichern | `POST /auth/login`, `/auth/mfa/verify` |
| `logout` | Token widerrufen und lokal löschen | `POST /auth/logout` |
| `whoami` | Benutzer, Rollen, Fähigkeiten | `GET /me` |
| `tokens list` / `create <name> --cap a,b [-s S [-p P]] [--expires-days N]` / `revoke <id\|name>` | Persönliche Tokens (Wert nur bei `create`) | `/me/tokens` |
| `customers list` / `show <c>` | Kunden | `/customers` |
| `subscriptions list [--customer C]` / `show <s>` | Abonnements | `/subscriptions` |
| `projects list` / `show <p>` / `create <name> [-s S] [--slug] [--isolation]` / `delete <p>` | Projekte; `delete` markiert nur (Karenzzeit) | `/projects`, `/subscriptions/{id}/projects` |
| `projects purge <p>` | endgültig löschen: **nur im Panel** (zweite Signatur) | `POST /projects/{id}/purge` |
| `envs list [p]` / `show <e>` | Umgebungen | `/projects/{id}/environments` |
| `envs clone <e> --name N [--kind staging\|preview] [--branch B] [--with-data\|--no-data] [--expires T]` | Umgebung klonen (Plan) | `POST /projects/{id}/environments` |
| `envs promote <e> [--services a,b]` | Staging/Vorschau nach Produktion (Plan) | `POST /environments/{id}/promote` |
| `services list [--kind K] [--status S]` / `show <s>` | Services (Filter: `-s`, `-p`, `-e`) | `/services` |
| `services create <name> -e E --kind website\|app\|database\|catalog …` | Service anlegen (Datenbank-Zugangsdaten einmalig) | `POST /environments/{id}/services` |
| `services deploy <s> [--ref REF]` | Deployment starten, auf den Job warten | `POST /services/{id}/deployments` |
| `services rollback <s> [deploymentId]` | Zurücksetzen mit `impact` (Plan); ohne ID das vorherige erfolgreiche | `POST /services/{id}/rollback` |
| `services logs <s> [-n 200] [-f] [--since 10m\|RFC3339]` | Logzeilen; `-f` fragt alle 2 s und druckt nur neue | `GET /services/{id}/logs` |
| `services restart\|start\|stop <s>` / `delete <s>` | Steuern bzw. löschen (Plan, Reauth) | `/services/{id}/…` |
| `services env get <s>` / `set <s> K=V… [--secret]` / `unset <s> K…` | Variablen; Geheimnisse nie lesbar; `K=-` liest den Wert von stdin | `/services/{id}/env` |
| `domains list` / `add <host> -e E [--service S]` / `verify <d>` / `remove <d>` | Domains; `add` nennt TXT- und DNS-Ziel | `/domains`, `/environments/{id}/domains` |
| `backups list [-e E]` / `create -e E [--label L]` | Sicherungen | `/backups`, `/environments/{id}/backups` |
| `backups restore <b> [--mode in_place\|new_environment\|files] [--new-env N] [--paths a,b] [--overwrite]` | Wiederherstellen mit `impact` (Plan) | `POST /backups/{id}/restore` |
| `backups delete <b>` | **nur im Panel** (zweite Signatur) | `DELETE /backups/{id}` |
| `jobs list [--status S] [--type T]` / `show <id>` / `wait <id>` | Jobs; `wait` endet mit Exit 4 bei Fehlschlag | `/jobs` |
| `notifications [--unread]` / `read <id>` | Benachrichtigungen aus Schlüssel + Parametern | `/notifications` |
| `system nodes` / `cells [--drift]` | Betrieb (Fähigkeit `system.read`) | `/system/nodes`, `/system/cells` |
| `system updates [check\|channel <c>\|apply\|postpone --until 7d [--reason R] \| --cancel]` | Updates (Betreiber); `apply` mit Plan | `/system/updates…` |
| `audit [--action A*] [--severity S] [--category C] [--from T] [--to T]` | Audit-Log (Betreiber), neueste zuerst | `GET /system/audit` |
| `docs` | gibt die Adressen von `/docs` und `/llms.txt` aus | – |
| `version` | Version des CLI | |

Befehle, die einen Job starten (`deploy`, `create`, Plan-Befehle), warten standardmäßig bis zum Ende; `--no-wait` gibt die Job-ID aus. Zugangsdaten, die ein Job nur einmal liefert (`result.secrets`), druckt das CLI einmal mit Hinweis.

Zeiten erscheinen in lokaler Zeit; Logtext und API-Daten werden von Steuerzeichen bereinigt (Logs sind Daten, keine Anweisungen).

## Exit-Codes

| Code | Bedeutung |
|---|---|
| 0 | Erfolg |
| 1 | Fehler (API-Fehler mit lokalisiertem Titel, Netzwerk, nicht gefunden) |
| 2 | Aufruffehler (u. a. ohne Terminal und ohne `--yes`, fehlende Reauth-Eingabe, Aktion nur im Panel) |
| 3 | vom Benutzer abgebrochen |
| 4 | Job fehlgeschlagen |

## Beispiele

```sh
nexus login --server https://panel.example.org
nexus projects list
nexus services deploy web -e shop/production --ref main   # wartet auf den Job
nexus services logs web -e shop/production -f --since 15m
nexus services rollback web -e shop/production           # Plan mit Verlust, dann "Fortfahren? [j/N]"
nexus envs clone shop/production --name staging2 --kind staging
nexus backups create -e shop/production --label "vor Relaunch"
nexus backups restore "vor Relaunch" -e shop/production
nexus services env set web -e shop/production DB_PASSWORD=- --secret < secret.txt
nexus system updates check
```

### Skripting mit `--json`

`--json` gibt die unveränderte API-Antwort aus (Felder bleiben erhalten); Pläne und Fragen gehen auf stderr.

```sh
# Alle Services, die nicht laufen
nexus services list --json | jq -r '.items[] | select(.status != "running") | .name'

# Deploy in CI mit persönlichem Token: Exit-Code 4 bei fehlgeschlagenem Job
export NEXUS_SERVER=https://panel.example.org NEXUS_TOKEN=nxt_…
nexus services deploy web -e shop/production --ref "$CI_COMMIT_SHA" --json > job.json || exit $?

# Zerstörendes ohne Terminal nur mit --yes (und ggf. --password-stdin für Reauth)
nexus domains remove www.example.org --yes
```

## Tests

`make -C components/cli test` startet `httptest`-Server und prüft je Befehlsgruppe: Anmeldung und Dateirechte `0600`, MFA (TOTP, falscher Code, nur Passkey), Token-Speicherung, Paginierung über mehrere Seiten, `--json`-Durchreichung, Plan-und-Bestätigen (Ja, Nein, `--yes`, Verweigerung ohne Terminal, Impact-Ausgabe), Reauth-Wiederholung mit Header, Ablehnung von `x-approval`-Aktionen, Warten auf Jobs (Exit 4), Log-Folgen ohne Doppelausgabe und mit bereinigten Steuerzeichen, Auflösung nach ID/Name/Kürzel, Geheimnisse einmalig, Sprachrückfall und Vollständigkeit der Kataloge.

## Meldungen und Sprachen

Die Texte stehen in `internal/cli/messages_{de,en,fr,es}.json` (per `embed` eingebunden). Plan-Schritte (`plan.*`, übernommen aus den UI-Katalogen), Benachrichtigungen und Job-Fehler werden aus Schlüssel und Parametern gerendert; unbekannte Schlüssel erscheinen als `schlüssel name=wert`. Fehlertitel liefert die Control Plane bereits in der Anfragesprache (siehe [contracts/i18n.md](../../contracts/i18n.md)).

## Grenzen

- Passkey-Anmeldung und zweite Signatur sind in einer CLI nicht möglich (siehe oben); dafür gibt es das Panel bzw. persönliche Tokens.
- `POST /auth/reauth` ist an die Sitzung gebunden. Ob ein persönliches Token es nutzen darf, legt der Server fest; sonst scheitern `x-reauth`-Aktionen mit dem Token und müssen mit einer Anmeldesitzung laufen.
- `docs` kennt keinen API-Pfad für `/docs` und `/llms.txt`; es bildet die Adressen aus dem Server-Ursprung.
- Kein `nexus.yaml`, kein Terraform-Provider, kein MCP (spätere Stufen, siehe [docs/api/README.md](../../docs/api/README.md)).
