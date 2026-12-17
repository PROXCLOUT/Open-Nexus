# ADR-0019: Server-Domains und temporäre Adressen

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-24 |
| Konfidenz | `[Wahrscheinlich]` (Ablauf und Datenmodell stehen, der Lauf mit echtem Cloudflare und echtem Edge ist die Abnahme) |
| Ergänzt / ersetzt teilweise | [ADR-0014](adr-0014-hosting-stack-dev-host.md) (Plattformadresse `<service>.<projekt>.<Basisdomain>`, Tunnel, TLS-Matrix) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml) (Tags `Servers`, `Domains`: `connectServerDomain`, `listNodeServerDomains`, `listServerDomains`, `getServerDomain`, `updateServerDomain`, `disconnectServerDomain`, `checkServerDomain`, `issueTemporaryAddress`, `extendTemporaryAddress`), [events.md](../../contracts/events.md), [audit-events.md](../../contracts/audit-events.md), [i18n.md](../../contracts/i18n.md), [nexusd-ops.md](../../contracts/nexusd-ops.md) (Abschnitt Edge) |

## Kontext

Der Betreiber will an einem Server eine Domain verbinden und daraus **temporäre Adressen** ausstellen, etwa `zufallsname.domain.com`. Bisher bekam jeder Service eine Plattformadresse `<service>.<projekt>.<NEXUS_BASE_DOMAIN>` (eine globale Umgebungsvariable, mehrere Ebenen, z. B. `shop.shop.nexus.localhost`).

Mehrere Ebenen sind das eigentliche Problem: Hinter Cloudflare deckt das Universal-SSL-Zertifikat und ein einzelnes Platzhalter-Zertifikat **nur ein Label** ab (`*.domain.com`, nicht `*.*.domain.com`). Eine Adresse wie `shop.shop.nexus.localhost` bekommt dort kein gültiges TLS und lässt sich nicht öffnen. Die neue Form muss deshalb **einstufig** sein: `<name>.<Server-Domain>`.

## Entscheidung

### 1. Server-Domain

Eine **Server-Domain** gehört einem Node (ein Node kann mehrere haben, eine ist sein **Standard**) und ist keine Kundenressource: Betreiber (`node.manage`) verwalten sie. Eigenschaften: `hostname` (z. B. `apps.example.com` oder `example.com`), DNS-Anbieter (`/dns/providers`, z. B. Cloudflare, oder „manuell“), Zweck `temporary` (Vorrat für temporäre Adressen), `customerSelectable` (Kunden dürfen darauf Adressen ausstellen), Zustand `pending` → `verifying` → `configuring` → `ready` (oder `error`, `disconnecting`).

**Verbinden** ist Plan-und-Bestätigen und ein Job `serverdomain.connect` in drei idempotenten Schritten:

1. **Kontrolle:** mit DNS-Anbieter der funktionierende API-Zugriff (`verify`), sonst („manuell“) ein TXT-Eintrag `_opennexus-challenge.<hostname>` (bis zu 7 Tage; der Abgleich `nexus:reconcile` setzt den Job fort, sobald der Eintrag da ist).
2. **Platzhalter-Eintrag** `*.<hostname>` auf das Ziel des Nodes (`DnsTarget`: A, AAAA oder CNAME, hinter dem Tunnel ein CNAME, bei Cloudflare proxied). Beim Anbieter automatisch (API, oder `dns.record.set` bei eigenem PowerDNS), sonst zeigt die Oberfläche den Eintrag zum Selbstsetzen.
3. **Platzhalter-Zertifikat** `*.<hostname>` per DNS-01 (Edge, `edge.route.set` nur für das Zertifikat, Stand mit `edge.cert.status`). **Ein** Zertifikat für alle temporären Adressen.

Danach `ready`, Ereignis `server_domain.connected`. Die **Gesundheitsprüfung** (`POST /server-domains/{id}/check`, außerdem periodisch im Abgleich) liest, ob der Platzhalter-Eintrag im DNS antwortet (Probe `nexus-probe.<hostname>`) und was der Edge zum Zertifikat meldet; eine bereite Domain mit fehlendem Eintrag oder Zertifikat wird `error` (`server_domain.unhealthy`) und kehrt bei Behebung zu `ready` zurück.

**Trennen** ist Plan-und-Bestätigen (zerstörend): Der Plan nennt, wie viele temporäre Adressen darunter mit entfernt werden; der Job `serverdomain.disconnect` entfernt zuerst die Adressen (Routen), dann Zertifikat und Platzhalter-Eintrag.

Namen unterhalb einer Server-Domain vergibt nur die Plattform: Kunden können dort keine eigene Domain anlegen (`422 domain.reserved`). Server-Domains dürfen sich nicht verschachteln (`409 serverdomain.exists`).

**Eine Ebene unter der Basisdomain (Betreiberentscheidung 2026-12-17):** Die Basisdomain und alles darunter ist für Plattformadressen (`<service>.<projekt>.<Basisdomain>`) und das Panel reserviert (`422 domain.reserved`). Genau **eine** Ausnahme: eine Server-Domain darf **ein** Label unter der Basisdomain liegen (`apps.<basis>`), wenn es nicht der Panel-Host ist, kein Projekt dieses Label als Kurzname hat (`409 serverdomain.slug_in_use`) und keine Adresse auf oder unter dem Namen existiert (`409 serverdomain.namespace_in_use`). Danach lehnen Anlegen und Umbenennen eines Projekts diesen Kurznamen ab (`409 project.slug_reserved`); ein erzeugter Kurzname überspringt ihn. Tiefere Namen (`a.b.<basis>`) bleiben reserviert. Der Grund ist Namensraum-Eigentum: Sonst könnte ein Projekt `apps` Adressen unter dem Namen der Server-Domain bekommen.

### 2. Temporäre Adresse

Eine temporäre Adresse ist eine `Domain` mit `kind: temporary`, `serverDomainId` und optional `expiresAt`. Sie nutzt Routing, Listen, Umbenennung und Edge-Logik der bestehenden Domains.

- **Name der automatischen Adresse:** **ein** Label `<dienst>-<projekt>` (außerhalb der Produktion `<dienst>-<umgebung>-<projekt>`), z. B. `kiwi-meinprojekt.apps.example.com`; so deckt das eine Platzhalter-Zertifikat jede Adresse, und es gibt keine Einzelzertifikate (Certificate-Transparency-Logs würden sonst alle Projekt- und Dienstnamen zeigen, dazu Let's-Encrypt-Limits). Ist der Name vergeben, reserviert oder länger als 63 Zeichen, wird er gekürzt und um die letzten 6 Zeichen der Dienst-ID ergänzt, zuletzt greift der Zufallsname.
- **Name einer vom Kunden ausgestellten Adresse:** Zufallsname `adjektiv-tier-xxxx` (englische Wortlisten, Kleinbuchstaben, ein Label, höchstens 40 Zeichen, `^[a-z][a-z0-9-]*$`, auf Kollision geprüft, nie ein reservierter Name wie `www`, `mail`, `admin`, `panel`, `api`) oder ein **eigenes Label** (3–40 Zeichen, gleiche Regeln, eindeutig).
- **Kein Eigentumsnachweis** (die Platzhalter-Domain ist einmal bestätigt), **kein eigenes Zertifikat** (das Platzhalter-Zertifikat wird wiederverwendet). Die Adresse ist sofort `verified`.
- **Ablauf:** optional (`expiresAt`, Voreinstellungen der Oberfläche 24 Stunden, 7 Tage, 30 Tage; höchstens 365 Tage voraus; Standard kein Ablauf). 24 Stunden vorher Ereignis `domain.temporary_expiring` (Benachrichtigung), danach wird die Route entfernt und die Adresse gelöscht (`domain.temporary_expired`). `POST /domains/{id}/extend` ändert oder löscht den Ablauf.
- **Wer darf ausstellen:** `domain.manage`. Betreiber nutzen jede bereite Server-Domain des Nodes, **Kunden nur freigegebene (`customerSelectable`) Domains des Nodes, auf dem ihre Umgebung läuft** (`422 serverdomain.not_available`).
- **Limit:** neues, **optionales** Limit `maxTemporaryAddresses` (Standard 5, fehlt es im Plan, gilt der Standard; bestehende Pläne bleiben gültig). Gezählt werden nur vom Kunden ausgestellte Adressen, nicht die automatisch vergebenen; sie zählen auch nicht gegen `maxDomains`.
- **In eigene Domain umwandeln:** der bestehende Umbenennen-Ablauf (`renameDomain`) mit Nachweis des neuen Namens; mit dem Umbenennen endet die Leihe (`kind` wird `custom`, kein Ablauf). Die temporäre Adresse als Alias zu behalten ist nicht umgesetzt (die alte Adresse läuft über die 301-Weiterleitung weiter, solange `redirectDays > 0`).

### 3. Plattformadressen neuer Services

Ein neuer Service bekommt automatisch eine temporäre Adresse auf der **Standard-Domain seines Nodes** (die erste bereite, sonst die als Standard markierte), ohne Ablauf und ohne Limitzählung. Gibt es auf dem Node keine bereite Server-Domain, bleibt die alte Plattformadresse `<service>.<projekt>.<Basisdomain>` als **Rückfall** (so auch in der Entwicklung mit `nexus.localhost`).

**Migration:** Bestehende Services behalten ihre alte Plattformadresse unverändert. Wer auf die neue Form wechseln will, stellt eine temporäre Adresse aus (oder benennt die Adresse um); die alte Adresse kann danach entfernt werden. Die Basisdomain `NEXUS_BASE_DOMAIN` bleibt für Panel, Nameserver und den Rückfall bestehen.

### 4. Daten, Ereignisse, Audit

- Tabelle `server_domains`; `domains` erhält `server_domain_id`, `expires_at`, `expiry_notified_at`, `auto_issued` (Migration `Version20261129000000`).
- Ereignisse: `server_domain.connected|disconnected|unhealthy`, `domain.temporary_issued|expiring|expired` ([events.md](../../contracts/events.md)).
- Audit: `server_domain.connect_requested|updated|disconnected`, `domain.temporary_issued|temporary_extended` ([audit-events.md](../../contracts/audit-events.md)); nie ein Anbieter-Token.

### 5. nexusd

**Keine neue Operation.** Platzhalter-Eintrag über die Anbieter-API oder `dns.record.set`, Zertifikat über `edge.route.set` (Wert `service:"-"`, `port:0` = nur Zertifikat), Stand über `edge.cert.status`, Entfernen über `edge.cert.delete`; temporäre Adressen sind gewöhnliche `route.set`/`route.delete`. Voraussetzung im Edge: ein geladenes Platzhalter-Zertifikat bedient jeden passenden Host (Caddy-Verhalten). Siehe [nexusd-ops.md](../../contracts/nexusd-ops.md), Abschnitt Edge.

## Verworfene Alternativen

- **Mehrstufige Namen beibehalten** (`<service>.<projekt>.<Basisdomain>`): scheitert hinter Cloudflare an TLS (ein Label pro Platzhalter).
- **Zertifikat je temporäre Adresse:** Rate-Limits des Ausstellers (Let's Encrypt), Wartezeit beim Ausstellen, viele Ablaufdaten; ein Platzhalter-Zertifikat ist sofort verfügbar.
- **Server-Domain als Kundenressource (`Certificate`/`DnsZone`):** beide gehören einem Abonnement; eine Server-Domain gehört dem Node und dem Betreiber. Der Zustand des Platzhalter-Zertifikats liegt deshalb an der Server-Domain selbst.

## Folgen und bekannte Lücken

- Der ACME-DNS-01-Anbieter des Edges kommt aus `edge.acme.set` (globale Einstellung); eigene Zugangsdaten je Server-Domain gibt es noch nicht.
- Beim Anbieter „manuell“ kann das System den Platzhalter-Eintrag nur über die Gesundheitsprüfung bestätigen, nicht selbst setzen.
- Das nexusd-Backend (Go) implementiert die Edge-Operationen für das reine Platzhalter-Zertifikat noch nicht; die Control Plane ist gegen die Fake-Implementierung getestet. Der erste Lauf auf dem Entwicklungs-Host ist die Abnahme.
- Die temporäre Adresse als Alias nach „In eigene Domain umwandeln“ fehlt.
