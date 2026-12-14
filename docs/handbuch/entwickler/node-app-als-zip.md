# Node-App als ZIP hochladen

Wie Sie eine fertig gebaute Node.js-App als ZIP hochladen, starten lassen und später durch eine neue Version ersetzen, ohne Git und ohne Build auf dem Server.

> Stand: verfügbar (Entwicklungsstand), Mock-getestet. Auf einem echten Host sind Entpacken, Node-Download und WebSocket durch beide Edge-Stufen noch nicht gemessen (siehe „Was noch nicht gemessen ist“).

## Worum geht es?

Sie bauen Ihre App bei sich (`npm run build`), packen das Ergebnis in ein ZIP und laden es im Panel hoch. Das System entpackt es **sicher**, wählt den Startbefehl, vergibt eine **Adresse** und hält genau **einen** Prozess dauerhaft am Laufen. Eine neue Version laden Sie genauso hoch; sie startet neben der alten und ersetzt sie erst, wenn die Gesundheitsprüfung besteht.

Beispiel: ein Spiel mit einem Node-Prozess, der HTTP und Socket.IO auf einem Anschluss ausliefert.

## Schritt für Schritt

1. Bauen Sie die App lokal und prüfen Sie, dass `node apps/server/dist/server.mjs` (oder Ihr Startbefehl) dort läuft.
2. Packen Sie den Ordner mit der App in ein ZIP (oder `.tar.gz`). Es darf **einen** Oberordner haben; er wird beim Entpacken entfernt.
3. Öffnen Sie **Neuer Service** und wählen Sie **ZIP hochladen**.
4. Ziehen Sie das ZIP in das Feld. Wählen Sie die Node-Version (22 ist empfohlen) und den Anschluss, auf dem Ihre App lauscht. Den Startbefehl dürfen Sie leer lassen.
5. Klicken Sie **Anlegen**. Das System richtet den Service ein und vergibt sofort eine Adresse.
6. Das ZIP wird hochgeladen und geprüft. Sie sehen den **erkannten Startbefehl** und können ihn ändern, bevor etwas startet.
7. Klicken Sie **Jetzt starten**. Nach bestandener Prüfung ist die App unter „Erreichbar unter …“ online.
8. Für eine neue Version öffnen Sie den Service, Reiter **Deployments**, und laden unter **Neue Version hochladen** das nächste ZIP hoch. Zurück geht es über die Liste darunter (Rollback).

## Checkliste für Entwickler

- [ ] **Fertig gebaut.** Der Server baut nichts. Legen Sie die gebauten Dateien ins ZIP.
- [ ] **Ein Prozess, ein Anschluss.** HTTP und WebSocket (Socket.IO) laufen auf demselben Anschluss.
- [ ] **`PORT` aus der Umgebung lesen**, nie fest eintragen: `process.env.PORT`.
- [ ] **`TRUST_PROXY=1` beachten.** Das TLS endet am Rand des Systems, Ihre App sieht HTTP. Mit `TRUST_PROXY=1` vertraut sie dem vorgeschalteten Proxy (Express: `app.set('trust proxy', 1)`), damit `https`, Client-IP und `Secure`-Cookies stimmen.
- [ ] **`PUBLIC_URL` für absolute Links** (CORS-Ursprung, Socket.IO-`cors.origin`, E-Mail-Links) verwenden. Der Wert wird nie fest einkompiliert.
- [ ] **Startbefehl:** nur `node`, `npm` oder `npx` mit einfachen Argumenten und einem Pfad **im ZIP** (`node apps/server/dist/server.mjs`). Keine Shell-Zeichen (`;`, `|`, `&`, `$`).
- [ ] **Node-Version:** 20, 22 oder 24. `engines.node` in der `package.json` wird gelesen und als Hinweis gezeigt.
- [ ] **Abhängigkeiten:** Steht keine `dependencies` in der `package.json`, wird nichts installiert (ein einzelnes gebündeltes `server.mjs` braucht keine). Sonst läuft `npm ci --ignore-scripts` (ohne Installationsskripte; `package-lock.json` empfohlen).
- [ ] **Speicher:** ca. 200 MB RAM sind für ein einzelnes Spiel realistisch. Stellen Sie sie im Tarif bereit; bei Überschreitung beendet der Kernel den Prozess und er wird neu gestartet.
- [ ] **Gesundheitspfad:** ein Pfad, der mit `2xx`/`3xx` antwortet (Standard `/`).
- [ ] **Schreiben nur in Ihr Datenverzeichnis.** Das Release-Verzeichnis ist nach dem Entpacken nicht beschreibbar. Dauerhafte Daten gehören nach `/srv/project/data`.
- [ ] **Keine Links im ZIP.** Symbolische und harte Verknüpfungen, Geräte- und setuid-Dateien sowie Pfade mit `..` oder absolute Pfade lehnt das System ab.

## Wie der Startbefehl erkannt wird

Lassen Sie das Feld leer, sucht das System in dieser Reihenfolge:

1. `scripts.start` in der `package.json` ergibt `npm start`.
2. `main` (oder `exports` als Text) zeigt auf eine vorhandene `.js`, `.mjs` oder `.cjs`-Datei: `node <Datei>`.
3. Eine bekannte Datei (`server`, `index`, `main`, `app`; `.mjs` vor `.js`) in der Wurzel, dann in `dist/`, `build/`, `apps/server/dist/`, `server/dist/`, `packages/server/dist/`.
4. Genau eine Datei `dist/server.mjs|js|cjs` irgendwo (bis Tiefe 4, ohne `node_modules`).
5. Sonst eine klare Meldung mit den gefundenen Kandidaten. Tragen Sie den Befehl dann selbst ein.

Das Ergebnis sehen Sie **vor** dem Start und können es überschreiben. Ein geänderter Befehl wird für diese und künftige Versionen im Service gespeichert.

## Adresse und Variablen, die das System setzt

Das System vergibt beim Anlegen eine temporäre Adresse `<zufall>.<Server-Domain>` und leitet sie mit WebSocket zu Ihrem Anschluss. Ist für die Installation **keine Server-Domain** eingerichtet, sagt Ihnen das der Assistent; verbinden Sie dann eine Ihrer Domains unter **Domains** mit der App.

Diese drei Variablen setzt das System selbst. Sie erscheinen im Panel nur lesend und können **nicht überschrieben** werden (Fehler `env.platform_managed`):

| Variable | Wert |
|---|---|
| `PORT` | der Anschluss, den Sie eingestellt haben |
| `PUBLIC_URL` | `https://<Hauptadresse des Services>` |
| `TRUST_PROXY` | `1` |

Machen Sie später **Ihre eigene Domain zur Hauptadresse**, folgt `PUBLIC_URL` und die App wird mit der neuen Umgebung neu gestartet. Alle anderen Variablen tragen Sie selbst ein (siehe [Umgebungsvariablen und Secrets](umgebungsvariablen-und-secrets.md)).

## Grenzen und Sicherheit

- Archiv höchstens 200 MiB (einstellbar durch den Betreiber), entpackt höchstens 1 GiB oder die Hälfte der Platte des Tarifs, höchstens 20 000 Dateien. Übertrifft es das Verhältnis eines Zip-Bombe-Verdachts, wird es abgelehnt.
- Das Entpacken passiert in der Zelle, als eigener unprivilegierter Benutzer. Vorher wird die Dateiliste geprüft, nachher der Baum noch einmal.
- Genau **eine** Instanz pro Service. Fällt der Prozess aus, startet ihn systemd nach 2 Sekunden neu (`Restart=on-failure`). Er läuft dauerhaft, auch nach einem Neustart der Zelle.
- Es werden die drei neuesten Releases aufbewahrt. Schlägt die Prüfung einer neuen Version fehl, bleibt die alte aktiv und die neue wird entfernt.

## Was noch nicht gemessen ist

Mock-getestet, aber auf einem echten Host offen: Verhalten von `unzip`/`tar` unter Debian 13, Download und Prüfung von Node 22/24, tatsächlicher RAM-Bedarf, WebSocket (HTTP/1.1 und HTTP/2) durch beide Caddy-Stufen und die an der App ankommenden `X-Forwarded-*`-Header, Dauer eines 200-MiB-Uploads über das Relay.

## Siehe auch

- [Services deployen](services-deployen.md)
- [Umgebungsvariablen und Secrets](umgebungsvariablen-und-secrets.md)
- [Domain verbinden](../kunden/domain-verbinden.md)
- [Temporäre Adresse ausstellen](../kunden/temporaere-adresse.md)
