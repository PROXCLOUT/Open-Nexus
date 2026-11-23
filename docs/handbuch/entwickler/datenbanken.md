# Datenbanken

Wie Sie eine Datenbank als eigenen Service anlegen, sie mit Ihrer Anwendung verbinden und Passwörter erneuern.

> Stand: verfügbar (Entwicklungsstand) für MariaDB und PostgreSQL als Service, Passwort-Erneuerung und Sicherungen mit Konsistenz. Die Umgebungsebene folgt mit den Projekten.

## Worum geht es?

Eine Datenbank ist ein eigener Service in Ihrer Zelle. Sie ist nie aus dem Internet erreichbar, sondern nur von den Services Ihres Projekts. Jede Anwendung bekommt einen eigenen Benutzer mit minimalen Rechten. Ein gemeinsames Root-Konto gibt es nicht.

## Unterstützte Systeme

| System | Hinweis |
|---|---|
| **MariaDB** | Für Systeme wie WordPress oder klassische PHP-Anwendungen. |
| **PostgreSQL** | Für moderne Anwendungen und Systeme, die PostgreSQL verlangen. |

## Schritt für Schritt: Datenbank anlegen

1. Öffnen Sie **Services** und legen Sie einen Service der Art **Datenbank** an.
2. Wählen Sie das System und die Version.
3. Bestätigen Sie. Das Panel legt die Datenbank an.
4. Das **Datenbankpasswort wird einmalig angezeigt**. Speichern Sie es sofort in einem Passwortmanager oder als Geheimnis Ihres Services.

## Verbindung

Die Verbindungsdaten zeigt das Panel unter dem Service:

| Angabe | Bedeutung |
|---|---|
| Host | Der Name des Dienstes innerhalb der Zelle. Er ist nur von dort erreichbar. |
| Port | Der Standardport des Systems. |
| Datenbank | Der Name der Datenbank. |
| Benutzer | Der eigene Benutzer dieser Anwendung. |
| Passwort | Nicht angezeigt. Es steht nur in Ihren Geheimnissen. |

Verbinden Sie Ihre Anwendung über die Variablen, die das Panel verwaltet. Die Verbindung zur Datenbank in Ihrem Code verwenden Sie mit dem Host-Namen, nicht mit einer öffentlichen Adresse.

## Passwort erneuern

1. Öffnen Sie die Datenbank und wählen Sie **Passwort erneuern**.
2. Prüfen Sie den Plan und bestätigen Sie. Für diese Aktion müssen Sie sich erneut bestätigen.
3. Das neue Passwort erscheint **einmalig** im Ergebnis des Auftrags.
4. Verbundene Services erhalten es über verwaltete Variablen.

## Sicherungen

Eine Datenbank wird mit der Umgebung gesichert. Zwei Konsistenzarten:

- **Anwendung:** Das System ruhigt die Datenbank vor dem Kopieren. Der Stand stimmt, ist aber die sicherere Wahl für Datenbanken.
- **Absturz:** Der Stand wird gesichert, wie er gerade ist. Schneller, aber ohne Ruhigstellung.

Eine Sicherung zählt erst als verlässlich, wenn ein Restore-Test bestanden hat. Siehe [Sicherungen und Zeitreise](../kunden/sicherungen-und-zeitreise.md).

## Gut zu wissen

- Eine Datenbank ist nie öffentlich erreichbar. Diese Regel prüft das System laufend (`db.never_public`).
- Ein Datenbank-Port wird nie für das Internet veröffentlicht (`compose.no_public_db_ports`).
- Eine Datenbank für Vorschau-Umgebungen bekommt keine Produktionszugänge.
- Ein Löschen einer Datenbank ist endgültig. Das Panel verlangt dafür Plan-und-Bestätigen und eine erneute Bestätigung.

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| `database.exists` | Der Name ist schon vergeben. | Wählen Sie einen anderen Namen. |
| Die Anwendung kann nicht verbinden. | Host, Port, Benutzer oder Passwort stimmen nicht. | Prüfen Sie die Angaben. Bei einem neuen Passwort die Variable aktualisieren. |
| `service.not_running` | Die Datenbank ist gestoppt. | Starten Sie den Service. |
| Restore-Test fehlgeschlagen | Die Datenbank antwortet nach der Wiederherstellung nicht. | Neue Sicherung anlegen und testen. |
