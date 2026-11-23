# OpenNexus OS — Gesamtkonzept

**Die Open-Source-Hosting-Distribution für Menschen, Entwickler und deren Kunden**

| | |
|---|---|
| Status | Vision + Architekturkonzept (führt „Project Blueprint" und „OpenNexus Product Concept v1.0" zusammen) |
| Version | 2.1 (neu: eingebaute lokale KI in 7.11, Cache und Bot-Schutz als Standard in 7.12) |
| Datum | 23. November 2026 |
| Arbeitsname | OpenNexus OS (Distribution) / OpenNexus (Plattform) |
| Vorbilder | Plesk (Hosting-Breite), Coolify (Developer-Workflow), Proxmox VE (Distribution als Produkt) |

**Konfidenz-Tags in diesem Dokument:** `[Sicher]` = belegt · `[Wahrscheinlich]` = starke Schlussfolgerung · `[Geraten]` = Lücke gefüllt, vor Umsetzung prüfen.

> Navigierbare Aufteilung derselben Inhalte: [Dokumentationsindex](../README.md).  
> Ungekürzte Originalfassung (Kapitel 0–22): [gesamtkonzept-volltext.md](gesamtkonzept-volltext.md).

---

## 0. Annahmen und was sich gegenüber den Quelldokumenten ändert

### 0.1 Getroffene Annahmen (nicht bestätigt)

| Thema | Annahme | Warum |
|---|---|---|
| Rahmen | Vision ohne Ressourcengrenze; die Reihenfolge in Kapitel 17 ist trotzdem für ein Kernteam von 2–3 Personen geschnitten | Eine Vision ohne Reihenfolge wird nie gebaut |
| E-Mail | Integriert, aber als eigene isolierte Einheit auf Basis eines fertigen Mailservers (Kandidat: Stalwart) | Mail selbst aus Postfix/Dovecot/Rspamd zu orchestrieren ist der teuerste Teil von Plesk |
| Frontend | Vue 3 + TypeScript, das ausschließlich die öffentliche API nutzt | Erzwingt API-first; drei Oberflächen aus einem Komponenten-Set |
| Clientportal | Optionaler Connector, nie Voraussetzung | Muss ohne Portal funktionieren |
| „Modelle trainieren" | Klassische Modelle lokal trainieren und offene Sprachmodelle lokal anpassen (Adapter). Nicht: eigene Grundmodelle von null | Grundmodell-Training braucht Rechenzentren |
| KI-Hardware | KI funktioniert abgestuft: Kern ohne GPU, Assistent besser mit GPU, Training nur mit GPU | Die meisten Mietserver haben keine GPU |

### 0.2 Die wichtigste Änderung: Distribution statt Panel

Beide Quelldokumente beschreiben ein Panel auf Debian/Ubuntu. Dieses Konzept beschreibt ein **eigenes Betriebssystem-Image**.

| Thema | Blueprint / Concept v1.0 | Dieses Konzept | Grund |
|---|---|---|---|
| Auslieferung | Provisioning-Skript auf Debian/Ubuntu | Unveränderliches OS-Image mit A/B-Updates | Kein Drift, Rollback in einem Reboot |
| Tenant-Isolation | Linux-User + PHP-FPM-Pool + chroot | Jedes Projekt ist eine eigene **Zelle** | Ein gehacktes WordPress darf nie den Nachbarn sehen |
| Docker | Ein Docker-Daemon pro Node | Eigene Container-Engine pro Projekt-Zelle | Kein geteilter Docker-Socket |
| PHP-Hosting | PHP-FPM-Pools auf dem Host | PHP als versionierte Runtime-Images in der Zelle | Eine Ausführungsart statt zwei |
| Virtualisierung | KVM/Incus bzw. Proxmox-Adapter | Incus fest eingebaut; Proxmox nur optional | Eine Distribution braucht ihre eigene VM-Schicht |
| Edge | NGINX (+ Apache) | Caddy als Edge, Apache nur im „Legacy-PHP"-Image | API-gesteuerte Konfiguration, ACME eingebaut |
| Mail | Postfix + Dovecot + Rspamd + ClamAV | Stalwart in eigener Mail-Zelle | Ein Dienst mit API |
| Queue/Cache | Redis + RabbitMQ | PostgreSQL als Queue; Valkey nur als Kundenprodukt | Weniger bewegliche Teile |
| Identität | Keycloak/Authentik als Pflicht | Eingebauter OIDC-Provider, externer IdP optional | Keycloak ist für Ein-Server zu schwer |
| Node-Zugriff | Ansible/SSH zuerst, Agent später | Agent von Tag 1, kein SSH | Auf eigenem OS kein Grund für SSH-Orchestrierung |
| Kundensicht | Clientportal ist Haupteinstieg | OpenNexus-Kundenansicht eigenständig; Portal per Connector | Muss ohne Portal funktionieren |

---

## 1. Vision

> **Ein Image booten, Domain eintragen, fertig: ein Server, der Websites, Apps, E-Mail, Datenbanken und VMs sicher betreibt. Der Kunde sieht nur, ob alles läuft und was er tun kann. Der Entwickler bekommt Git-Deployments und Container. Der Betreiber bekommt ein System, das sich selbst aktualisiert, sichert und repariert.**

### Die vier Versprechen

| Versprechen | Bedeutet konkret | Zielwert `[Geraten]` |
|---|---|---|
| **Sicher** | Projekte isoliert; System signiert und unveränderlich; Secrets nie im Klartext | Kompromittiertes Projekt erreicht kein anderes; Sicherheitsupdates ≤ 24 h |
| **Schnell** | Schnelle Websites und Bedienung | TTFB Edge-Cache < 50 ms; Website-Erstellung < 60 s; UI < 200 ms |
| **Erreichbar** | Hochverfügbar und barrierefrei | Workloads ohne Control Plane; WCAG 2.2 AA; mobil |
| **Connectbar** | UI = API = CLI = MCP | 100 % API-Abdeckung |

Siehe auch: [principles.md](principles.md) · [audiences.md](audiences.md)

---

## 2–4. Zielgruppen, Distribution, Leitprinzipien

Ausführlich:

- [audiences.md](audiences.md) — Kapitel 2
- Kapitel 3 (Warum Distribution): begründet im ADR [adr-0001-distribution-not-panel.md](../decisions/adr-0001-distribution-not-panel.md)
- [principles.md](principles.md) — Kapitel 4

### Marktlage (Kurz)

- `[Sicher]` Plesk-Preise 2026 erneut angehoben; Zusatzgebühren für verlängerten Support Ubuntu 20.04
- `[Sicher]` Coolify v4 stabil mit MCP; v5 trennt Control Plane, Broker und Host-Agent
- `[Wahrscheinlich]` Lücke: Plesk-Breite + Coolify-Workflow + Kundensicht in einem unveränderlichen OS

---

## 5. Das Betriebssystem

Siehe [architecture/os-image.md](../architecture/os-image.md) und [architecture/overview.md](../architecture/overview.md).

**Basis:** Debian 13 · mkosi · dm-verity · UKI/Secure Boot · A/B via systemd-sysupdate · Zustand auf ZFS · Kanäle stable/candidate/edge · kein SSH als Standard (Break-Glass zeitlich begrenzt).

**Installationswege:** ISO/USB · Cloud-Image · Rescue-Installer (wichtigster Weg) · Ersteinrichtung im Browser (&lt; 10 Minuten). Bewusst nicht: Paket auf bestehendes Debian.

**Risiko ZFS:** CDDL, nicht im Kernel; praktisch etabliert, vor Veröffentlichung juristisch prüfen; Ausweichlösung btrfs.

---

## 6. Die Projektzelle

Siehe [architecture/cells.md](../architecture/cells.md).

Stufen: Standard (unprivilegierter Systemcontainer) · Gehärtet (kleine VM) · Dediziert (volle VM). Incus verwaltet beides über dieselbe API. Eigene Container-Engine pro Zelle ist der zentrale Architekturentscheid.

---

## 7. Plattformdienste

Index: [platform/README.md](../platform/README.md)

| § | Dienst | Doc |
|---|---|---|
| 7.1 | Edge (Caddy, Coraza) | [edge.md](../platform/edge.md) |
| 7.2 | DNS (PowerDNS) | [dns.md](../platform/dns.md) |
| 7.3 | E-Mail (Stalwart) | [mail.md](../platform/mail.md) |
| 7.4 | Datenbanken | [databases.md](../platform/databases.md) |
| 7.5 | Dateien / S3 | [storage.md](../platform/storage.md) |
| 7.6 | Backups | [backups.md](../platform/backups.md) |
| 7.7 | Secrets | [secrets.md](../platform/secrets.md) |
| 7.8 | Identität | [identity.md](../platform/identity.md) |
| 7.9 | Beobachtbarkeit | [observability.md](../platform/observability.md) |
| 7.10 | Build | [build.md](../platform/build.md) |
| 7.11 | KI | [ai.md](../platform/ai.md) |
| 7.12 | Cache & Bot-Schutz | [cache-bot-protection.md](../platform/cache-bot-protection.md) |

---

## 8. Control Plane und Agent

Siehe [architecture/control-plane.md](../architecture/control-plane.md) und [architecture/agent-nexusd.md](../architecture/agent-nexusd.md).

| Komponente | Technik | Aufgabe |
|---|---|---|
| **nexusd** | Go, statische Binärdatei | Einziger privilegierter Prozess; typisierte Operationen |
| **Control Plane** | Symfony, PostgreSQL | Produktlogik, Rechte, Soll-Zustand, API, Jobs, Audit |
| **Reconciler** | Teil der Control Plane | Soll/Ist, Drift |
| **Jobs** | Symfony Messenger auf PostgreSQL | Asynchron, idempotent |
| **UI** | Vue 3 + TypeScript | Drei Sichten, ein Komponenten-Set |

---

## 9. Die drei Oberflächen

- [product/studio.md](../product/studio.md)
- [product/workbench.md](../product/workbench.md)
- [product/operator.md](../product/operator.md)

---

## 10. Kunden-Hub und Connectoren

Siehe [product/connectors.md](../product/connectors.md).

---

## 11. Connectbar: API, CLI, MCP

Siehe [api/README.md](../api/README.md).

---

## 12–14. Sicherheit, Schnell, Erreichbar

- [security/README.md](../security/README.md)
- Cache/Tempo: [platform/cache-bot-protection.md](../platform/cache-bot-protection.md)
- Verfügbarkeit und WCAG: Gesamtkonzept-Kapitel 14 (in security + product docs mitgeführt)

### Erreichbar (Kurz)

- Workloads unabhängig von der Control Plane
- Selbstheilung: Health-Check → Neustart → Rollback → Alarm
- Externe Überwachung, Statusseite
- WCAG 2.2 AA, mobil zuerst in der Kundensicht, Mehrsprachigkeit (DE/EN ab Start)

### Schnell (Kurz)

- HTTP/3, Early Hints, Cache-Schichten ab Werk
- FrankenPHP Worker-Modus, OPcache-Profile
- NVMe + ZFS; cgroup-Limits und PSI pro Zelle
- Kennzahl „Geschwindigkeit" in der Kundensicht

---

## 15. Migration

Siehe [migration/README.md](../migration/README.md). Plesk-Import hat höchste Priorität.

---

## 16. Lizenz, Editionen, Finanzierung

Siehe [governance/license-and-editions.md](../governance/license-and-editions.md).

---

## 17. Reihenfolge

Siehe [roadmap/stages.md](../roadmap/stages.md).

`[Wahrscheinlich]` Mit 2–3 Personen Stufe 0–2 in ca. 12 Monaten; Stufe 3–4 im zweiten Jahr. Allein/nebenbei: nur 0–1 in einem Jahr.

**Abweichung zum Concept v1.0:** Geschäfts-Integrationen hinter Mail und Importer — das System muss zuerst ohne Portal überzeugen.

---

## 18. Widersprüche zu den Quelldokumenten

1. **Linux-User/chroot** → Zelle pro Projekt  
2. **Ansible/SSH zuerst** → typisierter Agent von Tag 1  
3. **Proxmox als Schicht** → Incus eingebaut, Proxmox optional  
4. **Überladene Navigation** → max. sieben Punkte im Studio  
5. **Clientportal als Haupteinstieg** → eigenständiges Studio + Connector  
6. **Schwere Grundausstattung** (Keycloak, RabbitMQ, Redis, Prometheus-Stack, OpenBao) → schlanke Defaults, schwere Bausteine erst im Cluster  

**Übernommen:** Projekt als Grenze, Control Plane/Workload-Trennung, Soll-Zustand, Quelle-der-Wahrheit-Matrix, Webhook-Abgleich, Zahlungsausfall-Ablauf, Backup erst nach Restore, Mail als Subsystem, kuratierter Dienste-Katalog.

---

## 19. Risiken

Siehe [risks.md](../risks.md).

---

## 20. Offene Entscheidungen

Siehe [decisions/open-decisions.md](../decisions/open-decisions.md).

---

## 21. Erste 30 Tage

Siehe [roadmap/first-30-days.md](../roadmap/first-30-days.md).

---

## 22. Quellen

Eigene Grundlagen: „Project Blueprint: Next-Gen Open-Source Hosting & Developer Suite" · „OpenNexus Product Concept and Requirements v1.0".

Recherchiert am 23.11.2026:

- Coolify: https://temps.sh/blog/coolify-review-2026.md · https://www.bitdoze.com/coolify-v5-self-hosted-paas-review/ · https://docsearch.algolia.com/mcp/docs/repo/coollabsio/coolify · https://newreleases.io/project/github/coollabsio/coolify/release/v4.5.0
- Stalwart 1.0: https://linuxiac.com/stalwart-1-0-open-source-mail-server-reaches-its-first-stable-release/ · https://braindetox.xz/en/posts/stalwart_mail_server_v1_release_2026.html · https://github.com/stalwartlabs/mail-server
- Plesk-Preise 2026: https://www.plesk.com/?p=367320 · https://webhosting.today/?p=3683 · https://www.eurovps.com/faq/?p=412

Nicht recherchiert / vor Umsetzung prüfen: Incus-Funktionsumfang, FrankenPHP, Coraza/ModSecurity-Status, Valkey/Redis-Lizenz, MinIO-Status, systemd-sysupdate/mkosi, Inferenz-Werkzeuge, GPU-Zuweisung in Incus, Anubis, DSGVO und EU-KI-Verordnung für Training auf Kundendaten.
