# ADR-0023: SSH/SFTP-Gateway als Reverse-Proxy — Anmeldung in `p-ssh`, Sitzung im sshd der Projektzelle

| | |
|---|---|
| Status | angenommen; **auf einem echten Host nicht erprobt** (Mock- und Fake-getestet), siehe „Folgen“ |
| Datum | 2026-11-25 |
| Konfidenz | `[Wahrscheinlich]` (Aufbau und Trennung stehen; das Verhalten von `ForceCommand` bei Subsystemen, `libnss-extrausers` mit PAM und der sshd-Start in der Zelle beweist erst der echte Host) |
| Baut auf | [ADR-0002](adr-0002-cell-per-project.md) (eine Zelle je Projekt), [ADR-0010](adr-0010-project-layer-fortress.md) (Festung: Zellen getrennt, Plattformzellen dürfen hinein), [ADR-0014](adr-0014-hosting-stack-dev-host.md) (Hosting-Software nur in Zellen) |
| Verträge | [nexusd-ops.md](../../contracts/nexusd-ops.md) (Abschnitt „SSH-Gateway“, `ssh.user.set`, `ssh.user.delete`, `ssh.gateway.set`) |

## Kontext

Der erste Entwurf des Gateways war ein Gerüst: `p-ssh` sollte pro Kunde ein `ChrootDirectory` auf die Dateien der Projektzelle bekommen. Der Host-Test vom 2026-11-25 ([host-e2e-2026-11-25.md](../qualitaet/host-e2e-2026-11-25.md)) zeigte: `ssh.user.set` gelingt, sshd lauscht auf `10.77.0.5:2222`, die Anmeldung scheitert (`Permission denied (publickey,password)`). Es gab keinen lokalen Benutzer je Anmeldung, kein Neuladen von sshd, keine Auswertung des Passwort-Hashs und keinen Zugriff von `p-ssh` auf die Dateien einer anderen Zelle.

Der naheliegende Ausweg, die Wurzel der Projektzelle in `p-ssh` einzuhängen (Incus-Plattengerät mit ID-Zuordnung, Brücke über die Datei-API), **bricht die Festung**: `p-ssh` bekäme dauerhaft Dateizugriff auf jede Kundenzelle, Besitzer- und Rechtefragen (uid-Zuordnung je Zelle, `security.idmap.isolated`) müssten zwischen zwei Zellen aufgelöst werden, und ein `chroot` ersetzt keinen Benutzerwechsel.

## Entscheidung

### 1. `p-ssh` ist ein SSH-Reverse-Proxy, kein Dateiserver

`p-ssh` **authentifiziert** den Kunden (Schlüssel oder Passwort, je Anmeldung, aus dem Zustand, den nexusd schreibt) und **leitet die Sitzung** an einen sshd **in der Projektzelle** weiter. Shell, SFTP und SCP laufen dort als unprivilegierter Projektbenutzer `project` (uid 1000), genau wie das Web-Terminal. Es gibt **keine** zellübergreifenden Einhängungen und **kein** `chroot`.

```
Kunde ──:2222──► Host (DNAT, node.ports.set) ──► p-ssh  (10.77.0.5)
                                                  │ sshd: Anmeldung deploy@shop → Konto deploy_at_shop
                                                  │ ForceCommand ssh-forward <shell|sftp> <Zellen-IP> <Wurzel>
                                                  ▼ neue SSH-Verbindung, Schlüssel gateway_key, Host-Schlüssel gepinnt
                                              Projektzelle (nur ihre Adresse, Port 22)
                                                  sshd: AllowUsers project, nur der Gateway-Schlüssel
                                                  └─► Shell / sftp-server als `project`
```

### 2. Umsetzung: OpenSSH in `p-ssh` mit `ForceCommand`, nicht `sshpiperd`

Gewählt ist **OpenSSH** in `p-ssh` mit einem Konto je Anmeldung und `Match User … ForceCommand /usr/lib/opennexus/ssh-forward <Modus> <Zellen-IP> <Wurzel>`. Das Skript startet `ssh` mit festen Optionen zum sshd der Zelle.

Warum nicht `sshpiperd` (Go, MIT): Er würde den privaten Gateway-Schlüssel nie in der Reichweite eines Kundenkontos haben und braucht keine lokalen Konten. Aber: (a) es gibt kein Debian-Paket, nexusd müsste einen gepinnten, signierten Binär-Artefakt-Weg bekommen (wie beim Edge-Caddy), den dieser Schnitt ohne Host-Zugang nicht beweisen kann; (b) die Zuordnung `Anmeldung → Zelle`, Passwort-Hashes und Schlüssellisten müssten in ein eigenes Plugin-Format übersetzt werden; (c) ein zweites Programm im Pfad jeder Anmeldung ist zusätzliche Angriffsfläche und Wartung. OpenSSH aus Debian ist beim Betreiber bereits Standardwissen, kommt mit Sicherheitsupdates, und die vorhandene Einbruchsabwehr liest dessen Logs. **Wenn** ein gepinnter `sshpiperd`-Artefaktweg später existiert, ist der Wechsel möglich, ohne den Vertrag zu ändern (`ssh.user.set` bleibt gleich); die Kontenschicht entfiele dann.

### 3. Anmeldung in `p-ssh`

- **Konten:** je Anmeldung `user@slug` ein Konto `user_at_slug` (uid ab 20001, gemeinsame gid 20000) in der **extrausers**-Datenbank (`libnss-extrausers`: `/var/lib/extrausers/passwd` und `shadow`, Auflösung über `nsswitch.conf`). nexusd rendert beide Dateien aus dem getippten Zustand; es gibt kein `useradd`, und der Passwort-Hash steht in keinem Argumentvektor. Das Konto hat die Shell `dash`, die nur den `ForceCommand` ausführt.
- **Schlüssel:** `AuthorizedKeysFile /var/lib/opennexus/ssh/users/%u/authorized_keys`, aus `ssh.user.set` (ohne Optionen, höchstens 10, Typen und RSA-Länge nach `ssh.gateway.set`: `PubkeyAcceptedAlgorithms`, `RequiredRSASize`).
- **Passwort:** der Hash aus `passwordHash` (sha512-crypt oder yescrypt) steht in `shadow`; `UsePAM yes` mit `pam_unix`. Ohne Hash schaltet der `Match`-Block `PasswordAuthentication no`, ohne Schlüssel `PubkeyAuthentication no`.
- **Deaktiviert/gelöscht:** die Anmeldung kommt nicht in `passwd`; laufende Sitzungen werden über die numerische uid beendet (`pkill -KILL -u <uid>`).
- **Gehärtet:** keine Weiterleitungen, kein X11, kein Tunnel, `MaxAuthTries 3`, `LoginGraceTime 30`, `MaxStartups 10:30:60`, `LogLevel VERBOSE` (Quelladresse und Fehlschlag stehen im Journal von `p-ssh`; die Einbruchsabwehr liest dieses Journal, siehe 6).
- **Anwenden:** nexusd schreibt `/etc/ssh/sshd_config` **vollständig** (die `Match`-Blöcke müssen am Ende stehen) als `.new`, prüft sie mit `sshd -t -f`, ersetzt erst dann die laufende Datei (`mv -f -T`) und lädt mit `systemctl reload ssh` (Rückfall `restart`, falls sshd nicht läuft). Eine ungültige Konfiguration ersetzt nie die laufende.

### 4. Der sshd in der Projektzelle (Bereitstellung beim ersten SSH-Benutzer)

Der erste aktive `ssh.user.set` einer Zelle installiert dort `openssh-server` (Basis der Zelle wie bei jeder Bereitstellung), schreibt `/etc/ssh/sshd_config` und startet ihn:

- `ListenAddress <Zellenadresse>`, `AllowUsers project`, `AuthenticationMethods publickey`, `PasswordAuthentication no`, `PermitRootLogin no`, keine Weiterleitungen, `LogLevel INFO`.
- Schlüsseldatei unter `/etc/opennexus/ssh/authorized_keys` (Besitzer root, vom Projektbenutzer nicht änderbar) mit genau einer Zeile: `restrict,pty,from="<Adresse von p-ssh>" <Gateway-Schlüssel>`.
- Eine systemd-Ergänzung `Restart=on-failure`, weil die Zellenadresse beim Start noch fehlen kann; `ssh.socket` wird abgeschaltet (er würde `ListenAddress` ignorieren).
- Neustart nur, wenn sich Konfiguration oder Schlüssel ändern (ein Neustart beendet Sitzungen anderer Anmeldungen der Zelle). Ohne aktive Anmeldung hält nexusd den sshd der Zelle an (`disable --now`).
- Den **Host-Schlüssel** des Zellen-sshd liest nexusd und pinnt ihn in `known_hosts` von `p-ssh` (`StrictHostKeyChecking=yes`); bei jedem `ssh.user.set` wird er neu gelesen (heilt Zellen, die neu entstanden sind).

Die Firewall (`inet opennexus`) lässt Verbindungen von der Adresse von `p-ssh` in das Zellennetz schon zu (wie für die Edge); Zellen untereinander bleiben getrennt.

### 5. Weiterleitung: `ssh-forward`

Eine feste, eingebettete Datei (`internal/backend/incus/sshforward.sh`, `dash`, `set -eu`), die ein Argument-Dreier von sshd bekommt (`shell|sftp`, Zellen-IP, Wurzel; alle von nexusd aus getippten Werten gerendert, keine Kundeneingabe). Sie startet **genau ein** `ssh` mit festen Optionen (`BatchMode`, `StrictHostKeyChecking=yes`, eigene `known_hosts`, `ClearAllForwardings`, `-F /dev/null`):

- SFTP (`SSH_ORIGINAL_COMMAND=internal-sftp`, auch `scp` ab OpenSSH 9) → `cd '<Wurzel>' && exec /usr/lib/openssh/sftp-server` in der Zelle. Die Wurzel ist `/srv/project` oder die eines Dienstes (`ProjectFilesRoot`). **Das ist keine Sperre**, sondern der Startpunkt: `project` darf in der eigenen Zelle alles lesen, was `project` darf (wie im Terminal). `shell: false` heißt „nur SFTP“, nicht „eingesperrt“; der Vertrag nennt das jetzt so.
- `shell: true`: ohne Befehl eine Anmeldeshell (`bash -l`, mit Terminal, wenn der Kunde eines verlangt), mit Befehl genau dieser Befehl als **ein** Argument. Der Befehl wird lokal nie ausgewertet.
- `shell: false` mit anderem als SFTP: Fehlermeldung, Abbruch.

Der private Gateway-Schlüssel muss für das Konto lesbar sein, unter dem das Skript läuft (nicht root): Datei root:20000, Modus 0640; nur die Anmeldekonten haben die gid 20000. Ein Kundenkonto kann in `p-ssh` nichts ausführen außer `ssh-forward` (`ForceCommand`, keine Weiterleitungen, keine Umgebung, kein SFTP-Dateizugriff in `p-ssh`).

### 6. Einbruchsabwehr

`LogLevel VERBOSE` schreibt Fehlversuche mit Quelladresse (die echte Adresse des Clients, weil `node.ports.set` per DNAT weiterleitet und nicht maskiert) in das Journal von `p-ssh`. Die Engine aus [ADR-0016](adr-0016-security-ops-stack.md) liest dieses Journal laut Vertrag; Sperren setzt der nftables-Bouncer am Node auf den veröffentlichten Port. **Nicht gebaut** in diesem Schnitt: eine eigene Logdatei oder ein fail2ban-Dienst in der Zelle. `MaxAuthTries 3` und `MaxStartups 10:30:60` drosseln bis dahin.

### 7. Restrisiko und Minderung

**Wer `p-ssh` übernimmt, erreicht jede Zelle mit SSH-Anmeldung als `project`.** Das ist der Preis eines Proxys: er hält ein Geheimnis, das in alle Zellen passt. Minderung:

1. Der Schlüssel liegt **nur** in `p-ssh` (kein Host, keine Control Plane, keine Projektzelle); in den Zellen steht nur die öffentliche Hälfte.
2. In den Zellen gilt der Schlüssel nur **von der Adresse von `p-ssh`** (`from=`), mit `restrict` (keine Weiterleitung, kein Agent, kein X11; nur `pty` ist wieder erlaubt) und nur für `project`; kein root, kein Passwort.
3. Zellen ohne SSH-Anmeldung haben keinen laufenden sshd (nexusd hält ihn an), und der sshd einer Zelle lauscht nur auf der Zellenadresse.
4. Angriffsfläche in `p-ssh`: Kundenkonten können nichts ausführen außer dem festen Skript; `p-ssh` hat keinen Dateizugriff auf Kundenzellen; die Zelle ist wie jede Plattformzelle vom Host getrennt, ohne Zugang zu nexusd.
5. Der Host-Schlüssel jeder Zelle ist in `p-ssh` gepinnt (kein Abfangen durch eine andere Zelle auf dieser Adresse).

**Nicht gebaut: ein Schlüssel je Zelle.** Er würde nur den Fall mindern, dass *eine* Zelle den öffentlichen Schlüssel an Dritte gibt (unkritisch, er ist öffentlich); die private Hälfte läge weiter in `p-ssh`, also hilft er gegen die Übernahme von `p-ssh` nicht. Ein Schlüsselwechsel (Rotation) ist ein späterer Schnitt: neuen Schlüssel erzeugen, in alle Zellen schreiben, Datei in `p-ssh` ersetzen.

### 8. Was nicht Teil dieser Entscheidung ist

- FTP/FTPS: bleibt wie im Vertrag (`ftps` nur mit `settings.ssh.ftpLegacy`, nie unverschlüsseltes FTP); dieser Schnitt setzt FTPS **nicht** um (die Datei `ftps.note` bleibt ein Merkzettel).
- Ein Zellen-Neubau mit anderer Adresse oder anderem Host-Schlüssel wird beim nächsten `ssh.user.set` (Abgleich der Control Plane) geheilt, nicht sofort.
- Der Vertrag der Control Plane bleibt unverändert (gleiche Argumente und Ergebnisse von `ssh.user.set`).

## Folgen

- Positiv: keine Dateizugriffe zwischen Zellen, die Sitzung hat dieselben Rechte und dieselbe Umgebung wie das Web-Terminal; SFTP, SCP, Shell und Befehle funktionieren mit Standardwerkzeugen; die Kundenanmeldung (Schlüssel, Passwort-Hash) wird tatsächlich ausgewertet.
- Negativ: ein zweiter sshd je Zelle mit SSH-Anmeldung (Speicher), Restrisiko aus 7, ein `ForceCommand`-Skript, das bei Fehlern in der Zelle (sshd tot, Adresse geändert) die Anmeldung mit einem allgemeinen Fehler beendet.
- Neu zu beweisen auf dem Host: siehe [host-e2e-2026-11-25.md](../qualitaet/host-e2e-2026-11-25.md), Abschnitt SSH.

## Nachtrag 2026-11-29 (Prüfpunkt 2, ST-15)

`p-ssh` darf neue Verbindungen in das Zellennetz nur noch auf **TCP 22** öffnen (nftables, `egress.go`: `nftPlatform` mit Port; die Edge bleibt ohne Begrenzung). Ein Ausbruch aus `ForceCommand` erreicht damit nur die sshd der Zellen. Entscheidung des Betreibers: so starten; `sshpiperd` (Schlüssel nie in Reichweite eines Kundenkontos) bleibt die spätere Option vor dem ersten nicht vertrauten Kunden mit Shell-Zugang. Host-Test: T-35 in [host-tests-pruefpunkt-2.md](../qualitaet/host-tests-pruefpunkt-2.md).
