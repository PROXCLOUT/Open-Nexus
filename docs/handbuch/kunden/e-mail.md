# E-Mail

So aktivieren Sie E-Mail für Ihre Domain, richten Postfächer ein und lesen Ihre Post im Mailprogramm, im Browser oder auf dem Handy.

> Stand: in Umsetzung (Entwicklungsstand, gegen ein simuliertes Backend). Postfächer, Aliase und App-Passwörter sind im Panel angelegt. Webmail, Kalender, Kontakte und Quarantäne sind festgelegt, aber noch nicht abgenommen. Was hier als Schritt steht und im Panel anders heißt, gilt nach der Abnahme.

## Worum geht es?

Mit E-Mail hosten Sie die Post Ihrer Domain auf dem Server. Ihre Adresse lautet dann zum Beispiel `anna@ihre-firma.de`. Der Betreiber stellt den Mailserver; Sie verwalten Ihre Domain und Ihre Postfächer im Panel.

Für Ihre Post heißt das:

- Ihre Nachrichten kommen im Postfach an, unabhängig davon, welches Programm Sie nutzen.
- Viren werden geprüft, Spam wird sortiert oder zurückgehalten.
- Mit Webmail lesen Sie Ihre Post im Browser, Kalender und Adressbuch synchronisieren Sie mit Handy oder Thunderbird.

## Mail aktivieren

1. Öffnen Sie **E-Mail** im Panel und wählen Sie die Domain.
2. Wählen Sie **Mail aktivieren**. Das System zeigt Ihnen zuerst, was sich ändert.
3. Bestätigen Sie. Danach zeigt die Domain die DNS-Einträge, die Ihre Post zustellbar machen (MX, SPF, DKIM, DMARC). Setzen Sie sie beim DNS-Anbieter, oder lassen Sie sie automatisch setzen, wenn die Domain bei einem angebundenen Anbieter liegt.

Solange die Einträge fehlen, kommen Nachrichten nicht zuverlässig an. Die Ampel zeigt das (siehe unten).

## Postfächer

1. Öffnen Sie die Domain und wählen Sie **Postfächer**.
2. Wählen Sie **Postfach anlegen** und geben Sie den Teil vor dem @ ein, zum Beispiel `anna`.
3. Vergeben Sie ein Passwort oder erzeugen Sie einen **Einmalpasswort-Link**, mit dem die Person ihr eigenes Passwort setzt.
4. Legen Sie die Größe fest. Die Voreinstellung und das Versandlimit je Stunde setzt der Betreiber.

Ein Postfach können Sie **ändern** (Größe, Anzeigename, Versandlimit) oder **sperren**. Löschen verlangt einen Plan und eine Bestätigung; die Post wird dabei zunächst in den Papierkorb verschoben.

## App-Passwörter

Für Handy, Tablet und Mailprogramme empfehlen wir ein **App-Passwort**. Das Postfach-Passwort bleibt damit geheim, und Sie können einzelne Geräte abmelden, ohne alles zu ändern.

1. Öffnen Sie das Postfach und wählen Sie **App-Passwörter**.
2. Wählen Sie **App-Passwort erzeugen** und benennen Sie das Gerät, zum Beispiel „iPhone Anna“.
3. Das App-Passwort wird **einmalig** angezeigt. Tragen Sie es sofort im Gerät ein.
4. Mit **Widerrufen** verliert das Gerät den Zugang sofort.

## Aliase, Weiterleitung und Abwesenheitsnotiz

- **Alias:** eine zusätzliche Adresse, deren Post in ein bestehendes Postfach geht, zum Beispiel `info@ihre-firma.de` an `anna@ihre-firma.de`.
- **Weiterleitung:** eingehende Post eines Postfachs geht an bis zu fünf andere Adressen, optional mit Kopie im eigenen Postfach. Ziele außerhalb Ihrer Domain sind nur erlaubt, wenn der Betreiber das freigibt.
- **Abwesenheitsnotiz:** Text, Betreff und Zeitraum. Die Notiz wird nur während des eingestellten Zeitraums versendet.

Alle drei finden Sie im Postfach; das Panel führt Sie dorthin.

## Mail-Programm einrichten

Die Einrichtungsdaten zeigt das Panel zu jeder Domain und jedem Postfach. Sie gelten für Thunderbird, Outlook, Apple Mail und die meisten Handy-Programme:

| Angabe | Wert |
|---|---|
| Benutzername | Ihre volle Adresse, z. B. `anna@ihre-firma.de` |
| Passwort | Ihr App-Passwort (empfohlen) oder das Postfach-Passwort |
| Posteingang (IMAP) | Host laut Panel, Port **993**, Verschlüsselung TLS |
| Postausgang (SMTP) | Host laut Panel, Port **587** mit STARTTLS; alternativ Port **465** mit TLS |

Unverschlüsselte Verbindungen (Ports 143 und 110) gibt es nicht.

**Schneller geht es mit der Autokonfiguration:** Thunderbird und Outlook erkennen die Einstellungen automatisch, wenn Sie nur Adresse und Passwort eingeben. Auf dem Handy scannen Sie den **QR-Code** im Panel; das Gerät installiert dann ein Profil, in dem das Passwort nicht enthalten ist. Sie tragen dort also weiterhin Ihr App-Passwort ein.

## Spam-Filter und Quarantäne

Der Spam-Filter arbeitet je Domain mit drei Stufen:

| Stufe | Wirkung |
|---|---|
| **Gelockert** | Nur sehr sicherer Spam wird behandelt. |
| **Ausgewogen** | Standard. Verdächtige Post wird behandelt. |
| **Streng** | Mehr Spam wird erkannt, dafür steigt die Gefahr, dass echte Post betroffen ist. |

Was mit erkanntem Spam geschieht, legen Sie ebenfalls fest: **markieren** (Betreff mit Kennzeichen), in den **Spam-Ordner** verschieben oder **abweisen** (der Absender bekommt eine Meldung).

**Quarantäne:** Nachrichten, die als Virus oder als sehr wahrscheinlich Spam gelten, werden zurückgehalten, nicht gelöscht. Im Panel unter **Quarantäne** sehen Sie Absender, Empfänger, gekürzten Betreff und den Grund. Den Inhalt sehen Sie dort nie.

- **Spam** können Sie mit **Freigeben** dem Empfänger zustellen.
- **Viren** gibt nur der Betreiber frei. Sie sehen sie in der Liste, können sie aber nicht zustellen.
- Nach 14 Tagen (Voreinstellung) löscht das System die Nachrichten in der Quarantäne automatisch.

Die **Virenprüfung** ist standardmäßig eingeschaltet. Hat der Betreiber sie für Kunden gesperrt, können Sie sie nicht abschalten.

## Webmail öffnen

1. Öffnen Sie das Postfach und wählen Sie **Webmail öffnen**.
2. Das System öffnet die Webmail-Seite **angemeldet** in Ihrem Postfach. Sie geben dort kein Passwort ein.

Der Zugang gilt nur für einen Versuch und 120 Sekunden. Ein Link aus der Adresszeile funktioniert danach nicht mehr; öffnen Sie Webmail wieder über das Panel.

Webmail steht nur zur Verfügung, wenn der Betreiber es eingeschaltet hat. Sonst zeigt das Panel keine Schaltfläche.

## Kalender und Kontakte auf dem Handy und in Thunderbird

Kalender und Adressbuch liegen auf dem Server und synchronisieren sich mit Ihren Geräten. Die Adressen dafür zeigt das Panel im Postfach unter **Kalender und Kontakte**:

- **Kalender:** CalDAV-Adresse, Benutzername ist Ihre volle Adresse.
- **Adressbuch:** CardDAV-Adresse, derselbe Benutzername.
- **Passwort:** immer ein **App-Passwort**, nicht das Postfach-Passwort.

Auf dem Handy richten Sie Kalender und Kontakte mit einer CalDAV- und CardDAV-Unterstützung Ihres Geräts ein (zum Beispiel über eine App, die CalDAV unterstützt). Manche Geräte erkennen die Adressen selbst, wenn Sie nur Adresse und App-Passwort eingeben.

In Thunderbird nutzen Sie die Erweiterungen für Kalender und Adressbuch mit denselben Adressen.

Einladungen zu Terminen kommen als E-Mail; Ihre Antwort geht ebenfalls per E-Mail zurück.

Der Betreiber kann Kalender oder Kontakte für alle Postfächer ausschalten. Dann fehlen die Adressen im Panel.

## Ihre E-Mails kommen an

Die **Ampel** zeigt für jede Domain, ob Ihre Post zuverlässig zugestellt wird:

| Farbe | Bedeutung |
|---|---|
| **Grün** | Alles ist eingerichtet, die Einträge stimmen. |
| **Gelb** | Etwas fehlt oder ist unvollständig, zum Beispiel ein Eintrag, der noch nicht gesetzt ist, oder ein Hinweis auf eine Sperrliste. Die Post kommt meist noch an. |
| **Rot** | Post wird abgewiesen oder kommt nicht an. Handeln Sie sofort. |

Die Prüfung läuft regelmäßig. Sie können sie nach einer Änderung auch selbst anstoßen; das ist höchstens alle fünf Minuten möglich.

Dahinter stehen drei Verfahren, die Empfänger prüfen:

- **SPF** legt fest, welche Server in Ihrem Namen Post senden dürfen.
- **DKIM** signiert Ihre Nachrichten mit einem Schlüssel; der Empfänger prüft die Signatur.
- **DMARC** sagt dem Empfänger, was bei einer fehlgeschlagenen SPF- oder DKIM-Prüfung zu tun ist, und schickt Ihnen Berichte, wenn Sie das möchten.

Alle drei setzt das Panel für Sie, sobald Sie die Einträge übernehmen. Ändern Sie die Einträge beim DNS-Anbieter nicht von Hand, ohne das Panel zu informieren; sonst meldet die Ampel Rot.

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| Ampel gelb oder rot, MX oder DKIM fehlt | Ein DNS-Eintrag wurde nicht gesetzt oder geändert. | Setzen Sie den angezeigten Eintrag und prüfen Sie erneut. |
| Mailprogramm fragt ständig nach dem Passwort | Das Postfach-Passwort wurde geändert oder das App-Passwort widerrufen. | Erzeugen Sie ein neues App-Passwort und tragen Sie es ein. |
| Nachricht fehlt im Postfach | Sie liegt in der Quarantäne oder im Spam-Ordner. | Suchen Sie zuerst dort. Spam können Sie freigeben. |
| Versand bleibt stehen | Das Versandlimit je Stunde ist erreicht. | Warten Sie oder bitten Sie den Betreiber um eine Anpassung. |
| Webmail-Link funktioniert nicht | Der Link ist abgelaufen (120 Sekunden) oder schon benutzt. | Öffnen Sie Webmail erneut über das Panel. |
| Kalender synchronisiert nicht | Es wurde das Postfach-Passwort statt eines App-Passworts eingetragen. | Erzeugen Sie ein App-Passwort und tragen Sie es im Gerät ein. |

## Siehe auch

- [Domain verbinden](domain-verbinden.md)
- [Benachrichtigungen](benachrichtigungen.md)
- [Sicherheit](sicherheit.md)
- [Mail-Betrieb](../admin/mail-betrieb.md) (für Betreiber)
- [ADR-0020](../../decisions/adr-0020-webmail-calendar.md)
