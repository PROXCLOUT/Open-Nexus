# Umgebung zurücksetzen und löschen

Wo: Umgebung › Einstellungen › Gefahrenbereich. Beides ist eine sensible Aktion: Sie sehen zuerst einen **Plan**, bestätigen ihn und geben dafür Ihr Passwort noch einmal ein.

> Stand: verfügbar (Entwicklungsstand). Auf einem echten Host noch nicht ausprobiert.

## Wer darf das?

Das Zurücksetzen und das Löschen der **Produktionsumgebung** braucht dieselbe Berechtigung wie das Löschen eines Projekts (`project.delete`: Inhaber des Abonnements). Sie dürfen also Ihre eigene Umgebung zurücksetzen. Rollen darunter (Admin, Entwickler, Redakteur, Nur lesen) sehen die Knöpfe nicht, die API antwortet `403`. Andere Kunden sehen Ihre Umgebung gar nicht (`404`).

## Umgebung zurücksetzen

Für **jede** Umgebung, auch die Produktion. Das Zurücksetzen löscht alles, was in der Umgebung läuft, und lässt die Umgebung leer zurück:

| Wird gelöscht | Bleibt erhalten |
|---|---|
| alle Services: Websites, Apps, Datenbanken, Services aus Store-Vorlagen | die Umgebung selbst und ihren Container (Limits, Ausgangssperre) |
| Cron-Jobs und SSH-Benutzer | die temporäre Adresse |
| auf Wunsch: gemeinsame Umgebungsvariablen (Schalter, standardmäßig **aus**) | die Domains: sie werden von den gelöschten Services gelöst, der Eintrag bleibt, ohne Ziel |
| auf Wunsch: alle Dateien unter `/srv/project` (Schalter, standardmäßig **aus**) | alle Sicherungen |

Die Variablen einzelner Services verschwinden immer mit dem Service. Gebühren für entfernte Store-Vorlagen werden freigegeben, wie beim Löschen eines einzelnen Services.

### Schritt für Schritt

1. Öffnen Sie die Umgebung › **Einstellungen** und im Gefahrenbereich **Umgebung zurücksetzen**.
2. Wählen Sie die beiden Schalter (beide aus = nur die Services gehen).
3. Prüfen Sie den Plan: Er nennt die Zahlen (Services, Datenbanken, Cron-Jobs, SSH-Benutzer), dass **zuerst ein Schnappschuss** angelegt wird, was bleibt und wie Sie zurückgehen.
4. Bestätigen Sie. Der Auftrag zeigt jeden Schritt im Protokoll (Schnappschuss, Cron, SSH-Benutzer, jeder Service, Variablen, Dateien).

### Rückgängig machen

Vor dem Löschen legt das Panel einen Schnappschuss des ganzen Containers an (Sicherung „reset: <Umgebung>“). Zusätzlich legt nexusd vor jedem Löschen eines Services, einer Datenbank oder von Dateien einen eigenen **geschützten** Schnappschuss an: Er lässt sich nur mit einer zweiten Signatur (Passkey) löschen und läuft nach **7 Tagen** von selbst ab.

Zurückholen: Sicherungen › Sicherung „reset: …“ › **Wiederherstellen** (siehe [Sicherungen](sicherungen-und-zeitreise.md)). Das stellt Dateien und Daten des Containers wieder her. Welche Services es gab, steht im Protokoll des Reset-Auftrags (Name und Art); Services legen Sie danach neu an oder stellen sie aus der Sicherung wieder her.

Das Zurücksetzen erscheint für Sie sichtbar im Audit-Protokoll (`environment.reset`).

## Umgebung löschen

Eine Staging- oder Vorschau-Umgebung löschen Sie wie bisher: Sie wird zum Löschen **markiert**, bleibt während der Löschfrist wiederherstellbar, danach wird sie endgültig entfernt. Administratoren des Betreibers (`system.purge`) können sie sofort endgültig löschen („Sofort endgültig löschen“).

### Die Produktionsumgebung löschen

Ein Projekt braucht immer eine Produktion. Deshalb gilt:

- **Es gibt eine andere aktive Umgebung** (Staging oder Vorschau): Sie wählen im Dialog die **neue Produktion**. Der Auftrag macht diese Umgebung zur Produktion (eigener Container, Daten und Services bleiben; ein Ablaufdatum einer Vorschau entfällt; sie bekommt die Limits der Produktion), danach wird die **alte Produktion** wie jede Umgebung zum Löschen markiert (normale Löschfrist, wiederherstellbar; sie ist ab jetzt eine Staging-Umgebung). Administratoren des Betreibers können sie danach auf ihrer Einstellungsseite sofort endgültig löschen.
- **Domains und die temporäre Adresse der alten Produktion wandern nicht mit.** Hängen Sie Ihre Domains vorher an die neue Produktion.
- **Es ist die einzige Umgebung:** Die Oberfläche erklärt das und bietet **Projekt löschen** oder **Umgebung zurücksetzen** an. Die API antwortet `409 environment.production_only`.

Das Löschen der Produktion erscheint im Audit-Protokoll als `environment.production_changed` (neue Produktion) und als Löschauftrag.

## Siehe auch

- [Sicherungen und Zeitreise](sicherungen-und-zeitreise.md)
- [Umgebungsvariablen](umgebungsvariablen.md)
- [Sicherheit](sicherheit.md) (erneute Bestätigung)
