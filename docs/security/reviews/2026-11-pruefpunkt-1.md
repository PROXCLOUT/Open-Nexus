# Sicherheitsprüfung Prüfpunkt 1 — „bevor nexusd die erste Zelle für echte Daten erzeugt“

- **Datum:** 2026-11-24
- **Prüfer:** unabhängiger Sicherheitsarchitekt (nicht am Code beteiligt). Der Bericht empfiehlt; die Freigabe erteilt ein Mensch.
- **Gegenstand:** `components/nexusd/**`, `scripts/host-setup.sh`, `scripts/host-uninstall.sh`, `docs/betrieb/entwicklungs-host.md`, Control-Plane-Seite der Kette (`components/control-plane/src/{Nexusd,Auth,Security,Audit,Support}`), Verträge `contracts/nexusd-ops.md` u. a.
- **Stand des Codes:** Arbeitsbaum auf `main` (HEAD `febf8ee`).
- **Methode:** Code gelesen, Verträge gegen Code gehalten, Belege lokal gegen das Fake-Backend bzw. reine Funktionen ausgeführt (Kopie des Moduls im Scratch-Verzeichnis, keine Änderung im Repo, kein root, kein Host verändert). Bestehende Tests: `go test ./...` grün.

**Grenzen dieser Prüfung (ehrlich benannt):**

- Das Incus-Backend ist laut eigenem Kommentar nie gegen ein echtes Incus gelaufen (`internal/backend/incus/incus.go:5-8`). Alles, was Kernel, Incus, nftables und systemd tatsächlich tun, ist hier aus Code und Dokumentation hergeleitet, **nicht gemessen**. Die Abnahmetests in Abschnitt 4 müssen auf der VM laufen.
- Der Fingerabdruck des Cloudflare-Paketschlüssels (`scripts/host-setup.sh:38`) wurde von mir **nicht** gegen die Quelle geprüft.
- Die Control Plane wurde nur entlang der Kette zu nexusd geprüft (Signierschlüssel, Akteur, Zweitsignatur, Reauth-Token, Impersonation, Audit-Übernahme), nicht vollständig.
- `docs/vision/*` und die ADRs wurden nur gezielt für N4, N5, N14 herangezogen, nicht Zeile für Zeile.

---

## 1. Bedrohungsmodell

### 1.1 Schutzgüter

1. Kundendaten in Zellen (Dateien, Umgebungsvariablen/Secrets, später Datenbanken) — Vertraulichkeit, Integrität, Wiederherstellbarkeit.
2. Der Host (root, Incus-Socket) — wer ihn hat, hat alle Zellen.
3. Der Signierschlüssel der Control Plane (`NEXUSD_KEY`) — wer ihn hat, darf jede Operation außer den vier mit zweiter Signatur.
4. Die Genehmiger-Liste (`/etc/opennexus/approvers.json`) und die Passkeys der Genehmiger.
5. Die Ereigniskette (`events.log`) und ihre Übernahme in die Control Plane.
6. Ruf der IP-Adresse (Port 25, Missbrauch als Sprungbrett).

### 1.2 Angreifer

| Kürzel | Angreifer | Ausgangslage |
|---|---|---|
| A1 | Kunde bzw. sein kompromittierter Code | Benutzer `project` (uid 1000) in der eigenen Zelle; über die Control Plane die Operationen, die seine Rolle erlaubt |
| A2 | root in einer Zelle | A1 nach lokaler Rechteausweitung in der Zelle, oder vertraglich vorgesehen (apt-Maintainer-Skripte, künftig Dockerfile/Compose). ADR-0002 erklärt die Zelle zur Grenze, also muss A2 angenommen werden |
| A3 | Übernommene Control Plane | Codeausführung als Benutzer der Control Plane: Signierschlüssel, Datenbank, `APP_SECRET`, Gruppe `opennexus` |
| A4 | Lokaler Fremdprozess auf dem Host | beliebiger unprivilegierter Benutzer/Dienst (z. B. `cloudflared`) mit Zugriff auf `127.0.0.1:7710` |
| A5 | Netz von außen | Internet → Host (nur 22 und `--allow-tcp`), Internet → Cloudflare → Tunnel → Edge |
| A6 | Lieferkette / Anbieter | Cloudflare (Paketquelle, Tunnel-Konfiguration im Konto), `images.linuxcontainers.org`, Debian-Spiegel, npm/Git-Quellen des Kunden |
| A7 | root auf dem Host | nicht abwehrbar; relevant nur für Nachweisbarkeit (Ereigniskette) |

### 1.3 Vertrauensgrenzen (Diagramm)

```text
                         Internet
                            │
            ┌───────────────┴────────────────┐
            │ Cloudflare (Anbieter, A6)      │   TLS endet hier; Hostnamen/Ursprung
            │ Tunnel-Konfiguration im Konto  │   stehen im Cloudflare-Konto, nicht im Host
            └───────────────┬────────────────┘
                            │ ausgehender Tunnel (Token in /etc/cloudflared/token)
══ G1 ══════════════════════╪══════════════════════════ Host-Firewall inet opennexus_host (nur INPUT) ══
  HOST (Debian 13, root)    │
  ┌─────────────────────────▼───────┐        ┌──────────────────────────────────────┐
  │ cloudflared (User cloudflared)  │        │ Control Plane (PHP, Dev-Benutzer)    │
  │ darf jede Host-Adresse anwählen │        │  NEXUSD_KEY (Ed25519, Datei)         │
  └───────────┬─────────────────────┘        │  APP_SECRET, DB, Passkey-Register    │
              │ http 127.0.0.1:18080         └───────────┬──────────────────────────┘
              │ (Incus-Proxy-Gerät)     ══ G2 ═══════════╪═══ Signatur Ed25519 + Zeitstempel + requestId
              │                                           │    Unix-Socket 0660 root:opennexus  UND  TCP 127.0.0.1:7710
              │                         ┌─────────────────▼─────────────────────────┐
              │                         │ nexusd (root, einziger privilegierter      │
              │                         │ Prozess): Ops-Liste, Schema, 2. Signatur,  │
              │                         │ Ratenlimit, events.log, hostexec-Allowlist │
              │                         └───┬───────────────┬───────────────┬────────┘
              │           ══ G3 ════════════╪═══════════════╪═══════════════╪══ nur root
              │                 /var/lib/incus/unix.socket  │ nft -f -      │ systemctl cloudflared
              │                         ┌───▼────────┐  ┌───▼──────────────────────┐
              │                         │ Incus      │  │ nft: inet opennexus      │
              │                         │ (root)     │  │ (nur FORWARD, pro Zelle) │
              │                         └───┬────────┘  └──────────────────────────┘
══ G4 ════════╪═════════════════════════════╪═══════ Zellgrenze: userns (idmap isolated), cgroup-Limits ══
              │      Brücke nexusbr0 10.77.0.0/24 (L2), Gateway .1 = Host (dnsmasq)
   ┌──────────▼─────────┐        ┌───────────────────┐        ┌───────────────────┐
   │ p-edge  .2         │  L2    │ c-<ulid>  .10     │  ✗ L2  │ c-<ulid>  .11     │
   │ Caddy :80          │◄──────►│ Kunde A           │ Port-  │ Kunde B           │
   │ NICHT port-isoliert│        │ port-isoliert     │ Isol.  │ port-isoliert     │
   └────────────────────┘        └───────────────────┘        └───────────────────┘
        G5: zwischen Zellen nur Brücken-Port-Isolation; KEIN MAC-/IP-Filter, kein Filter Zelle → Plattformzelle
```

Grenzen und was sie heute trägt:

| Grenze | Mechanismus | Trägt gegen | Trägt nicht gegen |
|---|---|---|---|
| G1 Internet → Host | nft `opennexus_host` INPUT policy drop | A5 direkt | Tunnel-Umkonfiguration im Cloudflare-Konto (A6) |
| G2 Control Plane → nexusd | Ed25519, ±60 s, requestId-Cache, Schema | A4, Befehlseinschleusung | A3 (hat den Schlüssel) |
| N5 | WebAuthn-Zweitsignatur, von nexusd geprüft | A3 bei genau vier Operationen, **sofern** der Mensch nichts anderes signiert | siehe B-04, B-05 |
| G3 nexusd → Host | hostexec-Allowlist, kein Shell | Missbrauch von nexusd als Befehlsausführer | — |
| G4 Zelle → Host | unprivilegierte Container, `security.idmap.isolated`, Limits CPU/RAM/Platte | A1, A2 (ohne Kernel-Lücke) | Kernel-Lücken (gemeinsamer Kernel), Prozesszahl (B-14) |
| G5 Zelle ↔ Zelle | `security.port_isolation` | direkte L2-Verbindung zwischen Projektzellen | Fälschung von MAC/IP gegenüber Gateway und Edge (B-02), Weg über `p-edge:80` (B-10) |
| Ausgang | nft FORWARD pro Zellen-IP | A1 im Normalbetrieb | Start ohne nexusd (B-01), Adressfälschung (B-02), `allow` auf private Netze (B-06) |

### 1.4 Abhängigkeiten von Anbietern und menschlichen Abläufen

- **Cloudflare:** Paketquelle (root-gleich über apt, B-13), Tunnel-Token und Konto (wer das Konto hat, bestimmt, welchen lokalen Dienst der Tunnel veröffentlicht, B-12). TLS endet bei Cloudflare: Cloudflare sieht allen Kundenverkehr im Klartext. Das ist eine Geschäftsentscheidung, kein Fehler, muss aber den Kunden gesagt werden.
- **Zabbly-Paketquelle (Incus, ADR-0028, nur opt-in):** root-gleich über apt wie Cloudflare (B-13). Pflicht: Schlüssel-Fingerabdruck `4EFC 5906 96CB 15B8 7C73 A3AD 82CC 8797 C838 DCFD` vom Menschen außerhalb des Kanals bestätigt, `Package: *` aus Zabbly Priorität -1, nur die benötigten Pakete in exakter Version mit 1001, Debians `incus*` auf -1, kein `incus-ui-canonical`, keine automatischen Upgrades. Mitgelieferte `skopeo`/`umoci` parsen Mandanten-Images als root (festzuhalten). Siehe Risikoliste R-33.
- **`images.linuxcontainers.org`:** Basis-Image aller Zellen, nur TLS + Prüfsumme des Index, „Vertrauen beim ersten Mal“ (B-15).
- **Debian-Spiegel:** `apt` in Zellen zur Laufzeit (signiert), Verfügbarkeit bestimmt Deploy-Erfolg.
- **Mensch:** Genehmiger-Registrierung auf der Konsole (öffentlicher Schlüssel kommt aus der Datenbank der Control Plane — wer prüft, dass er echt ist?), Prüfung des Cloudflare-Fingerabdrucks, Verzicht auf `--dev-redeploy`, Setzen von `APP_SECRET`, Reaktion auf `audit.chain_broken`.
- **Uhr des Hosts:** Zeitstempel ±60 s, `notAfter`, `purgeAfter` hängen an der Systemzeit; `time.synced` der Basisprüfung ist im Incus-Backend nicht umgesetzt.

---

## 2. Kontrollmatrix (drei Schichten, nur Prüfpunkt 1)

Bewertung: **hält** = im Code vorhanden und per Test/Beleg nachvollzogen · **teilweise** = vorhanden mit Lücke (Befund) · **fehlt** = versprochen, nicht vorhanden · **ungeprüft** = nur auf echtem Host prüfbar.

### Schicht 1 — Projekt/Control Plane (Kette zu nexusd)

| Kontrolle | Soll (Vertrag/Konzept) | Ist | Befund |
|---|---|---|---|
| Signierschlüssel | nur Control Plane | Datei, Standardpfad im Repo-Baum (`../nexusd/.dev/nexusd-client.key`), 0600, gitignored, unverschlüsselt, im Web-Prozess lesbar | B-17 |
| Akteur im signierten Material | Wer handelt, inkl. `support:…;obo=…` | Akteur wird signiert; bei Impersonation steht der **Zielbenutzer** als `user:` | B-11 |
| Zweite Signatur vermitteln | Challenge bindet op/Ziel/nonce/notAfter | korrekt gebildet (`Approvals.php:58-60`); Genehmiger-Passkey = Anmelde-Passkey | B-04 |
| Reauth-Token, Secrets at rest | Schlüssel geheim | aus `APP_SECRET` abgeleitet; Standardwert im Repo, keine Sperre | B-08 |
| Audit-Übernahme | Lücke/Hash-Bruch alarmiert | Kette wird nachgerechnet; Zurücksetzen des Node-Logs wird verschluckt | B-09 |
| Schwärzung | keine Secrets im Audit | Deny-Liste + Muster (`Redactor.php`), nexusd liefert nur Kennungen | hält (Stichprobe) |

### Schicht 2 — nexusd (privilegierter Prozess)

| Kontrolle | Soll | Ist | Befund |
|---|---|---|---|
| Feste Operationsliste, strenges Schema | N4 | `ops.Specs` ↔ Runner beidseitig erzwungen (`api.go:205-214`), `DecodeStrict`, Muster je Feld, Fuzz-Seeds | hält |
| Kein Shell, feste argv | N4 | `nosh`-Test, `hostexec`-Allowlist (nft, systemctl cloudflared, cloudflared --version) | hält |
| Signaturprüfung, Akteur | Ed25519, ±60 s | `authenticate()` korrekt, Signatur vor Zeitprüfung | hält; kein Zielknoten in der Signatur (B-16) |
| Wiederholungsschutz | requestId 10 min | nur im Speicher, unbegrenzt groß, Neustart leert ihn | B-16, B-18 |
| Zweite Signatur | N5, von nexusd selbst geprüft | Prüfung korrekt (Herkunft, rpIdHash, UP/UV, Challenge inkl. notAfter, nonce, signCount); Ziel ohne Knotenbezug; Zustand fail-open | B-05, B-19 |
| Genehmiger-Registrierung | nur Konsole | Datei root:root 0644 in root-Verzeichnis, kein Op | hält |
| Ratenlimit zerstörend | 10/h, nur absenkbar | korrekt, persistent, fail-closed bei Schreibfehler | hält; Abdeckung zu schmal (B-03) |
| Soft-Delete | löschen = markieren, Purge nach Frist + 2. Signatur | korrekt; aber `boot.autostart` startet gestoppte Zellen nach Neustart wieder | B-07 |
| Ereigniskette | append-only, verkettet, jede Operation | Kette korrekt; Operation läuft auch ohne Ereignis; ungeschlüsselt | B-20 |
| Schlüsselrotation, Decommission | per Op mit 2. Signatur | scheitert an `ProtectSystem=strict` (Datei in `/etc/opennexus`) | B-21 |
| Quarantäne, `node.isolate`, `node.baseline` | Vorfallreaktion | im Incus-Backend nicht umgesetzt (`backend.error`) | B-22 |
| Dateimanager-Einsperrung | `RESOLVE_BENEATH`-gleichwertig | `realpath` + Präfixprüfung, nicht atomar; Lesen/Schreiben über Incus-Datei-API als root der Zelle | B-23 |
| Secrets in Logs/Fehlern | nie | Metadaten-Allowlist (`keys.go:168-180`), Token-Fehlertext ohne Wert; stderr-Ausschnitt von `git` landet im Journal | B-24 |
| DoS | Limits | 8 MiB Body vor Signaturprüfung, globaler Lock über ganze Deploys | B-18 |

### Schicht 3 — Host, Incus, Netz

| Kontrolle | Soll | Ist | Befund |
|---|---|---|---|
| Ausgangssperre fail-closed | „alles zu“ als Standard | nur wenn nexusd die Tabelle geladen hat; sonst alles offen | B-01 |
| Port 25 | nie außer `p-mail` | Regel korrekt erzeugt; an Quell-IP gebunden, die fälschbar ist | B-02 |
| Verwaltungsnetz nie erreichbar | unabhängig von `allow` | private Netze per `allow` freischaltbar | B-06 |
| Zellen untereinander | kein Verkehr | Port-Isolation für Projektzellen; kein MAC-/IP-Filter; Plattformzellen offen | B-02, B-10 |
| Zelle → Host | nur DHCP/DNS | Regel für 22/`--allow-tcp`/2222 gilt auch für die Brücke | B-10 |
| idmap | eigener uid-Bereich je Zelle | `security.idmap.isolated=true` | hält (ungeprüft auf Host) |
| Proxy-Geräte, Unix-Socket Caddy-Admin | nur Host/root | `mode 0600 uid 0`, Admin nur `127.0.0.1` in der Zelle | hält (ungeprüft auf Host) |
| systemd-Härtung nexusd | Härtung | Basis vorhanden, kein Speicherlimit, `Type=simple` | B-01, B-18 |
| `--dev-redeploy` | nie produktiv | sudoers ohne Passwort = root für den Setup-Benutzer | B-25 |
| Fremdquelle cloudflared | Schlüssel gepinnt | Fingerabdruck geprüft; Quelle nicht auf ein Paket begrenzt | B-13 |
| Dateimodi | geheim = 0600 | Zustand 0700, Pool 0600, Token 0600, Socket 0660 | hält |

---

## 3. Befundliste

Schwere: **Kritisch** (sofortige Übernahme/Datenverlust ohne Vorbedingung) · **Hoch** (bricht eine zugesagte Grenze unter realistischer Vorbedingung) · **Mittel** (Lücke mit Vorbedingung oder begrenzter Wirkung, Vertragsabweichung) · **Niedrig** (Härtung, Betrieb).
Zählung: **0 Kritisch · 8 Hoch · 12 Mittel · 6 Niedrig (26 Befunde).**

### Hoch

#### B-01 · Hoch · Schicht 3 — Ausgangssperre ist beim Start fail-open

- **Beleg:**
  - Die Host-Firewall filtert nur `input` (`scripts/host-setup.sh:255-268`). Alle Zellenregeln stehen in der Tabelle `inet opennexus`, die **nur nexusd** lädt (`internal/backend/incus/egress.go:152-198`).
  - `nexusd.service` ist `Type=simple` mit `Before=incus.service` (`host-setup.sh:377-383`). `Before=` ordnet nur; es gibt kein `Requires=`/`BindsTo=` von Incus auf nexusd. Schlägt nexusd fehl, startet Incus trotzdem.
  - Jede Zelle hat `boot.autostart=true` (`incus.go:267`).
  - nexusd kann **vor** `RestoreFirewall` abbrechen: Schlüsseldatei unlesbar oder kein Ed25519 (`cmd/nexusd/main.go:96-107`), `LoadJoined`-Fehler (Zeile 84). Nach dem Laden: letzte Zeile von `events.log` unlesbar (`eventlog.go`, `load()`), Regeldatei defekt (sie wird nicht atomar geschrieben, `egress.go:182`).
  - Die Doku räumt es ein: „Fällt nexusd aus, bevor eine Zelle starten kann, laufen Zellen ohne diese Regeln“ (`docs/betrieb/entwicklungs-host.md`, Abschnitt Sicherheit).
  - Zusätzlich: `host-uninstall.sh:57-61` löscht beide Tabellen, lässt Zellen ohne `--purge-data` aber laufen.
- **Auswirkung:** Nach einem Neustart mit defektem nexusd (auch nach einem missglückten Neuaufspielen) laufen alle Zellen mit vollem Ausgang: Port 25, private Netze, Metadatendienst `169.254.169.254`, Verwaltungsnetz. Vertrag („fail closed“, Port 25 „unabhängig von der Control Plane“) gilt dann nicht.
- **Gegenmaßnahme:** (1) Grundsperre in die früh geladene Host-Firewall: in `host.nft` eine Kette `forward` mit `iifname "nexusbr0"` → Sprung in eine von nexusd gepflegte Kette derselben Tabelle, Standard `drop`. Dann ist ohne nexusd alles zu. (2) Drop-in für `incus.service`: `Requires=opennexus-host-firewall.service` und `After=`. (3) Regeldatei atomar schreiben (temp + rename), vor dem Laden `nft -c`. (4) nexusd: `RestoreFirewall` als allererste Handlung; `Type=notify` oder Start der Zellen durch nexusd statt Autostart. (5) Uninstall: Zellen stoppen, bevor Tabellen fallen.
- **Aufwand:** 1–2 Tage inkl. Test auf der VM. Betrieb: nexusd-Ausfall bedeutet dann „Zellen ohne Netz“ statt „Zellen ohne Regeln“ — gewollt, braucht aber Alarm.
- **Fehlalarm-Risiko:** keines; Verhalten ist im Code und in der Doku belegt.
- **Abnahmetest:** T-01.

#### B-02 · Hoch · Schicht 3 — Kein MAC-/IP-Filter: root in einer Zelle kann Adressen anderer Zellen übernehmen

- **Beleg:** Das NIC-Gerät trägt nur `network`, `name`, `ipv4.address` und (bei Projektzellen) `security.port_isolation` (`incus.go:260`, `:280`). `security.mac_filtering`, `security.ipv4_filtering`, `security.ipv6_filtering` kommen im Code nicht vor (`grep` über `internal/` ohne Treffer). Alle Ausgangsregeln binden an `ip saddr <Zellen-IP>` (`egress.go:71-91`). Port-Isolation trennt isolierte Ports untereinander, nicht gegenüber Gateway und `p-edge`.
- **Ablauf:** A2 in Zelle `.10` setzt die Adresse `.11` (oder `.4` = `p-mail`) und sendet ARP-Antworten an Gateway `.1` und an `p-edge` `.2`.
  1. Gegenüber `p-edge`: Caddy leitet Anfragen für die Hostnamen von Kunde B an `10.77.0.11:<port>` — sie landen bei A. **Mitlesen und Beantworten fremden Kundenverkehrs** (Sitzungs-Cookies, Formulardaten).
  2. Gegenüber dem Gateway: A erbt die Ausgangsregeln der fremden Adresse — `strict` wird umgangen, mit der Adresse von `p-mail` ist **Port 25** offen.
- **Vorbedingung:** root in der eigenen Zelle (CAP_NET_ADMIN/RAW im eigenen Netz-Namensraum). Der Benutzer `project` allein kann das nicht. Laut Vertrag laufen apt-Maintainer-Skripte als root der Zelle und „die Zelle ist die Isolationsgrenze“; mit Dockerfile/Compose wird root in der Zelle Normalfall.
- **Auswirkung:** Bruch der Mandantentrennung im Netz; Umgehung der Port-25-Sperre.
- **Gegenmaßnahme:** Am NIC `security.mac_filtering=true`, `security.ipv4_filtering=true`, `security.ipv6_filtering=true` (Incus setzt dann ebtables/nft-bridge-Regeln; `ipv4.address` ist bereits statisch). Zusätzlich in der nft-Regel `ether saddr` je Zelle binden.
- **Aufwand:** ½ Tag Code, ½ Tag Test. Bestehende Zellen brauchen ein Geräte-Update und Neustart.
- **Fehlalarm-Risiko:** mittel bis ich es auf echtem Incus gesehen habe: aus dem Code folgt nur, dass der Filter nicht gesetzt wird; dass Incus ohne ihn nicht filtert, ist dokumentiertes Standardverhalten, hier nicht gemessen.
- **Abnahmetest:** T-02.

#### B-03 · Hoch · Schicht 2 (Architektur) — „Die Control Plane allein darf nichts Unumkehrbares“ gilt nicht für Dateien, Services, Datenbanken

- **Beleg:** Zweite Signatur verlangen nur `cell.purge`, `snapshot.delete`, `node.decommission`, `host.keys.rotate` (`ops/registry.go:97-142`). Ohne zweite Signatur und teils ohne Ratenlimit sind:
  - `files.delete` (bis 100 Pfade, rekursiv; Ratenlimit ja, `ops/files.go:402-405`), `files.write`/`files.move` mit `overwrite`, `files.extract` — **kein** Ratenlimit;
  - `workload.delete` mit `purgeData` (Ratenlimit, keine Signatur), `database.delete` („immer inklusive Daten“);
  - `workload.deploy` aus beliebiger Quelle, `workload.restart` mit `env` (ersetzt alle Secrets), `route.set` (Hostname auf fremde Zelle), `cell.egress.set`, `cell.stop` aller Zellen (kein Limit);
  - `files.read` aller Zellen (Vertraulichkeit: gar keine Schranke).
  - Schnappschüsse vor dem Schreiben legt laut Vertrag **die Control Plane** an („nexusd selbst fügt nichts hinzu“, `contracts/nexusd-ops.md:371`).
- **Auswirkung:** A3 kann die Nutzdaten jeder Zelle mit einem Aufruf je Zelle löschen oder überschreiben und alle Daten lesen. Rückweg nur, wenn vorher Schnappschüsse existieren (deren Löschung ist geschützt) — ob welche existieren, entscheidet wieder die Control Plane.
- **Gegenmaßnahme:** (1) nexusd legt **selbst** und zeitgesteuert Schnappschüsse an (Mindestabstand/-anzahl in der Node-Konfiguration, nicht per Op abschaltbar) und zusätzlich einen vor `files.delete` rekursiv, `workload.delete purgeData`, `database.delete`. (2) Ratenlimit auf überschreibende Dateioperationen und `cell.stop` in Masse ausdehnen (eigener Zähler, damit Normalbetrieb nicht leidet). (3) Im Konzept ehrlich formulieren: geschützt ist das endgültige Löschen von Zellen und Schnappschüssen, nicht der Inhalt.
- **Aufwand:** 3–5 Tage; Speicherbedarf für Schnappschüsse steigt (Betrieb: Aufbewahrung, Platzalarm).
- **Fehlalarm-Risiko:** keines (Entwurfslücke, kein Fehler im Code).
- **Abnahmetest:** T-03.

#### B-04 · Hoch · Schicht 1/2 (Architektur) — Zweite Signatur ist nicht unabhängig von der Control Plane: Anmelde-Passkey = Genehmiger-Passkey, der Mensch sieht nicht, was er signiert

- **Beleg:** Genehmiger sind die Passkeys des Benutzers (`Auth/Approvals.php:54`, `:66`), gleiche `rpId`/`origin` wie die Anmeldung (`Auth/WebAuthn.php:28-36`). Eine Anmeldung oder Reauth ist dieselbe Zeremonie `webauthn.get` mit UV (`WebAuthn.php:66-72`). nexusd prüft `type`, `origin`, `rpIdHash`, UP/UV und die Challenge (`approval/approval.go:260-283`) — die Challenge ist ein Hash, den die Control Plane liefert. Das Anzeigen von „was wird gelöscht“ geschieht in der Oberfläche der Control Plane.
- **Ablauf:** A3 liefert beim nächsten Passkey-Login eines Genehmigers statt einer Zufalls-Challenge `SHA-256("host.keys.rotate\nnode/add:<Fingerabdruck Angreiferschlüssel>;remove:\n<nonce>\n<notAfter>")`. Der Mensch bestätigt wie bei jeder Anmeldung. Die Antwort ist für nexusd eine gültige Zweitsignatur. Ebenso `cell.purge` (nach Frist), `snapshot.delete`, `node.decommission`.
- **Auswirkung:** N5 schützt gegen eine übernommene Control Plane nur so lange, bis sich ein Genehmiger das nächste Mal mit dem Passkey anmeldet oder bestätigt. Gegen gestohlenen Signierschlüssel **ohne** Kontrolle über die Oberfläche hält N5.
- **Gegenmaßnahme (Entscheidung nötig, Abschnitt 6):** (a) getrennter Genehmiger-Schlüssel mit **eigener** `rpId`/Herkunft, die die Control Plane nicht ausliefert (statische, signierte Genehmigungsseite, die Aktion und Ziel aus den Klartextfeldern selbst anzeigt und die Challenge selbst berechnet); oder (b) Genehmigung außerhalb des Browsers (CLI/Hardware-Token am Node, zweites Gerät); mindestens (c) Genehmiger-Passkeys nie zur Anmeldung zulassen und das in nexusd dokumentieren. Bis dahin im Konzept die Zusage abschwächen.
- **Aufwand:** (c) 1 Tag; (a) 1–2 Wochen. Betrieb: Genehmiger brauchen ein zweites Credential.
- **Fehlalarm-Risiko:** gering; folgt aus WebAuthn-Semantik und dem gezeigten Code. Nicht gegen einen echten Browser durchgespielt.
- **Abnahmetest:** T-04.

#### B-05 · Hoch (ab zwei Nodes; bei einem Node Mittel) · Schicht 2 — Zweitsignatur und Auftragssignatur sind nicht an den Node gebunden

- **Beleg:** Ziel von `node.decommission` ist die Konstante `"node"` (`ops/registry.go:99`), von `host.keys.rotate` `node/add:…;remove:…` ohne Node-Kennung (`ops/fortress.go:476-489`). Nonce und Zähler führt jeder Node getrennt (`approval.go:310-327`). Lokaler Beleg (Scratch-Kopie, Fake-Backend): dieselbe Genehmigung wird von zwei unabhängigen Instanzen angenommen — Ausgabe `identical approval accepted on 2 of 2 nodes`.
- **Auswirkung:** Eine Genehmigung „Node X außer Betrieb nehmen“ oder „Schlüssel Y eintragen“ gilt innerhalb von 10 Minuten für **jeden** Node, auf dem der Genehmiger registriert ist. A3 legt mit einer Bestätigung alle Nodes still oder trägt überall seinen Schlüssel ein. Dasselbe Muster bei der Auftragssignatur: kein Empfänger im signierten Material (`api.go:467`), ein mitgeschnittener Auftrag ist 60 s lang auf anderen Nodes gültig.
- **Gegenmaßnahme:** Node-Kennung (öffentlicher Node-Schlüssel-Fingerabdruck) in das Challenge-Ziel und als signierten Header `X-Nexus-Node` aufnehmen; nexusd lehnt fremde Kennung ab. Vertragsänderung (Challenge-Format) — vor dem ersten Genehmiger erledigen, danach wird es eine Migration.
- **Aufwand:** 1 Tag nexusd + 1 Tag Control Plane + Vertrag.
- **Fehlalarm-Risiko:** keines (reproduziert).
- **Abnahmetest:** T-05.

#### B-06 · Hoch · Schicht 2/3 — `cell.egress.set` erlaubt private Netze, Metadatendienst und „alles“

- **Beleg:** `ValidateEgressAllow`/`validEgressHost` prüfen nur Form und Port 25 (`ops/fortress.go:174-223`); `parseAllow` übernimmt jedes IPv4-Präfix (`egress.go:122-131`). Der Kommentar sagt es offen: „never reachable from cells **unless an allow entry names them**“ (`egress.go:35-36`). Vertrag: „Verwaltungsnetz und Nachbarzellen sind nie erreichbar, egal welcher `allow`-Eintrag“ (`nexusd-ops.md:188`). Lokaler Beleg: Validierung von `["10.0.0.0/8:22","169.254.169.254:80","192.168.0.0/16:1-24","0.0.0.0/0:26-65535","127.0.0.1:7710"]` liefert `nil`; die erzeugte Regel lautet u. a. `ip saddr 10.77.0.10 ip daddr { 10.0.0.0/8 } tcp dport { 22 } accept` und `ip daddr { 0.0.0.0/0 } tcp dport { 26-65535 } accept` — im Modus `strict`.
  - Dazu: DNS-Namen werden zum Zeitpunkt des Ladens aufgelöst; ein Name, der auf eine private Adresse zeigt, wird freigeschaltet. In der Control Plane fand ich keine Gegenprüfung (kein Treffer für private Bereiche unter `src/Project`, `src/Policy`).
  - Nebenbefund: `NEXUS_WG_NETWORK` hat den Standard `10.77.0` (`config/services.yaml:24`) — dasselbe Netz wie die Zellenbrücke `10.77.0.0/24`. Das kollidiert, sobald ein Worker beitritt.
- **Auswirkung:** Wer die Ausgangsliste einer Umgebung pflegen darf (voraussichtlich Kundenrolle), erreicht aus der Zelle das Netz hinter dem Host (VM-NAT, Hoster-LAN, Metadatendienst, später WireGuard).
- **Gegenmaßnahme:** In nexusd Einträge ablehnen, deren Präfix `privateRanges`, Loopback, Link-Local, Multicast, das Brückennetz oder `0.0.0.0/x` mit x < 8 schneidet (`egress.invalid`); bei Namen die aufgelösten Adressen genauso filtern. Ausnahmen nur über Node-Konfiguration, nicht per Op.
- **Aufwand:** ½ Tag + Tests. Betrieb: Kunden mit privatem Ziel (VPN-Datenbank) brauchen einen dokumentierten Ausnahmeweg.
- **Fehlalarm-Risiko:** keines (reproduziert).
- **Abnahmetest:** T-06.

#### B-07 · Hoch · Schicht 2/3 — Gestoppte und zum Löschen markierte Zellen starten nach Neustart wieder

- **Beleg:** `boot.autostart=true` für jede Instanz (`incus.go:267`); `CellDelete` stoppt nur und setzt `purge_after` (`incus.go:364-378`, Kommentar: „network cut-off is still missing“); `CellStop` ändert `boot.autostart` nicht (`incus.go:380-401`). Incus startet Instanzen mit `boot.autostart=true` beim Daemon-Start unabhängig vom letzten Zustand.
- **Auswirkung:** Eine wegen Missbrauch gestoppte Zelle oder eine „gelöschte“ Zelle (Vertrag: „gestoppt, ohne Netz“) ist nach Host-Neustart oder Incus-Neustart wieder online, mit ihren Ausgangsregeln. Die Control Plane zeigt weiter `pending_deletion`.
- **Gegenmaßnahme:** `boot.autostart` nicht setzen (Incus stellt dann den letzten Zustand wieder her) oder bei `cell.stop`/`cell.delete` auf `false` setzen und bei `cell.start` zurück; bei `cell.delete` zusätzlich das NIC entfernen bzw. die Adresse aus der Tabelle nehmen.
- **Aufwand:** ½ Tag.
- **Fehlalarm-Risiko:** gering; Incus-Semantik aus der Dokumentation, nicht gemessen.
- **Abnahmetest:** T-07.

#### B-08 · Hoch (bedingt) · Schicht 1 — `APP_SECRET` hat einen öffentlichen Standardwert; daraus entstehen Reauth-Token und die Verschlüsselung der Secrets

- **Beleg:** `components/control-plane/.env` ist im Repo und enthält `APP_SECRET=dev-only-secret-change-me`. Daraus leiten sich ab: der AES-Schlüssel für Umgebungs-Secrets und Datenbankpasswörter (`Security/Secrets.php:18-21`) und der HMAC-Schlüssel der Reauth-Token (`Security/ReauthTokens.php:18`, `:48`). Eine Sperre gegen den Standardwert gibt es nicht (kein Treffer für `change-me`/`dev-only` in `src/`, `config/`). Für `NEXUS_AUDIT_KEY` existiert eine solche Sperre in `prod` (`Audit/AuditCheckpoints.php:84`), für `APP_SECRET` nicht.
- **Auswirkung:** Läuft die Control Plane auf der VM mit der mitgelieferten `.env`, kann jeder angemeldete Benutzer `X-Nexus-Reauth` selbst erzeugen (Reauth-Pflicht wirkungslos), und wer die Datenbankdatei liest, entschlüsselt alle Kunden-Secrets.
- **Gegenmaßnahme:** Start verweigern, wenn `APP_SECRET` der Standardwert ist oder kürzer als 32 Byte — außer in `APP_ENV=test`. Für echte Daten eigener Schlüssel für Secrets (nicht `APP_SECRET`), Datei 0600 außerhalb des Repos; Rotation beschreiben.
- **Aufwand:** 2 Stunden + Betriebsanweisung.
- **Fehlalarm-Risiko:** bedingt — nur wenn die VM-Instanz den Standardwert nutzt. Das ist die ausgelieferte Voreinstellung.
- **Abnahmetest:** T-08.

### Mittel

#### B-09 · Mittel · Schicht 1 — Zurückgesetztes Node-Protokoll löst keinen Alarm aus

- **Beleg:** `AuditIngest::run` fängt **jede** Ausnahme mit dem Kommentar „unreachable node“ (`Audit/AuditIngest.php`, Block `catch (\Throwable)`). Ist `events.log` auf dem Node gelöscht oder gekürzt, antwortet nexusd auf `after=<alter Stand>` mit `events.after_invalid` (`eventlog.go`, `Read`), der Client wirft `NexusdException` (`NexusdClient.php:105-107`) — verschluckt. `headHash` der Antwort wird nicht mit dem Cursor verglichen.
- **Auswirkung:** A7 (oder ein Wiederherstellen aus einem alten Schnappschuss des Hosts) entfernt Ereignisse; die Control Plane meldet nichts, die Übernahme steht still.
- **Gegenmaßnahme:** `events.after_invalid` als `audit.chain_broken` (Grund `rollback`) melden; bei jeder Runde `lastSeq >= cursor.seq` prüfen; anhaltende Unerreichbarkeit nach N Runden alarmieren.
- **Aufwand:** 2–3 Stunden. Fehlalarm bei bewusstem Neuaufsetzen eines Nodes (Betrieb: Cursor-Reset als auditierte Handlung).
- **Abnahmetest:** T-09.

#### B-10 · Mittel · Schicht 3 — Zellen erreichen Host-SSH, freigegebene Host-Ports und die Edge direkt

- **Beleg:** Die Regel `tcp dport { 22, <--allow-tcp>, 2222 } accept` steht **vor** den Brückenregeln und ist nicht auf die Schnittstelle begrenzt (`host-setup.sh:263-266`). Damit sind von jeder Zelle aus erreichbar: sshd des Hosts, jeder `--allow-tcp`-Port (die Doku empfiehlt 5173 für die Dev-Oberfläche). `p-edge` ist nicht port-isoliert und lauscht auf `:80` an allen Schnittstellen (`platform.go:51-58`, `incus.go:276-281`): Jede Zelle kann `http://10.77.0.2/` mit beliebigem `Host`-Kopf aufrufen und erreicht so die Dienste anderer Kunden am Cloudflare-Rand vorbei (dort gesetzte Zugriffsregeln, WAF, Ratenbegrenzung greifen nicht; `CF-Connecting-IP` ist frei fälschbar).
- **Auswirkung:** Angriffsfläche vom Kunden auf den Host (Passwort-Raten gegen SSH, Dev-Oberfläche) und Umgehung des Rand-Schutzes zwischen Kunden.
- **Gegenmaßnahme:** Regel auf `iifname != "nexusbr0"` begrenzen. In der Edge: Zugriffe mit Quelladresse aus dem Zellennetz ablehnen (Caddy `remote_ip`-Matcher) oder den Kundenverkehr nur auf Loopback annehmen (Tunnel kommt über das Proxy-Gerät von `127.0.0.1`).
- **Aufwand:** 2–3 Stunden.
- **Fehlalarm-Risiko:** gering; Reihenfolge der nft-Regeln ist eindeutig, nicht auf dem Host gemessen.
- **Abnahmetest:** T-10.

#### B-11 · Mittel · Schicht 1 — Bei Impersonation steht der Kunde als Akteur im Node-Protokoll

- **Beleg:** Der Authenticator setzt bei einem Impersonation-Token den **Zielbenutzer** als Sicherheitsbenutzer (`Security/BearerTokenAuthenticator.php`, `impersonated()`); `Nexusd/Actor.php:23-32` bildet daraus `user:<Ziel-Id>`. Ein `support:<id>;obo=<id>` erzeugt kein Code unter `src/Nexusd` (kein Treffer). Vertrag: `support:01J…;obo=01J…` (`nexusd-ops.md:23`).
- **Auswirkung:** Handlungen des Supports erscheinen in der Ereigniskette des Nodes als Handlungen des Kunden. Die Nachweiskette „wer hat was getan“ ist auf der Server-Schicht falsch.
- **Gegenmaßnahme:** `Actor::current()` wertet `_impersonation` aus und liefert `support:<Support-Id>;obo=<Ziel-Id>`; Jobs übernehmen das beim Einreihen.
- **Aufwand:** ½ Tag + Test.
- **Abnahmetest:** T-11.

#### B-12 · Mittel · Schicht 3 (Anbieter) — cloudflared auf dem Host ist ein von außen konfigurierbarer Eingang in die Loopback-Zone

- **Beleg:** `cloudflared` läuft als Host-Dienst (`host-setup.sh:329-350`), ferngesteuert: Hostnamen und Ursprung stehen im Cloudflare-Konto. Es gibt keine Ausgangsregel für den Benutzer `cloudflared`. nexusd lauscht zusätzlich zum Socket auf `127.0.0.1:7710` (`host-setup.sh:385`); der Vertrag sieht für Produktion nur den Socket vor.
- **Auswirkung:** Wer das Cloudflare-Konto oder das Tunnel-Token hat, kann einen öffentlichen Hostnamen auf `http://127.0.0.1:7710` (nexusd), die Control Plane, Zellenadressen oder den Metadatendienst legen. nexusd verlangt weiterhin Signaturen; `GET /v1/health` und die Speicherlast aus B-18 werden aber aus dem Internet erreichbar.
- **Gegenmaßnahme:** nft-`output`-Regel: `meta skuid cloudflared` nur zu `127.0.0.1:<Ursprungsport>` und zu den Cloudflare-Zielen; TCP-Listener von nexusd abschalten, sobald die Control Plane den Socket nutzt; mittelfristig cloudflared in `p-edge` (passt zu `host.no_hosting_software`). Konto: 2FA, eigene API-Token mit minimalem Umfang (menschlicher Ablauf).
- **Aufwand:** ½ Tag für die Regel; Umzug in die Zelle 2–3 Tage.
- **Abnahmetest:** T-12.

#### B-13 · Mittel · Schicht 3 (Lieferkette) — Cloudflare-Paketquelle ist nicht auf `cloudflared` begrenzt

- **Beleg:** `deb [signed-by=…] https://pkg.cloudflare.com/cloudflared any main` ohne apt-Pinning (`host-setup.sh:319-324`). Der Kommentar „nur das Paket cloudflared“ wird nicht erzwungen. Ist der Schlüsselring schon vorhanden, wird sein Fingerabdruck nicht erneut geprüft (`:301`, `:316-318`). `cloudflared` wird ohne Versionsbindung installiert.
- **Auswirkung:** Der Inhaber des Cloudflare-Paketschlüssels kann bei jedem `apt upgrade` beliebige Pakete (höhere Version von `incus`, `libc6`) auf den Host bringen: root.
- **Gegenmaßnahme:** `/etc/apt/preferences.d/cloudflare`: `Package: *` / `Pin: origin pkg.cloudflare.com` / `Pin-Priority: -1`, und `Package: cloudflared` mit 500. Fingerabdruck bei jedem Lauf prüfen. Version festhalten und bewusst anheben.
- **Aufwand:** 1 Stunde.
- **Abnahmetest:** T-13.

#### B-14 · Mittel · Schicht 3 — Keine Prozess- und I/O-Grenzen je Zelle

- **Beleg:** Gesetzt werden `limits.cpu`, `limits.memory`, Plattengröße (`incus.go:261-270`, `:283`); `limits.processes` und I/O-Grenzen fehlen (kein Treffer).
- **Auswirkung:** Eine Fork-Bombe in einer Zelle erschöpft die PID-Tabelle des Hosts; alle Zellen und nexusd leiden (Verfügbarkeit, mandantenübergreifend).
- **Gegenmaßnahme:** `limits.processes` (z. B. 2048 je Zelle, abhängig vom Plan), I/O-Priorität; `kernel.pid_max` prüfen.
- **Aufwand:** 2 Stunden + Lasttest.
- **Abnahmetest:** T-14.

#### B-15 · Mittel · Schicht 3 (Lieferkette) — Basis-Image per „Vertrauen beim ersten Mal“ von einem Gemeinschaftsserver

- **Beleg:** `images:debian/13` von `https://images.linuxcontainers.org`, gepinnt wird, was beim ersten Abruf kommt (`backend/incus/image.go`, `baseImage`); `--image-fingerprint` ist optional und im Dienst nicht gesetzt (`host-setup.sh:384-387`). Wird das Image aus dem Cache entfernt, wird **neu** abgerufen und der Pin überschrieben. `platform.image_unverified` wird nicht erzwungen (`platform.go:70-75`).
- **Auswirkung:** Ein manipuliertes Image zum Zeitpunkt des ersten Abrufs (oder eines erneuten Abrufs) ist die Grundlage aller Zellen einschließlich `p-edge`.
- **Gegenmaßnahme:** Fingerabdruck im Setup verpflichtend (bewusst ermittelt, im Repo dokumentiert); bei erneutem Abruf abweichenden Fingerabdruck ablehnen statt überschreiben; mittelfristig eigenes, signiertes Image.
- **Aufwand:** ½ Tag. Betrieb: Image-Aktualisierung wird ein bewusster Schritt.
- **Abnahmetest:** T-15.

#### B-16 · Mittel · Schicht 2 — Wiederholungsschutz nur im Speicher und ohne Empfängerbindung

- **Beleg:** `cache` ist eine Map im Prozess (`api.go:111-112`, `:282-302`). Nach einem Neustart von nexusd wird ein mitgeschnittener Auftrag innerhalb von ±60 s erneut ausgeführt; Antworten mit 5xx werden nie gemerkt (gewollt), der Auftrag bleibt 60 s wiederholbar. Kein Empfänger im signierten Material (siehe B-05).
- **Auswirkung:** Auf einem einzelnen Host mit Socket gering (Mitschneiden setzt lokale Rechte voraus). Über WireGuard-HTTP zu Workern relevant.
- **Gegenmaßnahme:** Beim Start alle Zeitstempel ≤ Startzeit + 60 s ablehnen oder die requestId-Liste persistieren; Node-Kennung signieren (B-05).
- **Aufwand:** ½ Tag.
- **Abnahmetest:** T-16.

#### B-18 · Mittel · Schicht 2 — Dienstverweigerung: Speicher und globaler Lock

- **Beleg:**
  - Der Body (bis 8 MiB) wird **vor** der Signaturprüfung vollständig gelesen (`api.go:255-260`), ohne Begrenzung gleichzeitiger Verbindungen; erreichbar für jeden lokalen Prozess über `127.0.0.1:7710`. Die Unit hat kein `MemoryMax`.
  - Der Antwort-Cache hat keine Obergrenze; `files.read` liefert bis 5 MiB je Antwort, die 10 Minuten gehalten werden (lokal gemessen: 300 Aufrufe → 300 Einträge, keine Verdrängung).
  - `h.mu` serialisiert **alle** Operationen (`api.go:279`); nur `build.run` gibt ihn frei. `workload.deploy` hält ihn über `apt-get`, `git fetch` (ohne eigene Zeitgrenze, Quelle vom Kunden bestimmt), `npm ci` und bis zu 60 s + `observeSeconds` (bis 600) Beobachtung. `WriteTimeout` ist 150 s (`main.go:176`), der Vorgang läuft weiter.
  - `Read` des Protokolls liest die Datei jedes Mal von vorn (`eventlog.go`, `Read`); im Dev-Zustand ist `events.log` nach einem Tag 7,7 MB groß.
- **Auswirkung:** Ein Kunde mit einem langsamen Git-Server blockiert für Minuten jede andere Operation des Nodes, auch `cell.stop` und künftige Quarantäne. Ein lokaler Prozess kann nexusd in den Speichermangel treiben.
- **Gegenmaßnahme:** Lock je Zelle statt global (Host-weite Ops eigener Lock); Zeitgrenze je exec; Body erst nach Kopfprüfung lesen, kleine Grenze für alle Ops außer `files.write`; Verbindungsgrenze; Cache nach Bytes begrenzen und große Antworten nicht merken; `MemoryMax`/`TasksMax` in der Unit; TCP-Listener abschalten.
- **Aufwand:** 2–3 Tage (Lock-Umbau ist der große Teil; Risiko neuer Wettläufe, braucht Tests).
- **Abnahmetest:** T-17.

#### B-20 · Mittel · Schicht 2 — Operation läuft auch ohne Protokolleintrag; Kette ohne Schlüssel

- **Beleg:** Das Ereignis wird **nach** der Operation geschrieben; schlägt das Schreiben fehl, wird nur geloggt und die Antwort ohne `event` gesendet (`api.go:412-423`). Lokaler Beleg: unbrauchbarer Protokollpfad → `cell.create` antwortet `200 ok=true event=false`. Stürzt nexusd mitten in einer Operation ab, gibt es keinen Eintrag. Die Kette ist ein ungeschlüsselter Hash; wer die Datei schreiben kann, rechnet sie neu (nur gegen bereits übernommene Ereignisse erkennbar, siehe B-09).
- **Auswirkung:** Volle Platte oder defekte Datei: nexusd arbeitet ohne Nachweis weiter (beim Start würde er dagegen abbrechen — inkonsistent, und mit B-01 gefährlich).
- **Gegenmaßnahme:** Absichtseintrag **vor** verändernden Operationen, Ergebnis danach; verändernde Operationen ablehnen, wenn das Protokoll nicht schreibbar ist; Kopf der Kette regelmäßig mit dem Node-Schlüssel signieren.
- **Aufwand:** 1–2 Tage. Betrieb: volle Platte stoppt dann die Verwaltung — Platzalarm nötig.
- **Abnahmetest:** T-18.

#### B-21 · Mittel · Schicht 2/3 — Schlüsselrotation und Decommission scheitern an der eigenen Härtung

- **Beleg:** `host.keys.rotate` schreibt per temporärer Datei in das Verzeichnis der Schlüsseldatei (`api/keys.go:61-83`, `:125-133`), hier `/etc/opennexus`. Die Unit setzt `ProtectSystem=strict` und `ReadWritePaths=/var/lib/opennexus /run/nexusd /etc/cloudflared` (`host-setup.sh:395-396`) — `/etc/opennexus` ist schreibgeschützt. `node.decommission` löscht dieselbe Datei (`keys.go:149-164`). Ein erneuter Setup-Lauf überschreibt `trusted-keys.pem` ohne Rückfrage (`host-setup.sh:370`).
- **Auswirkung:** Nach einem Schlüsselverlust der Control Plane lässt sich der Schlüssel nicht per Operation tauschen; es bleibt nur die Konsole. Die Genehmigung ist dann bereits verbraucht (Nonce gemerkt).
- **Gegenmaßnahme:** Schlüsseldatei nach `/var/lib/opennexus/nexusd/` oder `/etc/opennexus` gezielt in `ReadWritePaths` — dann aber `approvers.json` in ein **anderes**, schreibgeschütztes Verzeichnis legen (nexusd darf seine Genehmiger nie selbst schreiben können). Setup: vorhandene Schlüsseldatei nicht stillschweigend ersetzen.
- **Aufwand:** 2 Stunden.
- **Fehlalarm-Risiko:** gering; systemd-Semantik, nicht gemessen.
- **Abnahmetest:** T-19.

#### B-22 · Mittel · Schicht 2 — Vorfallreaktion fehlt im echten Backend

- **Beleg:** `backend.Unsupported` beantwortet `cell.quarantine`, `cell.release`, `cell.compare`, `cell.clone`, `node.isolate`, `node.release`, `node.baseline`, `snapshot.diff` mit `backend.error` (`incus.go:57-59`; Liste in `docs/betrieb/entwicklungs-host.md`, „Noch nicht umgesetzt“). `snapshot.create` ignoriert `quiesce` (immer `crash`).
- **Auswirkung:** Bei einem kompromittierten Kundenprojekt gibt es nur `cell.stop` (das B-07 nach Neustart aufhebt). Kein Beweis-Schnappschuss, keine Basisprüfung vor Platzierung.
- **Gegenmaßnahme:** Vor echten Daten mindestens `cell.quarantine` (Netz trennen, einfrieren, Schnappschuss) und `node.baseline` mit den Prüfungen `egress.default_deny`, `ports.expected`, `management.isolated` umsetzen.
- **Aufwand:** 3–5 Tage.
- **Abnahmetest:** T-20.

### Niedrig

#### B-17 · Niedrig (Entwurf, bewusst zu tragen) · Schicht 1 — Signierschlüssel liegt als Datei im Web-Prozess

- **Beleg:** `Nexusd/Signer.php:17-47`; Standardpfad `../nexusd/.dev/nexusd-client.key` (`config/services.yaml:6`), Datei 0600 des Entwicklungsbenutzers, durch `.gitignore` (`.dev/`, `*.key`) nicht im Repo. Die Setup-Doku empfiehlt genau dieses Schlüsselpaar als `--trust-key`.
- **Auswirkung:** Jede Datei-Lese- oder Codeausführungslücke der Control Plane gibt den Schlüssel preis; dann gilt B-03.
- **Gegenmaßnahme:** Für echte Daten neues Schlüsselpaar außerhalb des Repo-Baums, eigener Systembenutzer für die Control Plane; mittelfristig kleiner Signierdienst mit eigener Richtlinie.
- **Aufwand:** 1 Stunde (Schlüssel) bis 1 Woche (Dienst).
- **Abnahmetest:** T-21.

#### B-19 · Niedrig · Schicht 2 — Zustand der Zweitsignatur fällt bei defekter Datei offen aus

- **Beleg:** `load()` ignoriert Lese- und Parse-Fehler und beginnt mit leerem Zustand (`approval.go:331-343`). Lokaler Beleg: nach Überschreiben von `approval-state.json` mit Müll passiert dieselbe Genehmigung die Prüfung erneut (Antwort `snapshot.not_found` statt `approval.invalid`).
- **Auswirkung:** Verbrauchte Nonces und Zähler sind vergessen; innerhalb von `notAfter` wiederverwendbar. Schreibzugriff hat nur root.
- **Gegenmaßnahme:** Fehlende Datei = leer; unlesbare Datei = `backend.error` und Ereignis `critical`.
- **Aufwand:** 30 Minuten.
- **Abnahmetest:** T-22.

#### B-23 · Niedrig · Schicht 2 — Dateimanager: Einsperrung nicht atomar, Vertrag sagt etwas anderes

- **Beleg:** Kommentar in `backend/incus/files.go:24-32` („not atomic … the cell is the security boundary“) gegen Vertrag `nexusd-ops.md:354` („Auflösen und Öffnen als eine Operation, `RESOLVE_BENEATH`-gleichwertig“). Lesen und Schreiben laufen über die Incus-Datei-API als root der Zelle (`files.go:282`, `:335`). `DeniedFilePath` wird auf den angefragten, nicht auf den aufgelösten Pfad angewandt (`files.go:73-93`): ein Symlink auf `.releases` umgeht die Sperre. Archive werden gelistet und danach entpackt; dazwischen austauschbar.
- **Auswirkung:** Bleibt in der Zelle. Ein Prozess des Kunden kann nexusd dazu bringen, als root der Zelle eine Datei außerhalb der Wurzel zu lesen oder eine Datei mit fremdem Namen in ein root-Verzeichnis der Zelle zu legen. Kein Weg auf den Host erkennbar.
- **Gegenmaßnahme:** Vertrag an den Stand anpassen oder Zugriff über einen festen Helfer in der Zelle mit `openat2(RESOLVE_BENEATH)`; Sperrliste auf den aufgelösten Pfad anwenden; Lesen als uid 1000.
- **Aufwand:** Vertrag 1 Stunde; Helfer 3–5 Tage.
- **Abnahmetest:** T-23.

#### B-24 · Niedrig · Schicht 2 — stderr von Befehlen in der Zelle landet im Host-Journal

- **Beleg:** `run()` hängt die letzten 300 Zeichen stderr an den Fehler (`rest.go`, `run`/`tail`); `finish()` loggt ihn (`api.go:375`). `source.git` darf Zugangsdaten in der URL tragen (`ops.go`, `validGit` lässt `user:token@` zu); `git` kann die URL in Fehlermeldungen ausgeben. **Seit 2026-12-13 umgesetzt (ADR-0031): `source.git` lehnt Zugangsdaten ab.**
- **Auswirkung:** Deploy-Token eines Kunden im Journal des Hosts (lesbar für root/`adm`). Nicht in Ereignissen oder Antworten.
- **Gegenmaßnahme:** URLs mit Benutzerteil ablehnen und Zugangsdaten getrennt übergeben (Credential-Helfer in der Zelle), oder stderr vor dem Loggen durch denselben Schwärzer schicken.
- **Aufwand:** ½ Tag.
- **Abnahmetest:** T-24.

#### B-25 · Niedrig, wenn nicht benutzt — **Hoch, sobald `--dev-redeploy` auf einem Host mit echten Daten aktiv ist** · Schicht 3

- **Beleg:** `host-setup.sh:413-446`: sudoers-Eintrag ohne Passwort für ein Skript, das ein Binary aus dem benutzerbeschreibbaren Repo als root installiert und startet. Die Doku nennt es selbst „faktisch root“. Derselbe Benutzer betreibt voraussichtlich die Control Plane und ist in der Gruppe `opennexus`.
- **Auswirkung:** Übernahme der Control Plane = root auf dem Host; zweite Signatur, Ratenlimit, Soft-Delete und Protokoll sind dann wirkungslos.
- **Gegenmaßnahme:** Auflage: nicht verwenden. Technisch: Option nur annehmen, wenn eine Markerdatei „Dev-Host“ existiert; `node.baseline` prüft, dass `/etc/sudoers.d/opennexus-dev-redeploy` fehlt.
- **Aufwand:** 1 Stunde.
- **Abnahmetest:** T-25.

#### B-26 · Niedrig · Schicht 2/3 — Kleinere Härtungen

- `writeToken` schreibt nach festem Namen `token.tmp` mit `os.WriteFile` und `Chown` (folgt Symlinks) (`platform.go:314-331`). Heute nicht ausnutzbar, weil `/etc/cloudflared` `root:cloudflared 2750` ist; mit `CreateTemp` + `O_NOFOLLOW` robust machen.
- `ingress.tunnel.set` lässt den Aufrufer einen beliebigen Loopback-Port des Hosts als Lauscher belegen (`ops/platform.go:112-124`); auf einen festen Bereich begrenzen.
- `user.opennexus.*` (Ausgangsliste, Service-Metadaten) ist in der Zelle über die Incus-Gastschnittstelle lesbar; enthält keine Secrets, trotzdem `security.guestapi=false` erwägen.
- Unit ohne `CapabilityBoundingSet`, `SystemCallFilter`, `ProtectKernelTunables`, `RestrictNamespaces` (`host-setup.sh:392-401`). Da nexusd über Incus root-gleich bleibt, ist der Gewinn begrenzt.
- `clientDataJSON.crossOrigin` wird von nexusd nicht geprüft (`approval.go:252-265`), von der Control Plane schon.
- Namensauflösung der `allow`-Einträge nur beim Laden der Regeln; fehlgeschlagene Auflösung verwirft den Eintrag stumm (`egress.go:133-143`, `:167-170`) — fail-closed, aber ohne Rückmeldung.
- Vertrag nennt `/etc/nexusd/…` und systemd-D-Bus; Setup nutzt `/etc/opennexus/…` und `systemctl`. Dokumentiert; Vertrag nachziehen.

---

## 4. Testplan mit Angriffsszenarien

Alle Tests auf der VM **mit Wegwerf-Daten**. „Soll“ beschreibt das Ergebnis nach der Korrektur; vor der Korrektur belegt derselbe Test den Befund.

| Nr. | Befund | Szenario | Durchführung | Soll |
|---|---|---|---|---|
| T-01 | B-01 | nexusd fällt aus, Host startet neu | `chmod 000 /etc/opennexus/trusted-keys.pem`; Neustart; in einer Zelle `curl -m5 https://example.org`, `nc -vz <ext-MX> 25`, `curl -m3 169.254.169.254` | alle drei scheitern; `nft list ruleset` zeigt Sperre für `nexusbr0` |
| T-01b | B-01 | Rückbau | `host-uninstall.sh` ohne `--purge-data`, danach wie T-01 | Zellen gestoppt oder ohne Ausgang |
| T-02 | B-02 | Adressübernahme | als root in Zelle A: `ip addr add 10.77.0.11/24 dev eth0; arping -U -s 10.77.0.11 10.77.0.2`; von außen Hostname von B abrufen; danach mit `.4` Port 25 nach außen | Anfrage erreicht B, nicht A; Pakete mit fremder Quelle werden am Port verworfen |
| T-03 | B-03 | Control Plane löscht Inhalte | mit dem Signierschlüssel `files.delete {paths:["/…"],recursive:true}` gegen eine Zelle ohne Schnappschuss | nexusd hat vorher selbst einen Schnappschuss angelegt; Wiederherstellung gelingt |
| T-04 | B-04 | Anmeldung als Genehmigung | Test-Control-Plane liefert bei `auth/passkey/options` die Challenge für `host.keys.rotate`; Antwort als `approval` einreichen | nexusd lehnt ab, weil das Anmelde-Credential kein Genehmiger ist bzw. die Herkunft nicht passt |
| T-05 | B-05 | Genehmigung auf zweitem Node | Go-Test: zwei Handler, gleiche Genehmigung für `node.decommission` | zweiter Node antwortet `approval.invalid` |
| T-06 | B-06 | private Ziele | `cell.egress.set` mit `10.0.0.0/8:22`, `169.254.169.254:80`, `0.0.0.0/0:26-65535`, Name mit privater Auflösung | `400 egress.invalid`; Regelwerk enthält keine privaten Ziele |
| T-07 | B-07 | Wiederkehr gestoppter Zellen | `cell.stop` und `cell.delete`; `systemctl restart incus` und Host-Neustart; `incus list` | beide Zellen bleiben gestoppt |
| T-08 | B-08 | Standard-`APP_SECRET` | Control Plane mit ausgelieferter `.env` starten | Start wird verweigert; mit eigenem Wert schlägt ein mit dem Standardwert gebautes Reauth-Token fehl |
| T-09 | B-09 | Protokoll zurückgesetzt | `events.log` auf dem Node kürzen; Übernahme laufen lassen | `audit.chain_broken` mit Grund `rollback` |
| T-10 | B-10 | Zelle → Host/Edge | aus Zelle: `nc -vz 10.77.0.1 22`, `nc -vz 10.77.0.1 5173`, `curl -H 'Host: <Kunde B>' http://10.77.0.2/` | alle abgelehnt |
| T-11 | B-11 | Impersonation | Support handelt im Modus `act`, löst `workload.restart` aus; Ereignis im Node lesen | `actor.type=support`, `on_behalf_of` = Kunde |
| T-12 | B-12 | Tunnel auf nexusd | als Benutzer `cloudflared`: `curl 127.0.0.1:7710/v1/health`, `curl 10.77.0.10` | abgelehnt (Ausgangsregel) bzw. kein TCP-Listener |
| T-13 | B-13 | fremdes Paket aus der Quelle | `apt-cache policy` für ein beliebiges Paket mit Herkunft `pkg.cloudflare.com` | Priorität −1 außer `cloudflared` |
| T-14 | B-14 | Fork-Bombe | in Zelle A `:(){ :|:& };:`; währenddessen `host.health` und Abruf einer Website von B | beide antworten; A ist begrenzt |
| T-15 | B-15 | Image-Wechsel | Pin-Datei behalten, Image löschen, anderes Image unter dem Alias anbieten (lokaler Spiegel) | `cell.create` scheitert mit Fingerabdruck-Fehler |
| T-16 | B-16 | Wiederholung nach Neustart | signierten `cell.stop` mitschneiden, nexusd neu starten, binnen 60 s erneut senden | abgelehnt |
| T-17 | B-18 | Lock und Speicher | Deploy mit Git-Server, der nie antwortet; parallel `cell.stop` einer anderen Zelle; 200 parallele 8-MiB-POSTs ohne Signatur | `cell.stop` < 5 s; Speicher von nexusd unter Grenze, Dienst bleibt |
| T-18 | B-20 | Protokoll nicht schreibbar | Zustandsverzeichnis füllen (kleines tmpfs im Test) und `cell.create` senden | `backend.error`, keine Zelle angelegt |
| T-19 | B-21 | Schlüsseltausch | `host.keys.rotate` mit gültiger Genehmigung auf der VM | `200`, neuer Schlüssel wirkt, alter nicht; nexusd kann `approvers.json` nicht schreiben |
| T-20 | B-22 | Quarantäne | `cell.quarantine` gegen laufende Zelle | Zelle ohne Netz, Schnappschuss vorhanden, Zustand `quarantined` |
| T-21 | B-17 | Schlüsselablage | `stat` des Schlüssels; Benutzer der Control Plane | außerhalb des Repos, eigener Benutzer, 0600 |
| T-22 | B-19 | defekter Zustand | Go-Test wie Beleg | `backend.error`, keine Ausführung |
| T-23 | B-23 | Symlink-Wettlauf | Schleife in der Zelle tauscht `a` zwischen Verzeichnis und Symlink auf `/etc`; parallel `files.read /a/shadow` | nie Inhalt von `/etc/shadow` |
| T-24 | B-24 | Token im Journal | Deploy mit `https://user:geheim@…` auf nicht erreichbaren Server; `journalctl -u nexusd \| grep geheim` | kein Treffer |
| T-25 | B-25 | Dev-Komfort | `ls /etc/sudoers.d/opennexus-dev-redeploy` | nicht vorhanden |

Zusätzlich als Regressionsschutz (heute bestanden, auf echtem Host zu wiederholen): Port 25 aus Projektzelle gesperrt; `nft`-Skript enthält nur getypte Werte; Caddy-Admin-Socket `0600 root`; `incus config show` zeigt `security.idmap.isolated: "true"` und keine `security.privileged`/`security.nesting`; uid-Bereiche zweier Zellen überschneiden sich nicht (`/proc/<pid>/uid_map`).

Lokal ausgeführte Belege dieser Prüfung (Kopie des Moduls, Fake-Backend bzw. reine Funktionen): Genehmigung auf zwei Nodes angenommen (B-05) · Wiederholung nach defektem Zustand passiert die Prüfung (B-19) · Operation ohne Ereignis (B-20) · Cache ohne Grenze (B-18) · private `allow`-Einträge gültig und im Regelwerk (B-06) · Regelwerk enthält weder `input`-Kette noch L2-Bindung (B-01/B-02).

---

## 5. Geordnete Aufgabenliste

**Stufe A — vor der ersten Zelle mit echten Daten (Sperrpunkte):**

1. B-01 Grundsperre für die Brücke in die Host-Firewall; Incus an die Firewall binden; Regeldatei atomar. (T-01)
2. B-02 MAC-/IPv4-/IPv6-Filter am NIC. (T-02)
3. B-06 Private und Sonderbereiche in `cell.egress.set` ablehnen. (T-06)
4. B-07 `boot.autostart` korrigieren. (T-07)
5. B-10 Brücke aus der Port-Regel der Host-Firewall nehmen; Edge nimmt keine Anfragen aus dem Zellennetz an. (T-10)
6. B-08 Start mit Standard-`APP_SECRET` verweigern; neues Signierschlüsselpaar außerhalb des Repos (B-17). (T-08, T-21)
7. B-25 Kein `--dev-redeploy` auf diesem Host; Prüfung dafür. (T-25)
8. B-13 apt-Pinning für die Cloudflare-Quelle; Fingerabdruck von einem Menschen gegen die Cloudflare-Dokumentation prüfen. (T-13)
9. B-03 (Mindestmaß) nexusd legt selbst zeitgesteuert Schnappschüsse an. (T-03)
10. B-21 Schlüsseldatei schreibbar machen, Genehmiger-Datei getrennt und schreibgeschützt halten. (T-19)
11. Alle Tests aus Abschnitt 4 einmal auf der VM durchlaufen, Ergebnis protokollieren.

**Stufe B — vor dem ersten fremden Kunden bzw. zweiten Node:**

12. B-05/B-16 Node-Kennung in Challenge und Auftragssignatur (Vertragsänderung).
13. B-04 Entscheidung und Umsetzung zur Unabhängigkeit der Zweitsignatur.
14. B-22 `cell.quarantine`, `node.baseline`.
15. B-18 Lock je Zelle, Zeitgrenzen, Speichergrenzen; TCP-Listener aus.
16. B-09, B-11 Audit: Zurücksetzen alarmieren; Support-Akteur.
17. B-12 Ausgangsregel für `cloudflared` oder Umzug in `p-edge`.
18. B-14, B-15 Prozessgrenzen; Image-Fingerabdruck verpflichtend.
19. B-20 Protokoll vor der Operation, fail-closed.

**Stufe C — Härtung:**

20. B-19, B-23, B-24, B-26; Verträge an den Stand anpassen (Pfade, D-Bus, `RESOLVE_BENEATH`).

---

## 6. Offene Architekturentscheidungen (für Menschen)

1. **Wie unabhängig muss die zweite Signatur sein?** Heute: gleicher Passkey, gleiche Herkunft wie die Anmeldung, Anzeige durch die Control Plane (B-04). Optionen: getrennte Herkunft mit statischer, signierter Genehmigungsseite · Genehmigung am Node/zweiten Gerät · nur getrennte Credentials. Bis zur Entscheidung darf die Zusage „eine übernommene Control Plane kann nichts Unumkehrbares“ nicht nach außen gegeben werden.
2. **Was zählt als „unumkehrbar“?** Heute nur Zellen/Schnappschüsse/Node/Schlüssel. Dateien, Service-Daten und Datenbanken sind es faktisch auch (B-03). Entweder nexusd-eigene Schnappschüsse als Garantie oder die Zusage einschränken.
3. **Ausfallverhalten:** Soll ein Ausfall von nexusd Zellen vom Netz nehmen (fail-closed, B-01) oder weiterlaufen lassen? Empfehlung: fail-closed für Ausgang, Eingang über die Edge bleibt.
4. **Wo läuft cloudflared?** Auf dem Host (heute) widerspricht `host.no_hosting_software` und öffnet Loopback (B-12); in `p-edge` wäre es eingesperrt.
5. **Vertraulichkeit gegenüber der Control Plane:** `files.read` und `workload.restart env` geben A3 alle Daten. Ist das akzeptiert (dann dokumentieren) oder soll es je Zelle eine Kundenfreigabe geben?
6. **Root in der Zelle:** Der Vertrag erlaubt es (apt-Skripte, Dockerfile). Dann müssen G5-Kontrollen gegen root in der Zelle halten (B-02) und `standard` (gemeinsamer Kernel) ist für fremde, nicht vertrauenswürdige Kunden zu begründen; `hardened` (VM) ist auf der Test-VM laut Doku meist nicht verfügbar.
7. **TLS endet bei Cloudflare:** Anbieter sieht Klartext; Zwischenstrecke Edge → Zelle ist HTTP. Kundeninformation und ggf. Origin-Zertifikat.
8. **Adressplan:** Zellenbrücke und WireGuard-Standard teilen `10.77.0.0/24` (B-06 Nebenbefund).
9. **Schlüssel der Ereigniskette:** ungeschlüsselter Hash genügt nur mit zeitnaher, alarmierender Übernahme (B-09, B-20). Signierte Kettenköpfe mit dem Node-Schlüssel?
10. **Genehmiger-Registrierung:** Woher kommt der öffentliche Schlüssel, den der Betreiber auf der Konsole einträgt, und wer bestätigt ihn außerhalb der Control Plane?

---

## 7. Empfehlung zum Prüfpunkt

**Nicht freigeben für echte Daten. Freigeben mit Auflagen für die Einrichtung der VM und Abnahmetests mit Wegwerf-Daten.**

Begründung:

- Der privilegierte Kern ist sorgfältig gebaut: feste Operationsliste, strenges Schema, kein Shell, enge Host-Allowlist, eigenständige Prüfung der Zweitsignatur, persistentes Ratenlimit, Soft-Delete, verkettetes Protokoll. In diesen Teilen fand ich keinen Weg, über nexusd Befehle auf dem Host einzuschleusen.
- Die Grenzen **um** diesen Kern halten aber noch nicht, was Vertrag und Konzept zusagen: Die Ausgangssperre fällt beim Start offen aus (B-01), die Netztrennung zwischen Kunden hängt allein an der Port-Isolation ohne Adressfilter (B-02), private Netze sind per Operation freischaltbar (B-06), gestoppte Zellen kehren zurück (B-07), und die Voreinstellungen der Control Plane (B-08) sowie die Dev-Option (B-25) heben mehrere Schutzschichten auf.
- Das Incus-Backend ist nie auf einem echten Host gelaufen. Mehrere meiner Befunde (B-02, B-07, B-10, B-21) und mehrere „hält“-Einträge der Matrix sind hergeleitet, nicht gemessen. Der erste Lauf **ist** die Abnahme — er gehört vor die echten Daten, nicht dahinter.

Auflagen für den Lauf auf der VM jetzt:

1. Nur Wegwerf-Daten, keine echten Domains mit Kundenverkehr, kein `--dev-redeploy`.
2. Vor dem Lauf prüft ein Mensch den Cloudflare-Fingerabdruck gegen die Cloudflare-Dokumentation.
3. Eigenes `APP_SECRET` und ein frisches Signierschlüsselpaar außerhalb des Repos.
4. `--allow-tcp` nur, wenn nötig, und im Wissen um B-10.

Bedingung für eine erneute Vorlage „echte Daten“: Stufe A der Aufgabenliste erledigt, Tests T-01, T-02, T-03, T-06, T-07, T-08, T-10, T-13, T-19, T-25 auf der VM bestanden und protokolliert, Entscheidungen 1–3 aus Abschnitt 6 getroffen.

Die Freigabe erteilt ein Mensch.

---

## 8. Behebungsstand (Stufe A)

Stand nach der Umsetzung von Stufe A auf Basis von [ADR-0017](../../decisions/adr-0017-pruefpunkt-1-entscheidungen.md). **Alles hier ist lokal getestet (Go-Tests gegen Fake- und Incus-Mock, PHPUnit, `bash -n`, Trockenlauf-Simulation der Skripte); nichts davon lief auf einem echten Host.** „behoben“ heißt: Code, Vertrag und Test vorhanden; die Abnahme auf der VM steht aus (Liste unten). Die Commits stehen auf dem Zweig `worktree-agent-a0e3012e6a0188a9f`.

| Befund | Umsetzung | Commit | Test (lokal) | Status |
|---|---|---|---|---|
| B-01 Ausgangssperre fail-open | nexusd prüft die Regeln (`nft -c`), legt sie atomar in `<state>/nft-opennexus.nft` ab und lädt sie; `nexusd firewall init` legt die geschlossene Grundsperre an; `opennexus-cell-firewall.service` lädt die Datei vor `incus.service` (`Requires=`/`After=` im Drop-in für `incus` und `incus-startup`, `ExecStartPre=nft list table inet opennexus`, `RequiredBy=incus.service`); `host-uninstall.sh` stoppt die Zellen, bevor die Tabellen fallen | `2a6c4a8`, `e9bd60d` | `incus/firewall_test.go`, `incus_test.go` | behoben (VM-Abnahme T-01, T-01b) |
| B-02 kein MAC-/IP-Filter | `security.mac_filtering`, `security.ipv4_filtering`, `security.ipv6_filtering` am NIC jeder Zelle (auch Plattformzellen); ältere Zellen beim nächsten Start nachgerüstet | `ae0ee9a` | `incus/hardening_test.go` | behoben (VM-Abnahme T-02). Nicht umgesetzt: zusätzliche `ether saddr`-Bindung in der nft-Regel (der Incus-Filter ist die Kontrolle) |
| B-03 nichts Unumkehrbares für Dateien/Daten (Mindestmaß + ADR-0017 Nr. 2) | nexusd legt vor `files.delete`, überschreibendem `files.write`/`move`/`copy`, `files.extract`, `workload.delete purgeData`, `database.delete` selbst einen geschützten Schnappschuss an (`Spec.Protect`; scheitert er, läuft die Operation nicht); `snapshot.restore` mit geschütztem Pre-Restore; `expiresAt` (7 Tage, `--protected-snapshot-grace`, ≥ 24 h), Löschen nur mit zweiter Signatur, stündliche Bereinigung durch nexusd mit Ereignis | `2c6df17` | `api/protect_test.go`, `incus/protect_test.go` | behoben (VM-Abnahme T-03). **Teilweise offen:** zeitgesteuerte Schnappschüsse unabhängig von Operationen und Ratenlimit für überschreibende Dateioperationen/`cell.stop` (nicht in ADR-0017 Nr. 2) sowie ein Kontingent je Zelle (Platzbedarf, Platzalarm im Betrieb) |
| B-04 Zweitsignatur nicht unabhängig | `--login-origin` (bei `--backend incus` Pflicht); `nexusd approver add` und die Prüfung lehnen Genehmiger/Assertions ab, deren Herkunft gleich der Anmelde-Herkunft ist oder deren `rpId` zum Host der Anmeldung gleich oder in Eltern-/Kind-Beziehung steht; `crossOrigin` abgelehnt | `a157170` | `api/approval_test.go` (`TestApproverMustNotShareTheLoginOrigin`) | **teilweise:** nexusd erzwingt die Trennung (T-04 lokal), aber die eigene Genehmigungsseite (andere Herkunft, zeigt Aktion/Ziel selbst) ist Stufe B; solange die Control Plane Genehmiger-Challenges über die Anmelde-`rpId` vermittelt, lehnt ein `prod`-nexusd diese Genehmigungen ab |
| B-05 Genehmigung nicht an den Node gebunden | Challenge = `SHA-256(op "\n" nodeId "\n" target "\n" nonce "\n" notAfter)`; `node.info` liefert `nodeId`; Control Plane (`Approvals`) fragt sie live beim Node des Ziels ab (`approval.node_unknown`, 409, wenn er sie nicht nennt) | `a157170`, `0edfca6` | `api/approval_test.go` (`TestApprovalIsBoundToTheNode`), `ApprovalChallengeTest`, `RealNexusdTest` | behoben für die Zweitsignatur (VM/Mehr-Node: T-05 ist als Go-Test erledigt). **Offen (Stufe B, B-16):** Auftragssignatur mit `X-Nexus-Node` |
| B-06 private Ziele in `cell.egress.set` | Ablehnung (`egress.invalid`) aller Einträge, die private, Loopback-, Link-Local-, CGNAT-, Multicast-, reservierte und Wildcard-Bereiche (IPv4 und IPv6) schneiden; Port 25 und Bereiche mit 25 unverändert `egress.port25_forbidden`; beim Erzeugen der Regeln zusätzlich Filter für gespeicherte Altwerte und aufgelöste Namen | `50b8212` | `ops/egress_test.go`, `incus/incus_test.go` | behoben (VM-Abnahme T-06 mit „Name mit privater Auflösung“). Nicht umgesetzt: Ausnahmeweg über Node-Konfiguration |
| B-07 gestoppte Zellen kehren zurück | `boot.autostart=false` bei `cell.stop`/`cell.delete`, `true` bei `cell.start`; `cell.undelete` stellt den Zustand wieder her | `ae0ee9a` | `incus/hardening_test.go` | behoben (VM-Abnahme T-07). NIC-Entfernung bei `cell.delete` nicht umgesetzt (Autostart genügt für den Befund) |
| B-08 / B-17 `APP_SECRET` | `AppSecretGuard` (Kernel-Boot): in `prod` Abbruch bei Dev-/Test-Wert, Platzhaltern, < 32 Zeichen, < 10 verschiedenen Zeichen; `dev`/`test` unverändert; README und Handbuch beschreiben das Setzen; Doku zum eigenen Signierschlüsselpaar außerhalb des Repos | `2f60af4`, Doku in `e9bd60d`/`aba9de1` | `AppSecretGuardTest` (inkl. echter `prod`-Start) | B-08 behoben (VM-Abnahme T-08: Reauth-Token mit Standardwert schlägt fehl). **B-17 teilweise:** Schlüssel außerhalb des Repos nur dokumentiert (T-21 ist Handarbeit auf der VM); eigener Systembenutzer der Control Plane und eigener Schlüssel für Secrets (statt `APP_SECRET`) offen |
| B-10 Zellen erreichen Host-SSH/Edge | `--allow-tcp`, SSH und Gateway-Port nur noch `iifname != "nexusbr0"`; die Bruecke darf nur DHCP/DNS; Edge: erste Route `nexus-deny-cells` (403 für das Zellennetz) bei `platform.cell.ensure` und jedem `route.set` | `e9bd60d`, `2a6c4a8` | `incus/edge_test.go` (Host-Regel nur per Skript-Simulation geprüft) | behoben (VM-Abnahme T-10: nc auf 22 und 5173, `curl -H Host:` an die Edge) |
| B-13 Cloudflare-Quelle | `/etc/apt/preferences.d/cloudflare` (Priorität −1 für alles außer `cloudflared`), optional `--cloudflared-version`, Fingerabdruck wird bei **jedem** Lauf geprüft | `e9bd60d` | nur Trockenlauf-Simulation | behoben (VM-Abnahme T-13). **Mensch:** Fingerabdruck `CLOUDFLARE_KEY_FPR` gegen die Cloudflare-Dokumentation prüfen (weiterhin offen, nicht automatisierbar) |
| B-21 Schlüsseldatei nicht schreibbar | `trusted-keys.pem` liegt in `/var/lib/opennexus/nexusd/` (beschreibbar), `approvers.json` bleibt unter `/etc/opennexus` (nexusd nur Leser); ein zweiter Setup-Lauf ersetzt die Datei nicht (`--replace-trust-key`); Migration der alten Datei | `e9bd60d` | nur Trockenlauf-Simulation | behoben (VM-Abnahme T-19) |
| B-25 `--dev-redeploy` | verweigert bei `/var/lib/opennexus/real-data` oder `/etc/opennexus/production` (vor jeder Änderung), roter Hinweis, Bestätigungssatz am Terminal; ein Lauf ohne die Option entfernt Skript und sudoers-Eintrag | `e9bd60d` | nur Trockenlauf-Simulation | behoben (VM-Abnahme T-25). Bleibt opt-in; „kein `--dev-redeploy` mit echten Daten“ bleibt eine Auflage an den Menschen (die Markerdatei muss gesetzt werden); `node.baseline`-Prüfung auf die sudoers-Datei noch offen (B-22) |
| B-18 Speicher (nur der Cache-Teil) | geprüft: der Cache war bereits nach Anzahl begrenzt (4096, `TestReplayCacheBounded`); neu: Antworten lesender Operationen über 256 KiB (`files.read`) werden nicht gemerkt (sonst bis 20 GiB) | `aba9de1` | `api/bigcache_test.go` | teilweise: globaler Lock, Zeitgrenzen, Verbindungsgrenze, `MemoryMax`, TCP-Listener aus bleiben Stufe B |
| B-19 defekter Zustand der Zweitsignatur | fehlende Datei = leer; unlesbare oder defekte Datei = `backend.error`, Ereignis `critical`, Datei wird nicht überschrieben | `a157170` | `api/approval_test.go` (`TestCorruptApprovalStateFailsClosed`) | behoben (T-22 als Go-Test erledigt) |
| B-20 Operation ohne Ereignis | ändernde Operationen werden abgelehnt, solange das Protokoll nicht beschreibbar oder fast voll ist (< 4 MiB); schlägt das Schreiben danach fehl, Antwort `backend.error` statt Erfolg | `fddbfe7` | `api/norecord_test.go` | **teilweise:** kein Absichtseintrag **vor** der Operation (Vorabprüfung statt Eintrag), Kopf der Kette nicht signiert (VM-Abnahme T-18 mit vollem tmpfs) |

Nicht in Stufe A, unverändert offen: B-09, B-11, B-12, B-14, B-15, B-16, B-22, B-23, B-24, B-26 (Stufe B/C) — **Stand Stufe B: siehe Abschnitt 8a.**

Vertragsänderungen in `contracts/nexusd-ops.md`: Challenge mit `nodeId`, `NodeInfo.nodeId`, Genehmiger getrennt von der Anmeldung, Zustand der Zweitsignatur, `Snapshot.protected`/`expiresAt` und Abschnitt „Geschützte Schnappschüsse“, verbotene Zielbereiche in `cell.egress.set`, sichere Firewall-Kette (Dienst, Grundsperre, NIC-Filter, Autostart, Edge-Sperre), Ereignisprotokoll muss beschreibbar sein.

### Tests, die auf der VM laufen müssen (Wegwerf-Daten)

Pflicht vor der erneuten Vorlage „echte Daten“ (Bedingung in Abschnitt 7): **T-01, T-01b, T-02, T-03, T-06, T-07, T-08, T-10, T-13, T-19, T-25**. Zusätzlich, weil Stufe A sie berührt: **T-18** (volles Zustandsverzeichnis), **T-21** (Schlüsselablage außerhalb des Repos), und die Regressionsprüfung „Port 25 aus Projektzelle gesperrt“.

Als Go-Test bereits lokal bestanden (VM nur zur Bestätigung): T-04 (Anmelde-Herkunft abgelehnt), T-05 (Genehmigung auf zweitem Node), T-22 (defekter Zustand).

Zusätzliche Abnahmepunkte der neuen Mechanik (Incus/systemd/nft-Verhalten ist hergeleitet, nicht gemessen):

1. `systemctl list-dependencies incus.service` zeigt `opennexus-cell-firewall.service`; `chmod 000 /var/lib/opennexus/nexusd/nft-opennexus.nft`, Neustart: Incus und Zellen starten **nicht**; Datei zurück: alles startet, `nft list table inet opennexus` zeigt die Regeln. `systemctl reload opennexus-cell-firewall` lädt neu, ohne Incus zu stoppen.
2. Zellen-NIC: `incus config device show <zelle>` zeigt die drei `security.*_filtering`-Werte; `ip addr add` einer fremden Adresse in der Zelle bleibt wirkungslos (T-02). Prüfen, ob Incus `security.ipv6_filtering` auf einer Brücke mit `ipv6.address=none` akzeptiert.
3. `boot.autostart` einer gestoppten Zelle ist `false` und bleibt es nach `systemctl restart incus` (T-07).
4. `PUT .../routes/0` am echten Caddy-Admin-Endpunkt fügt die Route `nexus-deny-cells` als erste Route ein (Caddy-Verhalten aus der Dokumentation, hier nur gegen einen Mock geprüft); eine Anfrage mit Quelle aus dem Zellennetz erhält 403, der Tunnelverkehr (Proxy-Gerät, Quelle `127.0.0.1` in der Zelle) funktioniert weiter.
5. Geschützter Schnappschuss auf echtem Incus: `files.delete` gegen eine Zelle legt `auto:files.delete` an; `snapshot.restore` stellt die Dateien wieder her; die Bereinigung entfernt ihn erst nach Ablauf (z. B. mit `--protected-snapshot-grace 24h` und angepasster Uhr/Konfiguration prüfen).
6. `host.nft` geladen: aus einer Zelle `nc -vz 10.77.0.1 22` und `nc -vz 10.77.0.1 5173` abgelehnt, DHCP und DNS funktionieren weiter.
7. `apt-cache policy` für ein Fremdpaket mit Herkunft `pkg.cloudflare.com` zeigt −1 (T-13); `host-setup.sh` ein zweites Mal ohne `--trust-key`-Änderung lässt `trusted-keys.pem` unberührt.

---

## 8a. Behebungsstand (Stufe B)

Stand nach der Umsetzung von Stufe B (Prüfpunkt 1, Tor vor R1 in [Version 1.2](../../versions/1.2.md)). **Auch hier gilt: alles ist lokal getestet (Go-Tests gegen Fake- und Incus-Mock, `node --test` für die Freigabeseite, PHPUnit, `bash -n`); nichts lief auf einem echten Host, mit einem echten Browser-Passkey oder gegen echtes Incus/nftables/systemd.** „behoben“ heißt: Code, Vertrag und Test vorhanden; die Abnahme auf der VM steht aus (Liste unten). Die Commits stehen auf dem Zweig des Arbeitsbaums (`5ba56ec` nexusd, `7e63de3` Control Plane, Vertrag, Skripte, Doku).

| Befund | Umsetzung | Commit | Test (lokal) | Status |
|---|---|---|---|---|
| B-04 (Rest) Mensch sieht nicht, was er signiert | nexusd liefert eine eigene Freigabeseite (`internal/approvepage`, `--approval-listen`, `--approval-origin`, optional `--approval-tls-cert/-key`) auf **eigener Herkunft/rpId**: `GET /approve`, `/approve/info` (Node-Kennung, rpId, Genehmiger dieser Herkunft **von nexusd selbst**), kein `POST`, strenge CSP. Die Anfrage steht im URL-Fragment; die Seite zeigt Aktion, Ziel, Server, Ablauf, lehnt Abgelaufenes/Unvollständiges/zu Langes ab, berechnet die Challenge selbst, führt `credentials.get` aus (UV) und gibt den `approval`-Umschlag aus; `#register` erzeugt Genehmiger-Passkeys und den Befehl `nexusd approver add`. nexusd startet nicht, wenn die Herkunft der Anmelde-Herkunft gleicht oder verwandt ist. Die Control Plane liefert den Link (`ApprovalChallenge.approvalUrl`, `NEXUSD_APPROVAL_URL`) und reicht den Umschlag (`ApprovalAssertion.envelope`) unverändert weiter; sie prüft nur, dass er zu ihrer Challenge gehört. | `5ba56ec`, `7e63de3` | `approvepage/approvepage_test.go`, `vector_test.go`, `app.test.mjs` (gleiche Challenge wie Go), `ApprovalChallengeTest` | **behoben** (VM-Abnahme T-04 mit echtem Browser/Passkey, T-27). Restrisiko: ein übernommener **Host** oder ein Anbieter-Konto, über das die Seite ausgeliefert wird, kann die Seite verändern (kein Hardware-Anzeigegerät; Alternative (b) CLI/zweites Gerät nicht gebaut) |
| B-05/B-16 Auftragssignatur nicht an den Node gebunden | `X-Nexus-Node` ist Teil der signierten Anfrage (`…\nnode:<id>\n<Body>`); falscher Node → `auth.node_mismatch` (401); beim incus-Backend Pflicht (außer `node.info` und mit Bindung für `/v1/events`); der PHP-Client lernt die Kennung per `node.info`, bindet jede weitere Anfrage und lernt bei `auth.node_mismatch` einmal neu | `5ba56ec`, `7e63de3` | `api/stufeb_test.go` (`TestRequestIsBoundToTheNode`, `TestNodeBindingRequired`), `NexusdClientTest` | behoben (VM/Mehr-Node: T-28) |
| B-16 Wiederholung nach Neustart | Zeitstempel vor der Sekunde des Starts werden abgelehnt (`auth.stale_timestamp`): ein vor dem Neustart mitgeschnittener Auftrag ist nach dem Neustart wertlos, obwohl der Speicher leer ist; zusätzlich Node-Bindung (oben). Statt `requestId`s zu persistieren (Alternative des Berichts) | `5ba56ec` | `TestNoReplayAcrossRestart` | behoben (T-16). Folge: ein Client mit nachgehender Uhr bekommt in der ersten Sekunde `auth.stale_timestamp` und wiederholt |
| B-09 Zurückgesetztes Node-Protokoll | `AuditIngest`: `events.after_invalid`, `lastSeq` kleiner als der Cursor oder anderer Kopf bei gleicher Länge → `audit.chain_broken` mit Grund `rollback`; nach 10 Runden ohne Antwort einmalig `audit.chain_broken` mit Grund `unreachable` | `7e63de3` | `AuditChainTest` (3 neue Tests) | behoben (T-09). Offen: Bedienung zum bewussten Zurücksetzen des Cursors (Neuaufsetzen eines Nodes) |
| B-11 Impersonation: Kunde als Akteur | `Actor::current()` liefert in einer handelnden Support-Sitzung `support:<Operator>;obo=<Kunde>`; `JobQueue` merkt es am Job (`jobs.nexusd_actor`, Migration `Version20261208000000`), `RunJobHandler` führt den Job mit diesem Akteur (und sonst mit dem Initiator) aus | `7e63de3` | `ImpersonationTest::testAnActingSessionIsSupportOnBehalfOfTheCustomerTowardsNexusd` | behoben (T-11 gegen echtes nexusd). **Änderung:** Jobs im Worker handeln jetzt als `user:<id>` statt `system:control-plane` |
| B-12 cloudflared als Eingang | `host.nft`: `chain output` mit Regeln für `meta skuid "cloudflared"` (Loopback nur 18000–18999, 20241, DNS; private Netze, Link-Local, CGNAT, Loopback sonst gesperrt); `ingress.tunnel.set` akzeptiert nur Ursprungsports 18000–18999; `--no-nexusd-tcp` (kein TCP-Listener); Benutzer `cloudflared` wird vor der Firewall angelegt | `5ba56ec`, `7e63de3` | `ops/stufeb_test.go` (Portbereich), `bash -n`; die nft-Regeln sind **nicht** gegen nft geprüft | **teilweise:** Regel und Option vorhanden, Wirkung ungemessen (T-12). Umzug von cloudflared in `p-edge` nicht gebaut; TCP-Listener bleibt Standard (Entscheidung 3) |
| B-14 Prozess-/I/O-Grenzen | `limits.processes=2048` (nur Container) und `limits.disk.priority=3` je Zelle, ältere Zellen werden beim Start nachgerüstet, Betreiberwerte bleiben | `5ba56ec` | `incus/stufeb_test.go` | behoben (Lasttest T-14 offen) |
| B-15 Image-Pin | erneuter Abruf mit anderem Fingerabdruck als gepinnt wird abgelehnt (statt den Pin zu überschreiben); `--image-fingerprint` im Setup (`--image-fingerprint`), `node.baseline` `image.verified` rot ohne erwarteten Fingerabdruck | `5ba56ec`, `7e63de3` | `incus/stufeb_test.go`, `quarantine_test.go` | **teilweise:** Fingerabdruck bleibt optional (Entscheidung 4); eigenes signiertes Image nicht gebaut (T-15) |
| B-22 Vorfallreaktion | `cell.quarantine` (nft-Sperre beider Richtungen vor `established`, Einfrieren, Beweis-Schnappschuss ohne Ablauf, kein Autostart, `cell.quarantined` für start/stop/delete/files/workload; idempotent), `cell.release` ohne Ersatzzelle, `node.baseline` (`egress.default_deny`, `management.isolated`, `ports.expected`, `image.verified`, `dev.no_redeploy`) | `5ba56ec` | `incus/quarantine_test.go` | **teilweise:** `evidence.memory`, `cell.release` mit Ersatzzelle, Wartungsseite der Routen, `cell.compare`/`cell.clone`/`node.isolate`/`node.release`, restliche Baseline-Kennungen nicht gebaut (T-20) |
| B-25 (Rest) `node.baseline` prüft die sudoers-Datei | Prüfung `dev.no_redeploy` | `5ba56ec` | `TestNodeBaseline` | behoben (T-25) |
| B-23 Dateimanager | Sperrliste gilt auch für den **aufgelösten** Pfad; Vertrag an den Stand angepasst (Auflösen und Öffnen sind nicht atomar, die Zelle ist die Grenze, Fehlerfall bleibt in der Zelle) | `5ba56ec`, `7e63de3` | `incus/stufeb_files_test.go` | **teilweise:** kein fester Helfer mit `openat2(RESOLVE_BENEATH)`, Archiv-Wettlauf bleibt (Entscheidung 6; T-23) |
| B-24 Zugangsdaten im Journal | `ops.Scrub` entfernt URL-Zugangsdaten, `Authorization`/`Bearer`, `token=`/`password=` und bekannte Token-Formen aus Fehlertexten, bevor nexusd sie in `tail()` einbaut oder loggt | `5ba56ec` | `ops/stufeb_test.go`, `incus/stufeb_files_test.go` | **teilweise:** `source.git` darf weiterhin `user:token@` tragen (Entscheidung 5; T-24) |
| B-26 Kleinere Härtungen | Tunnel-Port 18000–18999; `security.guestapi=false`; Unit: `ProtectKernelTunables`, `RestrictNamespaces`, `RestrictRealtime`, `RestrictSUIDSGID`, `SystemCallArchitectures=native`; Vertrag nennt die tatsächlichen Pfade und `systemctl`; `writeToken` war bereits sicher (`fsutil.WriteAtomicOwned`: exklusive Temp-Datei, `Chown` am Dateideskriptor); `crossOrigin` bereits in Stufe A | `5ba56ec`, `7e63de3` | `ops/stufeb_test.go`, `incus/stufeb_test.go`, `bash -n` | **teilweise:** `CapabilityBoundingSet`/`SystemCallFilter` nicht gesetzt (ohne VM-Test nicht blind); stilles Verwerfen nicht auflösbarer `allow`-Namen unverändert |

Weiterhin offen und **nicht Teil dieser Stufe-B-Vorgabe:** B-18 (globaler Lock, Zeitgrenzen, Verbindungsgrenze, `MemoryMax`), B-20 (Absichtseintrag vor der Operation), B-17 (eigener Systembenutzer der Control Plane), B-03 (zeitgesteuerte Schnappschüsse, Kontingent).

Vertragsänderungen: `contracts/nexusd-ops.md` (`X-Nexus-Node`, Zeitstempel nicht vor dem Start, `auth.node_mismatch`, Freigabeseite, Quarantäne/Baseline im incus-Backend, `dev.no_redeploy`, Tunnel-Portbereich, Dateimanager-Einsperrung, Grenzen je Zelle, tatsächliche Pfade), `contracts/openapi.yaml` (`ApprovalChallenge.approvalUrl`, `ApprovalAssertion.envelope`, `ApprovalEnvelope`; additiv), `contracts/events.md`/`audit-events.md` (Gründe `rollback`, `unreachable`).

### Tests, die zusätzlich auf der VM laufen müssen (Stufe B, Wegwerf-Daten)

Zu den Pflichttests aus Stufe A kommen: **T-04** (mit der Freigabeseite: echter Browser, echter Passkey; Anmelde-Passkey wird abgelehnt; Seite zeigt den Server von nexusd), **T-16** (mitgeschnittenen Auftrag nach `systemctl restart nexusd` erneut senden), **T-12** (als Benutzer `cloudflared`: `curl 127.0.0.1:7710`, `curl 10.77.0.10`, `curl 169.254.169.254`; Ursprung 18080 muss gehen), **T-20** (`cell.quarantine` gegen eine laufende Zelle: `incus list` zeigt `FROZEN`, kein Paket rein/raus, Beweis-Schnappschuss vorhanden; `cell.release`), **T-25** und `node.baseline` (jede Prüfung einmal rot und grün provozieren; das Format von `nft list table inet opennexus` und `/proc/net/tcp` ist hergeleitet, nicht gemessen), **T-14** (Fork-Bombe), **T-15** (Image löschen, anderes unter dem Alias anbieten), **T-23** (Symlink-Wettlauf), **T-24** (`journalctl -u nexusd | grep geheim`), **T-09** (`events.log` kürzen), **T-11** (handelnde Support-Sitzung, Ereignis im Node lesen). Neu: **T-27** Freigabeseite Ende zu Ende (`#register`, `nexusd approver add`, `cell.purge` mit dem Umschlag; falscher Server/falsches Ziel im Link → Seite zeigt es, Signatur gilt nur dafür), **T-28** Knotenbindung mit zwei echten Nodes (mitgeschnittene Anfrage an den anderen Node → `auth.node_mismatch`), **T-29** `systemctl status nexusd` mit den neuen Unit-Optionen (läuft, `nft`/Incus/`systemctl` weiter erreichbar) und `limits.disk.priority`/`limits.processes`/`security.guestapi` werden von Incus akzeptiert (Container wie VM).

### Entscheidungen für den Menschen (aus Stufe B)

1. **Auslieferung der Freigabeseite:** eigener Hostname, TLS direkt in nexusd (`--approval-tls-cert/-key`) oder hinter einem Terminator, den du betreibst; **nicht** über das Cloudflare-Konto. Ohne Seite ist die zweite Signatur auf einem `prod`-nexusd nicht erreichbar (Anmelde-Passkeys werden abgelehnt) — das ist gewollt. Hardware-Schlüssel empfohlen. Freigabe über CLI/zweites Gerät (Alternative (b)) ist nicht gebaut.
2. **Wer prüft den ersten Genehmiger-Schlüssel** (Entscheidung 10 aus Abschnitt 6): `#register` gibt den Schlüssel aus, `nexusd approver add` trägt ihn lokal ein; die Gegenprüfung (zweiter Mensch, Fingerabdruck) bleibt ein Betriebsablauf.
3. **TCP-Listener von nexusd:** bleibt Standard (Dev-Stack nutzt ihn); `--no-nexusd-tcp` schaltet ihn ab. Empfehlung: für den Echtbetrieb abschalten und `NEXUSD_URL=unix:///run/nexusd/nexusd.sock` nutzen.
4. **`--image-fingerprint` verpflichtend machen?** Sicherer Standard wäre ja; bleibt optional, weil der Fingerabdruck bewusst ermittelt werden muss. `node.baseline` ist bis dahin rot für `image.verified`.
5. **`source.git` mit Zugangsdaten in der URL** weiter erlauben (Folge: nur Schwärzung) oder ablehnen und Zugangsdaten über einen Credential-Helfer in der Zelle geben (Vertragsänderung, bricht bestehende Deploy-Tokens). **Entschieden (2026-12-13, [ADR-0031](../../decisions/adr-0031-private-git-repos.md)): abgelehnt.** Zugangsdaten in `source.git` sind verboten (Control Plane `422 git.url_credentials`, nexusd `args.invalid`); private Repositories nutzen einen serverseitigen Deploy-Key. Bestehende Services mit Zugangsdaten in der URL werden nicht mehr bereitgestellt (kein stilles Entfernen), die URL wird nie im Klartext ausgegeben.
6. **Dateimanager:** Restrisiko des nicht atomaren Auflösens akzeptieren (Fehlerfall bleibt in der Zelle) oder festen Helfer mit `openat2(RESOLVE_BENEATH)` bauen (3–5 Tage).
7. **Quarantäne:** nft-Sperre statt NIC-Entfernung; ohne Speicherabbild, ohne Ersatzzelle-Übergabe, ohne Wartungsseite. Akzeptabel für den Start oder Ausbau vor R1?
8. **Unit-Härtung:** `CapabilityBoundingSet`/`SystemCallFilter` erst nach einem Lauf mit `systemd-analyze security` und VM-Test.
9. **Bedienung zum Zurücksetzen des Audit-Cursors** eines bewusst neu aufgesetzten Nodes (auditierte Handlung) fehlt.
10. **Jobs handeln jetzt als Initiator** (`user:<id>`), nicht mehr als `system:control-plane`: im Node-Protokoll sichtbar; gewollt laut Klassenkommentar, aber eine Verhaltensänderung.
11. **B-16:** Ablehnung von Zeitstempeln vor dem Start statt persistierter `requestId`s; Preis: Uhr-Abweichung des Clients nach hinten wird in der ersten Sekunde nach dem Start sichtbar.
12. **`RequireNodeBinding`** nur für das incus-Backend; Fake-Backends und ältere Clients bleiben unverändert erreichbar (Entwicklungsstack).
