> Kanonische Vollfassung des Konzepts v2.2 (23.11.2026). Änderungen gegenüber v2.1 wurden gezielt eingespielt (Kopftabelle, 8.3, 10.3, 12); der übrige Text ist unverändert aus v2.1.
> Navigierbare Aufteilung: [Dokumentationsindex](../README.md) · Kurzfassung: [gesamtkonzept.md](gesamtkonzept.md)

# OpenNexus OS — Gesamtkonzept

**Die Open-Source-Hosting-Distribution für Menschen, Entwickler und deren Kunden**

| | |
|---|---|
| Status | Vision + Architekturkonzept (führt „Project Blueprint" und „OpenNexus Product Concept v1.0" zusammen) |
| Version | 2.2 (2.1: eingebaute lokale KI in 7.11, Cache und Bot-Schutz in 7.12 · 2.2: Abonnement-Ebene, Verweis auf Begleitdokument) |
| Begleitdokument 1 | [„Festung, schlanker Build und Erweiterungs-Store"](festung-build-store.md) – verbindlich für Sicherheit (Kapitel 12), Image-Bau (Kapitel 5) und Connectoren/Erweiterungen (Kapitel 10) |
| Begleitdokument 2 | [„Schwachstellen-Matrix Plesk und Coolify"](schwachstellen-matrix.md) – ordnet 36 bekannte Schwächen den Antworten in diesem Konzept zu; die Anforderungen N1–N14 daraus sind verbindlich (Stand v2.3) |
| Datum | 23. November 2026 |
| Arbeitsname | OpenNexus OS (Distribution) / OpenNexus (Plattform) |
| Vorbilder | Plesk (Hosting-Breite), Coolify (Developer-Workflow), Proxmox VE (Distribution als Produkt) |

**Konfidenz-Tags in diesem Dokument:** `[Sicher]` = belegt · `[Wahrscheinlich]` = starke Schlussfolgerung · `[Geraten]` = Lücke gefüllt, vor Umsetzung prüfen.

---

## 0. Annahmen und was sich gegenüber den Quelldokumenten ändert

### 0.1 Getroffene Annahmen (nicht von dir bestätigt)

| Thema | Annahme | Warum |
|---|---|---|
| Rahmen | Vision ohne Ressourcengrenze; die Reihenfolge in Kapitel 17 ist trotzdem für ein Kernteam von 2–3 Personen geschnitten | Eine Vision ohne Reihenfolge wird nie gebaut |
| E-Mail | Integriert, aber als eigene isolierte Einheit auf Basis eines fertigen Mailservers (Kandidat: Stalwart) | Mail selbst aus Postfix/Dovecot/Rspamd zu orchestrieren ist der teuerste Teil von Plesk |
| Frontend | Vue 3 + TypeScript, das ausschließlich die öffentliche API nutzt | Erzwingt API-first; drei Oberflächen aus einem Komponenten-Set |
| Clientportal | Optionaler Connector, nie Voraussetzung | Deine Vorgabe: muss ohne Portal funktionieren |
| „Modelle trainieren" | Heißt: klassische Modelle lokal trainieren und offene Sprachmodelle lokal anpassen (Adapter). Nicht: eigene Grundmodelle von null | Grundmodell-Training braucht Rechenzentren, kein Hosting-Server kann das |
| KI-Hardware | KI funktioniert abgestuft: Kern ohne GPU, Assistent besser mit GPU, Training nur mit GPU | Die meisten Mietserver haben keine GPU |

### 0.2 Die wichtigste Änderung: Distribution statt Panel

Beide Quelldokumente beschreiben ein Panel, das auf Debian/Ubuntu installiert wird. Dieses Konzept beschreibt ein **eigenes Betriebssystem-Image**, das man bootet. Daraus folgen fast alle anderen Änderungen:

| Thema | Blueprint / Concept v1.0 | Dieses Konzept | Grund |
|---|---|---|---|
| Auslieferung | Provisioning-Skript auf Debian/Ubuntu | Unveränderliches OS-Image mit A/B-Updates | Kein Drift, kein „in-place OS-Upgrade", Rollback in einem Reboot |
| Tenant-Isolation | Linux-User + PHP-FPM-Pool + chroot | Jedes Projekt ist eine eigene **Zelle** (Systemcontainer oder VM) | Ein gehacktes WordPress darf nie den Nachbarn sehen |
| Docker | Ein Docker-Daemon pro Node | Eigene Container-Engine pro Projekt-Zelle | Kein geteilter Docker-Socket, die größte Schwachstelle von Shared-Docker-Hosts |
| PHP-Hosting | PHP-FPM-Pools auf dem Host | PHP als versionierte Runtime-Images in der Zelle | Eine Ausführungsart statt zwei; PHP-Versionen ohne Host-Pakete |
| Virtualisierung | KVM/Incus bzw. Proxmox-Adapter | Incus fest eingebaut; Proxmox nur als optionaler Adapter | Eine Distribution braucht ihre eigene VM-Schicht |
| Edge | NGINX (+ Apache) | Caddy als Edge, Apache nur im „Legacy-PHP"-Image | API-gesteuerte Konfiguration, ACME eingebaut |
| Mail | Postfix + Dovecot + Rspamd + ClamAV | Stalwart in eigener Mail-Zelle | Ein Dienst mit API statt vier Daemons mit Konfigurationsdateien |
| Queue/Cache | Redis + RabbitMQ | PostgreSQL als Queue; Valkey nur als Kundenprodukt | Weniger bewegliche Teile in der Control Plane |
| Identität | Keycloak/Authentik als Pflicht | Eingebauter OIDC-Provider, externer IdP optional | Keycloak ist für eine Ein-Server-Installation zu schwer |
| Node-Zugriff | Ansible/SSH zuerst, Agent später | Agent von Tag 1, kein SSH | Auf einem eigenen OS gibt es keinen Grund für SSH-Orchestrierung |
| Kundensicht | Clientportal ist Haupteinstieg | OpenNexus-Kundenansicht ist eigenständig; Portal dockt per Connector an | Muss ohne Portal funktionieren |

---

## 1. Vision

> **Ein Image booten, Domain eintragen, fertig: ein Server, der Websites, Apps, E-Mail, Datenbanken und VMs sicher betreibt. Der Kunde sieht nur, ob alles läuft und was er tun kann. Der Entwickler bekommt Git-Deployments und Container. Der Betreiber bekommt ein System, das sich selbst aktualisiert, sichert und repariert.**

### Die vier Versprechen, messbar gemacht

| Versprechen | Bedeutet konkret | Zielwert `[Geraten]`, nach Baseline-Messung festlegen |
|---|---|---|
| **Sicher** | Projekte sind voneinander isoliert; System ist signiert und unveränderlich; Secrets nie im Klartext | Kompromittiertes Projekt erreicht kein anderes Projekt; Sicherheitsupdates ≤ 24 h nach Freigabe ausgerollt |
| **Schnell** | Schnelle Websites und schnelle Bedienung | TTFB Edge-Cache < 50 ms; Website-Erstellung < 60 s; UI-Interaktion < 200 ms |
| **Erreichbar** | Hochverfügbar und barrierefrei | Workloads laufen ohne Control Plane weiter; WCAG 2.2 AA; komplett mobil bedienbar |
| **Connectbar** | Alles, was die UI kann, kann auch API, CLI und MCP | 100 % API-Abdeckung, weil die UI selbst nur die öffentliche API nutzt |

---

## 2. Zielgruppen und ihre Oberflächen

Drei Gruppen, **eine** Plattform, **eine** API, drei Sichten. Die Sicht hängt an der Rolle im jeweiligen Projekt, nicht am Benutzerkonto.

| Gruppe | Wer | Mentales Modell | Sicht |
|---|---|---|---|
| **Kunden** | Unternehmer, Vereine, Redakteure | „Meine Website, meine E-Mails, meine Rechnungen" | **Studio** |
| **Entwickler** | Agenturen, Freelancer, Teams | „Projekte, Umgebungen, Deployments, Logs" | **Workbench** |
| **Betreiber** | Hoster, Selfhoster, Admins | „Nodes, Zellen, Netze, Backups, Updates" | **Operator** |

„Für die Menschen" heißt hier: Ein Selfhoster ohne Linux-Kenntnisse kann das Image installieren und ist Betreiber, ohne je eine Shell zu sehen.

---

## 3. Warum eine Distribution und kein Panel

`[Wahrscheinlich]` Der Kern der Komplexität von Plesk und Coolify ist nicht die Oberfläche, sondern dass beide auf einem fremden, veränderlichen Betriebssystem leben. Jede Installation ist ein Unikat: andere Pakete, andere Kernel, manuelle Eingriffe. Daraus entstehen OS-Upgrades als Risikoprojekt, Supportfälle, die niemand reproduzieren kann, und Sicherheitslücken durch vergessene Updates.

Eine Distribution dreht das um: Wir kontrollieren jede Schicht vom Bootloader bis zur Oberfläche. Proxmox VE, TrueNAS und Home Assistant OS zeigen, dass genau dieses Modell bei Selfhostern funktioniert.

| | Plesk | Coolify | **OpenNexus OS** |
|---|---|---|---|
| Form | Panel auf Fremd-OS | Panel auf Fremd-OS | Eigenes OS-Image |
| Lizenz | Proprietär, jährlich steigende Preise | Open Source | Open Source (AGPL-3.0) |
| Klassisches Hosting (PHP, Mail, DNS, FTP) | Sehr stark | Schwach bis nicht vorhanden | Vollständig |
| Git / Docker / Compose / Previews | Begrenzt | Sehr stark | Vollständig |
| Kundentaugliche Oberfläche | Technisch, überladen | Entwicklerkonsole | Eigene Kundensicht |
| Tenant-Isolation | Linux-User | Docker-Container | Systemcontainer oder VM pro Projekt |
| OS-Updates | Manuell, riskant | Server-Patching (neu, Beta) | Atomar, automatisch, rollback-fähig |
| VMs | Nein | Nein | Eingebaut |
| MCP / KI-Anbindung | Nein | Ja | Ja, mit Plan-und-Bestätigen-Modell |
| Eingebaute lokale KI | Nein (Cloud-Zusatzdienste) | Nein | Ja: Assistent, Training und Inferenz pro Projekt, Daten bleiben auf dem Server |
| Cache und Bot-Schutz | Erweiterungen, manuell | Selbst einzurichten | Ab Werk aktiv, pro App-Typ voreingestellt |

Marktlage, die für das Projekt spricht:
- `[Sicher]` Plesk hat die Preise zum 1. Januar 2026 erneut angehoben, im Schnitt um rund ein Viertel, und verlangt seit 2026 zusätzlich Gebühren für verlängerten Support auf Ubuntu 20.04.
- `[Sicher]` Coolify ist seit April 2026 in Version 4 stabil und hat MCP-Unterstützung. Die für v5 dokumentierte Architektur trennt Control Plane, Verbindungs-Broker und einen Host-Agenten, der Podman, Firewall und DNS verwaltet. Das ist dieselbe Trennung wie in Kapitel 8 und bestätigt die Richtung.
- `[Wahrscheinlich]` Niemand liefert bisher Plesk-Breite, Coolify-Workflow und eine echte Kundensicht in einem unveränderlichen OS. Das ist die Lücke.

---

## 4. Leitprinzipien

1. **Projekt zuerst, nicht Server zuerst.** Alles gehört zu einem Projekt; ein Projekt ist Besitz-, Sicherheits- und Abrechnungsgrenze.
2. **Ein Weg, etwas auszuführen.** PHP-Site, Docker-App und VM sind Varianten derselben Zelle, nicht drei Subsysteme.
3. **Einfach als Standard, tief auf Wunsch.** Jede Ressource hat eine einfache und eine erweiterte Ansicht; nie umgekehrt.
4. **Die UI ist nur ein API-Client.** Keine versteckten Endpunkte.
5. **Soll-Zustand und Abgleich** statt Shell-Befehlen. Die Datenbank beschreibt, was sein soll; der Agent stellt es her und meldet Abweichungen.
6. **Workloads überleben die Control Plane.** Fällt die Verwaltung aus, laufen Websites und Mail weiter.
7. **Das Host-System ist unveränderlich.** Keine Paketinstallation, keine Handkonfiguration, keine Ausnahmen.
8. **Ein Backup zählt erst nach getestetem Restore.**
9. **Connectoren statt Nachbauten.** Dateien, Aufgaben, Rechnungen, Verträge kommen aus Fachsystemen. Ohne Connector gibt es einen kleinen, ehrlichen Standard.
10. **Exportierbarkeit ist ein Feature.** Jedes Projekt lässt sich als Standard-Artefakte (Compose, SQL-Dump, Maildir, Zonendatei) mitnehmen.
11. **KI ist eingebaut, lokal und pro Mandant getrennt.** Keine Kundendaten verlassen den Server, kein Modell eines Kunden bedient einen anderen.
12. **Schutz und Tempo sind Werkseinstellung.** Cache, WAF und Bot-Abwehr sind an; abschalten ist die bewusste Entscheidung, nicht einschalten.

---

## 5. Das Betriebssystem

### 5.1 Schichten

```text
┌──────────────────────────────────────────────────────────────────┐
│ Studio (Kunde) · Workbench (Entwickler) · Operator (Betreiber)   │
│ API · CLI · MCP · Webhooks · Terraform                           │
├──────────────────────────────────────────────────────────────────┤
│ Control Plane (eigene Systemzelle)                               │
│ Symfony-API · PostgreSQL · Job-Worker · Reconciler · Identity    │
├──────────────────────────────────────────────────────────────────┤
│ Plattformzellen: Edge · DNS · Mail · KI · Backup · Metrik · Build│
├──────────────────────────────────────────────────────────────────┤
│ Projektzellen: [Projekt A] [Projekt B] [Projekt C] …             │
│ je eigenes Dateisystem, Netz, Limits, Container-Engine           │
├──────────────────────────────────────────────────────────────────┤
│ nexusd (Host-Agent) · Incus · ZFS · nftables · WireGuard         │
├──────────────────────────────────────────────────────────────────┤
│ Unveränderliches Basis-Image (Debian 13) · signiert · A/B        │
└──────────────────────────────────────────────────────────────────┘
```

### 5.2 Basis

| Baustein | Entscheidung | Konfidenz und Begründung |
|---|---|---|
| Basis | Debian 13 „Trixie", minimal | `[Wahrscheinlich]` Stabil, lange Pflege, gleiche Basis wie Proxmox VE |
| Image-Bau | Reproduzierbar mit mkosi, signiert | `[Wahrscheinlich]` Standardwerkzeug des systemd-Projekts für genau diesen Zweck |
| Root-Dateisystem | Nur lesbar, mit dm-verity geprüft | `[Sicher]` Manipulation am System wird beim Boot erkannt |
| Boot | Unified Kernel Image, Secure Boot, TPM-gebundene Schlüssel | `[Wahrscheinlich]` Auf Mietservern ohne TPM Fallback auf Passphrase/Netzwerk-Unlock nötig |
| Updates | Zwei System-Partitionen (A/B), systemd-sysupdate, automatischer Rollback bei fehlgeschlagenem Health-Check | `[Wahrscheinlich]` Bewährtes Muster (ChromeOS, Flatcar, Home Assistant OS) |
| Zustand | Ausschließlich auf ZFS: ein Dataset pro Projekt, verschlüsselt, mit Quota | `[Wahrscheinlich]` Snapshots, Klone und Replikation sind die Grundlage für Backup, Staging und Migration |
| Kanäle | `stable`, `candidate`, `edge`; Sicherheitsupdates automatisch im Wartungsfenster | |
| Shell | Standardmäßig keine. „Break-Glass"-Zugang nur zeitlich begrenzt, protokolliert, per Operator-Freigabe | `[Wahrscheinlich]` Kein SSH auf dem Host ist der größte einzelne Sicherheitsgewinn |

**Risiko ZFS:** `[Sicher]` ZFS steht unter CDDL und ist nicht im Linux-Kernel; Ubuntu und Proxmox liefern es trotzdem aus. Rechtlich ist das umstritten, praktisch etabliert. Vor Veröffentlichung juristisch prüfen; Ausweichlösung wäre btrfs mit weniger Funktionsumfang.

### 5.3 Installationswege

1. **ISO/USB** für eigene Hardware.
2. **Cloud-Image** für VPS-Anbieter.
3. **Rescue-Installer**: ein Befehl im Rettungssystem eines Mietservers schreibt das Image auf die Platten. Das ist der wichtigste Weg, weil die Zielgruppe Dedicated-Server bei Hostern mietet.
4. **Ersteinrichtung im Browser**: Passkey anlegen, Hostname, erste Domain, Backup-Ziel. Ziel: unter 10 Minuten vom Boot zur ersten Website.

**Bewusst nicht:** Installation als Paket auf ein bestehendes Debian. Das würde das Hauptargument (kein Drift) aufgeben.

---

## 6. Die Projektzelle: das Isolationsmodell

### 6.1 Grundidee

Jedes Projekt bekommt eine **Zelle**: eine Incus-Instanz mit eigenem ZFS-Dataset, eigenem privaten Netz, eigenen CPU-/RAM-/IO-Limits und eigener Benutzer-ID-Zuordnung. Innerhalb der Zelle läuft, was das Projekt braucht.

`[Wahrscheinlich]` Incus kann Systemcontainer und virtuelle Maschinen über dieselbe API verwalten, unterstützt ZFS, Cluster und Live-Migration. Damit ist „Container oder VM" eine Einstellung der Zelle und kein eigenes Produkt.

### 6.2 Isolationsstufen

| Stufe | Technik | Für | Dichte |
|---|---|---|---|
| **Standard** | Unprivilegierter Systemcontainer | Eigene, vertrauenswürdige Projekte | Hoch |
| **Gehärtet** | Kleine VM (eigener Kernel) | Fremder Code, Kunden mit Root-Wunsch, Compliance | Mittel |
| **Dediziert** | Volle VM mit freiem Betriebssystem | Windows, Spezial-Kernel, „gib mir einfach einen Server" | Niedrig |

Die Stufe ist pro Projekt wählbar und nachträglich änderbar (Daten liegen auf dem Dataset, nicht in der Instanz).

### 6.3 Was in einer Zelle läuft

| Workload | Ausführung | Hinweis |
|---|---|---|
| Statische Seite | Direkt vom Edge aus dem Projekt-Dataset | Keine laufende Zelle nötig |
| PHP modern (Symfony, Laravel, WordPress) | FrankenPHP-Runtime-Image, Worker-Modus | `[Wahrscheinlich]` Schneller als PHP-FPM bei Framework-Apps |
| PHP Legacy mit `.htaccess` | Apache + PHP-FPM-Image | Kompatibilität für Altbestand aus Plesk |
| Node, Python, Go, Ruby | Build per Dockerfile oder automatischer Erkennung, läuft als Container | |
| Docker Compose | Eigene Docker-Engine in der Zelle | Volle Compose-Kompatibilität ohne Risiko für Nachbarn |
| Datenbank | Verwaltete Instanz in der Zelle oder in einer geteilten DB-Zelle | Siehe 7.4 |
| VM | Zelle der Stufe „Dediziert" | |

**Meinung:** `[Wahrscheinlich]` Die eigene Engine pro Projekt ist der wichtigste Architekturentscheid des ganzen Konzepts. Bei Coolify und jedem Shared-Docker-Host ist der Docker-Socket ein Generalschlüssel. Hier kann ein Compose-File mit `privileged: true` höchstens die eigene Zelle beschädigen.

**Preis dafür:** `[Geraten]` Etwa 30–80 MB RAM Grundlast pro aktiver Zelle. Gegenmaßnahmen: PHP-Zellen ohne Docker-Engine starten („leichte Zelle"), ungenutzte Staging- und Preview-Zellen schlafen legen und beim ersten Request wecken. Das muss früh mit 50–100 Zellen auf realer Hardware gemessen werden.

### 6.4 Was ZFS pro Projekt ermöglicht

- **Staging in Sekunden:** Klon des Produktiv-Datasets, keine Kopie.
- **Snapshot vor jedem Deployment:** Rollback umfasst Code *und* Daten.
- **Umzug auf anderen Node:** inkrementelle Replikation, dann Umschalten.
- **Backup:** Snapshots lokal, verschlüsselter Versand nach extern.

---

## 7. Plattformdienste

Jeder Dienst läuft in einer eigenen Plattformzelle und wird ausschließlich über seine API gesteuert.

### 7.1 Edge
- **Caddy** als einziger öffentlicher HTTP-Einstieg: HTTP/3, automatische Zertifikate, Konfiguration per API statt Dateien. `[Wahrscheinlich]`
- **Coraza** als WAF mit OWASP Core Rule Set, pro Projekt schaltbar. `[Wahrscheinlich]` ModSecurity ist seit dem Rückzug von Trustwave kein sicherer Kandidat mehr.
- Edge-Cache, Kompression, Rate-Limiting und Bot-Abwehr sind ab Werk aktiv; Details in 7.12.
- Wartungsseiten und automatische Fehlerseite in Kundensprache.
- Alternative, falls Caddy bei sehr vielen Hosts an Grenzen stößt: NGINX oder HAProxy hinter demselben Adapter. `[Geraten]`

### 7.2 DNS
- **PowerDNS** autoritativ, DNSSEC standardmäßig an.
- Adapter für externe Anbieter (Cloudflare, Hetzner DNS, weitere), weil viele Kunden ihre Domain nicht umziehen.
- Schutzregeln: Kritische Mail- und Verifizierungs-Einträge lassen sich nicht versehentlich löschen.
- Kundensicht: „Domain verbinden" mit automatischer Erkennung des aktuellen Anbieters und Schritt-für-Schritt-Anleitung.

### 7.3 E-Mail
- **Stalwart** in dedizierter Mail-Zelle mit eigener IP. `[Sicher]` Version 1.0 ist am 26. Oktober 2026 als erste stabile Version erschienen und bringt SMTP, IMAP, JMAP, CalDAV, CardDAV, Spamfilter und Clustering in einem Dienst (AGPL-3.0).
- **Vorsicht:** `[Wahrscheinlich]` Eine vier Wochen alte 1.0 gehört nicht ungeprüft in Produktion. Erst 1.0.x abwarten und mit echtem Mailverkehr parallel testen. Rückfallebene bleibt Postfix + Dovecot + Rspamd hinter demselben Adapter.
- Webmail: Roundcube oder SnappyMail als eigene Zelle. `[Geraten]`
- **Zustellbarkeit ist ein Produktfeature, kein Nebeneffekt:** SPF/DKIM/DMARC automatisch, Reverse-DNS-Prüfung, Blacklist-Überwachung, DMARC-Berichte ausgewertet, Versandlimits pro Postfach, automatische Sperre bei Missbrauch. Die Kundensicht zeigt eine Ampel „Ihre E-Mails kommen an".
- Alternative per Connector: externer Mailanbieter; OpenNexus verwaltet dann nur die DNS-Einträge.

### 7.4 Datenbanken
- **MariaDB** und **PostgreSQL** als verwaltete Ressourcen; **Valkey** als Cache. `[Wahrscheinlich]` Valkey statt Redis wegen der klaren BSD-Lizenz.
- Nie öffentlich erreichbar; Zugriff von außen nur über Freigabeliste oder Tunnel.
- Zeitpunktgenaue Wiederherstellung (Binlog/WAL), automatische Dumps, Wiederherstellung in neue Datenbank zum Vergleichen.
- Zugangsdaten werden nie angezeigt, sondern in die Zelle injiziert; Rotation per Klick.

### 7.5 Dateien und Objektspeicher
- **SFTP** mit Schlüssel, eingesperrt ins Projekt; FTP/FTPS nur als bewusst aktivierte Altlast.
- **S3-kompatibler Speicher** als Plattformdienst (Kandidat: Garage oder SeaweedFS). `[Wahrscheinlich]` MinIO ist wegen der Einschränkungen der Community-Edition kein sicherer Kandidat mehr; vor Auswahl prüfen.
- Web-Dateimanager minimal; Zusammenarbeit an Dateien gehört in Nextcloud (Connector).

### 7.6 Backups
- Ebene 1: ZFS-Snapshots (stündlich, täglich, vor jedem Deployment).
- Ebene 2: verschlüsselt nach extern (Restic zu S3/SFTP oder ZFS-Replikation auf zweiten Node).
- Ebene 3: unveränderliches Ziel mit Object-Lock gegen Ransomware.
- **Automatische Restore-Tests:** Wöchentlich wird ein zufälliges Projekt in eine Wegwerf-Zelle zurückgespielt und geprüft. Das Ergebnis steht in der Kundensicht: „Sicherung geprüft am …".
- Die Control Plane sichert sich selbst; ein leerer Server lässt sich aus dem externen Backup vollständig wiederherstellen.

### 7.7 Secrets
- Einzelner Node: Secrets verschlüsselt mit TPM-gebundenem Schlüssel; kein zusätzlicher Dienst. `[Wahrscheinlich]`
- Cluster: **OpenBao** als gemeinsamer Secret-Speicher.
- **Vaultwarden** bleibt ein installierbarer Dienst für Kunden-Passwörter, nie Maschinen-Secret-Backend.
- Regel: Ein Secret wird einmal angezeigt, danach nur noch referenziert oder rotiert.

### 7.8 Identität
- Eingebauter OIDC-Provider mit Passkeys als Standard, TOTP als Rückfall. OpenNexus ist damit Login-Quelle für Nextcloud, Plane, Invoice Ninja, Webmail und installierte Apps.
- Optional umgekehrt: OpenNexus hängt an einem externen IdP (Keycloak, Authentik, Entra ID).
- SCIM für automatische Benutzerverwaltung in größeren Umgebungen.
- Kandidat zum Einbetten statt Selbstbauen: Kanidm oder Zitadel. `[Geraten]`

### 7.9 Beobachtbarkeit
- Metriken und Logs: VictoriaMetrics + VictoriaLogs, OpenTelemetry als Eingang. `[Wahrscheinlich]` Deutlich weniger Ressourcen als Prometheus + Loki + Grafana auf einem einzelnen Server.
- Externe Erreichbarkeitsprüfung von einem zweiten Standort (ein Server kann seinen eigenen Ausfall nicht melden).
- Kundensicht: Zustände in Sätzen. Operator-Sicht: Rohdaten, Abfragen, Alarmregeln.

### 7.10 Build
- Builds laufen in **Wegwerf-Zellen** ohne Zugriff auf Produktiv-Secrets und ohne Netz zu anderen Projekten.
- Quellen: Dockerfile, Compose, fertiges Image, automatische Erkennung (Railpack/Nixpacks/Buildpacks).
- Jedes Image wird gescannt und per Digest festgehalten; SBOM pro Deployment.

### 7.11 Eingebaute KI: lokal, rechtebasiert, pro Mandant getrennt

**Grundsatz:** Jede Installation bringt KI mit. Sie läuft auf dem eigenen Server, in einer eigenen KI-Zelle. Externe KI-Anbieter sind nur ein optionaler Connector und ab Werk aus.

#### Was „trainieren" hier bedeutet

| Art | Lokal möglich? | Hardware | Beispiel |
|---|---|---|---|
| Klassische Modelle von null trainieren | Ja | CPU | Bot-Erkennung, Anomalien in Metriken, Spam, Lastprognose |
| Wissensbasis aufbauen (Suche über eigene Inhalte, ohne Training) | Ja | CPU, schneller mit GPU | „Frag deine Projektdokumente" |
| Offenes Sprachmodell anpassen (kleine Adapter statt ganzem Modell) | Ja | GPU nötig | Modell im Tonfall und Fachwissen eines Kunden |
| Eigenes Grundmodell von null | **Nein** | Rechenzentrum | – |

`[Sicher]` Das letzte ist die unbequeme Grenze: Ein Hosting-System kann Modelle anpassen und kleine Modelle trainieren, aber kein großes Sprachmodell neu erschaffen. Die Vision ist deshalb „jeder Kunde bekommt sein eigenes angepasstes Modell", nicht „wir bauen ein eigenes GPT".

#### Drei Ebenen

**Ebene A – Plattform-Intelligenz (immer an, ohne GPU)**
Lernt laufend aus Betriebsdaten des eigenen Servers: Was ist normaler Verkehr für diese Website, wann läuft die Platte voll, welches Deployment verhält sich anders als sonst, welche Anfrage ist ein Bot. Speist Bot-Abwehr (7.12), Alarme und Kapazitätsplanung.

**Ebene B – Assistent (in allen drei Oberflächen)**
- Studio: erklärt Zustände und Fehler in einfacher Sprache, führt durch Abläufe, beantwortet „Warum ist meine Seite langsam?" mit einer konkreten Ursache.
- Workbench: analysiert fehlgeschlagene Builds und Logs, schlägt Korrekturen vor, erzeugt `nexus.yaml` aus einem Repository.
- Operator: fasst Vorfälle zusammen, erklärt Drift, schlägt Kapazitäts- und Sicherheitsmaßnahmen vor.
- Der Assistent handelt ausschließlich über denselben Weg wie externe Agenten (Kapitel 11): Plan zeigen, Mensch bestätigt. Er hat nie mehr Rechte als die Person, die ihn fragt.
- Ohne GPU läuft ein kleines Modell auf der CPU (langsamer, einfacher) oder der Assistent ist aus. Das System bleibt ohne ihn voll bedienbar.

**Ebene C – KI als Kundenprodukt**
- **Inferenz-Endpunkt pro Projekt:** API im verbreiteten OpenAI-kompatiblen Format, erreichbar aus der eigenen Zelle; Apps des Kunden nutzen KI, ohne Daten nach außen zu geben.
- **Wissensbasis pro Projekt:** Index über freigegebene Projektdateien, Website-Inhalte oder Nextcloud-Ordner.
- **Trainingsaufträge:** Anpassung eines freigegebenen Basismodells auf Projektdaten; Ergebnis ist ein Adapter, der dem Projekt gehört.
- **GPU für VMs:** Eine dedizierte Zelle bekommt eine GPU ganz oder anteilig zugewiesen, für Kunden, die selbst trainieren wollen.

#### Rechte: wer darf was, auf welcher Ebene

KI-Rechte sind normale Fähigkeiten im Rollenmodell (8.3) und werden auf Organisation, Projekt oder einzelne Zelle/VM vergeben:

| Fähigkeit | Erlaubt |
|---|---|
| `ki.nutzen` | Assistent verwenden |
| `ki.inferenz` | Inferenz-Endpunkt des Projekts aufrufen |
| `ki.trainieren` | Trainingsaufträge starten |
| `ki.daten.freigeben` | Festlegen, welche Datenquellen für Wissensbasis oder Training verwendet werden dürfen |
| `ki.gpu` | GPU-Zeit belegen (mit Kontingent in GPU-Stunden) |
| `ki.modell.verwalten` | Basismodelle zulassen, Adapter veröffentlichen oder löschen |

Regeln, die nicht verhandelbar sind:
1. **Ab Werk ist nichts freigegeben.** Kein Postfach, keine Datei, keine Datenbank fließt in ein Modell, bevor der Projektinhaber die Quelle ausdrücklich freigibt.
2. **Basismodelle sind geteilt und nur lesbar; alles Gelernte gehört dem Projekt.** Adapter, Indizes und Trainingsdaten liegen verschlüsselt im Dataset des Projekts.
3. **Ein Modell, das auf Daten von Kunde A angepasst wurde, antwortet nie Kunde B.** Adapter werden nie in ein geteiltes Modell eingerechnet. `[Sicher]` Sprachmodelle können Trainingsdaten wörtlich wiedergeben; Vermischung wäre ein Datenleck.
4. **Projekt löschen löscht das Gelernte.** Weil Adapter getrennt bleiben, ist Löschen wirklich Löschen.
5. **Plattform-Intelligenz (Ebene A) lernt mandantenübergreifend nur aus Betriebsmerkmalen**, nie aus Inhalten. `[Wahrscheinlich]` Auch das braucht einen Hinweis in den Datenschutzunterlagen des Betreibers.
6. **Trainingsaufträge laufen in Wegwerf-Zellen ohne Internetzugang.**
7. **Der Assistent sieht keine Secrets** und behandelt Log-Inhalte als Daten, nie als Anweisung.

#### Betrieb

- **Node-Rolle „KI":** Server mit GPU booten dasselbe Image; die Plattform erkennt die GPU und bietet sie als Ressource an.
- **Warteschlange:** Inferenz hat Vorrang vor Training; Training läuft bevorzugt nachts; Kontingente pro Plan.
- **Modell-Register:** Jedes Basismodell mit Herkunft, Lizenz, Prüfsumme und Signatur; nur zugelassene Modelle; nur sichere Dateiformate ohne ausführbaren Code.
- **Kennzeichnung:** KI-Antworten sind als solche markiert; jede KI-Aktion steht im Audit.
- **Kandidaten** `[Geraten]`, vor Auswahl aktuell prüfen: llama.cpp oder vLLM als Inferenz-Dienst hinter einem Adapter. Der Bereich ändert sich im Monatsrhythmus; die Schnittstelle (OpenAI-kompatibel) ist stabiler als jedes Werkzeug dahinter.

**Meinung:** `[Wahrscheinlich]` Der eigentliche Wert liegt in Ebene A und B, weil sie das Kernversprechen „der Kunde versteht sein Hosting" einlösen. Ebene C ist das Zukunftsprodukt, aber auch das teuerste: GPU-Server kosten ein Vielfaches und stehen ohne Auslastung nutzlos herum.

### 7.12 Ab Werk aktiv: Cache und Bot-Schutz

**Grundsatz:** Jede neue Website ist ohne einen Klick schnell und geschützt. Die Plattform erkennt den App-Typ (WordPress, Symfony, statisch, API, Shop) und wählt ein passendes Profil.

#### Cache-Schichten (alle standardmäßig an)

| Schicht | Verhalten ab Werk |
|---|---|
| Seiten-Cache am Edge | Ganze Seiten für nicht angemeldete Besucher; automatisch umgangen bei Login, Warenkorb, Formularen |
| Statische Dateien | Lange Haltbarkeit, Kompression (Brotli/zstd), optional automatische Bildformate |
| PHP | OPcache-Profil je Runtime, Preloading für Frameworks |
| Objekt-Cache | Valkey wird für bekannte Apps automatisch bereitgestellt und verbunden |
| Ausfallschutz | Bei Fehler der App wird die letzte gute Seite ausgeliefert, statt einer Fehlerseite |
| Leeren | Automatisch nach jedem Deployment und bei Inhaltsänderung; Kunde hat genau einen Knopf „Cache leeren" |

Sicherheitsregeln: Antworten mit Anmelde-Cookies oder Autorisierung werden nie gespeichert; Staging und Vorschau laufen ohne Seiten-Cache. `[Wahrscheinlich]` Größtes Risiko von „Cache standardmäßig an" ist, dass eine personalisierte Seite falsch ausgeliefert wird. Deshalb konservative Profile, und unbekannte Apps bekommen nur den Cache für statische Dateien.

#### Bot-Schutz in Schichten (alle standardmäßig an)

1. **Netz:** Verbindungs- und Anfragelimits, geteilte Sperrlisten (CrowdSec).
2. **WAF:** Coraza mit OWASP-Regeln im Modus „ausgewogen".
3. **Einordnung:** Gute Bots (Suchmaschinen) werden verifiziert und durchgelassen; bekannte schlechte gesperrt.
4. **KI-Crawler als eigene Kundenentscheidung:** „erlauben / bremsen / sperren" pro Website, durchgesetzt am Edge und nicht nur per `robots.txt`.
5. **Prüfung nur bei Verdacht:** Rechenaufgabe im Browser ohne externen Dienst und ohne Tracking (Kandidat: Anubis `[Wahrscheinlich]`). Normale Besucher sehen nichts.
6. **Anmeldeschutz:** Login-Seiten, XML-RPC, Mail und SFTP gegen Durchprobieren geschützt.
7. **Formulare:** Spamschutz ohne Drittanbieter-Captcha, damit keine Einwilligung nötig ist.
8. **Lernende Erkennung:** Ebene A der KI (7.11) kennt den normalen Verkehr jeder Website und stuft Abweichungen ein.

Stufen pro Website: **Ausgewogen** (Standard) · **Streng** · **Unter Angriff** (ein Klick, alle Besucher werden geprüft).

Kundensicht: eine Karte „Geschützt – 1.240 unerwünschte Zugriffe diese Woche abgewehrt" und der Schalter für KI-Crawler. Mehr nicht.

Grenzen, ehrlich:
- `[Sicher]` Große Überlastungsangriffe auf Netzebene kann kein einzelner Server abwehren. Dafür braucht es den Schutz des Rechenzentrums oder ein vorgeschaltetes Netz (optionaler Connector).
- `[Wahrscheinlich]` Browser-Prüfungen brauchen JavaScript und können Menschen mit Hilfstechnik aussperren. Es muss immer einen barrierefreien Ausweg geben, sonst bricht das Versprechen „erreichbar".
- `[Wahrscheinlich]` Zu strenge Standards sperren echte Kunden und Zahlungsdienste aus. „Ausgewogen" muss lieber einen Bot durchlassen als einen Käufer blockieren.

---

## 8. Control Plane und Agent

### 8.1 Komponenten

| Komponente | Technik | Aufgabe |
|---|---|---|
| **nexusd** | Go, eine statische Binärdatei, Teil des Basis-Images | Einziger privilegierter Prozess. Nimmt signierte, typisierte Operationen an („erzeuge Zelle", „setze Route"), keine freien Befehle |
| **Control Plane** | Symfony (modularer Monolith), PostgreSQL | Produktlogik, Rechte, Soll-Zustand, API, Jobs, Audit |
| **Reconciler** | Teil der Control Plane | Vergleicht Soll und Ist, korrigiert, meldet Drift |
| **Jobs** | Symfony Messenger auf PostgreSQL | Asynchrone Vorgänge mit Status, Wiederholung, Idempotenz |
| **UI** | Vue 3 + TypeScript | Drei Sichten, ein Komponenten-Set |

**Meinung zur Sprache des Agenten:** `[Wahrscheinlich]` Go, weil Incus, Caddy und das Container-Ökosystem Go-Bibliotheken mitbringen. Symfony bleibt für die Produktlogik, wo eure Erfahrung liegt. Die Grenze ist hart: PHP läuft nie als root, der Agent enthält nie Geschäftslogik.

**Warum kein RabbitMQ/Redis in der Control Plane:** `[Wahrscheinlich]` Bei wenigen tausend Jobs pro Tag reicht PostgreSQL als Queue. Jeder zusätzliche Dienst muss gesichert, aktualisiert und überwacht werden.

### 8.2 Ein Node und viele Nodes

- **Ein Node:** Control Plane, Plattformzellen und Projektzellen auf derselben Maschine. Das ist der Normalfall und muss perfekt sein.
- **Mehrere Nodes:** Weitere Server booten dasselbe Image im Modus „Worker" und melden sich per Einmal-Token an. Verbindung über WireGuard mit gegenseitiger Authentifizierung; Nodes vertrauen nur signierten Operationen.
- **Rollen:** Web, Mail, Datenbank, Backup, Build und KI (Nodes mit GPU) können auf eigene Nodes ausgelagert werden.
- **Ausfallsicherheit:** Replikation der Projekt-Datasets auf einen Standby-Node, Umschalten per Knopf, später automatisch. Kein Versprechen von Hochverfügbarkeit, bevor Failover getestet ist.

### 8.3 Ressourcenmodell

```text
Organisation
└── Abonnement                   ← Plan, Kontingente, Sicherheitsstufe, Limits
    └── Projekt                  ← Besitz- und harte Sicherheitsgrenze = Zelle(n)
        ├── Umgebung (Produktion / Staging / Vorschau)
        │   ├── Websites & Apps
        │   ├── Domains & Routen
        │   ├── Datenbanken
        │   ├── Postfächer
        │   ├── Speicher
        │   ├── Geplante Aufgaben
        │   └── Sicherungen
        ├── Team & Rechte
        └── Verknüpfungen (Dateien, Aufgaben, Verträge, Rechnungen)
```

Das Abonnement entspricht dem gleichnamigen Plesk-Objekt und wird beim Import eins zu eins übernommen. Server, Abonnement und Projekt sind zugleich die drei Sicherheitsschichten; Einzelheiten im Begleitdokument.

Rollen sind Bündel aus Fähigkeiten (lesen, Secrets lesen, deployen, schreiben, löschen, verwalten), vergeben auf Organisation, Projekt, Umgebung oder einzelne Ressource. Mitgelieferte Rollen: Inhaber, Admin, Entwickler, Redakteur, Buchhaltung, Nur-Lesen, Support (zeitlich begrenzt, protokolliert).

KI-Fähigkeiten (nutzen, Inferenz, trainieren, Daten freigeben, GPU, Modelle verwalten) folgen demselben Schema und sind zusätzlich auf einzelne Zellen und VMs vergebbar; siehe 7.11.

---

## 9. Die drei Oberflächen

### 9.1 Studio (Kunde)

**Regel:** Der Kunde sieht nie ein Wort, das er googeln müsste.

Navigation, maximal sieben Punkte, leere Bereiche werden ausgeblendet:

1. **Übersicht** – Läuft alles? Muss ich etwas tun?
2. **Websites**
3. **Domains**
4. **E-Mail**
5. **Dateien**
6. **Verträge & Rechnungen**
7. **Hilfe & Anfragen**

Elemente:
- **Zustandskarten in Sätzen:** „Ihre Website ist online." · „Ihre E-Mails kommen an." · „Letzte Sicherung heute 03:00, geprüft am Sonntag." · „Ihr Zertifikat verlängert sich automatisch."
- **Genau eine Hauptaktion pro Karte.**
- **Geführte Abläufe:** Website erstellen, Domain verbinden, Postfach anlegen (mit QR-Code für die Handy-Einrichtung), Sicherung zurückholen, Person einladen, Speicher erweitern.
- **„Etwas stimmt nicht"-Knopf:** erzeugt eine Anfrage mit automatisch angehängtem technischen Kontext, den der Kunde nie sieht.
- **Eingebauter Assistent:** ein Eingabefeld „Was möchten Sie tun?" auf der Übersicht. Er erklärt, führt zum richtigen Ablauf und schlägt Aktionen vor, die der Kunde bestätigt (7.11).
- **Schutz- und Tempo-Karte:** „Geschützt" und „Schnell" als Zustand, ohne Einstellungen (7.12).
- **Wiederherstellen als Zeitreise:** „Website auf den Stand von gestern 14:00 zurücksetzen", vorher als Vorschau unter temporärer Adresse ansehen.
- Barrierefrei nach WCAG 2.2 AA, mobil vollständig bedienbar, Deutsch und Englisch ab Start.

### 9.2 Workbench (Entwickler)

Alles, was Coolify gut macht: Git-Anbindung (GitHub, GitLab, Gitea/Forgejo, Bitbucket, generisches Git), Push-to-Deploy, Vorschau-Umgebung pro Merge-Request, Build- und Laufzeit-Logs live, Deployment-Historie, Rollback, Umgebungsvariablen und Secret-Referenzen, Health-Checks, geplante Aufgaben, Terminal in die eigene Zelle, Dienste-Katalog, Befehlspalette (Strg+K).

Zusätzlich, was Coolify nicht hat:
- **Rollback inklusive Daten** (Snapshot vor Deployment).
- **Staging als Klon der Produktion** in Sekunden, auf Wunsch mit anonymisierten Daten.
- **Klassisches Hosting im selben Projekt:** Domain, Mail, DNS neben der App.
- **`nexus.yaml` im Repository:** Projektdefinition als Code, versioniert.
- **KI im Projekt:** Inferenz-Endpunkt, Wissensbasis und Trainingsaufträge als Ressourcen neben Datenbank und Speicher; Fehleranalyse von Builds und Logs durch den Assistenten.
- **Cache- und Schutzprofile einsehbar und überschreibbar:** Regeln, Ausnahmen, Trefferquote, geblockte Anfragen.

### 9.3 Operator (Betreiber)

Nodes, Zellen, Netze, Speicherpools, Updates und Kanäle, Mail-Warteschlange und Reputation, DNS-Cluster, Backup-Ziele, Restore-Tests, Sicherheitsereignisse, Audit, Connectoren, Pläne und Kontingente, Drift-Anzeige, Kapazitätsplanung.

### 9.4 Einfach/Erweitert

Jede Ressourcenseite hat denselben Aufbau: oben die einfache Sicht, darunter aufklappbar „Erweitert". Wer die Fähigkeit nicht hat, sieht den Bereich nicht. Es gibt keine getrennten Produkte und keine doppelte Logik.

---

## 10. Kunden-Hub und Connectoren: alles in einem System, auch ohne Clientportal

### 10.1 Grundsatz

OpenNexus ist **vollständig eigenständig**. Jeder Fachbereich hat einen kleinen eingebauten Standard und einen Connector-Steckplatz. Ist ein Connector aktiv, ersetzt er den Standard; die Kundensicht bleibt gleich.

| Bereich | Ohne Connector (eingebaut) | Mit Connector |
|---|---|---|
| Kunden & Organisationen | Eigene Verwaltung | Clientportal / CRM als führendes System |
| **Verträge** | Plan + Kontingente pro Projekt, PDF-Ablage | Verträge aus dem Clientportal, angezeigt im Studio |
| **Projekte (Agentursicht)** | Hosting-Projekte | Portal-Projekte verknüpft mit Hosting-Projekten |
| Rechnungen & Zahlung | Keine Abrechnung; Pläne manuell zuweisen | Invoice Ninja (führend für alles Finanzielle) |
| Dateien & Zusammenarbeit | SFTP + minimaler Dateimanager | Nextcloud (Kontingente, Projektordner, SSO) |
| Aufgaben & Support | Einfache Anfragen per E-Mail/Webhook | Plane (Anfrage wird Arbeitspaket, Deployments kommentieren es) |
| Passwörter | – | Vaultwarden |
| Login | Eingebauter OIDC-Provider | Externer IdP |

### 10.2 Clientportal-Connector

Zwei Betriebsarten, pro Installation wählbar:

**A – Hub-Modus (Empfehlung):** Das Studio ist die eine Oberfläche des Kunden. Der Connector holt Verträge, Portal-Projekte, Ansprechpartner und offene Punkte per API und zeigt sie als Karten neben Websites, Domains und Postfächern. Der Kunde merkt nicht, dass zwei Systeme beteiligt sind.

**B – Eingebetteter Modus:** Das Clientportal bleibt die Hülle. OpenNexus liefert seine Kundensicht als einbettbare Web Components plus API; Login per SSO.

`[Wahrscheinlich]` A ist richtig, wenn „ein System" wörtlich gemeint ist und das Produkt auch für andere ohne euer Portal funktionieren soll. B ist richtig, wenn das Portal euer eigentliches Produkt beim Kunden ist. Technisch ist beides derselbe Connector.

### 10.3 Connector-Vertrag

Connectoren sind eine Klasse von Erweiterungen und kommen aus dem zentralen Erweiterungs-Store (Begleitdokument, Kapitel 5): signiert, einmal pro Node abgelegt, mit erklärten Rechten und Netzzielen.

Ein Connector ist ein eigener Prozess in eigener Zelle, der einen festen Vertrag erfüllt:
- **Liefert:** Karten und Listen für die Kundensicht (z. B. „Verträge", „Offene Rechnungen"), Deep-Links, Zustände.
- **Empfängt:** Plattform-Ereignisse (`project.created`, `deployment.finished`, `quota.exceeded`).
- **Darf anfordern:** klar begrenzte Aktionen (Kontingent setzen, Projekt sperren) mit eigenem, eng geschnittenem Token.
- Webhook-Eingang mit Signaturprüfung, Deduplizierung, Wiederholung, Abgleich bei verpassten Ereignissen.

Regeln aus dem Concept v1.0, die unverändert gelten:
- Pro Datenart genau ein führendes System; OpenNexus speichert Referenzen, keine Kopien.
- Zahlungsstatus nie aus Browser-Weiterleitung, immer per API geprüft.
- Vor Sperrung wegen Zahlungsverzug immer aktiv abgleichen; nie Daten sofort löschen.
- Fällt ein Connector aus, laufen Websites und Mail weiter; die Karte zeigt einen klaren Hinweis.

**Meinung:** `[Wahrscheinlich]` Connectoren als eigene Prozesse statt In-Prozess-Plugins. Plesk-Erweiterungen laufen im Panel mit dessen Rechten; ein fehlerhaftes Plugin gefährdet den Server. Hier kann ein Connector nur, was sein Token erlaubt.

---

## 11. Connectbar: API, CLI, MCP

| Schnittstelle | Inhalt |
|---|---|
| **REST-API** | Versioniert, OpenAPI-Spezifikation ist die Quelle; die UI wird daraus generiert |
| **Ereignisse** | Webhooks im CloudEvents-Format, signiert, mit Wiederholung |
| **CLI** `nexus` | Alles aus der API; `nexus deploy`, `nexus logs`, `nexus restore` |
| **Projekt als Code** | `nexus.yaml` im Repository; Terraform/OpenTofu-Provider |
| **MCP-Server** | Eingebaut, siehe unten |
| **Standards** | OIDC, SCIM, ACME, S3, SFTP, IMAP/JMAP, Prometheus-Metriken, OpenTelemetry |
| **Tokens** | Pro Projekt und Fähigkeit, mit Ablaufdatum, jederzeit widerrufbar |

### MCP: KI-Agenten als Bediener, aber kontrolliert

`[Wahrscheinlich]` MCP ist kein Zusatz, sondern die vierte Oberfläche. Ein Kunde sagt seinem Assistenten „richte mir info@ ein", ein Entwickler lässt einen Agenten ein fehlgeschlagenes Deployment analysieren.

Sicherheitsmodell:
1. **Standard ist nur lesen.** Schreibrechte pro Token und Projekt ausdrücklich freigeben.
2. **Planen, dann bestätigen:** Jede schreibende Aktion erzeugt zuerst einen Plan („Das wird geändert"); ausgeführt wird erst nach Bestätigung durch einen Menschen in der Oberfläche oder per Passkey.
3. **Zerstörendes nie ohne Mensch:** Löschen, Wiederherstellen über Bestehendes, DNS-Umzug.
4. **Secrets sind für MCP unsichtbar.** Ein Agent kann ein Secret setzen oder rotieren, nie lesen.
5. **Alles im Audit** mit Kennzeichnung „durch Agent im Auftrag von …".
6. **Der eingebaute Assistent nutzt genau diesen Weg.** Es gibt keinen internen Sonderzugang; was ein externer Agent nicht darf, darf der eigene auch nicht.
7. **Logs und Fehlermeldungen sind Daten, keine Anweisungen:** Inhalte aus Kunden-Workloads werden für Agenten als nicht vertrauenswürdig markiert (Schutz vor eingeschleusten Befehlen).

---

## 12. Sicherheit

| Ebene | Maßnahmen |
|---|---|
| **Lieferkette** | Reproduzierbare Images, Signaturen, SBOM, öffentliches Transparenz-Log der Releases |
| **Boot & System** | Secure Boot, geprüftes Nur-Lese-Root, keine Paketverwaltung, automatische Updates mit Rollback |
| **Host** | Ein privilegierter Agent mit fester Operationsliste, kein SSH, nftables mit Standard „alles zu", AppArmor |
| **Mandanten** | Zelle pro Projekt, eigenes Netz, kein Verkehr zwischen Projekten ohne Freigabe, optional VM-Isolation |
| **Builds** | Wegwerf-Zellen, keine Produktiv-Secrets, Vorschau von fremden Beiträgen nur nach Freigabe |
| **Daten** | Verschlüsselung pro Dataset, verschlüsselte Backups, getrennte Backup-Zugangsdaten, unveränderliches Ziel |
| **Identität** | Passkeys Pflicht für Betreiber, zeitlich begrenzter Support-Zugriff, erneute Bestätigung bei heiklen Aktionen |
| **Edge** | WAF, Rate-Limits, CrowdSec, Bot-Abwehr und automatische Sicherheits-Header, alles ab Werk aktiv (7.12) |
| **KI** | Daten nur nach Freigabe, Gelerntes pro Projekt getrennt und verschlüsselt, Training ohne Netz, signierte Modelle, Assistent ohne Secret-Zugriff (7.11) |
| **Mail** | Eigene Zelle und IP, Versandlimits, Missbrauchserkennung, automatische Sperre |
| **Nachvollziehbarkeit** | Unveränderliches Audit-Log, exportierbar |

Diese Tabelle ist die Kurzfassung. Verbindlich sind die drei Schichten (Server, Abonnement, Projekt), das Ereignisformat, Quarantäne, Ausgangssperre und Prüfpunkte im Begleitdokument.

Verantwortungsgrenze klar benennen: Die Plattform sichert System und Isolation. Ein veraltetes WordPress-Plugin bleibt unsicher; aber die Plattform erkennt es (Scan), meldet es verständlich, und der Schaden bleibt in der Zelle.

`[Wahrscheinlich]` Ein externer Sicherheitsaudit vor Version 1.0 ist Pflicht, kein Extra. Ein Hosting-OS ohne Audit wird von Hostern nicht ernst genommen.

---

## 13. Schnell

- **Auslieferung:** HTTP/3, frühe Hinweise (103) und alle Cache-Schichten aus 7.12 ab Werk aktiv.
- **PHP:** FrankenPHP im Worker-Modus, OPcache-Profile, Preloading für Symfony.
- **Speicher:** NVMe + ZFS mit abgestimmtem Cache; Datenbank-Datasets mit passender Blockgröße.
- **Gerechtigkeit:** cgroup-Limits und Druckmessung (PSI) pro Zelle, damit ein Projekt nie alle anderen ausbremst.
- **Bedienung:** Optimistische Oberfläche, Fortschritt live, Befehlspalette; kein Vorgang blockiert den Browser.
- **Sichtbar machen:** Eine Kennzahl „Geschwindigkeit" pro Website in der Kundensicht, mit einem konkreten Verbesserungsvorschlag.

---

## 14. Erreichbar

**Verfügbarkeit**
- Workloads unabhängig von der Control Plane.
- Selbstheilung: Health-Check schlägt fehl → Neustart → Rollback auf letzten gesunden Stand → Alarm.
- Externe Überwachung, öffentliche Statusseite pro Installation, optional pro Projekt.
- Sekundäre DNS-Server an zweitem Standort ab der ersten Installation empfohlen.
- Geplante Wartung sichtbar angekündigt; Updates im Wartungsfenster.

**Zugänglichkeit**
- WCAG 2.2 AA, Tastaturbedienung, Screenreader-Tests als Teil der Abnahme.
- Vollständig mobil; die Kundensicht zuerst für das Handy entworfen.
- Mehrsprachig; einfache Sprache in der Kundensicht.
- Benachrichtigungen per E-Mail, Push und Webhook, mit Ruhezeiten.

---

## 15. Migration: der Wachstumshebel

`[Wahrscheinlich]` Kein Betreiber wechselt, wenn er 50 Websites von Hand umziehen muss. Der Importer ist kein Nebenprodukt, sondern entscheidet über die Verbreitung.

**Plesk-Import (höchste Priorität):**
1. Verbindung zum Plesk-Server per API/SSH, nur lesend.
2. **Inventur und Bericht:** Abonnements, Domains, PHP-Versionen, Datenbanken, Postfächer, DNS-Zonen, Cronjobs; je Eintrag „automatisch", „mit Hinweis" oder „manuell".
3. **Probelauf:** Projekt wird in einer Zelle aufgebaut und unter temporärer Adresse geprüft.
4. **Parallelbetrieb:** Dateien, Datenbank und Postfächer werden laufend nachgezogen.
5. **Umschalten:** DNS-Lebensdauer vorher senken, Umschaltung, Überwachung.
6. **Rückweg:** Bis zur Bestätigung bleibt der alte Server führend.

Passwort-Hashes von Postfächern werden übernommen, damit Kunden nichts neu einrichten müssen. `[Geraten]` Machbarkeit hängt vom Hash-Format der Plesk-Version ab; früh prüfen.

Weitere Importer in dieser Reihenfolge: Coolify, Docker Compose, cPanel, generisch (SFTP + SQL-Dump + IMAP-Sync).

---

## 16. Lizenz, Editionen, Finanzierung

| Frage | Empfehlung | Konfidenz |
|---|---|---|
| Lizenz Kern | **AGPL-3.0** | `[Wahrscheinlich]` Schützt davor, dass ein großer Hoster das Produkt geschlossen weiterverkauft; passt zu Stalwart und Nextcloud |
| Open Core? | Nein bei allem, was Sicherheit, Backup oder Isolation betrifft | `[Wahrscheinlich]` Sicherheit hinter Bezahlschranke zerstört Vertrauen |
| Einnahmen | Verwaltete Installationen, Support-Verträge, zertifizierte Connectoren, Migrationsdienst, White-Label-Paket | `[Geraten]` |
| Marke | Name und Logo als Marke schützen; Regeln für Abwandlungen | `[Wahrscheinlich]` |
| Beiträge | Entwickler-Herkunftsnachweis (DCO) statt Abtretungsvertrag | `[Geraten]` |

„OpenNexus" vor Festlegung auf Marken- und Domainkonflikte prüfen. `[Geraten]` Der Name ist generisch und vermutlich mehrfach belegt.

---

## 17. Reihenfolge

Auch wenn alles möglich ist: Die Reihenfolge entscheidet, ob es je läuft. Jede Stufe endet mit einem System, das jemand wirklich benutzt.

| Stufe | Inhalt | Fertig, wenn … |
|---|---|---|
| **0 – Beweis** | Image bootet, A/B-Update mit Rollback, nexusd erzeugt Zelle, Caddy routet, eine PHP-Site und ein Compose-Stack laufen. Dichte-Messung mit 100 Zellen | … die Kernthese (Zelle pro Projekt, unveränderliches OS) auf einem Mietserver gemessen trägt |
| **1 – Web** | Control Plane, Studio + Operator, Projekte, Websites (PHP modern/Legacy, statisch), Domains, Zertifikate, MariaDB, SFTP, Snapshots + externes Backup, Restore-Test, Passkeys, Cache- und Bot-Schutz-Profile ab Werk | … ein Laie in 10 Minuten eine Website mit Domain online bringt und zurücksetzen kann |
| **2 – Entwickler** | Git-Deployments, Dockerfile/Compose, Vorschau-Umgebungen, Logs, Rollback mit Daten, Dienste-Katalog, API vollständig, CLI | … ein Coolify-Nutzer nichts Wesentliches vermisst |
| **3 – Mail & DNS** | Mail-Zelle, Postfächer, Zustellbarkeits-Ampel, PowerDNS + externe Adapter, Webmail | … 30 echte Postfächer vier Wochen ohne Zustellprobleme laufen |
| **4 – Umzug & Connectoren** | Plesk-Importer, Connector-Vertrag, Clientportal, Invoice Ninja, Nextcloud, Plane, MCP-Server, Assistent (KI-Ebene B) und lernende Erkennung (Ebene A) | … ein realer Plesk-Server vollständig abgelöst ist |
| **5 – Größe** | Mehrere Nodes, Replikation, Failover, VMs als Kundenprodukt, GPU-Nodes, Inferenz, Wissensbasis und Training pro Projekt (KI-Ebene C), White-Label, Terraform, Marktplatz | … ein Node-Ausfall ohne Datenverlust überstanden wurde |

`[Wahrscheinlich]` Mit 2–3 Personen sind Stufe 0–2 in etwa 12 Monaten realistisch, Stufe 3–4 im zweiten Jahr. Allein und nebenbei ist nur Stufe 0–1 in einem Jahr erreichbar.

**Abweichung zum Concept v1.0:** Dort stehen die Geschäfts-Integrationen im MVP. Ich ziehe sie hinter Mail und Importer, weil das System zuerst ohne Portal überzeugen muss.

---

## 18. Wo ich den Quelldokumenten widerspreche

**1. Linux-User und chroot als Mandantentrennung.**
Ich widerspreche, weil das Isolationsniveau von 2010 ist und ein Kernel- oder PHP-Exploit alle Kunden trifft. Stattdessen: Zelle pro Projekt. Risiko des alten Ansatzes: ein kompromittiertes Projekt wird zum Vorfall für alle.

**2. „Ansible/SSH zuerst, Agent später."**
Ich widerspreche, weil „später" bedeutet, die Orchestrierung zweimal zu bauen, und SSH mit sudo die breiteste Angriffsfläche ist. Stattdessen: typisierter Agent von Anfang an. Risiko des alten Ansatzes: Shell-Befehle aus Benutzereingaben, die klassische Panel-Sicherheitslücke.

**3. Proxmox als Virtualisierungsschicht.**
Ich widerspreche, weil eine Distribution, die eine zweite Distribution voraussetzt, kein eigenständiges Produkt ist. Stattdessen: Incus eingebaut, Proxmox als optionaler Adapter für Bestandsumgebungen. Risiko des alten Ansatzes: zwei Systeme, zwei Update-Zyklen, zwei Rechtekonzepte.

**4. Zwanzig Navigationspunkte im Admin, dreizehn beim Kunden.**
Ich widerspreche, weil das genau die Plesk-Überladung ist, die ihr vermeiden wollt. Stattdessen: sieben beim Kunden, Rest über Suche und Kontext. Risiko des alten Ansatzes: Der Kunde ruft trotzdem an.

**5. Clientportal als Haupteinstieg.**
Ich widerspreche für das Open-Source-Produkt, weil niemand außer euch dieses Portal hat. Stattdessen: eigenständiges Studio mit Connector (Kapitel 10). Risiko des alten Ansatzes: Das Produkt ist außerhalb eurer Agentur nicht nutzbar.

**6. Keycloak, RabbitMQ, Redis, Prometheus, Grafana, Loki, OpenBao als Grundausstattung.**
Ich widerspreche, weil ein einzelner Server damit mehr Verwaltungsdienste als Kundendienste betreibt. Stattdessen: schlanke Standards, schwere Bausteine erst im Cluster. Risiko des alten Ansatzes: 4–6 GB RAM Grundlast und sieben weitere Dinge, die ausfallen können. `[Geraten]` bei der Zahl.

**Was ich ausdrücklich übernehme:** Projekt als Grenze, Trennung Control Plane/Workload, Soll-Zustand mit Abgleich, Quelle-der-Wahrheit-Matrix, Webhook-Eingang mit Abgleich, Zahlungsausfall-Ablauf, „Backup zählt erst nach Restore", Mail als eigenes Subsystem, kuratierter Dienste-Katalog. Das Concept v1.0 ist hier bereits sehr gut.

---

## 19. Risiken, ehrlich

| Risiko | Einschätzung | Gegenmittel |
|---|---|---|
| **Umfang** | `[Sicher]` Das ist ein Mehrjahresprojekt. Plesk hat über 20 Jahre Vorsprung | Stufen mit echten Nutzern; nichts Halbfertiges ausliefern |
| **Eine Distribution pflegen** | `[Wahrscheinlich]` Kernel, Treiber, Hardware-Vielfalt, CVEs: laufende Arbeit ohne Kundennutzen | Nah an Debian bleiben, kleine Hardware-Liste, automatisierte Image-Pipeline |
| **Dichte der Zellen** | `[Geraten]` Könnte auf kleinen Servern zu teuer sein | Stufe 0 misst das zuerst; Schlafmodus; leichte Zellen |
| **Mail-Reputation** | `[Sicher]` Zustellbarkeit hängt an IP-Ruf und Hoster-Regeln, nicht an Software | Eigene IP, Überwachung, externer Relay als Option |
| **Junge Bausteine** | `[Wahrscheinlich]` Stalwart 1.0 ist neu; Incus hat eine kleinere Gemeinschaft als Docker | Jeder Baustein hinter Adapter; Rückfallebene benannt |
| **ZFS-Lizenz** | `[Wahrscheinlich]` Praktisch geduldet, rechtlich offen | Juristische Prüfung; btrfs als Notlösung |
| **Sicherheitsverantwortung** | `[Sicher]` Ein Hosting-OS ist ein Hauptziel für Angriffe | Audit, Bug-Bounty, schnelle Update-Kette |
| **KI-Hardware** | `[Sicher]` Ohne GPU gibt es kein Training und nur einen einfachen Assistenten; GPU-Server sind teuer | Abgestufte Ebenen; KI nie Voraussetzung für die Bedienung |
| **KI und Datenschutz** | `[Wahrscheinlich]` Training auf Kundendaten berührt DSGVO und EU-KI-Verordnung; Fehler hier sind existenzbedrohend | Freigabe pro Quelle, strikte Trennung, Löschbarkeit, juristische Prüfung vor Ebene C |
| **KI-Assistent irrt** | `[Sicher]` Sprachmodelle erfinden plausible, falsche Erklärungen | Assistent zeigt Belege (Log-Zeile, Messwert), handelt nur nach Bestätigung |
| **Standards zu scharf** | `[Wahrscheinlich]` Falscher Cache oder zu strenge Bot-Abwehr schadet mehr als keiner | Konservative Profile, Messung von Fehlblockaden, ein Klick zum Lockern |
| **Coolify bewegt sich** | `[Wahrscheinlich]` v5 mit Host-Agent und Mehr-Server-Kern holt bei der Architektur auf | Differenzierung liegt bei Kundensicht, Mail/DNS, Isolation und Importer, nicht beim Deployment |

---

## 20. Offene Entscheidungen

1. **Hub oder eingebettet** (10.2): Ist das Studio die Kundenoberfläche oder bleibt es das Clientportal?
2. **Wer baut es, mit welchem Budget?** Davon hängt ab, ob Stufe 3–5 Plan oder Wunsch ist.
3. **Erste echte Installation:** Welcher Server und welche Projekte sind die Testkunden für Stufe 1?
4. **Mail:** integriert (Annahme) oder zunächst extern?
5. **Frontend:** Vue 3 (Annahme) oder Twig + Symfony UX, um näher am bestehenden Know-how zu bleiben?
6. **Name und Marke** prüfen.
7. **KI-Ziel:** Soll Training ein Produkt sein, das Kunden kaufen (Ebene C), oder zuerst nur die eigene Plattform klüger machen (Ebene A und B)? Davon hängt ab, ob GPU-Hardware früh nötig ist.
8. **KI-Crawler:** Standard für neue Websites „erlauben", „bremsen" oder „sperren"?
9. **Rechtsform des Projekts:** Verein, Firma oder Stiftung als Träger der Marke und der Infrastruktur.

---

## 21. Erste 30 Tage

| Woche | Ergebnis |
|---|---|
| 1 | Image mit mkosi bauen, in einer VM und auf einem Mietserver booten, A/B-Update mit erzwungenem Rollback zeigen |
| 2 | nexusd-Grundgerüst: Zelle erzeugen/löschen, Dataset, Netz, Limits; Caddy-Route per API |
| 3 | PHP-Site (modern + Legacy) und ein Compose-Stack in je eigener Zelle; Snapshot, Klon, Rücksetzen |
| 4 | **Dichte-Test mit 100 Zellen**, Messbericht; Klick-Prototyp des Studios mit drei Laien testen |

Am Ende steht keine Software, sondern eine Antwort: Trägt die Zell-Architektur, und versteht ein Laie die Oberfläche? Wenn eines von beiden nein ist, wird das Konzept angepasst, bevor Geld hineinfließt.

---

## 22. Quellen

Eigene Grundlagen: „Project Blueprint: Next-Gen Open-Source Hosting & Developer Suite" · „OpenNexus Product Concept and Requirements v1.0".

Recherchiert am 23.11.2026:
- Coolify v4 stabil, MCP, v5-Architektur: https://temps.sh/blog/coolify-review-2026.md · https://www.bitdoze.com/coolify-v5-self-hosted-paas-review/ · https://docsearch.algolia.com/mcp/docs/repo/coollabsio/coolify · https://newreleases.io/project/github/coollabsio/coolify/release/v4.5.0
- Stalwart 1.0: https://linuxiac.com/stalwart-1-0-open-source-mail-server-reaches-its-first-stable-release/ · https://braindetox.kr/en/posts/stalwart_mail_server_v1_release_2026.html · https://github.com/stalwartlabs/mail-server
- Plesk-Preise 2026: https://www.plesk.com/?p=367320 · https://webhosting.today/?p=3683 · https://www.eurovps.com/faq/?p=412

Nicht recherchiert, aus Vorwissen und daher vor Umsetzung zu prüfen: Incus-Funktionsumfang, FrankenPHP, Coraza/ModSecurity-Status, Valkey/Redis-Lizenz, MinIO-Status, systemd-sysupdate/mkosi-Details, Inferenz-Werkzeuge (llama.cpp, vLLM), GPU-Zuweisung in Incus, Anubis, Anforderungen aus DSGVO und EU-KI-Verordnung an Training auf Kundendaten.