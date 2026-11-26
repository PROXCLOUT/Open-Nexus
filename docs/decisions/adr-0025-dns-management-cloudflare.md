# ADR-0025: DNS-Management mit Cloudflare-Anbieter, Vorlagen und Tunnel-Hostnamen

| | |
|---|---|
| Status | angenommen (Phasen 1–4 umgesetzt, Phase 5 dokumentiert); **Cloudflare-Token-Umgang im nächsten Fable-Sicherheitsprüfpunkt prüfen** |
| Datum | 2026-11-26 |
| Konfidenz | `[Wahrscheinlich]` (nur gegen einen nachgebauten Cloudflare-API-Server getestet; echter Lauf = Abnahme) |
| Baut auf | [ADR-0019](adr-0019-server-domains-temporary-addresses.md) (Server-Domains, Cloudflare), [ADR-0021](adr-0021-operator-roles-content-access.md) (Betreiberrollen), [ADR-0014](adr-0014-hosting-stack-dev-host.md) (PowerDNS `p-dns`) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml) (Tag `DNS`), [audit-events.md](../../contracts/audit-events.md), [i18n.md](../../contracts/i18n.md) |
| Vorlage | Architekturvorschlag des Betreibers „DNS-Management für die Hosting-Plattform – Laravel/PHP + Cloudflare“, angepasst |

## Kontext

Der Betreiber legte einen Vorschlag für DNS-Verwaltung mit Cloudflare vor (Laravel). Unser Stack ist Symfony 7 / PHP 8.4, die Oberfläche Vue, die API `/api/v1` mit Verträgen zuerst. **Es gibt bereits ein DNS-Modul** (`components/control-plane/src/Hosting/Dns`): Anbieter (`DnsProvider`: `powerdns-local`, `cloudflare`, `hetzner`, `manual`; Token write-only verschlüsselt), Zonen je Abonnement (`DnsZone`), Einträge (`DnsRecord`, Besitzer `managedBy`: `user`, `template`, `mail`, `verification`, `certificate`, `ingress`, `system`; geschützte Einträge), Jobs (`dns.zone_create|zone_update|zone_delete|record_change|template_apply|import_apply|sync`), BIND-Import/-Export, Delegationsprüfung, DNSSEC, Server-Domains mit Platzhalter-Eintrag über `ExternalDns`, Ingress mit Tunnel-Token. Das Datenmodell der Control Plane ist dort der **Sollzustand**; ein Anbieter wird nur beschrieben.

Lücken gegenüber dem Vorschlag: Der Cloudflare-Client ist minimal (Zone per Name, löscht und legt je RRset neu an, keine Wiederholung bei 429/5xx, keine Seitenumbrüche, löscht fremde Einträge gleichen Namens), Zonen werden nicht aus dem Konto importiert (keine Zonen-ID, kein Zonenstatus), kein Abgleich mit dem Ist-Zustand, keine Vorlagenverwaltung (nur `settings.dns.templateRecords`), keine Zuweisung/Vererbung auf Subdomains, keine Vorschau mit Änderungsübersicht, keine Sicherungen vor kritischen Änderungen, keine Tunnel-Hostnamen (Ingress-Hostnamen sind `published: false`).

## Entscheidung

### 1. Kein zweites DNS-Modul – Erweiterung

- **Anbieter-Schnittstelle:** `ExternalDns` bleibt die providerneutrale Schnittstelle (`DnsProviderInterface` des Vorschlags) und wird um Zonen- und Eintrags-Operationen erweitert (Zonen suchen/auflisten/anlegen, Einträge je Zonen-ID lesen/anlegen/ändern/löschen, Tunnel-Konfiguration). `CloudflareDns` ist die erste Umsetzung. **PowerDNS bleibt Anbieter `powerdns-local`** hinter demselben `DnsBackend` (nexusd-Operationen `dns.*`, unverändert); `DnsBackend` entscheidet je Anbietertyp. Hetzner bleibt `dns.provider_unsupported`.
- **Mehrere Cloudflare-Konten** = mehrere `DnsProvider`-Zeilen (`name`, `accountId`, verschlüsselter Token, `status`, `lastCheckedAt`, Zonenzahl). Kein neues Konten-Modell.
- **Token:** wie bisher write-only (`Secrets`), nur im `Authorization`-Header, nie in Logs, Fehlern, Audit oder Antworten; Fehler an Kunden sind Codes (`dns.provider_*`), nie Antworttexte von Cloudflare. Empfohlen: **API-Token mit geringsten Rechten** (kein Global API Key; Umfang siehe `docs/handbuch/dns-cloudflare.md`). Rotation: `PATCH /dns/providers/{id}` mit neuem `apiToken` (bedingte erneute Bestätigung, bestand schon), danach `test`.
- **Zonen werden per Cloudflare-Zonen-ID geführt** (`dns_zones.provider_zone_id`), nie nur per Name. Nur Betreiber importieren Zonen aus einem Konto und ordnen sie einem Abonnement zu (Kunden sehen nur eigene Zonen, wie bisher über `Visibility`/`Access`).

### 2. Quelle der Wahrheit (Anpassung)

Der Vorschlag nennt Cloudflare als Ist-Zustand und die lokale Datenbank als Metadaten. Wir **behalten den Sollzustand in der Control Plane** (Mail, Zertifikate, Ingress, Vorlagen schreiben bereits hinein) und ergänzen den Ist-Zustand:

- Schreibwege gehen **zuerst an Cloudflare** (Job); ein Eintrag gilt erst nach erfolgreicher Antwort als `applied` (mit `provider_record_id`, `last_synced_at`), sonst `failed`.
- **Abgleich** (`dns.reconcile`, manuell und periodisch im `nexus:reconcile`, je Zone höchstens alle 6 Stunden): liest alle Einträge, ordnet über die Anbieter-ID oder den identischen Inhalt zu; **fremde Einträge werden als `external` übernommen** (nie gelöscht, nie überschrieben, ohne Vorlagen-Sync), lokal vorhandene, beim Anbieter fehlende oder abweichende Einträge werden als **Drift** (`missing`/`changed`) markiert. Auflösen nur ausdrücklich je Eintrag (`adopt` = Anbieterwert übernehmen, `overwrite` = lokalen Wert schreiben).
- **Schreiben ist eintragsweise** und nutzt gespeicherte Anbieter-IDs; Einträge ohne bekannte ID werden vorher per Inhalt gesucht (kein Duplikat bei Job-Wiederholung). Ein Löschen entfernt nur den bekannten Eintrag, nie fremde Einträge gleichen Namens und Typs.

### 3. Zonenstatus und Delegation

`providerStatus`: `pending` | `initializing` | `active` | `error` | `disabled` (aus Cloudflare `pending`, `initializing`, `active`, sonst `disabled`; Fehler beim Zugriff `error`). Aktivierung ≠ Delegation: die Oberfläche zeigt die von Cloudflare gelieferten Nameserver, die beim Registrar einzutragen sind. Ist am Anbieter eine `accountId` gesetzt, **legt die Plattform eine fehlende Zone an** (`type: full`), sonst bricht das Anlegen mit `dns.zone_not_at_provider` ab. Der bestehende Zustand `DnsZone.status` (Provisionierung) bleibt davon getrennt.

### 4. Vorlagen (neu)

- **Entitäten:** `DnsTemplate` (Name, Art `standard|wordpress|mail|static|tunnel|custom`, Geltung `global|customer|plan`, Zielkunde/Zielplan, Version, `isDefault`, archiviert, eingebaut), `DnsTemplateVersion` (unveränderlicher Stand je Version mit den Eintragsregeln), `DnsTemplateAssignment` (Zone, Host = Apex oder Subdomain, Vorlage, Modus). Vorlagen verwalten nur Betreiber (`dns.template.manage`); Kunden sehen und wählen sichtbare (global, eigener Kunde, eigener Plan).
- **Eintragsregel:** `type`, `name` (relativ, `@`, `*`, `www`), `content` (mit Variablen), `ttl`, `priority/weight/port`, `proxied`, `comment`, `scope` (`apex` | `all_subdomains` | `selected_subdomains` | `specific_hostname`) und `hosts` bei den beiden letzten. **Keine blinde Vererbung:** `MX`, `CAA`, `NS`, `SRV` und TXT dürfen nur `apex`, `selected_subdomains` oder `specific_hostname` haben (`422 dns.template_scope_forbidden`).
- **Variablen:** `{{DOMAIN}}` (Zone), `{{HOSTNAME}}` (Zielhost der Zuweisung), `{{ROOT_DOMAIN}}` (Zone), `{{SERVER_IPV4}}`, `{{SERVER_IPV6}}`, `{{MAIL_HOST}}` (Standard-Mailserver), `{{TUNNEL_TARGET}}` (`<uuid>.cfargotunnel.com` des Ingress-Tunnels). Auflösung und Validierung nur serverseitig; nicht auflösbar → `422 dns.template_variable_unresolved` (`params.variable`), nichts wird geändert.
- **Zuweisung und Subdomains:** Standard ist eine Zone-weite Zuweisung (Host `@`); Subdomains sind Einträge der Eltern-Zone. Je Subdomain gibt es die Modi `inherit` (Vorlagenregeln mit passendem Geltungsbereich) und `override` (Regeln dieser Zuweisung gewinnen gegen geerbte); eigene Einträge sind gewöhnliche Einträge. **Eigene delegierte Zone** je Subdomain ist bewusst nicht Teil dieser Phase (Phase 5).
- **Konfliktregeln (deterministisch je Name + Typ):** 1. Systemintegrität (`system`, `mail`, `verification`, `certificate`, `ingress`) > 2. ausdrückliche Kunden-/Admin-Einträge (`is_custom` oder `user`) > 3. Subdomain-spezifische Vorlagenregel (`specific_hostname`, `selected_subdomains`, `override`-Zuweisung) > 4. geerbte Vorlagenregel (`apex`, `all_subdomains`) > 5. keine automatische Änderung. Gleichrangig: stabile Reihenfolge nach Vorlagen-ID. `A`/`AAAA`/`CNAME` am gleichen Namen koexistieren nie (der höhere Rang gewinnt, der Rest wird als `skipped` mit Grund gemeldet); bei `MX`/`TXT`/`SRV`/`CAA`/`NS` koexistieren verschiedene Werte, nur Identisches wird übersprungen.
- **Sync = Vorschau → Bestätigung.** `POST …/template-preview` liefert die Änderungsübersicht (`create`, `update`, `delete`, `skipped` mit Grund: `exists`, `manual_change`, `locked`, `excluded`, `conflict`, `protected`). **Löschen veralteter Einträge ist aus** und braucht `removeObsolete: true`. Vorlagen ändern nie Einträge mit `is_custom`, `is_locked`, `sync_enabled = false` oder Besitzer ≠ `template`. Vor jedem Sync und Wiederherstellen entsteht eine **Sicherung** (`DnsZoneSnapshot`), wiederherstellbar (Plan, dann Job).
- **Bestehende Vorgabe:** Ist keine Vorlage als Standard markiert, gilt weiter `settings.dns.templateRecords` bzw. das Plattformziel (`DnsTarget`) – kein Bruch für bestehende Zonen.
- **Eingebaute Vorlagen** (global, unveränderlich, kopierbar): Standard-Hosting, WordPress, Mail, Statische Website, Cloudflare-Tunnel.

### 5. Eintragstypen und Editor

A, AAAA, CNAME, MX, TXT, SRV, CAA, NS (wie bisher, eine Validierung in `RecordData`); PTR bleibt draußen (bei Cloudflare nicht verfügbar). Neue Felder je Eintrag: `origin` (= `managedBy`, erweitert um `external`), `templateId`, `templateVersion`, `isCustom`, `isLocked`, `syncEnabled`, `lastSyncedAt`, `providerRecordId`, `drift`. Die Unterscheidung Kunde/Admin steht im Audit (Benutzer), nicht im Eintrag. Typspezifischer Editor (SRV, CAA, MX) in der Oberfläche; die API prüft maßgeblich.

### 6. Cloudflare Tunnel

- **Zwei getrennte Konfigurationen:** (a) DNS-Eintrag `CNAME <host> → <uuid>.cfargotunnel.com` (proxied), (b) Public-Hostname-Route in der Tunnel-Konfiguration (`PUT /accounts/{id}/cfd_tunnel/{id}/configurations`, `ingress`-Liste mit Catch-all). Beides wird gesetzt und **getrennt überwacht** (`dnsState`, `ingressState`, `lastSyncAt`, `lastError`).
- **Prüfungen vor dem Setzen:** Zone im selben Konto wie der Tunnel (`dns.tunnel_zone_account`), Hostname bereits auf anderem Tunnel (`dns.tunnel_hostname_in_use`), vorhandener Eintrag mit anderem Inhalt (`dns.tunnel_dns_conflict`) – **nie stilles Überschreiben**; Plan → Bestätigung. Fremde Ingress-Regeln der Tunnel-Konfiguration bleiben unverändert (nur die eigene Regel wird eingefügt/entfernt; Catch-all bleibt zuletzt).
- **Berechtigungen getrennt:** `dns.tunnel.read` (Betreiber und Kundenrollen sehen zugewiesene Tunnel), `dns.tunnel.manage` (nur Betreiber). Zuweisung an Kunde/Abonnement über `updateDnsTunnel`.
- **Bestehendes bleibt:** `IngressController` (Tunnel-Token an cloudflared) und Server-Domains/temporäre Adressen (Platzhalter-CNAME auf den Tunnel) laufen weiter über `ExternalDns::setRrsets`; sie profitieren von Wiederholung, Seitenumbruch und Idempotenz (kein Löschen/Neuanlegen mehr bei unverändertem Wert). Ein `DnsRecord` mit Besitzer `ingress` entsteht für Tunnel-Hostnamen, wenn für den Host eine DnsZone existiert.

### 7. Zuverlässigkeit und Sicherheit

Zeitlimit 10 s; höchstens 4 Versuche je Anfrage mit Backoff (0,5 s, 1 s, 2 s, bei `429` `Retry-After` höchstens 10 s) für Verbindungsfehler, `429`, `5xx`; danach `JobFailure(dns.provider_unreachable, retryable)` – der Job wird bis `Job::MAX_ATTEMPTS` wiederholt, idempotent durch Zuordnung per ID/Inhalt. `401/403` → `dns.provider_auth_failed` (nicht wiederholbar), Zone unbekannt → `dns.zone_not_at_provider`, „Eintrag existiert schon“ wird als vorhanden behandelt. Alle Aktionen mit `x-capability`; Zonen-Eigentum über `Access::load`; Audit je Änderung (Benutzer, Zeit, Ressource, Ergebnis; kein Token, bei TXT kein Wert). Löschschutz: geschützte Einträge (Mail, Verifizierung, Zertifikat, Ingress, System) wie bisher nur mit `acknowledgeProtected`; der Vorlagen-Sync fasst sie nie an.

## Phasen

| Phase | Inhalt | Stand |
|---|---|---|
| 1 | Anbieter-Schnittstelle, Cloudflare-Client (Wiederholung, Seiten, IDs), Zonenimport aus dem Konto, Zonenstatus, Eintragsmetadaten, Abgleich/Drift, Sicherungen | umgesetzt |
| 2 | Vorlagen (Versionen, Variablen, Geltungsbereiche, Konfliktregeln), Vorschau/Anwenden, Zuweisung, Wiederherstellen | umgesetzt |
| 3 | Oberfläche: Betreiber-Ansicht DNS (Konten, Zonen, Vorlagen, Tunnel), Kundensicht je Domain (Herkunft, Sperre, Drift, Vorlagen) | umgesetzt (Kernansichten) |
| 4 | Cloudflare Tunnel: Tunnel, Zuweisung, Hostnamen (DNS + Route), Überwachung | umgesetzt |
| 5 | Webhooks von Cloudflare, DNSSEC bei Cloudflare, eigene delegierte Subdomain-Zonen, PTR, Hetzner-Anbieter, Zeitplan-Einstellung für den Abgleich, Ereignisse bei Drift, Einstellungsseite | **nur dokumentiert** |

## Verworfene Alternativen

- **Zweites DNS-Modul/Datenmodell neben `DnsZone`:** doppelte Pflege, Mail/Zertifikate/Ingress schreiben bereits in `DnsRecord`.
- **Cloudflare als alleinige Datenquelle ohne lokale Soll-Daten:** Mail, Zertifikate, Vorlagen und PowerDNS-Zonen bräuchten je Anbieter eine Rückleseschicht; Drift wäre nicht erkennbar.
- **Global API Key:** zu mächtig, nicht je Aufgabe einschränkbar.
- **Vorlagen als reine JSON-Einstellung:** keine Versionen, keine Zuweisung, keine Sichtbarkeit je Kunde/Plan.

## Folgen und offene Punkte

Siehe [open-decisions.md](open-decisions.md) Nr. 11–14. Nur gegen einen nachgebauten Cloudflare-API-Server getestet: Seitenumbruch, Ratenbegrenzung, Fehlerformen des echten Dienstes und die Tunnel-Konfigurations-API sind auf einem echten Konto zu prüfen.
