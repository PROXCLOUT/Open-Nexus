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
4. Wählen Sie, wie lange der Link gelten soll (Standard 3 Tage, von 1 Stunde bis 14 Tage).
5. Klicken Sie **Einladung per E-Mail senden**. Die Person erhält eine E-Mail mit einem einmaligen Link. Ist noch kein Mail-Versand eingerichtet, klicken Sie stattdessen **Link kopieren**: Das Panel zeigt den Link einmal an, und Sie geben ihn selbst weiter (Chat, Telefon).
6. Die Person öffnet den Link (`https://<Ihr-Panel>/set-password#token=…`), legt ein Passwort fest (mindestens 12 Zeichen), kann optional gleich einen Passkey einrichten und ist danach angemeldet. Ein Passkey ist nicht nötig.

Schlägt der E-Mail-Versand fehl, zeigt das Panel den Link sofort zum Kopieren.

## Passwort-Link später senden oder kopieren

Vergessenes Passwort, neues Gerät, Einladung verloren: Öffnen Sie die **Personen**-Liste und dort **Passwort-Link** bei der Person (oder klicken Sie die Zeile an und dann **Passwort-Link**). Auch hier gibt es beide Wege: per E-Mail senden oder Link kopieren.

- Ein neuer Link macht alle älteren Links der Person ungültig. Setzt die Person damit ein Passwort, enden alle bisherigen Anmeldungen. Hat sie einen zweiten Faktor, wird er bei der Anmeldung weiterhin verlangt.
- Der Link gilt genau einmal und läuft ab. Das Panel speichert nur eine Prüfsumme davon.
- Nicht erlaubt: Der Link für eine Person, die auch anderen Kunden angehört, kann nur per E-Mail gesendet, nicht angezeigt werden; für einen Inhaber kann ihn nur ein Inhaber erzeugen.
- Jeder dieser Schritte steht im Protokoll (`invite.link.*`, `password.reset.*`). Hat ein Betreiber den Link für Ihre Personen erzeugt, sehen Sie das im Protokoll Ihres Abonnements.

## Die Personenliste

Klicken Sie eine Zeile an, sehen Sie die Person im Seitenfenster: Rolle, Status, zweiter Faktor (Authenticator-App, Passkeys), letzte Anmeldung. Dort ändern Sie Namen und Rolle, **deaktivieren** und reaktivieren die Person (sie verliert den Zugang sofort, nichts wird gelöscht), senden einen Passwort-Link oder entfernen sie. Mit den Häkchen wählen Sie mehrere Personen und deaktivieren, aktivieren oder entfernen sie gemeinsam. Der letzte **aktive** Inhaber kann weder deaktiviert noch herabgestuft noch entfernt werden; ein deaktivierter Inhaber zählt nicht als der, der bleibt.

Das Team eines Abonnements (Entwickler, Redakteur, Nur lesen) funktioniert genauso: Die Zeile öffnet die Person mit Rolle, Status, zweitem Faktor und letzter Anmeldung; **Deaktivieren** sperrt den Zugang zu diesem Abonnement sofort, **Wieder aktivieren** stellt ihn zurück (Rolle und Konto bleiben). Die Änderung steht im Protokoll des Abonnements (`member.updated`).

## Passwort vergessen

Auf der Anmeldeseite genügt **Passwort vergessen?**. Das Panel antwortet immer gleich, ob die Adresse bekannt ist oder nicht, und sendet bei einem Konto einen Link, der 1 Stunde gilt.

## Rolle ändern oder Person entfernen

1. Öffnen Sie das Team und wählen Sie die Person.
2. Ändern Sie die Rolle oder entfernen Sie die Person.
3. Bestätigen Sie. Beim Entfernen werden alle Zugänge dieser Person beendet.

Beim Entfernen beendet das System die Zugänge der Person. Hat sie geteilte Zugangsdaten gekannt, stößt das System deren Erneuerung an. Prüfen Sie danach, ob die Zugangsdaten in Ihren Diensten tatsächlich erneuert wurden.

## Gut zu wissen

- Eine Einladung gewährt nichts, bis sie angenommen ist. Bis dahin hat die Person keinen Zugang.
- Einladungs- und Passwort-Links laufen ab (Standard 72 Stunden) und sind nur einmal verwendbar.
- Der Inhaber sollte immer mindestens einmal vorhanden sein. Das System verhindert, dass der letzte Inhaber entfernt wird.
- Die Änderung von Rollen ist eine sensible Aktion. Sie müssen sich dafür erneut bestätigen. Siehe [Sicherheit](sicherheit.md).

## Wenn etwas nicht klappt

| Meldung | Ursache | Nächster Schritt |
|---|---|---|
| Die Person hat die Einladung nicht erhalten. | Die E-Mail liegt im Spam oder die Adresse ist falsch. | Prüfen Sie die Adresse und senden Sie die Einladung neu. |
| Der Link ist ungültig. | Die Einladung ist abgelaufen oder wurde schon genutzt. | Senden Sie eine neue Einladung. |
| Die Person ist bereits Mitglied. | Sie wurde schon eingeladen. | Ändern Sie stattdessen die Rolle. |
