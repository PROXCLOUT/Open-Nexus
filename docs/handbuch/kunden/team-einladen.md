# Team einladen

So laden Sie Kollegen oder Dienstleister ein, mit einer Rolle, die genau zu ihrer Aufgabe passt.

> Stand: verfügbar (Entwicklungsstand). Einladen, Rolle ändern und Mitglieder entfernen sind umgesetzt.

## Worum geht es?

Mehrere Personen können an einem Abonnement arbeiten, ohne dass alle alles dürfen. Jede Person bekommt eine Rolle. Die Rolle entscheidet, was sie sehen und ändern darf.

## Die Rollen

Es gibt zwei Ebenen. Die Rollen auf Kundenebene gelten für alle Abonnements Ihrer Firma. Die Rollen im Abonnement gelten nur für dieses eine Abonnement.

| Ebene | Rolle | Darf im Wesentlichen |
|---|---|---|
| Kunde | **Inhaber** | Alles, inklusive Kundendaten, Team und Abrechnung. |
| Kunde | **Admin** | Die Verwaltung des Kunden. Wer genau was darf, zeigt das Panel über Ihre Rechte an. |
| Abonnement | **Entwickler** | Services, Deployments, Logs und Umgebungsvariablen. |
| Abonnement | **Redakteur** (Editor) | Inhalte bearbeiten, Services betreuen, ohne Technik-Bereiche. |
| Abonnement | **Lesezugriff** (Readonly) | Ansehen, ohne etwas zu ändern. |

Die genauen Rechte je Rolle legt die Matrix in [Vertrag und Architektur](../../../docs/architecture/control-plane.md) fest.

## Schritt für Schritt

1. Öffnen Sie **Abonnements** und wählen Sie Ihr Abonnement.
2. Öffnen Sie den Bereich für das Team.
3. Geben Sie die E-Mail-Adresse der Person und die Rolle an.
4. Senden Sie die Einladung ab. Die Person erhält eine E-Mail mit einem einmaligen Link.
5. Die Person öffnet den Link, setzt ein Passwort und ist danach Mitglied.

## Rolle ändern oder Person entfernen

1. Öffnen Sie das Team und wählen Sie die Person.
2. Ändern Sie die Rolle oder entfernen Sie die Person.
3. Bestätigen Sie. Beim Entfernen werden alle Zugänge dieser Person beendet.

Beim Entfernen beendet das System die Zugänge der Person. Hat sie geteilte Zugangsdaten gekannt, stößt das System deren Erneuerung an. Prüfen Sie danach, ob die Zugangsdaten in Ihren Diensten tatsächlich erneuert wurden.

## Gut zu wissen

- Eine Einladung gewährt nichts, bis sie angenommen ist. Bis dahin hat die Person keinen Zugang.
- Einladungen laufen nach einiger Zeit ab und sind nur einmal verwendbar.
- Der Inhaber sollte immer mindestens einmal vorhanden sein. Das System verhindert, dass der letzte Inhaber entfernt wird.
- Die Änderung von Rollen ist eine sensible Aktion. Sie müssen sich dafür erneut bestätigen. Siehe [Sicherheit](sicherheit.md).

## Wenn etwas nicht klappt

| Meldung | Ursache | Nächster Schritt |
|---|---|---|
| Die Person hat die Einladung nicht erhalten. | Die E-Mail liegt im Spam oder die Adresse ist falsch. | Prüfen Sie die Adresse und senden Sie die Einladung neu. |
| Der Link ist ungültig. | Die Einladung ist abgelaufen oder wurde schon genutzt. | Senden Sie eine neue Einladung. |
| Die Person ist bereits Mitglied. | Sie wurde schon eingeladen. | Ändern Sie stattdessen die Rolle. |
