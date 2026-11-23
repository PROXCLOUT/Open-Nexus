# Edge

Quelle: Gesamtkonzept Kapitel 7.1.

## Entscheidungen

- **Caddy** als einziger öffentlicher HTTP-Einstieg: HTTP/3, automatische Zertifikate, Konfiguration per API. `[Wahrscheinlich]`
- **Coraza** als WAF mit OWASP Core Rule Set, pro Projekt schaltbar. `[Wahrscheinlich]` (ModSecurity nach Trustwave-Rückzug kein sicherer Kandidat)
- Edge-Cache, Kompression, Rate-Limiting und Bot-Abwehr **ab Werk** — Details: [cache-bot-protection.md](cache-bot-protection.md)
- Wartungs- und Fehlerseiten in Kundensprache
- Alternative hinter demselben Adapter: NGINX oder HAProxy, falls Caddy bei sehr vielen Hosts limitiert `[Geraten]`
