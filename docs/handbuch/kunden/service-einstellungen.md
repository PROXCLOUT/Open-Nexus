# Service-Einstellungen

Hier stellen Sie Startverzeichnis, PHP, Webserver, Adressen und Ressourcen eines Services ein: Service › Einstellungen.

> Stand: verfügbar (Entwicklungsstand). Webserver-Einstellungen sind gegen den Caddy-Mock getestet, **auf einem echten Edge noch nicht**.

## Aufbau

Die Seite ist in Bereiche gegliedert; oben springen Sie mit einem Klick dorthin. Jedes Feld hat einen Hinweis, „Was ist das?“ und ein Beispiel. Änderungen, die die laufende Website betreffen, zeigen zuerst einen **Plan**; erst nach Ihrer Bestätigung passiert etwas.

| Bereich | Inhalt |
|---|---|
| Allgemein | Name (nicht änderbar), Startverzeichnis mit Vorschau des Pfads `/srv/project/www/<Ordner>` und Hinweis auf die Standardseite für leere Websites, Laufzeit, Pfad der Zustandsprüfung (Apps). Beschreibung und eigener Prüfpfad für Websites: **kommt**. |
| PHP | Version, Erweiterungen, php.ini-Werte (wie im PHP-Bereich). |
| Webserver | Weiterleitungen, Fehlerseiten, Zugriffsschutz, Header, Zwischenspeicher, Upload-Größe. |
| Domains und Adressen | Aktuelle Adresse, Link zur Domain-Verwaltung, temporäre Adresse. |
| Ressourcen und Betrieb | CPU, Arbeitsspeicher, Speicher der Umgebung im Vergleich zum Abonnement, Neustart, Wartungsmodus. |
| Cron-Jobs | Link zu den geplanten Aufgaben der Umgebung. |

## Webserver

- **www und Hauptadresse:** leitet `www.beispiel.de` auf `beispiel.de` um (oder umgekehrt), Status 301. Beide Adressen müssen zum Service zeigen.
- **HTTP auf HTTPS:** Besucher von `http://` landen auf `https://`.
- **Eigene Fehlerseiten (404, 500):** eine Datei in Ihrem Startverzeichnis (`404.html`, `fehler/500.html`). Der Webserver zeigt sie mit dem ursprünglichen Status. Fehlt die Datei, warnt der Plan.
- **Zugriffsschutz:** Benutzer mit Passwort (HTTP-Anmeldung) für die ganze Website. Passwörter werden nur geschrieben, nie angezeigt; leer lassen behält das alte. Dazu Listen mit IP-Adressen oder Bereichen (Zulassen/Sperren). Hinter dem Cloudflare Tunnel sind IP-Listen nicht verfügbar, weil alle Anfragen von `cloudflared` kommen (im Formular als „kommt“ markiert).
- **Header:** eine fertige Auswahl (Sicherheit, Sicherheit mit HSTS) plus eigene Header (`Name: Wert`, bis 20). Verboten sind u. a. `Host`, `Content-Type`, `Set-Cookie`, `Location`, `Authorization`; Werte ohne geschweifte Klammern.
- **Statische Dateien zwischenspeichern:** nur Bilder, Schriften, CSS und JavaScript.
- **Größte Anfrage:** 1 bis 2048 MB. PHP hat zusätzlich eigene Grenzen (`upload_max_filesize`, `post_max_size`).

Das Anwenden ist ein Auftrag „Webserver-Einstellungen anwenden“: die Adressen des Services werden am Eingang neu eingerichtet, **ohne Neustart und ohne neue Bereitstellung**.

## Wartungsmodus

Der Schalter unter „Ressourcen und Betrieb“ lässt Besucher die Wartungsseite sehen (Status 503); der Service läuft weiter. Ausschalten stellt die Website wieder her.

## Ressourcen

Die Balken zeigen den Container der Umgebung im Vergleich zu Ihrem Abonnement. Die Grenzen gelten für die **ganze Umgebung**. Kleinere Werte können einen kurzen Neustart des Containers auslösen; vorher fragt das Panel nach.

## Siehe auch

[Umgebungsvariablen](umgebungsvariablen.md) · [Website anlegen](website-anlegen.md) · [Temporäre Adresse](temporaere-adresse.md)
