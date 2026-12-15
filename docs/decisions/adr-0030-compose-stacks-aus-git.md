# ADR-0030: Eigene Compose-Stacks aus privaten Git-Repositories (nur Betreiber)

| | |
|---|---|
| Status | **angenommen (2026-12-09)**. Der Betreiber hat alle Empfehlungen und alle Empfehlungen der offenen Entscheidungen 1 bis 10 übernommen (Abschnitt „Entscheidungen des Betreibers“). Umsetzung phasenweise: Verträge (Abschnitt 9), Phase-0-Spike und die reinen Code-Teile von Phase 1 (`internal/compose`, `internal/stackapprove`, `nexusd stacks`) beginnen; das Incus-Backend (Stack-Netz, Build, Deploy) folgt nach den Messwerten des Spikes. Sicherheitsprüfpunkt D steht aus. **Stand 2026-12-13, P1a umgesetzt:** `stack.key.*`, `stack.approvals.list`, Stack-Netz, Firewall (Host und nexusd) und Deploy von Stacks mit gezogenen Images (Status, Logs, Start, Stopp, Neustart, Löschen, Rückfall) mit Mock-Tests; Messwerte des Spikes befolgt (Abweichungen: `oci.entrypoint` trägt den ganzen Befehl als eine Zeichenkette mit Anführungszeichen, Incus 7.0.2 hat kein `oci.cmd`; „nicht umgesetzt“ meldet `backend.error` mit `params.reason`). **Stand 2026-12-13, P1b umgesetzt (Mock-Tests):** Fetch in der Wegwerf-Instanz mit gepinntem Host-Key, `stack.inspect`, Bau mit kaniko, Loopback-Registry in nexusd mit `certs.d`-Symlink aus `host-setup.sh`, Bindung gebauter Images an Stack und Commit, Schlüssel-Probe. Abweichungen: eigene Brücke je Auftrag statt `nexusbr0`; Plattform-Images sind Pflicht-Optionen ohne Standardwert (der Betreiber gibt die Digests frei). Messungen auf dem echten Host stehen aus (kaniko unter `no_new_privs`, Registry mit Symlink in den Zustand, Fetch mit Deploy-Key gegen ein privates Repository). **Stand 2026-12-15, P2 umgesetzt (Mock-Tests):** Modul `stacks` (Standard aus), Stack-Entität mit Revisionen und Variablenspeicher, Panel-Bereich „Stacks“ (Assistent mit Schlüsselkarte, Serverfreigabe-Befehl, „Ref prüfen“, Dienste, Variablen, Domains, Netz, Volumes, Logs, Verlauf, Zurückrollen, Löschen), Aufträge `stacks.*`, Fehlerabbildung mit genauen Befehlen. Abweichungen: Kontingent wird angezeigt, nicht hart erzwungen; Projekt-Schalter „Eigene Stacks erlaubt“ und Webhook-Auslöser (Phase 3) fehlen; Auslöser ist nur der Knopf. Offen: Messungen auf dem echten Host (Zabbly-Incus 7.0.2). Auf echtem Host ungetestet |
| Datum | 2026-12-09 |
| Konfidenz | `[Wahrscheinlich]` für Richtung, Zielgruppe und Vertrauensanker; `[Geraten]` für den Builder ohne Docker-Daemon, die lokale Image-Ablage für Incus, DNS im Stack-Netz und den Backup-Pfad der Volumes (alles Phase 0) |
| Baut auf | [ADR-0002](adr-0002-cell-per-project.md) (Zelle pro Projekt), [ADR-0010](adr-0010-project-layer-fortress.md) / [ADR-0011](adr-0011-environments-security-contracts.md) (Umgebung = Zelle, Zellen sehen sich nicht), [ADR-0017](adr-0017-pruefpunkt-1-entscheidungen.md) (Snapshot vor Datenvernichtung), [ADR-0021](adr-0021-operator-roles-content-access.md) (Betreiberrollen), [ADR-0023](adr-0023-ssh-gateway-reverse-proxy.md) / [ADR-0024](adr-0024-database-local-only-external-optin.md) (nichts öffentlich ohne ausdrückliche Freigabe), [ADR-0028](adr-0028-container-workloads.md) (OCI-Dienste, Reduktion V7, BC-04-Freigabeliste) |
| Ersetzt | Den Satz „Compose läuft in einer **Engine pro Zelle**“ in ADR-0002 (wie in ADR-0028 Abschnitt 6 angekündigt): Compose wird **übersetzt**, es gibt keine Engine. |
| Verträge | [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md) (`workload.deploy` `runtime: compose`, `compose.check`, neu `stack.*`), [contracts/openapi.yaml](../../contracts/openapi.yaml), [contracts/security-rules.md](../../contracts/security-rules.md) (`compose.*`, neu `stack.*`), [contracts/i18n.md](../../contracts/i18n.md) |
| Prüfberichte | [Prüfpunkt B/C Container](../security/reviews/2026-12-pruefpunkt-b-c-container.md), [Härtung/PQC/Minimierung](../security/reviews/2026-12-haertung-pqc-minimierung.md), [Risikoliste](../security/risikoliste.md) (R-26, R-27, R-34 bis R-38) |

## Anforderung des Betreibers (2026-12-09, oberste Priorität)

Der Betreiber will **eigene `docker-compose`-Stacks aus seinen privaten GitHub-Repositories** auf seinem Server betreiben und im Panel verwalten (anlegen, ausrollen, Logs, Neustart, zurückrollen, löschen). Kunden bekommen weiterhin **nur Vorlagen des Betreibers** (ADR-0028, Phase 1). Leitlinie: wenige Funktionen, alles Nötige, so sicher wie möglich.

## Kontext (Ist-Stand, geprüft 2026-12-09 auf `main` `ac854b7`)

- **Control Plane:** `ServiceSpec` nimmt Apps mit `build: dockerfile|compose|auto`, `composeFile` (Standard `compose.yaml`) und Git-Quelle (`https://` oder `ssh://`, Branch/Tag/Commit, Ref-Prüfung) an (`components/control-plane/src/Service/ServiceSpec.php`). `DeployRunner` ruft für Git-Apps `build.run` auf und dann `workload.deploy` mit `runtime: compose` (`components/control-plane/src/Service/DeployRunner.php`). Es gibt **keine Zugangsdaten für Git**: private Repositories gehen heute nicht.
- **nexusd:** Das Incus-Backend antwortet für `dockerfile`, `compose`, `image`-Apps aus Git und `catalog` mit „not implemented“ (`components/nexusd/internal/backend/incus/workload.go`, Kopfkommentar); `build.run` ist im Incus-Backend nicht umgesetzt (`backend.Unsupported`). Vorhanden ist die Regelprüfung `compose.check` (`compose.no_privileged`, `no_host_network`, `no_host_mounts`, `no_added_caps`, `no_public_db_ports`; YAML ohne Anker/Aliase/Merge-Keys/Duplikate/Tabs, sonst `args.invalid`).
- **Container-Dienste (ADR-0028)** laufen als **unprivilegierte Incus-7.0.2-OCI-Instanzen** mit opaken Namen (`s-<zufall>`), Eigentum in `user.opennexus.parent/.service/.kind`, Konfiguration nur aus einer Allowlist, fester Reduktion V7 (`lxc.cap.keep` → `CapBnd 0xa00405fb`, `raw.seccomp`, `user.max_user_namespaces=0`), NIC auf `nexusbr0` mit `security.port_isolation=true`, statischer Adresse, Ausgang `strict` aus der **Eltern-Zelle** (einzige Quelle der Wahrheit für Ausgang und Quarantäne), Volumes als Incus-Custom-Volumes mit Pflichtgröße und genau einer Instanz je Volume, Digest-Pflicht, **knotenlokaler root-eigener Freigabeliste** `/etc/opennexus/approved-images` (BC-04, `sudo opennexus images approve`), kein Docker-Daemon.
- **Offene Lücken, die hier mitgelten:** i386-Socket-Lücke (BC-30/R-38, nur durch den Modulblock geschlossen; nexusd verweigert Image-Dienste bei roter Basisprüfung `kernel.modules_blocked`), Incus-Pull ohne Ausgangsbegrenzung (R-35), DNS der Dienste über dnsmasq (R-36), Host entpackt Images als root und **feindliche Image-Tests stehen aus** (R-34), Env-Werte im Klartext in der Incus-Datenbank (R-34).
- **Modulschalter** gibt es (`components/control-plane/src/Module/Modules.php`, HP-10): ausgeschaltete Module antworten `404 module.disabled`, Jobs laufen nicht, Operationsfamilien werden im nexusd-Client verweigert.
- **Öffentliche Webhook-Eingänge** gibt es bereits als Muster (`components/control-plane/src/Integration/Inbound/HookController.php`: feste Reihenfolge, Ratenlimit, Größe, Signatur in konstanter Zeit, Payload ist nur Daten).

## Entscheidung

### 1. Wer darf es nutzen

**Empfehlung: drei Schlüssel, alle Pflicht.**

1. **Modulschalter „Eigene Container-Stacks“** (`Modules::STACKS = 'stacks'`), **Standard aus**, setzt `containers` voraus. Aus: API-Routen `404 module.disabled`, Jobs `stack.*` laufen nicht, der nexusd-Client verweigert die Familie `stack.*` und `workload.deploy` mit `runtime: compose`.
2. **Nur Betreiberrollen** (`owner`, `admin` der Betreiber-Organisation, ADR-0021) legen Stacks an, ändern und rollen sie aus; jede ändernde Aktion mit Reauth. **Kunden nie**: es gibt keinen Pfad in der Kunden-API (`stack.operator_only`, 403), auch nicht über Vorlagen. Stacks nur in Projekten, die der Betreiber je Projekt ausdrücklich freischaltet („Eigene Stacks erlaubt“, Projekt-Einstellung, Reauth, Audit) und nur in Umgebungen der Stufe `standard` (VM-Stufe: `container.runtime_unsupported_tier`, wie ADR-0028 1.3).
3. **Knotenlokaler Anker (wie BC-04):** Ein Stack läuft auf einem Server nur, wenn er in der root-eigenen Datei **`/etc/opennexus/approved-stacks`** steht (Abschnitt 2.4). Die Control Plane kann diese Datei weder schreiben noch umgehen. Damit hält das Modell auch gegen eine kompromittierte Control Plane oder ein übernommenes Betreiberkonto im Panel (gleiche Begründung wie BC-04 Variante b).

Verworfen: „jeder Projektinhaber per Opt-in“ (macht aus dem Betreiberwerkzeug ein Kundenmerkmal mit freien Images, Builds und Mandantencode als Userns-root; widerspricht ADR-0028 Entscheidung 9 und der Produktlinie).

### 2. Git-Zugang

#### 2.1 Deploy-Key je Repository, erzeugt **auf dem Server**

- Je Stack ein **Ed25519-Deploy-Key, nur lesend**, den der Betreiber in GitHub unter *Settings › Deploy keys* einträgt („Allow write access“ **aus**). Ein Key gilt für genau ein Repository; GitHub lässt denselben Key nicht an zwei Repositories zu.
- **Empfehlung: nexusd erzeugt den Schlüssel** (`stack.key.create`), der private Teil **verlässt den Server nie**: `/var/lib/opennexus/stacks/<stackId>/deploy_key` (root, `0600`, Verzeichnis `0700`). Das Panel bekommt nur öffentlichen Schlüssel und Fingerabdruck. Auf einem Mehrknoten-Server (ADR-0029) liegt der Key auf dem Node des Projekts (ein Projekt = ein Node, ADR-0011).
  - Alternative (Auftragstext): Panel erzeugt den Key und speichert ihn mit `Secrets` verschlüsselt. **Nicht empfohlen**: der Geheimnis-Schlüssel liegt im Web-Prozess (B-17, R-26/R-31), und eine kompromittierte Control Plane hätte Lesezugriff auf alle privaten Repositories des Betreibers.
- **Keine Tokens mit breitem Umfang** (kein Personal Access Token, kein OAuth, keine GitHub App in diesem Schritt): ein Deploy-Key ist das kleinste Recht, das GitHub kennt.
- Löschen des Stacks löscht den Key auf dem Server; das Panel erinnert daran, ihn auch in GitHub zu entfernen. Neuer Key: `stack.key.rotate` (alter Key bleibt bis zur Bestätigung „neuer Key funktioniert“).

#### 2.2 Transport und Host-Key-Pinning

- Nur `ssh://git@github.com/<owner>/<repo>.git` (bzw. `git@github.com:<owner>/<repo>.git`, normalisiert). Andere Hosts erst mit eigener Pin-Tabelle (offene Entscheidung 6).
- **Host-Key gepinnt**, mitgeliefert in nexusd und `host-setup.sh` als `known_hosts`-Zeile für den Ed25519-Host-Key von github.com (Fingerabdruck laut GitHub-Dokumentation `SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU`, **vom Menschen außerhalb des Kanals zu bestätigen**). Nur dieser Schlüsseltyp; kein TOFU, kein `accept-new`. Abweichung: `stack.host_key_mismatch` (502), Ereignis Kategorie `security`. Ein Schlüsselwechsel bei GitHub ist ein nexusd-Update, keine Laufzeiteinstellung.
- Git läuft **nie auf dem Host und nie in nexusd**, sondern in der **Wegwerf-Build-Instanz** (Abschnitt 4.2), mit festem Argumentvektor: `git -c protocol.allow=never -c protocol.ssh.allow=always -c core.hooksPath=/dev/null -c submodule.recurse=false fetch --depth=1 --no-tags origin <commit>`, `GIT_SSH_COMMAND=ssh -i <key> -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=<pin> -o KexAlgorithms=sntrup761x25519-sha512@openssh.com,mlkem768x25519-sha256,curve25519-sha256` (hybrid bevorzugt, klassischer Rückfall nur, weil GitHub ihn ggf. noch braucht; Phase 0 misst, was github.com anbietet). Der Key wird per Incus-Datei-API mit `0400` in die Build-Instanz gelegt und mit ihr vernichtet. Keine Submodule, kein Git LFS (MVP), Größengrenze des Fetch (Abschnitt 4.3).
- Ausgang der Build-Instanz während des Fetch: nur `github.com:22` (exakte Adressen zur Laufzeit aufgelöst; GitHub nutzt mehrere Adressen, Phase 0 prüft, ob `parseAllow` reicht oder die veröffentlichten Bereiche nötig sind).

#### 2.3 Ref-Pinning und Commit-Bindung

- Der Stack hat **genau eine Ref-Regel**: Branch (`refs/heads/main`, folgt dem Branch), Tag (`refs/tags/v*`, Muster) oder fester Commit. Jeder Deploy löst die Ref **zuerst** zu einer **Commit-SHA** auf (`git ls-remote` in der Build-Instanz); ab da arbeitet alles nur mit der SHA. Die Revision des Stacks ist `(commit, sha256 der Compose-Datei, Satz der Image-Digests, Version der Variablen)`.
- nexusd prüft, dass der Commit **von der freigegebenen Ref erreichbar** ist (bei Branch: aktueller Kopf oder Vorfahre; bei Tag: Ziel eines passenden Tags; bei Commit: gleich). Ein Rollback auf eine ältere Revision ist erlaubt, weil Vorfahren erreichbar sind.
- **Signierte Commits: optional, empfohlen ab Phase 3.** Steht in der Freigabezeile `signers <datei>`, verlangt nexusd `git verify-commit` mit SSH-Signaturen gegen die root-eigene `allowed_signers`-Datei; ohne gültige Signatur `stack.commit_unsigned` (403). Das schützt auch gegen ein übernommenes GitHub-Konto ohne Signierschlüssel.

#### 2.4 Freigabe des Stacks auf dem Server (Vertrauensanker)

- Datei **`/etc/opennexus/approved-stacks`**, gleiche Regeln wie `approved-images` (root-eigen, nicht für Gruppe/andere schreibbar, kein Symlink, ≤ 1 MiB, unbrauchbar = leer, jede Prüfung liest neu). Zeile:
  `stack <stackId> repo ssh://git@github.com/<owner>/<repo>.git ref <ref-regel> key <SHA256-Fingerabdruck> [signers /etc/opennexus/stack-signers/<stackId>]`
- Geschrieben **nur** per `sudo opennexus stacks approve <stackId> --repo … --ref …` (Konsolenbefehl von nexusd, keine Operation). Der Befehl liest den Fingerabdruck **selbst** aus der Key-Datei des Servers (nicht aus dem Panel), zeigt Repository, Ref und Fingerabdruck und fragt nach. Das Panel zeigt den fertigen Befehl zum Kopieren und den Stand (`approved|pending|insecure`). `revoke` hält laufende Stack-Instanzen beim nächsten Abgleich an (≤ 5 Minuten, nie löschen), wie BC-04.
- **Warum Repository-Ebene und nicht je Commit:** Der Betreiber ist Eigentümer des Repositorys; ein `sudo` je Push wäre Reibung ohne Gewinn gegen das Bedrohungsbild „kompromittierte Control Plane“ (die kann nur Commits der freigegebenen Ref wählen, die der Betreiber selbst gepusht hat). Gegen ein übernommenes GitHub-Konto hilft die Signaturpflicht (2.3), nicht ein Commit-Pin.

#### 2.5 Auslöser des Deploys

| | Manuell (Knopf „Ausrollen“) | Polling | Webhook von GitHub |
|---|---|---|---|
| Neue Angriffsfläche | keine | Build-Instanz alle n Minuten (Last, Key-Nutzung) | öffentlicher Endpunkt (Panel ist ohnehin öffentlich hinter dem Edge) |
| Vertrauen | Betreiber mit Reauth | keine Bewertung nötig | Webhook trägt **kein** Vertrauen: er sagt nur „schau nach“ |
| Aufwand | klein | mittel | mittel (HMAC-Geheimnis je Stack, `X-Hub-Signature-256`) |

**Empfehlung:** MVP **nur manuell** (plus „Ref prüfen“ zeigt die neue Commit-SHA und den Diff der Compose-Datei). Phase 3: **Webhook optional je Stack, Standard aus**, über das vorhandene Muster des `HookController` (eigener Pfad `/hooks/stack/<zufall>`, Ratenlimit, ≤ 64 KiB, HMAC SHA-256 in konstanter Zeit, nur Ereignis `push` auf die freigegebene Ref, Payload wird bis auf den Ref-Namen ignoriert; nexusd löst die Ref selbst auf). Schalter „automatisch ausrollen“ nur zusammen mit Signaturpflicht empfohlen. Polling nur als Rückfall, wenn das Panel nicht öffentlich erreichbar ist (offene Entscheidung 3).

### 3. Compose-Teilmenge (fail-closed, in nexusd geprüft)

**Grundsatz:** nexusd parst die Compose-Datei in Go in ein **striktes, getyptes Modell**; jeder Schlüssel, der nicht ausdrücklich unterstützt ist, führt zu `policy.violation` mit Regel `compose.unsupported_key` und Pfad. Die Control Plane prüft dasselbe vorab für die Anzeige, **maßgeblich ist nexusd** („jede Schicht hält allein“). Geltende YAML-Regeln bleiben (≤ 256 KiB, keine Anker/Aliase/Merge-Keys/Duplikate/Tabs). Top-Level-`x-*`-Erweiterungen werden ignoriert, **außer** `x-opennexus` (Abschnitt 3.3). Für Stacks gibt es **keine `policyExceptions`**.

**Variablen-Interpolation:** `${VAR}` und `${VAR:-default}` nur in Werten von `environment`; Quelle ist ausschließlich der Variablenspeicher des Stacks (Abschnitt 5), nie eine `.env` aus dem Repository, nie die Umgebung des Servers. `$` an jeder anderen Stelle (Image, Ports, Pfade, Befehle): `compose.interpolation_forbidden`.

#### 3.1 Unterstützt

| Schlüssel | Abbildung |
|---|---|
| `services.<name>` | Name `^[a-z][a-z0-9-]{0,30}$`; höchstens **12 Dienste** je Stack (MVP); je Dienst eine OCI-Instanz (Abschnitt 4) |
| `image` | Referenz aus der Registry-Allowlist (ADR-0028: `docker.io`, `ghcr.io`, `registry.gitlab.com`, `quay.io`); Tag wird beim Deploy zum Digest aufgelöst; Freigabe nach Abschnitt 4.1 |
| `build` | `context` (relativer Pfad im Repository, normalisiert, kein `..`, kein URL-Kontext), `dockerfile`, `args` (keine Geheimnisse, Anzeige im Panel), `target`. Gebaut nach Abschnitt 4.2 |
| `command`, `entrypoint` | **Nur Listenform** (Exec-Argumentvektor; die String-Form wird nicht in eine Shell übersetzt: `compose.command_string`). Abbildung auf `oci.entrypoint` (Incus 7.0.2, `instance_oci_entrypoint`; Quoting-Semantik `[Geraten]`, Phase 0). Abweichung von ADR-0028 Phase 1 („kein Override“), weil es die eigenen Stacks des Betreibers sind |
| `environment` | Map oder Liste; Namen und Werte wie ADR-0028 (Regex, kein NUL/CR/LF, Grenzen); Abbildung nur auf `environment.<NAME>` |
| `env_file` | Wird **nie aus dem Repository gelesen**. Der Dateiname benennt einen **Variablensatz** im Panel (Abschnitt 5) |
| `ports` | Nur **Deklaration**. Kein Port wird durch Compose veröffentlicht. Im Panel weist der Betreiber je deklariertem Port zu: Route am Edge (HTTP/HTTPS, Domain), **typisierter öffentlicher Port** (DNAT, `port.set`, `MaxServicePorts`, reservierte Ports gesperrt) oder nichts. Datenbank-Ports nie öffentlich (`compose.no_public_db_ports`). `127.0.0.1:…`-Bindungen gelten als „nur intern“ |
| `expose` | Anzeige und Vorschlag für den TCP-Gesundheitscheck |
| `volumes` (Dienst) | Nur **benannte** Volumes `name:/pfad[:ro]` mit Top-Level-Eintrag ohne `driver`/`driver_opts`/`external`. Pfadregeln wie ADR-0028 2.1 |
| `volumes` (Top-Level) | Je Eintrag ein Incus-Custom-Volume, opaker Name, **Größe Pflicht** (`x-opennexus.volumes.<name>.size` oder Panel-Einstellung, Standard 5 GB), zählt ins Kontingent |
| `depends_on` | Kurzform und `condition: service_started|service_healthy`; bestimmt die Startreihenfolge; Zyklen: `compose.dependency_cycle` |
| `healthcheck` | `test` **nur Exec-Form** `["CMD", …]`; `interval`, `timeout`, `retries`, `start_period` (mit Ober- und Untergrenzen); `disable: true`. Ausführung per Incus-Exec mit festem Argumentvektor als Benutzer des Dienstes. `CMD-SHELL` wird abgelehnt (`compose.healthcheck_shell`, offene Entscheidung 5). Zusätzlich `x-opennexus.health: {http: <pfad>, port} | {tcp: port}` von außen (nexusd) |
| `restart` | `no`, `always`, `on-failure[:n]`, `unless-stopped`; umgesetzt von nexusd mit Backoff und Schleifenbegrenzung (Abschnitt 7) |
| `user` | Nur numerisch `uid[:gid]` → `oci.uid`/`oci.gid` (Gruppe immer ausdrücklich, Phase-0-Befund „Gruppe 0“) |
| `working_dir` | `oci.cwd` |
| `networks` | Fehlt oder alle Dienste in **einem** Netz; `aliases` erlaubt (werden DNS-Namen). Mehrere Netze, `external`, `driver`, `ipam`, `ipv4_address`: abgelehnt |
| `deploy.resources.limits` (`cpus`, `memory`), `mem_limit`, `cpus` | harte Grenzen der Instanz; fehlen sie, gilt der Standard des Panels; Summe zählt ins Kontingent |
| `stop_grace_period`, `stop_signal` | Stop-Zeitgrenze (≤ 120 s) und Signal aus fester Liste |
| `labels`, `container_name`, `pull_policy`, `tty`, `stdin_open`, `init` | ignoriert, im Panel als „ignoriert“ angezeigt (sicherheitsneutral) |

#### 3.2 Ausdrücklich abgelehnt (Regel-ID in Klammern)

`privileged` (`compose.no_privileged`); `cap_add` (`compose.no_added_caps`); `network_mode` jeder Art, `pid`, `ipc`, `uts`, `userns_mode`, `cgroup` (`compose.no_host_network` bzw. `compose.host_namespace`); `devices`, `device_cgroup_rules`, `gpus`, Bind-Mounts mit Host-Pfad, relative Bind-Mounts (`./x:/y`), Docker-Socket, `volumes_from`, `tmpfs`, `driver_opts.device` (`compose.no_host_mounts`); `security_opt`, `sysctls`, `ulimits`, `oom_kill_disable`, `oom_score_adj`, `cgroup_parent`, `runtime`, `isolation`, `storage_opt`, `shm_size` (`compose.security_override`); `extra_hosts`, `dns`, `dns_search`, `dns_opt`, `mac_address`, `hostname`, `domainname`, `links`, `external_links` (`compose.network_override`); `platform` ≠ `linux/amd64` (`compose.platform`); `deploy.replicas` > 1, `scale` (`compose.replicas`); `secrets`, `configs`, `profiles`, `extends`, `include` (`compose.unsupported_key`, teils Phase 3); `build.network`, `build.ssh`, `build.secrets`, `build.additional_contexts`, `build.extra_hosts`, `build.privileged`, `build.entitlements`, Remote-`context` (`compose.build_override`); ein Volume in **zwei** Diensten (`compose.volume_shared`, ADR-0028: eine Instanz je Volume); `cap_drop` und `read_only` (verschärfend, aber MVP ohne Umsetzung: `compose.unsupported_key`, Phase 3 als „nur enger“ umsetzbar).

#### 3.3 `x-opennexus` (optional, von nexusd gelesen)

`x-opennexus: {volumes: {<name>: {size: "10GiB"}}, services: {<name>: {health: {http: "/health", port: 8080} | {tcp: 6379}, web: {port: 8080}}}}`. Nur diese Schlüssel; alles andere `compose.unsupported_key`. Sie sind Vorschläge; die Zuordnung von Route und Ports bestätigt der Betreiber im Panel.

### 4. Abbildung auf Incus

- **Stack = Gruppe von Dienst-Instanzen einer Umgebung.** Die **Eltern-Zelle bleibt Anker** für Eigentum, Ausgang, Quarantäne, Kontingent (ADR-0028). Jeder Compose-Dienst wird **eine OCI-Instanz** mit der unveränderten Härtung von ADR-0028 (Allowlist, V7-Reduktion, isolierte Idmap, kein Nesting, Standard-AppArmor, explizite Profile). Zusätzliche nexusd-Schlüssel: `user.opennexus.stack=<stackId>`, `user.opennexus.revision`, `user.opennexus.compose_service` (nur Anzeige; Berechtigung wird nie aus Namen abgeleitet, Parent-Prüfung bei jeder Operation bleibt).
- **Netz je Stack:** ein von nexusd verwaltetes Incus-Bridge-Netz mit opakem Namen (`n-<zufall>`), eigenes kleines Subnetz aus einem Pool (z. B. /27), `ipv4.nat=false`, kein IPv6 (MVP), statische Adressen je Instanz, MAC-/IP-Filter. Die Dienst-NIC liegt **nur** an diesem Netz (nicht an `nexusbr0`). Begründung: `security.port_isolation` auf `nexusbr0` verhindert gerade den Verkehr zwischen Instanzen; ein eigenes Netz je Stack bildet das Compose-Standardnetz ab, ohne die Isolation der Zellen zu lockern.
  - **Innerhalb des Stacks** ist Verkehr frei (wie Compose). Härtung „nur deklarierte Ports“ per nft `bridge`-Familie ist Phase 3.
  - **Zwischen Stacks, zu Zellen, zum Host, zu Plattformzellen:** gesperrt (nft, eine Transaktion zusammen mit Zelle und allen Instanzen, Regeln vor dem Start; ADR-0028 Abschnitt 2 gilt unverändert).
  - **Edge → Dienst:** nur für die im Panel zugewiesene Route, Upstream-Adresse löst nexusd selbst auf. **DNAT** nur für typisierte öffentliche Ports.
  - **Ausgang:** `strict` aus der Eltern-Zelle plus die Ausgangsliste des Stacks (exakte Hosts, Betreiber pflegt sie im Panel); Port 25 nie.
  - Die Prüfung in `ocicfg.go` (NIC muss an `b.Network` mit `port_isolation` hängen) wird für Stack-Instanzen um „NIC am eigenen Stack-Netz laut `user.opennexus.stack`“ erweitert; jede andere NIC bleibt `container.config_forbidden`.
- **Namensauflösung über den Dienstnamen:** Das Stack-Netz bekommt von nexusd erzeugte DNS-Einträge im dnsmasq **dieses** Netzes: `host-record=<dienst>,<ip>` je Dienst und Alias, `no-resolv`, Weiterleitung **nur** für Domains der Ausgangsliste (`server=/<domain>/<upstream>`), sonst `NXDOMAIN`. Das schließt R-36 (DNS-Tunnel, Abfrage fremder Instanznamen) für Stacks. Der Netz-Schlüssel `raw.dnsmasq` ist nexusd-eigen und nie vom Aufrufer setzbar (Prüfpunkt D). `[Geraten]`: Incus 7.0.2 übernimmt diese Zeilen für ein verwaltetes Bridge-Netz; Rückfall: nexusd schreibt `/etc/hosts` der Instanz vor dem Start per Datei-API (Symlink-Ziel bleibt im Container, Phase-0-Test).
- **Opake Namen** für Instanzen, Volumes, Netze; der Compose-Dienstname erscheint nur in DNS und Anzeige.

#### 4.1 Gezogene Images (z. B. `postgres:16`, `redis:7`)

- Beim Deploy löst nexusd jedes `image` über den vorhandenen Registry-Client (`image.resolve`) zum **Digest** auf; danach wird nur per Digest gezogen und nachgeprüft (ADR-0028 Abschnitt 3, `image.digest_mismatch`). Größen-, Layer- und Zeitgrenzen gelten.
- **Freigabe als Satz, gleicher Anker wie BC-04:** Fehlen Digests in `/etc/opennexus/approved-images`, endet der Deploy mit `image.not_approved` (403) und dem **Satz** der fehlenden Schlüssel. Das Panel zeigt **einen** Befehl:
  `sudo opennexus images approve '<registry/name@sha256:…>' '<…>' …`
  `images approve` nimmt künftig mehrere Schlüssel, zeigt sie als Tabelle und den **Satz-Hash** (SHA-256 über die sortierten Schlüssel) und verlangt dessen letzte acht Zeichen (BC-23-Schutz für den Satz; `--yes` wie bisher). Keine neue Datei, kein neuer Schlüssel, keine Operation, die freigibt.
- **Updates:** „Image-Updates prüfen“ löst die Tags erneut auf und zeigt den Digest-Diff; ein neuer Digest braucht eine neue Freigabe und einen neuen Deploy. **Nie automatisch.**
- Private Registries: nicht im MVP (ADR-0028 Entscheidung 4 bleibt; offene Entscheidung 7).

#### 4.2 Eigene Builds (`build:`) ohne Docker-Daemon

- **Ort:** eine **Wegwerf-Build-Instanz** je Build (`b-<buildId>`, wie `build.run` im Vertrag), **unprivilegierter Incus-Systemcontainer** mit eigener isolierter Idmap, **ohne Nesting**, ohne Geheimnisse der Laufzeit, ohne Volumes, auf `nexusbr0` mit Port-Isolation, niedrige CPU-/IO-Priorität, Warteschlange ein Build je Node (`build.queue_full`). Nach dem Build wird sie gelöscht (auch bei Fehlschlag, Zeitüberschreitung, OOM).
- **Werkzeug `[Geraten]`, Phase-0-Spike mit drei Kandidaten**, gewählt wird der erste, der in diesem Rahmen ohne Nesting läuft:
  1. **BuildKit rootless** mit `--oci-worker-no-process-sandbox` (keine verschachtelten Benutzer-Namespaces; `RUN`-Schritte laufen ohne eigenen Sandkasten in der Wegwerf-Instanz, was dort hinnehmbar ist);
  2. **Buildah** `--isolation chroot` mit `vfs`/`overlay` als root der Instanz;
  3. ein gepflegter Fork von **Kaniko** (das Original ist nach Kenntnis des Prüfers archiviert, **[unsicher]**).
  Das Werkzeug kommt als **gepinntes, signiertes Plattform-Image** mit dem Release (nicht aus dem Internet zur Laufzeit). Keine Docker-Engine, kein Socket.
- **Netz beim Build:** nur `github.com:22` (Fetch, Abschnitt 2.2), die OCI-Registries der Allowlist (Basis-Images) und eine **Paketquellen-Liste** des Stacks (Standard: `deb.debian.org`, `security.debian.org`, `dl-cdn.alpinelinux.org`, `registry.npmjs.org`, `pypi.org`, `files.pythonhosted.org`, `proxy.golang.org`; Betreiber kann ergänzen). Nie interne Netze, Panel, nexusd, Metadatendienst. DNS nur für diese Namen.
- **Ergebnis:** ein OCI-Image-Layout, dessen Digest nexusd berechnet. **Ablage für Incus `[Geraten]`:** nexusd stellt gebaute Images über einen **schreibgeschützten OCI-Distribution-Endpunkt nur auf Loopback** bereit (unveränderlich, nur per Digest, nur gebaute Images dieses Nodes; Muster wie die lokale Registry von `oci-hostile-images.sh`), Incus zieht per `opennexus-local:<stack>/<dienst>@sha256:…`. Phase 0 klärt http vs. selbstsigniertes https und ob Incus das ohne Zusatzpakete kann.
- **Freigabe selbst gebauter Images — Empfehlung: keine Digest-Freigabe je Build.** Der Digest ist vorher unbekannt und ändert sich mit jedem Build; eine Freigabe je Push wäre ein `sudo` je Commit. Stattdessen gilt die **Stack-Freigabe** (2.4) als Anker: nexusd baut nur aus Commits, die es **selbst** aus dem freigegebenen Repository und der freigegebenen Ref geholt hat, und markiert das Ergebnis mit `stack=<stackId>, commit=<sha>`; ein gebautes Image darf **nur von diesem Stack** gestartet werden und ist sonst `image.not_approved`. Damit kann die Control Plane kein fremdes Image unterschieben. **Basis-Images aus `FROM`** werden vom Builder aufgelöst und mit Digest in der Provenienz und SBOM festgehalten und im Panel angezeigt; Pflicht zur Freigabe auch dieser Digests ist offene Entscheidung 4 (Empfehlung: MVP nur anzeigen, später Schalter „strikt“).
- **Voraussetzung:** Ein gebautes Image ist Inhalt aus dem Repository, den **`incusd` als root entpackt** (R-34). Builds werden erst freigeschaltet, wenn die **feindlichen Image-Tests** (ADR-0028 Phase 0 Punkt 5) bestanden sind.

#### 4.3 Grenzen

| | Standard | Höchstwert |
|---|---|---|
| Fetch (eine Revision, `--depth=1`) | 200 MB | 1 GB |
| Build-Zeit | 20 min | 60 min |
| Build-Speicher / -CPU / -Platte | 2 GB / 2 / 20 GB | Plan-Grenzen `buildMemoryMB`, `buildCpu`, `buildDiskGB` |
| Gebautes Image | 2 GB komprimiert, 8 GB entpackt, ≤ 127 Layer | wie ADR-0028 Abschnitt 3 |
| Dienste je Stack | 12 | offene Entscheidung |
| Compose-Datei | 256 KiB | 256 KiB |

Überschreitung: `build.timeout`, `build.oom`, `stack.fetch_too_large`, `image.too_large`; nie Auswirkung auf andere Zellen (Pflichttest wie N8).

### 5. Geheimnisse und Variablen

- **Variablenspeicher je Stack** in der Control Plane, Werte mit `Secrets` verschlüsselt, je Variable `geheim: ja|nein` und **Zuordnung zu Diensten** (`assignedTo`, N7; nexusd bekommt `env` je Dienst als `{"<dienst>": {KEY: wert}}`, wie heute im Vertrag). Variablensätze tragen den Namen der `env_file`-Datei (z. B. `.env`, `app.env`); einmaliger Import per Einfügen im Panel.
- **Repository-Dateien sind nie Geheimnisquelle.** Liegt im Commit eine `.env` (oder eine `env_file`-Datei), zeigt das Panel eine Warnung „Geheimnisse im Repository?“ und nutzt sie nicht.
- **Kein dauerhafter Klon auf dem Server.** Der Klon existiert nur in der Wegwerf-Build-Instanz und wird mit ihr gelöscht; nexusd behält nur die Compose-Datei der Revision (root, `0600`) und das gebaute Image.
- **Injektion** nur als `environment.<NAME>` der Instanz. Restrisiko unverändert: Werte stehen im Klartext in der Incus-Datenbank und deren Sicherungen (R-34); nie in Ereignissen, Logs, Antworten. Variablen ändern = `workload.restart` mit `env` je Dienst (kein neuer Build). Datei-Geheimnisse (`secrets:` als Datei unter `/run/secrets`) sind Phase 3.
- Build-Argumente (`build.args`) sind **keine** Geheimnisse und werden angezeigt; `build.secrets` ist abgelehnt.

### 6. Ausrollen und Zurückrollen

**MVP: Stopp-Start mit Rückfall, kein Null-Ausfall** (Null-Ausfall ist nicht verlangt und mit „eine Instanz je Volume“ für zustandsbehaftete Dienste nicht billig).

1. **Prüfen:** Ref → Commit, Fetch in der Build-Instanz, Compose parsen und validieren (`compose.check`), Stack-Freigabe (`stack.not_approved`), Basisprüfung (`host.modules_not_blocked`), Kontingent.
2. **Vorbereiten ohne Wirkung auf den laufenden Stack:** Images auflösen und Freigabe prüfen, bauen, ziehen, Digest nachprüfen. Fehler hier ändern nichts.
3. **Snapshot** aller Volumes des Stacks (ADR-0017-Muster, Bezeichnung mit Revision).
4. **Umschalten:** alte Instanzen stoppen (nicht löschen), neue Instanzen in `depends_on`-Reihenfolge anlegen und starten, Volumes umhängen, auf `service_healthy` warten, Gesundheit aller Dienste, `observeSeconds` (Standard 60) beobachten, dann Route bestätigen.
5. **Erfolg:** alte Instanzen löschen; die letzten **drei** Revisionen bleiben als Datensatz (Commit, Compose, Digests) für ein Zurückrollen erhalten (gebaute Images der letzten drei Revisionen bleiben lokal).
6. **Fehlschlag:** neue Instanzen stoppen und löschen, Volumes zurück an die alten Instanzen, alte starten; `outcome: rolled_back`. **Daten werden nicht automatisch zurückgesetzt** (eine Migration der neuen Version kann Daten geändert haben; das Panel bietet den Snapshot aus Schritt 3 zum Zurückspielen an, mit Bestätigung).
- **Zurückrollen** = Deploy einer der drei gespeicherten Revisionen (gleiche Pipeline, kein Build, wenn das Image noch da ist).
- Phase 3 (billig, empfohlen): **unveränderte Dienste** (gleicher Digest, gleiche Konfiguration, gleiche Variablen) werden nicht neu gestartet; zustandslose Dienste mit Route können blau/grün laufen.

### 7. Daten, Betrieb, Beobachtung

- **Volumes:** Incus-Custom-Volumes, opak, Pflichtgröße, Kontingent, eine Instanz je Volume, überleben jeden Deploy. **Löschen des Stacks** entfernt Instanzen, Netz, Routen, DNAT, Adressen, Deploy-Key und Freigabestatus; Volumes **bleiben** standardmäßig (abgehängt, sichtbar, 7 Tage), `purgeData` löscht sie nach automatischem Snapshot (ADR-0017) und ist eine zerstörende Aktion mit Reauth.
- **Sicherung (restic):** Stack-Volumes gehören zur Sicherung der Umgebung („einschließen oder verweigern“, ADR-0028 2.1). Ablauf: Volume-Snapshot → restic sichert den Snapshot (Pfad `[Geraten]`, ADR-0028 offene Entscheidung 7, Phase 0). Für Datenbanken ist der Snapshot absturzkonsistent; Phase 4: optionaler Dump-Schritt `x-opennexus.backup.dump` (Exec-Form, z. B. `["pg_dumpall","-U","postgres"]`, Ausgabe in das Volume). Wiederherstellen nur über die vorhandenen Wiederherstellungswege mit Snapshot des Ist-Stands.
- **Logs:** je Dienst im Panel (Incus-Konsolenlog, begrenzt, Steuersequenzen entfernt, ADR-0028), Filter nach Dienst und Revision; Build-Log der Revision (begrenzt, Geheimnisse nicht enthalten, weil keine im Build sind).
- **Status und Neustart:** je Dienst Zustand, Gesundheit, Neustarts; nexusd setzt `restart` um (Ereignis „Instanz gestoppt“ → Neustart mit Backoff 1 s … 5 min; mehr als **5 Neustarts in 10 Minuten** → angehalten, Ereignis, Panel-Hinweis). `boot.autostart` nur für `always`/`unless-stopped` und nie in Quarantäne.
- **Quarantäne der Eltern-Zelle** friert **alle** Stack-Instanzen ein, snapshottet Rootfs und Volumes, `boot.autostart=false` (ADR-0028 Abschnitt 2).
- **Kontingent:** Zelle + Summe aller Stack-Dienste (CPU, RAM, Root-Größe) + Volume-Größen (ADR-0028 Entscheidung 6). Die Control Plane rechnet vor dem Deploy, nexusd erzwingt je Instanz. Build-Grenzen zählen getrennt (Plan).
- **Terminal in einen Stack-Dienst:** wie ADR-0028 Abschnitt 4 (fester Vektor, `content.access`, Audit).

### 8. Bedrohungsmodell und Restrisiken

| Bedrohung | Wirkung mit diesem Entwurf | Rest |
|---|---|---|
| **Bösartiges oder übernommenes Repository** (fremder Push, übernommenes GitHub-Konto) | Code läuft in den Stack-Instanzen (Userns-root, V7-Reduktion) und im Builder; erreicht nur Stack-Netz, Ausgangsliste, eigene Volumes, eigene Variablen | Wer pusht, bekommt die Geheimnisse dieses Stacks. Gegen übernommenes Konto: Signaturpflicht (2.3), Auto-Deploy aus |
| **Kompromittierte Control Plane / übernommenes Panel-Konto** | Kann kein anderes Repository, keinen anderen Key, keine nicht freigegebenen Images nutzen (root-Dateien `approved-stacks`, `approved-images`); kann Commits der freigegebenen Ref ausrollen und Variablen ändern | Wie R-26: Variablen und Ausrollen bleiben in der Hand der Control Plane; BC-23: der angezeigte Befehl kann lügen, der Betreiber prüft Repository und Digests |
| **Lieferkette der Basis-Images** | Gezogene Images nur per Digest und Freigabe; `FROM`-Images im Build per Digest protokolliert | `FROM`-Images ohne Freigabepflicht (offene Entscheidung 4); Freigabe prüft keinen Inhalt (R-37) |
| **Ausbruch beim Build** | Builder ist Wegwerf, eigene Idmap, kein Nesting, keine Geheimnisse der Laufzeit, enge Ausgangsliste, Grenzen | Der Builder braucht mehr Rechte als ein Dienst (z. B. Mount-Namespace für Buildah); er ist die **größte Kernel-Angriffsfläche** dieses Entwurfs (R-27). Phase 0 misst die Rechte; das gewählte Werkzeug kommt in Prüfpunkt D |
| **Host entpackt gebaute Images als root** | Grenzen aus ADR-0028 Abschnitt 3 | Bis zu bestandenen feindlichen Image-Tests **keine Builds** (R-34) |
| **i386-Socket-Lücke** (BC-30, R-38) | Modulblock-Pflicht; rote Basisprüfung verweigert Stacks und Builds (`host.modules_not_blocked`) | Ausnahmen (`--allow-vsock`, `af_alg` auf LUKS) öffnen `AF_VSOCK`/`AF_ALG` für 32-Bit-Code im Stack **und** im Builder; je Host in R-38 eintragen |
| **Git- oder YAML-Parser-Lücken** | Git nur im Builder; Compose-Parser in Go, Größe begrenzt, ohne Anker | nexusd parst die Compose-Datei als root (kleiner, getesteter Parser, Fuzz-Test Pflicht) |
| **Diebstahl des Deploy-Keys** | Nur Lesen eines Repositorys; privater Teil nur auf dem Server und kurz im Builder | root auf dem Host liest ihn |
| **Webhook** (Phase 3) | HMAC, Ratenlimit, nur „schau nach“ | Lärm/Last; Ausrollen nur freigegebener Commits |
| **DNS-Tunnel aus dem Stack** | dnsmasq des Stack-Netzes leitet nur Domains der Ausgangsliste weiter | Domains der Ausgangsliste bleiben Kanal |
| **Incus-Pull ohne Ausgangsgrenze** (R-35) | unverändert | Ausgangsregel für `incusd` bleibt offen |

### 9. Verträge (verbindlich seit 2026-12-09)

- **`workload.deploy`** mit `kind: app`, `runtime: compose` bleibt der Einstieg (kein paralleler Weg). Neue Felder: `stack:{id, commit, composeSha256, services:{<name>:{limits, routePort?, publicPorts?, health?}}, volumes:{<name>:{sizeGB}}, egress:[host:port], buildHosts:[host]}`; `source:{git, ref}` mit `ref` = Commit-SHA; `env` je Dienst verschachtelt (wie heute). Ergebnis zusätzlich `services:[{name, instance-opak, digest, healthy}]`.
- **Neu:** `stack.key.create|rotate|delete {stackId}` → `{publicKey, fingerprint}`; `stack.inspect {cell, stackId, ref}` → `{commit, composeSha256, compose (normalisiert), violations, images:[{ref, digest, approved}], builds:[{service, context}], warnings}` (holt und prüft, ändert nichts); `stack.approvals.list` (nur lesend, wie `image.approvals.list`). `workload.status|logs|start|stop|restart|delete` erhalten optional `composeService`.
- **`compose.check`** wird auf das strikte Modell umgestellt (gleiche Funktion wie im Deploy).
- **Fehlercodes:** `stack.operator_only` (403), `stack.not_approved` (403), `stack.ref_not_allowed` (403), `stack.commit_unsigned` (403), `stack.host_key_mismatch` (502), `stack.fetch_failed` (502), `stack.fetch_too_large` (413); Regel-IDs `compose.unsupported_key`, `compose.interpolation_forbidden`, `compose.command_string`, `compose.healthcheck_shell`, `compose.host_namespace`, `compose.security_override`, `compose.network_override`, `compose.build_override`, `compose.volume_shared`, `compose.replicas`, `compose.platform`, `compose.dependency_cycle`.
- **OpenAPI:** `Stack` (Repository, Ref-Regel, Key-Fingerabdruck, Freigabestatus je Server, Revisionen), `StackVariables`, `StackRevision`, Aktionen `inspect`, `deploy`, `rollback`; nur für Betreiberrollen, Modul `stacks`.
- **Konsole:** `opennexus stacks approve|revoke|list`, `opennexus images approve` mit mehreren Schlüsseln und Satz-Hash.

### 10. Arbeitspakete

**MVP-Ziel:** Ein typischer Stack **„app (eigener Dockerfile) + postgres:16 + redis:7“** aus einem **privaten GitHub-Repository** läuft auf dem Testserver: Deploy-Key, Freigabe auf dem Server, Build, Pull, Dienstnamen `db`/`redis` auflösbar, App über eine Domain erreichbar, Daten überleben einen Redeploy, ein kaputter Commit rollt zurück. MVP = Phase 0 (Punkte 1–6), Phase 1, Phase 2.

| Phase | Inhalt | Dateien (Auswahl) | Größe |
|---|---|---|---|
| **0 Spikes** (Test-VM, Snapshot) | (1) Builder-Kandidaten ohne Nesting in Wegwerf-Systemcontainer, gemessene Rechte; (2) lokale Image-Ablage, aus der Incus 7.0.2 per Digest zieht; (3) Stack-Bridge + `raw.dnsmasq` `host-record` + gezielte Weiterleitung; (4) `oci.entrypoint`-Semantik bei Argumentlisten; (5) feindliche Image-Tests (ADR-0028, Voraussetzung für Builds); (6) Ausgang `github.com:22` mit `parseAllow`, Kex-Angebot von github.com; (7) Volume-Snapshot → restic-Pfad | `scripts/spike/stack-builder-probe.sh`, `scripts/spike/stack-net-probe.sh`, `docs/security/messungen/` | S–M (3–5 Tage) |
| **1 nexusd** | striktes Compose-Modell + Validierung + Fuzz-Test; `approved-stacks` lesen (fail-closed) + Konsolenbefehl; `images approve` mehrfach + Satz-Hash; Deploy-Key (`stack.key.*`); `stack.inspect`; Build-Instanz mit Fetch und Builder; lokale Ablage; Stack-Netz, DNS, nft in einer Transaktion; Instanzen je Dienst; Deploy/Rückfall (Abschnitt 6); Restart-Überwachung; Logs/Status je Dienst; Abgleich alle 5 Minuten. **Prüfpunkt D.** | `internal/compose/` (neu: `model.go`, `parse.go`, `validate.go`), `internal/stackapprove/` (neu, nach `ociapprove.go`), `internal/backend/incus/stack*.go` (neu: `stacknet.go`, `stackbuild.go`, `stackdeploy.go`, `stackkey.go`), `ocicfg.go` (NIC-Regel), `egress.go`, `workload.go`, `internal/ops/registry.go`, `cmd/nexusd` (Konsole), `backend/fake/` | L (2–3 Wochen) |
| **2 Control Plane + Panel** | Modul `stacks` (Standard aus); Projekt-Schalter; Stack-Entität und Revisionen; Variablenspeicher mit `env_file`-Sätzen und Zuordnung; Assistent: Repository eintragen → Key anzeigen → Befehl `stacks approve` → „Ref prüfen“ (Inspect, Verstöße, Images, Freigabebefehl) → Route/Ports/Volumes/Limits zuordnen → Ausrollen; Revisionen und Zurückrollen; Logs und Status je Dienst; Kontingentprüfung; i18n de/en | `src/Module/Modules.php`, `src/Stack/` (neu), `src/Service/ServiceSpec.php`, `src/Service/DeployRunner.php`, Migration, `components/ui/…` (Stack-Ansicht, Lucide-Icons) | M (1–1,5 Wochen) |
| **3 Komfort und Härtung** | Webhook (optional, HMAC), Auto-Deploy; signierte Commits; unveränderte Dienste nicht neu starten; `cap_drop`/`read_only` als „nur enger“; nft-Bridge-Regeln „nur deklarierte Ports“; `secrets:` als Dateien; schreibgeschützte Repo-Dateien als Konfigurations-Volume (`./conf:/etc/x:ro`) | wie oben, `src/Integration/Inbound/` (Muster) | M |
| **4 Daten** | restic für Stack-Volumes, Dump-Schritt, Export/Umzug mit Volumes, Image-Update-Prüfung im Software-Update-Center | `restic.go`, `export.go`, `src/Backup/` | S–M |

Contract-first: Vor Phase 1 werden die Verträge aus Abschnitt 9 in `contracts/` geschrieben und vom Betreiber bestätigt; danach Docs-Agent für `docs/feature-status.md`, `architecture/cells.md`, ADR-Index, Handbuch.

### 11. Abnahmetests (MVP)

Je Test ein automatisierter Test gegen Fake/Mock **und**, wo markiert (H), ein Lauf auf dem echten Testserver.

| Nr. | Test |
|---|---|
| AT-01 (H) | Privates Repository: Key in GitHub eintragen, `stacks approve`, `stack.inspect` liefert Commit und Dienste; ohne eingetragenen Key `stack.fetch_failed` |
| AT-02 | Falscher Host-Key von github.com → `stack.host_key_mismatch`, kein Fetch |
| AT-03 | Jeder Schlüssel aus 3.2 einzeln → `policy.violation` mit richtiger Regel-ID, in nexusd **ohne** Vorprüfung der Control Plane; unbekannter Schlüssel → `compose.unsupported_key`; YAML mit Anker → `args.invalid`; Fuzz-Test des Parsers |
| AT-04 | Stack nicht in `approved-stacks` / anderes Repository / andere Ref / anderer Key-Fingerabdruck → `stack.not_approved` bzw. `stack.ref_not_allowed`; Commit, der nicht von der Ref erreichbar ist → abgelehnt |
| AT-05 (H) | `postgres`/`redis` ohne Freigabe → `image.not_approved` mit Satz; ein `images approve` mit beiden Schlüsseln und Satz-Hash → Deploy läuft |
| AT-06 (H) | App baut aus eigenem Dockerfile in der Wegwerf-Instanz; Instanz danach gelöscht; Build über Zeit-/Speichergrenze → `build.timeout|oom`, andere Zellen antworten weiter |
| AT-07 (H) | In `app` lösen `db` und `redis` auf, Verbindung klappt; ein Name einer anderen Instanz (`*.incus`) und eine Domain außerhalb der Ausgangsliste lösen nicht auf |
| AT-08 (H) | Stack-Instanz erreicht keine Zelle, keinen anderen Stack, nicht Host/Panel/Metadaten; Ausgang nur nach Liste; Port 25 zu |
| AT-09 (H) | App über die zugewiesene Domain erreichbar; Postgres-Port weder geroutet noch per DNAT erreichbar (`compose.no_public_db_ports`) |
| AT-10 (H) | Kaputter Commit (Healthcheck scheitert) → `rolled_back`, alte Revision läuft, Daten unverändert; Zurückrollen auf vorige Revision ohne Build |
| AT-11 (H) | Daten in Postgres überleben Redeploy und Neustart des Hosts; Volume-Snapshot vor dem Umschalten vorhanden |
| AT-12 | Kundenrolle → `stack.operator_only`; Modul aus → `404 module.disabled` und nexusd-Client verweigert; Projekt ohne Schalter → abgelehnt; VM-Stufe → `container.runtime_unsupported_tier` |
| AT-13 | Geheime Variablen erscheinen in keinem Ereignis, Log, Build-Log und keiner Antwort; `.env` im Repository wird nicht gelesen (Warnung) |
| AT-14 | Quarantäne der Eltern-Zelle friert alle Stack-Instanzen ein, Autostart aus; `revoke` des Stacks hält Instanzen beim Abgleich an, löscht nichts |
| AT-15 | Rote Basisprüfung `kernel.modules_blocked` → Deploy und Build verweigert (`host.modules_not_blocked`) |
| AT-16 | Jede Stack-Instanz besteht nur aus Allowlist-Schlüsseln (Erweiterung `hardening_test.go`), V7-Reduktion gesetzt, NIC nur am eigenen Stack-Netz |
| AT-17 | Stack löschen: Instanzen, Netz, Routen, DNAT, Adressen, Key weg, Volumes bleiben; `purgeData` mit Snapshot vorher |
| AT-18 | Neustart-Schleife (> 5 in 10 min) → Dienst angehalten, Ereignis |

## Alternativen

- **Docker/Podman-Engine in der Zelle** (ADR-0002 alt): braucht Nesting, schwächt die in Prüfpunkt 1 festgehaltene Härtung; ADR-0028 Entscheidung 2 („kein Nesting“). Verworfen.
- **Docker auf dem Host:** Socket = Generalschlüssel. Verworfen.
- **Alle Dienste eines Stacks in einer OCI-Instanz:** keine Isolation je Dienst, Image-Semantik geht verloren. Verworfen.
- **Stack-Dienste auf `nexusbr0` ohne Port-Isolation:** öffnet L2 zwischen allen Instanzen des Hosts. Verworfen zugunsten eines Netzes je Stack.
- **Freigabe je Commit oder je gebautem Digest per `sudo`:** sicherer gegen ein übernommenes GitHub-Konto, aber ein Server-Login je Push; die Signaturpflicht (2.3) erreicht dasselbe ohne Reibung. Verworfen als Standard.
- **Fine-grained PAT / GitHub App statt Deploy-Key:** breiterer Umfang, Token-Lebenszyklus, Geheimnis im Panel. Verworfen für den MVP.

## Konsequenzen

- Erste Stelle, an der **Code aus einem Repository auf dem Server gebaut** wird; der Builder ist eine neue, bewusst enge Ausnahme mit eigenem Prüfpunkt (D).
- Neue root-eigene Datei `/etc/opennexus/approved-stacks` (gleiche Klasse wie `approvers.json`, `approved-images`), neue Konsolenbefehle; `host-setup.sh` und `firstboot` legen sie leer an.
- Neue nexusd-eigene Netze je Stack und ein nexusd-eigener `raw.dnsmasq` je Netz.
- ADR-0002 („Engine pro Zelle“) wird mit Annahme dieses ADR ersetzt; `architecture/cells.md`, `docs/feature-status.md`, ADR-Index, Risikoliste (neue Einträge für Builder, Stack-Freigabe, Deploy-Key) werden nachgezogen.
- Alles bleibt „Mock-getestet, auf echtem Host ungetestet“, bis die mit (H) markierten Abnahmetests protokolliert sind.

## Entscheidungen des Betreibers (2026-12-09)

Der Betreiber hat den Entwurf angenommen und **alle Empfehlungen** übernommen, auch die der offenen Entscheidungen unten:

| Nr. | Entscheidung |
|---|---|
| 1 | Nur Betreiberrollen, Modul `stacks` (Standard aus, setzt `containers` voraus), Projekt-Schalter „Eigene Stacks erlaubt“ und Server-Freigabe `/etc/opennexus/approved-stacks`; alle vier Schlüssel Pflicht |
| 2 | Deploy-Key entsteht **auf dem Server** (`stack.key.create`); der private Teil verlässt ihn nie |
| 3 | MVP nur manuelles Ausrollen; Webhook ab Phase 3 optional (Standard aus); Auto-Deploy nur mit Signaturpflicht; Polling nur ohne öffentliches Panel |
| 4 | `FROM`-Basis-Images im MVP nur protokollieren und anzeigen; Schalter „strikt“ in Phase 3, Standard „strikt“, sobald der Satz-Befehl bequem ist |
| 5 | `healthcheck` mit `CMD-SHELL` wird abgelehnt (`compose.healthcheck_shell`); keine Ausnahme zu `TestNoShellAnywhere` |
| 6 | Weitere Git-Hosts erst nach dem MVP und nur auf Wunsch (je Host eine gepinnte Host-Key-Zeile im Release) |
| 7 | Keine privaten Registries im MVP |
| 8 | Grenzen wie vorgeschlagen: 12 Dienste je Stack, Build 20/60 min, Fetch 200 MB/1 GB, Volume-Standard 5 GB |
| 9 | Signierte Commits optional ab Phase 3, Pflicht sobald Auto-Deploy eingeschaltet wird |
| 10 | Keine Builds vor bestandenen feindlichen Image-Tests; bis dahin nur gezogene Images (der App-Dienst kommt aus einem öffentlichen Image) |

Die Verträge aus Abschnitt 9 stehen in [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md) („Eigene Compose-Stacks“), [contracts/openapi.yaml](../../contracts/openapi.yaml) (Schemas `Stack*`), [contracts/security-rules.md](../../contracts/security-rules.md), [contracts/events.md](../../contracts/events.md) und [contracts/i18n.md](../../contracts/i18n.md). Der Phase-0-Spike ist **ein** Skript, `scripts/spike/compose-spike.sh` (statt der zwei in Abschnitt 10 genannten), das der Betreiber einmal auf der Test-VM ausführt.

## Offene Entscheidungen (Betreiber), mit Empfehlung (alle am 2026-12-09 wie empfohlen entschieden)

1. **Zielgruppe:** nur Betreiberrollen + Modul `stacks` (Standard aus) + Projekt-Schalter + Server-Freigabe. *Empfehlung: so.*
2. **Wo entsteht der Deploy-Key:** auf dem Server (privater Teil verlässt ihn nie) oder im Panel (verschlüsselt). *Empfehlung: Server.*
3. **Auslöser:** MVP manuell; Webhook ab Phase 3 optional (Standard aus), Auto-Deploy nur mit Signaturpflicht; Polling nur ohne öffentliches Panel. *Empfehlung: so.*
4. **`FROM`-Basis-Images eigener Builds:** nur protokollieren und anzeigen (MVP) oder Freigabe per Digest verlangen („strikt“). *Empfehlung: MVP anzeigen, Schalter „strikt“ in Phase 3, Standard „strikt“ sobald der Satz-Befehl bequem ist.*
5. **`healthcheck` mit `CMD-SHELL`:** ablehnen (Betreiber schreibt die Exec-Form, z. B. `["CMD","pg_isready","-U","postgres"]`) oder per `/bin/sh -c` ausführen (neue Ausnahme zu `TestNoShellAnywhere`, Prüfpunkt D). *Empfehlung: ablehnen.*
6. **Weitere Git-Hosts** (GitLab, eigenes Gitea): je Host eine gepinnte Host-Key-Zeile im Release. *Empfehlung: nach dem MVP, nur auf Wunsch.*
7. **Private Registries** (z. B. private `ghcr.io`-Images): bisher ausgeschlossen (ADR-0028). *Empfehlung: nicht im MVP; eigene Images lieber aus dem Repository bauen.*
8. **Grenzen:** 12 Dienste, Build 20/60 min, Fetch 200 MB/1 GB, Volume-Standard 5 GB. *Empfehlung: so starten.*
9. **Signierte Commits als Pflicht:** *Empfehlung: optional ab Phase 3, Pflicht sobald Auto-Deploy eingeschaltet wird.*
10. **Builds vor bestandenen feindlichen Image-Tests:** *Empfehlung: nein* (MVP ohne bestandene Tests nur mit gezogenen Images; der App-Dienst muss dann aus einem öffentlichen Image kommen).
