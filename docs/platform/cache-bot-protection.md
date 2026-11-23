# Cache und Bot-Schutz ab Werk

Quelle: Gesamtkonzept Kapitel 7.12.

**Grundsatz:** Jede neue Website ist ohne Klick schnell und geschützt. App-Typ wird erkannt (WordPress, Symfony, statisch, API, Shop) → passendes Profil.

## Cache-Schichten (Standard an)

| Schicht | Verhalten |
|---|---|
| Seiten-Cache am Edge | Für nicht angemeldete Besucher; Bypass bei Login, Warenkorb, Formularen |
| Statische Dateien | Lange TTL, Brotli/zstd, optional Bildformate |
| PHP | OPcache-Profil, Preloading für Frameworks |
| Objekt-Cache | Valkey für bekannte Apps automatisch |
| Ausfallschutz | Letzte gute Seite statt Fehlerseite |
| Leeren | Nach Deployment/Inhaltsänderung; ein Knopf „Cache leeren“ |

Nicht cachen: Antworten mit Auth-Cookies. Staging/Vorschau ohne Seiten-Cache. Unbekannte Apps: nur statischer Cache. `[Wahrscheinlich]`

## Bot-Schutz (Schichten, Standard an)

1. Netz: Limits, CrowdSec
2. WAF: Coraza OWASP „ausgewogen“
3. Gute Bots verifizieren; schlechte sperren
4. KI-Crawler: erlauben / bremsen / sperren (Edge, nicht nur robots.txt)
5. Prüfung bei Verdacht (Kandidat: Anubis) — barrierefreier Ausweg Pflicht
6. Anmeldeschutz (Login, XML-RPC, Mail, SFTP)
7. Formulare ohne Drittanbieter-Captcha
8. Lernende Erkennung (KI-Ebene A)

Stufen: **Ausgewogen** (Standard) · **Streng** · **Unter Angriff**.

Kundensicht: eine Karte „Geschützt …“ + KI-Crawler-Schalter.

## Grenzen

- `[Sicher]` Netz-DDoS braucht RZ-Schutz / vorgeschaltetes Netz (Connector)
- `[Wahrscheinlich]` JS-Prüfungen können Hilfstechnik aussperren → Ausweg nötig
- `[Wahrscheinlich]` Lieber einen Bot durchlassen als einen Käufer blockieren
