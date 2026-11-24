# Komponente: CLI `nexus`

Kommandozeile für OpenNexus OS. Eine statische Go-Binärdatei, nur Standardbibliothek, keine Codegenerierung. Sie nutzt **ausschließlich** die öffentliche REST-API ([contracts/openapi.yaml](../../contracts/openapi.yaml)) — keine versteckten Endpunkte.

| | |
|---|---|
| Status | Alle Befehle lösen gegen den aktuellen Vertrag auf (per Test erzwungen); Modell Kunde → Abonnement → Projekt → Umgebung → Services/Domains/Sicherungen/DNS/Cron/SSH/PHP/Store; getestet mit `httptest` |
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

Globale Optionen für alle Befehle: `--json` (rohes API-JSON), `--quiet` (nur IDs, z. B. für `$(…)` in Skripten), `--yes`/`-y`, `--lang`, `--verbose`/`-v` (zeigt den stabilen Fehler-`code`), `--server`, `--subscription`/`-s`, `--project`/`-p`, `--env`/`-e`, `--no-wait`, `--reauth password|totp`, `--password-stdin`.

Ausgabe: Tabelle (Standard), `--json` für Skripte, `--quiet` nur IDs (bei Jobs die ID der entstandenen Ressource). Bei `get` statt `show` (z. B. `nexus services get web`) gilt dasselbe.

Listen akzeptieren `--q`, `--sort`, `--page`, `--per-page`. Ohne `--page` holt das CLI alle Seiten (je 100); `--json` gibt dann eine Hülle `{items,total,page,perPage}` mit allen Elementen unverändert aus. Mit `--page` kommt genau die Seite des Servers.

**Auflösung von Namen:** Abonnements, Kunden, Projekte (ID, Kürzel oder Name), Umgebungen (ID, Name oder Art, z. B. `shop/staging`), Services, Domains, Sicherungen (Bezeichnung) und Tokens lassen sich per ID oder Namen angeben. Bei Mehrdeutigkeit mit `-s`, `-p`, `-e` eingrenzen oder die ID nehmen.

| Befehl | Wirkung | API |
|---|---|---|
| `login [--email E] [--password-stdin/--token-stdin] [--mfa-method totp/recovery] [--code C]` | Anmelden (ggf. MFA), Token speichern | `POST /auth/login`, `POST /auth/mfa/verify`, `GET /me` |
| `logout` | Token widerrufen und lokal löschen | `POST /auth/logout` |
| `whoami` | Benutzer, Rollen, Fähigkeiten | `GET /me` |
| `status` | Serverzustand und Übersicht (ohne Anmeldung nur der Zustand) | `GET /health`, `GET /overview` |
| `tokens list` | Persönliche Tokens | `GET /me/tokens` |
| `tokens create <name> --cap a,b [-s S [-p P]] [--expires-days N]` | Token anlegen (Wert nur einmal) | `POST /me/tokens`, `GET /subscriptions`, `GET /projects` |
| `tokens revoke <id/name>` | Token widerrufen | `DELETE /me/tokens/{tokenId}` |
| `customers list` | Kunden auflisten | `GET /customers` |
| `customers show <c>` | Kunde anzeigen (auch `get`) | `GET /customers/{customerId}` |
| `customers create <name> --email E [--kind company/individual] [--owner E]` | Kunde anlegen | `POST /customers` |
| `customers delete <c>` | Kunde löschen (Plan, Reauth) | `DELETE /customers/{customerId}` |
| `subscriptions list [--customer C]` | Abonnements auflisten | `GET /subscriptions` |
| `subscriptions show <s>` | Abonnement anzeigen | `GET /subscriptions/{subscriptionId}` |
| `subscriptions create <name> --customer C --plan P [--isolation I]` | Abonnement buchen (Job) | `POST /subscriptions`, `GET /plans` |
| `subscriptions delete <s>` | Abonnement löschen (Plan, Reauth) | `DELETE /subscriptions/{subscriptionId}` |
| `projects list` | Projekte auflisten | `GET /projects` |
| `projects show <p>` | Projekt anzeigen | `GET /projects/{projectId}` |
| `projects create <name> [-s S] [--slug] [--isolation]` | Projekt anlegen (Job) | `POST /subscriptions/{subscriptionId}/projects` |
| `projects delete <p>` | Projekt zum Löschen markieren (Karenzzeit; Plan, Reauth) | `DELETE /projects/{projectId}` |
| `projects purge <p>` | endgültig löschen: **nur im Panel** (zweite Signatur) | `POST /projects/{projectId}/purge` |
| `envs list [p]` | Umgebungen eines Projekts (Alias `environments`) | `GET /projects/{projectId}/environments` |
| `envs show <e>` | Umgebung anzeigen | `GET /environments/{environmentId}` |
| `envs clone <e> --name N [--kind staging/preview] [--branch B] [--with-data/--no-data] [--expires T]` | Umgebung klonen (Plan) | `POST /projects/{projectId}/environments` |
| `envs promote <e> [--services a,b]` | Staging/Vorschau nach Produktion (Plan) | `POST /environments/{environmentId}/promote` |
| `envs delete <e>` | Umgebung löschen (Plan, Reauth) | `DELETE /environments/{environmentId}` |
| `envs purge <e>` | endgültig löschen: **nur im Panel** | `POST /environments/{environmentId}/purge` |
| `services list [--kind K] [--status S]` | Services (Filter `-s`, `-p`, `-e`) | `GET /services` |
| `services show <s>` | Service anzeigen | `GET /services/{serviceId}` |
| `services create <name> -e E --kind website/app/database/catalog …` | Service anlegen (Datenbank-Zugangsdaten einmalig) | `POST /environments/{environmentId}/services` |
| `services deploy <s> [--ref REF]` | Deployment starten, auf den Job warten | `POST /services/{serviceId}/deployments` |
| `services rollback <s> [deploymentId]` | Zurücksetzen mit `impact` (Plan) | `POST /services/{serviceId}/rollback`, `GET /services/{serviceId}/deployments` |
| `services logs <s> [-n 200] [-f] [--since 10m]` | Logzeilen; `-f` folgt (alle 2 s, nur neue) | `GET /services/{serviceId}/logs` |
| `services start <s>` | Service starten | `POST /services/{serviceId}/start` |
| `services stop <s>` | Service stoppen | `POST /services/{serviceId}/stop` |
| `services restart <s>` | Service neu starten | `POST /services/{serviceId}/restart` |
| `services delete <s>` | Service löschen (Plan, Reauth) | `DELETE /services/{serviceId}` |
| `services env get <s>` | Variablen anzeigen (Geheimnisse nie lesbar) | `GET /services/{serviceId}/env` |
| `services env set <s> K=V… [--secret]` | Variablen setzen; `K=-` liest den Wert von stdin | `PATCH /services/{serviceId}/env` |
| `services env unset <s> K…` | Variablen entfernen | `PATCH /services/{serviceId}/env` |
| `deploy <s> [--ref REF]` | Kurzform von `services deploy` | `POST /services/{serviceId}/deployments` |
| `logs <s> [-f]` | Kurzform von `services logs` | `GET /services/{serviceId}/logs` |
| `domains list` | Domains auflisten | `GET /domains` |
| `domains show <d>` | Domain mit Nachweis und Ziel anzeigen | `GET /domains/{domainId}` |
| `domains add <host> -e E [--service S]` | Domain anlegen; nennt TXT- und DNS-Ziel | `POST /environments/{environmentId}/domains` |
| `domains verify <d>` | Eigentumsnachweis prüfen | `POST /domains/{domainId}/verify` |
| `domains rename <d> <neuer-host> [--redirect-days N]` | Hostname ändern (Plan, Job) | `POST /domains/{domainId}/rename` |
| `domains temp <service> [--label NAME] [--expires T]` | Temporäre Adresse unter einer Server-Domain ausstellen | `POST /services/{serviceId}/temporary-addresses` |
| `domains remove <d>` | Domain entfernen (Plan, Reauth; auch `delete`) | `DELETE /domains/{domainId}` |
| `dns zones` | DNS-Zonen | `GET /dns/zones` |
| `dns records list <zone>` | Einträge einer Zone (Domain oder ID) | `GET /dns/zones/{zoneId}/records` |
| `dns records add <zone> <name> <type> <value> [--ttl N] [--priority N]` | Eintrag anlegen | `POST /dns/zones/{zoneId}/records` |
| `dns records delete <zone> <recordId>` | Eintrag löschen (Plan) | `DELETE /dns/zones/{zoneId}/records/{recordId}` |
| `backups list [-e E] [--kind K]` | Sicherungen | `GET /backups` |
| `backups create -e E [--label L]` | Sicherung anlegen (Job) | `POST /environments/{environmentId}/backups` |
| `backups restore <b> [--mode in_place/new_environment/files] [--new-env N] [--paths a,b] [--overwrite]` | Wiederherstellen mit `impact` (Plan) | `POST /backups/{backupId}/restore` |
| `backups delete <b>` | **nur im Panel** (zweite Signatur) | `DELETE /backups/{backupId}` |
| `backups targets` | Sicherungsziele (Betreiber) | `GET /system/backup-targets` |
| `backups policies list` | Sicherungsrichtlinien | `GET /backup-policies` |
| `backups policies create <name> --scope environment:ID --frequency daily --at 03:00 --targets T1,T2 [--keep-daily N]` | Richtlinie anlegen (Ziele per Name oder ID; statt `--frequency` geht `--cron "0 3 * * *"`) | `POST /backup-policies`, `GET /backup-policies/available-targets` |
| `backups policies run <policy>` | Richtlinie sofort ausführen (Job) | `POST /backup-policies/{backupPolicyId}/run` |
| `backups policies delete <policy>` | Richtlinie löschen (Plan) | `DELETE /backup-policies/{backupPolicyId}` |
| `cron list -e E` | Cron-Jobs einer Umgebung | `GET /environments/{environmentId}/cron-jobs` |
| `cron add <name> -e E --schedule "0 3 * * *" --command CMD [--service S]` | Cron-Job anlegen | `POST /environments/{environmentId}/cron-jobs` |
| `cron run <job> -e E` | Job sofort ausführen, Ausgabe zeigen | `POST /environments/{environmentId}/cron-jobs/{cronJobId}/run` |
| `cron delete <job> -e E` | Cron-Job löschen | `DELETE /environments/{environmentId}/cron-jobs/{cronJobId}` |
| `ssh list -e E` | SSH-/SFTP-Benutzer einer Umgebung | `GET /environments/{environmentId}/ssh-users` |
| `ssh add <user> -e E (--key-file F.pub/--password-auth) [--shell] [--service S]` | Benutzer anlegen (erzeugtes Passwort einmalig) | `POST /environments/{environmentId}/ssh-users` |
| `ssh delete <user> -e E` | Benutzer löschen (Plan) | `DELETE /environments/{environmentId}/ssh-users/{sshUserId}` |
| `php show <s>` | PHP-Version und -Einstellungen eines Services | `GET /services/{serviceId}/php` |
| `php set <s> [--version 8.3] [key=value…]` | PHP ändern (Plan; `opcache.enabled=true` für verschachtelte Felder) | `PUT /services/{serviceId}/php` |
| `store list [--kind template/extension]` | App-Vorlagen und Erweiterungen | `GET /store` |
| `store show <item>` | Eintrag anzeigen | `GET /store/{storeItemId}` |
| `store install <item> -e E [--name N]` | Vorlage als Service anlegen bzw. Erweiterung ins Projekt installieren | `POST /projects/{projectId}/extensions`, `POST /environments/{environmentId}/services` |
| `settings get [section]` | Systemeinstellungen als JSON (Betreiber) | `GET /system/settings`, `GET /system/settings/{section}` |
| `settings set <section> key.path=value…` | Abschnitt ändern (Merge-Patch mit Versionsstand; Reauth) | `PATCH /system/settings/{section}` |
| `jobs list [--status S] [--type T]` | Jobs | `GET /jobs` |
| `jobs show <id>` | Job anzeigen | `GET /jobs/{jobId}` |
| `jobs wait <id>` | Auf Job warten; Exit 4 bei Fehlschlag | `GET /jobs/{jobId}` |
| `notifications list [--unread]` | Benachrichtigungen (`nexus notifications` genügt) | `GET /notifications` |
| `notifications read <id>` | als gelesen markieren | `POST /notifications/{notificationId}/read` |
| `notifications read-all` | alle als gelesen markieren | `POST /notifications/read-all` |
| `system nodes` | Nodes (Fähigkeit `system.read`) | `GET /system/nodes` |
| `system cells [--drift]` | Zellen | `GET /system/cells` |
| `system updates` | Update-Stand (Betreiber) | `GET /system/updates` |
| `system updates check` | Auf Updates prüfen | `POST /system/updates/check` |
| `system updates channel <c>` | Kanal wählen | `PUT /system/updates/channel` |
| `system updates apply` | Installieren (Plan mit `version`) | `POST /system/updates/apply` |
| `system updates postpone --until 7d [--reason R] / --cancel` | Verschieben bzw. aufheben | `POST /system/updates/postpone`, `DELETE /system/updates/postpone` |
| `audit [--action A*] [--severity S] [--category C] [--from T] [--to T]` | Audit-Log (Betreiber), neueste zuerst | `GET /system/audit` |
| `docs` | Adressen von `/docs` und `/llms.txt` | – |
| `completion bash/zsh` | Shell-Vervollständigung aus der Befehlstabelle ausgeben | – |
| `version` | Version des CLI | – |

Befehle, die einen Job starten (`deploy`, `create`, Plan-Befehle), warten standardmäßig bis zum Ende; `--no-wait` gibt die Job-ID aus. Zugangsdaten, die ein Job nur einmal liefert (`result.secrets`), druckt das CLI einmal mit Hinweis.

Zeiten erscheinen in lokaler Zeit; Logtext und API-Daten werden von Steuerzeichen bereinigt (Logs sind Daten, keine Anweisungen).

## Vertragsprüfung

Die Befehlstabelle steht im Quelltext (`internal/cli/spec.go`): Jeder Befehl nennt die `operationId`s samt Methode und Pfad, die er aufruft. `make test` liest `contracts/openapi.yaml` mit einem kleinen YAML-Teilleser und schlägt fehl, wenn der Vertrag eine dieser Operationen streicht, umbenennt oder verschiebt. Außerdem prüft jeder `httptest`-Lauf, dass **jede** vom CLI gesendete Anfrage auf eine Operation des Vertrags auflöst. Aus derselben Tabelle entsteht die Shell-Vervollständigung:

```sh
source <(nexus completion bash)                       # bash
nexus completion zsh > "${fpath[1]}/_nexus"           # zsh
```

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

### Betrieb wie in Coolify/Plesk

```sh
nexus customers create "Acme GmbH" --email it@acme.example --owner chef@acme.example
nexus subscriptions create "Acme Hosting" --customer "Acme GmbH" --plan Pro
nexus store install wordpress -s "Acme Hosting" -p shop -e production --name blog
nexus domains add www.acme.example -e shop/production --service blog       # nennt TXT- und DNS-Ziel
nexus domains temp blog -e shop/production --label acme-demo               # Adresse ohne eigene Domain
nexus dns records add acme.example @ MX mail.acme.example --priority 10
nexus php set blog -e shop/production --version 8.3 memoryLimit=256M       # Plan, dann Rückfrage
nexus cron add Aufräumen -e shop/production --schedule "0 3 * * *" --command "php artisan schedule:run"
nexus ssh add deploy -e shop/production --key-file ~/.ssh/id_ed25519.pub
nexus backups policies create nightly --scope environment:ENV_ID --frequency daily --at 03:00 --targets Hetzner
nexus backups policies run nightly
nexus settings set general brandName="Acme Panel"                           # Betreiber
nexus status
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

`make -C components/cli test` startet `httptest`-Server und prüft je Befehlsgruppe: Anmeldung und Dateirechte `0600`, MFA (TOTP, falscher Code, nur Passkey), Token-Speicherung, Paginierung über mehrere Seiten, `--json`-Durchreichung, Plan-und-Bestätigen (Ja, Nein, `--yes`, Verweigerung ohne Terminal, Impact-Ausgabe), Reauth-Wiederholung mit Header, Ablehnung von `x-approval`-Aktionen, Warten auf Jobs (Exit 4), Log-Folgen ohne Doppelausgabe und mit bereinigten Steuerzeichen, Auflösung nach ID/Name/Kürzel, Geheimnisse einmalig, Sprachrückfall und Vollständigkeit der Kataloge. Dazu kommen die Vertragsprüfung (siehe oben), Tests je neuer Befehlsgruppe (Kunden, Abonnements, Domains umbenennen/temporär, DNS, Sicherungsrichtlinien, Cron, SSH, PHP, Store, Einstellungen, `status`, `--quiet`, Vervollständigung) und die lokalisierte Fehlerausgabe (`problem+json`).

## Meldungen und Sprachen

Die Texte stehen in `internal/cli/messages_{de,en,fr,es}.json` (per `embed` eingebunden). Plan-Schritte (`plan.*`, übernommen aus den UI-Katalogen), Benachrichtigungen und Job-Fehler werden aus Schlüssel und Parametern gerendert; unbekannte Schlüssel erscheinen als `schlüssel name=wert`. Fehlertitel liefert die Control Plane bereits in der Anfragesprache (siehe [contracts/i18n.md](../../contracts/i18n.md)).

## Grenzen

- Passkey-Anmeldung und zweite Signatur sind in einer CLI nicht möglich (siehe oben); dafür gibt es das Panel bzw. persönliche Tokens.
- `POST /auth/reauth` ist an die Sitzung gebunden. Ob ein persönliches Token es nutzen darf, legt der Server fest; sonst scheitern `x-reauth`-Aktionen mit dem Token und müssen mit einer Anmeldesitzung laufen.
- `docs` kennt keinen API-Pfad für `/docs` und `/llms.txt`; es bildet die Adressen aus dem Server-Ursprung.
- Kein `nexus.yaml`, kein Terraform-Provider, kein MCP (spätere Stufen, siehe [docs/api/README.md](../../docs/api/README.md)).
