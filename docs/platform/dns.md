# DNS

Quelle: Gesamtkonzept Kapitel 7.2.

- **PowerDNS** autoritativ, DNSSEC standardmäßig an
- Adapter für externe Anbieter (Cloudflare, Hetzner DNS, …) — viele Kunden ziehen Domains nicht um
- Schutzregeln: kritische Mail- und Verifizierungs-Einträge nicht versehentlich löschbar
- Kundensicht: „Domain verbinden“ mit Anbieter-Erkennung und Schritt-für-Schritt-Anleitung
- Sekundäre DNS-Server an zweitem Standort ab erster Installation empfohlen (Kapitel 14)
