# Entwurf: Vertragsänderungen für Container-Workloads (ADR-0028)

> **ENTWURF, nicht verbindlich.** Gehört zu [ADR-0028](../docs/decisions/adr-0028-container-workloads.md) (Status vorgeschlagen, Prüfpunkt A eingearbeitet). Erst nach Annahme in `nexusd-ops.md` und `openapi.yaml` übernehmen; Codeänderungen erst danach (Vertrag zuerst). Nur Namen und Formen.
>
> **Phase 1:** `runtime: image` nur für vom Betreiber kuratierte Store-Vorlagen; kein freies Image-Feld für Mandanten, bis die feindlichen Image-Tests bestanden sind. Nur öffentliche Images, keine Registry-Zugangsdaten.

## nexusd-ops

**`workload.deploy` (`kind: app`, `runtime: image`)**, Felder konkretisiert (alle bisherigen Regeln gelten):

`image: {name, digest (Pflicht, sha256:…), tag?}`, `port (1–65535)|null`, `upstream: {scheme:"http"|"https"}`, `tlsInsecureInternal?: bool` (**Eigenschaft des Dienstes, nur beim Deploy durch Vorlage/Betreiber gesetzt**), `ports: [{name, proto:"tcp"|"udp", containerPort | containerPortFrom+containerPortTo, public:bool, publicPort | publicPortFrom+publicPortTo}]` (typisiert; Anzahl durch `MaxServicePorts` begrenzt; reservierte Ports abgelehnt), `volumes: [{name, path, sizeGB (Pflicht)}]` (nur absolute, normalisierte Container-Pfade; kein `..`, keine Überlappung, nicht unter `/proc`, `/sys`, `/dev`, `/run`; nie Host-Pfade; ein Volume gehört genau einer Instanz), `limits: {cpu, memoryMB, diskGB}`, `healthCheck: {path, expectedStatus, timeoutSeconds, observeSeconds}|{tcp: port}|null`, `egress: ["host:port"]` (exakte Hosts; Platzhalter lösen nur den Apex auf), `env: {NAME: wert}`, `exclusiveVolume` (Standard `true`), optional `runAsNonRoot: bool`.

Eingabegrenzen: Env-Name `^[A-Z_][A-Z0-9_]{0,63}$`, Wert ohne NUL/CR/LF, Längen- und Anzahlgrenzen, Abbildung nur auf `environment.<NAME>`. **Kein** Entrypoint-/Cmd-Override. Image-Konfiguration mit Steuerzeichen wird abgelehnt; `VOLUME`/`EXPOSE` des Images nur Anzeige (escaped). Compose-`policyExceptions` gelten nie für Image-Dienste. **Kein `credentialRef`**, keine Registry-Zugangsdaten in Phase 1.

**Härtung ist nicht einstellbar.** nexusd erzeugt die Instanz-Konfiguration aus einer **Allowlist** von Config-/Geräteschlüsseln (siehe ADR-0028, 1.1); alles andere: `policy.violation` mit den `compose.*`-Regeln, zusätzlich `container.no_devices`, `container.no_nesting`, `container.config_forbidden` (`raw.*`, `linux.*`, `nvidia.*`, `security.syscalls.intercept.*`, Proxy-Geräte). Instanz- und Volume-Namen sind opake, von nexusd erzeugte IDs; Eigentum steht in nexusd-gesetzten Config-Schlüsseln und wird bei jeder Operation gegen die Eltern-Umgebung geprüft; Namen werden nie geparst.

Für `hardened`/dedizierte (VM-)Umgebungen wird `runtime: image` mit `container.runtime_unsupported_tier` (409) abgelehnt.

| Operation | Anfrage | Antwort |
|---|---|---|
| `image.resolve` | `{name, tag\|digest}` | `{name, digest, registry, os, arch, entrypoint, cmd, user, exposedPorts:[…], volumes:[…], sizeBytes, layerCount, trust:"official"\|"verified"\|"community"}` (löst Tag zu Digest auf, liest nur Metadaten; Registry-Allowlist; https only, keine Redirects außerhalb der Allowlist, Bearer-`realm`-Host geprüft, Antwortgrenzen, kein Proxy; Anzeige, kein Start; Phase 1 nur Betreiber) |
| `workload.logs` | `{cell, service, lines (1–1000), since?}` | `{lines:[…], truncated}` (Konsolenprotokoll; Bytes/Zeilen/Zeilenlänge begrenzt, Steuersequenzen entfernt; „nexusd fügt keine Umgebungswerte hinzu, Anwendungsausgabe ist nicht vertrauenswürdig“) |

Pull: nur per Digest; nach dem Pull wird der gespeicherte Digest verifiziert (`image.digest_mismatch`); eigene Abbildung Digest zu Incus-Fingerabdruck; `auto_update=false`. Vor dem Pull: komprimierte Größe aus dem Manifest, Layer-Anzahl, entpackte Größe geprüft; ein Pull je Node, Mindest-Freiplatz, Timeout; Image-Speicher auf eigenem Volume (`storage.images_volume` mit Quota).

`terminal.open` bleibt in der Form; bei `service` eines Image-Dienstes ist das Ziel die Dienst-Instanz: Exec mit festem Vektor `/bin/bash -l`, sonst `/bin/sh` (Existenz per Datei-API; **kein `-c`**, keine Aufrufer-Argumente); Benutzer, Arbeitsverzeichnis und Umgebung aus der Instanz-Konfiguration; Quarantäne-Prüfung an der Eltern-Zelle; jede Operator-Sitzung durch das `content.access`-Tor mit Audit `operator.content_access` (effektive uid, Instanz, Image-Digest). Kein `installComposer`/`filesRoot` für Dienste, keine Plattform-Helfer in Mandanten-Images. Fehler `terminal.no_shell`.

`port.set`: `service` darf ein Image-Dienst sein; Ziel ist dessen von nexusd aufgelöste Adresse. `checkTarget` lehnt einen Port ab, der zugleich über den Edge geroutet und per DNAT veröffentlicht würde.
`route.set`: Upstream-Adresse löst nexusd immer aus (Zelle, Dienst) selbst auf, der Aufrufer liefert keine Adresse; `tlsInsecureInternal` wird vom Dienst abgeleitet, nicht vom Aufrufer; Skip-Verify nur im Transport dieser Route; Routen werden vor Freigabe der Adresse entfernt. Es gibt in Phase 1 keine Verkehrsfreigabe Zelle zu Dienst.

**Lebenszyklus (normativ):** Die Eltern-Zelle ist Quelle der Wahrheit für Quarantäne und Ausgangsmodus. Regeln für Zelle und alle ihre Dienst-Instanzen in **einer** nft-Transaktion. Dienst-NIC: gleiche `nicFilters`, statische Adresse, `security.port_isolation=true`, Ausgangsmodus `strict`. Quarantäne, Stop, Delete, Purge: Dienst-Instanzen einfrieren/stoppen, Snapshots von Rootfs und Volumes, `boot.autostart=false`. `cell.purge` entfernt Instanzen, Volumes, Routen, DNAT und Adressen, bevor die IP wiederverwendet wird. Vor `purgeData` automatischer Snapshot (ADR-0017). Sicherung, Wiederherstellung, Export und Verschieben schließen Volumes ein oder werden verweigert.

Neue Fehlercodes: `image.registry_forbidden` (400), `image.pull_failed` (409), `image.digest_mismatch` (409), `image.unsupported_platform` (400), `image.too_large` (400; Größe/Layer/entpackt), `incus.oci_unsupported` (409, API-Erweiterung fehlt; Erkennung per Erweiterung, nicht per Version), `terminal.no_shell` (409), `container.volume_invalid` (400), `container.runtime_unsupported_tier` (409), `container.config_forbidden` (400). Bestehend: `platform.image_unpinned` (400).
Neue Ereignisse: `image.pulled`, `service.image_updated`, `operator.content_access` (mit Ziel Dienst). Umgebungswerte (Env) erscheinen nie in Ereignissen; sie liegen im Klartext in der Incus-Datenbank und in deren Backups (dokumentiert).

## OpenAPI (Namen)

- `ServiceCreate.runtime` Aufzählung um `image` erweitern; Schema `ImageSettings` (`image`, `ports`, `volumes`, `limits`, `egress`, `upstream`, `healthCheck`, `runAsNonRoot`); Pflicht bei `runtime: image`, sonst nicht erlaubt. `tlsInsecureInternal` nicht im Mandanten-Schema (nur Vorlage/Betreiber).
- `POST /images/resolve` (Phase 1: nur Betreiber) mit `ImageResolveRequest`/`ImageInfo`.
- `StoreItemSource` um `StoreItemSourceImage` (`type: image`, `image:{name,digest}`, `ports`, `volumes` mit Größe, `env`, `resources`, `network.egress`, `tlsInsecureInternal`); `kind: template` erlaubt `image` zusätzlich zu `script|binary` (Phase 1 nur Betreiberpflege).
- `GET /environments/{id}/services/{id}/logs`.
- Terminal: `createTerminalSession` unverändert; `TerminalSession` um `target: "cell"|"service"`; Fehler `terminal.no_shell`.
- Betreibereinstellung `/system/store/sources`: `registries:[{host, allowed}]` (kein `credentialRef`). Die Allowlist ist keine Vertrauenskontrolle.

## Control Plane (Name der Änderungen)

`LocalStore` (`SOURCES` + `image`, Validierung Digest, Vorlagen-Art), Dienst-Anlage aus Image mit Kontingentprüfung (Zelle + Dienste + Volume-Größen), `image.resolve` vor dem Plan, Rechte wie bisher (`terminal`, Reauth), Audit `terminal.session.*` mit `target`. Scan (Inventar, Schwachstellen, Malware) in einer Wegwerf-Zelle, nie als root auf dem Host; Abdeckung oder dokumentierte Lücke je Vorlage. UI: Store-Karte mit Hinweis `community` und Warnung beim Panel mit selbstsigniertem Zertifikat, Terminal-Knopf und Protokoll am Dienst; Texte als i18n-Schlüssel (de zuerst, Lucide). Freies „Dienst aus Image“ erst nach den feindlichen Image-Tests.

## Beispiel: Crafty Controller als Vorlage (Betreiber kuratiert)

```json
{
  "kind": "template",
  "name": "Crafty Controller",
  "source": {
    "type": "image",
    "image": { "name": "registry.gitlab.com/crafty-controller/crafty-4", "tag": "latest", "digest": "sha256:<bei der Pflege aufgelöst, nie geraten>" },
    "tlsInsecureInternal": true,
    "ports": [
      { "name": "panel", "proto": "tcp", "containerPort": 8443, "public": false, "upstream": "https" },
      { "name": "game",  "proto": "tcp", "containerPort": 25565, "public": true, "publicPort": 25565 }
    ],
    "volumes": [
      { "name": "servers", "path": "/crafty/servers", "sizeGB": 10 },
      { "name": "backups", "path": "/crafty/backups", "sizeGB": 5 },
      { "name": "logs",    "path": "/crafty/logs", "sizeGB": 1 },
      { "name": "config",  "path": "/crafty/app/config", "sizeGB": 1 },
      { "name": "import",  "path": "/crafty/import", "sizeGB": 3 }
    ],
    "env": { "TZ": { "input": "timezone", "default": "Europe/Berlin" } },
    "resources": { "memoryMB": 4096, "diskGB": 20, "cpu": 2 },
    "network": { "egress": ["piston-meta.mojang.com:443", "launchermeta.mojang.com:443", "api.papermc.io:443", "api.adoptium.net:443"] },
    "healthCheck": { "tcp": 8443 }
  },
  "inputs": [ { "id": "timezone", "type": "string" }, { "id": "extraGamePorts", "type": "string", "optional": true } ],
  "trust": "community"
}
```

Hinweise: Die Egress-Liste ist eine Annahme (Mojang/Paper/Adoptium) und vor Veröffentlichung am echten Lauf zu bestätigen; es stehen exakte Hosts, weil Platzhalter den Apex nur einmal auflösen. Der Panel-Zugang ist standardmäßig eine **eingeschränkte Route** über den Edge (nicht öffentlich ohne Betreiberfreigabe), `tlsInsecureInternal` ist Dienst-Eigenschaft und wirkt nur auf diese Route. Die Reduktion (Capabilities, Syscall-Deny, `user.max_user_namespaces`) legt Phase 0 fest; Crafty läuft als root im Userns, daher kein `runAsNonRoot`. Spiel-Port über `port.set`. Weitere Spielserver-Ports nur ausdrücklich durch den Betreiber.

## Entscheidungen

Betreiber, 2026-12-04: (1) Incus aus Zabbly nur als Opt-in (Debian bleibt Standard bis zur bestandenen Migrationsprobe), Kanal `lts-7.0` mit exakter Version (Bestätigung ausstehend); (2) Phase 1 nur öffentliche Images, keine Zugangsdaten; (3) Phase 1 nur kuratierte Store-Vorlagen (siehe ADR-0028).
