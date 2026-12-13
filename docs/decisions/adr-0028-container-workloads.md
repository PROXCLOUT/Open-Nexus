# ADR-0028: Container-Workloads (OCI-Images als Dienste) und Terminal in den Container

| | |
|---|---|
| Status | **angenommen** (Phase 1–3 freigegeben 2026-12-05, mock-getestet; Phase 0 auf Wegwerf-VM und Prüfpunkt B/C offen) |
| Datum | 2026-12-04 (überarbeitet nach Prüfpunkt A; angenommen 2026-12-05) |
| Konfidenz | `[Wahrscheinlich]` für die Richtung, `[Geraten]` für Firewall-Zuordnung, Backup-Pfad und das Verhalten von Incus 7.0 LTS (alles Phase 0) |
| Baut auf | [ADR-0002](adr-0002-cell-per-project.md) (Zelle pro Projekt), [ADR-0003](adr-0003-agent-not-ssh.md) (kein Shell-Zugriff von nexusd), [ADR-0015](adr-0015-extension-library.md) (Lieferkette, Compose nur in Zellen), [ADR-0017](adr-0017-pruefpunkt-1-entscheidungen.md) (Snapshot vor Datenvernichtung), [ADR-0018](adr-0018-store-editor-install-scripts.md) (Store-Vorlagen), [ADR-0021](adr-0021-operator-roles-content-access.md) (`content.access`), [ADR-0027](adr-0027-break-glass-system-terminal.md) (Terminal-Ausnahmen) |
| Verträge | Verbindlich: [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md) (Abschnitt „Container-Dienste“), [contracts/openapi.yaml](../../contracts/openapi.yaml) (`ImageSettings`, `/images/resolve`, `StoreItemSourceImage`, `/system/store/sources/registries`, `TerminalSession.target`), [security-rules.md](../../contracts/security-rules.md) (`container.*`), [i18n.md](../../contracts/i18n.md); Verweisdatei [entwurf-container-workloads.md](../../contracts/entwurf-container-workloads.md); BC-04: `image.approvals.list`, `image.not_approved`, `GET /system/store/items/{id}/image-approval` |

> 2026-12-10: Crafty ist kein Ziel mehr; Referenzimage der Proben ist postgres:16.

## Kontext

Der Betreiber will Docker-/OCI-Images als Dienste betreiben, zuerst per Einmalklick-Vorlage im Store, Beispiel **Crafty Controller** (`registry.gitlab.com/crafty-controller/crafty-4`), und aus dem Panel-Terminal in den laufenden Container gelangen.

Ist-Stand (geprüft 2026-12-04):

- nexusd (Incus-Backend) betreibt PHP-Websites, Node-Apps und Binär-Apps. `dockerfile`, `compose`, `image` und `catalog` antworten `backend.error` „nicht implementiert“; es gibt nur die Regelprüfung `compose.check`. Der Vertrag (`workload.deploy`) kennt `runtime: image` mit `image:{name, tag, digest?}` und die Regeln `compose.*` bereits.
- Der Store kennt die Quellen `script`, `compose`, `npm`, `apt`, `binary`; Vorlagen (`kind: template`) erlauben nur `script|binary`.
- Eine Umgebung ist eine Incus-Systemcontainer-„Zelle“ (unprivilegiert, `security.idmap.isolated`, **kein** `security.nesting`, kein `privileged`; Prüfpunkt 1). Der Edge (Caddy in `p-edge`) routet auf die Zelle, öffentliche Spiel-Ports per nftables-DNAT (`port.set`).
- **Host-Incus ist Debian 13 `incus 6.0.4-2+deb13u12` (LTS).** OCI-Anwendungscontainer gibt es ab Incus 6.3 (`instance_oci`); Image-Namen mit festem Hash (`@sha256:…`) ab 6.17. Die installierte 6.0.4 hat das nicht.

## Entscheidung

### 0. Leitplanken aus Prüfpunkt A und Betreiberentscheidungen

- **Phase 1 = nur vom Betreiber kuratierte Store-Vorlagen.** Kein freies Image-Feld für Mandanten, bis die feindlichen Image-Tests (Abschnitt 3) bestanden sind. Das Feld `image` im Vertrag bleibt für Betreiber/Vorlagen, nicht für Kunden.
- **Nur öffentliche Images** in Phase 1, keine Registry-Zugangsdaten (`credentialRef` entfällt).
- **Incus aus Zabbly ist OPT-IN** (Abschnitt 7). Debian bleibt Standard, bis eine Migrationsprobe bestanden ist.
- Kein Image-Dienst in `hardened`/dedizierten (VM-Stufe) Umgebungen (Abschnitt 1.3).

### 1. Ausführungsmodell: (a) native Incus-OCI-Instanzen als eigene Dienst-Instanzen

Jeder Image-Dienst ist **eine eigene, unprivilegierte Incus-OCI-Instanz** (nicht in der Zelle verschachtelt), gehört fachlich zur Umgebung und wird mit ihr angelegt, gezählt, gesichert und gelöscht.

| | (a) Incus-OCI-Instanz | (b) Rootless Podman/Docker in der Zelle | (c) Docker auf dem Host |
|---|---|---|---|
| Isolation | eigene Instanz, eigener Idmap-Bereich, AppArmor, kein Nesting | braucht `security.nesting=true`: schwächt die in Prüfpunkt 1 festgehaltene Härtung | Docker-Socket = Generalschlüssel; verboten (ADR-0002) |
| Hostpaket | **neuere Incus-Version nötig** | läuft heute | n. v. |
| Image-Abruf | `incusd` auf dem Host (**als root, parst Mandanten-Images**, siehe 3); Zelle braucht keinen Registry-Zugang | Zelle müsste die Registry erreichen | n. v. |
| Terminal | Incus-Exec-WebSocket, anderes Ziel | `podman exec`: zweiter Prozesspfad | n. v. |
| Kosten | kein Engine-Grundbedarf | Engine je Zelle | n. v. |

**Empfehlung (a).** (b) bleibt Rückfalloption, **nicht** Teil dieses Vorschlags (ändert das reviewte Isolationsmodell).

#### 1.1 Härtung: Allowlist statt Sperrliste

nexusd setzt die Konfiguration einer Dienst-Instanz **vollständig selbst aus einer Allowlist von Config- und Geräteschlüsseln**; jede andere Eingabe wird abgelehnt (`policy.violation`). Festgelegt: unprivilegiert, `security.idmap.isolated=true` mit eigenem Bereich, kein `security.privileged`/`security.nesting`, `security.guestapi=false`, `limits.processes`, `limits.disk.priority`, hartes Speicherlimit **und** Swap-Regel (kein Swap über das Limit), explizite Profile (nie das implizite `default`), Begrenzung von Neustartschleifen, Standard-AppArmor. **Verboten sind** `raw.*`, `linux.*`, `nvidia.*`, `security.syscalls.intercept.*` (nie), Proxy-Geräte, `unix-*`, `gpu`, `usb`, `disk` mit Host-Quelle außer den deklarierten Volumes, Host-Netz. Die Allowlist wird in `internal/backend/incus/hardening_test.go` getestet (Test erweitern: jede Instanz-Konfiguration besteht nur aus Allowlist-Schlüsseln). Die Regeln `compose.no_privileged`, `no_host_network`, `no_host_mounts`, `no_added_caps` gelten unverändert und werden in nexusd erneut geprüft.

#### 1.2 Bedrohungsmodell ändert sich: Mandantencode läuft als Userns-root

In Zellen läuft Mandantencode als uid 1000. In OCI-Instanzen läuft er laut Image oft als **root im Benutzer-Namespace** (Crafty: root). Das ist eine größere Angriffsfläche auf den gemeinsamen Kernel (R-27). Festlegung:

- **Feste, von nexusd gesetzte Reduktion**, mit der Crafty läuft (Einzelwerte auf Incus 7.0.2 gemessen, Varianten V2, V4, V5; **Zielbild V7: gemessen 2026-12-06 (ADR-0028)**): `raw.lxc = lxc.cap.keep …` (Allowlist, `CapBnd` `0xa00405fb`), `raw.seccomp` (Version 2, `denylist`, `[all]`, Aktion `errno`, Incus-Standardsperren enthalten) und `linux.sysctl.user.max_user_namespaces=0`; **kein** `security.syscalls.deny*` (Incus nimmt dort nur reine Namen, mit seiner Aktion startet der OCI-Init nicht). **Seit 2026-12-13 zusätzlich `lxc.no_new_privs = 1` in `raw.lxc`** (Variante V8): ohne NoNewPrivs macht ein setuid-root-Binary im Image uid 1000 zu Container-root (euid 0), mit NNP bleibt euid 1000; postgres:16 (gosu), redis:7, ein s6-overlay-Image und busybox laufen weiter (Messungen `docs/security/messungen/2026-12-13-feindliche-images-lauf3.txt`, `docs/security/messungen/2026-12-13-reduktionsprobe-lauf8-nnp.txt`). Die Reduktion ist nicht vom Aufrufer änderbar und kommt ins Härtungsprofil (Prüfpunkt B).
- Optional `runAsNonRoot` je Vorlage (Image-Benutzer ungleich 0 oder Vorlage erzwingt uid).
- `security.syscalls.intercept.*` wird nie gesetzt.
- Das Restrisiko wird in der Risikoliste geführt (R-34).

#### 1.3 VM-Stufe

Für Umgebungen der Stufe `hardened`/dediziert (VM, ADR-0002) wird `runtime: image` **abgelehnt** mit neuem Fehlercode `container.runtime_unsupported_tier` (409), bis ein Modell „Image in der VM“ separat geprüft ist (offene Entscheidung 8). Ein OCI-Container direkt auf dem Host-Kernel würde die Isolation dieser Stufe unterlaufen.

#### 1.4 Identität und Eigentum der Instanzen

Instanz- und Volume-Namen sind **opak, von nexusd erzeugt** (z. B. `s-<zufallsid>`), nie aus Zellen- oder Dienstnamen abgeleitet. Eigentum steht in von nexusd gesetzten Config-Schlüsseln (`user.opennexus.parent`, `.service`, `.kind`). nexusd **parst nie Namen** und prüft bei **jeder** Operation den Parent-Schlüssel gegen die aufrufende Umgebung (Schutz vor Fremdzugriff und Namenskollision).

### 2. Ressourcen, Netz, Speicher

- **Grenzen:** `limits.cpu`, `limits.memory` (hart), Root-Größe je Instanz; Summe aus Zelle und Diensten zählt gegen das Plan-Kontingent (Control Plane rechnet, nexusd erzwingt je Instanz).
- **Netz und Firewall (normativ):**
  - Die **Eltern-Zelle ist die einzige Quelle der Wahrheit** für Quarantäne und Ausgangsmodus. Ein Dienst hat keinen eigenen Zustand dafür.
  - Regeln für Zelle **und alle ihre Dienst-Instanzen** werden in **einer** nft-Transaktion gesetzt/entfernt (kein Fenster, in dem eine Instanz ohne Regeln läuft). Eine neue Instanz startet erst nach den Regeln (fail-closed, vgl. B-01).
  - Dienst-NIC bekommt dieselben `nicFilters` wie Zellen (MAC/IP-Filter, B-02), **statische Adresse** und `security.port_isolation=true`.
  - Ausgangsmodus für Dienste ist **`strict`** (Standard „alles zu“, Freigaben nur aus dem Manifest plus Betreiberfreigabe; Port 25 nie; kein Standardmodus, siehe 2.3).
  - **Phase 1: kein Verkehr Zelle zu Dienst** (und keiner Dienst zu Zelle/Nachbarn). Erlaubt sind nur Edge zu Dienst (Route) und öffentliche Ports per DNAT.
  - **Quarantäne** friert die Dienst-Instanzen ein, legt **Snapshots von Rootfs und Volumes** an und setzt `boot.autostart=false`. **Gleiches** gilt bei Stop, Delete und Purge (kein Wiederanlauf nach Host-Neustart, B-07).
  - **`cell.purge`** entfernt Instanzen, Volumes, Routen, DNAT-Regeln und Adressreservierungen, **bevor** die IP wiederverwendet wird.
  - Je ein Test pro Regel (Abschnitt Konsequenzen).
- **Routen:** Siehe 2.2.
- **Öffentliche Ports (Spiele):** Ports sind **typisiert** (`{proto, port}` oder `{proto, from, to}`), Bereiche nur ausdrücklich deklariert und durch `MaxServicePorts` begrenzt; die vorhandenen reservierten-Port-Prüfungen gelten. `port.set` mit Ziel Dienst-Instanz. UDP-Dienste können als Reflektor/Verstärker missbraucht werden: Hinweis im Manifest, Ratenbegrenzung am Host ist Phase-3-Aufgabe (Eigentümer: Netz-/Firewall-Arbeit).
- **2.1 Speicher:**
  - Persistente Daten nur in **benannten Volumes** (Incus-Custom-Volumes, opake Namen), nur deklarierte Pfade; Pfadregeln: absolut, normalisiert, kein `..`, keine doppelten Mountpunkte, keine Überlappung (`/a` und `/a/b`), nicht unter `/proc`, `/sys`, `/dev`, `/run`; nie Host-Pfade.
  - **Größe ist Pflicht** und zählt in das Kontingent (Volume-Quota). **Eine Instanz je Volume**; kein geteiltes Volume (insbesondere kein `shifted` über Instanzen).
  - Phase 0 testet: Idmap bleibt über ein Instanz-Update stabil (Dateibesitz), und ein **Symlink als Mount-Ziel** im Image führt nicht aus dem Container heraus.
  - Das Rootfs ist Wegwerf.
  - **Sicherung/Wiederherstellung/Export/Verschieben** der Umgebung schließt Volumes **ein oder verweigert** die Operation (kein stilles Weglassen). **Vor `purgeData`** legt nexusd automatisch einen Snapshot an (ADR-0017). Backup-Pfad der Custom-Volumes `[Geraten]`, Phase 0.
- **2.2 Routen und `tlsInsecureInternal`:** `tlsInsecureInternal` ist eine **Eigenschaft des Dienstes, gesetzt beim Deploy** (Vorlage/Betreiber); `route.set` **leitet** sie davon ab und nimmt sie nicht vom Aufrufer an. Die **Upstream-Adresse löst nexusd immer selbst aus (Zelle, Dienst) auf**; der Aufrufer liefert nie eine Adresse. Skip-Verify gilt nur im Transport **dieser** Route. Routen werden **vor** Freigabe der Adresse entfernt. `checkTarget` verhindert, dass ein über den Edge gerouteter Port zugleich per DNAT veröffentlicht wird. Das Crafty-Panel ist standardmäßig eine **eingeschränkte Route** (nicht öffentlich ohne Betreiberfreigabe) mit Warnhinweis „selbstsigniertes Zertifikat intern“.
- **2.3 Egress-Grenze:** Platzhalter-Einträge (`*.adoptium.net`) lösen den Apex einmal auf (`parseAllow`) und erfassen Subdomains nicht zuverlässig; Vorlagen listen exakte Hosts. Der Standardmodus der Ausgangssperre wird für Dienste nicht verwendet, nur `strict`.
- **Logs und Gesundheit:** Konsolenprotokoll **begrenzt** (Bytes und Zeilen), **Steuersequenzen entfernt**, Zeilenlänge gekappt. Formulierung im Produkt: „nexusd fügt keine Umgebungswerte hinzu; Ausgaben der Anwendung sind nicht vertrauenswürdig“ (nicht „nie Umgebungswerte“). Gesundheit: `healthCheck` HTTP oder `{tcp: port}`.
- **Umgebungswerte (Env):** Name nach Regex `^[A-Z_][A-Z0-9_]{0,63}$`, Wert ohne NUL/CR/LF, Längen- und Anzahlgrenzen, Abbildung **nur** auf `environment.<NAME>` der Instanz. Image-Konfiguration (Env, Labels, Volumes) mit Steuerzeichen wird abgelehnt. **Kein Entrypoint-/Cmd-Override in Phase 1.** `VOLUME`/`EXPOSE` des Images dienen nur der Anzeige (escaped), nie als Konfiguration. **Env-Geheimnisse liegen im Klartext in der Incus-Datenbank und in deren Backups** (dokumentiert, Risikoliste); sie bleiben aus Ereignissen und Protokollen.

### 3. Lieferkette

- **Pull nur per Digest** (`image.digest` Pflicht, `sha256:…`; ohne: `platform.image_unpinned`). Tags dienen nur der Anzeige/Auflösung (`image.resolve`). nexusd **verifiziert den gespeicherten Digest nach dem Pull** (`image.digest_mismatch`), führt **eine eigene Abbildung Digest zu Incus-Fingerabdruck** und setzt `auto_update=false`.
- **Registry-Client (nexusd, `image.resolve` und Pull-Vorbereitung):** nur https; keine Redirects außerhalb der Allowlist; bei Bearer-Authentifizierung wird der Host des `realm` geprüft; Größen-/Zeit-/Zählgrenzen für Antworten; **kein Proxy**. Phase 1 nur öffentliche Images, keine Zugangsdaten. **Die Registry-Allowlist ist keine Vertrauenskontrolle** (auch `docker.io` hostet beliebige Images); Vertrauen entsteht durch Kuratierung und Digest. Allowlist-Standard: `docker.io`, `ghcr.io`, `registry.gitlab.com`, `quay.io`; alles andere `image.registry_forbidden`. **Gemeinsamer Cache:** Images mit gleichem Digest teilen sich den Image-Speicher des Hosts (kein Mandanten-Seitenkanal über Inhalte, aber sichtbar als „schon vorhanden“); dokumentiert.
- **Der Host entpackt Mandanten-Images als root** (`incusd`, ggf. `skopeo`/`umoci`; ob diese mitgeliefert werden, hält Phase 0 fest). Daher Pflichtgrenzen:
  - maximale **komprimierte Größe aus dem Manifest vor dem Pull**, maximale **Layer-Anzahl**, Grenze für die **entpackte Größe**;
  - **Image-Speicher und Temp nicht auf dem Host-Rootfs** (`storage.images_volume` mit Quota);
  - **ein Pull je Node** gleichzeitig, Mindest-Freiplatz, Timeout.
- **Feindliche-Image-Tests (Phase 0, Bedingung für freie Mandanten-Images):** Dekompressionsbombe; `/etc/passwd`, `resolv.conf`, `hosts`, `hostname` als Symlinks auf Host-Pfade; Gerätedateien, setuid, Hardlinks. **Bis sie bestanden sind: nur Betreiber-Vorlagen.**
- **Scan:** Prüfung (OSV/Trivy, Inventar, Malware-Scan) läuft in einer **Wegwerf-Zelle** (wie `build.run`), nie als root auf dem Host. Abdeckung (Inventar, Schwachstellen-Feed, Malware-Scan) oder dokumentierte Lücke je Vorlage. Vertrauensstufe `community` aus, solange `store.allowCommunity=false`; Crafty ist `community` bis zu einer Betreiber-Allowlist.
- **Update = neuer Digest = neues `workload.deploy`** (neue Revision, `rolled_back` bei Fehlschlag, Volumes bleiben, `exclusiveVolume: true`). Nie automatisch bei neuen Ports, Volumes oder Netzzielen. Compose-`policyExceptions` gelten **nie** für Image-Dienste.
- Image-Erkennung im Backend per **API-Erweiterung** (allein `instance_oci`; Incus 7.0.2 hat keine Digest-Erweiterung), nicht per Versionsnummer.

### 4. Terminal in den Container

- `createTerminalSession` / `terminal.open` mit `service` ungleich `null`: Ziel ist die Dienst-Instanz (Incus-Exec-WebSocket, **kein** `podman exec`, kein neuer Prozesspfad).
- **Fester Vektor:** nexusd prüft per Incus-Datei-API (kein Prozess), ob `/bin/bash` existiert (`/bin/bash -l`), sonst `/bin/sh`. **Kein `-c`**, keine Aufrufer-Argumente. Fehlt beides: `terminal.no_shell` (409), kein Einschleusen, kein Debug-Sidecar in Phase 1.
- **Benutzer, Arbeitsverzeichnis, Umgebung kommen aus der Instanz-Konfiguration** (`oci.uid`/`oci.gid`/`oci.cwd`, Env aus der Instanz), nicht vom Aufrufer; `asRoot` bleibt Betreiberrecht mit `content.access`. Bei Crafty ist das root im eigenen Idmap-Bereich (kein Host-root).
- **Zugriff:** gleiche Prüfung, Reauth, Laufzeitgrenze, Leerlauf, Mitschnitt, `terminal.session.*` mit `target: service`. **Quarantäne-Prüfung an der Eltern-Zelle.** **Jede Operator-Sitzung auf einen Ziel-Dienst** läuft durch das `content.access`-Tor (ADR-0021) und erzeugt ein Audit `operator.content_access` mit **effektiver uid, Instanz und Image-Digest**.
- **Keine Plattform-Helfer im Mandanten-Image:** kein `installComposer`, kein `filesRoot` für Dienste; es werden keine Plattform-Binärdateien in Mandanten-Images geschoben.
- **nosh (explizite, geprüfte Erweiterung):** Das Literal `/bin/sh` (und der feste Kandidat `/bin/bash`) steht **nur** in `internal/backend/incus/terminal.go`. Das **ändert** den Test `TestNoShellAnywhere`: die Ausnahme für genau diese Datei und genau diese Literale wird eingetragen; die frühere Aussage „bleibt unverändert“ war falsch. `TestTerminalIsNarrow` wird um Kandidatenliste und Zielwahl erweitert. **Sicherheitsprüfpunkt C.**

### 5. Store-Integration

- Neue additive `source.type: image` (Einzel-Image-Dienst); `compose` bleibt für Mehrcontainer. `kind: template` erlaubt künftig `script|binary|image`, **in Phase 1 nur durch den Betreiber gepflegt**.
- Manifest deklariert alles: `ports`, `volumes` (mit Größe), `env`, `resources`, `network.egress`, `permissions`, `tlsInsecureInternal`. Änderungen am Manifest nie automatisch.
- Beispiel (bis 2026-12-10 Crafty, seitdem neutral `example-app`): [contracts/entwurf-container-workloads.md](../../contracts/entwurf-container-workloads.md). Weitere Spielserver-Ports nur durch den Betreiber (Eingabe `extraGamePorts`, typisiert, siehe 2).

### 6. Compose (später)

Compose-Vorlagen werden **übersetzt**: je Dienst eine Dienst-Instanz (gleiche Härtung), kein Docker-Engine. Eigene Phase mit Prüfpunkt D. Die frühere Aussage „Engine pro Zelle“ (ADR-0002, `architecture/cells.md`) wird dort ersetzt.

### 7. Incus-Quelle, Vertrauen und Migration

**Entscheidung des Betreibers:** Zabbly ist **OPT-IN**, Debian bleibt Standard, bis eine **Migrationsprobe** (unten) bestanden ist. Kanal **`lts-7.0`** mit **exakter, getesteter Versionsbindung** (Bestätigung durch den Menschen ausstehend) und bewusstem Anhebe-Verfahren (nie automatisch). **Phase 0 prüft**, dass 7.0 LTS digest-gepinntes OCI kann (`instance_oci` plus die Digest-API-Erweiterung); sonst entfällt dieser Vorschlag oder der Kanal wird neu gewählt.

**Vertrauen in die Paketquelle ist root-gleich** (Betreiber der Quelle kann Pakete mit root-Rechten liefern, vgl. B-13). Pflichtmaßnahmen (in `scripts/host-setup.sh`, nicht Teil dieser Revision):

- **Schlüssel-Pin:** Fingerabdruck `4EFC 5906 96CB 15B8 7C73 A3AD 82CC 8797 C838 DCFD`, **vom Menschen außerhalb des Kanals bestätigt**; bei jedem Lauf erneut geprüft.
- apt-Pin: `Package: *` aus Zabbly Priorität **-1**; nur die benötigten Pakete **auf der exakten Version mit Priorität 1001**; Debians `incus*` auf **-1**; **kein `incus-ui-canonical`**; **keine automatischen Upgrades** (kein unattended-upgrades für diese Quelle).
- Festhalten, ob `skopeo`/`umoci` mitgeliefert werden (sie parsen unvertrauenswürdige Eingaben als root).
- Abschnitt „Drittanbieter“ im Prüfpunkt-1-Bericht (1.4) und die Risikoliste (R-33) sind ergänzt.

**Migration (Debian 6.0.4 zu Zabbly 7.0 LTS), Probe auf VM-Klon vor jedem echten Host:**

1. Sicherung von `/var/lib/incus` **und** Datenbank-Dump. **Kein Downgrade** (Rückweg nur über Wiederherstellung).
2. Prüfen: Unit-Namen und die `opennexus`-Drop-ins (Firewall **vor** Incus), AppArmor-Profile, lxcfs.
3. Alle Zellen neu starten.
4. Probe auf einem Klon mit **allen Zellentypen**: Projektzelle, VM-Stufe, `p-edge`, `p-mail`, `p-ssh`, `p-panel`.
5. Prüfpunkt-1-Tests **T-02, T-07, T-13, T-15** und Idmap-Bereiche erneut.
6. `host-setup.sh` **verweigert** die Umstellung auf Hosts mit Instanzen ohne Migrations-Flag und **nie** auf Hosts mit echten Daten (bis die Probe dokumentiert bestanden ist).

## Alternativen

- **Podman/Docker in der Zelle (b):** Nesting; nein.
- **Host-Docker:** abgelehnt.
- **Container als Zellenersatz:** kein Dienste-/SSH-/Dateimanager-Modell; nein.
- **Image in eine Zelle entpacken (wie `binary`):** verliert Entrypoint-Semantik, keine Isolation je Dienst.

## Konsequenzen

- Neue Quelle auf dem Host (nur opt-in): Sicherheitsfrage mit Pflichtmaßnahmen in 7. Test des gesamten Zellenbetriebs auf der neuen Version vor allem anderen.
- Verträge: siehe Verträge-Zeile oben (`workload.deploy`, `image.resolve`, Terminal-Ziel, neue Fehlercodes inkl. `container.runtime_unsupported_tier`).
- **Tests (später), je einer für:** Digest fehlt; Registry außerhalb Allowlist; Config-Allowlist verletzt (privilegiert, Host-Netz, Gerät, `raw.*`, Proxy, Intercept); Env-Regex und Steuerzeichen; Volume-Pfadregeln; VM-Stufe abgelehnt; Dienst erreicht Nachbarzelle/Zelle nicht; Quarantäne friert Dienste ein und snapshottet; Stop/Delete/Purge (inkl. Autostart aus, IP-Wiederverwendung erst nach Bereinigung); Regeln in einer nft-Transaktion; Ausgangssperre gilt für Dienst; `checkTarget` Edge-Port nicht auch DNAT; Terminal ohne Shell; `nosh`-Tests; Audit `operator.content_access`; Update mit Fehlschlag `rolled_back`; Backup/Export mit Volumes oder Ablehnung; Snapshot vor `purgeData`.
- `docs/feature-status.md`, `architecture/cells.md`, Schwachstellen-Matrix und ADR-Index werden bei Annahme nachgezogen.

## Offene Entscheidungen (Mensch)

Stand 2026-12-05: **1, 4, 7, 8, 9 bleiben offen.** **2, 3, 5, 6 sind „vorläufig nach Empfehlung“ entschieden** (Umsetzung Phase 1–3 darf darauf aufbauen; ein Mensch kann sie später ändern).

1. **Incus-Zielversion:** `lts-7.0` mit exakter Version bestätigen (Betreiber vorbehaltlich Bestätigung); Fingerabdruck außerhalb des Kanals bestätigen.
2. **Nesting-Ausnahme (b):** **vorläufig nach Empfehlung: nein** (kein Nesting, keine Ausnahme).
3. **Terminal ohne Shell:** **vorläufig nach Empfehlung: nur Fehler** (`terminal.no_shell`), kein Debug-Sidecar.
4. **Registry-Standardliste** (Phase 1: nur öffentliche Images; private Registries ausgeschlossen).
5. **Crafty-Panel:** **vorläufig nach Empfehlung: `tlsInsecureInternal` als Dienst-Eigenschaft** (nur Vorlage/Betreiber, wirkt nur auf die Route).
6. **Abrechnung:** **vorläufig nach Empfehlung: nur gegen das Umgebungs-Kontingent** (Zelle + Dienste + Volume-Größen).
7. **Backup-Pfad** der Custom-Volumes (Phase 0).
8. **Image-Dienste in VM-Stufe:** späteres Modell „Image in der VM“?
9. **Freie Mandanten-Images:** erst nach bestandenen feindlichen Image-Tests und eigener Freigabe.

## Entscheidungen des Betreibers (2026-12-04)

1. **Incus:** Zabbly als **Opt-in**-Quelle (Debian bleibt Standard bis zur bestandenen Migrationsprobe); Kanal `lts-7.0` mit exakter Version (Bestätigung ausstehend).
2. **Registry:** Phase 1 nur öffentliche Images, keine Zugangsdaten (`credentialRef` entfernt).
3. **Phase 1:** nur vom Betreiber kuratierte Store-Vorlagen, kein freies Image-Feld, bis die feindlichen Image-Tests bestanden sind.

## Freigabe des Betreibers (2026-12-05)

Der Betreiber hat die Umsetzung der **Phasen 1–3** angeordnet (Tests gegen Mock und Fake-Backend; der echte Host bleibt Incus 6.0.4 ohne OCI, Phase 0 auf einer Wegwerf-VM steht aus). Die Verträge sind verbindlich übernommen (siehe Verträge-Zeile). Bleibt Bedingung: Aussagen zum Incus-Backend sind „Mock-getestet, auf echtem Host ungetestet“; Prüfpunkt B (Härtungsprofil, Reduktion, Netzregeln) und C (Ausnahme „Shell“) stehen vor einer Produktivfreigabe aus; freie Mandanten-Images bleiben gesperrt (Entscheidung 9). Entscheidungen 2, 3, 5, 6 siehe oben (vorläufig nach Empfehlung).

## Entscheidung BC-04 (Betreiber: Server-Liste; Umsetzungsvariante: (b) Liste auf dem Host, vom Betreiber per Konsolenbefehl geschrieben, mit Anzeige im Panel)

**Befund** ([Prüfpunkt B/C](../security/reviews/2026-12-pruefpunkt-b-c-container.md), BC-04): Als „Herkunft Betreiber-Vorlage“ prüfte nexusd nur den Akteurtyp (`system`/`automation`) der von der Control Plane signierten Anfrage. Eine kompromittierte Control Plane setzt diesen Typ selbst und kann beliebige öffentliche Images der vier Registries starten. Dem Knoten fehlte ein eigener Anker.

**Entscheidung des Betreibers (2026-12-05):** Jeder Server (nexusd) führt eine **eigene Liste freigegebener Images**, Schlüssel `registry/name@sha256:digest`. Wer eine Image-Vorlage veröffentlicht, gibt das Image zusätzlich auf dem Server frei. nexusd startet, lädt und aktualisiert nur Images dieser lokalen Liste. Eine kompromittierte Control Plane darf nicht still ein Image hinzufügen können.

**Geprüfte Varianten**

| | (a) Signierte Freigabe mit eigenem Freigabeschlüssel (öffentlicher Teil auf dem Node, privater im Panel, Entsperren per Reauth) | (b) Liste auf dem Host, nur per Konsole schreibbar (gewählt) |
|---|---|---|
| Anker | öffentlicher Schlüssel auf dem Node | root-eigene Datei `/etc/opennexus/approved-images`, `nexusd` liest nur (`ProtectSystem=strict`) |
| Wer kann freigeben | wer den privaten Schlüssel entsperren kann | wer **root auf dem Server** ist |
| Kompromittierte Control Plane | **hält nicht, wenn der Betreiber angemeldet ist**: das Panel hält den privaten Schlüssel und entsperrt ihn auf dessen Reauth; ein Angreifer im Panel kann den Moment abwarten oder die Anmeldung des Betreibers nutzen. Die Freigabe beweist nur „das Panel wollte es“, genau das Vertrauen, das BC-04 nicht will | **hält**: es gibt keine Operation, keinen Schlüssel und keinen Dateipfad, über den die Control Plane schreiben kann |
| Kompromittiertes Betreiberkonto im Panel | wie oben | hält: das Konto hat keinen Host-Zugang |
| Aufwand für den Betreiber | ein Klick mit Reauth | ein Befehl auf dem Server je Image und Server (`sudo opennexus images approve …`), das Panel zeigt den Befehl zum Kopieren |
| Neuer Vertrauensanker im Repository | ja (Schlüsselerzeugung, -speicherung, -rotation, Verfahren bei Verlust) | nein: gleiche Klasse wie `approvers.json` (root-eigene Datei in `/etc/opennexus`, nur per Konsole geändert, ADR-0017) |
| Mehrere Server | der Schlüssel gilt für alle | die Liste ist je Server, wie vom Betreiber verlangt |

**Gewählt: (b).** Gründe: (1) Nur (b) hält gegen das beschriebene Bedrohungsbild (kompromittierte Control Plane, auch bei angemeldetem Betreiber). (2) Das Muster ist im Repository schon da und geprüft: `approvers.json` und `host.nft` liegen in `/etc/opennexus`, root-eigen, nexusd ist dort nur Leser, geschrieben wird per Konsolenbefehl (`nexusd approver`). Die Freigabe-Liste folgt demselben Muster, ohne neuen Schlüssel. (3) Der Aufwand ist ein Befehl; das Panel zeigt den fertigen Befehl, den Stand je Server und prüft erneut auf Knopfdruck.

**Umsetzung**

- **Datei:** `/etc/opennexus/approved-images` (Option `--approved-images`, `NEXUSD_APPROVED_IMAGES`), je Zeile `registry/name@sha256:<64 Hex>` mit optionalem `# Kommentar`. `scripts/host-setup.sh` (und `firstboot` des OS-Images) legen sie leer an (`root:root`, `0644`) und überschreiben eine vorhandene nie.
- **Lesen, fail-closed:** nexusd liest die Liste **bei jeder Prüfung** (kein Zwischenspeicher: Freigabe und Entzug wirken sofort). Datei **und** Verzeichnis müssen dem Besitzer root gehören und dürfen für Gruppe und andere nicht schreibbar sein; eine Verknüpfung (Symlink), ein Nicht-Regulärer, ein NUL-Byte oder eine Datei über 1 MiB gelten als unbrauchbar. Eine unbrauchbare oder fehlende Liste ist eine **leere** Liste: nichts ist freigegeben. Eine ungültige Zeile wird übersprungen (sie kann nie mehr freigeben, nur weniger).
- **Schlüssel = Name und Digest.** Gleicher Digest unter anderem Namen, gleicher Name mit anderem Digest („Tag verschoben“) sind nicht freigegeben. Tags spielen keine Rolle; Schreibweisen (`nginx`, `docker.io/library/nginx`) werden vereinheitlicht.
- **Durchsetzung (`image.not_approved`, 403, `params.image`):** `workload.deploy` (Anlage und Update) **vor** Auflösung, Pull und Anlage; die alte Instanz eines Updates bleibt. Der Pull selbst und die Wiederverwendung eines gezogenen Images. `workload.start`, `workload.restart`, Wiederanlauf mit der Zelle und jeder interne Start (Instanz trägt `user.opennexus.image` und `…digest`; ohne diese Werte gilt sie als nicht freigegeben). **Abgleich** beim Start von nexusd (`ReconcileServices`) und alle fünf Minuten (`ReconcileApprovals`): laufende Instanzen ohne Freigabe werden angehalten, `boot.autostart=false`, **nie gelöscht**. `image.resolve` liest nur Metadaten und braucht keine Freigabe.
- **Schreiben nur auf dem Host:** `nexusd images approve|revoke|list` (kleiner Konsolenbefehl von nexusd, **keine Operation**, keine Shell; läuft nur als root, `--owner-uid`), Kurzform `sudo opennexus images approve '<Schlüssel>'`. Er prüft dieselben Regeln wie nexusd (Registry in der Allowlist, Digest vollständig, vorhandene Liste nicht unbrauchbar), schreibt atomar (temporäre Datei, fsync, Umbenennen) und trägt das Ereignis `nexusd.image.approved|revoked` (Kategorie `security`, mit `SUDO_USER`) in das Ereignisprotokoll des Nodes ein.
- **Control Plane:** `image.approvals.list` (nur lesend, Vertrag) und `GET /system/store/items/{id}/image-approval` zeigen je Server `approved`, `pending`, `insecure` (Liste da, aber verworfen), `unreachable` und den Befehl. Der Veröffentlichungsplan nennt den Schritt „Auf Server freigeben“; die Maske zeigt Hinweis, „Was ist das?“ und Beispiel. **Es gibt keine API-Route und keine nexusd-Operation, die freigibt** (Tests: `TestNoOperationWritesTheApprovedImages`, `TestPackageCannotWrite`, `testThePanelHasNoWayToApproveAnImage`). Ein Reauth gehört nur zu Aktionen, die die Control Plane ausführt (Veröffentlichen verlangt es bereits); die Freigabe selbst ist auf dem Server ein `sudo` und braucht deshalb keinen Reauth im Panel. Audit: `image.approval.checked` (Control Plane), `nexusd.image.approved|revoked` (Node).

**Was dies abdeckt und was nicht**

| Bedrohung | Wirkung |
|---|---|
| Kompromittierte Control Plane startet ein fremdes Image / ändert den Digest einer Vorlage | **abgedeckt**: nexusd lehnt ab, nichts startet |
| Kompromittiertes Betreiberkonto im Panel (Vorlage veröffentlichen) | **abgedeckt**: die Vorlage ist installierbar, ihr Image läuft nirgends ohne Freigabe auf dem Server |
| Angreifer mit Schreibzugriff auf `/etc/opennexus` (kein root) | abgedeckt: Besitzer- und Modusprüfung, die Liste gilt dann als leer |
| Angreifer mit **root auf dem Host** | **nicht abgedeckt** (root-gleich, wie `approvers.json`); Gegenmaßnahme ist der Host-Schutz |
| Kompromittiertes nexusd (Prozess läuft als root) | nicht abgedeckt (kann die Prüfung umgehen); `ProtectSystem=strict` schützt nur vor versehentlichem Schreiben |
| Ein vom Betreiber **freigegebenes** Image ist selbst bösartig | nicht abgedeckt: die Freigabe ist keine Prüfung des Inhalts, sie hält nur die Menge fest, über die der Betreiber entschieden hat (Scan, Härtung, R-34 gelten weiter) |
| Mehrfache Freigabe aus Gewohnheit („Klick-Müdigkeit“) | Restrisiko des Menschen; der Befehl nennt Name und Digest ausdrücklich |
| Revoke eines laufenden Dienstes | wirkt nach höchstens fünf Minuten (Abgleich), spätestens beim nächsten Start; nicht sofort |

**Folgen und Grenzen:** Der Betreiber muss je Image und Server einmal auf den Host (nicht „ein Klick“). Neue Image-Versionen brauchen eine neue Freigabe (neuer Digest). Der Akteurtyp-Test (`image.operator_only`) bleibt als zusätzliche Schicht. Mock-getestet, auf echtem Host ungetestet. Restrisiko in der Risikoliste (R-37).

## Prüfpunkt A — Befunde und Auflösung

Sicherheitsprüfung (Prüfpunkt A, Entwurfsstand 2026-12-04). „Gelöst“ = normativ im Text; „verschoben“ nennt Eigentümer und Phase.

| Nr. | Befund | Auflösung |
|---|---|---|
| 1 | Kanal/Version, Digest-OCI in 7.0 LTS | gelöst: Abschnitt 7 (`lts-7.0`, exakte Version, Anhebe-Verfahren); Phase 0 prüft `instance_oci` + Digest |
| 2 | Paketquelle root-gleich | gelöst: Abschnitt 7 (Schlüssel-Pin, apt-Pins -1/1001, kein UI-Paket, keine Auto-Upgrades), Prüfpunkt-1-Bericht 1.4, R-33; `skopeo`/`umoci` als Phase-0-Nachweis |
| 3 | Migration | gelöst: Abschnitt 7 (Sicherung, kein Downgrade, Probe, Tests T-02/T-07/T-13/T-15, Verweigerung) |
| 4 | Mandantencode als Userns-root | gelöst: 1.2 (feste Reduktion, auf Incus 7.0.2 gemessen), R-34 |
| 5 | VM-Stufe | gelöst: 1.3 (`container.runtime_unsupported_tier`) |
| 6 | Host entpackt Images als root | gelöst: Abschnitt 3 (Grenzen, `storage.images_volume`, Tests, nur Vorlagen) |
| 7 | Firewall/Quarantäne/Lebenszyklus | gelöst: Abschnitt 2 (Netz und Firewall normativ), Tests je Regel |
| 8 | Opake IDs, Eigentum | gelöst: 1.4 |
| 9 | Kein Zelle-zu-Dienst-Verkehr | gelöst: Abschnitt 2 |
| 10 | Config-Allowlist | gelöst: 1.1, `hardening_test.go` erweitern (Phase 1) |
| 11 | Env/Image-Konfiguration | gelöst: Abschnitt 2 (Env) |
| 12 | Volumes | gelöst: 2.1; Phase-0-Tests Idmap-Update und Symlink-Mountziel |
| 13 | Backup/Restore/Export/Move, Snapshot vor Purge | gelöst: 2.1; Umsetzung Phase 4 (Eigentümer: nexusd-Backup-Arbeit) |
| 14 | Registry-Client, Digest-Verifikation | gelöst: Abschnitt 3 |
| 15 | Terminal-nosh-Erweiterung, Audit | gelöst: Abschnitt 4 (inkl. Korrektur `TestNoShellAnywhere`), Prüfpunkt C |
| 16 | Konsolenprotokoll | gelöst: Abschnitt 2 (Logs) |
| 17 | Scan in Wegwerf-Zelle | gelöst im Prinzip: Abschnitt 3; **verschoben** Abdeckung Inventar/Feed/Malware auf Phase 3 (Eigentümer: Store/Lieferkette) oder dokumentierte Lücke |
| 18 | `tlsInsecureInternal`, Adressauflösung | gelöst: 2.2, Entwurf korrigiert |
| 19 | Typisierte Ports, UDP-Reflexion | gelöst: Abschnitt 2; **verschoben** Ratenbegrenzung UDP auf Phase 3 (Eigentümer: Netz/Firewall) |
| 20 | Egress-Wildcard | gelöst: 2.3 (Hinweis, exakte Hosts) |
| 21 | OCI-Erkennung per API-Erweiterung | gelöst: Abschnitt 3 |
| 22 | Env-Geheimnisse im Klartext | gelöst: dokumentiert in Abschnitt 2, R-34 |
| 23 | `policyExceptions` | gelöst: Abschnitt 3 |

## Phasen und Sicherheitsprüfpunkte

| Phase | Inhalt | Größe |
|---|---|---|
| 0 | Wegwerf-VM, Incus aus Zabbly `lts-7.0` (opt-in), **Nachweisliste:** (1) 7.0 LTS kann digest-gepinntes OCI (`instance_oci`; eine Digest-Erweiterung gibt es nicht, der Start per `remote:repo@sha256:…` geht trotzdem); (2) Schlüssel-Fingerabdruck außerhalb des Kanals bestätigt, apt-Pins greifen, `skopeo`/`umoci` mitgeliefert ja/nein; (3) Migrationsprobe auf VM-Klon mit allen Zellentypen, T-02/T-07/T-13/T-15, Idmap; (4) Crafty per Digest startet unter der festen Reduktion (Capabilities, Syscall-Deny, `user.max_user_namespaces`); (5) feindliche Image-Tests (Bombe, Symlinks auf `passwd`/`resolv.conf`/`hosts`/`hostname`, Geräte, setuid, Hardlinks) und Grenzwerte (Größe/Layer/entpackt, `storage.images_volume`); (6) Firewall: eine nft-Transaktion, Quarantäne/Stop/Delete/Purge, NIC-Filter, `port_isolation`, statische Adresse, DNAT; (7) Volumes: Idmap über Update, Symlink-Mountziel, Quota, Backup-Pfad; (8) Exec ohne Shell/mit Shell, **auch mit `asRoot`**: `CapBnd` entspricht der Liste, `Seccomp: 2`, `unshare -U` und `clone(CLONE_NEWUSER)` schlagen fehl; (9) **Seccomp-Syntax** der Reduktion (Regelzeilen mit `errno`-Aktion und Argumentfilter, `io_uring_setup`, `socket(AF_ALG)`, `clone`-Flags) und die Felder, die Incus für Digest und entpackte Größe führt (Prüfpunkt B/C, BC-05, BC-06, BC-09); **dazu der 32-Bit-Nachweis (BC-21):** erzeugtes Profil der Instanz lesen (`/var/lib/incus/security/seccomp/<name>`: die Liste steht unter `[all]`) und mit einem statischen i386-Programm per `int 0x80` `io_uring_setup`, `unshare(CLONE_NEWUSER)` und `socket(AF_ALG)` aufrufen, alle müssen scheitern; (10) **Verhalten des Incus-Pulls** (skopeo): Redirects, Token-Realm, Proxy-Umgebung von `incusd`, Ausgangsregel für den Pull-Prozess (BC-10, R-35); (11) **DNS der Dienste**: was dnsmasq einer `strict`-Instanz beantwortet (Tunnel, `*.incus`) (BC-16, R-36); (12) `snapshot.restore`: setzt Incus die Instanz-Konfiguration zurück (BC-07, nexusd verweigert bei Diensten bis zum Nachweis). **Prüfpunkt A abgeschlossen mit dieser Revision; Phase-0-Ergebnisse gehen an Prüfpunkt B.** | S (2–3 Tage) |
| 1 | nexusd: `runtime: image` nur für Betreiber-Vorlagen (Deploy, Start/Stop, Delete, Logs, Health, Volumes, Ports, Limits, Config-Allowlist, opake IDs), `image.resolve`, Registry-Client-Regeln, Fake-/Mock-Tests, `hardening_test.go`. **Prüfpunkt B:** Härtungsprofil, Reduktion, Netzregeln. | M (1–1,5 Wochen) |
| 2 | Terminal in Dienst-Instanz, `nosh`-Test-Änderung, `terminal.no_shell`, Audit `operator.content_access`. **Prüfpunkt C:** Ausnahme „Shell“. | S (2–3 Tage) |
| 3 | Control Plane + Store: `source.type image`, Vorlagen-Art, Eingaben, Kontingent, UI, Crafty-Vorlage, Scan in Wegwerf-Zelle, UDP-Ratenbegrenzung. Freie Mandanten-Images erst nach bestandenen Tests und eigener Freigabe. | M (1–1,5 Wochen) |
| 4 | Update per Digest, Rückfall, Sicherung/Wiederherstellung/Export mit Volumes, Snapshot vor Purge, Software-Update-Center. | S–M (3–5 Tage) |
| 5 | Compose-Übersetzung. **Prüfpunkt D.** | L (2–3 Wochen) |

## Phase-0-Ergebnisse (2026-12-06, Test-Host OpenNexusReal mit VM-Snapshot)

Lauf auf der Entwicklungs-VM (VirtualBox ohne verschachtelte Virtualisierung, daher `--on-this-host-with-vm-snapshot`).

- **Umstieg Debian 6.0.4 → Zabbly 7.0.2 LTS** (`incus-migration-rehearsal.sh`): alle 7 laufenden Instanzen (`p-edge`, `p-mail`, `p-ssh`, `p-ai`, `p-scan`, zwei Projektzellen) liefen während und nach dem Paketwechsel weiter; Einheiten und OpenNexus-Drop-ins in Ordnung; nexusd arbeitet weiter. Neu: `incus-lxcfs.service` (Debians `lxcfs.service` läuft noch parallel, Aufräumen nach dem nächsten Neustart aller Zellen). Nicht geprüft: Neustart neuer Instanzen jedes Typs (das default-Profil eines OpenNexus-Hosts hat keine Root-Disk). VM-Stufe: keine `/dev/kvm`.
- **OCI** (`oci-spike.sh`): 7.0.2 hat `instance_oci`, `instance_oci_entrypoint`, `oci_network_config`, aber **keine Digest-API-Erweiterung**. Der Start per `remote:repo@sha256:…` **funktioniert** trotzdem. Folge: die Erkennung in nexusd (bisher „Erweiterung mit *digest*“) wird auf `instance_oci` umgestellt; die Digest-Nachprüfung nach dem Pull bleibt Pflicht (Feld: Ergebnis von `oci-reduction-probe.sh`).
- Crafty startet unprivilegiert mit isolierter Idmap (eigener Bereich), AppArmor im Enforce-Modus, kein Nesting, `Seccomp: 2`; `/bin/sh` und `/bin/bash` vorhanden; Panel auf 8443 antwortet (HTTP 302).
- **Befund (hoch, offen): die Capability-Reduktion greift nicht.** Mit `raw.lxc = lxc.cap.drop …` blieb `CapEff`/`CapBnd` = `000001ffffffffff` (alle 41 Capabilities im eigenen Benutzer-Namespace, auch `sys_admin`, `sys_module`, `net_admin`). Ohne Reduktion setzt Incus für OCI-Instanzen ebenfalls keine Capability-Grenze. Klärung mit `scripts/spike/oci-reduction-probe.sh` (exakte nexusd-Werte, Variante `lxc.cap.keep` als Allowlist, Wirkung von Seccomp und `user.max_user_namespaces`). Bis dahin gelten Container-Dienste als **nicht freigegeben**.
- Netz: auf `nexusbr0` ohne nexusd-Regeln für die Instanz war alles gesperrt (Host-SSH, Metadaten 169.254.169.254, Internet) → Standard „alles zu“ hält auch für unbekannte Instanzen. Instanz-zu-Instanz nicht geprüft.
- Volume-Idmap über Neuanlegen stabil (Besitz 0:0 innen, Bereich unverändert außen).
- Konsolenlog begrenzt (128 MiB auf stdout → Datei 4 KiB, `--show-log` 128 KiB): Ringpuffer, kein Plattenrisiko.
- `exec --user 65534` läuft mit Gruppe 0 (root), wenn keine Gruppe angegeben wird → nexusd setzt Benutzer **und** Gruppe immer ausdrücklich (so umgesetzt).
- Feindliche-Image-Tests: übersprungen (kein `skopeo`/`umoci`/lokale Registry). Incus 7.0.2 zieht OCI-Images ohne diese Pakete (eingebauter Abruf); R-33-Hinweis auf mitgelieferte `skopeo`/`umoci` entfällt für Zabbly 7.0.2. Feindliche Images bleiben Bedingung vor freien Mandanten-Images.

### Reduktionsprobe (2026-12-06, `oci-reduction-probe.sh`, Crafty 4.11.1, Incus 7.0.2)

| Variante | Ergebnis |
|---|---|
| ohne Reduktion | alle 41 Capabilities, `max_user_namespaces` 2147483647, `unshare -U`/`-m` und `mount` gehen; Crafty läuft |
| `raw.lxc lxc.cap.drop` (nexusd-Liste) | **greift**: `CapBnd` = `0xa00405fb` (genau die 12 Docker-Standard-Capabilities ohne `mknod`/`net_raw`), Exec-Shell ebenso; `unshare -m`/`mount` gesperrt; Crafty läuft. PID 1 (Incus-Init) behält seine vor dem Absenken erworbene Erlaubt-Menge, Kinder nach `execve` nicht (Messung je Prozess folgt) |
| `raw.lxc lxc.cap.keep` (Allowlist) | **greift** identisch; gewählt (neue Kernel-Capabilities bleiben automatisch draußen) |
| `security.syscalls.deny` | Incus nimmt **nur reine Namen**, lehnt `[all]` und Argumentregeln ab (`Invalid syscall name`). Mit den 61 Namen **startet Crafty nicht** (Incus' Aktion beendet den Init, der z. B. `mount` probiert). Ungeeignet |
| `linux.sysctl.user.max_user_namespaces=0` | **greift**: `unshare -U` scheitert; Crafty läuft |
| `raw.seccomp` (nexusd-Profil, `[all]`, Aktion `errno`, `clone`-/`socket`-Argumentregeln) | **greift**: `unshare -U`/`-m`, `mount` gesperrt; Crafty läuft |

Folge für nexusd (Umbau): `raw.lxc = lxc.cap.keep …`, `raw.seccomp` = vollständiges Profil (Incus-Standardregeln plus nexusd-Regeln, Aktion `errno`, `[all]`), `linux.sysctl.user.max_user_namespaces=0`; **kein** `security.syscalls.deny*`. Alle drei sind feste, von nexusd gesetzte Werte (für Aufrufer bleiben `raw.*`/`linux.*` verboten). Digest-Nachprüfung über `image.id` der Instanz bzw. Image-Eigenschaft `id` (`<repo>@sha256:<digest>`). **Zielbild V7 gemessen am 2026-12-06** (Kombination aus `cap.keep`, `raw.seccomp` und `max_user_namespaces=0`; Crafty, s6 und statisches Image laufen, M1, M4, M6, M7 bestanden, M2 mit der i386-Socket-Lücke, siehe ADR-0028 „Gemessen am echten Host“; V3/V6 scheiden aus).

### Umsetzung der Messungen (nexusd, 2026-12-06)

- Erkennung nur über `instance_oci`; keine Digest-Erweiterung verlangt (auch `scripts/host-setup.sh`).
- Digest-Nachprüfung: Image-Eigenschaft `id` = `<repo>@sha256:<64 Hex>`, Repo und Digest exakt; sonst `image.digest_mismatch`. Das Platzhalterfeld `oci.digest` entfällt.
- Reduktion wie oben; BC-12 (Capability-Zählung des Kernels) ist nur noch eine Warnung; Exec setzt Benutzer und Gruppe immer ausdrücklich.
- Wirkung je Prozess und 32-Bit-Nachweis: gemessen am 2026-12-06, siehe „Gemessen am echten Host“. Noch offen: feindliche Images.
- **Prüfung nach Phase 0 (BC-30 bis BC-38), Stand „Nachbesserung 4“:**
  - **BC-30, Entscheidung des Betreibers 2026-12-06 („Kernelmodule sperren“):** 32-Bit-Programme bleiben erlaubt. Die Socket-Regeln von `raw.seccomp` gelten auf i386 nicht (Ursache aus den Quellen bestätigt, siehe „Gemessen am echten Host“: liblxc überspringt Regeln, deren Name auf der Kompat-ABI nicht auflösbar ist; libseccomp löst `socket` auf x86 als Pseudo-Syscall -101 auf; eine Schreibweise in `raw.seccomp`, die das umgeht, gibt es nicht); die Lücke wird auf dem Host geschlossen: `scripts/host-setup.sh` schreibt `/etc/modprobe.d/opennexus-blocklist.conf` mit `install <modul> /bin/false` für seltene Socket-/Protokollmodule (AF_ALG, vsock, RDS, TIPC, SCTP, DCCP, L2TP, X.25, AX.25 und Verwandte, AppleTalk, IPX, LLC2, CAN, ATM, PHONET, IEEE 802.15.4, CAIF, NFC, KCM, SMC, RXRPC, QRTR, MCTP, PPPoE/PPTP, Bluetooth). Nicht gesperrt wird, was Incus, nftables, WireGuard, Bridge (`llc`, `stp`), overlay, btrfs, zfs, veth, tun, Mail und DNS brauchen. **Nachtrag 2026-12-06 (BC-39, BC-40, BC-43, Entscheidungen des Betreibers):** (1) **vsock wird immer gesperrt**, die frühere Ausnahme „Host nutzt vsock“ entfällt; ein Host, der vsock wirklich braucht, setzt ausdrücklich `host-setup.sh --allow-vsock` (Eintrag in `/etc/opennexus/kmod-exceptions`, in der Basisprüfung sichtbar, in R-38 zu vermerken). (2) Die Liste ist **eine Datei** (`components/nexusd/internal/modblock/blocklist.txt`), die `host-setup.sh` liest und nexusd einbettet. (3) Die Basisprüfung `kernel.modules_blocked` prüft die ganze Liste und sieht Wirkung statt Absicht: ein Modul in `/proc/modules` oder in `modules.builtin` macht sie rot; **rot verweigert nexusd Image-Dienste** (Deploy und jeden Start) mit `host.modules_not_blocked` (409), laufende Dienste bleiben. (4) Auf einem Host mit LUKS/dm-crypt erkennt das Skript die Nutzung von AF_ALG, warnt und sperrt `af_alg`/`algif_*` nicht, außer mit `--force-af-alg`; nach einer geänderten Sperrdatei läuft `update-initramfs -u`. Ein Gewinn für jede ABI und jede Zelle; geladene Module bleiben bis zum Neustart, der Neustart ist Pflichtschritt.
  - **BC-33:** Socket-Familien in `raw.seccomp` als Erlaubnisliste (erlaubt `AF_UNIX`, `AF_INET`, `AF_INET6`, `AF_NETLINK`; 3–9 und 11–15 einzeln, ab 17 eine `>=`-Regel; `AF_PACKET` zu, `net_raw` fehlt). **BC-35:** `set_mempolicy_home_node` ergänzt; `open_tree_attr` löst libseccomp 2.6.0 nicht auf (liblxc würde es überspringen) und bleibt draußen, die Liste ist bei jedem Kernelsprung durchzusehen. **BC-34:** die Abweichungsprüfung liest `expanded_config` und die Profilliste (kein Profil erlaubt). **BC-37:** `raw.seccomp` darf mit oder ohne genau ein abschließendes Zeilenende von Incus zurückkommen, sonst bytegenau; Texte zu V7 und Digest-Erweiterung berichtigt.
  - **BC-32 (berichtigt nach Messung M5):** Die Image-Eigenschaft `id` ist **kein** Echo der gesendeten Referenz. Incus berechnet sie aus dem aufgelösten Manifest: ein Pull per Tag ergab `id = crafty-controller/crafty-4@sha256:e40accbe…`. Sie enthält keinen Registry-Host (nur den Repo-Pfad; docker.io-Offizielle als `library/<name>`, `ImageRef.Repo` trägt dieses Präfix, Test `TestPulledIDHasNoRegistryHostAndOfficialImagesCarryLibrary`). Der Image-Fingerabdruck ist nicht der Digest-Hex (Incus-Hash des entpackten Images). Der Vergleich in `verifyPulledDigest` ist damit eine Prüfung gegen die von Incus aufgelöste Größe, bleibt aber fail-closed; das Vertrauen kommt weiterhin aus dem Abruf per Digest.
  - Messungen M1, M2, M4–M7 stehen in `scripts/spike/oci-reduction-probe.sh` (siehe Prüfbericht); M3 (Deploy durch nexusd) und M8 (Image-Auswahl) macht der Betreiber von Hand.

- **Gemessen am echten Host (Reduktionsprobe M1/M2/M4–M7, 2026-12-06, Debian 13, Kernel 6.12, Zabbly Incus 7.0.2; Protokoll `docs/security/messungen/2026-12-06-reduktionsprobe-m1-m7.txt`):**

  | Messung | Ergebnis V7 (Zielbild) | Urteil |
  |---|---|---|
  | M1 Capabilities je Prozess | Crafty: alle vom Image bestimmten Prozesse mit `CapPrm`/`CapEff` in `0xa00405fb`, `CapInh`=`CapAmb`=0. s6-overlay (`/init` als PID 1): alle 21 Prozesse in `0xa00405fb`, auch PID 1. Nur der **von Incus gelieferte Init** (PID 1 bei `lxc.execute.cmd`-Images: Crafty, statisches busybox) behält die volle `CapPrm` `000001ffffffffff` bei auf `0xa00405fb` reduzierter `CapBnd`; sein `/proc/1/exe` ist für Container-root nicht lesbar | bestanden; BC-31 trifft nur den Incus-Init, nicht Mandantencode |
  | M2 i386 | `clone`, `unshare`, `mount`, `umount`, `umount2`, `io_uring_setup` greifen (EPERM), `clone3` = 38; `socket(AF_ALG)` und `socket(AF_VSOCK)`: **x86-64 = 97, i386 = 0** (sowohl `socketcall` als auch direkt 359); `AF_RDS` = 97 auf beiden (Kernel, Modul fehlt) | **Lücke**, siehe unten |
  | M4 `max_user_namespaces` | Wert 0, Schreiben aus der Instanz scheitert (Permission denied), `unshare -U/-m` EPERM, `mount` scheitert, `mknod` EPERM, `chown` geht | bestanden (V0 zur Kontrolle: alles geht) |
  | M5 Pull per Tag | `id` = `<repo>@sha256:<Digest>`, vom Manifest berechnet (BC-32, oben); Fingerabdruck ≠ Digest-Hex | siehe BC-32 |
  | M6 Exec-Shell | root: `CapPrm`/`CapEff`/`CapBnd` = `a00405fb`, `CapInh`=`CapAmb`=0; Benutzer 1000: `CapEff` 0 | bestanden |
  | M7 Netlink schreiben | EPERM (V0: Erfolg) | bestanden |

  Weiter: Crafty antwortet auf 8443 (HTTP 302) ohne Neustart; das von Incus erzeugte Profil ist in V7 gleich `raw.seccomp`. Bei s6 und static zählt der Zähler „Fehler im Log“ je 1 Treffer; die Probe druckt jetzt die Trefferzeilen, ob er harmlos ist, zeigt der nächste Lauf. `oci.cmd` kennt Incus 7.0.2 nicht („Unknown configuration key“); nexusd setzt es nirgends (nur `oci.uid`/`oci.gid`/`oci.cwd` werden gelesen, Befehl und Einstieg kommen aus dem Image), die Probe nutzt für das statische Image nur noch den Einzelstring `oci.entrypoint="/bin/sleep 3600"`.

  **Ursache der i386-Lücke (BC-33, Quellen gelesen, Stand liblxc `stable-6.0`/`main` `src/lxc/seccomp.c`, libseccomp 2.6.0 lokal geprüft):** `do_resolve_add_rule()` legt die Regel im nativen Kontext mit der Nummer des x86-64-Hosts an; für jeden Kompat-Kontext ruft es `seccomp_syscall_resolve_name_arch(arch, name)` und überspringt die Regel („The syscall[…] is not supported on compat arch“, nur DEBUG), wenn das Ergebnis negativ ist. Für `socket` liefert libseccomp auf x86 -101 (Pseudo-Nummer, x86 multiplext über `socketcall` 102). Der Test (python3-ctypes gegen `libseccomp.so.2` 2.6.0, Filter wie liblxc gebaut und mit `seccomp_export_pfc` ausgegeben): mit Argumentregel ergibt `seccomp_rule_add_exact` für x86 `-EINVAL`, ohne Argumente würde libseccomp `socket` selbst auf 359 **und** `socketcall` (`a0 == 1`) abbilden, aber liblxc ruft es für x86 gar nicht erst auf. `socketcall` als Name löst auf dem x86-64-Host nicht auf („undefined on host native arch“, übersprungen). Ein Abschnitt `[x86]` hilft nicht: liblxc wertet die Abschnittsmarke nur zum Überspringen fremder Hostarchitekturen aus und wendet jede Regel auf alle Kontexte an; Nummern statt Namen und andere Vergleichsoperatoren werden nicht angenommen. Dazu ist eine Familienprüfung auf `socketcall` unmöglich (Argument ist ein Zeiger). Das ganze `socketcall` zu sperren würde ältere 32-Bit-Programme (und musl) brechen und nützt nichts, weil der direkte Aufruf 359 ohnehin offen bleibt; moderne glibc (i386, `--enable-kernel` ab 4.3) nutzt direkte Aufrufe, wie sicher das für die Distributionsbauten ist, wurde nicht geprüft. **Gewissheit:** Quellcode und libseccomp-Verhalten eindeutig, die Messung (clone & Co. greifen auf i386, socket nicht) passt dazu; den Nachweis im LXC-Protokoll (`The syscall[41:socket] is not supported on compat arch`) liefert der nächste Probelauf mit `--lxc-debug`. **Folgerung:** kein tragfähiger Fix in `raw.seccomp`; die Abhilfe bleibt der Modulblock (BC-30, `modprobe.d`), mit Ausnahme vsock auf Hosts, die selbst vsock nutzen (dort ist `AF_VSOCK` für 32-Bit-Programme in der Zelle offen; x86-64 bleibt gesperrt). Der Modulblock hilft nur gegen Module, die noch nicht geladen sind: `AF_ALG` ist auf manchen Kernen eingebaut (`CONFIG_CRYPTO_USER_API=y`), dann bleibt es auf i386 offen; `zcat /proc/config.gz`/`/boot/config-*` prüfen.
- **Messskripte dafür (Betreiber führt mit `sudo` aus und meldet den Zusammenfassungsblock zurück):**
  - 32-Bit-Nachweis (BC-21): `scripts/spike/oci-reduction-probe.sh` (je Variante, Standard V0 und V7) schreibt mit `oci_elf.py` ohne Compiler statische i386-/x86_64-Programme (`int 0x80` bzw. `syscall`) für `unshare(CLONE_NEWUSER)`, `clone`, `clone3`, `mount`, `umount`, `umount2`, `io_uring_setup`, `socket` (direkt 359 und `socketcall`) für `AF_ALG`, `AF_VSOCK`, `AF_RDS` und zwei Kontrollen; Exit-Code = errno. Dazu je Prozess die Capability-Mengen (M1), `--images "crafty s6 static"` für zwei weitere V7-Images, Schreibtest auf `max_user_namespaces`, Fingerabdruck/`id`/Pull per Tag, Exec-Identität, Netlink-Schreibtest. Prüfung ohne root: `--selftest-elf`.
  - Feindliche Images (Phase-0-Punkt 5, Abschnitt 3): `scripts/spike/oci-hostile-images.sh` baut mit `oci_hostile.py` sieben Images (Symlinks, setuid, Geräte, Hardlinks, Pfadausbruch, Whiteouts, gzip-Bombe mit und ohne Quota), liefert sie über eine lokale Registry auf `127.0.0.1` aus und meldet je Fall angenommen/abgelehnt, Wirkung auf den Host und Bemerkung. Prüfung ohne root: `--selftest`. Offen bleibt, ob `incus remote add --protocol=oci` http bzw. selbstsigniertes https akzeptiert (das Skript probiert beides, Rückfall `--trust-system-cert`).
- **2026-12-13:** Feindliche-Image-Tests und Reduktionsprobe Lauf 7 (postgres/redis unter V7): Protokolle `docs/security/messungen/2026-12-13-feindliche-images.txt` und `docs/security/messungen/2026-12-13-reduktionsprobe-lauf7-postgres.txt`. Ergebnis: F2 erfüllt; postgres/redis laufen unter V7; feindliche Images ohne Auswirkung auf den Host; offen: NNP (`lxc.no_new_privs`) und Bombe vs. Images-Volume.
- **2026-12-13 (Lauf 3 feindliche Images, Lauf 8 NNP):** (a) `lxc.no_new_privs = 1` ist Teil der festen Reduktion von nexusd (`raw.lxc` hat jetzt zwei Zeilen: `lxc.cap.keep = …` und `lxc.no_new_privs = 1`); nexusd entspricht damit der Variante V8 der Reduktionsprobe, V7 bleibt dort als Vergleich. Bestehende Dienst-Instanzen mit altem `raw.lxc` gelten beim Start von nexusd als Abweichung (gestoppt, nicht gelöscht) und müssen neu bereitgestellt werden. (b) **Korrektur zu BC-06:** Incus 7.0.2 entpackt OCI-Images **nicht** über `storage.images_volume` (Volume-Belegung unverändert, Image-Feld `size` 0); der Inhalt landet im Root-Volume der Instanz. Die Quota des Image-Volumes begrenzt eine OCI-Dekompressionsbombe also nicht. Harte Grenzen für OCI sind die Root-Disk-Quota der Instanz (`size=` am Root-Gerät, nexusd verweigert Instanzen ohne gültige Größe, `limits.diskGB` ist Pflicht) und die Freiplatzprüfung vor dem Pull; die Pflicht zu `storage.images_volume` mit Quota bleibt (schützt Nicht-OCI-Image-Tarballs). Offen: Verhalten bei **unkomprimierbaren** Daten (Fall `fill` in `scripts/spike/oci-hostile-images.sh`; auf btrfs mit `compress=zstd` kostete eine nullgefüllte Bombe nur 32 MiB).
