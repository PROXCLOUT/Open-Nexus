# WWWAnalyzer: Rückmeldung von OpenNexus zu den offenen Fragen

Antwort auf `opennexus/ANTWORT-OPENNEXUS.md` im Repository `PROXCLOUT/WWWAnalyzer` (Stand der Dateien: Commit `fe05a7e`). Die Store-Vorlage liegt fertig bei uns: `components/control-plane/fixtures/store/wwwanalyzer.opennexus-store.json` (Import siehe unten). Eure Skripte stehen unverändert darin; ändert ihr sie im Repository, müssen wir die Vorlage nachziehen (neue Version).

> Stand: simuliert getestet (Fake-Backend, Incus-Mock). **Auf einem echten Host ist die Vorlage noch nicht installiert worden.** Was erst dort feststeht, steht unter „Noch zu prüfen auf dem echten Host“.

## Kurzfassung

| Frage | Antwort |
|---|---|
| Port | OpenNexus setzt `PORT` (Vorlage: 3000). `PUBLIC_URL` und `TRUST_PROXY=1` setzt es ebenfalls, nicht überschreibbar |
| Startbefehl | `sh /srv/project/app/opennexus/start.sh` passt, genau in dieser Form |
| Neustart vor dem Healthcheck | ja, bei Installation und bei Update |
| Blocker 1 (Chromium-Bibliotheken) | gelöst: feste Paketliste der Plattform, von nexusd als root vor euren Skripten installiert |
| Blocker 2 (freies Web) | Standard-Netz der Zelle genügt; kein Sonderschalter nötig. Beliebige TCP-Ports und SMTP nur mit ausdrücklicher Freigabe |
| `mv -T` | Debian 13 hat GNU coreutils 9.7: vorhanden |
| `TRUST_PROXY` | die Edge ist eine andere Zelle: `TRUST_PROXY=1` (ein Hop) ist richtig; Details unten |

## 1. Service-Typ, Port und Startbefehl

Die Vorlage legt bei der Installation einen **App-(Node)-Dienst** an (Name `<name>-app`, Node 22 aus dem offiziellen nodejs.org-Archiv), keine PHP-Website. Euer Ordner `opennexus/` bleibt der Rahmen:

- Das Skript `install.sh` läuft als Benutzer `project` in der Zelle (`/bin/sh -eu`, Arbeitsverzeichnis `/srv/project`) und baut nach `/srv/project/app` (Symlink auf `releases/<zeit>`), wie ihr es beschreibt. OpenNexus baut und startet nichts selbst.
- Danach startet OpenNexus den Dienst mit dem Startbefehl der Vorlage. Der Startbefehl ist eine **Argumentliste**, nie eine Shell-Zeile. Erlaubt ist `node <Skript>`, `npm …`, `npx …` oder **genau** `sh <absoluter Pfad unter /srv/project, der auf .sh endet>`: kein weiteres Wort, keine Option (nie `-c`), kein `..`, kein `//`. `sh /srv/project/app/opennexus/start.sh` erfüllt das. nexusd prüft es zusätzlich selbst und verlangt, dass die Datei beim Start **existiert** (Meldung `args.invalid` mit Dateinamen, wenn `install.sh` sie nicht angelegt hat).
- Die Einheit läuft als `project`, Arbeitsverzeichnis `/srv/project`, `PATH` mit dem Node-22-Verzeichnis zuerst, `Restart=on-failure`, `NoNewPrivileges`, `PrivateTmp`, `ProtectSystem=full` (`/usr`, `/etc` schreibgeschützt; `/srv/project` schreibbar). Euer `TMPDIR=/srv/project/tmp` bleibt deshalb richtig.
- **Port:** OpenNexus setzt `PORT` (3000, in der Vorlage `stack.app.port`); ihr dürft keinen festen Port eintragen. Euer `export PORT="${PORT:-8888}"` in `start.sh` ist richtig und greift nur ohne OpenNexus. Die Gesundheitsprüfung des Dienstes fragt `GET /api/health` ab (muss 2xx oder 3xx liefern).
- **Eingaben und `.env`:** Die Eingaben der Vorlage (Token, Passwörter, SMTP …) kommen als Umgebung **nur in eure Skripte**, nicht in den laufenden Dienst. Euer Weg, sie in `/srv/project/.env` zu schreiben und per dotenv zu lesen, ist deshalb richtig. Variablen, die OpenNexus selbst setzt (`PORT`, `PUBLIC_URL`, `TRUST_PROXY`), stehen in der Umgebung des Prozesses und gewinnen gegen `.env` (dotenv überschreibt vorhandene Variablen nicht; bitte nicht auf `override: true` umstellen).

## 2. Neustart vor dem Healthcheck

Ja. Die Reihenfolge ist fest:

| Fall | Ablauf |
|---|---|
| Installation | Pakete und Node vorbereiten (als root) → `install.sh` → **Dienst starten** (nexusd wartet bis zu 60 s auf die erste Antwort von `/api/health`, danach 15 s durchgehend 2xx/3xx) → `healthcheck.sh` |
| Update | Schnappschuss der Umgebung → Pakete und Node prüfen → `update.sh` → **Dienst neu starten** → `healthcheck.sh`; erst danach gilt die neue Version als installiert |
| Deinstallation | `uninstall.sh`, dann wird der Dienst mit gelöscht |

Schlägt ein Schritt fehl, werden bei der Installation alle angelegten Dienste wieder entfernt (Daten der Zelle bleiben bis zum Löschen der Umgebung); beim Update bleibt die alte Version eingetragen, der Schnappschuss ist zum Wiederherstellen da. Euer `update.sh` schaltet `/srv/project/app` erst nach bestandenem Test um; ein Rückfall auf die alte Version nach einem fehlgeschlagenen Neustart gibt es **nicht** automatisch (der Code gehört eurem Skript): dafür ist der Schnappschuss da.

Zwei Folgen für euch:

- Der Dienst muss **innerhalb von 60 Sekunden** nach dem Start erstmals auf `/api/health` antworten und dann 15 Sekunden lang durchgehend (kein Absturz, kein 5xx). Braucht der erste Start länger (Migrationen, Schlüssel erzeugen), sagt es uns.
- `healthcheck.sh` darf davon ausgehen, dass der Dienst läuft. Er nutzt `curl`; das ist in der Zelle vorhanden (kommt mit der Node-Installation).

## 3. Blocker 1: Systembibliotheken für Chromium

Gelöst über `stack.systemPackages` im Store-Eintrag: eine **feste, geprüfte Liste der Plattform** (genau die Pakete aus eurer Antwort, gegen Debian 13 trixie geprüft), die nexusd **als root der Zelle vor `install.sh` und `update.sh`** installiert (`apt-get install --no-install-recommends`, wie die anderen Laufzeitpakete). Euer Skript installiert nie etwas (es läuft ohne `sudo`), und die Vorlage kann nur Namen aus der Liste wählen:

`libnss3 libnspr4 libatk1.0-0t64 libatk-bridge2.0-0t64 libcups2t64 libdrm2 libxkbcommon0 libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libgbm1 libpango-1.0-0 libcairo2 libasound2t64 libatspi2.0-0t64 fonts-liberation fonts-noto-color-emoji`

Braucht ihr später ein weiteres Paket, ist das eine Änderung an OpenNexus (Liste in `contracts/nexusd-ops.md`, „Vorbereitung der Zelle“), keine Einstellung der Vorlage. Euer Test „Chromium startet“ in `install.sh` bleibt als Sicherheitsnetz richtig: fehlt trotz Liste etwas, nennt er die Bibliothek, und wir ergänzen sie. Die Zelle braucht für die Installation Zugriff auf die Debian-Paketquellen und `nodejs.org:443`; im Standard-Netz ist beides offen.

## 4. Blocker 2: freies Web-Egress

Keine neue Option nötig. Das **Standard-Netz** einer Zelle (`default`) erlaubt ausgehend **TCP 80 und 443 zu jeder öffentlichen Adresse** sowie DNS (UDP/TCP 53, ebenfalls nur zu öffentlichen Adressen). **Gesperrt bleiben** private und interne Bereiche (`10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16`, `169.254.0.0/16`, `100.64.0.0/10`, `127.0.0.0/8`) und Port 25 für alle. Das ist genau euer Fall: Crawler, Link-Prüfung, SSL-Check, robots.txt, Sitemaps, Webhooks und Chromium mit allen Drittanbieter-Ressourcen laufen gegen das offene Web, und ein Kunde kann den Scanner nicht auf das interne Netz des Servers richten (das ist die SSRF-Grenze, die ihr sonst selbst bauen müsstet).

Die Vorlage nutzt deshalb `default` und braucht **keine Allowlist für die Scans**. Die Egress-Liste im Eintrag (GitHub, npm, Playwright, Anthropic, Google) gilt nur dort, wo das Netz auf `strict` steht, zum Beispiel im Testlauf des Store-Editors.

Was damit **nicht** geht und eine ausdrückliche Freigabe des Betreibers je Ziel (`host:port`, nie Port 25) braucht:

- **Uptime-Monitore auf beliebige TCP-Ports** (alles außer 80 und 443). Jeder Port, den ein Kunde überwachen will, muss als Freigabe der Umgebung eingetragen sein; eine freie Port-Wahl durch den Kunden gibt es bewusst nicht.
- **SMTP für Mail-Alarme** (`<SMTP_HOST>:587`): Port 587 ist im Standard-Netz zu. Der Betreiber trägt `<smtp-host>:587` einmal als Freigabe der Umgebung ein; in der Vorlage steht kein fester Host, weil er vom Kunden kommt. Ohne die Freigabe laufen Scans und Monitore, nur der Mailversand schlägt fehl (bitte im Dashboard sichtbar machen).

## 5. `mv -T`

Debian 13 liefert GNU coreutils 9.x; `mv -T` und `mv -Tf` sind vorhanden. Eure Umschaltung (`ln -sfn … app.new`, dann `mv -Tf app.new app`) ist ein einzelnes `rename(2)` auf dem Symlink und damit atomar.

## 6. `TRUST_PROXY`: welcher Proxy steht vor der App?

Die TLS-Edge (Caddy in der Plattformzelle `p-edge`) ist **eine andere Zelle**, nicht `loopback` eurer Zelle. Sie erreicht den Dienst über die Zellen-Brücke `nexusbr0` (Standard-Netz `10.77.0.0/24`, Gateway `.1`); eure App sieht als Absender die Adresse der Edge-Zelle aus diesem Netz und im Header `X-Forwarded-For` die Adresse des Besuchers, in `X-Forwarded-Proto` `https`. Die Edge setzt beide Header selbst und vertraut keinem Wert von außen.

- **Empfehlung: `TRUST_PROXY=1`** (ein Hop). Genau das setzt OpenNexus für euren Dienst, und es gewinnt gegen euren Eintrag `TRUST_PROXY loopback` in `.env`. Der Wert ist unabhängig von der konkreten Adresse der Edge-Zelle und bleibt richtig, wenn der Betreiber das Netz anders wählt. Bitte `install.sh` und `update.sh` **nicht** mehr `TRUST_PROXY loopback` in die `.env` schreiben.
- **Prüft, wie die App den Wert liest:** Express und Fastify erwarten für „ein Hop“ die **Zahl** `1`, nicht die Zeichenkette `"1"` (eine Zeichenkette gilt als Adressliste). Also `Number(process.env.TRUST_PROXY)`, wenn der Wert nur aus Ziffern besteht, sonst die Zeichenkette (`loopback`, CIDR) unverändert übernehmen.
- Falls ihr eine Adressliste statt der Hop-Zahl bevorzugt: `10.77.0.0/24` (Standard-Netz der Zellen; der Betreiber kann es ändern, deshalb nur Rückfall) und nicht `loopback`: vom Loopback der Zelle kommt keine Anfrage der Edge.
- `PUBLIC_URL` (`https://<Hauptadresse>`) ist die Adresse für absolute Links in Berichten und Mails; sie folgt automatisch, wenn der Kunde eine eigene Domain verbindet (der Dienst startet dann neu).

## 7. Weitere Punkte aus eurer Antwort

- **Sicherung:** Schnappschüsse und Sicherungen der Umgebung umfassen die ganze Zelle, also `/srv/project/data` (Projekte, Berichte, Screenshots, Benutzer, `server-secret.txt`). Es gibt nichts einzustellen. Wiederherstellen bringt Daten **und** Code zurück.
- **Ressourcen:** die Vorlage verlangt 2 GB RAM, 5 GB Speicher, 2 CPU. Berichte mit Screenshots wachsen; der Betreiber vergrößert die Zelle bei Bedarf.
- **Zeitlimit:** 1800 s je Skript (Höchstwert der Plattform).
- **Skriptgrenzen:** je Skript höchstens 64 KiB (eure sind unter 7 KiB), POSIX-`sh`, Geheimnisse werden in der Ausgabe durch `***` ersetzt (auch Base64-, URL- und Hex-Formen).
- **Version:** der Kunde wählt `REPO_REF` nicht (versteckte Eingabe mit Betreiber-Vorgabe). Eine neue Version der Anwendung bedeutet eine **neue Version des Store-Eintrags** mit neuem `REPO_REF` (Tag); Kunden sehen dann „Update verfügbar“ und aktualisieren mit `update.sh`.
- **Löschen:** Wird der Vorlagendienst gelöscht, läuft `uninstall.sh`, und der Dienst `<name>-app` wird mit gelöscht (er hätte ohne den Code keinen Zweck mehr). `/srv/project/data` und `.env` bleiben, bis die Umgebung gelöscht wird.

## So bringt der Betreiber die Vorlage auf den Server

1. Store-Katalog → **Vorlage importieren** → `wwwanalyzer.opennexus-store.json` (oder Konsole: `bin/console nexus:store:import wwwanalyzer.opennexus-store.json --create`). Es entsteht ein **Entwurf**.
2. **Testlauf** im Store-Editor mit einem Token (der Testlauf läuft in einer Wegwerf-Kopie der Zelle ohne offenes Netz und ohne laufenden Dienst; der Dienst-Gesundheitstest entfällt dort).
3. **Veröffentlichen**, Sichtbarkeit wählen.
4. Kunde oder Betreiber: *Store → WWWAnalyzer → Installieren*. Eingaben: `GITHUB_TOKEN` (fine-grained, nur `PROXCLOUT/WWWAnalyzer`, Contents: Read-only), `WWWA_ADMIN_PASSWORD`, optional die API-Schlüssel und SMTP.
5. Für Mail-Alarme: `<smtp-host>:587` als Netzfreigabe der Umgebung eintragen. Für Monitore auf andere Ports: das jeweilige `host:port`.

## Noch zu prüfen auf dem echten Host

- Debian-Paketinstallation und Node-22-Tarball in der Zelle (Dauer, Netz). **Risiko:** nexusd beendet jede Operation nach 140 s; die Vorbereitung (apt mit 18 Paketen, Node-Archiv) läuft vor dem Start des Skripts **innerhalb** dieser Operation. Dauert sie beim ersten Mal länger, bricht der Schritt ab; der erneute Versuch macht dort weiter (Markierungen), aber ein mitten im Lauf abgebrochenes `apt` kann Nacharbeit brauchen (`dpkg --configure -a`). Dasselbe Risiko haben schon die PHP-Erweiterungen; Chromium-Start mit den 18 Paketen (reicht die Liste, oder fehlt eine abhängige Bibliothek?).
- Start der Einheit mit `sh /srv/project/app/opennexus/start.sh` unter `ProtectSystem=full` und `PrivateTmp`: schreibt die App oder Chromium irgendwo außerhalb von `/srv/project` und `/tmp`?
- Speicherbedarf bei einem Scan mit 20 Seiten in 2 GB.
- Wie `TRUST_PROXY=1` in der App wirkt (Client-Adresse, `Secure`-Cookies) und ob `X-Forwarded-Proto` ankommt.
- Zeit bis `/api/health` nach dem Start (60 Sekunden bis zur ersten Antwort, danach 15 Sekunden Beobachtung).
