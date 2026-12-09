# Vertrag: Audit und Ereignisformat

Quelle: [Begleitdokument](../docs/vision/festung-build-store.md) 3.1 und 3.2. Ein Ereignisformat für alle Schichten; Control Plane und nexusd schreiben es, die API liefert es (`/system/audit`, `/subscriptions/{id}/audit`). Kunden-Benachrichtigungen ([events.md](events.md)) sind etwas anderes: sie werden **aus** Audit-Ereignissen abgeleitet, ersetzen sie aber nicht.

## Schema (Version 1)

Schlüssel sind `snake_case`, weil die kanonische Form gehasht wird und an allen Orten (Control Plane, nexusd, Kopie außerhalb) byte-gleich sein muss. Schema: `AuditEvent` in [openapi.yaml](openapi.yaml).

| Feld | Bedeutung |
|---|---|
| `schema_version` | `1`. Neue Pflichtfelder erhöhen die Version; alte Ereignisse bleiben lesbar |
| `event_id` | `evt_<ulid>` (nexusd lokal: `nev_<ulid>`) |
| `seq` | Fortlaufend, lückenlos je Kette |
| `prev_hash` / `hash` | `hash = "sha256:" + hex(SHA-256(prev_hash + "\n" + kanonisches JSON ohne hash))`; kanonisch = Schlüssel sortiert, UTF-8, keine Leerzeichen. Das erste Ereignis hat `prev_hash: "sha256:" + 64 Nullen` |
| `timestamp` | RFC 3339, UTC |
| `layer` | `server` · `subscription` · `project` |
| `severity` | `info` · `warning` · `critical` |
| `category` | `authentication`, `access_control`, `configuration`, `resource`, `deployment`, `secret`, `backup`, `extension`, `ai`, `support`, `data_export`, `security`, `network`, `system`, `audit` |
| `action` | Punktnotation, Substantiv zuerst: `project.member.role_changed`, `session.revoked`, `nexusd.cell.create` |
| `result` | `success` · `failure` · `denied` |
| `actor` | `{type, id, on_behalf_of}`; `type`: `user`, `automation`, `agent` (KI), `extension`, `support`, `system`. Handelt eine Automatisierung oder der Assistent für eine Person, steht diese in `on_behalf_of`; Support (Betreiber auf Kundeninhalten) trägt `on_behalf_of` = Kunden-Benutzer, der die Freigabe erteilte, bzw. die Freigabe-ID in `metadata.grant_id` |
| `source` | `{ip, session_id, token_id}` |
| `node_id`, `customer_id`, `subscription_id`, `project_id`, `environment` (`production`/`staging`/`preview`), `environment_id` | Bereich; `customer_id` entspricht `organization_id` des Begleitdokuments |
| `resource` | `{type, id}` |
| `request_id` | `req_<ulid>`, gleiche ID in Job, nexusd-`requestId` und Ereignissen |
| `policy_id` | Regel-ID aus [security-rules.md](security-rules.md), falls eine Regel entschieden hat |
| `metadata` | Nur Metadaten (Vorher/Nachher-Rollen, Mengen, Kennungen); nie Inhalte |

## Was protokolliert wird

Anmeldung und Rechteentscheidung (auch `denied`) · privilegierte Vorgänge · Änderungen an Regeln, Ausnahmen, Ausgangssperre, Rechten, Konfiguration · Anlegen und Löschen von Ressourcen (Markieren und Endgültig getrennt) · Deployments und Builds (mit Herkunft) · Lebenszyklus von Secrets und Tokens (nur Metadaten) · Sicherung, Download und Wiederherstellung · Installation, Update, Abschaltung, Entfernen von Erweiterungen · KI-Aktionen und Datenfreigaben · **Support-Freigabe und jede Nutzung** (`support_access.granted|used|revoked|expired`) · Notzugriff · Export und Löschung von Daten · Befunde und deren Behebung · Quarantäne, Beweiszugriff, Freigabe · Sitzungen, MFA, Passkeys, erneute Bestätigung · zweite Signaturen (`approval.verified|denied`) · Änderungen am Audit selbst (Export-Ziel, Prüfpunkte).

## Aktionen der Einstellungen, Software, Sammelaktionen und Abrechnung

`settings.section.changed` (Abschnitt, Feldnamen, Vorher/Nachher ohne Geheimnisse; Kategorie `configuration`), `software.update.applied|failed|trial` (Komponente, von/nach, Ziel; `deployment`), `software.policy.changed` (`configuration`), `bulk.operation.started|finished|canceled` (Aktion, Anzahl, `bulk_id`; die Elementaktionen tragen zusätzlich `metadata.bulk_id` und erscheinen einzeln), `billing.*` (siehe [billing.md](billing.md); Kategorie `configuration`, Statusänderungen `system`, Akteur `system:billing`).

## Aktionen der Integrationen und Dienstkonten

Kategorie `extension` bzw. `secret`/`access_control` wie angegeben; Akteursregeln: Aufrufe über Dienstkonten haben `actor.type: extension`, `actor.id: sa_<id>`, `on_behalf_of` = Anleger des Dienstkontos, `source.token_id` = Token-ID. Eingehende Routen haben `actor.type: extension`, `actor.id: int_<integrationKey>`; die von einer Automatisierung ausgelösten Aktionen `actor.type: automation` mit `on_behalf_of` = Besitzer. `metadata` nur Kennungen, Codes, Mengen, Statuscodes, Dauer; nie Nutzlast, Header, URLs mit Query, Antworten.

- `integration.created|updated|deleted|enabled|disabled|tested` (`enabled|disabled` mit `metadata.by: user|auto`), `integration.secret.set|generated|deleted` (nur Name; Kategorie `secret`), `integration.route.created|updated|deleted` (geänderte Feldnamen, bei `verification` nur Typ), `integration.action.created|updated|deleted|marked_safe`, `integration.subscription.created|updated|deleted`, `integration.card.created|updated|deleted` (Kategorie `configuration`);
- `integration.delivery.received` (`route`, `status`, `duplicate`, `size_bytes`), `integration.delivery.rejected` (`route`, `reason`; `result: denied`), `integration.delivery.redelivered`, `integration.action.called` (`action`, `side_effects`, `http_status`, `duration_ms`, `result`; Kategorie `extension`), `integration.subscription.delivered` (`subscription_id`, `http_status`), `integration.sso.issued` (`path_prefix`, `scopes`, `jti`; Kategorie `authentication`), `integration.card.fetched` (nur bei Fehlern, `integration.card.failed`);
- `external_ref.set|removed` (`resource_type`, `resource_id`, `integration_id`; nie die `externalId` im Klartext, nur Hash-Präfix);
- `service_account.created|updated|deleted`, `service_account.token.created|revoked|expired` (Präfix und ID; Kategorie `secret`), `service_account.approval_requested` (Plan-Hash, wenn ein Dienstkonto eine zerstörende Aktion anfordert).

Hohes Volumen: jede Zustellung und jeder Aufruf erzeugt ein Ereignis; die Rate ist durch Rate-Limits je Route/Integration/Token begrenzt. Abgewiesene Anfragen vor der Routenauflösung (unbekannter Schlüssel) werden nur gezählt, nicht einzeln auditiert.

## Aktionen für DNS, Zertifikate, Mail, Laufzeiten, Dateien, Terminal, SSH, Bibliothek und Ingress

ADR-0014/0015. Kategorien wie angegeben; `metadata` enthält nur Kennungen, Namen, Typen, Mengen.

- `dns.provider.created|updated|deleted|tested` (nur Typ und Name, nie das Token; Kategorie `configuration`, Token-Änderung zusätzlich `secret`), `dns.zone.created|deleted|dnssec_changed|synced|imported|exported` (Domain, Anbieter, Zahl der Einträge), `dns.record.created|updated|deleted` (`type`, `name`, `managed_by`, `protected_acknowledged: bool`; **nicht der Wert** bei TXT), `dns.template.applied` (Job `dns.template_apply`: `removeObsolete`, Ergebnis nur Zahlen); `dns.template.created|updated|archived` (Vorlage: Name, Geltung, Version, Zahl der Regeln), `dns.template.assigned|unassigned` (Zone, Vorlage, Host, Modus); `dns.tunnel.assigned` (Tunnel einem Kunden/Abonnement zugewiesen), `dns.tunnel.hostname_requested` (Hostname einem Tunnel zugeordnet, Tunnel, Ziel der Route), Jobs `dns.tunnel_assign|tunnel_unassign|tunnel_sync` (Hostname, nie ein Token); Jobs des Cloudflare-Anbieters (ADR-0025, jeweils mit `zoneId`, nie mit Token oder TXT-Wert): `dns.zone_import` (Zone aus dem Anbieter-Konto übernommen), `dns.reconcile` (Abgleich, Ergebnis nur Zahlen), `dns.record_adopt` (Anbieterwert übernommen), `dns.snapshot_restore` (Zonenstand wiederhergestellt), jeweils `….failed` mit Problemcode;
- `certificate.requested|issued|renewed|failed|deleted|custom_uploaded` (Hostname, Aussteller, Challenge, bei `failed` Fehlercode; **nie ein privater Schlüssel**), `settings` des Abschnitts `certificates` über `settings.section.changed`;
- `mail.queue.action` (Aktion, Anzahl betroffener Nachrichten; nie Absender, Empfänger, Betreff oder Inhalt), `mail.quarantine.released` (Domain, Kennung, Grund; nie Inhalt oder Adressen), `mail.webmail.session.created` (Postfach-Adresse, bei Betreiberzugriff der Grund der Freigabe; **nie Token, Hash oder Passwort**; ADR-0020);
- `node.admitted` (Kennung, Fingerabdruck; Kategorie `security`; Genehmiger in `on_behalf_of`), `node.revoked` (Kennung; Kategorie `security`), `node.pin_mismatch` (Kennung, erwarteter und gefundener Fingerabdruck; Kategorie `security`), `node.join_proof_failed` (Kennung, Versuchszahl; **nie Token oder Prüfwert**), `node.rekeyed` (Kennung, neuer Fingerabdruck); Ereignisse von nexusd auf dem Worker: `nexusd.node.joined` (Beitrittsdatei angewendet: Kennung, Fingerabdrücke), `nexusd.node.activated`, `nexusd.join_proof.answered|refused` (Zähler, Grund; nie Token oder Prüfwert), `nexusd.start` mit `transport: tls13/X25519MLKEM768` im Worker-Modus; Ereignisse der Control Plane: `node.multi_disabled` (versuchte Token-Erzeugung während der Stilllegung);
- `node.public_address.changed` (Vorher/Nachher der öffentlichen Adressen und des Hostnamens; Kategorie `configuration`), `mail.relay.updated` (Modus, Host, Port, `passwordChanged`; **nie das Passwort**), `mail.relay.tested` (Host, Port);
- `mail.server.created|updated|deleted|checked`, `mail.replication.set` (Server, Peer), `mail.domain.enabled|disabled|dkim_rotated|updated`, `mail.mailbox.created|updated|deleted|password_set|quota_changed` (Adresse; `password_set` mit `method: password|one_time`, **nie das Passwort oder der Hash**), `mail.app_password.created|revoked` (Präfix und ID), `mail.alias.created|updated|deleted`, `mail.autoresponder.changed` (nur `enabled`), `mail.spam.changed` (Stufe, Aktion), `mail.purge` (Domain/Postfach, zweite Signatur), `mail.domain.purged|mail.mailbox.purged`;
- `service.port_opened|port_closed` (Service, Umgebung, Protokoll, `publicPort`, `targetPort`; Kategorie `network`; öffentliche TCP/UDP-Ports eines Dienstes)
- `runtime.version_changed` (Service, von/nach), `runtime.settings_changed` (Feldnamen, Vorher/Nachher der Zahlen/Schalter; Befehle nur Länge und erstes Programm), `sftp`/`ssh`: `ssh.user.created|updated|deleted|enabled|disabled`, `ssh.key_added|removed` (Fingerabdruck, Typ; nie der Schlüsseltext), `ssh.shell_enabled|disabled`, `ssh.gateway.changed` (Kategorie `access_control`);
- `files.saved` (Pfad, Größe, `snapshot_id`, `ephemeral`; **nie der Inhalt**), `files.uploaded|deleted|moved|copied|extracted|compressed|chmod|downloaded` (Pfade und Zahlen; Kategorie `data_export` bei `downloaded`), `files.listed` wird nicht einzeln protokolliert; Betreiber auf Kundendateien: zusätzlich `support_access.used`;
- `image.pulled` (Name, Digest, Größe; Kategorie `deployment`), `service.image_updated` (Dienst, alter und neuer Digest; `deployment`), `image.resolved` (Name, Digest, Betreiber; `configuration`; ADR-0028; **nie Env oder Labels des Images**);
- Compose-Stacks (ADR-0030): `stack.created|updated|deleted|enabled|disabled` (Stack, Repository ohne Zugangsdaten, Ref-Regel; `configuration`), `stack.key.created|rotated|deleted` (Stack, Fingerabdruck; `security`; **nie der private Schlüssel**), `stack.inspected` (Stack, Ref, Commit, Zahl der Verstöße; `deployment`), `stack.deployed` (Stack, Commit, `composeSha256`, Ergebnis; `deployment`), `stack.host_key_mismatch` (Stack, Node, erwarteter und gefundener Fingerabdruck; `security`); auf dem Node `nexusd.stack.approved|revoked` (Konsole, Stack, Repository, Ref-Regel, Fingerabdruck, `signed`, Betreiber; `security`); **nie Variablenwerte, nie Inhalte aus dem Repository**;
- `terminal.session.started|ended|killed` (Umgebung, Service, `target: cell|service`, Grund, Dauer, `recording: bool`, bei `target: service` zusätzlich Instanz und Image-Digest, bei Betreibern effektive uid; **nie Ein- oder Ausgaben**; Kategorie `access_control`), `terminal.recording.changed` (Einstellung);
- `store.item.created|updated|published|disabled|enabled|deleted|exported|imported` (bei `imported` zusätzlich `mode`, Ursprungs-Kennung und -Version; Eintrag, Version, bei `updated` die Namen der geänderten Felder, `version_created`; **nie Skripttext oder Eingabewerte**), `store.script.run|run_failed` (Eintrag, Version, Phase, Umgebung, Prüfsumme des Skripts, Exit-Code, Dauer; **nie Ausgabe oder Umgebung**; Kategorie `extension`; auch für `update` und `uninstall` eines Dienstes aus einer Vorlage, dann mit `service`), `store.service.updated|update_failed` (Eintrag, Dienst, von, nach, `backupId`, bei `updated` die Prüfsumme der Version, bei `update_failed` der Fehlercode; **nie getippte Werte oder Ausgabe**), `store.item.test_run` (Umgebung, Ergebnis); `store.item.charged|charge_released|charge_release_failed` (Eintrag, Betrag, Währung, Intervall, bzw. Grund; Kunde und Abonnement als Bezug; Kategorie `billing`);
- `package.installed|removed|disabled|enabled|scan_overridden|scripts_allowed` (Quelle, Name, Version, Prüfsumme (gekürzt), Befunde-IDs, Begründung bei Skripten als Text des Benutzers), `store.source.created|updated|deleted|synced` (Typ, URL ohne Zugangsdaten, `trust`; Kategorie `extension`);
- `server_domain.connect_requested|updated|disconnected` (Hostname, Node, Anbietertyp, `isDefault`, `customerSelectable`, Zahl der entfernten Adressen; Kategorie `network`; **nie ein Anbieter-Token**), `domain.temporary_issued|temporary_extended` (Hostname, Service, `expiresAt`; Kategorie `network`; ADR-0019);
- `ingress.configured|tested|tunnel_token_set|enabled|disabled` (Modus; **nie Token**; Kategorie `network`), `platform_cell.ensured|updated` (Rolle, Version, Image-Digest; Kategorie `system`).

nexusd-Ereignisse folgen dem Schema `nexusd.<op>` (z. B. `nexusd.dns.record.set`, `nexusd.mail.mailbox.set`, `nexusd.files.write`, `nexusd.terminal.open`, `nexusd.package.install`); `metadata` nennt nur Kennungen, Zonen-/Domainnamen, Zahlen und Prüfsummen.

**Zusätzlich nie protokolliert** (Ergänzung der Liste unten): DNS-Anbieter-Tokens, Cloudflare-Tunnel-Token und -API-Token, TSIG-Geheimnisse, ACME-Konto- und Zertifikatsschlüssel, DKIM-Privatschlüssel, Postfach-Passwörter, Passwort-Hashes, App-Passwörter, Smarthost-Zugangsdaten, Registry-Zugangsdaten, Dateiinhalte, Terminal-Ein-/Ausgaben, E-Mail-Inhalte und -Adressen von Dritten (Warteschlangenberichte enthalten nur Kurzcodes).

## Aktionen von „Als Kunde ansehen“

`operator.destructive.requested` (Kategorie `access_control`; ein Betreiber bestätigt Löschen, Zurücksetzen, Bereinigen oder „Jetzt endgültig löschen“, **bevor** die Aktion läuft; `metadata`: `operation` (operationId), `method` (`password`, `totp`, `passkey`), `reason` (Grund, wenn angegeben; Pflicht, solange `settings.deletion.requireReason` gilt); Löschrichtlinie, siehe ADR-0017 Nachtrag 4), `operator.content_access` (Kategorie `support`; Operator greift per Rolle mit `content.access` ohne Freigabe auf Kundeninhalt zu; `metadata`: `operation`, `content_type`, `scope`, `operator_role`; **nie der Inhalt**; für den Kunden im Zugriffsprotokoll sichtbar), `operator.role.created|updated|deleted|assigned` (Kategorie `access_control`; `metadata`: Name, hinzugefügte/entfernte Fähigkeiten bzw. von → nach, `content_access`), `operator.status.changed` (Betreiber deaktiviert oder reaktiviert; `metadata`: `status`, `role`), `operator.removed` (Betreiberrolle entfernt, Konto bleibt; `metadata`: `role`), `support.impersonation.requested|approved|denied|started|ended|expired|revoked` (Kategorie `support`; `metadata`: `impersonation_id`, `mode`, `target_user_id`, `duration_minutes`, `reason` als Text des Betreibers). In `act` trägt **jede Anfrage** der Sitzung `actor: {type: support, id: <operator>, on_behalf_of: <zielbenutzer>}` und `metadata.impersonation_id`; in `view` jede Anfrage auf `x-content`-Daten. Details: [support-access.md](support-access.md).

## Schwärzen an der Quelle („nie protokolliert“)

Die Schwärzung geschieht **beim Erzeugen** des Ereignisses, nicht erst bei der Anzeige. Niemals in `metadata`, Meldungen, Fehlertexten, Logs:

- Passwörter, Wiederherstellungscodes, TOTP-Geheimnisse, vollständige Tokens und KI-Schlüssel (nur Präfix und ID), Webhook-Secrets, private Schlüssel;
- Werte von Secrets und Umgebungsvariablen (nur Schlüsselname und `secret: bool`), Datenbankpasswörter, `.env`-Inhalte;
- Sitzungs-Cookies, `Authorization`, `X-Nexus-Reauth`, `X-Nexus-Signature`, WebAuthn-Antworten (nur `credentialId`);
- Geheimnisse und Nutzlasten von Integrationen (Signatur-/Token-Header, `Authorization`, Query-Parameter von Aufrufen, Antworten des Fremdsystems), Dienstkonto-Tokens (`nxsa_`, nur Präfix);
- Kartendaten; Zahlungsanbieter-Schlüssel (`sk_`, `rk_`, `pk_` nur als Präfix, `whsec_`), Webhook-Nutzlasten des Anbieters, SMTP-Passwörter und weitere Geheimnisse der globalen Einstellungen;
- personenbezogene Inhalte ohne festgelegten Zweck (Mail-Inhalte, Dateiinhalte, Logzeilen, KI-Fragen und -Antworten; bei KI nur Modell, Token-Zahlen, Zweck).

Technik: ein einziger Erzeuger `AuditEvent::create()` mit fester Liste erlaubter `metadata`-Schlüssel je `action` (Schema je Aktion); unbekannte Schlüssel werden verworfen. **Test im Build:** schleust eindeutige Test-Secrets (Passwort, Token, Env-Wert, Cookie) durch alle API-Wege und nexusd-Operationen und sucht sie in Audit, Anwendungsprotokoll, nexusd-Protokoll und Jobergebnissen; jeder Fund bricht den Build.

## Manipulationssicherheit

- Nur anfügen; eine einzige schreibende Identität (Audit-Dienst), Lesen und Verwalten getrennt (`system.read` bzw. `audit.manage`).
- Fortlaufende `seq` und `prev_hash`-Kette; Lücken oder Brüche lösen `audit.chain_broken` aus (`GET /system/audit/verify`, Regel `audit.chain_intact`). Bei der Übernahme der Kette eines Nodes gilt auch ein **Zurücksetzen** (`reason: rollback`: der Node meldet weniger Ereignisse als übernommen, `events.after_invalid`, oder einen anderen Kopf) und **anhaltende Stille** (`reason: unreachable`, nach 10 Runden ohne Antwort, einmal je Ausfall) als Alarm; ein bewusst neu aufgesetzter Node löst diesen Alarm ebenfalls aus, bis ein Betreiber den Cursor des Nodes zurücksetzt (dafür gibt es noch keine Bedienung, siehe Prüfbericht Stufe B).
- **Prüfpunkte:** regelmäßig (Standard stündlich) ein Ed25519-signierter Prüfpunkt `{seq, hash, at, keyId}` (`/system/audit/checkpoints`), zusätzlich an den Exportort geschrieben. Der Signaturschlüssel liegt nicht in der Anwendung (Schlüsselverwaltung: Stufe 1).
- **Kopie außerhalb** (`/system/audit/export`): S3 mit Object Lock, SFTP oder https-Empfänger; Löschschutz wird geprüft (`POST …/export/test`), Zugangsdaten sind write-only und erlauben nur Schreiben. Ohne Kopie ist `audit.offsite_copy` nicht grün. Eine Kette allein beweist nichts, wenn der Angreifer Anwendung und Speicher kontrolliert: erst die Kopie mit eigenen Zugangsdaten macht Manipulation erkennbar.
- nexusd führt eine eigene Kette ([nexusd-ops.md](nexusd-ops.md), „Ereignisstrom“); die Control Plane übernimmt sie unverändert.

## Aufbewahrung

Getrennt nach Audit, Systemprotokoll, Anwendungsprotokoll, Deployment-Protokoll, Metriken. Audit: Standard 12 Monate, `professional` 24 Monate, `enterprise` nach Vereinbarung; Anmeldeverlauf und IP-Adressen sind personenbezogen, Fristen vor dem Start rechtlich festlegen (offen, Begleitdokument Kapitel 11).

## Kundensicht (`GET /subscriptions/{id}/audit`)

Kunden sehen nur Ereignisse mit eigener `subscription_id`. Abweichungen gegenüber der Betreibersicht: `node_id` fehlt; `source.ip` und `session_id` nur bei Ereignissen eigener Benutzer; Ereignisse von `actor.type: support` und `system` erscheinen mit `actor.id` = Rollenbezeichnung (`support`, `system`) und der Freigabe-ID; `metadata` enthält nur Schlüssel, die als kundentauglich markiert sind (z. B. `previous_role`, `new_role`, `service`, `revision`, `grant_id`). Kein Ereignis anderer Kunden, auch nicht aggregiert.

## Aktionen für WAF, Einbruchsabwehr, Schadsoftware, WordPress, Sicherungsziele, Überwachung, Schwachstellen, Lagezentrum

ADR-0016. `metadata` nur Kennungen, Namen, Zahlen, Modi; **nie**: SecLang-Text der Anfragen, Anfrage-Inhalte, Dateiinhalte, Zugangsdaten, Passwörter, Repository-Passphrasen, Prüf-Agent-Token, Konsolenschlüssel.

- `waf.site.updated` (Domain, Modus/Paranoia/CRS von→nach), `waf.exclusion.created|updated|deleted` (Regel-ID/Tag, Pfad-Präfix, Ablauf; Begründung als Text des Benutzers), `waf.rule.created|updated|validated|activated|deactivated|deleted` (Regel-ID, `hash` des Textes, Version; **nicht der Text**), `waf.event.unmasked` (Zeitraum, Grund), `settings` `waf` über `settings.section.changed`; Kategorie `configuration`, Aktivierung/Abschalten der WAF einer Website zusätzlich `security`;
- `ips.engine.switched` (von→nach, Nodes), `ips.scenario.updated`, `ips.decision.created|deleted` (Ziel, Dauer, Herkunft; Kategorie `security`), `ips.allowlist.changed`, `security.ip.viewed|unmasked` (Zweck/Grund, Zeitraum; Kategorie `data_export`);
- `malware.scan.started|completed|failed|canceled` (Bereich, Pfadanzahl, Zähler, Signaturstand; Pfade selbst nicht), `malware.finding.quarantined|restored|deleted` (Hash, Signatur, Pfad nur gekürzt auf die letzten 2 Segmente; Kategorie `security`), `malware.schedule.created|updated|deleted`, `malware.allowlist.created|deleted` (Hash/Signatur, Grund, Ablauf), `malware.report_exported` (Format; Kategorie `data_export`), `malware.signatures.updated`;
- `wordpress.scan`, `wordpress.update.started|completed|failed` (Komponenten und Versionen), `wordpress.plugin.state_changed`, `wordpress.cloned` (Quelle, Ziel), `wordpress.maintenance.changed`, `wordpress.password_reset` (Benutzername, **nie das Passwort**; Kategorie `access_control`), `wordpress.search_replace` (Zahl Ersetzungen; die Zeichenketten nur als Länge), `wordpress.hardening.applied` (Prüfungs-IDs);
- `backup.target.created|updated|deleted|tested` (Typ, Anbieter-Hinweis, Fähigkeiten, `objectLock`; **nie** Zugangsdaten, Endpunkt-Geheimnisse; bei Änderung der Zugangsdaten zusätzlich Kategorie `secret` und Klasse `write|read|maintenance`), `backup.repository.checked`, `backup.repository.password_rotated`, `backup.policy.created|updated|deleted|run` (Bereich, Aufbewahrung von→nach; Kategorie `backup`), `backup.restore.requested` (Modus `in_place|new_environment|files`, Zahl Pfade), `backup.files.listed` (Pfad gekürzt, nur Betreiber-Zugriffe zusätzlich `support_access.used`), `backup.downloaded` (Größe, SHA-256; Kategorie `backup`), `evidence.downloaded` (Typ, Quarantäne, Größe, SHA-256; Kategorie `data_export`, Schwere `warning`);
- `monitor.created|updated|deleted|run`, `monitor.location.created|updated|deleted|token_rotated` (Präfix, nie Token; Kategorie `access_control`), `alert.rule.created|updated|deleted|tested`, `incident.acknowledged`;
- `vulnerability.feed.synced` (Quelle, Zahl neue/geänderte Einträge, Stand), `vulnerability.feeds.changed` (Quellen ein/aus), `vulnerability.mitigation.set`, `vulnerability.risk_accepted` (CVE, Bereich, Besitzer, Ablauf; Begründung als Text), `vulnerability.digest.changed`;
- `security.situation_report.created` (Zeitraum, Modell, Ort `local|external`, `dataNote`; **nie** Prompt oder Antwort), `security.live.opened` (Art der Filter, nicht je Ereignis), `security.geoip.updated` (Version);
- nexusd: `nexusd.waf.config.set`, `nexusd.ips.*`, `nexusd.malware.*`, `nexusd.wp.*`, `nexusd.backup.restic.*`, `nexusd.inventory.collect` (`metadata`: Kennungen, Zähler, Prüfsummen; für `backup.restic.*` nie Repository-Pfad mit Zugangsdaten, nie Passphrase).

**Zusätzlich nie protokolliert:** SecLang-Regeltexte (nur `hash`), Dateinamen aus Funden über die letzten zwei Pfadsegmente hinaus, Dateiinhalte und Hashes **nicht** erlaubnislistet übergreifend, restic-Passphrasen, S3/B2/Azure/GCS/SFTP/rclone-Zugangsdaten, CrowdSec-Konsolen-Schlüssel, Prüf-Agent-Token, WordPress-Passwörter, KI-Eingaben und -Ausgaben des Lageberichts.

**Umgebung zurücksetzen und Produktion tauschen:** `environment.reset` (Auftrag `environment.reset`; `metadata`: `environmentId`, `deleteVariables`, `wipeFiles`; Kategorie `resource`, für den Kunden sichtbar; das Auftragsergebnis nennt die entfernten Services und die Sicherung `reset: <Name>`), `environment.production_changed` (neue Produktion `environmentId`/`name`, `previousProductionId`/`previousName`; löst das Löschen der alten Produktion aus, `environment.delete_production`).

**Endgültig gelöscht (ADR-0021 Anhang):** `environment.purged`, `project.purged`, `subscription.purged`, `mail.domain.purged`, `mail.mailbox.purged` (Kategorie `resource`; Betreiber mit `system.purge` löscht sofort, ohne Karenzzeit). `metadata`: `name`, `purge_reason` (Pflicht, Text des Betreibers), `purged_kind`, `immediate: true`. Für den Kunden im Zugriffsprotokoll sichtbar (`purge_reason`, `purged_kind`, `name`).

**Mehrfachauswahl (`bulkDeleteItems`):** je Eintrag `environment.purged`/`project.purged`/`subscription.purged` (sofort, wie oben) bzw. `<art>.deleted` (`environment`, `project`, `subscription`, `service`, `customer`; Kategorie `resource`) mit `metadata`: `name`, `delete_reason`, `deleted_kind`, `immediate`, `bulk: true`; `delete_reason` und `deleted_kind` sind für den Kunden sichtbar. Dazu `bulk.started` (Sammelauftrag) und `operator.destructive.requested` (ein Eintrag mit dem Grund für die ganze Auswahl).

## Root in der Zelle (ADR-0027; das System-Terminal auf dem Host ist entfernt)

Ältere Audit-Einträge `system.shell.opened|denied` und `nexusd.host.shell.*` bleiben in Hash-Kette und Export lesbar, werden aber nicht mehr erzeugt.


- `operator.terminal_root` (Kategorie `support`, Schweregrad `warning`; Betreiber mit `content.access` öffnet das Zellen-Terminal als root **in der Zelle**; `metadata`: `operation`, `content`, `access_reason`, `as_root`, `name`; mit Kunden-, Abonnement-, Projekt- und Umgebungsbezug, für den Kunden im Zugriffsprotokoll sichtbar; `access_reason` und `as_root` stehen auf der Liste der kundentauglichen Metadaten).

## Modulschalter (HP-10)

- `module.enabled` / `module.disabled` (Kategorie `configuration`, Ressource `module`, `id` = Modulkennung; Control Plane; `metadata`: `module`, `default` (Standard der Neuinstallation)). Nur bei tatsächlicher Änderung; Daten werden dabei nie berührt.

## Feste Betreiberrollen und Passkey-Pflicht (HP-10)

- Rollen werden nicht mehr angelegt oder gelöscht: `operator.role.created` und `operator.role.deleted` werden nicht mehr erzeugt (ältere Einträge bleiben lesbar). `operator.role.updated` (Ressource `operator_role`, `id` = `support|technician|readonly`) trägt `added` und `removed` (Fähigkeiten); `operator.role.assigned` unverändert.
- Die Berechtigungen der festen Rollen liegen als JSON in `system_settings.operator_role_caps` (`{"technician": ["…"]}`); fehlt ein Eintrag, gilt der Auslieferungszustand (`OperatorRoles::defaultCapabilities`). `administrator` ist nicht einstellbar (kein Aussperren); `content.access`, `operator.team.manage` und `system.purge` gehören nur dem Administrator.
- **Migration `Version20270101000200`:** Betreiber einer eigenen Rolle wechseln in die größte feste Rolle (`support`, dann `technician`, dann `readonly`), deren Auslieferungsrechte vollständig in der eigenen Rolle enthalten sind; nie `administrator`, nie mehr Rechte als vorher (was die feste Rolle nicht kennt, z. B. `content.access`, entfällt). Passt keine feste Rolle, bleibt der Betreiber auf der eigenen Rolle, die als eingefrorene Altrolle erhalten bleibt (`legacy: true`, nicht änderbar, nicht neu zuweisbar). Es wird nichts gelöscht; die Migration ist wiederholbar.
- Passkey-Pflicht für Betreiber: bis ein Betreiber einen Passkey hat, antworten alle Operationen außer `getMe`, `getPasskeyRegistrationOptions`, `registerPasskey`, `listPasskeys`, `getMfaStatus`, `reauth`, `getReauthPasskeyOptions` und `logout` mit `403 auth.passkey_enrolment_required` (Sitzungen und API-Token). Wer schon einen Passkey hat, merkt nichts; der letzte Passkey eines Betreibers lässt sich nicht löschen (`409 auth.operator_passkey_required`). Abschaltbar nur über die Umgebung (`NEXUS_OPERATOR_PASSKEY_REQUIRED=0`: Dev-Stack mit Demo-Anmeldungen und Tests). Ereignisse unverändert: `passkey.registered`, `passkey.deleted`.
