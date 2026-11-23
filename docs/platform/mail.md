# E-Mail

Quelle: Gesamtkonzept Kapitel 7.3.

## Primärkandidat

**Stalwart** in dedizierter Mail-Zelle mit eigener IP. `[Sicher]` 1.0 (26.10.2026): SMTP, IMAP, JMAP, CalDAV, CardDAV, Spamfilter, Clustering (AGPL-3.0).

**Vorsicht:** `[Wahrscheinlich]` Frische 1.0 nicht ungeprüft in Produktion. 1.0.x abwarten, Paralleltest mit echtem Verkehr. Rückfallebene: Postfix + Dovecot + Rspamd hinter demselben Adapter.

## Produktfeatures

Zustellbarkeit ist Feature, kein Nebeneffekt:

- SPF/DKIM/DMARC automatisch
- Reverse-DNS-Prüfung, Blacklist-Überwachung, DMARC-Berichte
- Versandlimits pro Postfach, automatische Sperre bei Missbrauch
- Kundensicht: Ampel „Ihre E-Mails kommen an“

Webmail: Roundcube oder SnappyMail als eigene Zelle `[Geraten]`.

Alternative: externer Mailanbieter per Connector; OpenNexus verwaltet dann nur DNS.
