# ADR-0015: Erweiterungsbibliothek (Compose, npm, apt, sysext)

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ergänzt | [ADR-0001](adr-0001-distribution-not-panel.md), [ADR-0011](adr-0011-environments-security-contracts.md) (Store-Form), [Begleitdokument 1](../vision/festung-build-store.md) (5 Store, Manifest, Vertrauensstufen; 5.2 ein Exemplar, viele Verweise), [Schwachstellen-Matrix](../vision/schwachstellen-matrix.md) (N1, N7, N9, N12) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml) (`StoreItem.source`, Tags `StoreSources`, `Runtimes`), [nexusd-ops.md](../../contracts/nexusd-ops.md) (`package.*`, `runtime.install`) |

## Kontext

Betreiber und Entwickler wollen Software nachinstallieren können: npm-Pakete (zum Beispiel Build-Werkzeuge), Linux-Pakete aus Debian (zum Beispiel `imagemagick`, `ffmpeg`), Docker-Compose-Vorlagen und Rollenerweiterungen des Hosts. Ein „apt install“ oder „npm i -g“ auf dem Host widerspricht dem unveränderlichen Host (ADR-0001); ungeprüfte Pakete sind der häufigste Weg zu Lieferkettenangriffen.

## Entscheidung

1. **Vier Quellen** (`source.type`): `compose` (Vorlagen mit Image-Digests, Klasse Katalog-Vorlage), `npm`, `apt`, `sysext` (signierte Rollenerweiterung des Hosts); `template` bleibt der bestehende Einmalklick-Katalog. Der Store (`GET /store`) führt sie in **einer** Bibliothek mit demselben Manifest-Modell (Begleitdokument 5.3).
2. **Ziele der Installation:** **Projektzelle** (npm/apt in den Service einer Umgebung), **Umgebung** (Compose-Vorlage als Service) oder **Laufzeit** (Toolchain in einer Laufzeit-Version). **Nie der Host**, ausgenommen **offizielle, signierte sysext-Rollenerweiterungen** (Klasse `system`, Vertrauensstufe `official`, zweite Signatur, Neustart-Plan über das Software-Update-Center). `apt` und `npm` installieren **ausschließlich in Zellen**; ein Host-Ziel für sie gibt es im Vertrag nicht.
3. **Lieferkette (alles Pflicht, nicht abschaltbar):**
   - **Angeheftete Versionen und Prüfsummen:** npm exakte Version + `integrity` (SHA-512, aus Lockfile/Registry-Metadaten, bei der Auflösung gespeichert); apt aus einem **Debian-Archiv-Snapshot** (`snapshot.debian.org`-Stand oder eigener Spiegel, `YYYYMMDDTHHMMSSZ`) mit Release-Signatur (Archiv-Schlüsselring) und SHA-256 je Paket; OCI-Images per Digest (`sha256:…`).
   - **Prüfung vor jeder Installation (Plan, dann bestätigen):** Schwachstellen über **OSV** (Datenbank im Spiegel, nicht live aus der Zelle), **Lizenzprüfung** gegen die Richtlinie, bekannte Installationsskripte, Alter der Version (neue Versionen unter `minPackageAgeDays` stehen unter Quarantäne-Hinweis), transitive Abhängigkeiten. Treffer ab Schwere `high` blockieren, außer Betreiber-Ausnahme (`/system/policy-exceptions`, befristet).
   - **npm: Installationsskripte aus** (`--ignore-scripts` immer), je Paket **mit Grund** erlaubbar (`allowScripts` + `allowScriptsReason`, auditiert); erlaubte Skripte laufen in der Zelle **ohne Netz**. **Lockfile Pflicht** (`npm ci`/`--frozen-lockfile`), `requireLockfile` nur mit Ausnahme abschaltbar.
   - **Manifest** erklärt Rechte, Netzziele und Ressourcen (`permissions`, `network.egress`, `resources`); Änderungen am Manifest sind nie automatisch (wie bei Erweiterungen).
4. **Spiegel/Cache je Node:** Pakete werden **einmal je Node** geladen, geprüft und schreibgeschützt abgelegt (`/store/cache/<art>/<prüfsumme>`), **nur lesend eingehängt** (Begleitdokument 5.2, wo das Format es zulässt: apt-Pakete, npm-Tarballs, OCI-Schichten, Laufzeiten). Zellen erreichen nur den Node-Spiegel, nie die öffentliche Registry (Ausgangssperre, `egress.blocked_connection` sonst). Registries und Spiegel verwaltet der Betreiber unter `/system/store/sources`.
5. **Vertrauensstufen:** `official` | `verified` | `community`. **`community` ist standardmäßig aus** (`store.allowCommunity`); freie npm- und apt-Pakete zählen als `community`, solange der Betreiber keine **Allowlist** (Paketname, Version, Quelle) oder einen verifizierten Herausgeber hinterlegt. Der Betreiber darf die Bibliothek auf kuratierte Pakete beschränken.
6. **Updates** laufen über das **Software-Update-Center** (N12; nie automatisch bei neuen Rechten, Hauptversionen oder neuen Netzzielen); Sicherheitsupdates nach Richtlinie. **Neue OSV-Funde** an installierten Paketen erzeugen Befunde und das Ereignis `package.vulnerability_found`.
7. **Deinstallieren = zuerst deaktivieren** (N1): ein Paket wird zuerst `disabled` (aus dem Pfad der Laufzeit genommen, Dateien bleiben), erst danach `DELETE` (Plan, dann bestätigen, Daten und Dateien nach Karenzzeit). Rückgängig ohne Neuinstallation ist so lange möglich, wie die Dateien da sind.
8. **Audit:** Installation, Deaktivierung, Entfernen, erlaubte Skripte, übergangene Befunde, Quellen-Änderungen (`package.*`, `store.source.*`), nur Metadaten (Name, Version, Prüfsumme, Quelle).

## Alternativen

- **`npm -g`/`apt` auf dem Host:** bricht Unveränderlichkeit und Isolation; nein.
- **Freier Zugriff auf öffentliche Registries aus der Zelle:** keine Prüfung, keine Reproduzierbarkeit; nein (Spiegel).
- **Jede Installation baut ein neues Image:** sauber, aber langsam und unhandlich für „ein Paket mehr“; bleibt der Weg für ganze Anwendungen (Dockerfile, ADR-0010).
- **Nur Compose-Vorlagen:** deckt die Nutzerwünsche (npm, apt) nicht ab.

## Konsequenzen

- `StoreItem.source` (additiv), `/store/packages/lookup`, `/projects/{id}/packages`, `/system/store/sources`, Einstellungsabschnitt `store` erweitert (Paketrichtlinie); nexusd `package.resolve|install|remove|list`.
- Fehlerzustände `package.vulnerable`, `package.integrity_mismatch`, `package.license_forbidden`, `package.script_blocked`, `package.source_unreachable`; Ereignisse `package.*`, `store.source_unreachable`.
- Tests: Prüfsummenabweichung wird abgelehnt (`package.integrity_mismatch`); Paket mit `postinstall` läuft ohne Erlaubnis nicht; apt ohne Snapshot-Angabe abgelehnt; Zelle erreicht die öffentliche Registry nicht; Deaktivieren dann Löschen; Community-Paket bei `allowCommunity: false` abgelehnt.
- Offene Fragen: Auswahl des Schwachstellenfeeds im Spiegel (OSV-Dump vs. API), Umgang mit npm-Paketen mit nativen Addons (Build-Werkzeuge in der Zelle), Lizenzrichtlinie als Standardvorgabe.
