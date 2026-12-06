# ADR-0027: Break-glass System-Terminal — eine Root-Shell auf dem Host, nur mit zweiter Signatur, aufgezeichnet und befristet

| | |
|---|---|
| Status | **überholt (2026-12-06, HP-10): das Break-glass System-Terminal ist ersatzlos entfernt** (Endpunkt, nexusd-Operation `host.shell.open`, Hilfsdienst, Skript-Optionen und Systemd-Einheiten; Wartung am Host läuft über SSH des Betreibers, nicht über das Panel). Das Kunden-Terminal (`terminal.open`, auch `asRoot` in der Zelle) bleibt. Der Rest dieses Dokuments ist nur noch Geschichte. Früher: angenommen (Nachtrag 2026-11-28: Shell in eigener Einheit statt abgeschalteter Härtung von nexusd); **auf einem echten Host nicht erprobt** (gegen Fakes und einen echten PTY im Test getestet); **für den nächsten Fable-Sicherheitsprüfpunkt vorgemerkt** |
| Datum | 2026-11-28 |
| Konfidenz | `[Wahrscheinlich]` (Aufbau und Schutzmechanismen stehen; Verhalten der Shell unter systemd, Zusammenspiel mit Tunnel/Relay und das Restrisiko eines kompromittierten Administrators beweist erst die VM) |
| Baut auf | [ADR-0003](adr-0003-agent-not-ssh.md) (Agent, nicht SSH), [ADR-0004](adr-0004-tech-stack.md) (nur nexusd ist privilegiert), [ADR-0017](adr-0017-pruefpunkt-1-entscheidungen.md) (zweite Signatur, Freigabeseite, Nachträge: Zugangsticket, Sammelfreigabe), [ADR-0021](adr-0021-operator-roles-content-access.md) (Betreiberrollen, `content.access`) |
| Verträge | [nexusd-ops.md](../../contracts/nexusd-ops.md) (Abschnitt „Break-glass System-Terminal“, `terminal.open` `asRoot`), [openapi.yaml](../../contracts/openapi.yaml) (`createSystemShellSession`, `TerminalSessionInput.asRoot`), [audit-events.md](../../contracts/audit-events.md) |

## Kontext

Wunsch des Inhabers (2026-11-28, wörtlich): „Ich brauch als Inhaber die Möglichkeit ein System-Terminal zu haben, wo ich auch in alle Subscriptions kann und das Gleiche machen kann wie wenn ich mit SSH als Admin verbunden bin.“

Das widerspricht dem Grundsatz „keine Shell auf dem Host“ (ADR-0003, `internal/nosh`). Bisher gab es zwei bewusste Ausnahmen, **beide in einer Zelle**: `terminal.open` (Shell der Kunden in ihrer Zelle) und `store.script.run`. Eine Root-Shell auf dem Host ist qualitativ etwas anderes: Sie ist genau die SSH-Brücke, die ADR-0003 verhindert, nur im Browser. Wer das Panel übernimmt (gestohlenes Konto, Schwachstelle in der Control Plane), hätte damit sofort den ganzen Server.

Die Entscheidung ist trotzdem ja, weil der Inhaber seine eigene Maschine betreibt und für Notfälle (voller Datenträger, kaputtes Incus, defekte Zelle) eine Hintertür braucht, die **nicht** das Panel ist. Die Hintertür wird so gebaut, dass das Panel allein sie nie öffnen kann („Break-glass“): sie ist ausgeschaltet, bis jemand mit Zugriff auf den Server sie einschaltet, und jede Sitzung braucht etwas, das die Control Plane nicht besitzt.

## Entscheidung

### 1. Dritte, letzte Ausnahme „Shell“, eng gefasst

nexusd bekommt die Operation `host.shell.open` `{reason, ttlSeconds, cols, rows}`. Sie liefert wie `terminal.open` ein Einmal-Ticket (60 s) für denselben Strom `GET /v1/terminal/{ticket}`; der Stream-Relay verbindet den Browser. Der Prozess wird an **genau einer Stelle** gestartet (`internal/hostshell/pty_linux.go`): `exec.Command("/bin/bash", "-l")` auf einem PTY (Setsid, Arbeitsverzeichnis `/root`) mit **fester Umgebung**. Nichts aus der Operation (Grund, Dauer, Größe) erreicht Argumentvektor, Umgebung oder Benutzer; `Start` bekommt nur die Fenstergröße. Eingaben der Person sind ausschließlich Tastenanschläge auf dem PTY. Der Build-Test (`internal/nosh`, `TestHostShellIsNarrow`) legt Datei, Vektor, Umgebung und die Abwesenheit von `os.Getenv`/`Sprintf` fest; `TestNoShellAnywhere` erlaubt `os/exec`, `exec.Command` und das Literal `/bin/bash` für diese Datei als dritte, dokumentierte Ausnahme (neben `hostexec/run.go` für den Allowlist-Runner und den beiden Zellen-Dateien).

### 2. Schutzmechanismen (jeder allein reicht nicht, zusammen schon)

| Schutz | Wirkung |
|---|---|
| **Schalter aus** | nexusd öffnet nichts, solange `--allow-host-shell` (`NEXUSD_ALLOW_HOST_SHELL=1`) fehlt. Antwort `hostshell.disabled` (403), **vor** der Signaturprüfung (eine ausgeschaltete Host-Shell verbraucht keine Signatur); Ereignis `denied`. Einschalten kann nur, wer den Server selbst bedient. |
| **Zweite Signatur** | `host.shell.open` hat das Ziel `node` und braucht die Signatur eines registrierten Genehmigers auf der Freigabeseite von nexusd (eigener Passkey, eigene Herkunft, Zugangsticket des angemeldeten Administrators, Nachtrag 2026-11-28). nexusd prüft sie selbst, an die Node-ID gebunden, höchstens 10 Minuten gültig, Nonce einmalig. **Die Control Plane allein kann nie eine Host-Shell öffnen.** |
| **Fähigkeit `system.shell`** | Nur der eingebaute Administrator (`OperatorRoles::SHELL` wird aus der Support-Menge genommen, die Techniker und Nur lesen erben). Eigene Rollen können sie bekommen (im Katalog „sensibel“, Eskalationsregel Nr. 4 des ADR-0021 gilt). **Nie** für persönliche Tokens (`BearerTokenAuthenticator` entfernt sie), Dienstkonten (`ServiceAccounts::FORBIDDEN`), „Als Kunde ansehen“ und Kunden. |
| **Frische Bestätigung** | `x-reauth: true`. Die Signatur ersetzt sie hier **nicht** (kein `x-approval`: kein „eine Abfrage statt zwei“): beides ist nötig. |
| **Begründung und Dauer** | `reason` (10–500 Zeichen, keine Steuerzeichen) und `durationMinutes` (1–60) sind Pflicht. Ende hart bei `ttlSeconds`. |
| **Eine Sitzung, Leerlauf** | Höchstens eine Sitzung gleichzeitig (`hostshell.busy`, der Platz ist ab dem Öffnen bis zum Ende oder bis zum Ablauf des Tickets belegt). 15 Minuten ohne Datenverkehr beenden sie. |
| **Aufzeichnung ohne Lücke** | Eingabe und Ausgabe mit Zeitstempel als JSON-Zeilen unter `<state-dir>/host-shell/` (Verzeichnis 0700, Dateien 0600, 90 Tage). Kann nicht aufgezeichnet werden, startet die Sitzung nicht bzw. endet sofort (`recording_failed`). Die Aufzeichnung verlässt den Host nie (nicht im Audit, nicht im Export). |
| **Audit** | nexusd: `nexusd.host.shell.open` (`success`/`denied`/`failure`) und `nexusd.host.shell.closed` (Dauer, Bytes, Grund, Dateiname) in der Hash-Kette. Control Plane: `system.shell.opened`/`system.shell.denied` (kritisch, für alle Betreiber sichtbar) und das Ereignis `system_shell.opened` an alle Betreiber (Benachrichtigung). |

### 3. systemd-Härtung: nexusd bleibt gehärtet, die Shell läuft in einer eigenen Einheit (Nachtrag 2026-11-28)

**Ursprüngliche Fassung (ersetzt):** `--allow-host-shell` ließ `host-setup.sh` die Unit von nexusd ohne `ProtectSystem=strict`, `PrivateTmp`, `NoNewPrivileges` usw. schreiben, weil ein Kindprozess die Sandbox erbt und die Shell sonst schreibgeschützt wäre. Das war der falsche Preis: wer die Break-glass-Funktion einschaltete, entwaffnete dauerhaft den einzigen privilegierten Dienst, auch zwischen den Sitzungen.

**Jetzt:** nexusd forkt die Shell **nie**. Die Shell startet in einer **eigenen, ungesandboxten Einheit**, die systemd selbst verwaltet:

| Teil | Aufgabe |
|---|---|
| `opennexus-hostshell.socket` | lauscht auf `/run/opennexus/hostshell.sock` (Verzeichnis 0700, Socket 0600, nur root), `Accept=yes`, `MaxConnections=1` (eine Sitzung) |
| `opennexus-hostshell@.service` | pro Verbindung eine Instanz, **ohne** Sandbox-Optionen; einziger Befehl: `nexusd hostshell-helper`; `KillMode=control-group`, `RuntimeMaxSec=3720` als Rückfall |
| `nexusd hostshell-helper` (`internal/hostshell/helper*.go`) | prüft den Peer per `SO_PEERCRED` (uid 0 **und** `/proc/<pid>/exe` = dieses Binary), liest den ersten Rahmen (Fenstergröße), startet über das unveränderte `Start` in `pty_linux.go` die Login-Shell auf dem PTY und pumpt Bytes |
| nexusd (`hostshell.Dial`) | verbindet sich mit dem Socket, schickt Rahmen (`r` Fenstergröße, `d` Tastenanschläge), liest die Ausgabe zurück, führt Ticket, Ein-Sitzung-Zustand, Leerlauf/Höchstdauer und die **Aufzeichnung** wie zuvor |

Folgen:

- nexusd läuft **immer** voll gehärtet (`opennexus status` prüft `ProtectSystem=strict` und warnt vor einem alten Drop-in). `host-setup.sh --allow-host-shell` schreibt nur noch Socket und Vorlagen-Einheit und startet den Socket; ohne die Option werden sie entfernt. Ein altes Drop-in `nexusd.service.d/host-shell.conf` wird entfernt.
- Der Schalter bleibt zweistufig: `--allow-host-shell` in nexusd (sonst `hostshell.disabled` vor der Signatur) **und** der Socket (ohne ihn scheitert der Start mit `start_failed`, der Platz wird frei).
- Neue Angriffsfläche: der Socket. Er ist nur für root erreichbar und der Helfer akzeptiert nur das nexusd-Binary; ein kompromittierter nexusd (root, gesandboxt) kann ihn trotzdem nutzen, **ohne** die zweite Signatur, weil die Prüfung in nexusd selbst liegt. Das ist kein Rückschritt gegenüber vorher (dort war nexusd ungesandboxt), aber auch kein Gewinn gegen diesen Angreifer: die Sandbox schützt vor Fehlern in nexusd außerhalb der Host-Shell, nicht vor einem vollständig übernommenen nexusd. Die Signaturprüfung im Helfer zu wiederholen würde die Genehmiger-Schlüssel in eine zweite Einheit tragen und wurde verworfen.
- Verworfene Alternativen: `systemd-run --pty` über D-Bus aus nexusd (braucht eine D-Bus-Bibliothek im Modul, gibt nexusd das Recht, beliebige transiente Units zu starten, und `ProtectSystem` hindert den Zugriff auf den Bus nicht, würde aber die freie Befehlszeile an nexusd binden), und die Shell weiter als Kindprozess mit `ExecStart`-Wechsel der Umgebung (erbt die Sandbox).
- Tests: `internal/hostshell/helper_test.go` (Dial gegen Serve über einen echten Unix-Socket mit gefälschtem PTY: Rahmen, Größe, Aufhängen beendet die Shell, Ende der Shell = EOF, abgelehnter Peer startet nichts, falscher erster Rahmen, Peer-Prüfung gegen `/proc`, Standardstarter ist der Helfer und nicht ein Fork), `TestHostShellIsNarrow` unverändert (die einzige Startstelle bleibt `pty_linux.go`), `scripts/tests/host-setup-dryrun-test.sh` (Einheiten, keine abgeschaltete Härtung), OS-Image `TestOperationsUnits`.
- Auf einem echten Host weiterhin **ungetestet**: die Socket-Aktivierung und `SO_PEERCRED` unter systemd, das Verhalten der Shell in der ungesandboxten Einheit (Prüfpunkt-Liste unten gilt weiter).

### 4. „In alle Subscriptions“

1. **Im System-Terminal** hat der Inhaber als root auf dem Host alles: `incus exec <zelle> -- bash`, `incus file`, Logs, Netz.
2. **Im Panel**: unter Einstellungen › System-Terminal die Auswahl **„Zelle öffnen“** (Kunde → Abonnement → Projekt → Umgebung, alle Kunden) für das normale Zellen-Terminal. Für Betreiber mit `content.access` gibt es dort zusätzlich **„Als root in der Zelle“** (`terminal.open` bekommt `asRoot: true`; uid/gid 0 und `HOME=/root` **in der Zelle**, Argumentvektor und übrige Umgebung unverändert, nie auf dem Host). Pflicht: Begründung (mindestens 3 Zeichen). Audit `operator.terminal_root` mit Kunden-, Abonnement-, Projekt- und Umgebungsbezug und der Begründung (`access_reason`, `as_root` stehen auf der Liste der kundentauglichen Metadaten): der **Kunde sieht** den Zugriff im Zugriffsprotokoll (ADR-0021); zusätzlich läuft wie für jeden `x-content`-Aufruf `operator.content_access`. Ohne `content.access` (Support, Techniker, Nur lesen, Tokens, Dienstkonten, Kunden): `403`.

## Bedrohungsmodell

| Angreifer | Gewinnt er eine Host-Shell? | Warum |
|---|---|---|
| Kunde, Entwickler, Mitglied | nein | keine Fähigkeit; Zellen-Terminal läuft weiter als Projektbenutzer, `asRoot` verlangt `content.access` |
| Support, Techniker, Nur lesen | nein | `system.shell` fehlt; auch `content.access` fehlt |
| gestohlenes Token / Dienstkonto | nein | Fähigkeit wird entfernt bzw. ist verboten |
| Angreifer im Panel (Schwachstelle, SQL-Injection, übernommene Sitzung eines Administrators **ohne** den Genehmiger-Passkey) | nein | die zweite Signatur entsteht auf der Freigabeseite von nexusd mit dem Passkey des Genehmigers; die Control Plane kann sie weder erzeugen noch fälschen; nexusd prüft selbst |
| Angreifer mit dem Signaturschlüssel der Control Plane (kann nexusd-Operationen signieren) | nein | `host.shell.open` verlangt zusätzlich die Signatur des Genehmigers; ohne sie `approval.required` |
| Angreifer mit dem Administratorkonto **und** dem Genehmiger-Passkey (Person oder Gerät übernommen) | **ja, befristet** | das ist die Restgefahr; sie ist auf eine Sitzung (≤ 60 min), Aufzeichnung, kritisches Audit und die Benachrichtigung aller Betreiber begrenzt. Nicht verhinderbar, solange die Funktion existiert; deshalb ist sie standardmäßig aus. |
| Angreifer mit Root auf dem Host | irrelevant | hat schon alles; kann aber die Aufzeichnung löschen. Gegenmittel: Audit-Kette der Control Plane (Offsite-Export, ADR zum Audit) hält Öffnen/Schließen fest, nicht den Inhalt. |
| Eingaben des Aufrufers als Kommando | nein | feste Argumentvektoren, kein Feld erreicht den Prozess; `TestHostShellIsNarrow` |

Restrisiken, die der Prüfpunkt ansehen soll: (a) die Kombination Administratorkonto + Genehmiger-Passkey auf demselben Gerät (die Freigabeseite verlangt eine eigene Herkunft und ein Zugangsticket, ein Gerät kann trotzdem beides halten); (b) die Aufzeichnung liegt auf dem Host, den die Shell kontrolliert (Löschen möglich; das Audit hält Beginn und Ende); (c) fehlender Ausgabefilter: Geheimnisse, die in der Shell getippt oder angezeigt werden (Passwörter, Schlüssel), stehen **im Klartext in der Aufzeichnung** (Datei 0600, 90 Tage); (d) der Socket `/run/opennexus/hostshell.sock`: ein übernommenes (gesandboxtes) nexusd erreicht ihn ohne zweite Signatur; (e) Leerlauf zählt auch Ausgabe (ein laufendes `tail -f` hält die Sitzung bis zum harten Ende offen).

## Folgen

- Neue nexusd-Operation (`host.shell.open`, Vertrag 144, Code 138), Fehlercodes `hostshell.disabled`/`hostshell.busy`, neuer Zweig `internal/hostshell`, Flag `--allow-host-shell`, Option `--allow-host-shell` in `host-setup.sh` und `install.sh` (verlangt die Freigabeseite).
- Neue API-Operation `createSystemShellSession` (684 Operationen), Fähigkeit `system.shell`, Ereignis `system_shell.opened`, Audit `system.shell.*` und `operator.terminal_root`, UI Einstellungen › System-Terminal mit rotem Banner, Countdown und „Zelle öffnen“.
- Tests: Go (`hostshell`, `api/hostshell_test.go`, `nosh`, `incus` `asRoot`), PHPUnit `SystemShellTest`, Vitest `systemshell.test.ts`.
- **Auf echtem Host ungetestet:** Terminalbetrieb unter systemd, Relay-Weg, Verhalten von `incus exec` aus der Shell. Beim nächsten Fable-Prüfpunkt prüfen (siehe `docs/versions/1.2.md`): Reihenfolge Schalter/Signatur in `execute`, Bindung der Signatur an Operation und Node (nicht an Grund und Dauer), Ein-Sitzung-Zustand und Ticket, Aufzeichnungsfehler → Ende, `asRoot`-Pfad (Berechtigung, Kundensichtbarkeit), die Socket-Einheit und der Peer-Check des Helfers (der Preis der abgeschalteten Härtung entfällt).
