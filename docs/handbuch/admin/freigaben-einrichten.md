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

2. **Hostname im Cloudflare-Tunnel anlegen.** Zero Trust, Netzwerke, Tunnels, Ihr Tunnel, Public Hostname hinzufügen: Hostname `approve.<domain>`, Dienst `HTTP`, URL `http://127.0.0.1:18730`. Der Tunnel muss auf demselben Server laufen wie nexusd.

   Wichtig: Der Port muss im Bereich **18000-18999** liegen (die Host-Firewall lässt cloudflared nur dort auf Loopback zu; sonst: `dial tcp 127.0.0.1:…: i/o timeout`). Nehmen Sie `127.0.0.1`, nicht `localhost` (das wird zu `::1` aufgelöst). Der Public Hostname `approve.<domain>` muss in der Liste **über** einem Wildcard-Eintrag `*.<domain>` stehen, sonst fängt dieser die Anfragen ab.

   > Die Seite ist nur so vertrauenswürdig wie ihr Weg zum Browser. Wenn Sie dem Cloudflare-Konto nicht allein vertrauen, liefern Sie die Seite direkt mit TLS aus (`--approval-tls-cert` und `--approval-tls-key`) statt über den Tunnel.

3. **Verwaltung auf die Seite zeigen lassen.** In der Umgebung der Control Plane (`panel.env`) setzen und die Control Plane neu starten:

   ```sh
   NEXUSD_APPROVAL_URL=https://approve.<domain>
   ```

4. **Genehmiger-Passkey registrieren.** Öffnen Sie `https://approve.<domain>/approve#register` im Browser, auf dem Ihr Passkey (Handy, Sicherheitsschlüssel, Passwortmanager) liegt, und wählen Sie „Passkey erzeugen“. Die Seite gibt einen Schlüssel und den Befehl aus. Speichern Sie den Schlüssel als `key.pem` und führen Sie den ausgegebenen Befehl **auf dem Server** aus:

   ```sh
   sudo nexusd approver add --name "NAME" --credential-id <ID> --public-key key.pem \
     --rp-id approve.<domain> --origin https://approve.<domain> --login-origin https://panel.<domain>
   ```

   Eingetragen wird der Genehmiger **nur** durch diesen Befehl auf der Konsole, nie über die Oberfläche. Ein Passkey, der auf der Anmelde-Herkunft liegt, wird abgelehnt.

5. **Prüfen.** Legen Sie eine Wegwerf-Umgebung an, wählen Sie „Endgültig löschen“ und bestätigen Sie. Es öffnet sich ein kleines Fenster mit `approve.<domain>`; nach der Passkey-Abfrage schließt es sich und die Aktion läuft.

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
| Seite nicht erreichbar | Tunnel oder `--approval-listen` falsch. | `curl -s http://127.0.0.1:18730/approve/info` auf dem Server; er muss JSON liefern. Timeout im Tunnel: Port außerhalb 18000-18999, `localhost` statt `127.0.0.1`, oder Wildcard über dem Eintrag. |

## Siehe auch

- [Sicherheit, zweite Signatur](sicherheit.md)
- [Endgültig löschen](endgueltig-loeschen.md)
- [Installation und Ersteinrichtung](installation-und-ersteinrichtung.md)
