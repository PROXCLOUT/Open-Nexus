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
