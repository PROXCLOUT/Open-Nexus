# Stack-Anwendungen (z. B. KIWI)

Wo: Services. Manche Store-Vorlagen, zum Beispiel **KIWI**, legen bei der Installation mehr als einen Service an: die Vorlage selbst, eine PHP-Website und eine Datenbank. Im Panel sehen Sie das als **eine Anwendung**.

> Stand: verfügbar (Entwicklungsstand). Auf einem echten Host noch nicht ausprobiert. Ältere Installationen der Vorlage in Version 1.0.0 haben keinen Stack (siehe unten).

## Was nach der Installation entsteht

Der Plan der Installation nennt jeden Service. Danach gibt es drei Einträge in der Umgebung:

| Service | Rolle |
|---|---|
| `kiwi` | die **Anwendung** (der Vorlagen-Service, läuft nicht selbst) |
| `kiwi-web` | die PHP-Website mit Startverzeichnis `public` |
| `kiwi-db` | die Datenbank (MariaDB) |

In der Service-Liste stehen Website und Datenbank **direkt unter der Anwendung**, eingerückt, mit dem Hinweis „gehört zu kiwi“. Die Anwendung trägt die Markierung „Anwendung“.

## Die Anwendung öffnen

Öffnen Sie `kiwi`. Die Reiter zeigen, was zur Anwendung gehört:

- **Übersicht**: Status von Website und Datenbank mit Links.
- **PHP**: Version, Erweiterungen und php.ini der Website, wie bei jeder PHP-Website.
- **Datenbank**: Verbindungsdaten, Passwort neu erzeugen, phpMyAdmin oder Adminer mit einem Klick, Fernzugriff.
- **Domains**, **Logs**: die der Website.
- **Einstellungen**: Startverzeichnis, Webserver, Ressourcen und Cron der Website. Im Gefahrenbereich löschen Sie die Anwendung.
- **Dateien** und **Terminal** (linke Leiste) öffnen die Dateien und das Terminal der Website.

Öffnen Sie `kiwi-web` oder `kiwi-db` direkt, steht oben „gehört zu kiwi“ mit einem Link zurück zur Anwendung.

## Anwendung löschen

Der Plan nennt Website und Datenbank. Sie wählen:

- **Anwendung mit Website und Datenbank löschen**: alle drei Services werden entfernt (mit Sicherung vorher, wie bei jedem Löschen).
- **Nur die Anwendung löschen**: Website und Datenbank bleiben als eigene Services bestehen.

Eine vorhandene Datenbank, die Sie bei der Installation nur **ausgewählt** haben, wird nie mitgelöscht.

## Vorlage ohne Stack (Version 1.0.0)

Eine ältere Installation hat keine eigene Website und keine Datenbank: Es gibt keinen PHP-Reiter. Einstellungen zeigt dann den Hinweis, dass die Vorlage keine eigene Website hat, mit einem Link zur neuen Version mit Stack. Installieren Sie diese Version, damit PHP, Startverzeichnis und Datenbank vorhanden sind.
