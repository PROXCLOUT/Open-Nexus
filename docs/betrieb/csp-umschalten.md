# Content-Security-Policy des Panels: Report-Only und Umschalten auf scharf

Stand: 2026-11-29 (Prüfbericht Prüfpunkt 2, ST-13, Risikoliste R-13). Die Richtlinie läuft zuerst nur **meldend** (`Content-Security-Policy-Report-Only`): Verstöße erscheinen in der Konsole des Browsers, nichts wird blockiert. Erst nach einem sauberen Durchlauf wird sie scharf geschaltet.

## Was ausgeliefert wird

| Wo | Richtlinie | Schalter |
|---|---|---|
| Oberfläche (index.html, Assets) über den Caddy in `p-panel` (`components/control-plane/deploy/Caddyfile`) | `default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:; frame-src 'self' https:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'` | `PANEL_CSP_HEADER` in `/etc/opennexus-panel/caddy.env` |
| API-Antworten der Control Plane (JSON, Ströme, Dateien; nicht HTML) | `default-src 'none'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'` (`App\Security\PanelCsp::API`) | `NEXUS_CSP` in der Umgebung der Control Plane: `report-only` (Standard), `enforce`, `off` |
| Dev-Server (Vite) | etwas lockerer (Hot Reload braucht Inline-Skript und WebSocket), nur meldend | keiner |
| Freigabeseite von nexusd (`approvepage`) | eigene strenge Richtlinie, unverändert | – |

Die Richtlinie der Oberfläche steht an zwei Stellen (Caddyfile und `PanelCsp::UI`); der Test `PanelCspTest` hält beide gleich. Monaco (Editor) und xterm (Terminal) laufen von der eigenen Herkunft; deren Worker laden als `blob:`. `style-src 'unsafe-inline'` ist nötig, weil Vue und Monaco Stile setzen; **Skripte bleiben ohne Inline und ohne `eval`**.

## Durchlauf vor dem Scharfschalten

1. Panel im Browser öffnen, Entwicklerwerkzeuge, Konsole, Filter „Content Security Policy“.
2. Alle Hauptseiten einmal besuchen, besonders: Dateimanager (Monaco-Editor öffnen), Terminal (xterm, WebSocket), Live-Übersicht (Ereignisstrom), Passkey anlegen, Freigabeseite aufrufen, Webmail- und Datenbank-Werkzeug-Fenster (eingebettet, `frame-src`), Bilder von `https:`-Adressen (Logos, Vorlagen), Rechnungs-PDF.
3. Jede Meldung „Report Only … Refused to …“ prüfen: entweder die Seite ändern (Inline-Skript entfernen) oder die Richtlinie in **beiden** Dateien um genau diese Quelle erweitern. Danach `PanelCspTest` laufen lassen.
4. Keine Meldung bei einem vollständigen Durchlauf auf einem frischen Browserprofil: scharf schalten.

## Scharf schalten

- **Oberfläche:** in `p-panel` die Datei `/etc/opennexus-panel/caddy.env` auf `PANEL_CSP_HEADER=Content-Security-Policy` setzen (bei Neuinstallation: `PANEL_CSP_HEADER=Content-Security-Policy scripts/install-panel.sh …`), dann `incus exec p-panel -- systemctl restart caddy`.
- **API:** `NEXUS_CSP=enforce` in `panel.env`, `php-fpm` neu laden.
- **Zurück:** Wert wieder auf `Content-Security-Policy-Report-Only` bzw. `report-only` (oder `off`). Ein unbekannter Wert in `NEXUS_CSP` gilt als `report-only`, schaltet also nie ab.

## Folgearbeit (nicht Teil dieses Schritts)

- **Sitzungstoken in `localStorage`** (`ui/src/api/client.ts`): bei einer XSS im Panel lesbar. Die CSP verkleinert die Wahrscheinlichkeit, ersetzt aber nicht die Ablösung (Cookie `HttpOnly; SameSite=Strict` mit CSRF-Schutz oder Token nur im Speicher des Tabs mit stillem Erneuern). Aufwand: Auth-Fluss, WebSocket-Einmal-Token, alle Tests.
- **HSTS** an der Edge (TLS endet dort).
- **Meldeadresse** (`report-uri`/`report-to`) mit eigener Operation: nicht gebaut; die Konsole des Browsers genügt für den Durchlauf.
