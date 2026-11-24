# Design: E2E-Hosting auf dem Entwicklungs-Host (Cloudflare, Store-CMS, Zugang)

| | |
|---|---|
| Status | Entwurf (freigegeben in Session 2026-11-24) |
| Datum | 2026-11-24 |
| Ansatz | Weg 2 — parallele Tracks auf dem Debian-13-Host |
| Bezug | ADR-0014, ADR-0018, ADR-0019; `docs/betrieb/entwicklungs-host.md` |

## Ziel

Auf der VM `OpenNexusReal` (Debian 13) einen echten End-to-End-Lauf ermöglichen:

1. Temporäre Domains unter `apps.<kundendomain>` über Cloudflare (Tunnel + Wildcard)
2. CMS-Installation als Store-Vorlagen: **Contao** (öffentlich) und **KIWI** (privates GitHub + Deploy-Token)
3. SFTP/SSH-Gateway und phpMyAdmin je Datenbank
4. **Keine** integrierte Mail in diesem Lauf (später oder extern)

Erfolg: Contao und KIWI sind unter `https://<name>.apps.<domain>/` erreichbar, SFTP sieht die Dateien, phpMyAdmin öffnet die DB.

## Ausgangslage (Ist, 2026-11-24)

- Nur Fake-Dev-Stack (`scripts/dev.sh`): nexusd `7701` backend=`fake`, API `8080`, UI `5173`
- Kein `host-setup`, kein Incus, kein `cloudflared`, kein `/etc/opennexus` / `/var/lib/opennexus`
- Cloudflare: nichts hinterlegt (kein Tunnel, kein Token, kein Paket)
- Domain existiert beim Betreiber; Nameserver können zu Cloudflare

## Architektur

```
Internet → Cloudflare (Tunnel + Universal SSL *.apps.<domain>)
                ↓
         cloudflared (Host) → p-edge (Caddy) → Projektzelle (PHP Contao/KIWI)
                                                      ↕ MariaDB
         p-ssh (SFTP/SSH-Gateway) ← Kunden-Clients
         Control Plane + nexusd (Incus) auf dem Host
```

Server-Domain: **`apps.<domain>`** (einstufig, ADR-0019). Apex bleibt die Cloudflare-Zone; Panel/Rückfall weiter über `NEXUS_BASE_DOMAIN` wo nötig.

### Parallele Tracks

| Track | Inhalt | Startbedingung |
|---|---|---|
| **H** Host | `host-setup.sh`, Incus, nexusd systemd, CP auf echtes Backend (`7710`), Zellen `p-edge` + `p-ssh` | sofort |
| **D** Domain | Zone zu Cloudflare, Tunnel-Token, DNS-Anbieter, Server-Domain `apps.<domain>`, Wildcard-Hostname im Tunnel | Origin braucht H (Edge) |
| **S** Store | Vorlagen Contao + KIWI (Skripte, Inputs, Egress, Secrets) | Testlauf braucht H (Zelle) |
| **A** Zugang | SFTP-User am Gateway; phpMyAdmin/Adminer-Session + Edge-Route | braucht H (+ DB aus S) |

Gemeinsame Abnahme erst wenn H+D+S+A grün sind. Fake-`dev.sh` nicht parallel gegen denselben produktiven Node-Zustand fahren.

## Track H — Host

1. `sudo bash scripts/host-setup.sh` mit Trust-Key der Control Plane und `--login-origin` der Panel-URL; optional `--dev-redeploy` nur auf Wegwerf-VM.
2. nexusd Health auf `127.0.0.1:7710`; Incus-Pool und Bridge `nexusbr0`.
3. Control Plane: `NEXUSD_URL` auf echtes Backend; nicht Fake `7701`.
4. `platform.cell.ensure` für `edge` und `ssh`. **Keine** Mail-Zelle.
5. Erste Platzhalter-Website per `workload.deploy` als Smoke-Test vor Store.

## Track D — Domain / Cloudflare

**Manuell durch Betreiber (Tokens nie im Chat/Repo):**

1. Domain-Zone bei Cloudflare anlegen; Nameserver beim Registrar setzen.
2. Zero Trust Tunnel anlegen; Token nur in die Control Plane (`ingress.tunnel.set`), Origin `http://127.0.0.1:18080`.
3. API-Token (Zone DNS Edit + Zone Read, nur diese Zone) als DNS-Anbieter in der CP.
4. Im Tunnel Public Hostname `*.apps.<domain>` → `http://127.0.0.1:18080`.
5. Server-Domain `apps.<domain>` verbinden (Anbieter Cloudflare); Wildcard-CNAME proxied.

**TLS:** HTTPS endet bei Cloudflare (Universal SSL für `*.apps.<domain>`). Origin-Zertifikat per DNS-01 (Caddy + Cloudflare-DNS-Modul) ist nice-to-have, kein Abnahme-Blocker; Domain darf `configuring` bleiben, solange Seiten über Cloudflare erreichbar sind.

**Nicht in diesem Lauf:** PowerDNS / eigene Nameserver. Kundendomänen optional per A/CNAME über den Cloudflare-Adapter.

## Track S — Store-Vorlagen Contao + KIWI

Beide Einträge: `trust: local`, Quelle `{type: script}`, Install/Update/Uninstall/Healthcheck nur in der Projektzelle (ADR-0018).

| Eintrag | Install (Kern) | Inputs | Egress |
|---|---|---|---|
| Contao | PHP + Composer; Contao öffentlich (Packagist/GitHub); MariaDB anlegen/binden; Document-Root + Healthcheck | Admin-User/Passwort, Contao-Version (Default aktuelle stabile), Locale optional | packagist.org, Contao/GitHub, Debian-Spiegel |
| KIWI | Clone privates Repo per Deploy-Token; Build laut Repo; DB binden; Config aus Inputs | `GITHUB_TOKEN` (Secret), Repo-URL, Branch/Tag, App-Secrets | github.com (+ Packagist falls nötig) |

**Laufzeit:** Skript erzeugt/befüllt PHP-Website-Service, MariaDB, Route auf temporäre Adresse. Secrets write-only, in Logs geschwärzt. Vor Publish: Testlauf in Wegwerf-Klon.

**Produktlücke:** `kind: template` für Betreiber-Einträge ist in ADR-0018 noch offen (heute vor allem `extension`). In diesem Lauf Vorlagen-Verhalten über Store-Skript + Service in der Zelle; `kind: template` nachziehen, wenn die UI „Vorlage installieren“ sonst nicht passt.

## Track A — SFTP/SSH und phpMyAdmin

- Gateway `p-ssh` (z. B. Port 2222); Host-SSH Port 22 bleibt Admin-VM-Zugang.
- Pro Umgebung: User, Standard nur SFTP (chroot); Shell optional.
- Auth: Schlüssel; Passwort für SFTP-Clients wenn `allowPasswordAuth` aktiv.
- **Klartext-FTP aus.** FTPS-Altlast default aus.
- phpMyAdmin: kurzlebige Session (`createDatabaseAdminSession`), Tool in Zelle, Edge-URL mit TTL; kein dauerhaft offenes `/phpmyadmin`.

## Fehler und Rollback

- Store/Deploy fehlgeschlagen → Job-Log; Rollback/Snapshot laut Vertrag.
- Vor `uninstall` → geschützter Snapshot (ADR-0018).
- Tunnel down → Web tot; Status `ingress.tunnel_down`.
- Host-Rückbau auf Wegwerf-VM: `scripts/host-uninstall.sh`.

## Abnahme-Checkliste

1. nexusd + Incus-Zellen gesund
2. `curl -I https://<temp>.apps.<domain>` erreichbar (Platzhalter oder CMS)
3. Contao per Store installiert, Backend-Login möglich
4. KIWI per Store mit Token installiert
5. SFTP: Dateien der Installation lesen/schreiben
6. phpMyAdmin-Session zeigt Tabellen der Installation

## Explizit außerhalb

- Integrierte Mail (`p-mail`, Port 25, Webmail)
- PowerDNS / NS-Delegation an OpenNexus
- Klartext-FTP
- Produktions-Image / sysext (bleibt ADR-0001 Stufe 0)

## Offene Punkte für den Implementierungsplan

- Konkrete Contao-Major-Version und KIWI-Repo-URL (Betreiber liefert beim Umsetzen)
- Ob `kind: template` in der Control Plane nachgezogen werden muss oder Skript+Service reicht
- Ob Passwort-Auth für SFTP in diesem Lauf fest eingeschaltet wird
- Origin-Zertifikat DNS-01: nachziehen oder bewusst offen lassen
