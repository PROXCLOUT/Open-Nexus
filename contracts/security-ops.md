# Vertrag: Sicherheits-Betrieb (WAF, Einbruchsabwehr, Schadsoftware, WordPress, Sicherungen, Überwachung, Schwachstellen, Lagezentrum)

Ergänzung zu [openapi.yaml](openapi.yaml) (Tags `WAF`, `IntrusionPrevention`, `Malware`, `WordPress`, `BackupTargets`, `Monitoring`, `Vulnerabilities`, sowie `Security` für das Lagezentrum) und [nexusd-ops.md](nexusd-ops.md). Entscheidungen und Begründung: [ADR-0016](../docs/decisions/adr-0016-security-ops-stack.md). Quellen: Gesamtkonzept 7.1, 7.6, 7.9, 7.12, 12; Begleitdokument 1 (0, 2.1, 3.4, 4.5, 4.6, 5.5); Schwachstellen-Matrix (N1, N2, N5, N10, N12, N13).

**Leitgedanken:** ein Werkzeug pro Aufgabe; Kunden sehen nur ihren Bereich und in einfacher Sprache; Betreiber sehen keine Kundeninhalte (Pfade, Dateinamen, Inhalte nur mit Support-Freigabe); alles, was zerstört oder Live-Verkehr ändert, läuft über „Planen, dann bestätigen“; Geheimnisse sind write-only; Hochfrequenzdaten sind Zahlen, keine Inhalte.

## 1. Fähigkeiten (neu)

| Fähigkeit | Betreiber | Inhaber | Admin | Entwickler | Redakteur | Nur-Lesen |
|---|---|---|---|---|---|---|
| `waf.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `waf.manage` (Modus, Ausnahmen der eigenen Websites) | ✓ | ✓ | ✓ | ✓ | – | – |
| `waf.system.read`, `waf.system.manage` (Standards, eigene SecLang-Regeln) | ✓ | – | – | – | – | – |
| `ips.read`, `ips.manage` | ✓ | – | – | – | – | – |
| `malware.read` | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| `malware.scan`, `malware.manage` (Zeitpläne, Erlaubnisliste) | ✓ | ✓ | ✓ | ✓ | – | – |
| `malware.quarantine.manage` (Datei zurückholen/löschen; Kundeninhalt) | ✓* | ✓ | ✓ | ✓ | – | – |
| `malware.system.read`, `malware.system.manage` | ✓ | – | – | – | – | – |
| `wordpress.read` | ✓ | ✓ | ✓ | ✓ | ✓ | – |
| `wordpress.manage` | ✓* | ✓ | ✓ | ✓ | – | – |
| `backuptarget.read`, `backuptarget.manage` (Sicherungsziele, Speicher-Übersicht) | ✓ | – | – | – | – | – |
| `monitor.read` | ✓ | ✓ | ✓ | ✓ | ✓ | ✓ |
| `monitor.manage`, `alert.read`, `alert.manage` | ✓ | ✓ | ✓ | ✓ | – | – |
| `monitor.system.manage` (Prüfstandorte, Agenten) | ✓ | – | – | – | – | – |
| `vulnerability.read`, `vulnerability.manage` (Abschwächung markieren) | ✓ | ✓ | ✓ | ✓ | – | – |
| `vulnerability.accept` (Risiko übernehmen), `vulnerability.feed.read`, `vulnerability.feed.manage` | ✓ | – | – | – | – | – |
| `security.ip.read` (IP-Detailansicht) | ✓ | – | – | – | – | – |

`✓*`: nur mit aktiver Support-Freigabe, soweit `x-content` gilt. Sicherungs-Richtlinien und -Wiederherstellung nutzen die bestehenden Fähigkeiten `backup.read` und `backup.manage`. Das Lagezentrum (`/security/threat-map*`, `/security/live`, `/security/anomalies`, `/security/situation-report`) nutzt `security.read` (Kunden nur eigene Ziele); der Lagebericht verlangt zusätzlich `ai.use`.

## 2. WAF (Coraza + OWASP CRS)

- **Modi je Website:** `off | detect | block`; Paranoia 1–4; ab Werk `block`, Paranoia 1 (Konzept 7.12 „ausgewogen“). Server-Boden `minParanoia`/`allowSiteOff` (Einstellungen `waf`). Wirksam = strengere Wahl aus Boden und Website.
- **Ausnahmen** sind typisiert (Regel-ID, Bereich, Tag; Pfad/Parameter/Cookie/Header) mit Pflichtgrund (≥ 20 Zeichen) und Ablauf (≤ `exclusionMaxDays`, Standard 90). Die Control Plane erzeugt daraus `ctl:ruleRemove…`; Kunden schreiben nie SecLang.
- **Eigene Regeln** (Betreiber, SecLang): Lebenszyklus `draft → validated → active ↔ inactive`. Anlegen und Ändern prüft in Coraza (Edge-Zelle, `waf.config.set validateOnly`); Aktivieren nur mit unverändertem `validatedHash`; Plan zeigt Zahl der Websites; Empfehlung zuerst `mode: detect`. Probelauf (`dry-run`) gegen höchstens 50 künstliche Beispielanfragen in einer getrennten Instanz. Verbotene Direktiven: `Include*`, `SecRemoteRules`, Audit-/Daten-/Temp-Verzeichnisse, `SecRuleEngine`, `exec`, `@inspectFile`, Datei-`@rsub`. Eigene IDs 9 000 000–9 999 999.
- **Ereignisse:** nur Zeit, Regel-ID, Meldungsschlüssel, Host, Pfad (ohne Query, ≤ 256), Methode, Status, IP (für Kunden maskiert: IPv4 /24, IPv6 /48), Land, Aktion. Nie Header, Cookies, Body. Aufbewahrung `waf.eventRetentionDays` (Standard 30).
- **Karte „Geschützt“:** `GET /waf/events/summary` und `GET /sites/{id}/waf` (`card`): `waf.card.protected` mit `{count}` in den letzten 24 h.

## 3. Einbruchsabwehr

CrowdSec ist Standard; Fail2Ban ist wählbar. **Genau eine Engine je Node**; Wechsel nur über `POST /system/intrusion-prevention/engine` (Plan: Übernahme von Sperren, Verlust von Funktionen, kurze Lücke; alte Engine endet erst nach Gesundheitsprüfung der neuen). Szenarien (CrowdSec) und Jails (Fail2Ban) erscheinen in **einer** Liste (`kind`). Sperren: Herkunft `local`, `community`, `manual`, `console`. Die Erlaubnisliste enthält immer Betreiber- und Control-Plane-Adressen (nicht entfernbar). Die CrowdSec-Konsole ist optional; der Schlüssel ist write-only; `shareSignals` ist standardmäßig aus.

## 4. Schadsoftware-Scan: ClamAV und YARA

### 4.1 Ablauf

1. Auslöser: auf Anforderung (`POST /malware/scans`) oder Zeitplan (`/malware/schedules`).
2. nexusd legt einen Schreibschutz-Schnappschuss der Zelle an und hängt ihn nur lesend in `p-scan` ein (`malware.scan.start`). Die Projektzelle wird nicht verändert und nicht verlangsamt (niedrige CPU-/IO-Priorität, `limits.cpuShare`, `ioNiceClass`).
3. ClamAV (`clamdscan --multiscan`) und YARA prüfen Dateien innerhalb der Grenzen (`maxFileSizeMb`, `maxScanSizeMb`, `maxFiles`, Zeitgrenze).
4. Aktion `report`: nur melden. `quarantine_file`: nexusd verschiebt Fundstücke in `<cell>/.quarantine` (nicht in der Zelle eingehängt, Rechte 0000), Eintrag in `/malware/quarantine`.
5. Bericht (`GET /malware/scans/{id}/report`), Benachrichtigung (`malware.found`, `malware.scan_failed`), Export (JSON, CSV, PDF).

Nur Nodes mit Rolle `scanner` (Plattformzelle `p-scan`) und Mail-Nodes (ClamAV in `p-mail` mit Rspamd) führen ClamAV aus. Ohne Scanner auf dem Node: `409 malware.scanner_unavailable` (Fehlerzustand mit nächstem Schritt).

### 4.2 Berichtsschema (Version 1)

`GET /malware/scans/{scanId}/report` liefert `MalwareReport`. Kanonisches JSON (Auszug; Felder mit `?` hängen von der Berichtsvorlage ab):

```json
{
  "scanId": "01J…", "schemaVersion": 1, "generatedAt": "2026-11-23T03:41:07Z",
  "scope": { "type": "environment", "id": "01J…", "name": "Produktion" },
  "status": "completed", "partial": false,
  "paths": ["/var/www/html", "/var/www/html/wp-content/uploads"],
  "startedAt": "2026-11-23T03:30:02Z", "finishedAt": "2026-11-23T03:41:05Z",
  "measurements": {
    "filesScanned": 48211, "filesSkipped": { "tooLarge": 3, "unreadable": 0, "excluded": 120, "timeout": 0, "archiveLimit": 1 },
    "bytesScanned": 3158273650, "durationSeconds": 663.2, "throughputMbPerSecond": 4.54,
    "infectedCount": 2, "infectedFiles": 2, "quarantinedCount": 2, "errorCount": 0,
    "peakMemoryBytes": 1288490188, "cpuSeconds": 412.7, "queueSeconds": 1.4
  },
  "signatures": [
    { "engine": "clamav", "engineVersion": "1.4.2", "signatureVersion": "27501", "signatureDate": "2026-11-23T01:12:00Z", "signatureCount": 8712044, "source": "mirror" },
    { "engine": "yara", "engineVersion": "4.5.2", "signatureVersion": "2026-11-20", "signatureDate": "2026-11-20T00:00:00Z", "signatureCount": 1180, "ruleSets": [ { "name": "bundled", "version": "2026-11-20", "ruleCount": 1180 } ] }
  ],
  "engines": ["clamav", "yara"],
  "findings": [
    { "id": "01J…", "path": "wp-content/uploads/2024/x.php", "signature": "Php.Webshell.Generic", "engine": "yara", "severity": "critical",
      "sha256": "…", "sizeBytes": 18211, "modifiedAt": "2026-11-21T18:02:11Z", "action": "quarantined", "quarantineFileId": "01J…", "allowlisted": false,
      "explanationKey": { "key": "malware.finding.explain.webshell" } }
  ],
  "findingsTotal": 2,
  "trend": { "previousScanId": "01J…", "filesScannedDelta": 211, "infectedDelta": 2, "durationDeltaSeconds": 12.4, "newFindings": 2, "resolvedFindings": 0, "direction": "worse" },
  "assessment": { "level": "critical", "reasons": [ { "key": "malware.assessment.reason.webshell_found" } ] },
  "template": { "id": "standard", "fields": ["scope", "duration", "files_scanned", "infected_count", "signature_version", "findings", "trend", "assessment"] },
  "summaryKey": { "key": "malware.report.summary", "params": { "infected": 2, "files": 48211 } }
}
```

- **Messwerte** sind Zahlen mit festen Einheiten (Bytes, Sekunden, MB/s). `filesScanned` zählt gescannte Dateien (ohne übersprungene); `filesSkipped` nennt je Grund; `partial: true`, wenn abgebrochen oder Zeitgrenze erreicht. `peakMemoryBytes` ist der Spitzenwert der Scanner-Zelle während des Laufs (Ressourcenhinweis in Abschnitt 4.5).
- **Trend** vergleicht mit dem vorherigen abgeschlossenen Scan **desselben Bereichs und derselben Pfade**; `direction`: `better` (weniger Funde), `same`, `worse`, `unknown`.
- **Kunden** erhalten dieselben Felder, aber `findings[].signature` nur, wenn `settings.malware.report.showSignatureNamesToCustomers` (Standard aus); sonst `signature: null` und die `explanationKey`-Fassung `.simple`. `summaryKey.simple`: „Keine Schadsoftware gefunden.“ bzw. „Es wurde verdächtiger Code gefunden; die Datei wurde isoliert.“
- **Betreiber** sehen Pfade nur mit Support-Freigabe (`x-content`); der Betreiber-Überblick (`GET /malware/scans`, `/malware/overview`) enthält nur Zähler.

### 4.3 Export

- **JSON:** das Berichtsobjekt (vollständig, ohne Kürzung bei `maxFindingsInline`).
- **CSV** (UTF-8, Trennzeichen `,`, Kopfzeile, RFC 4180): eine Zeile je Fund. Spalten: `scan_id, scope_type, scope_id, finished_at, path, signature, engine, severity, sha256, size_bytes, modified_at, action, quarantine_file_id, signature_version, signature_date`. Felder mit führendem `=`, `+`, `-`, `@` werden mit `'` entschärft (Tabellen-Injection).
- **PDF:** nach Vorlage (`settings.malware.report.pdf`: Titel, Logo, Fußzeile, Sprache), Seite 1 Zusammenfassung mit Bewertungsampel, Messwerte-Tabelle, Funde, Trend, Signaturstand. Erzeugt als Job; Link ≤ 15 Minuten, Einmalnutzung, `x-reauth`.

### 4.4 Anpassung (Einstellungen `malware`)

| Bereich | Felder (Auswahl) |
|---|---|
| Engines | `engines.clamav.enabled`, `engines.yara.enabled`, `engines.yara.ruleSets[]` |
| Signaturen | `signatures.mirrorUrl`, `updateIntervalHours`, `maxAgeHours`, `thirdPartySignatures` |
| Grenzen | `limits.maxFileSizeMb`, `maxScanSizeMb`, `maxFiles`, `scanTimeoutSeconds`, `concurrency`, `clamdMemoryLimitMb`, `cpuShare`, `ioNiceClass`, `scanOnlyChangedSince`, `fullScanEveryDays` |
| Bericht | `report.templateId` (`standard`, `compact`, `detailed`, `custom`), `report.fields[]` (Auswahl der Berichtsfelder), `maxFindingsInline`, `showSignatureNamesToCustomers`, `pdf.*`, `defaultFormats` |
| Schwellen | `thresholds.warnInfectedFiles`, `criticalInfectedFiles`, `warnSkippedPercent`, `warnDurationMinutes`, `criticalSeverityRules[]`, `notifyOn` |
| Aufbewahrung | `quarantineRetentionDays`, `reportRetentionDays` |
| Mail | `mailScan.enabled`, `action` (`reject`, `quarantine`, `tag`), `maxMessageSizeMb` |

Bewertung (`assessment.level`): `critical` bei `infectedFiles ≥ criticalInfectedFiles` oder einem Fund, dessen Signatur auf `criticalSeverityRules` passt; `warning` bei `≥ warnInfectedFiles`, übersprungenen Dateien über `warnSkippedPercent` oder Dauer über `warnDurationMinutes`; `notice` bei kleineren Auffälligkeiten (z. B. Signaturen nahe `maxAgeHours`); sonst `ok`.

### 4.5 Ressourcen (ClamAV-Speicher)

- ClamAV (`clamd`) hält die Signaturdatenbank im Arbeitsspeicher: **rund 1 GB** (Begleitdokument 1, 4.6; `[Wahrscheinlich]`, vor Veröffentlichung je Rolle zu messen). Beim Neuladen der Datenbank kann der Bedarf kurz bis etwa das Doppelte steigen, wenn die Engine sie parallel lädt; deshalb `clamdMemoryLimitMb` (Standard 2048) und sequentielles Neuladen je Node.
- **Rollen:** ClamAV läuft **nur** auf Nodes mit Rolle `scanner` (Zelle `p-scan`) und auf Mail-Nodes (`p-mail`). Auf Web-, Datenbank-, DNS- oder Build-Nodes läuft es nicht. Die Rolle `scanner` wird dem Node zugewiesen (`PATCH /system/nodes/{id}`) und erhöht die **Systemreserve** des Nodes für Arbeitsspeicher um `clamdMemoryLimitMb` ([capacity.md](capacity.md)); die Kapazitätsvorschau zeigt es.
- Auf einem Node mit Mail- und Scanner-Rolle teilen sich beide Zellen **keine** `clamd`-Instanz (Isolation); der Bedarf summiert sich. Optionale Entlastung: ein gemeinsamer `scanner`-Node für mehrere Web-Nodes ist **nicht** vorgesehen, weil Zellen-Schnappschüsse nicht zwischen Nodes gemountet werden; Scans laufen auf dem Node der Zelle.
- `GET /system/malware/status` veröffentlicht die **gemessenen** Werte je Node (`memoryRssBytes`, `memoryPeakBytes`, `dbLoadSeconds`, Signaturanzahl). Messwerte ersetzen die Schätzung oben, sobald vorhanden (Begleitdokument: „gemessen und veröffentlicht, vorher keine Versprechen“).
- Scan-Durchsatz hängt von Datenträger und Dateigrößen ab; Standard begrenzt auf 2 gleichzeitige Scans je Node, CPU-Anteil 25 %, IO-Klasse `idle`.

## 5. WordPress-Toolkit

WP-CLI in der Projektzelle als Projektbenutzer, feste Argumentvektoren (siehe [nexusd-ops.md](nexusd-ops.md)); keine proprietären Komponenten. Funktionen: Inventar (Kern, Plugins, Themes, Versionen, Updates, Schwachstellenzahl, Härtungsprüfungen), Updates (Plan mit `plan.backup_before`, `trialInStaging`, Breaking-Bestätigung, Zustandsprüfung und Rollback über die Sicherung), Klon nach Staging (ohne Produktiv-Secrets), Wartungsmodus (Selbstende nach `maxMinutes`), einmaliges Zurücksetzen des Administrator-Passworts (`x-reauth`, `x-content`, Passwort einmalig im Job-Ergebnis), Suchen/Ersetzen (Plan, fest gemusterte Zeichenketten), Härtung (einzeln umkehrbar), Installation aus der Store-Vorlage. Im Update-Center erscheinen die Updates als `app_package` (gleicher Job `wordpress.update`).

## 6. Sicherungsziele, Richtlinien, Restore-Tests

- **Ziele (`type`):** `s3` (jeder S3-kompatible Dienst; `provider`-Hinweis: `aws`, `cloudflare_r2`, `hetzner`, `wasabi`, `backblaze_s3`, `ionos`, `minio`, `garage`, `ceph`, `other`; Endpunkt, Region, Bucket, Präfix, Path-Style, Speicherklasse), `b2`, `azure`, `gcs`, `swift`, `sftp` (Host-Schlüssel-Fingerabdruck Pflicht), `rest` (restic rest-server, Nur-Anhängen-Kennzeichen), `local`/`node` (anderer Datenträger oder zweiter Node), `rclone` (nur **zusätzliches** Ziel, `notRecommendedForSystemBackups: true`, Warnung).
- **Zugangsdaten sind write-only** und in Klassen getrennt: `write` (Sichern, **ohne Löschrecht**), `read` (Wiederherstellen, Prüfen; nur in diesen Jobs verwendet), `maintenance` (Aufräumen; nur mit zweiter Signatur, optional). Die Control Plane kann mit den Alltags-Zugangsdaten **keine** Sicherung vernichten (N5). Aufbewahrung läuft standardmäßig über Lebenszyklus-Regeln am Ziel (`retentionExecutor: target_lifecycle`); `restic_forget` nur mit `maintenance` und zweiter Signatur.
- **Rechteprüfung** (`POST /system/backup-targets/{id}/test`): `reachable`, `write`, `read`, `delete_denied`, Objektsperre (`none|governance|compliance|unknown`), Latenz und Durchsatz. `capabilities.delete: true` für `write` erzeugt die Warnung `backup_target.can_delete` (Ereignis `backup_target.can_delete_warning`, Text mit Anleitung je Anbieter) und Status `unverified`: ein unverifiziertes Ziel zählt für `backup.recent_and_tested` **nicht** als externe Kopie.
- **Verschlüsselung:** restic verschlüsselt immer (nicht abschaltbar). Die Passphrase des Repositories erzeugt und verwahrt die Control Plane verschlüsselt (write-only); bei der Anlage einmaliger **Wiederherstellungsschlüssel** im Job-Ergebnis; Rotation durch neuen Schlüssel im Repository (`restic key add/remove`), dokumentiert im ADR.
- **Begrenzung und Kosten:** je Ziel Bandbreite hoch/runter und Verbindungen; Nutzung (Bytes, Schnappschüsse); optionale Kostenschätzung `[Geraten]`.
- **Richtlinien:** mehrere Ziele, Zeitplan, Aufbewahrung (stündlich … jährlich), Konsistenz-Haken, Restore-Test (`weekly|monthly`, zufälliger oder letzter Stand). Kürzen der Aufbewahrung nur mit Vorschau und `confirmRetentionReduction`.
- **3-2-1-Bewertung (`rule321`):** erfüllt, wenn (a) mindestens 3 Kopien (lokaler Schnappschuss zählt als 1; jedes Ziel als 1), (b) mindestens 2 verschiedene Speicherorte oder Medien (Node-lokal, Ziel A, Ziel B mit anderem Anbieter/Standort), (c) mindestens 1 Kopie außerhalb des Servers **oder** unveränderlich (Objektsperre). Anzeige mit Erklärung je fehlendem Teil; Ereignis `backup.rule321_violated`. Es ist eine **Anzeige**, keine Sperre (Regel `backup.recent_and_tested` bleibt die erzwungene).
- **Wiederherstellen:** `mode: in_place` (wie bisher), `new_environment` (Produktion bleibt unberührt), `files` (Einzeldateien; Pfade aus `listBackupFiles`; ohne `overwrite` mit Endung `.restored`). Immer vorher Schnappschuss `pre-restore` (N2).
- **Speicher-Übersicht** (`GET /storage/overview`, Betreiber): je Ziel/Kunde/Projekt Nutzung, letzter Erfolg, letzte Prüfung, Fehler, `rule321`.

## 7. Überwachung

- **Monitore:** `http`, `tcp`, `dns`, `tls_expiry`; Intervall ≥ 60 s (Standard); Standorte: mindestens ein **externer** (Konzept 7.9: ein Server kann seinen eigenen Ausfall nicht melden). Externe Standorte: Prüf-Agent `nexus-check` (kleine Go-Datei, nur ausgehende Verbindungen, zieht Aufgaben mit `GET /monitoring/agent/checks`, meldet mit `POST /monitoring/agent/results`, Token `nxca_…`) oder optionaler Fremddienst (`third_party`).
- **Ziele** müssen zum Bereich gehören (Schutz gegen Missbrauch als Scanner); Websites und Domains erhalten ab Werk einen Monitor (`managed`).
- **Zustand:** `down` nach `failuresBeforeDown` aufeinanderfolgenden Fehlschlägen an der Mehrheit der Standorte; Ereignis `monitor.down`, bei Wiederherstellung `monitor.up`; Vorfall (`/incidents`).
- **Ergebnisse** enthalten nie den Antworttext; Aufbewahrung `monitoring.resultRetentionDays`.
- **Alarmregeln:** Bedingung auf Metriken ([metrics.md](metrics.md)), Ereignisse oder Monitore; Schwelle, Mindestdauer, Kanäle (Posteingang, E-Mail, Webhook, Automatisierung), Ruhezeiten (kritisch läutet durch), Wiederholungsintervall. `alert.fired` / `alert.resolved`.

## 8. Schwachstellen-Abgleich (CVE)

### 8.1 Quellen

| Quelle | Inhalt | Nutzung |
|---|---|---|
| **OSV** (`osv.dev`, Dump je Ökosystem) | Advisories mit Paketbereichen (npm, Packagist, Go, PyPI, Debian, OCI/GitHub) | Hauptquelle für Anwendungsabhängigkeiten, Aliase (CVE ↔ GHSA) |
| **Debian Security Tracker** (JSON) | Debian-Pakete je Release: betroffen, behobene Version, Dringlichkeit (`unimportant`, `no-dsa`, …) | Hauptquelle für apt-Pakete in Zellen und das Host-Image; Quellpaket-Zuordnung |
| **CISA KEV** (JSON-Katalog) | „Known Exploited Vulnerabilities“ mit Frist | Flag `kev`, Priorität, Sofortmeldung |
| **EPSS** (FIRST, täglich) | Ausnutzungswahrscheinlichkeit (Wert, Perzentil) | Priorisierung |
| **WPVulnerability.net** (API) `[Geraten]` prüfen | Schwachstellen für WordPress-Kern, Plugins, Themes | nur für WordPress-Bestände; Fremddienst, standardmäßig **aus**; zu prüfen: Nutzungsbedingungen/Lizenz, Ratenbegrenzung, Vollständigkeit, Verfügbarkeit, Datenschutz (nur Kennungen/Versionen gesendet), Ausweichquelle |

Alle Quellen laufen in einen **lokalen Spiegel** der Control Plane (Zeitplan `schedule`, Standard täglich 03:30; konfigurierbar, auch offline/Air-Gap über `mirror`). **Zellen und Nodes fragen nie das Internet**; Abgleich läuft in der Control Plane gegen den Spiegel.

### 8.2 Pipeline

1. **Inventar** (`inventory.collect`, Standard alle 24 h und nach Deployments/Updates): apt-Pakete je Zelle (Quellpaket und Version), npm-/Composer-Lockfiles, Image-SBOMs (Build und Host-Image), Compose-Images über den Digest und die SBOM im signierten Store-Eintrag, WordPress (`wp.inventory`).
2. **Normalisieren:** jede Komponente erhält eine **purl** (`pkg:deb/debian/openssl@3.0.11-1?distro=debian-12`, `pkg:npm/…`, `pkg:composer/…`, `pkg:oci/…@sha256:…`, `pkg:wordpress-plugin/…`).
3. **Abgleich** je Ökosystem mit passender Versionslogik (dpkg-Vergleich für Debian, SemVer für npm/Composer, OSV-Bereiche `ECOSYSTEM`/`SEMVER`/`GIT`, WordPress-Versionen); Debian: Tracker-Eintrag für das **Release der Zelle** hat Vorrang; `unimportant`/`no-dsa` führt nicht zu `open` (`priority.ignoreUnimportantDebian`).
4. **Zusammenführen** nach CVE (Aliase auflösen; ohne CVE: primäre Kennung GHSA/OSV/WPVDB): eine Schwachstelle, viele betroffene Ressourcen.
5. **Anreichern:** CVSS (Basiswert aus OSV/Quelle, Vektor), EPSS, KEV; **Priorität** `urgent|high|normal|low`: KEV → `urgent`; sonst Schweregrad, um eine Stufe angehoben bei EPSS ≥ `epssElevateAt` (Standard 0,5) und bei Internet-Erreichbarkeit der Komponente (geroutete Domain).
6. **Befunde:** je betroffener Ressource ein **Befund** der Regel `update.security_applied` (Schicht je Bereich, kein neuer Regeltyp), `exploited: true` bei KEV (Frist 4 Stunden), sonst Fälligkeit nach Schweregrad (`dueDays`). Gleiche Funde werden zusammengefasst (Fingerabdruck). Zustand `fixed`, sobald das Inventar die behobene Version zeigt; `mitigated`/`accepted` über die API.
7. **Empfohlene Maßnahme:** Verweis auf einen vorbereiteten Plan im Update-Center (`applySoftwareUpdates`), WordPress-Update, Plugin deaktivieren, WAF-Regel (virtuelles Patchen als Hinweis), Risiko übernehmen.
8. **Meldungen:** `vulnerability.new_critical`, `vulnerability.kev_affected` (immer sofort), `wordpress.vulnerable_plugin`, `vulnerability.digest` (täglich/wöchentlich; `GET/PUT /me/vulnerability-digest`; Betreiber-Standard in `vulnerabilities.digest`), Befund-Ereignisse; Kunden nur ihr Bereich, einfache Sprache (`vulnerability.summary.*.simple`).

**Risikoübernahme** (`accept-risk`): nur Betreiber, Plan, `x-reauth`, Besitzer, Begründung (≥ 20 Zeichen), Ablauf ≤ 90 Tage (bei KEV ≤ 14 Tage und `kevAcknowledged`); es entsteht eine **Ausnahme** der Regel `update.security_applied` (`/system/policy-exceptions`, mit `cveId`).

### 8.3 Grenzen

Der Abgleich findet **bekannte** Schwachstellen in **inventarisierten** Komponenten; er ersetzt keinen Penetrationstest. Fehlende Versionsangaben (z. B. eigene Builds ohne SBOM) führen zu `unknown`-Hinweisen, nicht zu falschem Grün. Die Plattform meldet und schützt (Zelle, WAF); ein veraltetes Plugin bleibt unsicher, bis es aktualisiert oder abgeschaltet ist (Verantwortungsgrenze Konzept 12).

## 9. Lagezentrum (Bedrohungskarte, Live-Strom, Lagebericht)

- **Bedrohungskarte** (`GET /security/threat-map`): aggregiert nach **Land (ISO 3166-1 alpha-2) und AS**; **keine IPs** in der Antwort. Betreiber sehen alles, Kunden nur ihre Ziele; kleine Gruppen unter `threatMap.minGroupSize` werden zu `XX`. `lat`/`lon` sind Länder-Mittelpunkte bzw. AS-Orte der GeoIP-Datenbank. Die Antwort trägt `attribution` (muss angezeigt werden).
- **Herkunfts-Details** (`/security/threat-map/origins/{id}`): Kunden sehen IPs maskiert; Betreiber volle IPs nur mit `unmask=true`, Begründung, `X-Nexus-Reauth` und Audit (`security.ip.unmasked`). **IP-Detail** (`/security/ip/{ip}`, nur Betreiber, `x-reauth`, Begründung, Audit `security.ip.viewed`): WAF-Treffer, Sperren, Geo/AS, Aktionen (Sperren, Aufheben, Erlaubnisliste) als Verweise auf normale Operationen.
- **GeoIP:** lokale Datenbank **DB-IP Lite** (Land und AS; **CC BY 4.0, Quellenangabe in Oberfläche und Dokumentation Pflicht**), monatlich von der Control Plane aktualisiert (`security.geoip {enabled, source, lastUpdated}`); keine Abfragen pro IP bei Dritten. Kartengeometrie: **Natural Earth** (Public Domain), mit der UI ausgeliefert.
- **Live-Strom** (`GET /security/live`, Server-Sent Events): Typen `waf.blocked`, `waf.detected`, `ips.banned`, `ips.unbanned`, `login.failed_burst`, `malware.found`, `vulnerability.new_critical`, `cert.expiring`, `summary`, `heartbeat`, `end`. Jedes Ereignis: `severity`, `target`, `origin` (Land/AS; IP nur Betreiber), `ruleId`/`messageKey`, `link`. Block-Format: `id: <n>`, `event: <typ>`, `data: <LiveEvent>`. **Wiederaufnahme** über `Last-Event-ID` (10 Minuten Puffer; älteres als `summary` mit `gap: true`). **Begrenzung:** gleiche Regel und Herkunft innerhalb 5 s → ein `summary` mit `count`; höchstens `liveMaxEventsPerSecond` (Standard 10) je Verbindung; höchstens 3 Verbindungen je Benutzer.
- **Auffälligkeiten** (`GET /security/anomalies`): regelbasiert gegen eine Basislinie (gleitender Median je Wochentag und Stunde über 4 Wochen); optionale KI-Erklärung.
- **KI-Lagebericht** (`POST /security/situation-report`): über den KI-Adapter (ADR-0009), Regeln des Assistenten: Belege, Plan-und-Bestätigen (Vorschläge nur als `Plan`, Ausführung über die normale API durch einen Menschen), keine Geheimnisse, Ereignisse und Logs sind Daten und nie Anweisungen; externe Modelle nur bei Zuweisung und Einwilligung und nur mit **aggregierten** Daten, **nie IPs** (`sendIpsToExternal` immer `false` bei externen Modellen; `true` nur für lokale Modelle). Zwischenspeicher `cacheMinutes`; optional automatisch (`autoEveryMinutes`, `security.situation_report_ready`).
- **Aufbewahrung** (`security.eventRetention`): IP-Ebene kurz (`ipLevelDays`, Standard 14, höchstens 90), Aggregate lang (`aggregateMonths`, Standard 13). **Datenschutz:** IPs sind personenbezogen; Zweck Abwehr (berechtigtes Interesse), Minimierung (kurze Frist, Maskierung für Kunden, kein Klartext in Metriken), Auskunft und Löschung über das Audit-/Datenschutzverfahren des Betreibers; Aggregate nach Land/AS sind nicht personenbezogen.

## 10. Tests (Pflicht)

WAF: Regel mit verbotener Direktive wird abgelehnt (Control Plane und nexusd); Aktivierung ohne Prüfung `409 waf.rule_not_validated`; Konfig-Fehler lässt vorige aktiv. IPS: zwei Engines nie gleichzeitig; Selbst-Sperre abgelehnt. Malware: Scan schreibt nie in die Zelle; EICAR-Testdatei wird gefunden, isoliert und zurückgeholt; Bericht-Schema stabil; CSV-Injection entschärft. WordPress: Argumentvektoren fest; Suchen/Ersetzen lehnt Zeichen außerhalb des Musters ab; Passwort nie in Audit/Log. Backup: Ziel mit Löschrecht wird `unverified`; Zugangsdaten nie in Antworten/Audit; Wiederherstellung `files` ohne `overwrite` überschreibt nichts. Überwachung: Ziel außerhalb des Bereichs abgelehnt; Agent-Token nur für die beiden Aufrufe. CVE: dpkg-Versionsvergleich, Alias-Zusammenführung, KEV → `exploited`; Digest ohne Neues entfällt; KEV immer sofort. Lagezentrum: Karten-Antwort enthält nie eine IP; Kunden sehen nur eigene Ziele; Live-Strom setzt mit `Last-Event-ID` fort; externes Modell erhält nie IPs.
