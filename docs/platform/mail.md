# E-Mail

Quelle: Gesamtkonzept Kapitel 7.3.

> **Entschieden (2026-11-23, [ADR-0014](../decisions/adr-0014-hosting-stack-dev-host.md)):** Mail = **Postfix + Dovecot + Rspamd** in der Plattformzelle `p-mail`; Stalwart bleibt Alternative hinter demselben Adapter. Der Abschnitt „Primärkandidat“ ist überholt.

## Primärkandidat (überholt)

**Stalwart** in dedizierter Mail-Zelle mit eigener IP. `[Sicher]` 1.0 (26.10.2026): SMTP, IMAP, JMAP, CalDAV, CardDAV, Spamfilter, Clustering (AGPL-3.0).

**Vorsicht:** `[Wahrscheinlich]` Frische 1.0 nicht ungeprüft in Produktion. 1.0.x abwarten, Paralleltest mit echtem Verkehr. Rückfallebene: Postfix + Dovecot + Rspamd hinter demselben Adapter.

## Produktfeatures

Zustellbarkeit ist Feature, kein Nebeneffekt:

- SPF/DKIM/DMARC automatisch
- Reverse-DNS-Prüfung, Blacklist-Überwachung, DMARC-Berichte
- Versandlimits pro Postfach, automatische Sperre bei Missbrauch
- Kundensicht: Ampel „Ihre E-Mails kommen an“

Alternative: externer Mailanbieter per Connector; OpenNexus verwaltet dann nur DNS.

## Webmail und Kalender

Entschieden in [ADR-0020](../decisions/adr-0020-webmail-calendar.md):

- **Webmail = Roundcube 1.6.9**, nur in der Mail-Zelle `p-mail`, nie in Kundenzellen. Anmeldung per Einmal-Token (120 Sekunden) über das Plugin `nexus_sso` und den Dovecot-Master-Benutzer; das Postfach-Passwort wird dafür nie benötigt.
- **Kalender und Kontakte = Radicale** unter `https://<mail-hostname>/dav/`, Anmeldung gegen Dovecot (App-Passwörter für Handy und Thunderbird). Roundcube nutzt das Kalender-Plugin (Kolab) und RCMCardDAV.
- Offen bis zum Spike: Anmeldeweg Radicale gegen Dovecot, Reife des CalDAV-Treibers. Rückfall: SabreDAV.

**Umsetzung auf Incus (Q10 Teil 2, nur gegen den Incus-Mock getestet, auf echtem Host ungetestet):**

- `mail.webmail.set {enabled: true}` installiert in `p-mail` die Debian-Pakete `nginx`, `php-fpm` (8.4), `roundcube-core`, `roundcube-sqlite3`, `roundcube-plugins`, `dovecot-managesieved`, `radicale`. Roundcube läuft mit SQLite (nexusd legt die Datenbank selbst an, `dbconfig-common` ist abgewählt), nginx bindet **nur an die Zellenadresse** (Port 8080), Radicale nur an `127.0.0.1:5232` hinter nginx (`/dav/`). Die Version ist die des Debian-Pakets (`mail.webmail.set` meldet sie); die in ADR-0020 genannte Festschreibung auf 1.6.9 greift erst mit dem Image-Digest.
- **Konfiguration** rendert nexusd aus festen Vorlagen (`/etc/roundcube/config.inc.php`, nginx, Radicale, Dovecot-Include `/etc/dovecot/nexus-web.conf`); `productName` und `logoUrl` kommen aus den Argumenten (PHP-Zeichenketten maskiert). Plugins: `managesieve` (Filter; über Dovecot-Managesieve auf `127.0.0.1:4190`) und `nexus_sso`. Lädt Dovecot die Managesieve-Konfiguration nicht, fehlt das Plugin, der Rest läuft; lädt Dovecot den Master-Benutzer nicht, antwortet die Operation mit `backend.error`.
- **Versand aus Roundcube** geht nicht über Port 587 mit Anmeldung, sondern über einen **nur auf `127.0.0.1:10587` lauschenden** Postfix-Dienst (`permit_mynetworks`, Milter und DKIM wie beim Einreichen). Grund: Der Master-Benutzer kann sich bei Postfix nicht stellvertretend anmelden, und das Passwort liegt nie vor. Nur Prozesse in `p-mail` erreichen den Port.
- **SSO:** `mail.webmail.login.set` legt je Hash eine Datei `/var/lib/nexus-sso/tokens/<sha256>` an (0600, Besitzer `www-data`, Inhalt: Adresse und Ablaufzeit). Das Plugin bildet den SHA-256 des Tokens (aus `/webmail/<token>/` oder `?_nxsso=`), **benennt die Datei mit einem atomaren `rename` um** (zweites Einlösen findet nichts), prüft den Ablauf und meldet per SASL PLAIN als **Dovecot-Master-Benutzer** `nexus-sso` mit dem Postfach als Autorisierungsidentität an. Das Master-Passwort erzeugt nexusd zufällig (24 Byte), schreibt es in genau zwei Dateien der Zelle (`/etc/roundcube/nexus-sso.secret`, 0640 root:www-data; `/etc/dovecot/master-users`, 0640 root:dovecot, nur von `127.0.0.0/8` nutzbar) und nie in eine Antwort, ein Log oder den Zustand. nexusd räumt Dateien älter als 10 Minuten bei jedem Aufruf ab.
- **Edge:** Mit Webmail an legt nexusd die Route `/webmail/*` (Pfadpräfix, **ohne** Token, weil nexusd nur den Hash kennt; die Prüfung macht das Plugin) und je gesetztem Hostnamen eine Hostroute auf `p-mail:8080` an (`webmail.<Server-Domain>`; Zertifikat über die bestehende Mechanik der Edge). Ohne laufende Edge entfällt das. Gibt es einen Mail-Hostname, antwortet nginx dafür nur auf `/dav/` und `/.well-known/caldav|carddav`.
- **Kalender und Kontakte:** Radicale prüft Benutzername und Passwort mit einem kleinen eigenen Auth-Modul (`nexus_imap_auth`, IMAPS gegen `127.0.0.1:993`). Gewählt statt htpasswd-Abgleich: Es gibt nichts zu synchronisieren, Dovecot-Hashes (Argon2id) bleiben unangetastet, App-Passwörter gelten sofort. `calendar` oder `contacts` schaltet Radicale und `/dav/` ein (beide teilen den Dienst). **Nicht umgesetzt:** das Kolab-Kalender-Plugin und RCMCardDAV in Roundcube (kein Debian-Paket, bräuchte Composer-Installation und Lizenzprüfung); Kalender und Kontakte sind per CalDAV/CardDAV für Handy und Thunderbird nutzbar, nicht in der Roundcube-Oberfläche. Freigabe-Vorlagen für Kalender (Radicale-Rechtedateien) fehlen ebenso; es gilt `owner_only`.
- `mail.webmail.set {enabled: false}` stoppt nginx, php-fpm und Radicale, löscht offene Token, entfernt den Dovecot-Include und die Edge-Routen; Pakete und Daten bleiben.

## Spam-Filter und Virenprüfung

- **Rspamd** prüft Spam, signiert DKIM und nutzt das Antivirus-Modul gegen **clamd** (ClamAV) in `p-mail`.
- **Virenprüfung ist standardmäßig an** und kann vom Betreiber für Kunden gesperrt werden (`antivirus.lockedForCustomers`).
- **Spam-Stufen** je Domain: `relaxed`, `balanced` (Standard), `strict`; Aktion `mark`, `junk_folder` oder `reject`.
- **Quarantäne:** Nachrichten mit Viren oder sehr wahrscheinlichem Spam werden zurückgehalten, Inhalt wird nie angezeigt. Kunden dürfen Spam freigeben, **Viren nur der Betreiber**. Aufbewahrung standardmäßig 14 Tage.
- **Statistik:** Ham-, Spam- und Virenzähler je Tag (`mail.spam.stats`, 1 bis 90 Tage).

## Warteschlange

Die Warteschlange zeigt Absender, Empfänger, Größe, Alter und Grund, **ohne Betreff und ohne Inhalt**. Aktionen (`mail.queue.action`):

- `retry`: erneut zustellen,
- `hold` und `release`: anhalten und wieder freigeben,
- `delete`: löschen (zerstörend, nur nach Plan und Bestätigung),
- `flush`: alle zurückgestellten Nachrichten sofort erneut versuchen (nur nach Plan und Bestätigung).

Ausgeführte Aktionen erscheinen im Audit als `mail.queue.action`, ohne Adressen und Inhalte.

Der Replikationsstatus (Standby, Verzug) steht in `mail.queue.status`.

## Echter Betrieb in `p-mail` (Arbeitsplan Q10)

**Stand:** Postfix, Dovecot und Rspamd laufen als Debian-Pakete in der Plattformzelle `p-mail` (Debian 13: Postfix 3.10, Dovecot 2.4, Rspamd 3.x, ClamAV mit Redis für Rspamd). Alle `mail.*`-Operationen außer Webmail und Replikation sind im Backend `incus` umgesetzt, **nur gegen den Incus-Mock getestet, auf einem echten Host ungetestet**.

### Einrichten

1. Betreiber: Seite *E-Mail*, Knopf **Mail-Server einrichten** (oder `POST /mail/servers/local`). Das legt den Server `p-mail` mit dem Hostnamen `mail.<Basisdomain>` an und startet den Job: `platform.cell.ensure {role: mail}` (installiert die Pakete, Zelle mit 2 CPU, 2 GB RAM, 20 GB, weil ClamAV rund 1 GB braucht), `mail.cert.sync` (Hostname und Zertifikat), `node.ports.set` (25, 465, 587, 993 nur zu `p-mail`).
2. Ohne Mail-Server antwortet `POST /mail/domains` mit `409 mail.no_server`; die Oberfläche zeigt „Es ist noch kein Mail-Server eingerichtet“, Betreibern mit dem Knopf, Kunden mit dem Hinweis, den Betreiber zu fragen.
3. Danach läuft alles wie bisher: Domain aktivieren (DKIM-Schlüssel entsteht **in der Zelle**, MX/SPF/DKIM/DMARC schreibt die Control Plane in die eigene Zone), Postfächer anlegen (nur der Argon2id-Hash erreicht die Zelle).

### Wie nexusd die Zelle führt

- nexusd hält den Sollzustand (`<NodeDir>/mail/state.json`, 0600: Domains, Postfächer, Aliase, Hashes, Smarthost-Zugang) und rendert daraus bei **jeder** Änderung die ganze Konfiguration neu (Postfix-Maps per `postmap`, Dovecot-Benutzerdatei, Rspamd `local.d`). Es gibt keine Shell; jeder Aufruf ist ein fester Argumentvektor.
- **Einlieferung:** Postfix → Rspamd (Milter, `127.0.0.1:11332`) → Dovecot (LMTP) → Maildir unter `/var/vmail/<domain>/<local>/Maildir`. **Abruf:** IMAPS 993. **Versand:** Submission 587 (STARTTLS) und SMTPS 465, SASL gegen Dovecot, DKIM-Signatur durch Rspamd. Port 143, 110, 995 gibt es nicht.
- **Ausgehend:** `direct` (Zustellung an den MX des Empfängers, Port 25 ausgehend ist nur für `p-mail` offen) oder `smarthost` (Zugangsdaten nur in `/etc/postfix/relay_passwd`, 0600).
- **Spam:** je Domain Stufe (`relaxed` 8/20, `balanced` 6/15, `strict` 4/10, `custom` Wert/2 und Wert) als Rspamd-Einstellung. Unter dem hohen Wert wird markiert (`X-Spam: Yes`); `junk_folder` legt es per Sieve in `Junk`; ab dem hohen Wert wird bei `reject` abgewiesen, sonst in die Quarantäne gelegt. Allow- und Blocklisten sind Einstellungen je Domain und Absender.
- **Viren:** Rspamd-Antivirus-Modul gegen `clamd` in derselben Zelle, Aktion `reject`, `quarantine` oder `tag`. ClamAV startet erst, wenn `freshclam` die Signaturen geladen hat; das braucht Ausgang zu den ClamAV-Spiegeln. `mail.selftest` meldet `clamd: not_running`, solange es fehlt (Rspamd lässt Nachrichten dann ungeprüft durch).
- **Quarantäne** ist die Hold-Queue von Postfix mit einem Rspamd-Ergebnis in den Kopfzeilen; Freigabe `postsuper -H`, Löschen `postsuper -d`, ohne erneute Prüfung. Betreiber, nicht Kunden, geben Viren frei (Control Plane).
- **Papierkorb:** Löschen verschiebt Postfach oder Domain nach `/var/vmail/.trash/` (30 Tage); `mail.purge` (zweite Signatur) löscht erst danach endgültig.
- **Zertifikat:** vorerst **selbstsigniert** (`/etc/ssl/nexus-mail/`). Mail-Programme warnen, die Zustellung zwischen Servern geht trotzdem (opportunistisches TLS). `mail.selftest` meldet `tls_valid: false (self_signed)`. Nächster Schritt: das ACME-Zertifikat des Mail-Hostnamens (DNS-01, Edge-Caddy) in die Zelle kopieren (`mail.cert.sync`) oder die Zelle bezieht es selbst per DNS-01.

### Noch nicht umgesetzt (nächster Schritt)

- **Roundcube-Kalender und -Kontakte** (Kolab-Plugin, RCMCardDAV) und Kalender-Freigabevorlagen: siehe oben.
- **Replikation** (`dsync` über WireGuard): bewusst **nicht** gebaut, `mail.replication.set` mit `primary` oder `standby` antwortet `backend.error`, `none` geht. Ohne echtes zweites Node und WireGuard-Netz lässt sich weder die Dovecot-2.4-Syntax (`replication`-Plugin, `doveadm`-Dienst mit TLS) noch das Verhalten bei Ausfall prüfen; eine ungeprüfte Replikation, die Postfächer überschreiben kann, ist gefährlicher als keine. Nächster Schritt mit zwei Hosts.
- **Quota** wird gespeichert und in der Benutzerdatei vermerkt, die Durchsetzung durch das Dovecot-Quota-Plugin ist nicht aktiv (Dovecot-2.4-Syntax auf dem echten Host prüfen). Weiterleitung, Abwesenheitsnotiz und Junk-Ordner-Regel liegen in einer **optionalen** Dovecot-Datei (`nexus-sieve.conf`): lädt sie nicht, entfernt nexusd sie und meldet es im Selbsttest (`dovecot_sieve`), IMAP bleibt dabei erreichbar.
- Versandlimits je Postfach: gespeichert, durchgesetzt wird der höchste Wert als gemeinsame Grenze. Statistik je Domain: Rspamd zählt je Zelle.
- DMARC-Berichte, Blacklist-Überwachung, PTR-Prüfung.

### Was nur ein echter Host beweisen kann

Dovecot-2.4-Syntax (`doveconf -n` prüft sie beim Einspielen, die Antwort steht dann als Fehler im Job), Rspamd-Aktion `quarantine` mit dem Milter, `X-Spamd-Result` in den Kopfzeilen gehaltener Nachrichten, `rspamc -j`-Ausgabeformat, Einlieferung, Versand, DKIM-Signatur, Selbsttest-Ergebnisse, Port 25 ausgehend und die Erreichbarkeit der Ports von außen (siehe [Entwicklungs-Host, Mail-Server](../betrieb/entwicklungs-host.md)).
