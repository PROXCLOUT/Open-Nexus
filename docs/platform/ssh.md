# SSH/SFTP-Gateway (`p-ssh`)

Entscheidung: [ADR-0023](../decisions/adr-0023-ssh-gateway-reverse-proxy.md). Vertrag: [nexusd-ops.md](../../contracts/nexusd-ops.md), Abschnitt „SSH-Gateway“. Stand: gegen Incus-Mock und Fake getestet, **auf echtem Host ungetestet**.

## Was der Kunde sieht

`ssh -p <Port> <benutzer>@<umgebungs-slug>@<Server>` (oder `sftp`, `scp`). Anmeldung per Schlüssel oder, wenn der Benutzer ein Passwort hat, per Passwort. Danach ist der Kunde **in seiner eigenen Zelle**, als unprivilegierter Benutzer `project`, wie im Web-Terminal. `shell: false` heißt „nur SFTP/SCP“ (Startverzeichnis ist die Wurzel des Dienstes), kein chroot.

## Aufbau

```
Kunde ─► Host :Port (DNAT, node.ports.set) ─► p-ssh ─► sshd der Projektzelle ─► Shell / sftp-server als `project`
```

- **`p-ssh`**: OpenSSH, ein Konto je Anmeldung (`user_at_slug`), Konten und Passwort-Hashes in der extrausers-Datenbank, Schlüssel je Konto unter `/var/lib/opennexus/ssh/users/<konto>/authorized_keys`. Alles rendert nexusd aus dem Zustand von `ssh.user.set`; danach `sshd -t` und `systemctl reload ssh`.
- **Weiterleitung**: `ForceCommand /usr/lib/opennexus/ssh-forward <shell|sftp> <Zellen-IP> <Wurzel>` startet eine neue SSH-Verbindung mit dem Gateway-Schlüssel; der Host-Schlüssel der Zelle ist gepinnt.
- **Projektzelle**: ein sshd nur auf der Zellenadresse, nur Benutzer `project`, nur der Gateway-Schlüssel von der Adresse von `p-ssh` (`restrict,pty,from=…`). Er wird beim ersten aktiven SSH-Benutzer der Zelle eingerichtet und angehalten, wenn keiner bleibt.

## Betrieb

- Fehlversuche stehen im Journal von `p-ssh` (`journalctl -u ssh`, `LogLevel VERBOSE`, echte Client-Adresse); die Einbruchsabwehr liest es.
- Anmeldung deaktivieren oder löschen beendet laufende Sitzungen.
- Nach Neubau einer Zelle stellt der nächste `ssh.user.set` (Abgleich der Control Plane) den Host-Schlüssel und den sshd der Zelle wieder her.
- Restrisiko: wer `p-ssh` übernimmt, kann sich als `project` an jeder Zelle mit SSH-Anmeldung anmelden (ADR-0023, Abschnitt 7).

## Nicht enthalten

FTPS, Rotation des Gateway-Schlüssels, eigene Logdatei oder fail2ban in `p-ssh`.
