# Staging und Vorschau

Wie Sie Änderungen gefahrlos testen: in einer Testkopie der Produktion (Staging) und in einer kurzlebigen Umgebung pro Branch (Vorschau).

> Stand: in Umsetzung. Der Vertrag für Umgebungen, Klonen und Übernehmen ist festgelegt. Die Funktionen folgen mit der Projektebene.

## Worum geht es?

Sie wollen eine Änderung prüfen, bevor Besucher sie sehen. Dafür gibt es zwei Umgebungen neben der Produktion.

## Staging

Staging ist eine Testkopie der Produktion.

- Sie entsteht als Klon der Produktion. Das kostet anfangs kaum Speicher.
- Produktiv-Secrets werden **nie** kopiert. Setzen Sie für Staging eigene Werte.
- Staging kann die Produktion nicht erreichen. Umgekehrt ebenso wenig.
- Eine Übernahme auf die Produktion (**promote**) braucht Plan-und-Bestätigen.

## Vorschau

Eine Vorschau gehört zu einem Branch. Sie entsteht, wenn Sie einen Branch zur Vorschau anlegen, und wird wieder entfernt, wenn der Branch zu Ende ist.

- Vorschau-Umgebungen erhalten nie Produktiv-Secrets oder Produktiv-Datenbanken.
- Fremde Beiträge bekommen eine Vorschau nur nach Freigabe.
- Die Vorschau ist unter einer eigenen Adresse erreichbar.

## Ablauf

```text
Branch "feature-x"
    │
    ▼
Vorschau-Umgebung (eigene Zelle, eigene Secrets, eigene Adresse)
    │   Test und Abnahme
    ▼
Staging (Klon der Produktion, eigene Secrets)
    │   Test mit produktionsnahen Daten
    ▼
Übernahme auf Produktion (promote, Plan-und-Bestätigen)
    │
    ▼
Produktion (vorher gesichert)
```

## Gut zu wissen

- Die Produktion wird vor jeder Übernahme gesichert. Ein Zurückspielen ist möglich.
- Staging und Vorschau zählen zusammen gegen das Limit „Umgebungen je Projekt“ Ihres Plans.
- Ein Löschen von Staging oder Vorschau ist zunächst eine Markierung mit Karenzzeit.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `environment.not_ready` | Die Umgebung wird noch eingerichtet. | Warten Sie. |
| Limit für Umgebungen erreicht | Ihr Plan erlaubt nicht mehr Umgebungen. | Entfernen Sie eine alte Vorschau oder wechseln Sie den Plan. |
| Staging erreicht die Datenbank der Produktion nicht | Das ist beabsichtigt. | Richten Sie in Staging eine eigene Datenbank ein. |
