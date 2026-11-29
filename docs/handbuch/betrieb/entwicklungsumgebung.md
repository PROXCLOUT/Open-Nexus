# Entwicklungsumgebung

So richten Sie OpenNexus OS lokal ein, starten den Entwicklungsstack, führen die Tests aus und arbeiten vertragsorientiert.

> Stand: verfügbar (Entwicklungsstand). Dieser Leitfaden gilt für Entwicklung, nicht für Produktion. Der vollständige Leitfaden steht in [development.md](../../development.md).

## Worum geht es?

Der Entwicklungsstack zeigt den lauffähigen Kern: Control Plane, Agent mit Fake-Backend, Worker und Oberfläche. Er ist nützlich zum Ausprobieren, Testen und Entwickeln.

## Voraussetzungen

| Werkzeug | Version | Zweck |
|---|---|---|
| Go | 1.24 oder neuer | nexusd und CLI |
| PHP | 8.4 | Control Plane |
| Composer | 2.x | PHP-Abhängigkeiten |
| Node.js | 20 LTS | Oberfläche |
| make | beliebig | Build von nexusd und CLI |

Ohne Root-Rechte installieren Sie die Werkzeuge nach `~/.local`. Das Skript `scripts/dev.sh` setzt den Pfad bereits.

## Einmalige Einrichtung

```sh
export PATH="$HOME/.local/bin:$PATH"
cd components/control-plane && composer install && cd -
cd components/ui && npm install && cd -
```

## Starten

```sh
scripts/dev.sh
```

Das Skript startet nexusd mit dem Fake-Backend, die PHP-API, den Worker und den Vite-Server. Beim ersten Lauf werden Migrationen ausgeführt und Demodaten angelegt. Logs liegen unter `.dev/logs`. Mit Strg+C beenden Sie alles.

| Dienst | Adresse |
|---|---|
| Oberfläche | `http://localhost:5173` |
| Control Plane | `http://127.0.0.1:8080` (Health: `/api/v1/health`) |
| nexusd (Fake) | `http://127.0.0.1:7701` |

Auf der Test-VM läuft derselbe Stack als Dienst `opennexus-dev` (`sudo systemctl start opennexus-dev`); den Ablauf dort beschreibt [development.md](../../development.md).

Demo-Zugänge (nur Entwicklung):

| E-Mail | Passwort | Rolle |
|---|---|---|
| `admin@example.test` | `admin` | Betreiber |
| `kunde@example.test` | `kunde` | Inhaber, Starter-Plan |
| `agentur@example.test` | `agentur` | Inhaber, Developer-Plan |
| `dev@example.test` | `dev` | Entwickler im Abonnement |

Zurücksetzen: Stack stoppen, die Datenbankdatei `components/control-plane/var/data.db` löschen und den Stack neu starten.

## Tests

| Komponente | Befehl |
|---|---|
| nexusd | `make -C components/nexusd test` |
| Control Plane | `components/control-plane/bin/phpunit` |
| CLI | `make -C components/cli test` |
| Oberfläche | `cd components/ui && npm test` |

Die Oberflächen-Tests prüfen unter anderem, dass alle Sprachen dieselben Schlüssel haben und dass keine festen Texte in Vorlagen stehen. Vor einem Commit führen Sie die Tests der betroffenen Komponenten aus. Ein Build der Oberfläche prüft zusätzlich die Typen.

## Vertragsorientierter Arbeitsablauf

1. **Vertrag zuerst ändern** (`contracts/`).
2. **Typen der Oberfläche neu erzeugen:** `npm run gen:api` im Verzeichnis `components/ui`.
3. **Control Plane implementieren:** Controller, Auftrag, Test. Neue Endpunkte müssen im Vertrag stehen, bevor sie entstehen.
4. **nexusd erweitern**, falls nötig: feste Operation, Backend-Umsetzung, Test.
5. **Oberfläche anpassen:** nur über den typisierten Client, Texte nur über Schlüssel.
6. Tests aller betroffenen Komponenten ausführen.

## Grundsätze für Beiträge

- Kleinste sinnvolle Änderung. Keine Funktionen auf Vorrat.
- Keine Shell-Ausführung, weder in PHP noch in nexusd. Jede Wirkung auf dem Host ist eine typisierte Operation.
- PHP läuft nie als root.
- Die Oberfläche nutzt nur die öffentliche API.
- Server senden Schlüssel und Parameter, nie fertige Sätze.
- Keine Secrets im Repository. Schlüssel außerhalb von `.dev/` niemals einchecken.

## Bekannte Grenzen

- Der Agent nexusd hat die Backends `fake` (Entwicklung) und `incus` (Test-VM). Was auf dem Test-Server geprüft ist, steht in [status.md](../../status.md).
- PostgreSQL ist das Zielsystem, getestet wird auf SQLite.
- Push-Nachrichten fehlen.
- Browser-Ende-zu-Ende-Tests gehören nicht zu `make test-all`.

## Wenn etwas nicht klappt

| Symptom | Nächster Schritt |
|---|---|
| Abonnements bleiben auf „provisioning“. | Der Worker fehlt. Starten Sie ihn oder prüfen Sie das Log `.dev/logs/worker.log`. |
| `scripts/dev.sh` findet `php` nicht. | Prüfen Sie `PATH` und die Installation von PHP 8.4. |
| Die Oberfläche lädt, aber Daten fehlen. | Prüfen Sie, ob die API auf Port 8080 läuft. |
