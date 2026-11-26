# Echter Host: Mail, Webmail und Ausgangswege (2026-11-26)

Gleiche Form wie [host-e2e-2026-11-25.md](host-e2e-2026-11-25.md). Aufbau: Panel-API als Betreiber, Mail-Zelle `p-mail` (10.77.0.4), Domain `pipercode.dev`, Mail-Server mit Mailjet-Smarthost (`in-v3.mailjet.com:587`, Zugangsdaten write-only im Panel). Testpostfächer `e2e-a@` und `e2e-b@pipercode.dev` (Passwörter nur in einer Notizdatei im Scratchpad). Kein Versand an fremde Adressen, kein Port 25 vom Host.

## Ergebnis

| Nr. | Szenario | Ergebnis |
|---|---|---|
| 1 | Postfächer anlegen (Jobs `mail.mailbox_create`) | grün |
| 2 | Lokale Zustellung e2e-a → e2e-b: Einlieferung über Submission `10.77.0.4:587` (STARTTLS, Anmeldung als e2e-a), Abruf per IMAPS 993 als e2e-b | **grün**, Mail nach 2 s im Posteingang |
| 3 | Smarthost, Panel-Weg: `POST /mail/servers/{id}/relay/test` an den Betreiber-Benutzer | **grün** (`sent: true`, Mailjet nahm die Nachricht an) |
| 4 | Webmail einschalten und Sitzung öffnen (`POST …/webmail-session`) | **rot** (Fehler 1), Fix liegt vor |
| 5 | Roundcube-Anmeldung, Kalender/Kontakte (Radicale), Postfix-Übergabe `250 queued` an den Smarthost aus dem Postfix-Log | **ausstehend**: braucht das neue nexusd; Ausgangsnachweis braucht einen **Empfänger vom Betreiber** („needs operator recipient“) |

## Fehler und Ursachen

1. **Webmail lässt sich nicht öffnen (`nexusd.error / backend.error`).** Journal von nexusd: `mail.webmail.set` scheiterte beim Einrichten mit `/usr/sbin/runuser in p-mail exited with 1: Could not open input file: /usr/share/roundcube/bin/initdb.sh`. Debian 13 liefert in `roundcube-core` kein `bin/initdb.sh` (nur `updatedb.sh`; geprüft am Paket `1.6.22+dfsg-0+deb13u1`). Das Panel zeigte trotzdem „online“, weil der Status nur den Sollzustand spiegelt; `mail.webmail.login.set` antwortete danach mit `webmail is not enabled` (Folgefehler, ebenfalls `backend.error`). Fix: nexusd legt die SQLite-Datenbank jetzt mit `sqlite3 /var/lib/roundcube/db/roundcube.db ".read /usr/share/roundcube/SQL/sqlite.initial.sql"` als `www-data` an (einmalig, Marker-Datei). Regressionstest `TestMailWebmailSetCreatesTheRoundcubeDatabaseWithoutInitdb` (der Incus-Mock lässt `initdb.sh` wie auf dem echten Host fehlschlagen).
2. **Feld „Webmail-Adresse“ nahm `webmail.<DOMAIN>` nicht an**, obwohl der Hinweis es nannte. Der Server erlaubte nur feste Hostnamen. Neu: Muster mit dem einzigen Platzhalter `<DOMAIN>` (am Ende, mit mindestens einem Namensteil davor), das Panel löst je aktiver Mail-Domain auf, zeigt die aufgelösten Adressen an, sendet sie additiv als `hostnames` an `mail.webmail.set` (Edge-Hostroute je Name) und passt die Kundenlinks (`webmailUrl`, Sitzungs-URL) je Domain an. Vorher hätte ein Muster in `webmailUrl` roh bei Kunden erscheinen können. Tests: PHPUnit `testWebmailAddressPatternResolvesPerMailDomain`, Go `TestMailWebmailSetRoutesEveryResolvedHostname`, Vitest (Hinweis und Beispiel nennen `<DOMAIN>` in de/en/fr/es).
3. **SMTP-Einstellungen des Panels hatten keine Wirkung auf echte Mails.** `settings.mail.smtp` wurde nur von der Testmail gelesen; Einladungen, Benachrichtigungen und Zusammenfassungen gingen immer über `MAILER_DSN`. Neu: `SystemMailer` (Dekorator des Mailers) folgt bei jeder Nachricht den Einstellungen (Smarthost des Mail-Servers, eigener SMTP-Server, sonst `MAILER_DSN`) und setzt auf Wunsch Absenderadresse und -namen. Test `testThePanelMailerFollowsTheSettingsAndTheMailServerSmarthost`.

## Die zwei Ausgangswege

Siehe Handbuch `docs/handbuch/admin/mail-betrieb.md`, Abschnitt „Zwei Wege nach draußen“: **Smarthost des Mail-Servers** (Kunden-Mail über Postfix in `p-mail`) und **SMTP-Versand des Panels** (Mails des Panels selbst; mit Schalter „Gleiches Relay wie der Mail-Server“ derselbe Smarthost).

## Vom Menschen nötig

1. nexusd installieren: `sudo install -m 0755 components/nexusd/bin/nexusd /usr/local/libexec/opennexus/nexusd && sudo systemctl restart nexusd`
2. Danach in den Mail-Einstellungen Webmail einmal aus- und einschalten (löst `mail.webmail.set` aus), dann die Sitzung für `e2e-a@pipercode.dev` öffnen. Zeigt Roundcube Fehler, Diagnose (Ausgabe in eine Datei, nur lesbar machen):
   `sudo incus exec p-mail -- sh -c 'systemctl --no-pager status nginx php8.4-fpm radicale dovecot postfix; tail -n 40 /var/log/nginx/error.log /var/log/roundcube/errors.log; ls -la /var/lib/roundcube/db; nginx -t' > ~/opennexus-diag.txt 2>&1; chmod 644 ~/opennexus-diag.txt`
3. Für den Nachweis „Postfix übergibt an den Smarthost“ einen **Empfänger nennen**, an den eine Testmail von e2e-a gehen darf; Beleg dann: `sudo incus exec p-mail -- grep -E "relay=in-v3.mailjet.com.*status=sent" /var/log/mail.log | tail -3` (erwartet `250` mit Queue-ID von Mailjet).
