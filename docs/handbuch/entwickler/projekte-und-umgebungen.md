# Projekte und Umgebungen

Wie Ihre Anwendungen im Panel organisiert sind: Abonnement, Projekt, Umgebung und die Dienste darin.

> Stand: in Umsetzung. Der Vertrag für Projekte und Umgebungen ist festgelegt. Im Entwicklungsstand hängen Services heute direkt am Abonnement. Die Ebenen Projekt und Umgebung folgen mit der Projektebene.

## Worum geht es?

Ein Projekt ist eine Anwendung mit allem, was dazugehört: Dienste, Domains, Sicherungen und Umgebungen. Eine Umgebung ist eine Ausprägung des Projekts. Jede Umgebung läuft in einer eigenen, abgeschotteten Zelle.

## Das Ressourcenmodell

```text
Kunde
└── Abonnement            Berechtigung, Kontingent, Abrechnung
    └── Projekt           Anwendung, Besitz- und Sicherheitsgrenze
        └── Umgebung      Produktion · Staging · Vorschau   (je eine Zelle)
            ├── Services  Website · App · Datenbank · Katalog
            ├── Domains
            └── Sicherungen
```

Die Begründung steht in [ADR-0010](../../decisions/adr-0010-project-layer-fortress.md) und [ADR-0011](../../decisions/adr-0011-environments-security-contracts.md).

## Umgebungen

| Umgebung | Zweck | Besonderheit |
|---|---|---|
| **Produktion** | Die echte Website für Besucher. | Existiert immer. |
| **Staging** | Testkopie der Produktion, um Änderungen zu prüfen. | Entsteht als Klon der Produktion. Produktiv-Secrets werden **nie** kopiert. |
| **Vorschau** | Kurzlebige Umgebung für einen einzelnen Branch. | Erhält nie Produktiv-Secrets oder Produktiv-Datenbankzugänge. |

Umgebungen untereinander haben kein gemeinsames Netz. Staging kann die Produktion nicht erreichen. Das ist Absicht.

## Stand auf Produktion übernehmen

Wenn Staging getestet ist, übernehmen Sie den Stand auf die Produktion (**promote**). Das läuft nach Plan-und-Bestätigen. Der Plan nennt, welche Revision übernommen wird und welche Dienste neu starten. Die Produktion wird vor der Übernahme gesichert.

## Ausgangssperre pro Umgebung

Jede Umgebung hat ihre eigene Ausgangssperre: Standard ist, dass Dienste nur Web (80 und 443) und DNS erreichen. Freigaben für weitere Ziele setzen Sie pro Umgebung. Port 25 bleibt für alle Zellen gesperrt. Mailversand läuft über die Mail-Zelle.

## Compose-Prüfung

Vor dem Start prüft das System eine Compose-Datei gegen die Sicherheitsregeln, als Trockenlauf. Standardmäßig abgelehnt werden: privilegierte Container, Host-Netz, Einhängungen von Host-Verzeichnissen außerhalb des Projekts (inklusive Docker-Socket), zusätzliche Kernel-Fähigkeiten und öffentlich veröffentlichte Datenbank-Ports.

## Gut zu wissen

- Löschen eines Projekts oder einer Umgebung markiert sie zuerst nur. Es gibt eine Karenzzeit, in der Sie es rückgängig machen können.
- Endgültiges Löschen braucht Plan-und-Bestätigen und die zweite Signatur.
- Kennungen für Zellen und Services sind stabil und aus der ID abgeleitet. Namen und Kürzel sind nur Anzeige und dürfen geändert werden.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `project.not_ready` | Das Projekt ist noch nicht bereit. | Warten Sie auf die Einrichtung. |
| `project.pending_deletion` | Das Projekt ist zum Löschen markiert. | Stellen Sie es wieder her oder warten Sie auf das endgültige Löschen. |
| `policy.violation` bei der Compose-Prüfung | Die Datei verletzt eine Regel. | Lesen Sie die genannten Regel-IDs und passen Sie die Datei an. |

Siehe auch: [Staging und Vorschau](staging-und-vorschau.md), [Services deployen](services-deployen.md).
