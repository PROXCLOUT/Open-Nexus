# Sicherheitstests – Plan zum Finden von Lücken

Stand: 2026-11-25. Zweck: strukturierte Tests (manuell und automatisiert), um Sicherheitslücken in OpenNexus OS zu finden, bevor echte Kundendaten auf einen Server kommen. Ergänzt das Bedrohungsmodell und die Befundliste in [reviews/2026-11-pruefpunkt-1.md](reviews/2026-11-pruefpunkt-1.md).

> **Stand 2026-11-29:** Die Abschnitte 2.1–2.4 und 2.6–2.10 wurden auf Code-Ebene geprüft ([Prüfpunkt 2](reviews/2026-11-29-pruefpunkt-2.md)); der IDOR-Durchlauf und die Rollenmatrix laufen als `TenantIsolationContractTest` mit PHPUnit. Abschnitt 2.5 und alle Messungen am laufenden System (T-01 … T-35) stehen aus. Offene Risiken: [Risikoliste](risikoliste.md).

## 0. Regeln für Tester

- **Nur auf eigenen Test-Servern** mit Wegwerfdaten (Test-VM, eigener Hetzner-VPS). Nie gegen fremde Systeme, nie gegen Cloudflare-/Stripe-/GitHub-Infrastruktur selbst.
- Geheimnisse (Tokens, Passwörter, Schlüssel) nie in Berichte, Tickets oder Chats kopieren; in Befunden nur „Geheimnis X sichtbar in Y“.
- Keine Last-/DoS-Tests gegen geteilte Infrastruktur; Ratenbegrenzungen nur mit kleinen, gezielten Mengen prüfen.
- Jeder Befund: Kennung `ST-xx`, Schicht (1 Control Plane / 2 nexusd / 3 Host-Netz), Schwere (Kritisch/Hoch/Mittel/Niedrig), Reproduktion, erwartetes vs. tatsächliches Verhalten, Vorschlag. Regressionstest gehört zum Fix.

## 1. Angriffsfläche (was von wo erreichbar ist)

| Fläche | Erreichbar von | Prüfschwerpunkt |
|---|---|---|
| Panel/API `https://panel.<domain>/api/v1` | Internet (über Tunnel bzw. Edge) | AuthN/AuthZ, Mandantentrennung, Plan→Bestätigen, Re-Auth |
| Edge-Caddy `p-edge` (80/443, im Tunnelmodus `127.0.0.1:18080`) | Internet | Host-Routing, `/dbadmin/<token>/`, `/webmail/<token>/`, Standardseiten, WAF (Coraza) |
| SSH-Gateway `p-ssh:2222` (DNAT) | Internet | Kontotrennung, ForceCommand, SFTP-Chroot, Brute-Force/Fail2Ban |
| Datenbank-Fernzugriff (Port 33000–33999, nur nach Freigabe) | Internet, nur Quell-IP-Liste | Freigabe-Kette, TLS-Pflicht, Allowlist |
| Mail `p-mail` (25/465/587/993) | Internet | offenes Relay, Auth, Loopback-Sender 127.0.0.1:10587 |
| PowerDNS `p-dns` (53) | Internet | Rekursion aus, AXFR, Amplification |
| nexusd (`127.0.0.1:7710`, Unix-Socket) | nur Host / `p-panel` | Signaturprüfung, Replay, Argumentvalidierung |
| Store-Skripte (`store.script.run`) | Betreiber legt an, läuft in Kundenzelle | Ausbruch aus der Zelle, Geheimnisse in Ausgabe |
| Web-Terminal / Stream-Relay | angemeldete Nutzer | Zellgrenze, Token-Bindung |
| Eingehende Webhooks / eigene Routen (Integrationen) | Internet | SSRF, Signaturprüfung, Rate-Limit |

## 2. Testkatalog

### 2.1 Authentifizierung und Sitzungen (Schicht 1)

- [ ] Login: Brute-Force-Sperre, Nutzer-Enumeration über Fehlermeldungen/Zeitverhalten, Passwort-Reset-Token (Einmaligkeit, Ablauf, Bindung an Nutzer).
- [ ] Passkeys/WebAuthn: RP-ID = Panel-Host, Origin-Prüfung, Re-Auth-Token (`X-Nexus-Reauth`) einmalig und zeitlich begrenzt, nicht übertragbar zwischen Nutzern.
- [ ] Bearer-Token: Ablauf, Widerruf beim Logout/Passwortwechsel, keine Tokens in URLs/Logs.
- [ ] „Als Kunde ansehen“: nie mehr Rechte als der Kunde, ≤60 min, Banner, Audit, für den Kunden sichtbar.
- [ ] CSRF/CORS: nur erlaubte Origins (`NEXUS_ORIGIN`), keine Cookies ohne `SameSite`.

### 2.2 Autorisierung und Mandantentrennung (Schicht 1) – höchste Priorität

- [ ] **IDOR-Durchlauf über alle 643 Operationen:** mit Kunde A jede ID von Kunde B anfragen (Abos, Projekte, Umgebungen, Services, Domains, Datenbanken, Dateien, SSH-Nutzer, Cron, Backups, Mail, KI, Automationen, Integrationen, Rechnungen). Erwartet: 404, nie 200/403 mit Daten. Automatisierbar aus `contracts/openapi.yaml` (Pfadparameter ersetzen).
- [ ] Betreiberrollen (ADR-0021): Support/Techniker/Nur-lesen gegen jede Betreiber-Operation; eigene Rollen mit einzelnen Capabilities; Administrator-`content.access` wird **immer** auditiert und dem Kunden angezeigt.
- [ ] Verbliebene grobe `isOperator()`-Prüfungen finden (`grep -rn isOperator components/control-plane/src`) und je Stelle prüfen, ob eine feinere Capability nötig ist.
- [ ] Abo-Schalter (SSH, Dateien, Terminal, Cron, Datenbank-Fernzugriff): Kunde kann sie nicht selbst setzen (auch nicht über `PATCH` mit Zusatzfeldern / Mass Assignment).
- [ ] Limits aus Servicepläne nicht umgehbar (parallele Anfragen → Race Condition beim Anlegen von Projekten/Services).
- [ ] Plan→Bestätigen: bestätigter Plan ist an Inhalt gebunden (kein Austausch der Parameter zwischen Plan und Bestätigung).

### 2.3 Eingaben und Injection (Schicht 1/2)

- [ ] Pfade im Dateimanager: `../`, absolute Pfade, Symlinks aus `/srv/project` heraus (Symlink in der Zelle anlegen und über die API lesen/schreiben/entpacken), Zip-Slip beim Entpacken, sehr lange Namen, Unicode-Normalisierung. nexusd-Whitelist `[A-Za-z0-9._ @%+=,~/-]` gezielt testen.
- [ ] Hostnamen/Domains: Punycode, Wildcards, Übernahme fremder Domains (Verifikation), Umbenennen auf belegte Namen.
- [ ] Cron-Ausdrücke und -Befehle, PHP-Einstellungen (`php.ini`-Werte: `disable_functions`, `open_basedir`, `auto_prepend_file` dürfen nicht frei setzbar sein), Document Root (`../` aus `/srv/project/www`).
- [ ] Store-Eingaben → Umgebungsvariablen: Namen (`PATH`, `LD_*`, `NEXUS_*` abgelehnt), Werte mit Zeilenumbrüchen.
- [ ] Integrationen/API-Abfragen/Webhooks raus: **SSRF** auf `127.0.0.1:7710`, `169.254.169.254` (Hetzner-Metadaten), 10.77.0.0/16, IPv6-Loopback, DNS-Rebinding, Weiterleitungen.
- [ ] XSS: alle frei eingebbaren Texte (Namen, Beschreibungen, Store-Texte, Mail-Signaturen, Standardseiten-HTML) in UI und Standardseiten; Markdown-Renderer; Datei-Vorschau (SVG!).
- [ ] SQL: Sortier-/Filterparameter der Listen-Endpunkte.

### 2.4 nexusd (Schicht 2)

- [ ] Ohne gültige Signatur keine Operation; Replay (gleiche Anfrage zweimal, auch nach nexusd-Neustart); abgelaufene Zeitstempel; Signatur für Node A auf Node B.
- [ ] Zweitsignatur (B-04/B-05) für unumkehrbare Operationen: Löschen von Snapshots/Backups nur mit Passkey-Signatur.
- [ ] Argumentvalidierung je Operation gegen `contracts/nexusd-ops.md` (Fuzzing der JSON-Felder; `go test -fuzz` für Parser).
- [ ] Keine Shell: `internal/nosh`-Tests grün; neue `exec`-Aufrufe im Diff prüfen.
- [ ] `store.script.run`: Hash-Prüfung, Skript als root-eigene Datei (nicht änderbar), Ausführung als Projektbenutzer, Zeitlimit, Redaktion der `secretKeys` in stdout/stderr (auch zerstückelt, Base64, über mehrere Zeilen).

### 2.5 Zellen, Netz, Host (Schicht 3)

- [ ] Aus einer Projektzelle (Terminal, als `project` und nach Rechteausweitung als root in der Zelle): andere Projektzellen, Plattformzellen (`p-edge`, `p-ssh`, `p-panel`, `p-mail`), Host (10.77.0.1, 7710), Metadaten-IP erreichen? Erwartet: alles gesperrt außer freigegebenen Ausgangszielen.
- [ ] IP/MAC-Spoofing aus der Zelle (B-02): fremde Zelladresse annehmen und Ausgangsregeln erben.
- [ ] Ausgangssperre fail-closed beim Start (B-01): nexusd stoppen/neu starten und währenddessen Verbindungen versuchen.
- [ ] Datenbanken standardmäßig nur `127.0.0.1` (ADR-0024): von anderer Zelle und von außen 3306/5432 prüfen; nach Freigabe nur aus der IP-Liste, nur mit TLS; Abschalten des Abo-Schalters schließt den Port sofort.
- [ ] Incus-Ausbruch: privilegierte Container? `security.nesting`, Geräte, `/dev`, Kernel-Module, cgroups – Konfiguration der Zellen auflisten und begründen.
- [ ] Host-Härtung nach `scripts/host-setup.sh`: offene Ports (`ss -tlnp`), SSH-Konfiguration, automatische Updates, `br_netfilter`, nftables-Regeln nach Neustart.
- [ ] Kernelmodule gesperrt (BC-30): `modprobe -n -v af_alg` zeigt `install /bin/false`; ein 32-Bit-/64-Bit-`socket(AF_ALG)` in einer Zelle scheitert; `bridge`, `veth`, `overlay`, `wireguard`, `nf_tables` laden weiter.

### 2.6 Edge, Sitzungs-Links, Webmail (Schicht 1/3)

- [ ] `/dbadmin/<token>/`: Token erraten/wiederverwenden, nach Ablauf/Leerlauf/Stop noch gültig? Funktioniert der Token auf einer **fremden** Kundendomain (Route gilt auf jeder Host-Adresse)? Cookie-Attribute (`Secure`, `HttpOnly`, Pfad).
- [ ] phpMyAdmin-Signon: Passwort nie im Browser/URL; `session.save_path` nicht für andere Zellprozesse lesbar.
- [ ] `/webmail/<token>/` analog; Loopback-Sender `127.0.0.1:10587` ohne Anmeldung in `p-mail` (vorgemerkt) – jeder Prozess der Mail-Zelle kann beliebige Absender nutzen.
- [ ] Host-Header-Spoofing an der Edge, Route-Übernahme fremder Hostnamen, offene Weiterleitungen nach Domain-Umbenennung.
- [ ] WAF (Coraza/OWASP CRS) aktiv und im Blockiermodus; Bypass mit Kodierungen.

### 2.7 SSH-Gateway `p-ssh` (ADR-0023)

- [ ] Login `user@slug` nur in die eigene Zelle; Versuch, über ForceCommand-Argumente, `SSH_ORIGINAL_COMMAND`, Subsystem-Tricks oder Umgebungsvariablen eine andere Zelle/Shell zu erreichen.
- [ ] SFTP-Konten ohne Shell; Pfad bleibt in Root (`/srv/project` bzw. Service-Root).
- [ ] Gateway-Schlüssel ist für Gruppe `nexuslogin` lesbar (vorgemerkt): Kann ein Login-Konto ihn lesen und damit direkt in fremde Zellen springen?
- [ ] Port-/Agent-/X11-Forwarding wirklich aus; Brute-Force → Fail2Ban/CrowdSec-Sperre; Schlüsseltypen/RSA-Mindestlänge.

### 2.8 Geheimnisse und Daten

- [ ] Write-only: kein Endpunkt gibt Tokens/Passwörter zurück (API-Antworten, Fehlermeldungen, Audit, Ereignisse, Logs `var/log`, Job-`error_params`, nexusd-Journal).
- [ ] Verschlüsselung ruhender Geheimnisse (AES-256-GCM, Schlüsselherkunft, `APP_SECRET`-Schutz).
- [ ] Backups: Ziel-Zugangsdaten können nicht löschen (N5-Test), Verschlüsselung, nur SFTP/FTPS (nie Klartext-FTP).
- [ ] Store: Ausgabe von Testläufen, Git-Clone-URLs mit Token dürfen nirgends gespeichert werden.

### 2.9 Abrechnung und Store-Preise

- [ ] Kostenpflichtige Vorlage ohne Zahlung installieren (direkter `service.create`/Erweiterungs-Aufruf, `confirm` weglassen, parallele Aufrufe).
- [ ] `freeFor` manipulieren (Kunde kann Preise/Freischaltungen nicht setzen).
- [ ] Fehlgeschlagene Installation gibt die Belastung frei; Stripe-Webhooks nur mit gültiger Signatur.

### 2.10 Lieferkette und Updates

- [ ] Abhängigkeiten: `composer audit`, `npm audit --omit=dev`, `govulncheck ./...` in `components/nexusd` und `components/cli`.
- [ ] Signierte Releases/Updates (ADR-0022, sysupdate): unsignierte oder ältere Version wird abgelehnt (Downgrade).
- [ ] Store-/Erweiterungs-Pakete: Prüfsummen erzwungen.

## 3. Werkzeuge

| Zweck | Werkzeug |
|---|---|
| API-Fuzzing aus dem Vertrag | Schemathesis gegen `contracts/openapi.yaml` (zwei Konten: Kunde A, Kunde B; Betreiber) |
| Web/Proxy | OWASP ZAP oder Burp (nur eigene Hosts) |
| Netz | `nmap` von außen gegen die öffentliche IP; aus einer Zelle `nc`/`curl` gegen interne Adressen |
| TLS | `testssl.sh` gegen Panel, Edge, Mail, DB-Fernzugriff |
| Mail | Open-Relay-Test mit `swaks` |
| DNS | `dig` (Rekursion, AXFR, `ANY`) |
| Go | `go test -fuzz`, `govulncheck`, `gosec` |
| PHP | `composer audit`, PHPStan (Level max für `src/Security`, `src/Hosting`) |
| Secrets im Repo | `gitleaks detect` |

## 4. Ablauf und Abnahme

1. Automatische Prüfungen (Abschnitt 2.10, `gitleaks`, Schemathesis-IDOR-Lauf) in CI aufnehmen.
2. Manuelle Durchläufe 2.2, 2.5, 2.6, 2.7 auf der Test-VM, dann erneut auf dem Hetzner-VPS (andere Netztopologie: direkte öffentliche IP statt Tunnel).
3. Befunde in `docs/security/reviews/<datum>-securitytesting.md` sammeln; Hoch/Kritisch blockieren echte Kundendaten.
4. Unabhängiger Prüfpunkt (Fable) bewertet die vorgemerkten Punkte (ADR-0021, -0023, -0024, Webmail-Loopback, `isOperator()`); **ein Mensch entscheidet** über Annahme oder Fix.
