# Freigaben einrichten

Wie Sie die Freigabeseite (zweite Signatur) auf einem Server einrichten, einen eigenen Genehmiger-Passkey registrieren und danach unwiderrufliche Aktionen mit einem Klick freigeben.

> Stand: umgesetzt (Entwicklungsstand 2026-11-28), mit Fake-Backend und Browser-Tests geprüft. Auf einem echten Host noch nicht abgenommen.

## Worum es geht

Unwiderrufliche Aktionen (Zelle, Schnappschuss oder Server endgültig löschen, Postfachdaten sofort löschen, Vertrauensschlüssel ändern) verlangen eine **zweite Signatur**. Sie wird auf einer eigenen Seite gegeben, die **nexusd selbst** ausliefert, unter einem **eigenen Hostnamen** (`approve.<domain>`). Die Verwaltungsoberfläche (`panel.<domain>`) kann diese Seite weder verändern noch den Passkey nutzen: Der Genehmiger-Passkey ist ein **eigener Passkey**, nicht der Passkey, mit dem Sie sich anmelden.

Die Seite zeigt Aktion, Ziel (bei mehreren Zellen die ganze Liste), Server und Ablauf. Ein Klick auf „Mit Passkey genehmigen“ signiert genau das. Das Ergebnis geht **von selbst** zurück in die Verwaltungsoberfläche; sie führt die Aktion sofort aus. Für mehrere Zellen eines Servers (zum Beispiel ein Projekt mit drei Umgebungen) genügt **eine** Unterschrift.

## Einrichten (einmal je Server)

Sie brauchen: root auf dem Server, die Domain `<domain>` mit Cloudflare als DNS, die laufende Verwaltung unter `panel.<domain>`.

1. **nexusd mit Freigabeseite starten.** In der Einheit von nexusd (`/etc/systemd/system/nexusd.service`, oder wie `host-setup.sh` sie angelegt hat) diese Optionen ergänzen. `--login-origin` ist die Herkunft der Verwaltung und muss schon gesetzt sein:

   ```sh
   --login-origin https://panel.<domain> \
   --approval-listen 127.0.0.1:18730 \
   --approval-origin https://approve.<domain>
   ```

   Danach `sudo systemctl daemon-reload && sudo systemctl restart nexusd`. nexusd startet nicht, wenn `--approval-origin` gleich oder verwandt mit der Anmelde-Herkunft ist (zum Beispiel `approve.panel.<domain>` unter `panel.<domain>`): nehmen Sie einen **eigenen** Hostnamen.

2. **Erreichbar machen.** *Direktbetrieb (Standard):* nexusd liefert die Seite selbst mit TLS aus (`--approval-listen 0.0.0.0:18730 --approval-tls-cert … --approval-tls-key …`), DNS-Eintrag `approve.<domain>` auf die Server-IP, Port in der Anbieter-Firewall **nur für Ihre Admin-Adressen** öffnen ([Hetzner-Runbook](../../betrieb/hetzner.md), Abschnitt 5 und 7). *Nur im Tunnel-Modus:* Hostname im Cloudflare-Tunnel anlegen. Zero Trust, Netzwerke, Tunnels, Ihr Tunnel, Public Hostname hinzufügen: Hostname `approve.<domain>`, Dienst `HTTP`, URL `http://127.0.0.1:18730`. Der Tunnel muss auf demselben Server laufen wie nexusd.

   Wichtig: Der Port muss im Bereich **18000-18999** liegen (die Host-Firewall lässt cloudflared nur dort auf Loopback zu; sonst: `dial tcp 127.0.0.1:…: i/o timeout`). Nehmen Sie `127.0.0.1`, nicht `localhost` (das wird zu `::1` aufgelöst). Der Public Hostname `approve.<domain>` muss in der Liste **über** einem Wildcard-Eintrag `*.<domain>` stehen, sonst fängt dieser die Anfragen ab.

   > Die Seite ist nur so vertrauenswürdig wie ihr Weg zum Browser. Wenn Sie dem Cloudflare-Konto nicht allein vertrauen, liefern Sie die Seite direkt mit TLS aus (`--approval-tls-cert` und `--approval-tls-key`) statt über den Tunnel.

3. **Verwaltung auf die Seite zeigen lassen.** In der Umgebung der Control Plane (`panel.env`) setzen und die Control Plane neu starten:

   ```sh
   NEXUSD_APPROVAL_URL=https://approve.<domain>
   ```

4. **Genehmiger-Passkey registrieren.** Melden Sie sich in der Verwaltung als **Administrator** an und öffnen Sie **Sicherheit › Anmeldung** (Karte „Freigabe-Passkey einrichten“). Bestätigen Sie Ihre Identität erneut; es öffnet sich die Freigabeseite im Registrierungsmodus. Wählen Sie dort „Passkey erzeugen“ (im Browser, auf dem Ihr Passkey liegt: Handy, Sicherheitsschlüssel, Passwortmanager). Die Seite zeigt danach den **fertigen Befehl für genau diesen Server** (mit dem echten Pfad von nexusd, der Genehmiger-Datei und dem Zustandsordner), eine Schaltfläche „Kopieren“ und den öffentlichen Schlüssel mit „Als Datei speichern“. Speichern Sie den Schlüssel als `approver-key.pem` (die Schaltfläche schlägt genau diesen Namen vor) und führen Sie den Befehl **auf dem Server** aus. Der Befehl nennt einen **absoluten Pfad** (`--public-key /home/<benutzer>/approver-key.pem`): ersetzen Sie `<benutzer>` durch Ihren Benutzernamen bzw. passen Sie den Pfad an, falls Sie die Datei woanders gespeichert haben (ein relativer Pfad wie `./approver-key.pem` führt unter `sudo` zu „open ./approver-key.pem: no such file“). Er sieht so aus:

   ```sh
   sudo /usr/local/libexec/opennexus/nexusd approver add --name "<Ihre E-Mail>" --credential-id <ID> \
     --public-key /home/<benutzer>/approver-key.pem --rp-id approve.<domain> --origin https://approve.<domain> \
     --login-origin https://panel.<domain> --approvers <Pfad der Genehmiger-Datei> --state-dir <Zustandsordner>
   ```

   Eingetragen wird der Genehmiger **nur** durch diesen Befehl auf der Konsole, nie über die Oberfläche. Ein Passkey, der auf der Anmelde-Herkunft liegt, wird abgelehnt.

5. **Prüfen.** Legen Sie eine Wegwerf-Umgebung an, wählen Sie „Endgültig löschen“ und bestätigen Sie. Es öffnet sich ein kleines Fenster mit `approve.<domain>`; nach der Passkey-Abfrage schließt es sich und die Aktion läuft.

## Wer die Seite öffnen kann

Die Freigabeseite funktioniert **nur**, wenn sie aus der Verwaltung geöffnet wird, von einem angemeldeten Benutzer mit dem passenden Recht (Administrator beziehungsweise das Recht der Aktion, die freigegeben wird). Wer die Adresse `https://approve.<domain>/approve` einfach im Browser aufruft, sieht nur den Hinweis „Diese Seite ist nur über das Panel erreichbar (als Administrator angemeldet)“. Es wird weder eine Unterschrift noch eine Registrierung angeboten, und nexusd gibt ohne Berechtigung keine Daten heraus.

So geht das: Die Verwaltung stellt beim Öffnen ein **Zugangsticket** aus. Es gilt höchstens 5 Minuten, genau **einmal**, nur für diese eine Aktion (Aktion, Ziel, Nonce und Ablauf sind darin eingetragen) beziehungsweise für die Registrierung, und ist mit dem Schlüssel der Verwaltung unterschrieben, dem nexusd ohnehin vertraut. Es steht im Teil der Adresse nach dem `#`; den bekommt weder Cloudflare noch ein Server zu sehen, er wandert nicht in Protokolle. nexusd prüft das Ticket selbst (Unterschrift, Ablauf, Einmaligkeit, Übereinstimmung mit der Anfrage). Folgen: Laden Sie die Seite nach dem ersten Öffnen neu, oder öffnen Sie dieselbe Adresse noch einmal, ist das Ticket verbraucht; starten Sie dann die Aktion in der Verwaltung neu. Zu viele Fehlversuche (zehn pro Minute von einer Adresse) werden gebremst.

### Zusätzlicher Schutz: Cloudflare Access (empfohlen, optional)

Zusätzlich können Sie den Hostnamen `approve.<domain>` hinter **Cloudflare Access** stellen: Zero Trust, Zugriff, Anwendungen, „Selbst gehostet“, Domain `approve.<domain>`, Richtlinie „Zulassen“ nur für die E-Mail-Adresse(n) der Administratoren (Anmeldung per Einmal-PIN oder Ihr Identitätsanbieter). Dann erreicht auch niemand sonst die Seite selbst, und das Zugangsticket ist die zweite Schicht dahinter. Hinweis: Der Browser des Administrators meldet sich dann einmal zusätzlich bei Cloudflare an; das Zugangsticket bleibt unverändert nötig, weil nexusd Cloudflare nicht vertraut.

## So läuft eine Freigabe

1. Sie starten die Aktion in der Verwaltung und bestätigen den Plan.
2. Die Verwaltung öffnet die Freigabeseite in einem kleinen Fenster. Prüfen Sie dort **Aktion, Ziel und Server**.
3. „Mit Passkey genehmigen“, PIN oder Fingerabdruck. Die Seite schickt das Ergebnis an die Verwaltung und meldet „an die Verwaltungsoberfläche übergeben“. Sie darf nur an die Herkunft schicken, die nexusd als Anmelde-Herkunft kennt (`--login-origin`); die Verwaltung nimmt es nur von `approve.<domain>` an.
4. Die Aktion startet. nexusd prüft die Signatur selbst.

Wer sich **ohne Anmelde-Passkey** (nur mit Passwort) anmeldet, kann trotzdem freigeben: Das Passwort wird nicht noch einmal abgefragt, wenn die Freigabe für genau diese Aktion mitkommt.

## Wenn etwas nicht klappt

| Was Sie sehen | Ursache | Abhilfe |
| --- | --- | --- |
| Kein Fenster geöffnet, Hinweis „vom Browser blockiert“ | Der Browser blockiert Pop-ups. | Auf „Freigabeseite öffnen“ klicken; oder Pop-ups für die Verwaltung erlauben. |
| Die Seite meldet „Genehmigt“ und zeigt einen Text, die Verwaltung wartet weiter | Die automatische Übergabe war nicht möglich (zum Beispiel anderes Browserfenster, nexusd kennt `--login-origin` nicht). | Den Text kopieren und in der Verwaltung ins Feld „Text der Freigabeseite“ einfügen. Das geht immer. |
| „Auf diesem Server ist kein Genehmiger … eingetragen“ | Schritt 4 fehlt oder gehört zu einer anderen Herkunft. | `sudo nexusd approver list`, Schritt 4 wiederholen. |
| „Die Anfrage ist abgelaufen“ | Freigaben gelten nur wenige Minuten. | In der Verwaltung neu starten. |
| „Diese Seite ist nur über das Panel erreichbar …“ | Die Adresse wurde direkt aufgerufen, das Ticket fehlt, ist abgelaufen oder schon verbraucht, oder der Benutzer hat das Recht nicht. | Die Aktion beziehungsweise „Freigabe-Passkey einrichten“ in der Verwaltung als Administrator neu starten. |
| Seite nicht erreichbar | Tunnel oder `--approval-listen` falsch. | `curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:18730/approve` auf dem Server; er muss `200` liefern (`/approve/info` antwortet ohne Ticket absichtlich mit `403`). Timeout im Tunnel: Port außerhalb 18000-18999, `localhost` statt `127.0.0.1`, oder Wildcard über dem Eintrag. |

## Siehe auch

- [Sicherheit, zweite Signatur](sicherheit.md)
- [Endgültig löschen](endgueltig-loeschen.md)
- [Installation und Ersteinrichtung](installation-und-ersteinrichtung.md)
