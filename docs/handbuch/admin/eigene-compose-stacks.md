# Eigene Compose-Stacks aus privaten GitHub-Repositories

So betreiben Sie als Betreiber Ihre eigene Software, die als `compose.yaml` in einem privaten GitHub-Repository liegt (zum Beispiel acht Dienste hinter einem Eingang), direkt aus dem Panel: mit Deploy-Key, Freigabe auf dem Server, Variablen, Domains, Verlauf und Zurückrollen.

> Stand: verfügbar (Entwicklungsstand, mit Mock-Tests von Control Plane und nexusd, **auf einem echten Host noch nicht geprüft**; siehe [ADR-0030](../../decisions/adr-0030-compose-stacks-aus-git.md)). Das Modul ist ab Werk **aus**. Nur Betreiber sehen und nutzen es; Kunden haben nie einen Weg dorthin.

## Was Sie damit bekommen und was nicht

- **Ja:** Ein Stack besteht aus bis zu zwölf Diensten (je ein Container), eigenem Netz, benannten Datenträgern und **genau einem** gerouteten Dienst mit einem Port. Auf diesem Dienst liegen eine oder mehrere Domains. Images werden gezogen (`image:`) oder aus Ihrem Repository gebaut (`build:`, mit kaniko, ohne Docker).
- **Nein:** Es gibt kein Docker und kein `docker compose up`. nexusd liest nur eine **strenge Teilmenge** von Compose (siehe [Vertrag](../../../contracts/nexusd-ops.md), Abschnitt „Strikte Compose-Teilmenge“). Was nicht ausdrücklich unterstützt ist, ist ein Verstoß; Ausnahmen gibt es nicht. Typische Verstöße: `privileged`, `network_mode: host`, Bind-Mounts auf den Host, `secrets:` und `configs:`, mehrere Netze, ein Datenträger in zwei Diensten, `command` als Zeichenkette.
- Die `.env` und alle `env_file`-Dateien Ihres Repositorys werden **nie** gelesen. Variablen tragen Sie im Panel ein (siehe unten).

## Voraussetzungen auf dem Server

1. **Incus mit OCI-Unterstützung** (Zabbly Incus 7.0.2 oder neuer). Mit Debians Incus 6.0.4 laufen keine Container aus Images. Den Wechsel erledigt `host-setup.sh --incus-source zabbly` (siehe [Entwicklungs-Host](../../betrieb/entwicklungs-host.md)); das Update-Verhalten bleibt unverändert.
2. **Plattform-Images für den Abruf und den Bau.** Für Git-Abruf und Bau startet nexusd Wegwerf-Instanzen. Deren Images sind **Pflicht-Optionen ohne Standardwert**: `--stack-fetch-image <registry/repo@sha256:…>` (braucht `sh`, `git`, `openssh-client`, `timeout`, `awk`, `du`, `wc`, `grep`) und für `build:` zusätzlich `--stack-build-image <…>` (kaniko). Beide übergeben Sie `host-setup.sh` und geben sie **zusätzlich** mit `sudo opennexus images approve` frei. Ohne sie antwortet ein Deploy mit „Der Server ist für Stacks nicht eingerichtet“ (`stack.not_configured`), bevor etwas verändert wird.
3. **Modul einschalten:** Einstellungen → Module → „Eigene Compose-Stacks“ → Einschalten (Betreiber, erneute Anmeldung). Danach erscheint „Stacks“ im Bereich „Betrieb“.
4. Eine **Umgebung der Stufe „standard“** (nicht die VM-Stufe) mit aktiver Zelle. Der Stack gehört zu dieser Umgebung und läuft auf dem Server ihres Projekts.

## Schritt für Schritt

Die Reihenfolge ist wichtig: der Befehl auf dem Server liest den Fingerabdruck **aus der Schlüsseldatei des Servers**, nicht aus dem Panel. Ohne Schlüssel gibt es nichts freizugeben.

1. **Stack anlegen** (Stacks → „Stack anlegen“): Umgebung, Name, Repository und Ref.
   - Repository: `git@github.com:PROXCLOUT/ClientPortal.git` oder `ssh://git@github.com/PROXCLOUT/ClientPortal.git` (wird umgeschrieben). Nur GitHub, nur SSH.
   - Ref: genau eine Regel. Ein Branch (`opennexus`, wird zu `refs/heads/opennexus` und folgt dem Kopf), ein Tag-Muster (`refs/tags/v*`) oder ein fester Commit (40 Zeichen). Ein Branch ist bequem, aber wer auf ihn pushen kann, bestimmt, was nach Ihrem Klick auf „Ausrollen“ läuft; ein Tag-Muster oder ein Commit ist enger.
   - Der Server erzeugt jetzt einen Ed25519-**Deploy-Key**. Der private Teil verlässt den Server nie; das Panel zeigt nur den öffentlichen Schlüssel und den Fingerabdruck.
2. **Schlüssel bei GitHub eintragen** (Karte „Deploy-Key“): öffentlichen Schlüssel kopieren, bei GitHub unter *Repository → Settings → Deploy keys → Add deploy key* einfügen, „Allow write access“ **aus** lassen. Ein Schlüssel passt zu genau einem Repository.
3. **Stack auf dem Server freigeben** (Feld „Freigabe auf dem Server“): Das Panel zeigt den fertigen Befehl, den Sie auf dem Server als root ausführen:

   ```
   sudo opennexus stacks approve st-<kennung> --repo ssh://git@github.com/<owner>/<repo>.git --ref refs/heads/<branch>
   ```

   Der Befehl zeigt Repository, Ref, Fingerabdruck und einen Satz-Hash und verlangt dessen **letzte acht Zeichen**. Danach steht der Stack in `/etc/opennexus/approved-stacks`. Das Panel kann diese Datei weder schreiben noch umgehen; deshalb hält das Modell auch, wenn das Panel oder ein Betreiberkonto übernommen würde. Der Stand (`freigegeben`, `ausstehend`, `weicht ab`, `unbrauchbar`) wird laufend angezeigt.
4. **Ref prüfen:** nexusd holt die Ref in einer Wegwerf-Instanz (Ausgang nur zu `github.com:22`, Host-Key fest hinterlegt), liest die Compose-Datei streng und löst Image-Tags zu Digests auf. Das Panel zeigt den Commit, die Dienste, die Images (mit „freigegeben ja/nein“), die Builds, die Datenträger, Warnungen und Verstöße. Bei Verstößen können Sie nicht ausrollen; beheben Sie sie im Repository und prüfen Sie erneut.
5. **Images freigeben:** Jedes Image muss je Digest auf dem Server freigegeben sein (`/etc/opennexus/approved-images`). Das Panel zeigt den fertigen Befehl mit **allen** noch nicht freigegebenen Digests:

   ```
   sudo opennexus images approve 'ghcr.io/example/app@sha256:…' 'postgres@sha256:…'
   ```

   Danach „Ref prüfen“ erneut, damit die Anzeige stimmt. Eigene Builds (`build:`) brauchen keine Freigabe je Image; nexusd bindet das gebaute Image an Stack und Commit.
6. **Variablen** (Reiter „Variablen“): je Compose-Dienst. Das Panel zeigt oben, welche `${NAME}` ohne Standardwert die Datei braucht („Pflicht“); ein `${NAME:-wert}` ist nie Pflicht. Sie können Werte einzeln eintragen oder einen `.env`-Block **einfügen** (je Dienst). Namen, die nach Passwort, Schlüssel oder Token aussehen, sind automatisch **geheim**: geheime Werte werden verschlüsselt gespeichert und **nie wieder angezeigt**; zum Ändern tragen Sie einen neuen Wert ein. Fehlt eine Pflichtvariable, lehnt das Panel das Ausrollen ab und nennt alle fehlenden Namen als `dienst.NAME`. Eine Variable gehört **einem Dienst**: tragen Sie sie bei jedem Dienst ein, der sie braucht.
7. **Entscheidungen** (Reiter „Dienste“, „Netz“, „Volumes“):
   - Grenzen je Dienst: CPU (ganze Kerne, 1 bis 64), Arbeitsspeicher in MB, Root-Größe in GB. Das Panel schlägt den Arbeitsspeicher aus der Datei vor (`mem_limit`) und sonst 512 MB.
   - **Der eine geroutete Dienst** mit seinem Port (Auswahlknopf). Alle Domains des Stacks zeigen darauf. Gibt die Datei per `x-opennexus` genau einen Web-Port an, ist er vorausgewählt. Ein Stack ohne Route ist erlaubt (zum Beispiel nur Hintergrunddienste).
   - Größe je Datenträger (Vorgabe aus der Datei, sonst 5 GB). Daten überleben jedes Ausrollen.
   - **Ausgang (Egress)** des Stacks: nur die Einträge `host:port`, die Sie eintragen, **genaue Namen** (keine Platzhalter), Port 25 nie. Das DNS im Stack löst nur diese Namen und die Namen der Dienste untereinander auf; alles andere schlägt fehl. Eintragen müssen Sie zum Beispiel den Mail-Server (`smtp.example.com:587`) und jede externe Anmelde-Adresse, die ein Dienst aufruft.
   - `buildHosts`: zusätzliche Hosts (Port 80 und 443) nur **während eines Baus**.
8. **Domains** (Reiter „Domains“): eigene Domain eintragen (TXT-Eintrag als Eigentumsnachweis wie bei jeder Domain) oder eine **temporäre Adresse** unter einer Server-Domain ausstellen (ADR-0019, ohne Nachweis; braucht eine bereit gemeldete Server-Domain unter Server → Domains). Mehrere Domains auf derselben Route sind der Normalfall; die Route wird gesetzt, sobald die Domain bestätigt ist **und** der Stack läuft.
9. **Ausrollen:** „Ausrollen“ zeigt zuerst den **Plan** (Commit, Dienste, Bau, Route, ob eine laufende Revision ersetzt wird, Kontingent). Mit dem Bestätigen geben Sie genau den **Commit** frei, den Sie gesehen haben; hat sich der Branch inzwischen bewegt, fragt das Panel erneut nach einer Prüfung. Danach läuft der Auftrag:
   - Bau (falls nötig; kann bis zu 20 Minuten dauern, das Panel wartet geduldig und fragt nexusd wiederholt), Images ziehen, Schnappschuss der Datenträger, alte Instanzen anhalten, neue in der Reihenfolge von `depends_on` starten, auf Gesundheit warten, Beobachtungszeit (60 Sekunden), Route bestätigen.
   - **Stopp-Start, kein Null-Ausfall.** Scheitert die neue Revision, stellt nexusd die alte wieder her (`zurückgerollt`). **Daten werden nicht automatisch zurückgesetzt**: eine Migration der neuen Version kann sie verändert haben.
10. **Betrieb:** Reiter „Dienste“ zeigt Zustand, Gesundheit und Neustarts je Dienst; Starten, Stoppen und Neustarten geht für den ganzen Stack oder einen Dienst. **Geänderte Variablen** gelten nach einem **Neustart des ganzen Stacks** (ohne neuen Bau); das Panel weist darauf hin. „Logs“ zeigt das Protokoll eines Dienstes (die Ausgabe eines Images sind Daten: Steuerzeichen werden entfernt).

## Zurückrollen und Verlauf

Jedes Ausrollen ist eine **Revision** (Commit, Hash der Compose-Datei, Entscheidungen, Ergebnis je Dienst, Fehler). Die letzten drei erfolgreichen können Sie erneut ausrollen („Zurückrollen“): gleicher Commit, gleiche Datei, gleiche Entscheidungen; ein Bau entfällt, wenn nexusd das Image noch hat. **Daten werden nicht zurückgesetzt**; der Plan sagt es. Wiederherstellen von Daten geht über die Sicherungen der Umgebung.

## Fehler und was sie bedeuten

| Meldung | Was tun |
|---|---|
| Der Server hat diesen Stack nicht freigegeben (`stack.not_approved`) | Den angezeigten Befehl `sudo opennexus stacks approve …` auf dem Server ausführen. Grund steht dabei: nicht gelistet, Liste fehlt oder unbrauchbar, Repository oder Schlüssel weichen ab. Nach einem neuen Schlüssel muss neu freigegeben werden. |
| Die Ref ist nicht erlaubt (`stack.ref_not_allowed`) | Die Ref passt nicht zur freigegebenen Regel. Ref im Panel ändern oder auf dem Server mit der gewünschten Regel neu freigeben. |
| Images nicht freigegeben (`stack.image_not_approved`) | Der angezeigte Befehl `sudo opennexus images approve …` mit den genannten Digests. |
| Variablen fehlen (`stack.variables_missing`) | Die genannten `dienst.NAME` im Reiter „Variablen“ eintragen. Ein leerer Wert zählt als gesetzt. |
| Host-Key von GitHub passt nicht (`stack.host_key_mismatch`) | **Nicht weitermachen.** Nichts wurde geladen. Prüfen Sie das ausserhalb des Panels; ein Schlüsselwechsel bei GitHub ist ein nexusd-Update. |
| Abruf fehlgeschlagen (`stack.fetch_failed`) | Meist ist der Schlüssel bei GitHub nicht eingetragen oder gehört zu einem anderen Repository. Der Grund (`git`, `timeout`, `no_compose_file`, …) steht dabei. |
| Bau fehlgeschlagen (`stack.build_failed`) | Dienst und Grund stehen dabei; das Bau-Protokoll steht im Auftrag. `build:`-Hosts außerhalb der Registries gehören in `buildHosts`. |
| Der Server ist für Stacks nicht eingerichtet (`stack.not_configured`) | `--stack-fetch-image` (und für Builds `--stack-build-image`) fehlen bei `host-setup.sh`. |
| Zurückgerollt (`stack.rolled_back`) | Die neue Revision wurde nicht gesund. Die alte läuft weiter. Logs der genannten Dienste ansehen. |

## Beispiel: PROXCLOUT/ClientPortal

Acht Dienste, ein gerouteter Dienst `edge` auf Port `8080`, drei Domains auf dieser Route, Branch `opennexus`, `compose.yaml` in der Wurzel, viele `${VAR}`:

1. Stack „clientportal“ anlegen: Repository `git@github.com:PROXCLOUT/ClientPortal.git`, Ref `opennexus`.
2. Den Schlüssel bei GitHub eintragen (nur lesend), dann auf dem Server den angezeigten `opennexus stacks approve`-Befehl ausführen.
3. „Ref prüfen“. Die Images des Portals und `postgres`/`redis` mit **einem** `sudo opennexus images approve …` freigeben (Befehl aus dem Panel), erneut prüfen.
4. Variablen je Dienst eintragen (der `.env`-Block lässt sich je Dienst einfügen). Die Zuordnung der Pflichtvariablen zu den Diensten steht in der [Prüfung der Vorlage](../../store/vorlagen/clientportal/pruefung.md); das Panel zeigt dieselben Namen unter „Pflicht“.
5. Route: Dienst `edge`, Port `8080`. Ausgang: Mail-Server und die öffentliche Anmelde-Domain. Drei Domains eintragen und bestätigen.
6. „Ausrollen“, Plan prüfen, bestätigen. Nextcloud braucht beim ersten Start mehrere Minuten (`start_period`), Keycloak bis zu zwei.

Plane (`docs/store/vorlagen/plane/compose.yaml`) geht ebenso; geroutet ist der Dienst `proxy`.

## Löschen

„Stack löschen“ zeigt zuerst den Plan. Standard: Instanzen, Netz und Routen verschwinden, der Deploy-Key auf dem Server wird gelöscht, **die Datenträger bleiben** (abgehängt). Nur mit dem Haken „Auch die Daten löschen“ und der Eingabe des Stack-Namens werden sie nach einem Schnappschuss gelöscht. Die Domains bleiben ohne Route stehen. Danach liegt es bei Ihnen:

- bei GitHub den Deploy-Key entfernen (*Settings → Deploy keys*),
- auf dem Server `sudo opennexus stacks revoke st-<kennung>` ausführen (nexusd hält laufende Instanzen des Stacks dann innerhalb von fünf Minuten an, falls noch welche liefen).

## Sicherheit in Kürze

- Nur Betreiber: Ansehen (`stack.read`) alle Betreiberrollen, Anlegen, Ändern und Ausrollen (`stack.manage`) **nur der Administrator** der Betreiberorganisation (die Rechte lassen sich nicht an Support oder Technik vergeben); jede Änderung verlangt eine frische Bestätigung; alles im Audit-Protokoll (nie ein Wert einer Variable).
- Drei Schlüssel müssen passen: Modul an, Betreiberrolle und die **Freigabe auf dem Server**, die nur ein Mensch mit `sudo` setzt.
- Git läuft nie auf dem Host und nie in nexusd, sondern in einer Wegwerf-Instanz; der Schlüssel liegt nur dort und nur für die Dauer des Abrufs.
- Restrisiken (Werte stehen im Klartext in der Incus-Datenbank und deren Sicherungen; feindliche Image-Tests stehen aus) stehen in [ADR-0030, Abschnitt 8](../../decisions/adr-0030-compose-stacks-aus-git.md).

## Updates des Panels

Das Modul ändert nichts an Installation und Aktualisierung: die neue Datenbank-Migration legt nur Tabellen an (und prüft vorher, ob sie schon da sind), das Modul ist ab Werk aus, und `host-setup.sh` braucht keine neuen Pflicht-Optionen. Ein Panel-Update über `install.sh` oder das Panel (`opennexus update`) läuft wie bisher.
