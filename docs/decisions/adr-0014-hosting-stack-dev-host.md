# ADR-0014: Hosting-Stack (Mail, DNS, TLS, Ingress) und Entwicklungs-Host

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` (Mail-Entscheidung `[Sicher]` als Nutzerentscheidung, Betriebsreife erst im Beweis) |
| Ergänzt / ersetzt teilweise | [ADR-0001](adr-0001-distribution-not-panel.md) (nur Entwicklungs-Host, siehe 2), [ADR-0004](adr-0004-tech-stack.md) (Mail), [Gesamtkonzept 7.1 bis 7.5, 8.2](../vision/gesamtkonzept-volltext.md), [Begleitdokument 1](../vision/festung-build-store.md) (2.3 Ausgangssperre, Port 25) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml) (Tags `DNS`, `Certificates`, `Mail`, `Runtimes`), [nexusd-ops.md](../../contracts/nexusd-ops.md) (Abschnitt „Plattform-Zellen“) |

## Kontext

Die erste echte Installation ist eine Debian-13-VM, auf der echte Websites (statisch, PHP, Node.js) mit echten Domains laufen sollen, samt E-Mail. Die Domains liegen bei Cloudflare. Das Gesamtkonzept nimmt für Mail Stalwart an (7.3, offene Entscheidung 4) und verlangt ein unveränderliches Image ohne Hosting-Software auf dem Host (ADR-0001, ADR-0003). Das Image gibt es erst ab Stufe 0 (Beweis); bis dahin braucht es einen ehrlich benannten Weg.

## Entscheidung

### 1. Mail = Postfix + Dovecot + Rspamd (Nutzerentscheidung 2026-11-23)

- Der Mail-Dienst besteht aus **Postfix** (SMTP, Einlieferung und Versand), **Dovecot** (IMAP, LMTP, Sieve, Replikation) und **Rspamd** (Spamfilter, DKIM-Signatur, Greylisting, Ratenbegrenzung). Er läuft in einer **Mail-Plattformzelle** `p-mail` (Abschnitt 2).
- **Stalwart bleibt eine mögliche Alternative** hinter demselben Adapter (`MailEngine`: `postfix-dovecot` | `stalwart`); der Vertrag (`/mail/*`, nexusd `mail.*`) ist engine-neutral formuliert: typisierte Domänen-, Postfach-, Alias-, DKIM- und Replikations-Operationen, nie Konfigurationsdateien.
- **Warnung aus dem Konzept (7.3) bleibt:** drei Dienste statt eines bedeuten mehr Orchestrierung (Konfigurationsabgleich zwischen Postfix, Dovecot und Rspamd, drei Protokolle, drei Fehlerbilder). **Minderung:** (a) nexusd erzeugt alle Dateien aus typisierten Argumenten mit festen Vorlagen, kein freier Text; (b) die Control Plane kennt nur den Adapter; (c) eine Selbstprüfung `mail.selftest` und die Zustellbarkeits-Ampel erkennen Abweichungen, bevor Kunden sie merken; (d) der Wechsel auf Stalwart ist ein Adapter-Austausch plus Migration der Postfächer (`doveadm sync` bzw. IMAP-Sync), kein Vertragsbruch.
- **Offene Entscheidung 4** ([open-decisions.md](open-decisions.md)) ist damit **entschieden**: integriert, Postfix + Dovecot + Rspamd; Stalwart nur als Alternative. Die Aussagen „Primärkandidat Stalwart“ in ADR-0004 und `docs/platform/mail.md` gelten nicht mehr (Rückverweis in beiden Dokumenten).
- **Mail darf lokal oder woanders laufen:** Ein Mail-Server (`MailServer`) ist entweder eine **Mail-Zelle auf einem Node** (`local-cell` auf dem Control-Plane-Node, `remote-node` auf einem verbundenen Worker) oder ein **externer Anbieter** (`external-provider`; OpenNexus verwaltet dann nur DNS, SPF/DKIM-Einträge nach Angaben des Anbieters und zeigt die Zustellbarkeit). Pro Mail-Domäne gibt es genau einen **aktiven** Mail-Server.

### 2. Entwicklungs-Host: Plattformzellen statt Software auf dem Host

- **Bis das Image existiert (Stufe 0)** läuft auf einer Debian-13-VM: **Incus** (Zellen, Snapshots), **nftables** (Ausgangssperre, Portweiterleitung), **cloudflared** (Tunnel) und **nexusd** (root, systemd-Dienst). Installiert wird alles durch `scripts/host-setup.sh` (idempotent, ohne Eingabe, bricht bei unbekannter Debian-Version ab).
- **Auf dem Host läuft keine Hosting-Software.** Kein Caddy, kein PowerDNS, kein Postfix, kein PHP, kein Node.js auf dem Host. Alle **Plattformdienste** laufen in **Plattformzellen** (`p-edge`: Caddy; `p-dns`: PowerDNS; `p-mail`: Postfix/Dovecot/Rspamd; `p-ssh`: SSH-Gateway), jede aus einem **angeheftet signierten Image** (OCI-Digest, Store-Klasse `system`), je Node höchstens eine je Rolle. **Projekt-Workloads** laufen wie bisher in Projektzellen (`c-<ulid>`, ADR-0002).
- **Abweichung von ADR-0001** (unveränderlicher Host, Image statt Debian-Installation) gilt **ausschließlich für die Entwicklung**, ist hier ausdrücklich benannt und wird mit dem Image (Stufe 0) beendet: dann übernehmen signierte `sysext`-Rollenerweiterungen (Incus, nexusd, cloudflared) den Host; die Plattformzellen und alle Verträge bleiben unverändert. Der Entwicklungs-Host zählt **nicht** als Produktionsbeweis (Roadmap: Stufe 0 bleibt offen).
- Port 25: **eingehend nur zur Mail-Zelle, ausgehend nur aus der Mail-Zelle** (Begleitdokument 1, 2.3); für alle Projektzellen bleibt Port 25 gesperrt, auch im Modus `default`. Die Portweiterleitungen setzt nexusd typisiert und nur für Plattformrollen (`node.ports.set`).
- `cloudflared` läuft im Entwicklungs-Host als Systemdienst, später als Rolle des Images; die Konfiguration schreibt nexusd aus typisierten Argumenten (`ingress.tunnel.set`), der Host-Dienst wird über die systemd-D-Bus-Schnittstelle (feste Einheit `cloudflared.service`) gesteuert, nie über eine Shell.

### 3. Eingang und TLS

- **Ingress-Modi** (`/system/ingress`): **`tunnel`** (Cloudflare Tunnel, ferngesteuerter Tunnel mit Token; **keine offenen eingehenden Ports** für HTTP(S); Hostnamen werden über die Cloudflare-API als Tunnel-Routen veröffentlicht, DNS-CNAME auf `<tunnelId>.cfargotunnel.com` wird automatisch gesetzt, wenn die Zone beim Anbieter Cloudflare liegt) oder **`direct`** (öffentliche IP, Ports 80/443 zur Edge-Zelle). Mail (25/465/587/993) und DNS (53) laufen **nie** durch den HTTP-Tunnel; dafür braucht es `direct` mit öffentlicher IP (Mail-Zelle) bzw. externe Anbieter.
- **TLS:** **Caddy-ACME mit Let's Encrypt** in der Edge-Zelle. **DNS-01** über den DNS-Anbieter-Adapter (Cloudflare-API oder eigenes PowerDNS) für Wildcard-Zertifikate und für Hosts hinter dem Tunnel; **HTTP-01** nur, wenn der Host direkt erreichbar ist. **Staging-Aussteller** (`letsencrypt-staging`) für Tests (Einstellung, je Zertifikat wählbar), damit Ratenbegrenzungen von Let's Encrypt nicht getroffen werden. Weitere Aussteller: eigenes Zertifikat (PEM, Schlüssel write-only), Cloudflare-Origin-Zertifikat (hinter dem Cloudflare-Proxy).
- Die ACME-Einstellungen (E-Mail, Staging, Standard-Aussteller und -Challenge, Erneuerungsfrist) stehen in den globalen Einstellungen, Abschnitt `certificates`.

### 4. Mehrere Server bleiben synchron

- **Die Control Plane ist die einzige Quelle des Soll-Zustands** (Zonen, Einträge, Routen, Zertifikatsvorgaben, Postfächer, Aliase, Replikation). Der **Reconciler** vergleicht je Node Soll und Ist und führt jeden Node zum Soll; nexusd-Operationen sind idempotent. Abweichung wird als Drift gemeldet (offline: nur melden, wie bisher).
- **DNS:** Eigenes PowerDNS: ein **Primär** (Zelle `p-dns` auf einem Node) und **Sekundäre** auf weiteren Nodes (AXFR mit NOTIFY, **TSIG**-geschützt, Zonenübertragung nur an die konfigurierten Sekundären). Die Control Plane schreibt nur zum Primär (HTTP-API der PowerDNS-Zelle) und prüft je Zone die **Seriennummer je Node** (`sync.nodes[]`, Ereignis `dns.sync_lag`). Alternative: **Anbieter-Adapter** (Cloudflare, Hetzner, …); dann entfällt die eigene Replikation, die Control Plane gleicht Einträge mit der Anbieter-API ab.
- **Mail:** **Ein Mail-Node je Domain** (aktiv). Optional **Dovecot-Replikation (`dsync`)** zu einem **Standby-Node** (WireGuard, nur Postfächer der Domain, DKIM-Schlüssel wandern verschlüsselt direkt zwischen den nexusd-Instanzen, nie über die Control Plane). Der Standby nimmt keine Mail an und versendet nicht, bis ein Betreiber ihn bewusst aktiviert (Failover per Plan und Bestätigung: MX-Priorität und Rolle wechseln). Automatisches Failover ist **nicht** Teil dieses Stands (Risiko: geteilte Wahrheit, doppelter Versand).
- **Edge-Routen und Zertifikate:** Routen sind **je Node** (Zelle, Host); Zertifikate werden **je Node per ACME** beantragt, mit **einem gemeinsamen ACME-Konto-Schlüssel** (von der Control Plane erzeugt, an die Nodes verteilt, write-only). Entscheidung: **pro-Node-ACME mit DNS-01 und gemeinsamem Konto-Schlüssel**, weil es die einfachste Lösung ist: keine Verteilung privater Zertifikatsschlüssel, jeder Node kann allein erneuern, ein verlorener Node reißt keinen anderen mit. Nachteil: mehr Ausstellungen (Ratenbegrenzung, daher Staging für Tests und Wildcards, wo sinnvoll). Verworfene Alternative: Zertifikate zentral ausstellen und verschlüsselt über den Control-Plane-Speicher verteilen (mehr Schlüsselbewegung, mehr Angriffsfläche).

### 5. Kundenzugang je Umgebung: Dateien, Terminal, SSH/SFTP (Plesk-Funktionen, wo sinnvoll)

- **Dateimanager und Editor** (`/environments/{id}/files*`): Inhaltsoperation (`x-content`, Fähigkeiten `files.read|write`), pfadgebunden an das Wurzelverzeichnis der Umgebung, Symlinks werden in der Zelle aufgelöst, vor jedem Speichern entsteht ein Schnappschuss (N3) mit Rückweg „Zurück zum Stand vor dem Speichern“, optimistische Sperre über `mtime`. Bei Services aus Git/Compose warnt die Oberfläche (`ephemeral`): Änderungen gehen beim nächsten Deployment verloren.
- **Web-Terminal** (`terminal.use`, erneute Bestätigung, `x-content`): eine Shell **in der Zelle** als unprivilegierter Projektbenutzer, nie auf dem Host. Begründung der Ausnahme von „kein Shell-Durchreichen“: festes Argumentenvektor-Ziel `["/bin/bash","-l"]`, feste Umgebung, die Zelle ist die Isolationsgrenze des Kunden (Details in [nexusd-ops.md](../../contracts/nexusd-ops.md)). Standardmäßig ohne Mitschnitt; wird er eingeschaltet, wird er angekündigt.
- **SSH/SFTP** über einen **SSH-Gateway in der Plattformzelle `p-ssh`** auf einem Port, Zuordnung nach Schlüssel und `benutzer@umgebungs-slug` (Slug nur Anmeldebezeichnung, N14). Standard **nur SFTP**, eingesperrt; Shell je Benutzer abschaltbar/einschaltbar. Keine Passwort-Anmeldung. FTP aus; FTPS nur als bewusst aktivierte Altlast. **Der Host hat weiterhin kein SSH**; ADR-0003 (kein SSH als Orchestrierung) bleibt unberührt: das Gateway ist Kundenzugang, nicht Verwaltung.

## Alternativen

- **Stalwart sofort:** ein Dienst statt drei, aber eine wenige Wochen alte 1.0 (Konzept 7.3); Postfix/Dovecot/Rspamd ist erprobt. Bleibt Alternative.
- **Hosting-Software direkt auf dem Debian-Host (klassisches Panel):** schneller, aber genau die Architektur, die ADR-0001 ausschließt; nicht einmal als Entwicklungsabkürzung gewählt, weil Verträge und Sicherheitsmodell sonst zweimal gebaut würden.
- **Zertifikate zentral:** siehe oben, verworfen.
- **Mail über den Tunnel:** technisch nicht möglich (Cloudflare Tunnel transportiert HTTP(S); TCP nur über Zero-Trust-Clients).

## Konsequenzen

- Neue Verträge: Tags `DNS`, `Certificates`, `Mail`, `Runtimes` (inkl. Dateien, Terminal, SSH), `StoreSources`, `/system/ingress`; nexusd: Plattformzellen (`p-<rolle>`), `edge.*`, `dns.*`, `mail.*`, `ingress.*`, `runtime.install`, `node.ports.set`; Ereignisse `dns.*`, `certificate.*`, `mail.*`, `ingress.*`; Fehlerzustände und i18n-Familien.
- `scripts/host-setup.sh` (Umsetzung außerhalb dieses Vertragsstandes) installiert Incus, nftables, cloudflared, nexusd und legt die Plattformzellen über `platform.cell.ensure` an.
- Tests: Port-25-Matrix (nur Mail-Zelle ein- und ausgehend), keine Hosting-Software auf dem Host (`node.baseline`-Prüfung `host.no_hosting_software`), Zonenabgleich Primär/Sekundär mit TSIG (falsche Signatur wird abgelehnt), Zertifikatsausstellung gegen den Staging-Aussteller, Replikationsverzug wird gemeldet, Austausch des Mail-Adapters ändert keinen Vertrag.
- Offene Fragen: siehe Ende von [nexusd-ops.md](../../contracts/nexusd-ops.md) („Plattform-Zellen“) und den Bericht zu dieser Änderung (Mailserver-Wechsel einer Domain, Failover, IP-Reputation einer neuen Mail-IP, PTR bei Hostern).
