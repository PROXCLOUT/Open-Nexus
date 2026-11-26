# DNS

Quelle: Gesamtkonzept Kapitel 7.2.

- **PowerDNS** autoritativ, DNSSEC standardmäßig an
- Adapter für externe Anbieter (Cloudflare, Hetzner DNS, …) — viele Kunden ziehen Domains nicht um
- Schutzregeln: kritische Mail- und Verifizierungs-Einträge nicht versehentlich löschbar
- Kundensicht: „Domain verbinden“ mit Anbieter-Erkennung und Schritt-für-Schritt-Anleitung
- Sekundäre DNS-Server an zweitem Standort ab erster Installation empfohlen (Kapitel 14)

## Cloudflare und Vorlagen (ADR-0025)

Cloudflare ist ein zweiter Anbieter hinter derselben Schnittstelle (`ExternalDns`); Zonen werden per Zonen-ID geführt, Einträge einzeln per ID geschrieben, fremde Einträge nie gelöscht. Abgleich, Vorlagen, Tunnel und Mail-DNS: [docs/handbuch/admin/dns-cloudflare.md](../handbuch/admin/dns-cloudflare.md), Entscheidungen: [ADR-0025](../decisions/adr-0025-dns-management-cloudflare.md).

## Wie `p-dns` funktioniert (Version 1.2, Q8)

Vertrag: [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md), Abschnitt „DNS (PowerDNS in `p-dns`)“. Umsetzung: `components/nexusd/internal/backend/incus/dns.go` und `dnsclient.go`, Prüfregeln in `internal/ops/dns.go` (einmal, gemeinsam für das Fake-Backend und Incus), Fake in `internal/backend/fake/dns.go`.

**Zelle.** `platform.cell.ensure {role: "dns"}` legt `p-dns` an (feste Adresse `.3` der Zellenbrücke, z. B. `10.77.0.3`), installiert in der Zelle `pdns-server` und `pdns-backend-lmdb` aus dem Debian-Archiv des gepinnten Basis-Images und schreibt `/etc/powerdns/pdns.conf` aus einer festen Vorlage (kein freier Text). Backend: **LMDB** (`/var/lib/powerdns/pdns.lmdb`), kein SQL-Schema, kein Datenbankprozess. Ein zweiter Aufruf mit unveränderter Konfiguration ändert nichts und startet nichts neu; eine geänderte Konfiguration wird geschrieben und PowerDNS neu gestartet (`restarted: true`). Der Gesundheitszustand in `platform.cell.status` kommt aus einer Abfrage der PowerDNS-API.

**API-Schlüssel.** 32 Zufallsbytes (hex), erzeugt von nexusd beim ersten Bedarf. Er liegt nur in `<NodeDir>/dns/api-key` (0600) und in der `pdns.conf` der Zelle (0600, root). Er steht in keiner Antwort, keinem Ereignis, keinem Log und keiner Fehlermeldung (Test: `TestDNSNeverLeaksTheKey`).

**API-Bindung.** `webserver-address` ist die Zellenadresse, `webserver-allow-from` nur die Brücken-Adresse des Hosts (`/32`, dort läuft nexusd). Projektzellen erreichen die API daher nicht, selbst wenn sie die Zellenadresse kennen. nexusd spricht mit einem kleinen HTTP-Client (10 s Zeitlimit, keine Weiterleitungen, kein Proxy, Antwortgröße begrenzt), nie über eine Shell oder `pdnsutil`.

**Operationen.**

| Operation | PowerDNS-API |
|---|---|
| `dns.zone.set` | `GET/POST/PUT /zones`, `PATCH` (SOA, Apex-NS nur wenn abweichend), `PUT /zones/<z>/metadata/…`, DNSSEC über `cryptokeys` |
| `dns.zone.delete` | `DELETE /zones/<z>` |
| `dns.zone.status` | `GET /zones` oder `GET /zones/<z>` |
| `dns.record.set` | `PATCH /zones/<z>` mit `changetype: REPLACE` je RRset (ersetzt den ganzen RRset) |
| `dns.record.delete` | `PATCH /zones/<z>` mit `changetype: DELETE` |
| `dns.secondary.set` | `POST/PUT /tsigkeys`, danach Metadaten aller Primärzonen |

- **Idempotent:** Unveränderte Aufrufe schreiben nichts und ändern die Seriennummer nicht (nexusd vergleicht vorher mit dem Ist-Zustand). Löschen eines nicht vorhandenen RRsets ist kein Fehler; eine unbekannte Zone ist `dns.zone_not_found`.
- **Streng:** Namen, IPs, MX/SRV/CAA-Felder und TXT-Teile (≤ 255 Byte, nur in Anführungszeichen) prüft `internal/ops/dns.go` vor jedem Kontakt zu PowerDNS; Fehler `dns.record_invalid` nennen den Index des RRsets (`params.rrset`). Konflikte, die nur PowerDNS kennt (z. B. CNAME neben anderen Daten), kommen als HTTP 422 zurück und werden zu `dns.record_invalid`. SOA und Apex-NS sind nicht löschbar.
- **DNSSEC:** `dnssec: true` legt einen CSK (ECDSA P-256, Algorithmus 13) an, falls kein aktiver Schlüssel existiert, und liefert die DS-Einträge (Digest-Typ 2 und 4, kein SHA-1) im Ergebnis. `dnssec: false` entfernt die Schlüssel. Der Betreiber trägt das DS beim Registrar ein; das tut weder nexusd noch die Control Plane.
- **NOTIFY und AXFR:** Primärzonen mit `notify`-Zielen (oder sobald `dns.secondary.set` gesetzt wurde) sind PowerDNS-Zonen vom Typ `Master`; nexusd sendet nach Änderungen ein NOTIFY. Zonenübertragung gibt es nur, wenn `dns.secondary.set` gesetzt wurde: Zonenmetadaten `TSIG-ALLOW-AXFR` (Schlüssel) und `ALLOW-AXFR-FROM` (die CIDRs); `ALSO-NOTIFY` enthält die Ziele der Zone und des Nodes. Sekundärzonen (`kind: secondary`) ziehen per AXFR von `masters` mit dem Schlüssel (`AXFR-MASTER-TSIG`); Einträge in ihnen sind `dns.record_invalid`. Das TSIG-Geheimnis steht nur in PowerDNS, nicht im nexusd-Zustand. Ein Schlüsselwechsel ersetzt den Schlüssel gleichen Namens in einem Aufruf; ein neuer Name lässt den alten Schlüssel stehen (Aufräumen später).
- **Zonenexport/-import** gehört nicht zum Vertrag (`dns.*` kennt nur die sechs Operationen oben); der Export einer Zone läuft über die Control Plane (BIND-Datei, `BindFile.php`) und `dns.record.set`.

## Port 53 und Host

`platform.cell.ensure` leitet **keinen** Port weiter. Die Weiterleitung `53/tcp+udp` Host → `p-dns` ist `node.ports.set {forwards:[{role:"dns", proto, hostPort:53, cellPort:53}]}` und nur auf einem Node sinnvoll, der die Nameserver-Adresse trägt (Vertrag). `node.ports.set` ist auf Incus umgesetzt (Q21, Mock-getestet, **auf echtem Host ungetestet**): nexusd legt eine DNAT-Regel in der eigenen Tabelle `inet opennexus_ports` an, nicht ein Proxy-Gerät, und braucht keine Annahmeregel in der Host-Tabelle (Einzelheiten im Vertrag, „Umsetzung auf Incus“); „address in use“ durch den dnsmasq der Brücke kommt so nicht vor. Von Hand (Rückfall, Incus-Proxy-Gerät, **mit** der öffentlichen Adresse, nicht `0.0.0.0`: der dnsmasq der Zellenbrücke belegt `10.77.0.1:53`, ein Proxy auf `0.0.0.0:53` scheitert an „address in use“):

```
incus config device add p-dns dns-udp proxy listen=udp:<NS-Adresse>:53 connect=udp:10.77.0.3:53 bind=host
incus config device add p-dns dns-tcp proxy listen=tcp:<NS-Adresse>:53 connect=tcp:10.77.0.3:53 bind=host
```

Was `scripts/host-setup.sh` dafür öffnet (nur für den manuellen Proxy-Rückfall; `node.ports.set` braucht es nicht): nur mit **`--public-dns`** (Standard aus) kommt in die Tabelle `inet opennexus_host` die Regel „von nicht-Brücken-Schnittstellen `tcp`/`udp` Port 53 annehmen“. Ohne die Option bleibt der Host für 53 von außen zu. Weitere Voraussetzungen: kein anderer Dienst auf `<NS-Adresse>:53` (der Stub von `systemd-resolved` hört nur auf `127.0.0.53`, das stört nicht); die Zellen-Ausgangsregeln erlauben `p-dns` DNS und die Replikation zu den Sekundären (WireGuard) – NOTIFY/AXFR zu Sekundären ist Ausgang der Zelle und muss in den Ausgangsregeln der Plattformzelle freigegeben sein (siehe „Offen“).

## Delegation und Glue-Einträge

Damit `p-dns` für `beispiel.de` antwortet, muss die Zone beim Registrar auf die eigenen Nameserver zeigen:

1. Nameserver benennen, z. B. `ns1.hoster.example` (Node mit `p-dns`) und `ns2.hoster.example` (Sekundär an zweitem Standort). Die Control Plane vergibt sie als `nameservers` an `dns.zone.set` (Vorgabe `ns1.<Basisdomain>`, `ns2.<Basisdomain>`).
2. **Liegen die Nameserver unterhalb der delegierten Domain** (`ns1.beispiel.de` für `beispiel.de`), braucht der Registrar **Glue-Einträge** (A/AAAA der Nameserver in der übergeordneten Zone), sonst entsteht ein Zirkelbezug. Liegen sie in einer anderen Domain (`ns1.hoster.example`), genügt der NS-Eintrag beim Registrar; die A/AAAA-Einträge von `ns1`/`ns2` gehören dann in die Zone von `hoster.example`.
3. Beim Registrar die NS-Einträge ersetzen; erst danach ist `p-dns` maßgeblich. Mit DNSSEC zusätzlich die DS-Einträge aus dem Ergebnis von `dns.zone.set` eintragen – **zuerst** DS, nachdem die Zone signiert antwortet; beim Rückbau **zuerst** DS entfernen, dann `dnssec: false`.
4. Prüfen: `dig +norec @<NS-Adresse> beispiel.de SOA`, `dig +dnssec …`, `dig NS beispiel.de` über einen öffentlichen Resolver.

## Getestet und nicht getestet

Getestet (Go, `make test` in `components/nexusd`): Prüfregeln mit Zufallssaaten (Fuzz-Ziele für alle sechs Operationen), Fake-Backend, und die Incus-Umsetzung gegen einen **httptest-PowerDNS-Mock** (Form der API nach der PowerDNS-Dokumentation: `/api/v1/servers/localhost/zones`, `PATCH` mit `changetype REPLACE|DELETE`, `metadata`, `cryptokeys`, `tsigkeys`, `X-API-Key`) und den bestehenden Incus-Mock (Paketinstallation, Konfigurationsdatei und deren Modus, kein Neustart bei unverändertem Aufruf).

**Nur auf einem echten Host prüfbar (ungetestet):**

- Dass `pdns-server`/`pdns-backend-lmdb` in der Debian-13-Zelle installiert werden, mit dieser `pdns.conf` starten (jede unbekannte Einstellung verhindert den Start) und auf `10.77.0.3:53` und `:8081` lauschen; die tatsächliche PowerDNS-Version (Debian-Archiv, nicht von uns festgehalten – `version` und `image.digest` aus `platform.cell.ensure` werden nur vermerkt, nicht gegen einen signierten Store-Eintrag geprüft).
- Dass die echte API die benutzten Formen so annimmt wie der Mock: Anlegen mit `rrsets` und `soa_edit_api`, `PUT dnssec`, `cryptokeys` (CSK-Anlage per `POST`), Ablauf des `PUT /tsigkeys/<name>.`, Zeichenmaskierung in Pfaden, das Format des `ds`-Felds, `edited_serial`.
- DNSSEC End-to-End: DS beim Registrar, Validierung durch einen Resolver, Schlüsselentfernung.
- Zonenübertragung: ob PowerDNS bei gesetztem `TSIG-ALLOW-AXFR` **und** `ALLOW-AXFR-FROM` beides verlangt (Vertrag: TSIG und Adresse) oder eines genügt; NOTIFY/AXFR zu einem echten Sekundär über WireGuard; Ausgangsregeln der Zelle für diese Wege.
- Port 53 von außen (Proxy-Gerät, Host-Firewall, UDP-Antworten mit der richtigen Quelladresse, TCP-Fallback, Antwortgröße mit DNSSEC).
- Daten-Volume: die LMDB liegt (wie die Edge-Konfiguration) im Wurzeldateisystem der Zelle; ein eigenes Volume, das ein Zellen-Update überlebt (Vertrag), ist noch nicht umgesetzt. Ebenso fehlt das „neben der alten Zelle ersetzen und nach Gesundheitsprüfung umschalten“ des Updates.
- Lastverhalten bei sehr großen Zonen (`dns.record.set` liest die Zone zum Vergleich vollständig).

## Offen

- Die zugehörigen Ausgangsregeln für `p-dns` (NOTIFY/AXFR, DNS-01 für `edge.acme.set` mit Anbieter `pdns`).
- Eigenes Daten-Volume und Update-Umschaltung der Zelle.
- `lagSeconds` (PowerDNS liefert keine Zeitpunkte; nexusd merkt sich Benachrichtigung und Seriennummernwechsel nur im Speicher, nach einem Neustart sind sie `null`).
- Entfernen eines nicht mehr benutzten TSIG-Schlüssels nach Namenswechsel.
