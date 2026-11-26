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

## Nachlauf (12:19, nexusd mit initdb-Fix installiert)

| Nr. | Szenario | Ergebnis |
|---|---|---|
| 6 | Webmail aus/an, Adresse `webmail.<DOMAIN>` (`PATCH /mail/settings`, Reauth) | **grün**: `mail.webmail.set` 200 (Journal), `resolvedHostnames: ["webmail.pipercode.dev"]`, `https://webmail.pipercode.dev/` antwortet 200 über den Tunnel |
| 7 | Sitzung für e2e-a öffnen, Einmal-Link aufrufen | **Teilweise**: `mail.webmail.login.set` 200, Roundcube zeigt aber die Anmeldeseite statt des Postfachs (SSO-Einlösung oder Dovecot-Master-Anmeldung scheitert); Ursache braucht Zellen-Logs (Diagnosebefehl unten). Roundcube-Versand und Radicale deshalb noch nicht geprüft |
| 8 | Ausgang e2e-a → `ciwej26942@bcough.com` (vom Betreiber freigegeben), Submission 587 | Postfix nahm an, die Nachricht blieb aber `deferred: timeout` in der Queue |

Fehler und Ursachen:

4. **Smarthost wirkte nicht auf Postfix.** Der Smarthost steht im Mail-Server, `PATCH /mail/servers/{id}` schrieb ihn aber nur in die Datenbank; die Mail-Zelle bekommt ihn nur mit `mail.domain.set`. Postfix lieferte daher direkt (Port 25, Timeout). Fix: Änderung des Relays pusht jetzt alle aktiven Domains des Servers. Test `testChangingTheRelayIsPushedToTheDomainsOfTheServer`. Auf dem Host danach `mail.domain.set` 200, die Nachricht blieb nach „Queue leeren“ trotzdem `deferred: timeout`: Verbindung von `p-mail` zum Smarthost (`in-v3.mailjet.com:587`) kommt nicht zustande (Verdacht: Ausgangsregel der Zelle für den Smarthost); Diagnose nötig.
5. **Status „online“ trotz Fehler.** Der Status zeigt jetzt das echte Ergebnis des letzten `mail.webmail.set` (`error`, solange es fehlschlug). Test `testWebmailStatusShowsTheRealApplyResult`.

Diagnose (ein Befehl, Ausgabe nach `~/opennexus-diag.txt`):
`sudo incus exec p-mail -- sh -c 'postconf relayhost smtp_sasl_auth_enable smtp_tls_security_level; postqueue -p | head -20; grep -E "postfix/(smtp|qmgr)" /var/log/mail.log | tail -15; getent hosts in-v3.mailjet.com; timeout 6 nc -vz in-v3.mailjet.com 587; echo ---; tail -n 30 /var/log/nginx/error.log /var/log/roundcube/errors.log; ls -la /var/lib/nexus-sso/tokens; grep -iE "master|nexus" /var/log/mail.log | tail -10; doveconf -n | grep -iE "master|auth_" | head' > ~/opennexus-diag.txt 2>&1; chmod 644 ~/opennexus-diag.txt; sudo nft list ruleset 2>/dev/null | grep -iE "587|10.77.0.4|mailjet" | head >> ~/opennexus-diag.txt`

## Dritter Nachlauf (12:30–12:35, nexusd mit Smarthost-Ports und Plugin-Pfad)

- **Smarthost:** Diagnose aus `p-mail`: `relayhost = [in-v3.mailjet.com]:587`, Testmail an die vom Betreiber freigegebene Adresse hing mit `connect to in-v3.mailjet.com[34.22.188.249]:587: Connection timed out`. Ursache: Ausgangsregel der Mail-Zelle erlaubte nur Port 25. Fix `1e810d8` (465/587/2525 zu öffentlichen Adressen). Nach Installation ist die Warteschlange leer (`active 0, deferred 0`) – die Mail hat die Zelle verlassen; Zustellung im Empfängerpostfach bestätigt der Betreiber.
- **Roundcube-SSO:** `errors.log`: `Failed to load plugin file /var/lib/roundcube/plugins/nexus_sso/nexus_sso.php` – Debian lädt Plugins aus `/var/lib/roundcube/plugins`. Fix `1e810d8`. Danach: Einlösen klappt (Weiterleitung auf `?_task=mail`), aber nur das Cookie `roundcube_sessid`, kein `roundcube_sessauth` → nächste Anfrage wieder Anmeldeseite. Ursache: das Plugin beendet vor `set_auth_cookie()`, das `index.php` nach einer Formular-Anmeldung aufruft. Fix im Plugin + Test; braucht erneute nexusd-Installation und Webmail aus/an.

## Vierter Nachlauf (12:45, alle Webmail-Fixes installiert) – grün

| Prüfung | Ergebnis |
|---|---|
| Smarthost Mailjet: Kunden-Mail an freigegebene externe Adresse | ✅ beim Empfänger angekommen (Betreiber bestätigt) |
| Roundcube-SSO über `https://webmail.pipercode.dev/?_nxsso=…` | ✅ Posteingang direkt, Cookies `roundcube_sessid` + `roundcube_sessauth` |
| CalDAV: PROPFIND 207, Kalender anlegen 201, Termin speichern 201 und wieder lesen | ✅ |
| CardDAV: Adressbuch anlegen 201, Kontakt speichern 201 | ✅ |
| Falsches Passwort | ✅ 401 |
| Postfach b liest Kalender von a | ✅ 403 (owner_only) |

Ursache Radicale: Debian-Paket lässt `/var/lib/radicale/collections` root gehören, der Dienst läuft als `radicale` → Absturz, Start-Limit. Fix `d1c38ff`. Offen: Versand aus der Roundcube-Oberfläche selbst (SMTP `127.0.0.1:10587`) nicht per Formular geprüft; Zustellung lokal und über Mailjet ist belegt.
