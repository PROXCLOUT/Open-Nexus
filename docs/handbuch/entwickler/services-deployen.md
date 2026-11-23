# Services deployen

Wie Sie Ihre Anwendung aus Git, aus einem Dockerfile, aus Compose oder aus einem Image ausrollen, prüfen lassen und bei Bedarf zurücksetzen.

> Stand: verfügbar (Entwicklungsstand) für Deployments aus Git und Images, Verlauf, Logs, Start, Stopp, Neustart und Rollback. Die Umgebungsebene (Staging, Vorschau) folgt mit den Projekten.

## Worum geht es?

Ein Service ist eine laufende Einheit in einer Zelle. Ein **Deployment** ist das Ausrollen einer bestimmten Version. Jedes Deployment bekommt eine Revision und einen Eintrag im Verlauf. Das System startet die neue Version, prüft sie und schaltet den Verkehr erst um, wenn sie gesund ist.

## Quellen

| Quelle | Wann | Angabe |
|---|---|---|
| **Git** | Ihr Code liegt in einem Repository. | Adresse, Branch oder Referenz, und die Bauart: Dockerfile, Compose oder automatisch erkennen. |
| **Image** | Sie haben ein fertiges Container-Image. | Name und Version des Images. |
| **Statisch, PHP, PHP-Legacy** | Eine Website. Siehe [Website anlegen](../kunden/website-anlegen.md). | Art der Laufzeit. |

Bei Git erkennt die Option **automatisch** ein Dockerfile oder eine Compose-Datei im Repository. Sie können auch explizit eine der beiden wählen.

## Der Ablauf eines Deployments

```text
Auslöser (Klick, CLI oder Webhook)
    │
    ▼
Vor-Sicherung (Schnappschuss des Dienstes)   ◄── Rückfallposition
    │
    ▼
Build in Wegwerf-Zelle (feste Zeit- und Speichergrenzen)
    │   Nein, Fehler ──► Deployment fehlgeschlagen, Fehlerzustand mit nächstem Schritt
    ▼
Compose- und Regelprüfung
    │   Nein, Verletzung ──► abgelehnt, Regel-IDs werden genannt
    ▼
Neue Version startet, Zustandsprüfung (health)
    │   Nein, Fehlschlag ──► alte Version bleibt aktiv, Fehlerzustand
    ▼
Beobachtungszeit (Neustart-Schleifen werden erkannt)
    │   Nein, Fehlschlag ──► Rückkehr zur alten Version (Ereignis service.deploy_rolled_back)
    ▼
Verkehr wird umgeschaltet, Deployment ist erfolgreich
```

Ein Deployment gilt erst als erfolgreich, wenn die Zustandsprüfung bestanden und die Beobachtungszeit vorüber ist. Erst dann wechselt der Verkehr. Schlägt etwas fehl, setzt das System zurück. So sehen Besucher keinen Ausfall, und das Panel meldet Ihnen den Grund.

## Schritt für Schritt: Deployment auslösen

1. Öffnen Sie den Service und wählen Sie **Deployments**.
2. Starten Sie ein neues Deployment. Optional wählen Sie eine Referenz (Branch, Tag oder Commit).
3. Das Panel zeigt den Fortschritt. Warten Sie, bis der Status **erfolgreich** zeigt.
4. Prüfen Sie den Dienst unter seiner Adresse.

Über die CLI: `nexus deploy <service> --ref main`. Die CLI wartet auf das Ende, mit `--no-wait` gibt sie nur die Auftrags-ID aus. Siehe [CLI](cli.md).

## Rollback

Ein Rollback setzt den Service auf ein früheres Deployment zurück.

- Vor dem Zurücksetzen zeigt der Plan, was verloren geht. Ein Rollback kann Daten betreffen, die seit dem Deployment geschrieben wurden.
- Das System sichert vorher den jetzigen Stand. Ein Rollback lässt sich also wieder rückgängig machen.
- Bestätigen Sie den Plan. Für diese sensible Aktion verlangt das Panel außerdem eine erneute Bestätigung.

## Zustandsprüfung

Die Zustandsprüfung ruft einen Pfad Ihrer Anwendung auf und erwartet eine Erfolgsantwort. Standard ist eine einfache Prüfung, die Sie im Service anpassen können. Ein Service gilt als **gesund**, wenn die Prüfung besteht. Wie oft sie wiederholt wird und wann ein Fehler als Fehlschlag zählt, legt das System fest.

## Gut zu wissen

- Jedes Deployment merkt sich Commit oder Image-Prüfsumme, den Auslöser und die handelnde Person. So finden Sie zu jeder Version zurück.
- Builds laufen in Zellen mit festen Limits (Zeit, Speicher, Platz). Ein fehlerhafter Build kann den Server nicht lahmlegen.
- Ein Restart nach einer Änderung der Umgebungsvariablen erzeugt keine neue Revision. Siehe [Umgebungsvariablen und Secrets](umgebungsvariablen-und-secrets.md).

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| Neustart-Schleife | Die neue Version startet ständig neu. | Rollback auf das vorherige Deployment. Logs lesen. |
| Zustandsprüfung fehlgeschlagen | Der Prüfpfad antwortet nicht. Die alte Version läuft weiter. | Prüfpfad und Anwendung korrigieren. |
| Build fehlgeschlagen | Der Build ist abgebrochen. | Build-Logs lesen. Dockerfile oder Abhängigkeiten korrigieren. |
| Build-Grenze überschritten | Zeit oder Speicher reichten nicht. | Build-Abhängigkeiten schlanker machen oder Plan prüfen. |
| Image nicht ladbar | Name oder Tag stimmt nicht. | Name und Tag prüfen. |
| `policy.violation` | Die Konfiguration verletzt eine Sicherheitsregel. | Regel-IDs lesen, Konfiguration korrigieren. |

Vollständige Liste: [Fehlerbehebung](../admin/fehlerbehebung.md).
