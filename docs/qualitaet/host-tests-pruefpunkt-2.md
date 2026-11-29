# Host-Tests Prüfpunkt 2: Absenderbindung (T-30) und SSH-Gateway (T-35)

Diese Tests laufen **auf der Test-VM bzw. dem echten Host**, nicht im Code-Test. Sie sind die Bedingung dafür, dass Webmail eingeschaltet und Mail für Kunden freigegeben werden darf (Entscheidungen des Betreibers vom 2026-11-29, [Risikoliste](../security/risikoliste.md) R-05, R-14, R-15). Quelle: [Prüfbericht Prüfpunkt 2](../security/reviews/2026-11-29-pruefpunkt-2.md), ST-05 und ST-15. Ergebnis jeweils mit Datum und Befund unten in einem Abnahmeprotokoll (`docs/qualitaet/host-e2e-<datum>.md`) festhalten.

**Vorbereitung (einmal):**

1. Neues nexusd einspielen: `make nexusd-install` (zeigt den `sudo`-Befehl; `NEXUSD_INSTALL=1` führt ihn aus). Danach `sudo opennexus status` muss grün sein.
2. Die Konfiguration muss neu geschrieben werden, sonst gilt noch die alte: Für Mail ändert man in der Oberfläche eine beliebige Einstellung einer Mail-Domain (oder `mail.domain.set` per Abgleich der Control Plane); für das SSH-Gateway genügt ein Speichern eines SSH-Benutzers. Die Zellen-Firewall (T-35) schreibt nexusd bei jeder Zellenänderung neu.
3. Webmail bleibt **aus**, bis T-30 vollständig bestanden ist.

---

## T-30 · ST-05 · Absender an die eigene Mail-Domain gebunden

**Ziel:** Ein Postfach darf nur mit Adressen **seiner** Mail-Domain senden, auch nicht im Namen einer Domain eines anderen Kunden desselben Servers (kein fremder DKIM-Stempel).

**Aufbau:** Zwei Kunden mit je einer Mail-Domain und einem Postfach, beide Domains auf demselben Mail-Server (`p-mail`): `kunde-a.example` mit `a@kunde-a.example` und `kunde-b.example` mit `chef@kunde-b.example`. DNS/MX müssen für die Zustellung nicht stimmen; die Zielprüfung genügt (eigene Empfängeradresse bei einem Anbieter, den Sie lesen können, etwa ein Testpostfach).

Von einem Rechner mit `swaks` (oder `openssl s_client -starttls smtp`), im Namen der Host-Adresse `MAIL_HOST` (Name oder Adresse des Servers, Port 587):

1. **Fremde Envelope-Adresse (muss scheitern):**
   ```
   swaks --server MAIL_HOST --port 587 --tls --auth LOGIN \
     --auth-user a@kunde-a.example --auth-password '<Passwort A>' \
     --from chef@kunde-b.example --to <Ihr Testpostfach>
   ```
   Erwartet: Abbruch bei `MAIL FROM` mit `553 5.7.1 … not owned by user a@kunde-a.example` (oder gleichwertig, `Sender address rejected: not owned by user`). **Fehlschlag:** die Nachricht wird angenommen.
2. **Eigene Envelope-Adresse, fremder Kopf-Absender (wird zugestellt, aber ohne fremdes DKIM):**
   ```
   swaks --server MAIL_HOST --port 587 --tls --auth LOGIN \
     --auth-user a@kunde-a.example --auth-password '<Passwort A>' \
     --from a@kunde-a.example --header 'From: chef@kunde-b.example' --to <Ihr Testpostfach>
   ```
   Erwartet: angenommen. In der zugestellten Nachricht (Kopfzeilen ansehen) steht **kein** `DKIM-Signature` mit `d=kunde-b.example`; bei vorhandener Signatur nur `d=kunde-a.example`. **Fehlschlag:** Signatur von `kunde-b.example`.
3. **Port 465 (smtps) genauso wie Schritt 1:** `swaks --server MAIL_HOST --port 465 --tlsc …` mit der fremden Adresse: erwartet `553`.
4. **Webmail darf noch aus sein.** Erst wenn Schritte 1 bis 3 bestanden sind, Webmail testweise einschalten (Einstellungen › Mail › Webmail) und prüfen: Im Webmail unter Einstellungen › Identitäten lässt sich die **Adresse** der Identität nicht ändern (nur der Name) und eine neue Identität mit fremder Adresse ist nicht möglich. Über das Webmail eine Nachricht an das Testpostfach senden: kommt an, Absender = eigenes Postfach.
5. **Normalbetrieb (muss funktionieren):** Senden von `a@kunde-a.example` mit einem **Alias** derselben Domain als Absender, mit `+tag`, Weiterleitung und Abwesenheitsnotiz: alle drei kommen an. Das Versandlimit je Postfach greift (viele Nachrichten schnell: Ablehnung nach dem Limit).
6. **Loopback des Webmail:** In `p-mail`: `incus exec p-mail -- sh -c 'echo QUIT | nc 127.0.0.1 10587'` antwortet, aber eine Zustellung über diesen Port ohne Anmeldung wird von Roundcube nur mit der festen Identität des angemeldeten Postfachs erzeugt (siehe 4). Ein direktes `MAIL FROM:<x@kunde-b.example>` auf `127.0.0.1:10587` aus `p-mail` ist ein **bekanntes Restrisiko** (R-14: Prozess, nicht Benutzer); vermerken, nicht als Fehlschlag werten.

**Bestanden**, wenn 1, 2 und 3 wie erwartet und 5 funktioniert. Erst dann Mail für Kunden freigeben; **Webmail erst danach** und nach der Abwägung zu R-14 (Roundcube patchen, Roundcube-Version im Bericht notieren).

---

## T-35 · ST-10/ST-15 · SSH-Gateway: Ports nach `p-ssh` begrenzt

**Ziel:** `p-ssh` erreicht Projektzellen nur auf TCP 22; die Tastenkürzel des inneren SSH-Clients wirken nicht; Weiterleitungen sind ohne Wirkung.

**Aufbau:** Ein Kunde mit SSH-Benutzer **mit** Shell (`shell: true`) auf einer Umgebung A, eine zweite Umgebung B (anderer Kunde) mit einem Dienst auf Port 80 (die Standardseite genügt).

1. **Regelwerk ansehen:** `sudo nft list chain inet opennexus forward`. Erwartet je eine Zeile für die Edge **ohne** Portangabe und genau diese für das Gateway:
   ```
   ip saddr <p-edge> ip daddr 10.77.0.0/24 accept
   ip saddr <p-ssh>  ip daddr 10.77.0.0/24 tcp dport 22 accept
   ```
   (Subnetz und Adressen wie in `incus list`; `p-ssh` ist `.5`, `p-edge` `.2`.) **Fehlschlag:** eine Zeile für `p-ssh` ohne `tcp dport 22`.
2. **Tastenkürzel:** Als SSH-Kunde einloggen (`ssh <user>@<host>`), dann in der Sitzung am Zeilenanfang `~?` und `~C` tippen. Erwartet: keine Hilfe, keine Befehlszeile des Clients; die Zeichen erscheinen als Text.
3. **Weiterleitung versuchen:** In der eigenen Zelle als root den sshd durch einen mit `AllowTcpForwarding yes` ersetzen (`/etc/ssh/sshd_config` anpassen, neu starten). Dann vom Kundenrechner: `ssh -L 8080:127.0.0.1:80 <user>@<host>`. Erwartet: keine Weiterleitung (Zugriff auf `localhost:8080` scheitert; das Gateway lässt Weiterleitungen nicht zu).
4. **Ports aus `p-ssh`:** `incus exec p-ssh -- bash -c 'timeout 3 bash -c "</dev/tcp/<IP von B>/80" && echo OFFEN || echo ZU'`. Erwartet: **ZU**. Gegenprobe: dasselbe auf Port 22 der Zelle A (`<IP von A>/22`): **OFFEN**. Die Gegenprobe zeigt, dass der Dienst selbst nicht gebrochen ist.
5. **Der Dienst funktioniert:** SFTP und Shell des Kunden funktionieren weiter (`sftp <user>@<host>`, `ssh <user>@<host> true`); die Edge erreicht weiter alle Dienste (die Website von Umgebung B ist im Browser erreichbar).
6. **Neustart-Festigkeit:** `sudo systemctl restart opennexus-cell-firewall` und erneut 1 und 4. Das gespeicherte Regelwerk (`/var/lib/opennexus/nexusd/nft-opennexus.nft`) muss dieselben Zeilen enthalten.

**Bestanden**, wenn 1, 2, 3, 4 und 5 wie erwartet. Nicht bestanden: Eintrag in die Risikoliste (R-15) und `p-ssh` für Kunden mit Shell-Zugang gesperrt lassen.

**Spätere Option:** `sshpiperd` (der Gateway-Schlüssel liegt dann nie in Reichweite eines Kundenkontos); vor dem ersten nicht vertrauten Kunden mit Shell-Zugang (R-15).

---

## Eintragen

Je Test: Datum, Version von nexusd (`nexusd version`), Roundcube-Version (T-30), Ergebnis, Abweichung. Ein Test gilt erst als bestanden, wenn der Eintrag im Protokoll steht; die Entscheidung „Webmail einschalten“ trifft danach ein Mensch.
