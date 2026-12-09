# Mail-Betrieb

So richten Sie den Mailserver ein, betreiben ihn mit Warteschlange, Replikation und Quarantäne und stellen die globalen Mail-Einstellungen ein, einschließlich Webmail, Kalender und Virenprüfung.

> Stand: in Umsetzung (Entwicklungsstand, gegen ein simuliertes Backend). Die Oberflächen für Server, Domains, Postfächer und Einstellungen sind vorhanden. Die Mail-Zelle, Roundcube, Radicale und clamd laufen auf einem echten Host erst nach der Abnahme in Stufe 0 und 3.

## Worum geht es?

Der Mailserver besteht aus drei Diensten in einer eigenen Plattformzelle `p-mail`: **Postfix** nimmt Post an und versendet sie, **Dovecot** hält die Postfächer und den IMAP-Zugang bereit, **Rspamd** prüft Spam und Viren und signiert mit DKIM. Webmail (Roundcube) und Kalender und Kontakte (Radicale) laufen in derselben Zelle. Keine Kundenzelle bekommt einen Mail-Dienst.

Pro Mail-Domain gibt es genau einen **aktiven** Mailserver. Ein Standby-Server kann die Postfächer spiegeln, nimmt aber keine Post an, bis Sie ihn bewusst aktivieren.

## Mail-Server anlegen

1. Öffnen Sie **Server** und wählen Sie den Server, der die Rolle **Mail** übernimmt.
2. Setzen Sie die Rolle **Mail** und bestätigen Sie den Plan. Das System legt die Zelle `p-mail` an und startet die Dienste.
3. Prüfen Sie den Server mit **Prüfen**. Die Prüfung misst PTR (Reverse-DNS), ob Port 25 eingehend erreichbar ist, die TLS-Zertifikate und den Selbsttest der Dienste.
4. Legen Sie diesen Server als **Standard** fest, wenn er neue Domains übernehmen soll.

Der Server braucht eine **öffentliche IP-Adresse**, auf der Port 25 offen ist. Der Tunnel-Modus reicht dafür nicht, weil Mail nicht über den HTTP-Tunnel läuft (siehe [ADR-0014](../../decisions/adr-0014-hosting-stack-dev-host.md)).

### Öffentliche Adresse des Servers

Mail (Ports 25, 465, 587, 993) und DNS (Port 53) brauchen die **öffentliche Adresse** des Servers; Webseiten brauchen sie im Direktbetrieb (Standard) ebenfalls, nur im Tunnel-Modus laufen sie über Cloudflare. Tragen Sie die Adresse auf der Server-Seite ein (**System → Server → Ihr Server → Öffentliche Adresse**): IPv4, optional IPv6 und den öffentlichen Hostnamen, zum Beispiel `mail.pipercode.dev`. Private Adressen wie 192.168.x.x werden abgelehnt. Mit **Prüfen** vergleicht das System per DNS, ob der Hostname auf die Adresse zeigt und ob der Rückwärtseintrag (PTR) auf den Hostnamen zurückzeigt; es fragt dafür nur DNS, keinen anderen Dienst.

Das System nutzt die Adresse an mehreren Stellen: als Vorgabe für den Mail-Hostnamen beim Einrichten, für die A- und AAAA-Einträge des Mail-Hostnamens in Ihrer eigenen Zone, im SPF-Eintrag der Mail-Domains (`ip4:`/`ip6:`) und als Ziel eigener Domains im direkten Modus. Bei Cloudflare als DNS-Anbieter steht der Mail-Eintrag auf **Nur DNS** (ohne Proxy), weil Mail nicht durch den Cloudflare-Proxy läuft.

**Router-Portweiterleitung:** Leiten Sie TCP 25, 465, 587 und 993 an die interne Adresse des Servers weiter (bei eigenem Nameserver zusätzlich TCP und UDP 53). **PTR:** Der PTR-Eintrag der IP muss auf den Hostnamen lauten. Ihn setzt Ihr Internet- oder Hosting-Anbieter.

### PTR, Port 25 und Smarthost

- **PTR (Reverse-DNS):** Die IP-Adresse muss auf den Mail-Hostnamen zurückzeigen. Ohne PTR nehmen viele Empfänger Post nicht an. Den PTR setzt Ihr Hoster; die Prüfung zeigt, ob er stimmt.
- **Port 25:** Eingehend geht Port 25 nur zur Mail-Zelle. Ausgehend ist Port 25 für alle anderen Zellen gesperrt, auch im Standardmodus. Ein Hoster kann Port 25 zusätzlich sperren; dann hilft nur eine Anfrage beim Hoster.
- **Smarthost:** Wenn Ihr Hoster Port 25 ausgehend sperrt, versenden Sie über einen Relay-Server (Smarthost) mit Port 587 oder 465 und Zugangsdaten. Die Zugangsdaten sind Geheimnisse; sie werden nie angezeigt. Bei einem Smarthost erreicht die Mail-Zelle nur dieses Ziel.

### Zwei Wege nach draußen: Relay des Panels und Smarthost des Mail-Servers

Es gibt zwei getrennte Einstellungen, die oft beide „Relay“ heißen:

| | Smarthost des **Mail-Servers** | **SMTP-Versand des Panels** |
|---|---|---|
| Wo | Mail-Betrieb, Mail-Server, Abschnitt *Ausgehendes Relay (Smarthost)* | Einstellungen, Bereich *E-Mail*, *SMTP-Versand* |
| Was geht darüber | die E-Mail der **Kunden** (Postfix in `p-mail`) | die E-Mail des **Panels selbst**: Einladungen, Benachrichtigungen, Zusammenfassungen, Testmails |
| Ohne Einstellung | Postfix liefert direkt aus (Port 25 nötig) | es gilt `MAILER_DSN` der Installation |

Der Schalter *Gleiches Relay wie der Mail-Server verwenden* lässt das Panel denselben Smarthost benutzen wie die Kunden-Mail (Host, Port, Zugangsdaten vom Standard-Mail-Server). Ist dort kein Smarthost eingerichtet, versendet das Panel über `MAILER_DSN` weiter, und die Testmail meldet `mailserver.relay_not_set`. Der Absender kann in den Einstellungen fest vorgegeben werden (*Absenderadresse*): Anbieter wie Mailjet nehmen nur geprüfte Absender an.

### Ausgehendes Relay (Smarthost) einstellen

Beim Mail-Server (Bearbeiten, oder Details) gibt es den Abschnitt **Ausgehendes Relay (Smarthost)**: Modus *Direkt* oder *Über Smarthost*, Host, Verschlüsselung (**STARTTLS**, Port 587, oder **implizites TLS**, Port 465), Benutzername und Passwort. Das Passwort ist nur zum Setzen da und erscheint danach als „hinterlegt“. Mit **Testmail über das Relay senden** (an einen Betreiber-Benutzer) prüfen Sie Host, Port, Verschlüsselung und Zugangsdaten. Ein Relay brauchen Sie, wenn Ihr Internetanbieter ausgehenden Port 25 sperrt oder Sie keinen PTR setzen können; eingehende Mail braucht trotzdem die öffentliche Adresse mit Portweiterleitung. Unter **Einstellungen → E-Mail** können die Benachrichtigungen des Panels über dasselbe Relay laufen („Gleiches Relay wie der Mail-Server verwenden“).

## Replikation

Ein Standby-Server spiegelt die Postfächer der Domain per Dovecot-Replikation (`dsync`, TLS). WireGuard gibt es nicht mehr ([ADR-0029](../../decisions/adr-0029-multi-node-sicher.md)); Mail läuft nur auf dem Hauptserver (Worker haben allein die Rolle `web`, Entscheidung O-5), darum ist die Replikation auf einen zweiten Server derzeit nicht nutzbar. Die DKIM-Schlüssel wandern direkt zwischen den Servern, nie über die Control Plane.

1. Öffnen Sie den aktiven Mailserver und wählen Sie **Replikation**.
2. Wählen Sie den Standby-Server und die Domains. Bestätigen Sie den Plan.
3. Der Verzug steht in der Warteschlange (`lagSeconds`). Ein großer Verzug bedeutet, dass ein Umschalten Post verlieren könnte.

**Umschalten** ist kein automatischer Vorgang. Sie planen den Wechsel, bestätigen ihn und prüfen danach die MX-Einträge. Automatisches Umschalten gibt es bewusst nicht, weil zwei aktive Server doppelten Versand erzeugen würden.

## Warteschlange

Die Warteschlange zeigt Nachrichten, die noch nicht zugestellt sind: Absender, Empfänger, Größe, Alter und einen Kurzgrund. **Betreff und Inhalt zeigt sie nie.** Wählen Sie Nachrichten aus und führen Sie eine Aktion aus:

| Aktion | Wirkung | Bestätigung |
|---|---|---|
| **Erneut versuchen** (`retry`) | sofortige neue Zustellung | nein |
| **Anhalten** (`hold`) und **Freigeben** (`release`) | Nachricht bleibt liegen oder wird wieder eingereiht | nein |
| **Löschen** (`delete`) | Nachricht wird endgültig entfernt | Plan, dann Bestätigung |
| **Alle sofort versuchen** (`flush`) | alle zurückgestellten Nachrichten werden erneut versucht | Plan, dann Bestätigung |

Höchstens 100 Nachrichten je Aktion. Jede ausgeführte Aktion erscheint im Protokoll als `mail.queue.action` ohne Adressen und Inhalte.

Häufige Gründe für Verzögerung (`reason`): der Empfänger antwortet nicht, der Empfänger lehnt aus Sicherheitsgründen ab (Reputation, Sperrliste), oder die DNS-Auflösung schlägt fehl. Bei Ablehnungen durch große Anbieter prüfen Sie zuerst PTR, SPF, DKIM und DMARC in der Zustellbarkeits-Ampel.

## Globale Einstellungen

Die globalen Mail-Einstellungen finden Sie unter **Einstellungen**, Bereich **E-Mail**. Sie gelten für alle Mail-Domains des Servers, soweit eine Domain nichts anderes setzt.

### Versandgrenzen

| Einstellung | Standard | Bedeutung |
|---|---|---|
| Standardgröße Postfach | 1024 MB | Größe neuer Postfächer (mindestens 50 MB). |
| Versandlimit je Stunde | 200 | Höchstzahl ausgehender Nachrichten je Postfach und Stunde. Schutz vor Missbrauch. |
| Größte Nachricht | 25 MB | Obergrenze 100 MB (Postfix). |

Missbrauch, etwa ein plötzlicher Versandschub aus einem Postfach, führt zur automatischen Sperre des Postfachs. Die Sperre heben Sie im Postfach selbst auf, sobald der Fall geklärt ist.

### Greylisting

**Greylisting** weist unbekannte Absender zunächst kurz zurück. Das hält einen Großteil des Spams ab, verzögert aber die erste Nachricht eines neuen Absenders um einige Minuten. Die Einstellung ist standardmäßig aus.

### DMARC-Standard

Die Standardrichtlinie für neue Domains: `none` (nur beobachten), `quarantine` oder `reject`. Starten Sie mit `none`, bis die Berichte zeigen, dass Ihre Post sauber authentifiziert wird.

### Spam-Standard und Quarantäne

- **Stufe für neue Domains:** gelockert, ausgewogen (Standard) oder streng.
- **Aktion:** markieren, in den Spam-Ordner verschieben (Standard) oder abweisen.
- **Aufbewahrung der Quarantäne:** 14 Tage Standard, 1 bis 90 Tage einstellbar. Danach löscht die Mail-Zelle die Nachrichten.

### Virenprüfung

Die Virenprüfung läuft in Rspamd mit dem Antivirus-Modul gegen **clamd** (ClamAV) in `p-mail`. ClamAV braucht rund 1 GB Arbeitsspeicher; Sie sehen den Verbrauch in der Kapazitätsrechnung der Mail-Rolle.

- **Virenprüfung ist standardmäßig an.** Verdächtige Nachrichten landen in der Quarantäne (Aktion `quarantine`); Alternativen sind `reject` (abweisen) und `tag` (nur markieren). Wir empfehlen `quarantine`.
- **Für Kunden sperren:** Mit **Kunden dürfen die Virenprüfung nicht abschalten** (`lockedForCustomers`, Standard an) verhindern Sie, dass Kunden die Prüfung ihrer Domain ausschalten. Das schützt Ihre übrigen Kunden.
- Nur Betreiber geben Viren aus der Quarantäne frei. Kunden sehen Viren in der Liste, können sie aber nicht zustellen.

**Status:** Die Einstellungen zeigen den Stand der Virensignaturen (`signaturesAt`). Ist er veraltet, meldet die Oberfläche `signatures_old`.

### Webmail und Kalender aktivieren

1. Öffnen Sie **Einstellungen**, Bereich **E-Mail**, Abschnitt **Webmail**.
2. Schalten Sie **Webmail** ein.
3. Tragen Sie die **Adresse** ein: entweder einen festen Hostnamen (`webmail.example.com`) oder ein **Muster mit dem Platzhalter `<DOMAIN>`**, zum Beispiel `webmail.<DOMAIN>`. Beim Muster setzt das Panel je Mail-Domain deren Namen ein: für `pipercode.dev` wird daraus `webmail.pipercode.dev`. Erlaubt ist nur `<DOMAIN>` (Groß- oder Kleinschreibung egal), und zwar als letzter Teil hinter mindestens einem Namensteil; andere Platzhalter und `<DOMAIN>` allein werden abgelehnt. Unter dem Feld zeigt das Panel die aufgelösten Adressen. Jede muss im DNS auf den Server zeigen (ein Platzhalter-Eintrag `*.domain` genügt) und unter einer Server-Domain liegen (siehe [Domain mit dem Server verbinden](server-domains.md)), damit das Platzhalter-Zertifikat greift. Neue oder gelöschte Mail-Domains ergänzen oder entfernen die Adresse automatisch. Ohne Adresse gilt der Rückfall `/webmail/<token>/` über die Edge.
4. Wählen Sie **Kalender** und **Kontakte** einzeln an oder ab.
5. Setzen Sie **Produktname** (bis 40 Zeichen) und optional ein **Logo** (nur `https`). Der Name erscheint auf der Anmeldeseite und im Browser-Tab.
6. Bestätigen Sie mit Ihrer erneuten Anmeldung. Das System schreibt die Einstellungen in die Mail-Zelle.

Die Version von Roundcube (1.6.9) ist festgeschrieben und ändert sich nur mit einem bewussten Update der Mail-Zelle. Der Status zeigt `off`, `provisioning`, `online` oder `error`.

### Support-Zugriff für Webmail-Anmeldung

Betreiber können sich in ein Kundenpostfach nur einloggen, wenn der Kunde den Zugriff freigegeben hat. Der Zugriff gilt dem Inhaltstyp **Mail** und ist zeitlich begrenzt und begründet (höchstens 24 Stunden, siehe [Sicherheit](../kunden/sicherheit.md)).

1. Öffnen Sie das Postfach und wählen Sie **Webmail öffnen**.
2. Ohne aktive Support-Freigabe antwortet das System mit `403`. Fordern Sie die Freigabe an oder bitten Sie den Kunden darum.
3. Mit Freigabe erzeugt das System eine Einmal-Anmeldung von 120 Sekunden. Ihr Passwort wird nicht benötigt und nicht übertragen.

Jede Sitzung erscheint im Protokoll als `mail.webmail.session.created` (ohne Token und ohne Hash), zusammen mit dem Grund der Freigabe.

## Statistik

Die Statistik zeigt je Tag die Zahl der Nachrichten als **Ham** (sauber), **Spam** und **Viren**, für den ganzen Server oder je Domain. Der Zeitraum ist 1 bis 90 Tage, Standard 14. Die Zahlen stammen aus der Rspamd-Statistik; Adressen und Inhalte erscheinen nicht.

Die Statistik hilft beim Einstellen des Spam-Filters: Steigt der Spam-Anteil deutlich, prüfen Sie die Stufe.

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| Zustellung zu Großanbietern abgelehnt | PTR fehlt, SPF oder DKIM falsch, IP auf einer Sperrliste. | Prüfung ausführen, Befunde beheben, bei Sperrliste den Anbieter kontaktieren. |
| Port 25 ausgehend antwortet nicht | Der Hoster sperrt Port 25. | Smarthost einrichten. |
| Warteschlange wächst | Empfänger nicht erreichbar oder Ablehnung. | Gründe in der Warteschlange lesen, Aktion `retry` oder `hold` wählen. |
| Replikation mit großem Verzug | Netzwerk zum Standby gestört oder überlastet. | Verbindung prüfen, Replikation neu setzen. |
| Webmail-Status `error` | Roundcube oder Radicale antwortet nicht. | Mail-Zelle prüfen, Dienst neu starten, Protokoll lesen. |
| Signaturen veraltet (`signatures_old`) | Der Signatur-Spiegel ist nicht erreichbar. | Spiegel und Netzverbindung der Mail-Zelle prüfen. |
| `403` bei Webmail-Anmeldung | Keine aktive Support-Freigabe. | Freigabe anfordern. |

## Siehe auch

- [Globale Einstellungen](globale-einstellungen.md)
- [Domain mit dem Server verbinden](server-domains.md)
- [Server verbinden](server-verbinden.md)
- [Protokoll und Audit](protokoll-und-audit.md)
- [E-Mail (für Kunden)](../kunden/e-mail.md)
- [ADR-0014](../../decisions/adr-0014-hosting-stack-dev-host.md), [ADR-0020](../../decisions/adr-0020-webmail-calendar.md)
