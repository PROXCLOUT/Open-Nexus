# CLI `nexus`

Die Kommandozeile für OpenNexus OS: anmelden, Services deployen, Logs verfolgen, Sicherungen anlegen.

> Stand: verfügbar (Entwicklungsstand). Achtung: Die CLI spricht derzeit noch das ältere Modell mit Projekten und Websites an. Die Befehle werden auf das Modell mit Abonnements, Projekten und Umgebungen angepasst. Die Befehlsnamen unten folgen dem heutigen Stand.

## Worum geht es?

Die CLI `nexus` ist ein Programm für Ihre Kommandozeile. Sie nutzt ausschließlich die öffentliche API. Alles, was die CLI kann, geht auch über das Panel und umgekehrt.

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

Das Passwort wird ohne Anzeige eingegeben. Für Skripte:

```sh
echo "$PASSWORT" | nexus login --email dev@example.org --password-stdin
```

Passwörter gehören nie in Befehlsargumente, denn sie landen sonst in der Verlaufsdatei der Shell.

Die Zugangsdaten stehen in `~/.config/nexus/config.json` mit Rechten `0600`. Mit `nexus logout` widerrufen Sie das Token und löschen die Datei.

Für CI und Skripte setzen Sie `NEXUS_SERVER` und `NEXUS_TOKEN`. Diese Werte haben Vorrang.

## Planen, dann bestätigen

Zerstörende Befehle wie `delete`, `remove`, `rollback`, `restore` oder `system updates apply` zeigen zuerst den Plan:

```text
Folgendes wird passieren:
  - Zuerst wird eine Sicherung des aktuellen Stands angelegt.
  - Die Website wird auf den Stand vom 2026-11-23 15:39:54 zurückgesetzt.
Das lässt sich nicht rückgängig machen.
Fortfahren? [j/N]
```

Plan und Frage gehen auf die Fehlerausgabe. Die Standardausgabe bleibt maschinenlesbar. Mit `--yes` überspringen Sie die Frage. Ohne Terminal und ohne `--yes` führt die CLI nichts aus.

## Befehle (Auswahl)

Alle Befehle akzeptieren `--json`, `--yes`, `--lang`, `--verbose` und `--server`.

| Befehl | Wirkung |
|---|---|
| `nexus login` / `logout` / `whoami` | Anmelden, abmelden, eigene Rechte anzeigen. |
| `nexus sites list` / `show` / `create` / `delete` | Websites verwalten. |
| `nexus deploy <site> [--ref REF] [--no-wait]` | Deployment starten und auf das Ende warten. |
| `nexus deployments <site>` | Verlauf der Deployments. |
| `nexus rollback <site> <deploymentId>` | Zurücksetzen (Plan, dann Bestätigung). |
| `nexus logs <site> [-n 200] [-f]` | Logs anzeigen, mit `-f` live. |
| `nexus domains list` / `add` / `remove` | Domains verwalten. |
| `nexus snapshots list` / `create` | Sicherungen anzeigen und anlegen. |
| `nexus restore <snapshotId>` | Wiederherstellen (Plan, dann Bestätigung). |
| `nexus jobs list` / `show <id> [--wait]` | Aufträge anzeigen. |
| `nexus notifications [--unread]` | Benachrichtigungen anzeigen. |
| `nexus system nodes` / `cells` / `audit` | Betrieb, nur für Betreiber. |
| `nexus system updates [check\|channel <c>\|apply]` | Updates prüfen und einspielen, nur für Betreiber. |

Websites, Projekte und Domains können Sie per ID oder Namen angeben. Bei Mehrdeutigkeit grenzen Sie mit `--project` ein oder nehmen Sie die ID.

## Exit-Codes

| Code | Bedeutung |
|---|---|
| 0 | Erfolg. |
| 1 | Fehler, etwa vom Server oder im Netz. |
| 2 | Falscher Aufruf, oder keine Bestätigung ohne Terminal. |
| 3 | Vom Benutzer abgebrochen. |
| 4 | Auftrag fehlgeschlagen. |

## Beispiele

```sh
nexus login --server http://127.0.0.1:8080
nexus deploy shop --ref main                  # wartet auf den Auftrag
nexus logs shop -n 100 -f                     # Strg+C beendet
nexus snapshots create shop --label "vor Relaunch"
nexus rollback shop 01H…                      # Plan, dann Bestätigung
```

Logs sind Daten. Die CLI entfernt Steuerzeichen, bevor sie den Text ausgibt.

## Gut zu wissen

- Der vollständige Befehlsstand steht im [Komponenten-README](../../../components/cli/README.md).
- Die CLI kennt Deutsch und Englisch. Mit `--lang` oder `NEXUS_LANG` wählen Sie die Sprache.
