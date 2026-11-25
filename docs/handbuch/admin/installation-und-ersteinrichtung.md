# Installation und Ersteinrichtung

Wie Sie OpenNexus OS heute lokal in Betrieb nehmen und wie die Installation als fertiges Image später aussehen soll.

> Stand: verfügbar (Entwicklungsstand) für den Entwicklungsstack. Stand: geplant (Stufe 0) für das installierbare Basis-Image mit Rescue-Installer.

## Worum geht es?

OpenNexus OS wird als eigenes Betriebssystem-Image ausgeliefert, nicht als Programm, das Sie auf einem fremden System installieren ([ADR-0001](../../decisions/adr-0001-distribution-not-panel.md)). Das fertige Image ist noch nicht verfügbar. Dieser Abschnitt zeigt deshalb zwei Wege: den heutigen Entwicklungsstack und das Zielbild.

## Heute: Entwicklungsstack

Der Entwicklungsstack ist kein Produktivbetrieb. Er nutzt SQLite und ein Fake-Backend für Zellen. Er eignet sich zum Ausprobieren, Testen und Entwickeln.

### Voraussetzungen

| Werkzeug | Version |
|---|---|
| Go | 1.24 oder neuer |
| PHP | 8.4 |
| Composer | 2.x |
| Node.js | 20 LTS |
| make | beliebig |

Die Installation der Werkzeuge ohne Root-Rechte beschreibt [Entwicklungsumgebung](../betrieb/entwicklungsumgebung.md).

### Schritte

1. Repository klonen.
2. Einmalige Einrichtung ausführen: Abhängigkeiten der Control Plane und der UI installieren.
3. Den Stack starten:

   ```sh
   scripts/dev.sh
   ```

   Beim ersten Start werden Datenbank-Migrationen ausgeführt und Demodaten angelegt.
4. Die Oberfläche unter `http://localhost:5173` öffnen und sich mit einem Demo-Zugang anmelden. Die Demo-Zugänge stehen in [Entwicklungsumgebung](../betrieb/entwicklungsumgebung.md).
5. Eigenen Betreiber anlegen, bevor Sie Demo-Zugänge abschalten:

   ```sh
   bin/console nexus:user:create <email> <name> --operator
   ```

   Der Befehl läuft im Verzeichnis `components/control-plane`.

### Was der Entwicklungsstack nicht kann

- Keine echten Zellen. nexusd läuft mit dem Fake-Backend, Websites werden nicht wirklich isoliert.
- Keine Produktionsdatenbank. Getestet wird auf SQLite, PostgreSQL ist als Ziel vorgesehen.
- Kein automatischer Start als Dienst.

## Auf einem gemieteten Server (Hetzner Cloud)

Wer OpenNexus OS auf einem Hetzner-VPS betreiben will, findet Servergröße, Firewall, cloud-init, Host-Setup, Mail (Port 25, PTR) und Sicherung auf eine Storage Box im Runbook [Hetzner Cloud](../../betrieb/hetzner.md). Stand: Debian 13 mit `scripts/host-setup.sh`, noch nicht das Image.

## Zielbild: Installation vom Image

Die Installation soll so aussehen. Die Schritte sind geplant und noch nicht umgesetzt.

```text
Image laden (ISO, USB oder Cloud-Image)
    │
    ▼
Rescue-Installer startet, prüft Hardware und Netz
    │
    ▼
Festplatte wird eingerichtet (nur-lesendes Basissystem, A/B-Partition für Updates)
    │
    ▼
Ersteinrichtung: Name des Servers, Betreiber-Konto, Zeitzone, Panel-Adresse
    │
    ▼
Basisprüfung des Servers (Grundprüfung, siehe Server verbinden)
    │
    ▼
Server ist betriebsbereit, Panel erreichbar
```

Ein Server darf erst Kundenarbeit annehmen, wenn die Basisprüfung besteht. Siehe [Sicherheitsmodell](../betrieb/sicherheitsmodell.md).

## Produktionsbetrieb: Mindestkonfiguration

Bis das Image verfügbar ist, betreiben Sie die Control Plane selbst. Diese Variablen sind in Produktion wichtig:

| Variable | Bedeutung |
|---|---|
| `APP_ENV=prod` | Schaltet den Produktionsmodus ein. |
| `APP_SECRET` | Eigenes, zufälliges Geheimnis (mindestens 32 Zeichen, z. B. `openssl rand -base64 48`). Es schützt auch die gespeicherten Geheimnisse und die Bestätigungs-Token. Mit dem Dev-Wert aus `.env` oder einem zu kurzen Wert startet die Control Plane in `prod` nicht. Nicht in `.env` im Repo, sondern als Umgebungsvariable oder in einer Datei `0600` außerhalb des Repos. |
| `DATABASE_URL` | PostgreSQL-Verbindung. |
| `NEXUS_UPDATE_PUBKEY` | Öffentlicher Schlüssel für den Update-Feed. In Produktion Pflicht. |
| `NEXUS_BASE_DOMAIN` | Basis-Domain für Plattform-Adressen. |
| `DEFAULT_URI` | Öffentliche Adresse des Panels, für Links in E-Mails. |
| `MAILER_DSN`, `MAILER_FROM` | E-Mail-Versand. |

Die vollständige Liste steht im [Komponenten-README der Control Plane](../../../components/control-plane/README.md).

Dazu laufen als Dienste:

- der Worker für Aufgaben und Zustellung: `messenger:consume async delivery`
- stündlich: `nexus:updates:check` und `nexus:reconcile`
- alle paar Minuten: `nexus:maintenance:run`, `nexus:vulnerabilities:check` (Schwachstellen-Abgleich, Digests, automatische Updates) und `nexus:billing:run` (Abgleich und Mahnlauf der Abrechnung, tut nichts ohne aktivierten Connector)

Alle Dienste laufen unter einem unprivilegierten Benutzer. Die Control Plane startet selbst keine Prozesse und läuft nie als root.

## Gut zu wissen

- Ohne laufenden Worker bleiben neu angelegte Abonnements im Status „provisioning“. Das ist kein Fehler des Panels, sondern fehlt die Hintergrundarbeit.
- Demo-Zugänge gehören nicht in eine produktive Umgebung.

## Wenn etwas nicht klappt

| Symptom | Ursache | Nächster Schritt |
|---|---|---|
| Abonnements bleiben auf „provisioning“. | Der Worker läuft nicht. | Starten Sie den Worker und prüfen Sie die Logs. |
| `/api/v1/health` antwortet nicht. | Die API läuft nicht oder der Port ist falsch. | Prüfen Sie den Dienst und den Port `8080`. |
| Die Anmeldung schlägt fehl. | Konto fehlt oder falsches Passwort. | Legen Sie den Betreiber mit `nexus:user:create` neu an. |
