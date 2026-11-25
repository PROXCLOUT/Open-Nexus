# Website anlegen

So legen Sie eine Website an, die sofort unter einer Plattform-Adresse erreichbar ist.

> Stand: verfügbar (Entwicklungsstand). Die genauen Beschriftungen der Schaltflächen folgen noch. Die Schritte beschreiben die Angaben, nach denen das Panel fragt.

## Worum geht es?

Eine Website ist ein Dienst in Ihrem Abonnement. Sie können zwischen drei Arten wählen. Das Panel richtet die Website ein, startet sie und gibt ihr eine Adresse.

## Die drei Arten

| Art | Wofür | Beispiel |
|---|---|---|
| **Statisch** | Reine HTML-Seiten ohne Programmierung auf dem Server. | Eine Visitenkarten-Seite. |
| **PHP** | Eine moderne PHP-Umgebung für Systeme wie WordPress. | Ein Blog oder ein Shop. |
| **PHP-Legacy** | Eine ältere PHP-Umgebung für bestehende Systeme, die sich nicht aktualisieren lassen. | Eine ältere Software, die Sie übernehmen. |

Wenn Sie nicht sicher sind, wählen Sie **Statisch** oder **PHP**. Fragen Sie im Zweifel Ihren Entwickler.

## Schritt für Schritt

1. Öffnen Sie **Services** im Menü.
2. Legen Sie einen neuen Service an und wählen Sie die Art **Website**.
3. Geben Sie einen Namen ein. Der Name dient nur der Anzeige, er steckt nicht in der Adresse.
4. Wählen Sie die Umgebungsart, falls das Panel sie anbietet. Für eine öffentliche Seite ist das die Produktion.
5. Bestätigen Sie die Anlage. Das System startet die Einrichtung im Hintergrund. Der Status wechselt von „Einrichtung“ auf „online“.
6. Öffnen Sie die Adresse des Services. Sie finden sie auf der Detailseite. Sie hat das Format `<service>.<abonnement>.<domain>`.
7. Laden Sie Ihre Dateien hoch oder verbinden Sie Ihr Projekt, je nach Art. Die Details dazu stehen in den Entwickler-Seiten.

## Startverzeichnis festlegen

Die Website wird aus dem Ordner **www** Ihres Projekts ausgeliefert. Liegt Ihre `index.html` oder `index.php` direkt dort, brauchen Sie nichts einzustellen. Viele Anwendungen halten ihre öffentlichen Dateien aber in einem Unterordner. Dann legen Sie dieses **Startverzeichnis** (englisch *Document Root*) fest:

| Anwendung | Startverzeichnis |
|---|---|
| Einfache HTML-Seite, WordPress | `.` (der Ordner `www` selbst) |
| Laravel, Symfony | `public` |
| Contao, Drupal | `web` |

1. Öffnen Sie den Service und dann den Reiter **Einstellungen**.
2. Unter **Startverzeichnis** tippen Sie den Pfad ein oder wählen mit **Ordner wählen** einen Ordner unter `www` aus.
3. Wählen Sie **Startverzeichnis anwenden** und bestätigen Sie den Plan.

Der Pfad gilt relativ zu `www`: ohne führenden Schrägstrich, ohne `..`, höchstens 10 Ordnerebenen, erlaubt sind Buchstaben, Ziffern, `.`, `-` und `_`. Die Änderung gilt sofort und braucht keine neue Bereitstellung; die Website ist dabei höchstens eine Sekunde nicht erreichbar. Antwortet die Website danach nicht mehr, stellt das System das vorige Verzeichnis selbst wieder her. Beim Anlegen einer Website können Sie das Startverzeichnis schon im Formular wählen.

**Was Besucher sehen, solange nichts da ist:** Ist das Startverzeichnis leer, fehlt es oder liegt dort keine `index.html`, `index.htm` oder `index.php`, zeigt die Website die **Standardseite von OpenNexus** (nicht auffindbar für Suchmaschinen). Sobald Sie eine eigene Startdatei anlegen, erscheint sie ohne weiteres Zutun. Einzelne Dateien (`/bild.png`) und PHP-Skripte werden nie von der Standardseite überdeckt.

## Gut zu wissen

- Die Einrichtung dauert einen Moment. Solange der Status „Einrichtung“ zeigt, ist die Website noch nicht erreichbar.
- Eine Website bekommt automatisch ein gültiges Zertifikat. Ihre Besucher landen immer auf der verschlüsselten Version.
- Eine Website läuft in einem eigenen, abgeschotteten Bereich. Probleme einer anderen Website auf dem Server betreffen sie nicht.
- Anlegen ist eine Aktion, die Ihr Kontingent verbraucht. Die Grenzen Ihres Abonnements sehen Sie unter **Abonnements**.

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| Der Status bleibt auf „Einrichtung“. | Die Einrichtung hängt oder ist noch nicht abgeschlossen. | Warten Sie einige Minuten. Bleibt es so, öffnen Sie die Hilfe. |
| Der Status ist „Fehler“. | Der Dienst konnte nicht starten. | Öffnen Sie den Service und lesen Sie den Grund. Die Anzeige nennt den nächsten Schritt. |
| Die Meldung „Kontingent erreicht“ erscheint. | Ihr Abonnement hat seine Grenze erreicht. | Wechseln Sie den Plan oder wenden Sie sich an den Betreiber. |
| Die Seite zeigt eine Fehlermeldung. | Die Website ist gestartet, aber die Anwendung antwortet nicht. | Prüfen Sie die Dateien. Im Zweifel [Hilfe anfordern](hilfe-anfordern.md). |

Weitere Zustände erklärt die [Fehlerbehebung](../admin/fehlerbehebung.md) für Betreiber in einfacher Form.
