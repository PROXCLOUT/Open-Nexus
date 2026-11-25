# ADR-0024: Datenbanken nur lokal erreichbar — Fernzugriff nur auf ausdrückliche Freigabe des Betreibers je Abonnement

| | |
|---|---|
| Status | angenommen; **auf einem echten Host nicht erprobt** (Mock-, Fake- und PHPUnit-getestet), **für den nächsten Sicherheitsprüfpunkt vorgemerkt** ([1.2](../versions/1.2.md), Tabelle „Vom Betreiber zusätzlich priorisiert“) |
| Datum | 2026-11-25 |
| Konfidenz | `[Wahrscheinlich]` (Standard „nur lokal“ ist durch vier voneinander unabhängige Schichten belegt, siehe unten; das Verhalten von `require_secure_transport`, `hostssl` und des DNAT auf Projektzellen beweist erst der echte Host) |
| Baut auf | [ADR-0002](adr-0002-cell-per-project.md) (eine Zelle je Projekt), [ADR-0010](adr-0010-project-layer-fortress.md) (Festung: Zellen sehen sich nicht), [ADR-0021](adr-0021-operator-roles-content-access.md) (Betreiberrollen), [ADR-0023](adr-0023-ssh-gateway-reverse-proxy.md) (Portweiterleitung `node.ports.set`) |
| Verträge | [nexusd-ops.md](../../contracts/nexusd-ops.md) (`database.access.set`, `node.ports.set` Rolle `db`), [openapi.yaml](../../contracts/openapi.yaml) (`getDatabaseExternalAccess`, `setDatabaseExternalAccess`, Zugangsschalter `externalDatabase`, `externalDatabaseAny`) |

## Anforderung des Betreibers

„Datenbanken sollen nur vom serverlocal zugelassen werden (außer ein Admin stellt es explizit ein, dass es erlaubt ist für ein Abo).“

## Kontext: Prüfung des Ist-Zustands (2026-11-25)

| Frage | Befund vor dieser Änderung |
|---|---|
| Veröffentlicht etwas Datenbank-Ports? | **Nein.** `PortForwards::forwards()` baut `node.ports.set` nur aus Edge (80/443), Mail, SSH-Gateway und eigenem DNS. `nexusd` erlaubt in `node.ports.set` ohnehin nur die Rollen `edge`, `dns`, `mail`, `ssh` (alles andere: `ports.forbidden`). |
| Lässt die Zellen-Firewall andere Zellen oder Hosts an Port 3306/5432? | **Nein.** Die Weiterleitungskette von `inet opennexus` verwirft **jede neue Verbindung in die Brücke** (`oifname <Brücke> ct state new drop`), also auch von Projektzelle zu Projektzelle. Ausnahmen: Plattformzellen `edge` und `ssh` (sie öffnen Verbindungen in Projektzellen) und Flüsse mit der Marke aus `node.ports.set`. Keine Regel nennt einen Datenbank-Port. |
| An welche Adresse bindet die Engine? | **Nicht ausdrücklich festgelegt.** `database.create` installierte MariaDB/PostgreSQL und startete sie, ohne `bind-address` oder `listen_addresses` zu schreiben. Debian bindet beide standardmäßig an `127.0.0.1`/`localhost`; der Standard hing also an der Paketvorgabe, nicht an unserem Code. Der MariaDB-Benutzer wird als `'<benutzer>'@'%'` angelegt (nur durch die Bindung an Loopback und die Firewall auf lokal begrenzt). |

Ergebnis: Der Standard war **faktisch lokal**, aber nur durch eine Paketvorgabe und die Firewall, nicht durch eine geprüfte Eigenschaft von OpenNexus. Das ist die Lücke, die diese Entscheidung schließt, bevor es einen Fernzugriff gibt.

## Entscheidung

### 1. Standard: nur lokal, durch vier voneinander unabhängige Schichten

1. **Engine:** nexusd schreibt beim Anlegen ausdrücklich `bind-address = 127.0.0.1` (MariaDB, Drop-in `99-opennexus-access.cnf`, vor dem ersten Start) bzw. `listen_addresses = 'localhost'` (PostgreSQL, `ALTER SYSTEM`). `database.access.set {external:false}` stellt diesen Zustand jederzeit wieder her.
2. **Zellen-Firewall:** unverändert, jede neue Verbindung in eine Projektzelle wird verworfen (außer Plattformzellen und markierte Flüsse). Ein Regressionstest prüft, dass die Tabelle weder 3306, 5432 noch 33060 nennt und keine Regel Verkehr aus einer Projektzelle in das Zellennetz zulässt.
3. **Portliste:** `PortForwards` nimmt nur Datenbanken auf, deren Abonnement den Fernzugriff erlaubt **und** die der Kunde eingeschaltet hat. Ein gespeicherter „an“-Zustand ohne Erlaubnis veröffentlicht nichts (der Schalter des Betreibers gewinnt; PHPUnit-Test).
4. **nexusd:** `node.ports.set` akzeptiert die neue Rolle `db` nur mit Projektzelle (`cell`), nicht-leerer Quellliste (`from`), erlaubtem Zellen-Port (3306/5432), nicht reserviertem Host-Port; Plattformzellen sind als Ziel verboten.

Erreichbar bleibt eine Datenbank lokal: aus der Zelle selbst (Anwendungen derselben Umgebung), über phpMyAdmin/Adminer-Sitzungen (sprechen `127.0.0.1` in der Zelle an) und über den SSH-Tunnel (`p-ssh` darf als Plattformzelle in die Zelle).

### 2. Fernzugriff: zwei Schalter, beide Pflicht

- **Betreiber (je Abonnement, oder als Vorgabe des Serviceplans):** Zugangsschalter `externalDatabase` (Standard **aus**), dazu `externalDatabaseAny` (Standard **aus**: erlaubt zusätzlich `0.0.0.0/0`). Sie folgen dem bestehenden Muster der Zugangsschalter (Plan `access`, Überschreibung `access-overrides`). Ändern darf sie nur, wer `subscription.limits` (Betreiberrolle Administrator/Support, nicht Techniker, nicht Kunde) bzw. `serviceplan.manage` (Plan) hat; jede Änderung wird als `subscription.access_overrides.set` protokolliert (Prüfpfad).
- **Kunde (je Datenbankdienst):** `PUT /services/{id}/database/external-access` mit Plan und Bestätigung. Pflicht: laufender Dienst, **1 bis 20 Quelladressen** (IPv4-Adressen/CIDR; keine Loopback-/Link-Local-/Multicast-/Reserviert-Bereiche, kein IPv6, `0.0.0.0/0` nur mit `externalDatabaseAny`).

### 3. Was beim Einschalten geschieht (Auftrag `database.external_access`, protokolliert)

1. nexusd `database.access.set {external:true}`: Engine lauscht auf allen Zellenadressen, **TLS Pflicht** für alles außer Loopback/Unix-Socket (MariaDB: selbst signiertes Zertifikat, `require_secure_transport=ON`; PostgreSQL: nur `hostssl`-Zeile, `ssl=on`).
2. Die Control Plane vergibt einen freien öffentlichen Port aus dem einstellbaren Bereich (Einstellung `database.external`, Standard 33000–33999; ein Port je Dienst) und ruft `node.ports.set` mit `{role:"db", hostPort, cellPort, cell, from:[…]}`.
3. Schlägt der Port fehl, wird der Dienst auf „nur lokal“ zurückgestellt (nichts bleibt halb offen). Reihenfolge beim Öffnen: Engine, dann Port; beim Schließen: Port, dann Engine.

Angezeigt werden `host:port` (`db.<Basisdomäne>`, der Betreiber richtet den Namen auf den Node, wie bei `ssh.<Basisdomäne>`) und eine Verbindungs-URL **ohne Passwort** (`sslmode=require` bzw. `ssl-mode=REQUIRED`).

### 4. Zurücknehmen schließt alles

Schaltet ein Betreiber `externalDatabase` (oder einen Serviceplan, dem das Abonnement folgt) aus, startet der Auftrag `subscription.close_external_databases`: je offene Datenbank zuerst Port schließen, dann die Engine zurückstellen, Zustand löschen. Unabhängig davon enthält die Portliste solche Datenbanken sofort nicht mehr (Schicht 3), schon bevor der Auftrag läuft. Wird nur `externalDatabaseAny` zurückgenommen, schließen sich genau die Datenbanken mit `0.0.0.0/0`. Der Kunde kann jederzeit selbst ausschalten.

## Restrisiko (für den Sicherheitsprüfpunkt)

- **Brute-Force/Passwortraten** auf einem offenen Datenbank-Port. Gegenmittel: Pflicht-Quellliste, zufällige 24-Zeichen-Passwörter, TLS. Eine Anmelde-Drosselung auf dem Port gibt es noch nicht (CrowdSec/IPS sieht den Verkehr nicht, er läuft am Edge vorbei). Mit `externalDatabaseAny` ist das Risiko am größten; deshalb ein eigener Schalter.
- **Selbst signiertes Zertifikat:** Clients prüfen es nicht, sofern sie den Fingerprint nicht festlegen; TLS schützt dann vor Mitlesen, nicht vor einem aktiven Mittelsmann. Ein Zertifikat der Plattform-CA ist offen.
- **Quelladressen** sind Angaben des Kunden; ein geteilter NAT (Büro, Hoster) öffnet für alle dahinter.
- **Hostport-Bereich:** Der Betreiber muss den Bereich in der Host-Firewall dem Node zuordnen; ein falsch gesetzter Bereich (Kollision mit Diensten des Hosts) wird nur gegen die festen reservierten Bereiche geprüft.
- **`require_secure_transport` (MariaDB)** gilt auch für Loopback-TCP: Anwendungen derselben Umgebung, die `127.0.0.1` ohne TLS ansprechen, brechen, solange der Fernzugriff an ist (Unix-Socket und TLS gehen weiter). Das Anwendungsverhalten ist im UI (`dbaccess.tls_note`) nur kurz benannt. phpMyAdmin/Adminer sind davon betroffen und müssen vor dem Host-Lauf geprüft werden.
- **Auf echtem Host ungetestet:** DNAT auf eine Projektzelle (Marke, Quarantäne-Reihenfolge), Neustartverhalten der gespeicherten Liste, `ALTER SYSTEM`/`pg_hba.conf` der Debian-PostgreSQL-Version, Zertifikatserzeugung in der Zelle.

## Folgen

- **Neuer nexusd-Build nötig** (neue Operation `database.access.set`, Rolle `db` in `node.ports.set`, ausdrückliche Bindung bei `database.create`). Eine Control Plane mit einem älteren nexusd antwortet beim Einschalten mit `op.invalid`; das Einschalten schlägt dann fehl, **nichts wird geöffnet** (die Bindung wird zuerst gesetzt).
- Bestehende Datenbanken behalten ihr Verhalten (Debian-Standard Loopback); sie bekommen die ausdrückliche Bindung beim ersten `database.access.set` oder einem neuen Anlegen.
- Die Zugangsschalter-API (`AccessSwitches`, `AccessOverrides`) bekommt zwei additive Felder; ältere Clients ignorieren sie.
