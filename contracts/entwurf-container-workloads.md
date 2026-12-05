# Container-Workloads: Verweis auf die verbindlichen Verträge (ADR-0028)

> **Nicht mehr Entwurf.** Die Vertragsänderungen sind seit 2026-12-05 verbindlich übernommen (Phase 1–3 freigegeben, Mock-getestet, auf echtem Host ungetestet). Diese Datei ist nur noch Verweis und enthält das Crafty-Beispiel. Quelle der Wahrheit:
>
> - [nexusd-ops.md](nexusd-ops.md), Abschnitt „Container-Dienste (`runtime: image`, ADR-0028)“: `workload.deploy`-Felder, `image.resolve`, `workload.logs`, `terminal.open` mit Dienst-Ziel, `port.set`/`route.set`, Lebenszyklus, Fehlercodes, Ereignisse
> - [openapi.yaml](openapi.yaml): `AppSpec.runtime: image` mit `ImageSettings`, `POST /images/resolve` (`ImageResolveRequest`, `ImageInfo`), `StoreItemSourceImage`, `GET /services/{serviceId}/logs`, `TerminalSession.target`, `GET|PUT /system/store/sources/registries` (`StoreRegistryList`)
> - [security-rules.md](security-rules.md): `container.no_devices`, `container.no_nesting`, `container.config_forbidden`
> - [i18n.md](i18n.md), [events.md](events.md), [audit-events.md](audit-events.md)
> - Entscheidung und offene Punkte: [ADR-0028](../docs/decisions/adr-0028-container-workloads.md)
>
> **Phase 1:** `runtime: image` nur für vom Betreiber kuratierte Store-Vorlagen; ein freies Image-Feld für Mandanten wird mit `image.operator_only` (403) abgelehnt. Nur öffentliche Images, keine Registry-Zugangsdaten.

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
