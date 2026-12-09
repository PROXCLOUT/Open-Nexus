# Content-Security-Policy des Panels: scharf ab Werk, Report-Only zur Fehlersuche

Stand: 2026-12-07 (HP-04; vorher ST-13, R-13). Die Richtlinie ist **ab Werk scharf** (`Content-Security-Policy`, Caddy in `p-panel` und `NEXUS_CSP=enforce`; ein unbekannter Wert gilt als scharf). **Meldend** (`Content-Security-Policy-Report-Only`) nur zur Fehlersuche: Verstöße erscheinen dann in der Konsole, nichts wird blockiert. Der Durchlauf unten ist am neuen Stand noch im Browser zu wiederholen (offen, siehe Prüfbericht HP).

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

## Sitzung im Cookie (HP-04, 2026-12-07)

Das Sitzungstoken liegt nicht mehr in `localStorage`: Die Anmeldung setzt `__Host-nexus_session` (`HttpOnly; Secure; SameSite=Strict; Path=/`) und `__Host-nexus_csrf` (lesbar, HMAC des Tokens unter dem Schlüssel `csrf`). Jede ändernde Anfrage mit dem Cookie muss den Wert in `X-Nexus-Csrf` wiederholen, sonst `403 auth.csrf_failed`. API-Clients nutzen weiter `Authorization: Bearer` (der Kopf gewinnt immer; Impersonation-Token liegen nur im `sessionStorage` des Tabs). Ein altes Token in `localStorage` wird beim ersten Laden gelöscht: einmal neu anmelden. Die Antwort der Anmeldung enthält das Token weiterhin (Vertrag unverändert, für API-Clients).

## Folgearbeit (nicht Teil dieses Schritts)

- ~~**Sitzungstoken in `localStorage`**~~ erledigt (HP-04, oben) (`ui/src/api/client.ts`): bei einer XSS im Panel lesbar. Die CSP verkleinert die Wahrscheinlichkeit, ersetzt aber nicht die Ablösung (Cookie `HttpOnly; SameSite=Strict` mit CSRF-Schutz oder Token nur im Speicher des Tabs mit stillem Erneuern). Aufwand: Auth-Fluss, WebSocket-Einmal-Token, alle Tests.
- ~~**HSTS** an der Edge~~ erledigt (HP-01: `Strict-Transport-Security` am Panel-Listener, kein `Server`-Kopf).
- **Meldeadresse** (`report-uri`/`report-to`) mit eigener Operation: nicht gebaut; die Konsole des Browsers genügt für den Durchlauf.
