# Edge

Quelle: Gesamtkonzept Kapitel 7.1.

## Entscheidungen

- **Caddy** als einziger öffentlicher HTTP-Einstieg: automatische Zertifikate, Konfiguration per API. TLS 1.3 Pflicht mit hybridem Schlüsselaustausch (`x25519mlkem768`, `x25519`); **HTTP/3 ab Werk aus** (Entscheidung 2026-12-06, HP-01; E-8 des Prüfberichts). `[Wahrscheinlich]`
- **Coraza** als WAF mit OWASP Core Rule Set, pro Projekt schaltbar. `[Wahrscheinlich]` (ModSecurity nach Trustwave-Rückzug kein sicherer Kandidat)
- Edge-Cache, Kompression, Rate-Limiting und Bot-Abwehr **ab Werk** — Details: [cache-bot-protection.md](cache-bot-protection.md)
- Wartungs- und Fehlerseiten in Kundensprache
- Alternative hinter demselben Adapter: NGINX oder HAProxy, falls Caddy bei sehr vielen Hosts limitiert `[Geraten]`

## Der Edge auf Incus (Q5)

Stand: umgesetzt und gegen Mocks getestet (Admin-API-Mock von Caddy, Incus-Mock); **auf echtem Host ungetestet** (siehe unten). Vertrag: [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md), „Edge (Caddy in `p-edge`)“ und „WAF“.

### Caddy aus Quellen: reproduzierbares Rezept

Debians Caddy hat weder die Coraza-WAF noch ein DNS-Modul. `p-edge` nutzt deshalb ein eigenes Caddy-Binary, gebaut aus `components/edge-caddy/`:

| Datei | Zweck |
|---|---|
| `main.go` | der Standard-Einstieg von Caddy plus genau zwei Module: `github.com/corazawaf/coraza-caddy/v2` (Handler `waf`, OWASP CRS 4 ist im Binary eingebettet) und `github.com/caddy-dns/cloudflare` (DNS-01) |
| `go.mod`, `go.sum` | **die** Quelle der Wahrheit: jede Version und jede Prüfsumme des gesamten Abhängigkeitsbaums (Go-Prüfsummendatenbank) |
| `pins.json` | die gepinnten Versionen (Caddy `v2.11.9`, coraza-caddy `v2.6.2`, caddy-dns/cloudflare `v0.2.4`, eingebettet Coraza `v3.8.1` und CRS `4.25.0`), die Go-Version, die Baukennzeichen und die SHA-256 von `go.mod`, `go.sum`, `main.go` |
| `build.sh` | `check` (ohne Netz, ohne Kompilieren: `pins.json` gegen die Dateien), `build` (Prüfen, `go mod verify`, kompilieren, Eintrag schreiben), `entry`, `sign`, `verify` |
| `Makefile` | `make check`, `make build`, `make sign`, `make verify`, `make refresh-pins` |

Abweichung vom Auftrag, bewusst: statt `xcaddy` (löst Versionen beim Bauen auf) liegt die Datei, die `xcaddy` erzeugen würde, im Baum. Dadurch bindet `go.sum` den ganzen Baum, und ein Bau braucht nur die gepinnten Module. Die Baukennzeichen sind `CGO_ENABLED=0 -trimpath -buildvcs=false -ldflags "-s -w -buildid="`, die Go-Version ist festgelegt (`GOTOOLCHAIN=local`; `build.sh` bricht bei einer anderen ab).

**Ergebnis ist ein signierter Eintrag** für Store und Feed: `caddy.entry.json` (Art `platform-binary`, Rolle `edge`, SHA-256 und Größe des Binaries, alle Versionen, Hashes der Quelldateien, Go-Version, geforderte Module; ohne Zeitstempel, gleiche Eingabe gibt gleiche Bytes) und `caddy.entry.json.sig` (Base64 einer Ed25519-Signatur über die rohen Bytes, wie beim Update-Feed, siehe [contracts/update-feed.md](../../contracts/update-feed.md)). Signiert wird mit dem Store-Schlüssel (`NEXUS_STORE_SIGNING_KEY`, PEM) auf der Build-Maschine, nie auf dem Node. Das Bauen läuft **nur auf einer Build-Maschine oder in CI** (der Linker braucht mehrere GB RAM); auf der Test-VM läuft nur `./build.sh check`.

nexusd nimmt das Binary nur über seinen Eintrag an: `--edge-caddy-binary <Pfad>` mit `--edge-caddy-pubkey <PEM>` (und `--edge-caddy-entry`, Standard `<Pfad>.entry.json`). Beim Start prüft nexusd die Signatur und den Hash des Binaries, vor dem Hochladen in `p-edge` noch einmal. Ohne diese Optionen stellt nexusd die Edge-Zelle **nicht** bereit (`backend.error`, "signed edge Caddy required"): seit 2026-12-06 gibt es keinen Rückfall auf Debians Caddy (HP-01); `scripts/install.sh` übergibt den signierten Build immer. Eine schon vorhandene, früher mit Debians Caddy angelegte Edge-Zelle bleibt unberührt.

**TLS-Richtlinie:** beide öffentlichen Listener (`:443`, Panel-Listener) tragen `protocol_min: tls1.3`, `curves: [x25519mlkem768, x25519]`, `protocols: [h1, h2]`; die Antwort enthält keinen `Server`-Kopf; HSTS (`max-age=63072000; includeSubDomains`) sendet nur der Panel-Listener. Eine TLS-1.2-Ausnahme je Domain gibt es nicht (Betreiberentscheidung: Kunden mit sehr alten Clients kommen nicht durch). HTTP/3 lässt sich im Code über `TLSConfig.HTTP3` einschalten, hat aber noch keinen Schalter in der API. Der Test `components/nexusd/internal/edgebuild` liest `pins.json`, lehnt lose Eingaben ab (schwebende Version, zusätzliches Modul, ausgeschaltete Prüfsummendatenbank, cgo) und vergleicht die Hashes mit den Dateien.

Die Caddy-Instanz in `p-edge` läuft als Benutzer `caddy` (nur `CAP_NET_BIND_SERVICE`), Einheit ohne `--environ` (die Umgebungsdatei enthält Geheimnisse und käme sonst ins Journal). Die Admin-API bleibt in der Zelle auf Loopback und erscheint auf dem Host nur als Unix-Socket.

### ACME und Zertifikate

`edge.acme.set {email, staging, accountKeyPem?, dns01:{provider, apiToken?}, renewBeforeDays}` legt das ACME-Konto und den DNS-01-Anbieter fest:

- **Konto-Schlüssel:** ohne `accountKeyPem` erzeugt nexusd einen ECDSA-P-256-Schlüssel und behält ihn; die Antwort ist der SHA-256-Fingerabdruck des öffentlichen Schlüssels. Mit `accountKeyPem` gilt der **gemeinsame Konto-Schlüssel** aller Nodes (nur kanonisches PEM ohne Kopfzeilen oder Text drumherum, weil der Schlüssel in eine Umgebungsdatei geschrieben wird).
- **Cloudflare-Token:** nur in `edge-acme.json` im Zustandsverzeichnis von nexusd (0600) und in `/etc/opennexus/caddy.env` in der Zelle (0600, root). Die Caddy-Konfiguration enthält nur Platzhalter (`{env.NEXUS_CLOUDFLARE_API_TOKEN}`, `{env.NEXUS_ACME_ACCOUNT_KEY}`), also auch nicht Caddys automatisch gesicherte Konfiguration. Das Token steht in keinem Ereignis, Fehler, Ergebnis oder Prozess-Argument; Fehlertexte von Caddy werden geschwärzt und auf 240 Zeichen gekürzt. Ein geänderter Inhalt der Umgebungsdatei startet Caddy neu (die Umgebung wird beim Start gelesen; die Routen bleiben, Caddy setzt mit `--resume` auf).
- Ein erneuter Aufruf ohne `apiToken` behält das gespeicherte Token. `dns01.provider: "pdns"` ist in diesem Build nicht verfügbar (kein PowerDNS-Modul): `backend.error`.
- CA: `staging: true` lässt alle `letsencrypt`-Zertifikate bei der Staging-CA ausstellen; `issuer: "letsencrypt-staging"` je Zertifikat ebenso. Fenster der Erneuerung: `renewBeforeDays` wird als Anteil der 90 Tage an Caddys `renewal_window_ratio` gegeben (zwischen 0,02 und 0,5).

`edge.route.set` (und `route.set` bei vorhandenem ACME-Konto im Direktbetrieb) trägt den Namen in die Zertifikatsliste (`edge-certs.json`) ein und schreibt die **gesamte** TLS-App neu (`/config/apps/tls`: eine Richtlinie je Challenge und CA, `certificates.automate` mit allen Namen). Caddy holt und erneuert die Zertifikate selbst; die Admin-API tauscht die Konfiguration atomar und behält die alte, wenn die neue nicht lädt.

| Ablauf | Bedingung | Umsetzung |
|---|---|---|
| **HTTP-01** | direkt erreichbar (kein Tunnel), öffentlicher Port 80 | Standard im Direktbetrieb; TLS-ALPN ist abgeschaltet. Hinter dem Tunnel: `route.challenge_unavailable` (400) |
| **DNS-01 über Cloudflare** | Konto mit `dns01.provider: "cloudflare"`, Caddy mit dem Modul | Standard hinter dem Tunnel und für Platzhalter; Fehlt Anbieter oder Modul: `args.invalid` bzw. `backend.error` |
| **Ohne Zertifikat** | `issuer: "none"` | Tunnel-Betrieb: TLS endet bei Cloudflare; Route `active` |
| **Eigene Zertifikate** | `custom`, `cloudflare-origin` | `edge.cert.custom.set` ist **nicht umgesetzt** (`backend.error`) |

Im Direktbetrieb (kein Tunnel-Token) öffnet nexusd zusätzlich den Server `nexus-tls` auf `:443`: er beendet TLS und reicht jede Anfrage an den einfachen Server `nexus` auf `127.0.0.1:80` weiter (Routen, WAF und die Sperre für das Zellennetz gibt es so nur einmal; das Zellennetz wird auch auf `:443` abgewiesen). Der Client erscheint dahinter als Loopback, deshalb liest die WAF-Ereignisauswertung dann `X-Forwarded-For`. Die Weiterleitung der Host-Ports 80/443 nach `p-edge` ist `node.ports.set` (Rolle `edge`); der Installer (`--ingress direct`) ruft es auf.

**Panel-Listener (Direktbetrieb):** der Hostname einer `route.set` auf `p-panel`/`panel` wird nicht über `:443` bedient. `applyTLS` sammelt die Panel-Hostnamen aus den Routen und schreibt (a) einen zweiten TLS-Server `nexus-panel-tls` auf `:4200` (nur diese Hostnamen, alles andere 404, Zellennetz 403, gleicher Hop nach `127.0.0.1:80`), (b) auf `nexus-tls` (`:443`) eine Regel „Panel-Hostname: 404“, (c) auf dem einfachen Server `nexus` eine Sperre `nexus-panel-plain-guard` (hinter der Zellennetz-Sperre): Panel-Hostname von nicht-Loopback außer `/.well-known/acme-challenge/*` = 404 (kein Klartext-Login auf Port 80). Das Zertifikat bleibt HTTP-01 auf Port 80 und gilt für `:4200`. `node.ports.set` leitet einen frei wählbaren Host-Port (Rolle `edge`, Zellen-Port 4200) dorthin. Beim Löschen der Route entfallen Listener und Sperre. Hinter dem Tunnel gibt es nichts davon. Mock-getestet (`panel_listener_test.go`), auf echtem Host ungetestet.

**Zustand:** `edge.cert.status` liest die Zertifikatsdatei aus dem Caddy-Speicher der Zelle (`/var/lib/caddy/caddy/certificates/<CA>/<Name>/<Name>.crt`; Platzhalter als `wildcard_.<domain>`): fehlt sie, ist der Stand `pending`; vorhanden `issued` (Gültigkeitsdaten aus dem Zertifikat), im Erneuerungsfenster `renewing`, abgelaufen `expired`. Gibt es keine Datei und einen Fehler im Journal von Caddy, ist er `failed` mit `lastError` (Klassen `acme.dns_not_pointing`, `acme.rate_limited`, `acme.caa_forbids`, `acme.dns01_failed`, `acme.unauthorized`, `acme.unreachable`, `acme.other`, aus dem Text des Fehlers abgeleitet; höchstens die letzten 400 Zeilen). `route.list` zeigt je Route den Zertifikatsstand (`pending`/`active`/`failed`), ohne eigenes Zertifikat die Tunnel-Regel. `edge.cert.renew` weist Namen ohne gültiges Zertifikat erneut an Caddy zu (Caddy erneuert vorhandene selbst) und lehnt bei einer gemeldeten Ratenbegrenzung mit `acme.rate_limited` (409) ab. `edge.cert.delete` entfernt Namen und Dateien (idempotent).

### Platzhalter für Server-Domains (ADR-0019)

`edge.route.set {host:"*.<domain>", cell:"p-edge", service:"-", port:0, tls:{issuer:"letsencrypt", challenge:"dns-01", wildcard:true}}` legt nur ein Zertifikat an, keine Route. Der Platzhalter deckt **eine** Ebene (`a.<domain>`, nicht `a.b.<domain>`); jeder Name darunter bekommt über `route.set` / `edge.route.set` kein eigenes Zertifikat, sein Zertifikatsstand ist der des Platzhalters (`edge.cert.status {host:"a.<domain>"}` antwortet mit dem Platzhalter-Eintrag). Der Platzhalter-DNS-Eintrag kommt vom DNS-Anbieter (API) oder `dns.record.set`; die Erneuerung macht Caddy. Wildcards sind immer DNS-01 (`args.invalid` für HTTP-01).

### WAF auf dem Edge

`waf.config.set` erzeugt auf Incus Coraza-Direktiven in der Caddy-Konfiguration. Die Prüfung ist **dieselbe** wie im Fake (`internal/backend/waf`: Kanonisierung, Hash, `ops.ParseSecLang`); ein Test lässt dieselben Eingaben durch beide Backends und vergleicht Fehler und Hash.

- Je geschütztem Host (Modus `detect` oder `block`) entsteht eine Route `nexus-waf.<host>` mit dem Handler `waf` und `load_owasp_crs` (CRS aus dem Binary). Die Routen stehen **nach** der Sperre fürs Zellennetz und den Sitzungsrouten (phpMyAdmin/Webmail laufen nie durch die CRS) und **vor** den Kundenrouten; sie sind nicht abschließend, die Anfrage geht danach an die Kundenroute weiter, sofern keine Regel sie unterbricht. Der gesamte Satz wird in einem Schritt ersetzt (PATCH der ganzen Routenliste): lädt Caddy die neue Konfiguration nicht, bleibt die vorige aktiv (`waf.apply_failed`, 409), auch in `edge-waf.json`.
- Direktiven je Host: `@coraza.conf-recommended`, `@crs-setup.conf.example`, `SecRuleEngine On` (`block`) oder `DetectionOnly` (`detect`), Body-Grenzen (`SecRequestBodyLimit` aus `uploadMb`, `SecRequestBodyNoFilesLimit` aus `requestKb`), keine Antwortinhalte, Paranoia und Schwellwerte als `SecAction` mit `tx.blocking_paranoia_level`, `tx.detection_paranoia_level`, `tx.inbound_anomaly_score_threshold`, `tx.outbound_anomaly_score_threshold`, dann die Ausnahmen, dann `@owasp_crs/*.conf`, dann eigene Regeln im Modus `block`.
- Ausnahmen: abgelaufene (`expiresAt`) werden nie geschrieben; je Ausnahme eine Regel mit eigener ID ab 8000100 (außerhalb des CRS- und des Kundenbereichs) und `ctl:ruleRemoveById` / `ruleRemoveByTag` / `ruleRemoveTargetById` / `ruleRemoveTargetByTag`, mit `@beginsWith` auf den Pfadanfang, wenn `pathPrefix` gesetzt ist. Eine ID-Spanne **mit** Ziel kennt Coraza nicht: die Ausnahme entfällt (strenger) mit der Warnung `waf.exclusion_unsupported`.
- Eigene Regeln im Modus `detect` laufen in einer zweiten Coraza-Instanz mit `DetectionOnly` (sie unterbrechen nie, auch wenn ihr SecLang `deny` sagt); Regeln mit `scope.host` gelten nur für diesen Host.
- `crsVersion`: das Binary trägt genau eine CRS-Version; eine andere Angabe wird mit der Warnung `waf.crs_version_pinned` angenommen. `coreVersion` im Ergebnis nennt Coraza und CRS aus dem signierten Eintrag.
- **Probelauf mit Beispielanfragen** (`dryRun.samples`) braucht eine eigene Coraza-Instanz und gibt es auf Incus nicht: SecLang wird geprüft, `results` bleibt leer, Warnung `waf.dryrun_unavailable`.
- **Ereignisse:** Coraza schreibt ein JSON-Audit-Log (Teile `A B K Z`, also **ohne** Request-/Response-Body) nach `/var/log/caddy/waf-audit.json` in der Zelle. nexusd liest alle 30 Sekunden das Ende (256 KiB), macht daraus Ereignisse (`nexusd.waf.event`, Kategorie `security`: Host, Methode, Pfad **ohne** Query, Client-Adresse, Status, `blocked`/`detected`, bis zu 8 Regeln mit ID und fester Regelmeldung) und liefert jede Transaktion nur einmal (höchstens 100 je Abfrage). Treffer-Daten, Query, Cookies, Header und Body gelangen nie in ein Ereignis; ein Test prüft das mit einem Audit-Eintrag voller Kartennummern. Das Log wird bei über 8 MiB geleert.

### Was nur ein echter Host beweist

Alles oben ist gegen Mocks getestet (Caddy-Admin-API, Incus). Ungeprüft:

- das **Bauen** selbst und dass das Binary die drei Module enthält (`build.sh build` wurde hier bewusst nicht ausgeführt), die Reproduzierbarkeit des Hashes über zwei Maschinen;
- dass Caddy die erzeugten JSON-Formen akzeptiert (`apps/tls` mit `account_key`, `challenges.dns`, Platzhalter `{env.…}`; Server `nexus-tls`; Handler `waf` mit `load_owasp_crs`), dass die Umgebungsdatei mit `\n` im Schlüssel von systemd richtig gelesen wird, dass `POST` auf `/config/apps/tls` bestehende Werte ersetzt;
- dass ein Zertifikat wirklich ausgestellt wird (HTTP-01 am öffentlichen Port 80, DNS-01 gegen Cloudflare), die Erneuerung, die Pfade der Zertifikatsdateien im Caddy-Speicher und die Fehlertexte, aus denen die Klassen abgeleitet sind;
- dass ACME-HTTP-01 mit `automatic_https: disable` auf dem Server `nexus` beantwortet wird (sonst ist ein zusätzlicher Handler nötig);
- dass die CRS mit den erzeugten Direktiven lädt (Reihenfolge der Einstellungen, Überschreiben der Werte aus `@coraza.conf-recommended`, `ctl:ruleRemoveById` mit Spanne), das Format der Audit-Zeilen (die Auswertung folgt dem dokumentierten JSON) und dass Blockieren wirklich 403 ergibt;
- Ressourcenbedarf der WAF (Speicher der Zelle, Latenz), Port-Weiterleitung 80/443 vom Host in die Zelle.
