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

Webmail: Roundcube oder SnappyMail als eigene Zelle `[Geraten]`.

Alternative: externer Mailanbieter per Connector; OpenNexus verwaltet dann nur DNS.
