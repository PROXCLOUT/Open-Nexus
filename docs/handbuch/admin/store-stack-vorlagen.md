# Store-Vorlagen mit Stack

Wie eine Vorlage im Store die Datenbank und die Website selbst anlegt und verknüpft, wie Sie den Stack im Editor einstellen und was bei einem Fehlschlag passiert.

> Stand: simuliert getestet (Fake-Backend, Incus-Mock). Auf dem echten Host ist KIWI als erste Vorlage mit Stack noch nicht installiert worden. Entscheidung: [ADR-0018](../../decisions/adr-0018-store-editor-install-scripts.md), Nachtrag „Stack“.

## Worum geht es?

Viele Anwendungen brauchen mehr als ein Skript: eine Datenbank, eine PHP-Website mit dem richtigen Startverzeichnis (oder eine Node.js-App) und die Zugangsdaten dazwischen. Ohne Stack müsste der Kunde das alles von Hand anlegen und die Verbindung abtippen. Mit einem **Stack** erledigt OpenNexus das in einem Zug:

1. Der Kunde wählt die Vorlage, trägt nur seine Angaben ein (zum Beispiel GitHub-Token, Administrator) und sieht **einen Plan** mit jedem Dienst, der angelegt wird.
2. Nach der Bestätigung legt OpenNexus die Datenbank (oder nutzt eine vorhandene passende) und die Website mit temporärer Adresse an.
3. Das Installationsskript läuft mit der fertigen Verbindung, danach die Gesundheitsprüfung. Fortschritt und Fehler stehen je Dienst im Auftrag.

## Stack im Editor einstellen

*Store verwalten → Eintrag → Tab „Stack“* (nur bei Vorlagen). Jedes Feld hat Hinweis, „Was ist das?“ und Beispiel.

| Feld | Bedeutung |
|---|---|
| Website anlegen | PHP-Website mit Startverzeichnis (zum Beispiel `public`), PHP-Version (muss beim Betreiber freigegeben sein) und PHP-Erweiterungen (zum Beispiel `imagick`). |
| App (Node.js) anlegen | Ein Node.js-Dienst statt der PHP-Website (beides zusammen geht nicht): Node-Version 22 oder 24, Startbefehl, Port, Pfad der Gesundheitsprüfung und optional eine Variable für die Adresse. Siehe unten „Vorlage mit Node.js-App“. |
| Systempakete | Kästchen aus der **festen Plattform-Liste** (die Bibliotheken für Chromium). Siehe unten. |
| Variable für die Adresse | Name einer Eingabe der Vorlage (zum Beispiel `APP_URL`). Lässt der Kunde sie leer, trägt OpenNexus die Adresse der neuen Website ein. |
| Datenbank anlegen | Engine (MariaDB oder PostgreSQL), Mindestversion, Version der neuen Datenbank. |
| Variable für die Verbindung | Name der Umgebungsvariable des Skripts (zum Beispiel `DATABASE_URL`). **Darf keine Eingabe der Vorlage sein**: der Kunde tippt sie nie ein. |
| Adressformat | Zum Beispiel `mysql://{user}:{password}@{host}:{port}/{db}?serverVersion={version}-MariaDB&charset=utf8mb4`. Erlaubte Platzhalter: `user`, `password`, `host`, `port`, `db`, `version`; `password` ist Pflicht. Alle Werte werden URL-kodiert eingesetzt. |

Zeitlimit je Skript (`timeoutSeconds`, höchstens 1800) und Netzfreigaben (`egress`) stehen wie gewohnt in den Tabs Skripte und Rechte & Netz. Eingaben, die der Betreiber vorgibt (zum Beispiel die Repository-Adresse), lassen sich mit „Vor dem Kunden verbergen“ ausblenden; der Standardwert gilt.

Ein Stack gehört zur Version: eine Änderung nach der Veröffentlichung erzeugt eine neue Version, wie bei Skripten.

## Was der Kunde sieht und was nicht

- Der Plan nennt jeden Dienst (Namen `<name>-db`, `<name>-web`), die Datenbank-Engine, PHP-Version, Startverzeichnis, Erweiterungen und die temporäre Adresse.
- **Grenzen des Abonnements** (Dienste, Datenbanken) werden schon im Plan geprüft. Ist eine erreicht, steht dort `limit.exceeded`, und es wird nichts angelegt.
- Gibt es in der Umgebung bereits eine passende Datenbank (gleiche Engine, online, ab Mindestversion), kann der Kunde sie wählen. Sie bleibt bei einem Rückbau unberührt.
- Die **Verbindung zur Datenbank** baut OpenNexus bei jedem Skriptlauf selbst aus den gespeicherten Zugangsdaten. Sie wird nie eingegeben, nie angezeigt und in jeder Ausgabe durch `***` ersetzt; sie steht weder im Auftrag noch im Audit-Protokoll.

### Hilfslinks, versteckte Felder, Node.js

- **Hilfslinks:** Im Reiter Eingaben kann jede Eingabe bis zu 5 Links tragen (Beschriftung bis 80 Zeichen, nur `https`), zum Beispiel „Token erzeugen“. Sie erscheinen unter dem Feld und öffnen in einem neuen Tab.
- **Versteckte Felder** (`hidden`, nur mit Standardwert): Kunde und installierender Betreiber sehen weder Feld noch Wert; der Server nimmt immer den gespeicherten Wert, ein gesendeter Wert wird ignoriert.
- **`DATABASE_URL` ist nie ein Eingabefeld.** Die Verbindungszeichenfolge baut OpenNexus aus der Datenbank des Stacks, auch wenn der Kunde eine vorhandene Datenbank wählt. Ältere Vorlagen mit `DATABASE_URL` als Eingabe brauchen eine neue Version mit Stack.
- **Node.js:** Im Reiter Stack (Website) lässt sich Node.js 22 oder 24 für Build-Skripte wählen. Dann `registry.npmjs.org:443` in die Netzfreigaben eintragen. Soll Node.js nicht nur bauen, sondern die Anwendung **ausführen**, nehmen Sie statt der PHP-Website die **Node.js-App** (siehe unten).

## Vorlage mit Node.js-App

Beispiel: [WWWAnalyzer](../../store/wwwanalyzer-rueckmeldung.md) (Datei `components/control-plane/fixtures/store/wwwanalyzer.opennexus-store.json`, über „Vorlage importieren“).

- **Ablauf der Installation:** Datenbank (falls der Stack eine hat) → Vorlagendienst: nexusd bereitet die Zelle vor (Node.js, Systempakete), dann läuft das **Installationsskript** und baut den Code in der Zelle (zum Beispiel nach `/srv/project/app`) → der App-Dienst `<name>-app` mit temporärer Adresse wird gestartet → das **Gesundheits-Skript** läuft. Schlägt etwas fehl, werden alle angelegten Dienste zurückgebaut. **Update:** Update-Skript, **Neustart** des App-Dienstes, Gesundheits-Skript.
- **Startbefehl:** `node <Skript>`, `npm …`, `npx …` oder **genau** `sh /srv/project/<Pfad>.sh` (absolut, endet auf `.sh`, kein weiteres Wort, nie `-c`). Die Datei muss nach dem Installationsskript existieren, sonst bricht der Start mit Dateinamen ab.
- **Port und Umgebung:** `PORT`, `PUBLIC_URL` und `TRUST_PROXY=1` setzt die Plattform und sie gewinnen gegen Dateien der Anwendung (zum Beispiel `.env`). Die **Eingaben** der Vorlage erreichen nur die Skripte, nicht den laufenden Dienst; die Anwendung bekommt sie über das, was das Skript schreibt.
- **Adresse:** Der App-Dienst bekommt die temporäre Adresse; eigene Domains, die der Kunde am Vorlagendienst verbindet, gehen ebenfalls an die App. Löscht der Kunde den Vorlagendienst, wird die App mit gelöscht (sie hätte ohne den Code keinen Zweck).
- **Der Testlauf** startet die App **nicht** (Wegwerf-Kopie ohne Dienst): `install` läuft, `healthcheck` wird übersprungen.
- **Nicht gemessen:** auf einem echten Host nie gelaufen.

## Systempakete (feste Plattform-Liste)

Manche Programme brauchen Systembibliotheken, die ein Skript nicht installieren kann (es läuft ohne `sudo`). Dafür gibt es `systemPackages`: Sie wählen im Reiter Stack Kästchen aus einer **festen, geprüften Liste** (heute die 18 Debian-13-Pakete für Playwright-Chromium: `libnss3 libnspr4 libatk1.0-0t64 libatk-bridge2.0-0t64 libcups2t64 libdrm2 libxkbcommon0 libxcomposite1 libxdamage1 libxfixes3 libxrandr2 libgbm1 libpango-1.0-0 libcairo2 libasound2t64 libatspi2.0-0t64 fonts-liberation fonts-noto-color-emoji`). nexusd installiert sie als root **vor** dem Installations- und dem Update-Skript. Weitere Pakete gibt es nicht per Einstellung: das ist eine geprüfte Änderung an OpenNexus (Liste in `contracts/nexusd-ops.md`, „Vorbereitung der Zelle“). Die Versionen sind die des Debian-Archivs der Zelle, nicht angeheftet. Die Zelle braucht dafür Zugriff auf die Debian-Paketquellen und `nodejs.org:443` (im Standard-Netz offen). **Grenze:** nexusd beendet jede Operation nach 140 s, und die Vorbereitung läuft innerhalb der Operation, die das Skript startet; ein erster Lauf mit vielen Paketen auf langsamer Leitung kann daran scheitern (der Auftrag versucht es erneut, die Pakete werden dort fortgesetzt).

## Netz (Egress) einer Vorlage

- **Standard-Netz** (`default`, so laufen Zellen im Betrieb): ausgehend TCP 80 und 443 zu **jeder öffentlichen Adresse**, DNS, nichts zu privaten Bereichen (`10/8`, `172.16/12`, `192.168/16`, `169.254/16`, `100.64/10`, `127/8`), Port 25 nie. Ein Scanner oder Crawler (WWWAnalyzer) braucht deshalb **keine** Liste und kein Sonderrecht, und er kann das interne Netz des Servers nicht erreichen.
- Was darüber hinausgeht (Uptime-Monitore auf andere TCP-Ports, SMTP auf Port 587), trägt der Betreiber je `host:port` als Freigabe der Umgebung ein. Eine freie Port-Wahl durch den Kunden gibt es nicht.
- Die Liste `egress` im Eintrag zählt dort, wo das Netz auf `strict` steht, zum Beispiel im **Testlauf**; sie ist außerdem die Auskunft an den Betreiber, was die Installation erreicht (GitHub, npm, Playwright-CDN).

## Neue Versionen und Updates (Store-Updates)

Veröffentlichen Sie eine neue Version, sehen die Kunden an jedem betroffenen Service **„Update verfügbar: 1.0.0 → 1.0.1“** (Kundensicht: [Einen Service aus dem Store aktualisieren](../kunden/store-vorlagen-aktualisieren.md)). Sie selbst haben die Übersicht **Store verwalten › Store-Updates**: alle Services mit neuerer Version, mit dem Stand (bereit, Stack geändert, fehlgeschlagen, Nachfolger läuft).

- **Was „Aktualisieren“ tut** (Auftrag `service.store_update`): Schnappschuss der Umgebung (`pre-deploy`), das `update`-Skript **der neuen Version** mit den Eingaben der Installation (versteckte Felder aus den Standardwerten der neuen Version, Geheimnisse im Dialog neu abgefragt und nie gespeichert), dann `healthcheck`. Erst danach trägt der Service die neue Version ein. Die **Änderungshinweise** (Feld „Änderungshinweise“ der Version) erscheinen im Plan.
- **Schlägt es fehl:** die alte Version bleibt eingetragen, das Protokoll und der Schnappschuss stehen am Auftrag und an der Karte des Services („Aus Schnappschuss wiederherstellen“).
- **Rechte und Netzziele:** Wächst beides, verlangt die Bestätigung eine ausdrückliche Zustimmung.
- **Schreiben Sie das `update`-Skript idempotent.** Es läuft in der Zelle des bestehenden Services mit denselben Variablen wie die Installation (plus `DATABASE_URL`/Adresse des Stacks, falls der Stack unverändert ist).
- **Hat sich der Stack zwischen den Versionen geändert** (1.0.0 ohne, 1.0.1 mit MariaDB und PHP-Website) **oder fehlt der neuen Version das `update`-Skript**, geht kein Update an Ort und Stelle. Der Plan sagt es, und der Kunde wird durch eine **geführte Migration** geleitet: die neue Version wird mit allen Stack-Diensten **neben** dem alten Service installiert, der alte bleibt, bis der Kunde ihn löscht. Wollen Sie das vermeiden, geben Sie dem Stack in der neuen Version keine Änderung (gleiche Datenbank, gleiche Website-Einstellungen).

## Wenn etwas fehlschlägt

Scheitert die Kette (zum Beispiel das Klonen mit falschem Token), werden die dabei angelegten Dienste samt automatischer Adresse wieder entfernt, eine vorhandene gewählte Datenbank bleibt bestehen, und eine Store-Gebühr wird freigegeben. Der Kunde kann mit korrigierten Angaben sofort neu beginnen. Ist der Server währenddessen nicht erreichbar, bleibt der Dienst mit Status „Fehler“ sichtbar und lässt sich von Hand löschen.

## Das Protokoll eines Testlaufs lesen

Beim Testlauf (Store verwalten, Reiter „Testlauf“) sehen Sie unter dem Fortschritt das **Protokoll**. Es erscheint, sobald der Auftrag läuft, aktualisiert sich alle paar Sekunden und bleibt auch nach einem Fehlschlag erhalten. Dasselbe Protokoll hängt an jedem Auftrag, der Schritte ausführt (Installation und Update einer Erweiterung, Stack-Installation einer Vorlage); im Auftragsfortschritt öffnet es sich bei einem Fehlschlag von selbst („Protokoll anzeigen“).

- **Schritte in der Reihenfolge:** Sicherung (Schnappschuss), Kopie der Umgebung anlegen, Stack: Datenbank, Stack: Website (PHP-Version, Erweiterungen, Node.js, Startverzeichnis), Netzfreigabe, Skript Installation, Skript Gesundheitsprüfung, Aufräumen. Jeder Schritt zeigt Status (läuft, ok, fehlgeschlagen, übersprungen), Start- und Endzeit und die Dauer.
- **Läuft noch:** Ein Skript meldet seine Ausgabe erst, wenn es beendet ist. Bis dahin steht beim Schritt „läuft … 12.0 s“ mit der vergangenen Zeit; die Ausgabe erscheint, sobald das Skript fertig ist.
- **Scheitert ein Aufruf an den Server (nexusd):** Der Schritt zeigt die Operation (zum Beispiel `workload.deploy`), den Fehlercode (zum Beispiel `op.invalid`) und die Meldung von nexusd im Wortlaut, ohne Geheimnisse. Das ist meist schon die Ursache. Dieselben Angaben stehen als Beleg im Fehlerzustand „Testlauf abgebrochen“ des Auftrags.
- **Skriptausgabe:** Ausgabe und Fehlerausgabe des Skripts getrennt, bis 64 KiB je Strom (der Anfang wird bei Überlänge gekürzt, „Ausgabe gekürzt“). Ein Schritt mit Exit-Code ungleich 0 ist „fehlgeschlagen“, der Testlauf selbst gilt dann als „nicht bestanden“, die Gesundheitsprüfung wird übersprungen. Passwörter und Zugangsdaten stehen als `***` im Protokoll, auch dann, wenn das Skript sie ausgibt.
- **Kopieren und Herunterladen:** „Kopieren“ legt das ganze Protokoll in die Zwischenablage, „Herunterladen“ speichert es als Textdatei (`job-<Nummer>.log`); in der API liefert `GET /jobs/{jobId}/log?format=text` dasselbe. Für den Support genügt diese Datei.
- **Größe und Aufbewahrung:** Höchstens 60 Einträge und rund 384 KiB je Auftrag; wird es mehr, werden zuerst die Ausgaben älterer Schritte gekürzt. Das Protokoll wird mit dem Auftrag aufbewahrt und gelöscht.

## Fertiges Programm statt Skript (Quelle `binary`)

Skripte dürfen keine Hintergrundprozesse hinterlassen. Für ein dauerhaft laufendes, fertig gebautes Programm (zum Beispiel Lodestone Host, ein Rust-Programm zur Minecraft-Verwaltung) gibt es die Quellenart **`binary`**: Der Eintrag hat dann **kein Skript**, sondern beschreibt das Programm:

```json
{ "type": "binary", "url": "https://github.com/.../lodestone_core", "sha256": "<64 Hex-Zeichen>", "archive": "none",
  "entrypoint": "lodestone", "args": [], "port": 16662, "healthPath": "/", "tls": true }
```

- **Sicherheit:** nur `https`-Adressen, die Prüfsumme ist Pflicht. nexusd lädt die Datei **in der Zelle des Kunden** (nie auf dem Server selbst), prüft die SHA-256-Summe, **bevor** etwas entpackt oder ausführbar gemacht wird, und startet das Programm als eigenen Benutzer ohne Shell und ohne Schreibrechte außerhalb seines Datenverzeichnisses (`NEXUS_DATA_DIR`). Bei falscher Prüfsumme bricht die Installation ab, nichts läuft.
- **Eingaben** des Eintrags werden zur Umgebung des Programms (unter ihrem eigenen Namen); Passwort-Eingaben bleiben verschlüsselt gespeichert.
- **Netzfreigabe:** Die Download-Adresse (zum Beispiel `github.com:443`) gehört in die Netzfreigaben des Eintrags; steht die Zelle auf „streng“, muss sie dort stehen.
- **Dienst:** Die Installation legt einen normalen Dienst an, der wie eine App verwaltet wird (Starten, Stoppen, Neustart, Protokolle, Umgebung). Updates des Programms bedeuten eine neue Version des Eintrags und eine Neuinstallation; das Datenverzeichnis bleibt über Bereitstellungen eines Dienstes erhalten. `exclusiveVolume` (Standard `true`) verhindert, dass beim Update ein zweites Exemplar parallel läuft.
- **Kunden-Seite:** Dasselbe geht ohne Store-Eintrag als Dienst „Fertiges Programm“ (App mit Laufzeit `binary`).
- **Grenzen:** Ein Testlauf im Store-Editor gibt es für diese Quellenart nicht (er führt Skripte aus). Die Bereitstellung ist bisher nur gegen Mock-Tests geprüft, **auf echtem Host ungetestet**.

### Programm mit Website: Lodestone und sein Dashboard (Quelle `binary` mit Stack)

Eine Vorlage mit Quelle `binary` darf zusätzlich einen **Stack nur mit Website** haben. Der Vorlagendienst selbst läuft dann als Programm, die Website liefert eine dazugehörige Oberfläche, die gebaut werden muss. Beispiel ist [Lodestone](../../superpowers/specs/store-scripts/lodestone/store-item.json): der Core (fertiges Programm, Port 16662) plus das Dashboard (statischer Next.js-Export, kein Release-Anhang des Projekts).

- **Eine Installation, ein Plan:** Website anlegen (mit eigener Adresse), Skript `install` in der Zelle der Website mit anschließender `healthcheck`, dann das Programm mit seinen öffentlichen Ports. Der Plan nennt jeden Schritt (`plan.stack_website_create`, `plan.stack_address`, `plan.stack_script`, `plan.stack_binary`); bestätigt wird einmal.
- **Regeln beim Anlegen des Eintrags:** `stack.requires` bleibt leer (das Programm bekommt keine Datenbank-Verbindung), und mit einer Stack-Website ist `scripts.install` Pflicht. Skripte ohne Stack-Website sind bei `binary` nicht erlaubt (sie würden nie laufen).
- **Reihenfolge und Fehler:** Das Skript läuft **vor** dem Start des Programms, nur bei der ersten Bereitstellung, nie bei einem Neustart oder erneuten Deployment des Programms. Scheitert es, werden die Website und der Vorlagendienst samt Adresse wieder entfernt, das Programm wird nie gestartet, eine Gebühr wird freigegeben (wie bei jedem Stack).
- **Adressen:** Die Adresse des Vorlagendienstes bleibt der Core (Port der Quelle). Die Website hat ihre eigene automatische Adresse und ist das Dashboard. Im Dashboard wird der Core mit der Adresse des Dienstes, Port 443 und Protokoll https hinzugefügt.
- **Update:** Das Programm wird über eine neue Version des Eintrags und Neuinstallation aktualisiert. Das Skript `update.sh` liegt für das Dashboard bereit, der Store-Update-Ablauf (`service.store_update`) führt es für diese Quellenart **bisher nicht** aus.

**Das Dashboard bauen (Lodestone):** `install.sh` klont den öffentlichen Quelltext flach über https beim Tag `v0.5.1`, **prüft, dass `git rev-parse HEAD` genau dem festgelegten Commit entspricht** (sonst Abbruch ohne Bau und ohne Veröffentlichung), führt `npm ci --legacy-peer-deps` aus (die Skripte der Pakete laufen mit, denn `postinstall` ist `patch-package`; die Patches des Projekts gehören zum Build) und `npm run build` (`next build && next export`) mit `NODE_OPTIONS=--max-old-space-size=2560`. Das Ergebnis `out/` wird zusammen mit der Gesundheitsdatei atomar (ein `mv`) zur Dokumentenwurzel der Website. Bauverzeichnis, npm-Zwischenspeicher und Bauprotokoll werden immer entfernt, auch bei Fehlern. Die Ausgabe der Werkzeuge landet in einer Datei, im Auftragsprotokoll stehen nur die letzten 25 Zeilen eines Fehlers. Zwei bewusste Änderungen am Quelltext des Projekts: die Zeile, die im Produktionsbau Google Analytics startet, wird entfernt (kein Aufruf beim Besuch des Dashboards); und `index.php` liefert `index.html` für Pfade ohne eigene Datei (Single-Page-App auf einer PHP-Website, damit ein direkter Aufruf einer Unterseite nicht ins Leere läuft).

- **Node.js:** Der Stack bietet Node.js 22 und 24 (nexusd). Gewählt ist **22**, die Version, die der Upstream-Dockerfile (Node 21) am nächsten hat und die Next 13.2 baut (auf einem echten Host noch nicht bestätigt).
- **Arbeitsspeicher:** Der Build braucht grob 2 bis 3 GB. Website und Programm teilen die Zelle der Umgebung (Mindestgröße des Eintrags 4096 MB, `resources.memoryMB`); bei der Erstinstallation läuft das Programm noch nicht, der Build hat die Zelle für sich. Eine spätere Wiederholung des Builds bei laufenden Minecraft-Servern kann knapp werden.
- **Netzfreigaben:** zusätzlich zu den Download-Zielen des Programms `github.com:443` (Klon), `codeload.github.com:443` (Rückfall) und `registry.npmjs.org:443` (Pakete und die SWC-Binärdatei von Next). Schriftarten kommen aus dem Paket (`@next/font/local`), die Telemetrie von Next ist abgeschaltet (`NEXT_TELEMETRY_DISABLED=1`).
- **Stand:** simuliert getestet (PHPUnit `BinaryStackTest`); der Bau selbst (`npm ci`, `next build` mit Node 22, Speicherbedarf, Laufzeit) und der SPA-Rückfall über `index.php` sind **auf echtem Host ungetestet**.

## Grenzen

- Das **Update-Skript** läuft beim Aktualisieren eines Services (siehe unten), das **Deinstallationsskript** beim Löschen eines Services; ein fehlschlagendes Deinstallationsskript hält das Löschen nie auf.
- Eine Datenbank je Stack (bei Quelle `binary` keine). Der Vorlagendienst selbst zählt als Dienst auf dem Limit.
- Löscht der Kunde den Vorlagendienst später, bleiben Website und Datenbank als eigene Dienste bestehen.
- PHP-Erweiterungen außerhalb der Grundausstattung (zum Beispiel `imagick`) werden beim Bereitstellen der Website als Debian-Pakete installiert; die Zelle braucht dafür Zugriff auf die Paketquellen.

## Beispiel: KIWI

Der Eintrag liegt als Entwurf bereit: `docs/superpowers/specs/store-scripts/kiwi/` (`store-item.json`, die vier Skripte, `seed.sh`). Vor dem Anlegen die Repository-Adresse eintragen, dann im Panel prüfen, einen Testlauf machen und veröffentlichen. Hinweise an das KIWI-Team: [kiwi-entwickler-anleitung.md](../../store/kiwi-entwickler-anleitung.md), Abschnitt 8.
