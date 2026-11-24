# WordPress verwalten

Wie Sie WordPress-Websites finden, aktualisieren, absichern und im Notfall zurücksetzen. Das Werkzeug ist für Kunden und Betreiber gleich; Betreiber sehen es in jeder Umgebung, Kunden in ihren eigenen.

> Stand: umgesetzt, bisher nur gegen das Fake-Backend und den Incus-Mock getestet (Entwicklungsstand 2026-11); auf echter Hardware noch nicht erprobt. **Noch nicht enthalten:** „Nach Staging klonen“ und der Probelauf im Staging (antworten weiter mit „Bald verfügbar“). Das Werkzeug arbeitet je Umgebung; eine Gesamtübersicht über alle Umgebungen gibt es noch nicht.

## Worum geht es?

Sie öffnen eine **Umgebung** und wählen links **WordPress**. Dort sehen Sie jede gefundene WordPress-Website mit ihrem Zustand:

- **In Ordnung**: alles aktuell, keine bekannte Schwachstelle.
- **Handlungsbedarf**: es gibt Aktualisierungen oder kleinere Schwachstellen.
- **Dringend**: eine schwere oder aktiv ausgenutzte Schwachstelle ist bekannt.

Bis zu sechs Websites erscheinen als Karten, ab sieben als Tabelle. Mit **Bestand erfassen** suchen wir die Websites neu (höchstens einmal in fünf Minuten); einmal am Tag geschieht das von selbst.

## WordPress neu installieren

**WordPress installieren** legt die Website aus der geprüften Store-Vorlage an, samt Datenbank. Sie geben Titel, E-Mail-Adresse, optional einen Administrator-Namen (nicht „admin“), die Sprache und die Absicherung an. Jedes Feld hat Hinweis, Hilfe und Beispiel. Sie sehen zuerst den Plan; erst Ihre Bestätigung startet die Installation. Das **Administrator-Passwort erscheint einmal** am Ende in einem Fenster. Speichern Sie es sofort, später ist es nicht mehr abrufbar.

Mit der Absicherung „Empfohlen“ schalten wir mit dem ersten Bestand den Datei-Editor im Admin, XML-RPC und die Anzeige von Benutzernamen ab und schützen die Konfiguration.

## Die Website im Detail

Eine Website hat sechs Bereiche.

| Bereich | Wofür |
|---|---|
| Übersicht | Version, Adresse, Zahl der Aktualisierungen und Schwachstellen, Wartungsmodus, Werkzeuge |
| Plugins | Version, aktiv oder nicht, bekannte Schwachstellen, einzeln aktualisieren oder deaktivieren |
| Themes | dasselbe für das Aussehen der Website |
| Sicherheit | Checkliste der Absicherungen, Schwachstellen, Prüfung der WordPress-Dateien |
| Updates | auswählen und in einem Zug einspielen; automatische Updates |
| Protokoll | alles, was an dieser Website geändert wurde |

### Aktualisieren

Auf **Updates** wählen Sie Kern, Plugins und Themes aus oder lassen mit „Sichere Updates auswählen“ alles markieren, was keinen großen Versionssprung bedeutet. Ablauf:

1. Plan ansehen: er nennt jede Komponente mit alter und neuer Version.
2. Bestätigen. **Vorher wird automatisch eine Sicherung angelegt.**
3. Aktualisierung in der Zelle der Website. Danach prüfen wir, ob WordPress noch antwortet.
4. Antwortet die Website nicht mehr, **wird sie aus der Sicherung zurückgesetzt**, und Sie erhalten eine Meldung.

Ein **großer Versionssprung** (bei WordPress selbst: 6.4 auf 6.7; bei Plugins: 8.x auf 9.x) braucht Ihre ausdrückliche Bestätigung („Ich kenne das Risiko“). Schlägt nur eine einzelne Komponente fehl (zum Beispiel ein Download), bleiben die übrigen aktualisiert und der Fehler steht im Ergebnis.

Dieselbe Kern-Aktualisierung erscheint auch im **Update-Center** unter „App-Pakete“; beide Wege starten denselben Auftrag.

### Automatische Updates

Es gilt die **Update-Richtlinie Ihres Abonnements** ([Software-Update-Center](../admin/software-update-center.md)). Im Wartungsfenster werden bei „Nebenversionen“ alle Plugin- und Theme-Updates ohne großen Versionssprung sowie Korrekturversionen von WordPress eingespielt, bei „nur Sicherheit“ nur jene, die eine bekannte Schwachstelle schließen. Große Versionssprünge laufen nie von allein. Ein Versuch pro Versionsstand: schlägt er fehl, startet er nicht alle paar Minuten neu.

### Absicherung

Die Checkliste auf **Sicherheit** erklärt jede Prüfung in einfachen Worten, was das Anwenden ändert und wie Sie es rückgängig machen:

| Prüfung | Was sie tut | Rückgängig |
|---|---|---|
| Dateirechte | keine Datei ist für alle beschreibbar | aus der Sicherung wiederherstellen |
| Datei-Editor aus | `DISALLOW_FILE_EDIT` | Wert wieder auf `false` |
| XML-RPC aus | Zusatzdatei `nexus-xmlrpc-off.php` (Jetpack und die WordPress-App brauchen XML-RPC) | Datei löschen |
| Benutzernamen verbergen | Zusatzdatei `nexus-no-user-enum.php` | Datei löschen |
| Konfiguration geschützt | `wp-config.php` nicht für alle lesbar (0640) | `chmod 0644` |
| Debug aus | `WP_DEBUG` auf `false` | Wert wieder auf `true` |
| Kein Benutzer „admin“, eigenes Tabellen-Präfix | nur Hinweise, nichts wird automatisch geändert | – |

### Schwachstellen

Kern und Plugins werden mit derselben signierten Datenquelle abgeglichen wie alles andere ([Schwachstellen (CVE)](../admin/schwachstellen-und-cve.md)). Die Tabelle nennt je Plugin die Kennung, den Schweregrad und die Version, ab der das Problem behoben ist. Ein verwundbares Plugin deaktivieren Sie zuerst; die Dateien bleiben, und Sie können es jederzeit wieder einschalten. Die Quelle WPVulnerability ist standardmäßig aus; ohne sie erkennen wir Kernlücken aus dem OSV-Feed, Plugin-Lücken erst, wenn der Feed sie enthält. Neue Schwachstellen in Plugins melden wir als Hinweis `wordpress.vulnerable_plugin`.

### Wartungsmodus, Passwort, Suchen und Ersetzen

- **Wartungsmodus** zeigt Besuchern eine Hinweisseite (Status 503) und endet nach höchstens zwei Stunden von selbst. Ein vergessener Modus wird vom regelmäßigen Lauf beendet.
- **Administrator-Passwort zurücksetzen** erzeugt ein neues Passwort und beendet laufende Anmeldungen dieses Benutzers. Das Passwort steht einmal im Fenster; es gelangt nie in Protokoll, Meldung oder Audit. Betreiber brauchen dafür eine aktive Support-Freigabe des Kunden und eine frische Bestätigung per Passwort.
- **Suchen und Ersetzen** tauscht einen Text in der Datenbank aus, meist eine Adresse nach einem Umzug. Beide Texte dürfen nur Adress-Zeichen enthalten (Buchstaben, Ziffern und gängige Satzzeichen), höchstens 255 Zeichen, ohne Minus am Anfang. Der Plan zählt zuerst die Treffer, vor der Ersetzung wird eine Sicherung angelegt. Im Audit steht nur die Länge der Texte.

## Sicherheit des Werkzeugs

WP-CLI läuft **in der Zelle der Website als Projektbenutzer**, nie als `root` und nie auf dem Server. Das Panel schickt keinen Befehl, nur typisierte Angaben; nexusd baut daraus einen festen Aufruf aus einer **Positivliste** (zum Beispiel `core update`, `plugin update`, `theme update`, `maintenance-mode`, `search-replace` mit festem Muster). `eval`, `shell`, `db`, `package`, freie Plugin-Adressen und jede Shell sind nicht erreichbar; ein Test im Quelltext prüft, dass der Programmname nur an einer einzigen Stelle vorkommt. Lesende Aufrufe laufen ohne die Plugins und Themes der Website. Ausgaben sind in der Größe begrenzt.

## Betreiber: Zeitgeber

Der Befehl `nexus:wordpress:run` gehört in einen Zeitgeber (alle paar Minuten, zum Beispiel neben `nexus:vulnerabilities:check`). Er erfasst einmal am Tag den Bestand, beendet vergessene Wartungsmodi und startet erlaubte automatische Updates im Wartungsfenster.

## Grenzen

- Plugin- und Theme-Installation aus freien Adressen gibt es bewusst nicht.
- Multisite wird erkannt und angezeigt, nicht gesondert verwaltet.
- Die Probe im Staging und „Nach Staging klonen“ fehlen noch ([Roadmap](../../versions/1.2.md)).
- Die Installation läuft als Dienst `kind: catalog`; ihr Auftrag heißt `service.create` (nicht `wordpress.install`).
