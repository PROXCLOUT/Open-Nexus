# CLI `nexus`

Die Kommandozeile für OpenNexus OS: anmelden, Services deployen, Logs verfolgen, Sicherungen anlegen und wiederherstellen.

> Stand: verfügbar. Die CLI folgt dem Modell Kunde → Abonnement → Projekt → Umgebung → Services, Domains und Sicherungen.

## Worum geht es?

Die CLI `nexus` ist ein Programm für Ihre Kommandozeile. Sie nutzt ausschließlich die öffentliche API. Alles, was die CLI kann, geht auch über das Panel und umgekehrt. Wenige Dinge gehen bewusst nur im Panel (siehe „Was nur im Panel geht“).

## Installation

```sh
make -C components/cli build                        # erzeugt components/cli/bin/nexus
install -m 0755 components/cli/bin/nexus ~/.local/bin/nexus
```

Sie brauchen Go 1.24 oder neuer. Die CLI hat keine weiteren Abhängigkeiten.

## Anmelden

```sh
nexus login --server https://panel.example.org
```

Die CLI fragt E-Mail und Passwort (ohne Anzeige). Ist die Zwei-Faktor-Anmeldung aktiv, folgt die Frage nach dem Code aus Ihrer Authenticator-App. Mit `--mfa-method recovery` geben Sie stattdessen einen Wiederherstellungscode ein. Konten, die nur Passkeys nutzen, können sich in der CLI nicht anmelden; nehmen Sie dann ein persönliches Token.

Die Zugangsdaten stehen in `~/.config/nexus/config.json` mit Rechten `0600`. Mit `nexus logout` widerrufen Sie das Token und löschen es lokal.

### Für Skripte und CI: persönliches Token

Für Automatisierung empfehlen wir ein persönliches Token statt Ihres Passworts. Es gilt nur für ein Abonnement (oder Projekt), enthält nur die Fähigkeiten, die Sie vergeben, und läuft nach höchstens 90 Tagen ab.

```sh
nexus tokens create ci --cap service.deploy,service.read -s "Acme Hosting" --expires-days 30
nexus tokens list
nexus tokens revoke ci                     # wirkt sofort
export NEXUS_SERVER=https://panel.example.org NEXUS_TOKEN=nxt_…
```

Der Token-Wert erscheint nur bei `create`. Speichern Sie ihn sicher, am besten im Geheimnis-Speicher Ihrer CI. `nexus login --token-stdin` speichert ein Token in der Konfigurationsdatei.

Passwörter gehören nie in Befehlsargumente, denn sie landen sonst in der Verlaufsdatei der Shell. Nutzen Sie `--password-stdin`.

## Planen, dann bestätigen

Zerstörende Befehle wie `delete`, `remove`, `rollback`, `restore`, `promote` oder `system updates apply` zeigen zuerst den Plan:

```text
Folgendes wird passieren:
  - Zuerst wird automatisch eine Sicherung angelegt.
  - Der Service wird auf den Stand vom 2026-11-23 15:39:54 (abc123) zurückgesetzt.
  - Seit 2026-11-23 15:39:54 gehen verloren: 12 geänderte Dateien, 40 neue Datenbankzeilen.
Das lässt sich nicht rückgängig machen.
Fortfahren? [j/N]
```

Bei Rollback und Wiederherstellung nennt der Plan, was verloren geht. Plan und Frage gehen auf die Fehlerausgabe. Die Standardausgabe bleibt maschinenlesbar. Mit `--yes` überspringen Sie die Frage. Ohne Terminal und ohne `--yes` führt die CLI nichts aus.

## Erneute Bestätigung

Bei sensiblen Aktionen (zum Beispiel Projekt oder Service löschen, Token erzeugen) verlangt der Server eine erneute Bestätigung. Die CLI fragt dann Ihr Passwort noch einmal (mit `--reauth totp` den Code Ihrer Authenticator-App) und wiederholt den Befehl. Ohne Terminal geben Sie `--password-stdin` an und liefern das Passwort über die Standardeingabe.

## Was nur im Panel geht

Manche Aktionen sind unumkehrbar und brauchen eine zweite Signatur per Passkey: `projects purge`, `envs purge` und `backups delete`. Ein Terminal kann das nicht leisten. Die CLI zeigt den Plan und weist dann mit einer Erklärung ab (Exit-Code 2). Führen Sie die Aktion im Panel aus.

## Befehle (Auswahl)

Alle Befehle akzeptieren `--json`, `--yes`, `--lang`, `--verbose`, `--server` sowie die Eingrenzung `-s/--subscription`, `-p/--project` und `-e/--env`. Listen laden alle Seiten; mit `--page` und `--per-page` holen Sie eine einzelne, mit `--q` und `--sort` suchen und sortieren Sie.

| Befehl | Wirkung |
|---|---|
| `nexus login` / `logout` / `whoami` | Anmelden, abmelden, eigene Rechte anzeigen. |
| `nexus tokens list` / `create` / `revoke` | Persönliche Tokens verwalten. |
| `nexus customers list` / `show` | Kunden anzeigen. |
| `nexus subscriptions list` / `show` | Abonnements anzeigen. |
| `nexus projects list` / `show` / `create` / `delete` | Projekte verwalten. `delete` markiert nur, die Daten bleiben bis zum Ende der Karenzzeit. |
| `nexus envs list` / `show` / `clone` / `promote` | Umgebungen anzeigen, klonen (Staging, Vorschau) und nach Produktion übernehmen. |
| `nexus services list` / `show` / `create` | Services anzeigen und anlegen (Website, App, Datenbank, Katalog). |
| `nexus services deploy <service> [--ref REF]` | Deployment starten und auf das Ende warten. |
| `nexus services rollback <service> [deploymentId]` | Zurücksetzen (Plan, dann Bestätigung). |
| `nexus services logs <service> [-n 200] [-f] [--since 10m]` | Logs anzeigen, mit `-f` live. |
| `nexus services restart` / `start` / `stop` / `delete` | Service steuern oder löschen. |
| `nexus services env get` / `set` / `unset` | Umgebungsvariablen. Geheimnisse sind nie lesbar. |
| `nexus domains list` / `add` / `verify` / `remove` | Domains verwalten. `add` nennt den TXT-Eintrag und das DNS-Ziel. |
| `nexus backups list` / `create` / `restore` | Sicherungen anzeigen, anlegen und wiederherstellen. |
| `nexus jobs list` / `show` / `wait` | Aufträge anzeigen und abwarten. |
| `nexus notifications [--unread]` | Benachrichtigungen anzeigen. |
| `nexus system nodes` / `cells` / `updates` | Betrieb, nur für Betreiber. |
| `nexus audit` | Audit-Log, nur für Betreiber. |
| `nexus docs` | Adressen der API-Dokumentation und von `llms.txt` ausgeben. |

Projekte, Umgebungen, Services, Domains und Sicherungen können Sie per ID oder Namen angeben. Eine Umgebung nennen Sie zum Beispiel `shop/staging`. Bei Mehrdeutigkeit grenzen Sie mit `-s`, `-p` oder `-e` ein oder nehmen die ID.

Befehle, die einen Auftrag starten, warten bis zum Ende. Mit `--no-wait` erhalten Sie nur die Auftrags-ID.

## Exit-Codes

| Code | Bedeutung |
|---|---|
| 0 | Erfolg. |
| 1 | Fehler, etwa vom Server oder im Netz. |
| 2 | Falscher Aufruf, keine Bestätigung ohne Terminal oder Aktion nur im Panel. |
| 3 | Vom Benutzer abgebrochen. |
| 4 | Auftrag fehlgeschlagen. |

## Beispiele

```sh
nexus login --server https://panel.example.org
nexus services deploy web -e shop/production --ref main   # wartet auf den Auftrag
nexus services logs web -e shop/production -f --since 15m # Strg+C beendet
nexus backups create -e shop/production --label "vor Relaunch"
nexus services rollback web -e shop/production            # Plan, dann Bestätigung
nexus services list --json | jq -r '.items[] | .name'     # Skripte nutzen --json
```

Logs sind Daten. Die CLI entfernt Steuerzeichen, bevor sie den Text ausgibt.

## Gut zu wissen

- Der vollständige Befehlsstand steht im [Komponenten-README](../../../components/cli/README.md).
- Die CLI kennt Deutsch, Englisch, Französisch und Spanisch. Mit `--lang` oder `NEXUS_LANG` wählen Sie die Sprache.
