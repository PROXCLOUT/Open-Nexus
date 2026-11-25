# ADR-0020: Webmail, Kalender und Kontakte, Spam- und Virenprüfung in der Mail-Zelle

| | |
|---|---|
| Status | angenommen; Webmail, SSO und Radicale auf Incus umgesetzt (Q10 Teil 2, nur Mock-getestet), Roundcube-Kalender-Plugin und Replikation offen |
| Datum | 2026-11-24 |
| Konfidenz | `[Wahrscheinlich]` (Entscheidung und Architektur stehen; der Anmeldeweg von Radicale gegen Dovecot und die Reife des CalDAV-Treibers im Roundcube-Kalender sind im Spike zu belegen, siehe 6) |
| Ergänzt | [ADR-0014](adr-0014-hosting-stack-dev-host.md) (Mail = Postfix, Dovecot, Rspamd in `p-mail`; Webmail war dort `[Geraten]`), [ADR-0016](adr-0016-security-ops-stack.md) (ClamAV nur auf Mail- und Scanner-Nodes), [ADR-0019](adr-0019-server-domains-temporary-addresses.md) (einstufige Adressen `<name>.<Server-Domain>`) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml) (`/mail/settings`, `/mail/servers/{id}/queue/*`, `/mail/servers/{id}/spam/stats`, `/mail/domains/{id}/quarantine*`, `/mail/domains/{id}/mailboxes/{id}/webmail-session`, `/mail/domains/{id}/mailboxes/{id}/groupware`), [nexusd-ops.md](../../contracts/nexusd-ops.md) (Abschnitt Mail: `mail.queue.*`, `mail.quarantine.*`, `mail.spam.stats`, `mail.webmail.set`, `mail.webmail.login.set`), [audit-events.md](../../contracts/audit-events.md) |

## Kontext

Kunden erwarten, ihre Post im Browser zu lesen, und zugleich Kalender und Adressbuch auf dem Handy oder in Thunderbird zu nutzen. [docs/platform/mail.md](../platform/mail.md) nannte Webmail bisher nur als `[Geraten]` (Roundcube oder SnappyMail). Das Gesamtkonzept (7.3) hätte CalDAV und CardDAV mit Stalwart mitgeliefert; mit der Entscheidung für Postfix, Dovecot und Rspamd (ADR-0014) fehlt diese Funktion und muss getrennt gewählt werden.

Zwei Anforderungen sind hart:

- **Webmail läuft nie in einer Kundenzelle.** Eine Webmail-Oberfläche verarbeitet Zugangsdaten und Nachrichten; sie gehört zur Mail-Zelle, die ohnehin die Postfächer hält und unter der Festung steht.
- **Ein Postfach-Passwort wird für Webmail nie gebraucht, nie übertragen und nie gespeichert.** Betreiber mit Support-Zugriff müssen sich ebenfalls ohne Passwort anmelden können, ohne dass das Passwort je in der Control Plane landet.

Die Spam- und Virenprüfung läuft in derselben Zelle. ClamAV belegt rund 1 GB RAM und darf deshalb nur auf Nodes mit Rolle `mail` oder `scanner` laufen (ADR-0016).

## Entscheidung

### 1. Webmail = Roundcube, nur in `p-mail`

- **Roundcube, festgeschriebene Version 1.6.9.** Der Image-Digest steht in der Plattform-Image-Tabelle und wird über `platform.cell.ensure` gegen den signierten Store-Eintrag geprüft (`platform.image_unverified`, 400). Ohne eingetragenen Digest geht Webmail nicht in Betrieb. Ein Versionswechsel ist ein bewusstes Update der Zelle, kein stiller Austausch.
- **Ort:** ausschließlich in der Plattformzelle `p-mail` des Nodes. Projektzellen erreichen Roundcube nicht, Roundcube erreicht Projektzellen nicht.
- **Adresse:** `settings.mail.webmail.url`, Vorschlag `webmail.<Server-Domain>` (ADR-0019; einstufig, damit das Platzhalter-Zertifikat greift). Die Edge leitet diesen Host an `p-mail` weiter. Ist keine Adresse gesetzt, gilt der Rückfall `/webmail/<token>/` über die Edge. In der Entwicklung zeigt dieser Weg nur einen Hinweis (`WebmailDevRelay`, wie die Hinweisseite von `/dbadmin/<token>/`); es läuft keine echte Roundcube-Instanz.
- **Aktivierung:** `settings.mail.webmail.enabled` (Standard aus). Die Oberfläche zeigt, ob Webmail, Kalender und Kontakte laufen (`status.webmail`: `off`, `provisioning`, `online`, `error`).
- **Anpassung:** `productName` (bis 40 Zeichen, im Kopf der Anmeldeseite und im Browser-Tab) und `logoUrl` (nur `https`, bis 300 Zeichen).

### 2. Anmeldung ohne Passwort (SSO)

Ablauf, wenn ein Kunde oder Betreiber Webmail öffnet:

1. **Panel:** `POST /mail/domains/{id}/mailboxes/{id}/webmail-session` erzeugt ein Einmal-Token mit 120 Sekunden Gültigkeit. Das Panel speichert **nur den SHA-256 (Hex) des Tokens**.
2. **nexusd:** Die Control Plane schickt den Hash über `mail.webmail.login.set {tokenHash, address, expiresInSeconds}` an die Mail-Zelle (`expiresInSeconds` 30 bis 300). Abgelaufene Einträge räumt nexusd auf.
3. **Browser:** Die Antwort enthält `https://<Webmail-Host>/?_nxsso=<token>`. Das Token steht nur in dieser Antwort und in der Adresse des Browsers.
4. **Plugin `nexus_sso`:** Roundcube nimmt `_nxsso` entgegen, bildet den SHA-256 und löst den Hash in der Zelle **genau einmal** ein. Der Eintrag wird danach gelöscht; ein zweites Einlösen schlägt fehl. Anschließend meldet das Plugin per **Dovecot-Master-Benutzer** an. Der Master-Schlüssel liegt nur in der Zelle und verlässt sie nicht.

Wer darf eine Sitzung erzeugen:

- der **Inhaber des Postfachs** (Kundenrolle mit `mail.manage`),
- der **Betreiber mit Support-Zugriff** auf den Inhaltstyp `mail` (`x-content`; zeitlich begrenzte, begründete Freigabe nach [support-access.md](../../contracts/support-access.md)).

Jede erzeugte Sitzung wird im Audit als `mail.webmail.session.created` festgehalten, ohne Token und ohne Hash. Ein Kunde ohne `mail.manage` und ein Betreiber ohne Freigabe erhalten `403`.

Das Postfach-Passwort wird dafür nie benötigt. Zurücksetzen oder Ändern des Passworts ändert nichts am SSO-Weg.

### 3. Kalender und Kontakte: Vergleich

| Option | Lizenz | Technik | Wartung und Aufwand | Bewertung |
|---|---|---|---|---|
| **Radicale** | GPL-3.0 | Python, Dateispeicher je Kalender und Adressbuch | klein, überschaubarer Code, wenig bewegliche Teile | **gewählt** |
| SabreDAV, mit Baikal als Oberfläche | SabreDAV BSD-3-Clause; Baikal GPL-Familie, vor Übernahme Lizenz prüfen `[Geraten]` | PHP, Datenbank | gut gepflegt, aber ein zweiter PHP-Stapel und eine Datenbank in der Mail-Zelle | **Rückfall**, falls Radicale im Spike scheitert |
| Stalwart (eingebautes CalDAV und CardDAV) | AGPL-3.0 | Mailserver und Groupware in einem Dienst | würde den Postfix-, Dovecot- und Rspamd-Entscheid aus ADR-0014 aufheben | **verworfen** für diesen Stand; bleibt Alternative für einen späteren Adapter-Wechsel |
| Nextcloud | AGPL-3.0 | eigener Dateispeicher, Datenbank, eigene Oberfläche | zu groß, zu viel Umfang für Kalender und Adressbuch | **verworfen** |

Auf der Roundcube-Seite:

- **Kalender:** das `calendar`-Plugin von Kolab mit `libcalendaring` (AGPL-3.0) und einem CalDAV-Speichertreiber, der gegen Radicale spricht.
- **Kontakte:** RCMCardDAV (GPL-2.0-or-later) gegen Radicales Adressbücher.

Beide Roundcube-Erweiterungen laufen als getrennte Programme in der Zelle; die Lizenzprüfung vor dem Release folgt ADR-0016 `[Geraten]`.

### 4. Radicale in `p-mail`: Adressen, Anmeldung, Freigabe

- **Adresse:** `https://<mail-hostname>/dav/`, über die Edge an `p-mail` (Zertifikat des Mail-Hostnamens, `mail.cert.sync`). Die Adressen je Postfach nennt `GET .../groupware` (`caldavUrl`, `carddavUrl`, `wellKnownUrl`).
- **Anmeldung:** Radicale prüft Benutzername und Passwort gegen **Dovecot** (IMAP-Anmeldung). Ein **App-Passwort** funktioniert dort ebenso wie im Mailprogramm, und genau das empfehlen wir für Handy und Thunderbird (`passwordHint: app_password`). Das Hauptpasswort ist für Geräte nicht vorgesehen.
- **Freigabe:** Kalender-Freigaben setzt nexusd als Radicale-Rechtedateien aus **festen Vorlagen** (privat, nur Lesen, Lesen und Schreiben). Freitext wird nie in die Datei geschrieben; Benutzernamen sind Adressen aus der Domain.
- **Einladungen (iMIP):** Einladungen laufen als E-Mail über Postfix. Roundcube zeigt eingehende Einladungen und Antworten an; Radicale bekommt die Termine über den Kalender des Empfängers.

### 5. Spam- und Virenprüfung in `p-mail`

- **Rspamd** prüft Spam und signiert DKIM. Das **Antivirus-Modul** von Rspamd spricht **clamd** (ClamAV) in derselben Zelle an. ClamAV läuft nur auf Nodes mit Rolle `mail` oder `scanner` (ADR-0016).
- **Virenprüfung ist standardmäßig an** (`settings.mail.antivirus.enabled: true`, Aktion `quarantine`). Der Betreiber kann sie für Kunden sperren (`lockedForCustomers`, Standard `true`): Kunden können die Prüfung ihrer Domain dann nicht abschalten.
- **Spam-Stufen** je Domain: `relaxed`, `balanced` (Standard), `strict`; Aktion `mark`, `junk_folder` oder `reject`.
- **Quarantäne:** Betreff gekürzt, Inhalt nie angezeigt. Aufbewahrung standardmäßig 14 Tage (1 bis 90 einstellbar), danach löscht die Mail-Zelle die Nachrichten.
- **Freigabe:** Kunden dürfen **Spam** freigeben. **Viren gibt nur der Betreiber frei** (Kunde: `403`). Eine Freigabe stellt die Nachricht zu, ohne erneute Prüfung (`mail.quarantine.release`).
- **Statistik:** Zähler für Ham, Spam und Viren je Tag, 1 bis 90 Tage (`mail.spam.stats`).

### 6. Spike vor dem Bau (nicht umgesetzt, Abnahme dieser ADR)

Die folgenden Punkte sind **nicht bewiesen**. Sie müssen in einem Spike auf einer Test-Mail-Zelle belegt werden, bevor die Kunden-Seite als verfügbar gilt:

- `[Geraten]` **Anmeldeweg Radicale gegen Dovecot:** welches Auth-Verfahren (IMAP-Anmeldung über Radicales Auth-Plugin oder über den Dovecot-Auth-Socket) mit App-Passwörtern funktioniert, ohne dass Radicale je das Hauptpasswort speichert oder den Master-Schlüssel sieht.
- `[Geraten]` **Reife des CalDAV-Treibers im Roundcube-Kalender:** Serientermine, Erinnerungen, Freigaben, Zeitzonen. Entscheidung nach dem Spike: Roundcube-Kalender mit Radicale, oder Rückfall SabreDAV.
- `[Geraten]` **RCMCardDAV gegen Radicale:** Adressbücher anlegen, bearbeiten, mit Handy synchronisieren.
- `[Wahrscheinlich]` **Geräte-Test:** iOS, Android (DAVx5 o. ä.) und Thunderbird mit App-Passwort, mit automatischer Erkennung über `wellKnownUrl`.
- `[Wahrscheinlich]` **Speicher:** Roundcube, Radicale und clamd gemeinsam in `p-mail` innerhalb der Kapazitätsrechnung (`clamdMemoryLimitMb`, ADR-0016).

Wird der Spike nicht bestanden, greift der Rückfall SabreDAV, ohne den Vertrag zu ändern: die Adressen unter `/dav/` und der Anmeldeweg bleiben gleich.

## Konsequenzen

- **nexusd-Operationen** (siehe [nexusd-ops.md](../../contracts/nexusd-ops.md), Abschnitt Mail): `mail.webmail.set`, `mail.webmail.login.set`, `mail.queue.status|list|action`, `mail.quarantine.list|release|delete`, `mail.spam.stats`. Umsetzung in der Control Plane und in nexusd folgt; bis dahin antworten die Endpunkte mit `501`.
- **Einstellungen** (`SettingsMailHosting`): `webmail.enabled`, `webmail.url`, `webmail.calendarEnabled`, `webmail.contactsEnabled`, `webmail.productName`, `webmail.logoUrl`, `webmail.version` (nur lesen) und `antivirus.lockedForCustomers`. Änderungen erfordern eine erneute Bestätigung (`x-reauth`) und werden in die Mail-Zelle geschrieben.
- **Edge:** ein weiterer Host unter der Server-Domain (`webmail.<Server-Domain>`) und die Weiterleitung nach `p-mail`; der Rückfall `/webmail/<token>/` bleibt bestehen.
- **Audit:** `mail.webmail.session.created` (Postfach-Adresse, Art des Zugriffs; nie Token oder Hash). Queue-, Quarantäne- und Freigabeaktionen nach [audit-events.md](../../contracts/audit-events.md).
- **Betrieb:** Roundcube und Radicale sind Teil der Mail-Zelle und verlangen Aktualisierungen mit dem Image. Die Version 1.6.9 wird bewusst gepflegt, nicht automatisch angehoben.
- **Festung:** Webmail ist die sichtbarste Angriffsfläche der Mail-Zelle. Sitzungstoken sind einmal und 120 Sekunden gültig. Die Begrenzung von Fehlversuchen bei Passwort-Anmeldungen (Roundcube, Radicale) ist im Spike mitzuprüfen `[Geraten]`.

## Verworfene Alternativen

- **Passwort-Anmeldung in Roundcube:** Das Postfach-Passwort käme in den Browser und in das Protokoll der Oberfläche. Verworfen.
- **SnappyMail:** kleinerer Umfang, schwächere Kalender- und Plugin-Lage. Verworfen zugunsten Roundcube.
- **Webmail in einer Kundenzelle:** verletzt die Trennung von Kundenzelle und Plattform. Verworfen.
- **Kalender über Stalwart:** siehe 3.
- **Virenprüfung nur auf Anforderung:** eine Mail mit Schadsoftware käme ungeprüft an. Verworfen; die Standardeinstellung ist an.

## Offene Fragen

- Digest des Roundcube-Images und Eintrag in die Plattform-Image-Tabelle: bei der Umsetzung der Zelle `p-mail`.
- Gruppenkalender (mehrere Postfächer teilen einen Kalender) über Radicale-Rechte: nach dem Spike entscheiden.
- Automatische Aufbewahrung von Kalenderdaten im Sicherungskonzept (Restore-Test wie bei Postfächern) festlegen.
