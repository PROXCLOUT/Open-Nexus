# Vertrag: Ereigniskatalog

**Eine Liste** für drei Verbraucher: Benachrichtigungen (Posteingang, E-Mail), ausgehende Webhooks ([webhooks.md](webhooks.md)) und Auslöser von Automatisierungen (`trigger.type: event`, [ADR-0008](../docs/decisions/adr-0008-automation-engine.md)). Ein Ereignis wird einmal ausgelöst und von allen drei Verbrauchern gelesen. Neues Ereignis = neue Zeile hier, Übersetzungen in allen vier Sprachen ([i18n.md](i18n.md)) und ein Test.

## Form

```json
{ "key": "service.health_failed", "params": { "service": "shop-web", "subscription": "Shop" },
  "severity": "warning", "ids": { "customerId": "01J…", "subscriptionId": "01J…", "serviceId": "01J…" }, "time": "2026-11-23T08:00:00Z" }
```

- `key`: Punktnotation `bereich.ereignis`; passt zu Mustern wie `service.*` oder `*`.
- `params`: sprachneutrale Werte, nie fertige Sätze. Namen sind **Anzeigewerte** (`service`, `subscription`, `customer`, `node`, `hostname`, `automation`); technische Details (`code`, `reason`, `detail`) nur für Betrieb/Entwickler anzeigen.
- `ids`: IDs der betroffenen Ressourcen (`customerId`, `subscriptionId`, `projectId`, `environmentId`, `serviceId`, `findingId`, `quarantineId`, `grantId`, `exceptionId`, `sessionId`, `extensionId`, `domainId`, `zoneId`, `certificateId`, `mailDomainId`, `mailServerId`, `mailboxId`, `packageId`, `terminalSessionId`, `sshUserId`, `backupId`, `nodeId`, `automationId`, `runId`, `approvalId`, `invoiceId`, `bulkId`, `integrationId`, `deliveryId`, `serviceAccountId`). Sie stehen in Webhooks unter `data.ids`, in Automatisierungen als `trigger.params.<name>` (zusammen mit `params`; bei Namenskonflikt gewinnt `params`) und in der Benachrichtigung als `customerId`/`subscriptionId`.
- `severity`: `info` | `warning` | `critical`.
- **Zielgruppe** (`audience`): `operator` (Betreiber), `customer` (Inhaber/Admins des Kunden), `developer` (Mitglieder des Abonnements mit Fähigkeit `service.deploy`). Mehrere sind möglich. `–` heißt: **nur Ereignis**, keine Benachrichtigung (nur Webhooks und Automatisierungen).
- **Sichtbarkeit:** Webhooks eines Abonnements und Automatisierungen eines Abonnements erhalten nur Ereignisse mit passender `subscriptionId`, nie Betreiber-Ereignisse ohne diese ID. Plattformweite Webhooks und Automatisierungen erhalten alle.

## Plattform und Betrieb

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `update.available` | `version`, `channel` | `info` | operator | Update-Prüfung | `/system/updates` |
| `update.security_available` | `version`, `channel` | `critical` | operator | Update-Prüfung | `/system/updates` |
| `update.applied` | `version`, `previous`, `rebootRequired` | `info` | operator | Job `system.update` | `/system/updates` |
| `update.failed` | `version`, `code` | `critical` | operator | Job `system.update` | `/system/updates` |
| `update.feed_invalid` | `channel`, `reason` | `warning` | operator | Update-Prüfung | `/system/updates` |
| `update.auto_scheduled` | `version`, `start` | `info` | operator | Wartungsplaner (Ankündigung vor dem Einspielen) | `/system/updates` |
| `update.postponed` | `until` | `info` | operator | `POST /system/updates/postpone` | `/system/updates` |
| `maintenance.scheduled` | `start` | `info` | customer (je Abonnement) | Wartungsplaner | `/subscriptions/{id}` |
| `cell.drift` | `name`, `desired`, `actual` | `warning` | operator | Reconciler | `/system/cells` |
| `node.joined` | `node` | `info` | operator | `node.activate` (Schritt 7, nexusd-ops.md „Node verbinden“) | `/system/nodes` |
| `node.admitted` | `node`, `fingerprint` | `info` | operator | `node.admit` (zweite Signatur) | `/system/nodes/{id}` |
| `node.revoked` | `node` | `warning` | operator | `node.revoke` | `/system/nodes/{id}` |
| `node.pin_mismatch` | `node`, `expected`, `found` (Fingerabdrücke) | `critical` | operator | Relay: Schlüssel eines aufgenommenen Nodes weicht ab; Node wird `offline`, nie stilles Übernehmen | `/system/nodes/{id}` |
| `node.join_proof_failed` | `node`, `attempt` | `warning` | operator | Erstkontakt: Beitrittsnachweis falsch (fremder Server unter der Adresse, abgelaufen, Versuche erschöpft) | `/system/nodes/{id}` |
| `node.rekeyed` | `node`, `fingerprint` | `warning` | operator | Worker hat seine Identität getauscht (`opennexus node rekey`); gilt als unbekannt bis zur erneuten Aufnahme (Phase 3, MN-31) | `/system/nodes/{id}` |
| `capacity.warning` | `node`, `resource`, `pct`, `allocated`, `allocatable` | `warning` | operator | Zuteilung eines Nodes erreicht `warnAtPct` ([capacity.md](capacity.md)); höchstens einmal je Node und Ressource und Tag | `/system/nodes/{id}` |
| `capacity.critical` | `node`, `resource`, `pct`, `allocated`, `allocatable` | `critical` | operator | Zuteilung erreicht 100 % der zuteilbaren Kapazität (nur mit Ausnahme möglich oder durch geänderte Einstellungen) | `/system/nodes/{id}` |
| `node.offline` | `node`, `reason` (`unreachable`, `key_mismatch`) | `critical` | operator | Node-Überwachung | `/system/nodes` |
| `node.recovered` | `node` | `info` | operator | Node-Überwachung | `/system/nodes` |
| `ai.provider_unreachable` | `provider`, `code` | `warning` | operator | Anbieter-Prüfung | `/system/ai` |

`maintenance.scheduled` ist die Ausnahme der Betreiber-Ereignisse: Zielgruppe `customer`, kundentauglicher Text ohne Fachwörter.

## Abonnements und Kunden

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von |
|---|---|---|---|---|
| `customer.suspended` | `customer` | `warning` | customer | Job `customer.suspend` |
| `customer.resumed` | `customer` | `info` | customer | Job `customer.resume` |
| `subscription.created` | `subscription` | `info` | – | Job `subscription.provision` |
| `subscription.suspended` | `subscription` | `warning` | customer | Job `subscription.suspend` |
| `subscription.resumed` | `subscription` | `info` | – | Job `subscription.resume` |
| `subscription.deleted` | `subscription` | `info` | – | Job `subscription.delete` |
| `project.created` | `project`, `subscription` | `info` | – | Job `project.create` |
| `project.pending_deletion` | `project`, `purgeAfter` | `warning` | customer | Job `project.delete` (Markieren, Karenzzeit) |
| `project.purged` | `project` | `info` | – | Job `project.purge` |
| `project.moved` | `project`, `node` | `info` | – | Job `project.move` |
| `environment.created` | `project`, `environment`, `kind` | `info` | – | Job `environment.create` |
| `environment.promoted` | `project`, `environment` | `info` | developer | Job `environment.promote` |
| `environment.pending_deletion` | `project`, `environment`, `purgeAfter` | `warning` | customer, developer | Job `environment.delete` |
| `subscription.quota_exceeded` | `subscription`, `resource` (`cpu`, `memoryMB`, `diskGB`, `services`, `domains`, `databases`), `used`, `limit` | `warning` | customer, developer, operator | Messung / Limit-Prüfung (einmal je Ressource und 24 h) |
| `subscription.ai_quota_warning` | `subscription`, `used`, `quota`, `month` | `warning` | customer, developer | KI-Gateway bei 80 % des Monatskontingents |
| `subscription.ai_quota_exceeded` | `subscription`, `used`, `quota`, `month` | `critical` | customer, developer, operator | KI-Gateway bei 100 % (weitere Anfragen: `429 ai.quota_exceeded`) |

`subscription.ai_quota_exceeded` ist die KI-Variante von `subscription.quota_exceeded`.

## Services, Deployments, Domains, Sicherungen

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `service.health_failed` | `service`, `subscription`, `detail` | `warning` | customer, developer | Gesundheitsprüfung (nach 3 Fehlschlägen in Folge) | `/services/{id}` |
| `service.health_recovered` | `service`, `subscription` | `info` | – | Gesundheitsprüfung | `/services/{id}` |
| `service.deployed` | `service`, `subscription`, `revision` | `info` | developer | Job `service.deploy` | `/services/{id}` |
| `service.deploy_failed` | `service`, `subscription`, `code` | `warning` | developer | Job `service.deploy` | `/services/{id}` |
| `service.deploy_rolled_back` | `service`, `subscription`, `state` (Fehlerzustand, [error-states.md](error-states.md)) | `warning` | customer, developer | Job `service.deploy`: Prüfung oder Beobachtungszeit fehlgeschlagen, alte Version läuft weiter | `/services/{id}` |
| `stack.deployed` | `stack`, `commit`, `outcome` (`switched`) | `info` | – | Job `stacks.deploy` (nie Env oder Variablen) | `/stacks/{id}` |
| `stack.deploy_failed` | `stack`, `code` | `warning` | operator | Job `stacks.deploy` scheitert oder nexusd rollt zurück | `/stacks/{id}` |
| `stack.approval_missing` | `stack`, `reason` | `warning` | operator | `stack.inspect` oder Deploy: `stack.not_approved` oder `stack.ref_not_allowed` (höchstens einmal je Stunde); der Text weist auf `sudo opennexus stacks approve` hin | `/stacks/{id}` |
| `stack.host_key_mismatch` | `stack` | `critical` | operator | der Host-Key von github.com passt nicht zum Pin in nexusd (höchstens einmal je Stunde) | `/stacks/{id}` |
| `domain.verified` | `hostname` | `info` | customer | Job `domain.verify` | `/domains/{id}` |
| `domain.renamed` | `oldHostname`, `hostname` | `info` | customer | Job `domain.rename` | `/domains/{id}` |
| `domain.verification_failed` | `hostname` | `warning` | customer | TXT-Nachweis nach 7 Tagen nicht gefunden | `/domains/{id}` |
| `domain.certificate_failed` | `hostname` | `warning` | customer, developer | Edge (ACME) | `/domains/{id}` |
| `domain.temporary_issued` | `hostname` | `info` | – | `issueTemporaryAddress` (ADR-0019) | `/services/{id}` |
| `domain.temporary_expiring` | `hostname`, `expiresAt` | `warning` | customer, developer | Reconcile: 24 Stunden vor `Domain.expiresAt` einer temporären Adresse (einmal je Ablaufzeit) | `/services/{id}` |
| `domain.temporary_expired` | `hostname` | `info` | customer, developer | Reconcile: `expiresAt` erreicht, Route entfernt, Adresse gelöscht | `/services/{id}` |
| `server_domain.connected` | `hostname`, `node` | `info` | operator | Job `serverdomain.connect`: Platzhalter-Eintrag und Zertifikat bereit (ADR-0019) | `/system/nodes/{id}` |
| `server_domain.disconnected` | `hostname` | `info` | – | Job `serverdomain.disconnect` | `/system/nodes/{id}` |
| `server_domain.unhealthy` | `hostname`, `reason` (`record_missing`\|`certificate`\|`verification_failed`) | `warning` | operator | Gesundheitsprüfung (Reconcile, `checkServerDomain`) oder Verbinden-Job: Platzhalter-Eintrag fehlt, Zertifikat fehlgeschlagen oder Nachweis nach 7 Tagen nicht gefunden | `/system/nodes/{id}` |
| `backup.created` | `subscription`, `label`, `kind` | `info` | – | Job `backup.create` | `/subscriptions/{id}` |
| `backup.failed` | `subscription`, `label`, `code` | `critical` | customer, developer, operator | Job `backup.create` | `/subscriptions/{id}` |
| `backup.restore_test_failed` | `subscription`, `label`, `code` | `critical` | customer, developer, operator | Job `backup.restore_test` | `/subscriptions/{id}` |
| `backup.crash_consistent` | `subscription`, `label` | `info` | developer | Job `backup.create` ohne Datenbank-Haken (`consistency: crash`) | `/backups` |
| `backup.restore_tested` | `subscription`, `label` | `info` | – | Job `backup.restore_test` | `/subscriptions/{id}` |

## Hilfe, Automatisierungen

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `help.request_created` | `subject`, `subscription`, `customer` | `info` | operator | neue Hilfeanfrage | `/help` |
| `help.request_updated` | `subject`, `status` (`open`, `in_progress`, `resolved`) | `info` | customer (Abonnement der Anfrage) | Antwort oder Statuswechsel; Status-Texte `help.status.*` | `/help` |
| `automation.run_failed` | `automation`, `run`, `step`, `code` | `warning` | owners der Automatisierung (`customer`/`developer` des Abonnements, plattformweit `operator`) | Lauf endet mit `failed` | `/automations/{id}/runs/{runId}` |
| `automation.message` | `subject`, `message`, `automation` (Text vom Besitzer, nicht übersetzt) | vom Schritt (`info`, `warning`, `critical`) | je nach Schritt `to`: `owners` = customer, `members` = customer + developer, `operators` = operator (plattformweit; dort auch bei `owners`/`members`) | Schritt `notify` | `/automations/{id}/runs/{runId}` |
| `approval.requested` | `automation`, `approval`, `message` | `info` | customer, developer (Abonnement), plattformweit `operator`; nur Benutzer mit Fähigkeit `approval.decide` | Schritt `approval` | `/approvals` |

Zusätzlich löst die Automatisierungs-Engine selbst Ereignisse aus, auf die wiederum Automatisierungen hören dürfen: `automation.run_failed` und `approval.requested` (oben) sowie `automation.message` des Schritts `notify`; sie tragen `params.depth` (Rekursionstiefe) und `ids.automationId`/`ids.runId`. Eine Automatisierung startet nie von einem Ereignis, das sie selbst ausgelöst hat. Es gibt keine Ereignisse für erfolgreiche Läufe (Läufe sind über die API abrufbar); eine Automatisierung, die auf eigene Ereignisse lauscht, wird bei Rekursion nach Tiefe 3 abgebrochen (`automation.loop_detected`).

## Sicherheit (Fortress)

Zielgruppe `customer` gilt nur für Ereignisse mit Kundenbezug; Schicht-Server-Ereignisse (`audit.*`, `node.*`) sind nur `operator`. Kundentexte nutzen die einfache Fassung (`notification.<schlüssel>.body.simple`). Sicherheitsereignisse unterhalb der Schwelle `SecurityDigest.immediateFrom` kommen gesammelt als Tagesübersicht (`notification.security.digest.*`). Gleiche Befunde werden zusammengefasst (kein zweites `finding.created`, sondern `occurrences`). Jedes Ereignis steht zusätzlich im Audit ([audit-events.md](audit-events.md)).

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `finding.created` | `title` (Schlüssel), `severity`, `rule`, `scope` | wie Befund | operator; customer/developer bei Schicht Abonnement/Projekt | Regelprüfung, Kundenmeldung | `/security/findings/{id}` |
| `finding.resolved` | `title`, `resolution` (`manual`, `remediated`, `auto_cleared`) | `info` | wie `finding.created` | Befund geschlossen | `/security/findings/{id}` |
| `finding.overdue` | `title`, `dueAt` | `warning` | owner des Befunds, operator | Fristüberschreitung | `/security/findings/{id}` |
| `policy.violation` | `rules` (Liste), `service`, `environment` | `warning` | developer | Deployment/Einstellung abgelehnt (Modus `enforce`) | `/services/{id}` |
| `policy.exception_created` | `rule`, `scope`, `expiresAt` | `warning` | operator, customer (Bereich betroffen) | `POST /system/policy-exceptions` | `/system/policy-exceptions` |
| `policy.exception_expired` | `rule`, `scope` | `info` | operator | Ablauf | `/system/policy-exceptions` |
| `quarantine.started` | `scope`, `name`, `reason` | `critical` | operator; customer, developer (Bereich) | Job `quarantine.start` | `/security/quarantines/{id}` |
| `quarantine.release_requested` | `scope`, `name` | `warning` | operator | Wiederherstellung fertig, wartet auf Freigabe | `/security/quarantines/{id}` |
| `quarantine.released` | `scope`, `name` | `info` | operator; customer, developer | Freigabe erteilt | `/security/quarantines/{id}` |
| `session.revoked` | `by` (`self`, `operator`, `quarantine`, `member_removed`), `device` | `info` | betroffener Benutzer | Sitzung beendet | `/me/sessions` |
| `login.suspicious` | `ip`, `country`, `device` | `warning` | betroffener Benutzer | neues Gerät/Land, Fehlversuchsserie | `/me/login-history` |
| `mfa.enabled` / `mfa.disabled` | – | `info` / `warning` | betroffener Benutzer; bei `disabled` auch customer-Inhaber | `/me/mfa` | `/me/security` |
| `passkey.registered` | `name` | `info` | betroffener Benutzer | `registerPasskey` | `/me/security` |
| `support_access.granted` | `scope`, `expiresAt`, `by` (`customer`, `operator`) | `warning` | customer (Inhaber/Admins) | `createSupportAccessGrant` | `/subscriptions/{id}/security` |
| `support_access.used` | `scope`, `content` (Typ), `count` | `info` | customer (gesammelt je Freigabe, höchstens stündlich) | jede Nutzung (Audit einzeln) | `/subscriptions/{id}/security` |
| `operator.content_access` | `scope`, `content` (Typ), `operator`, `operation` | `info` | customer (Inhaber/Admins), nur mit `security.notifyCustomerOnOperatorAccess` | jeder Zugriff eines Betreibers mit `content.access` auf Kundeninhalt ohne Freigabe (ADR-0021; Audit einzeln und immer) | `/subscriptions/{id}/security` |
| `support.impersonation_requested` | `operator`, `target`, `mode`, `reason` | `warning` | customer (Inhaber/Admins) | `createImpersonation` mit `pending_approval` ([support-access.md](support-access.md)) | `/subscriptions/{id}/security` |
| `support.impersonation_started` | `operator`, `target`, `mode`, `reason`, `expiresAt` | `warning` | customer, operator (ohne Benachrichtigung des Kunden bei `notifyCustomer: false`; die Support-Liste zeigt es immer) | `createImpersonation` (aktiv) bzw. Bestätigung | `/subscriptions/{id}/security` |
| `support.impersonation_ended` | `operator`, `target`, `mode`, `reason` (`ended`, `expired`, `revoked`, `denied`) | `info` | customer, operator | Ende, Ablauf, Widerruf | `/subscriptions/{id}/security` |
| `support_access.expired` / `support_access.revoked` | `scope` | `info` | customer | Ablauf bzw. Widerruf | `/subscriptions/{id}/security` |
| `audit.chain_broken` | `seq`, `reason` (`gap`, `hash_mismatch`, `rollback` = die Kette des Nodes ist kürzer oder anders als die übernommene (Protokoll gelöscht, gekürzt oder aus altem Stand wiederhergestellt), `unreachable` = der Node antwortet seit mehreren Runden nicht) | `critical` | operator | `verifyAudit`, Aufnahme nexusd-Kette | `/system/audit` |
| `audit.export_failed` | `reason`, `lagEvents` | `warning` | operator | Export, 3 Fehlschläge in Folge | `/system/audit` |
| `node.baseline_failed` | `node`, `checks` (Ids) | `critical` | operator | `node.baseline` | `/system/nodes` |
| `node.quarantined` | `node`, `reason` | `critical` | operator | Job `node.quarantine` | `/system/nodes` |
| `destructive.rate_limited` | `node`, `op` | `critical` | operator | nexusd-Ratenbegrenzung | `/system/nodes` |
| `approval.denied` | `op`, `reason` | `critical` | operator | nexusd weist zweite Signatur ab | `/system/audit` |
| `extension.update_available` | `extension`, `version`, `permissionsChanged` | `info` / `warning` | developer (Projekt) | Store-Überwachung | `/projects/{id}/extensions` |
| `extension.security_advisory` | `extension`, `version` | `critical` | developer | Store-Überwachung | `/projects/{id}/extensions` |
| `extension.revoked` | `extension`, `digest` | `critical` | developer, operator | zentraler Widerruf; Node schaltet ab | `/projects/{id}/extensions` |
| `extension.removed` | `extension`, `dataRetainedUntil` | `info` | developer | `removeExtension` | `/projects/{id}/extensions` |

Hinweise: `support_access.used` ist **nie unterdrückt** (nur gesammelt); für Kunden mit Stufe `enterprise` wird jede einzelne Nutzung als Ereignis zugestellt. Ereignisse der Schicht Server tragen keine `customerId`, daher erhalten Webhooks und Automatisierungen eines Abonnements sie nie.

## Software-Update-Center

Ergänzt `update.*` (Plattform) und `extension.update_available` (Erweiterungen); gilt für Laufzeiten, Datenbanken, App-Vorlagen und App-Pakete ([software-and-bulk.md](software-and-bulk.md)). Kundentexte einfach (`.simple`), ohne Versionsnummern als Hauptaussage. Ereignisse ohne `subscriptionId` (Betreiber-Sicht, plattformweite Zusammenfassung) erreichen keine Abonnement-Webhooks.

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `software.update_available` | `component`, `version`, `service`, `subscription`, `count` | `info` | customer, developer (gesammelt je Tag und Abonnement) | Update-Prüfung (`checkSoftwareUpdates`, planmäßig) | `/software` |
| `software.security_update_available` | `component`, `version`, `service`, `subscription` | `warning` | customer, developer, operator (Zusammenfassung) | Update-Prüfung, Sicherheitskennzeichen | `/software` |
| `software.update_auto_scheduled` | `component`, `version`, `service`, `subscription`, `start` | `info` | customer, developer | Wartungsplaner, `notifyDaysBefore` vor dem Einspielen | `/services/{id}` |
| `software.update_applied` | `component`, `from`, `to`, `service`, `subscription` | `info` | customer, developer | Kind-Job `software.update_item` | `/services/{id}` |
| `software.update_failed` | `component`, `version`, `service`, `subscription`, `code`, `rolledBack` | `warning` | customer, developer, operator | Kind-Job `software.update_item` (Zustandsprüfung oder Einspielen fehlgeschlagen; Rollback ist erfolgt) | `/services/{id}` |
| `software.eol_approaching` | `component`, `version`, `eolDate`, `service`, `subscription`, `daysLeft` | `warning` | customer, developer (je Abonnement, 180/90/30 Tage vorher) | EOL-Überwachung | `/software` |
| `software.eol_reached` | `component`, `version`, `eolDate`, `service`, `subscription` | `critical` | customer, developer, operator | EOL-Überwachung | `/software` |

### PHP

Patchstand und Sicherheitslage der PHP-Services ([security-ops.md](security-ops.md) Abschnitt 8, `GET /system/php`). EOL einer PHP-Version meldet `software.eol_reached` (Komponente `php`).

| Ereignis | Parameter | Schweregrad | Empfänger | Auslöser | Link |
|---|---|---|---|---|---|
| `php.vulnerable_version` | `service`, `version`, `cve`, `severity`, `fixedIn`, `subscription` | `critical` | customer, developer, operator | PHP-Prüfung (Wartungslauf, `POST /system/php/check`), einmal je Service und Patchstand | `/services/{id}` |
| `php.upgraded` | `service`, `from`, `to`, `subscription` | `info` | customer, developer | Job `php.apply` / `php.upgrade_bulk` | `/services/{id}` |
| `php.upgrade_failed` | `service`, `version`, `code`, `rolledBack`, `subscription` | `warning` | customer, developer, operator | Job `php.apply` (Zustandsprüfung fehlgeschlagen, Rollback versucht) | `/services/{id}` |

## Abrechnung (Connector)

Quelle: [billing.md](billing.md). Nur mit aktivem Abrechnungs-Connector. Kundentexte einfach und ohne Fachwörter („Ihre Zahlung ist fehlgeschlagen. Bitte prüfen Sie Ihr Zahlungsmittel.“); Beträge in `amount` sind kleinste Währungseinheit plus `currency`. `customer` = Inhaber und Admins des Kunden. Webhooks und Automatisierungen des Abonnements erhalten diese Ereignisse (haben `subscriptionId`), enthalten aber nie Anbieter-Schlüssel oder Kartendaten.

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `billing.payment_succeeded` | `subscription`, `customer`, `amount`, `currency`, `invoice` | `info` | – (nur Ereignis; den Beleg versendet der Anbieter) | verifizierter Webhook `invoice.paid` | `/customers/{id}/billing` |
| `billing.payment_failed` | `subscription`, `customer`, `amount`, `currency`, `invoice`, `attempt` | `warning` | customer, operator | verifizierter Webhook `invoice.payment_failed` | `/customers/{id}/billing` |
| `billing.past_due` | `subscription`, `customer`, `graceEndsAt` | `warning` | customer, operator (Erinnerungen zu `reminderDays` erneut an customer) | Statuswechsel nach `past_due` (Webhook/Abgleich) | `/customers/{id}/billing` |
| `billing.grace_ending` | `subscription`, `customer`, `graceEndsAt`, `daysLeft` | `critical` | customer, operator | Karenzplaner, `graceEndingNoticeDays` vor Ablauf | `/customers/{id}/billing` |
| `billing.suspended_for_nonpayment` | `subscription`, `customer` | `critical` | customer, operator | Job `subscription.suspend` mit `suspendedBy: billing`, nach aktivem Abgleich | `/subscriptions/{id}` |
| `billing.resumed` | `subscription`, `customer` | `info` | customer, operator | Job `subscription.resume` nach bestätigter Zahlung | `/subscriptions/{id}` |
| `billing.subscription_canceled` | `subscription`, `customer`, `endsAt` | `info` | customer, operator | Webhook/Abgleich `canceled` | `/customers/{id}/billing` |
| `billing.reconciliation_mismatch` | `subscription`, `customer`, `reason` (`status`, `plan_price`, `missing_event`, `unknown_object`), `expected`, `actual`, `provider` | `warning` | operator | Job `billing.reconcile`; erzeugt Befund (`source: billing`), **keine** automatische Sperre | `/security/findings/{id}` |

## Einstellungen und Sammelaktionen

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `settings.changed` | `section`, `by` | `info` | – (nur Ereignis; Audit hat die Einzelheiten) | `updateSystemSettingsSection` | `/system/settings` |
| `bulk.finished` | `resource`, `action`, `total`, `succeeded`, `skipped` | `info` | Auslöser der Sammelaktion | Eltern-Job `bulk.run` bzw. `software.update` ohne Fehler | `/bulk/operations/{id}` |
| `bulk.partially_failed` | `resource`, `action`, `total`, `succeeded`, `failed` | `warning` | Auslöser der Sammelaktion | Eltern-Job mit mindestens einem fehlgeschlagenen Element | `/bulk/operations/{id}` |

„Auslöser der Sammelaktion“ ist wie `session.revoked` eine Einzelperson (der Benutzer, der bestätigt hat), keine Rolle; `ids.bulkId` ist gesetzt.

## Integrationen und Dienstkonten

Quelle: [integrations.md](integrations.md). Ereignisse dieses Abschnitts tragen keine Nutzlast des Fremdsystems, nur Anzeigewerte (`integration` = Name der Integration) und technische Codes. Zielgruppe nur `operator`, da Integrationen Betreibersache sind ([ADR-0013](../docs/decisions/adr-0013-integrations.md)).

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `integration.delivery_received` | `integration`, `route`, `delivery`, `duplicate` | `info` | – (nur Ereignis; Zustellprotokoll hat die Einzelheiten) | angenommene Zustellung einer Route (nach Verifikation) | `/system/integrations/{id}/deliveries` |
| `integration.delivery_rejected` | `integration`, `route`, `reason` (`signature_invalid`, `timestamp_stale`, `ip_not_allowed`, `payload_too_large`, `payload_invalid`, `rate_limited`), `count` | `warning` | operator (gesammelt: höchstens eine Benachrichtigung je Route und Stunde mit `count`) | abgewiesene Zustellung | `/system/integrations/{id}/deliveries` |
| `integration.action_failed` | `integration`, `action`, `code`, `httpStatus` | `warning` | operator (höchstens eine je Aktion und Stunde) | ausgehende Aktion nach allen Wiederholungen fehlgeschlagen (`code`: `timeout`, `transport`, `http_<status>`, `auth_failed`, `url_forbidden`, `mapping_failed`) | `/system/integrations/{id}/actions/{key}` |
| `integration.disabled_after_failures` | `integration`, `failures` | `critical` | operator | 20 aufeinanderfolgende Fehler (ausgehend) oder Dauerfeuer abgewiesener Anfragen: automatischer Notschalter | `/system/integrations/{id}` |
| `service_account.token_created` | `serviceAccount`, `token`, `expiresAt`, `by` | `info` | operator | `createServiceAccountToken` | `/system/service-accounts/{id}` |
| `service_account.token_revoked` | `serviceAccount`, `token`, `by` | `info` | operator | `revokeServiceAccountToken` | `/system/service-accounts/{id}` |
| `service_account.token_expiring` | `serviceAccount`, `token`, `expiresAt`, `daysLeft` | `warning` | operator | Erinnerung `rotationReminderDays` vor Ablauf | `/system/service-accounts/{id}` |

**Dynamische Familie `integration.<integrationKey>.<routeKey>`:** Jede Route erzeugt bei einer angenommenen Zustellung ein Ereignis mit diesem Schlüssel. `params` = die vom Betreiber definierten, aus der Nutzlast gezogenen Parameter (nur Daten, nie Anweisung), `ids` = per `mapping.resolve` aufgelöste OpenNexus-IDs (`customerId`, `subscriptionId`, …) plus `integrationId`, `deliveryId`; Schweregrad aus `mapping.severity`; Zielgruppe `–`. Sichtbarkeit: plattformweite Automatisierungen und Webhooks erhalten es; Abonnement-Automatisierungen und -Webhooks nur, wenn `ids.subscriptionId` aufgelöst wurde und passt. Die Familie ist über `integration.*` abonnierbar, nicht über Ereignis-Abonnements derselben Integration (Schleifenschutz).

## Metriken

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `metrics.threshold_exceeded` | `scope`, `metric`, `value`, `threshold`, `name` (Anzeigename des Bereichs), `duration` (Sekunden, über die der Schwellwert anhielt) | `warning` | – (nur Ereignis; für Automatisierungen und Webhooks, optional, je Bereich abschaltbar) | Metrik-Auswertung (contracts/metrics.md), Schwellwert für mindestens `duration` überschritten, höchstens einmal je Bereich/Metrik/Stunde | `/metrics` |

## Benachrichtigungstext

Jeder Schlüssel mit Zielgruppe hat `notification.<schlüssel>.subject` und `.body` im Control-Plane-Wörterbuch und einen UI-Text (`events.<schlüssel>`). Unbekannte Schlüssel fallen auf `notification.generic.*` zurück. Automatisierungs-Schritte `notify` senden den Schlüssel `automation.message` mit `{subject, message, automation}`: der Text stammt vom Besitzer der Automatisierung und wird nicht übersetzt.

## Hosting: DNS, Zertifikate, Mail, Laufzeiten, Dateien, Terminal, SSH, Bibliothek, Ingress

ADR-0014/0015. Zielgruppe `–` = nur Ereignis. Parameter: Anzeigewerte (`hostname`, `domain`, `node`, `provider`), technische Gründe nur als `reason`/`code`.

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von |
|---|---|---|---|---|
| `dns.zone_created` | `domain` | `info` | – | Job `dns.zone_create` |
| `dns.zone_deleted` | `domain` | `info` | – | Job `dns.zone_delete` |
| `dns.delegation_mismatch` | `domain`, `expected`, `found` | `warning` | customer, developer | Zonenprüfung: Nameserver beim Registrar weichen ab (höchstens einmal je Zone und 24 h) |
| `dns.dnssec_ds_missing` | `domain` | `warning` | customer | DNSSEC an, DS-Eintrag fehlt beim Registrar nach 24 h |
| `dns.sync_lag` | `domain`, `node`, `lagSeconds` | `warning` | operator | Seriennummer eines Sekundär-Nodes hinkt über `settings.dns`-Schwelle (Standard 5 min) hinterher |
| `dns.sync_failed` | `domain`, `node`, `code` | `critical` | operator | Abgleich Primär/Sekundär oder Anbieter-API schlägt wiederholt fehl |
| `dns.provider_error` | `provider`, `code` | `warning` | operator | Anbieter-Prüfung (Token ungültig, API nicht erreichbar) |
| `certificate.issued` | `hostname`, `issuer` | `info` | – | Job `certificate.issue` |
| `certificate.renewed` | `hostname`, `notAfter` | `info` | – | Job `certificate.renew` |
| `certificate.issue_failed` | `hostname`, `issuer`, `reason` (`dns_not_pointing`, `rate_limited`, `caa_forbids`, `dns01_failed`, `unreachable`, `other`) | `warning` | customer, developer | Ausstellung schlägt fehl (höchstens einmal je Host und 24 h) |
| `certificate.expiring` | `hostname`, `notAfter`, `days` | `warning` | customer, developer | Erneuerung scheitert, Ablauf in ≤ 14 Tagen (und bei eigenen Zertifikaten in ≤ 30) |
| `certificate.expired` | `hostname` | `critical` | customer, developer, operator | Zertifikat abgelaufen |
| `mail.server_offline` | `server`, `node` | `critical` | operator | Überwachung des Mail-Servers |
| `mail.rdns_mismatch` | `server`, `ip`, `expected`, `found` | `warning` | operator | PTR-Prüfung |
| `mail.port25_blocked` | `server` | `critical` | operator | Selbsttest: Port 25 ein- oder ausgehend nicht erreichbar |
| `mail.queue_growing` | `server`, `deferred`, `oldestAgeSeconds` | `warning` | operator | Warteschlange wächst über Schwelle |
| `mail.replication_lag` | `server`, `peer`, `lagSeconds` | `warning` | operator | Dovecot-Replikation hinkt hinterher |
| `mail.replication_failed` | `server`, `peer`, `code` | `critical` | operator | Replikation bricht ab |
| `mail.domain_enabled` | `domain` | `info` | – | Job `mail.domain_enable` |
| `mail.deliverability_degraded` | `domain`, `check` (`spf`, `dkim`, `dmarc`, `mx`, `ptr`, `blacklist`, `tls`), `status` | `warning` | customer, developer, operator | Ampel wechselt auf gelb/rot (höchstens einmal je Domain, Prüfung und 24 h) |
| `mail.blacklisted` | `domain`, `ip` | `critical` | customer, operator | Blacklist-Treffer der Versand-IP (Name der Liste nur Betreiber) |
| `mail.dkim_rotated` | `domain`, `selector` | `info` | – | Job `mail.dkim_rotate` |
| `mail.mailbox_over_quota` | `address`, `usedMB`, `quotaMB` | `warning` | customer | Belegung ≥ 95 % (einmal je Postfach und 24 h) |
| `mail.mailbox_sending_blocked` | `address`, `reason` (`rate_limit`, `abuse`) | `critical` | customer, operator | Versandlimit/Missbrauchssperre greift |
| `package.install_failed` | `name`, `service`, `code` | `warning` | developer | Job `package.install` |
| `package.vulnerability_found` | `name`, `version`, `severity`, `count` | `warning` (ab `high`: `critical`) | developer, customer | Neuer OSV-Fund an einem installierten Paket |
| `store.item.published` | `item`, `version` | `info` | operator | Job `store.item_publish` |
| `store.item.disabled` | `item`, `installations` | `info` | operator | Job `store.item_disable` |
| `store.item.deleted` | `item` | `info` | operator | Job `store.item_delete` |
| `store.script.run_failed` | `item`, `version`, `phase`, `project`, `exitCode` | `warning` | operator, developer | Skript bei Installation, Update, Entfernen oder Testlauf endet mit Fehler (Ausgabe im Job, nie im Ereignis) |
| `store.source_unreachable` | `source`, `code` | `warning` | operator | Quellenprüfung/-abgleich |
| `ingress.tunnel_down` | `node` | `critical` | operator | Tunnel ohne Verbindung > 2 min |
| `ingress.tunnel_recovered` | `node` | `info` | operator | Tunnel wieder verbunden |
| `platform_cell.updated` | `role`, `node`, `version` | `info` | operator | `platform.cell.ensure` mit neuer Version |
| `files.saved` | `path`, `service`, `snapshotId` | `info` | – | `PUT …/files/content` (nur Ereignis für Automatisierungen; kein Inhalt) |
| `image.approval_missing` | `job` | `warning` | operator | Ein Auftrag scheitert mit `image.not_approved`: das Image einer Store-Vorlage ist auf dem Server nicht freigegeben (einmal je Auftrag; Link: Store-Verwaltung) |
| `image.pulled` | `service`, `digest` | `info` | operator | Pull eines Dienst-Images abgeschlossen (nexusd `image.pulled`; nie Env) |
| `service.image_updated` | `service`, `from`, `to` (Digests) | `info` | customer | neuer Digest ausgerollt (`workload.deploy`, Revision; bei `rolled_back` stattdessen `service.deploy_rolled_back`) |
| `terminal.session_started` | `environment`, `user`, `recording` | `info` | – | `POST …/terminal-sessions` (bei Betreibern in Freigabe: zusätzlich Hinweis an den Kunden `support_access.used`) |
| `terminal.session_ended` | `environment`, `user`, `reason`, `minutes` | `info` | – | Sitzungsende |
| `ssh.key_added` | `environment`, `username`, `fingerprint` | `info` | customer | SSH-Benutzer/Schlüssel hinzugefügt |
| `ssh.key_removed` | `environment`, `username`, `fingerprint` | `info` | customer | Schlüssel entfernt |
| `cron.job_failed` | `job`, `environment`, `exitCode` | `warning` | customer, developer | Lauf eines Cron-Jobs mit `notifyOnFailure` endet mit Exit-Code ≠ 0 (auch Zeitüberschreitung, 124) |

Laufzeiten: EOL-Hinweise für PHP und Node.js nutzen die bestehenden Ereignisse `software.eol_approaching` und `software.eol_reached` (Komponenten `php`, `node`). Drift einer Plattformzelle: bestehendes `cell.drift`.

Compose-Stacks (ADR-0030, Phase 2, alle nur für Betreiber, Zeilen in der Tabelle oben): `stack.deployed`, `stack.deploy_failed`, `stack.approval_missing`, `stack.host_key_mismatch`. Neue `ids`: `stackId`.

## Sicherheits-Betrieb: WAF, Einbruchsabwehr, Schadsoftware, WordPress, Sicherungen, Überwachung, Schwachstellen, Lagezentrum

ADR-0016. Neue `ids`: `domainId`, `scanId`, `scheduleId`, `installId` (WordPress), `backupPolicyId`, `backupTargetId`, `monitorId`, `incidentId`, `alertRuleId`, `locationId`, `cveId` (Zeichenkette, CVE oder primäre Kennung). IPs in Parametern nur **maskiert** (`ipMasked`) für Kunden, nie in Ereignissen mit Zielgruppe `customer` im Klartext. Weiterer Hinweis: höchstens einmal je Bereich und Regel/Quelle und Stunde, wo „gedrosselt“ steht.

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `waf.attack_spike` | `domain`, `blocked`, `baseline`, `windowMinutes` | `warning` | customer, developer, operator | WAF-Zähler über `settings.waf.spikeAlert` (gedrosselt 1/h je Domain) | `/domains/{id}` |
| `waf.rules_invalid` | `rule`, `reason` | `warning` | operator | eigene Regel lässt sich nach CRS-Update nicht mehr laden (Regel wird deaktiviert) | `/system/waf` |
| `intrusion.ban_spike` | `node`, `bans`, `windowMinutes` | `warning` | operator | `settings.intrusionPrevention.banSpikeAlert` (gedrosselt 1/h) | `/system/intrusion-prevention` |
| `intrusion.engine_unhealthy` | `node`, `engine` | `critical` | operator | Engine antwortet nicht | `/system/intrusion-prevention` |
| `malware.found` | `scope`, `count`, `scan`, `signature` (nur Betreiber/Entwickler) | `critical` (ab Schwelle `warning`) | customer, developer, operator | Job `malware.scan` mit Funden (nicht erlaubnislistet) | `/malware/scans/{id}` |
| `malware.scan_failed` | `scope`, `code` | `warning` | customer, developer, operator | Scan `failed` oder unvollständig über `warnSkippedPercent` | `/malware/scans/{id}` |
| `malware.signatures_outdated` | `node`, `ageHours` | `warning` | operator | Signaturstand älter als `signatures.maxAgeHours` | `/system/malware` |
| `malware.report_exported` | `scan`, `format` | `info` | – | `exportMalwareScanReport` | `/malware/scans/{id}` |
| `wordpress.update_available` | `site`, `core`, `plugins`, `themes`, `security` | `info` (bei `security: true`: `warning`) | customer, developer | `wordpress.scan` (täglich gebündelt) | `/environments/{id}/wordpress` |
| `wordpress.vulnerable_plugin` | `site`, `plugin`, `version`, `severity`, `fixedIn`, `cveId` | `warning` (ab `high`: `critical`) | customer, developer | Abgleich mit Schwachstellen-Quellen | `/vulnerabilities/{cveId}` |
| `wordpress.updated` | `site`, `count`, `failed` | `info` | customer, developer | Job `wordpress.update` erfolgreich (Zustandsprüfung bestanden) | `/environments/{id}/wordpress` |
| `wordpress.update_failed` | `site`, `code`, `rolledBack` (`yes`/`no`) | `warning` | customer, developer | Job `wordpress.update` scheitert; bei fehlgeschlagener Zustandsprüfung wurde aus der Sicherung zurückgesetzt | `/environments/{id}/wordpress` |
| `backup.policy_failed` | `policy`, `target`, `code`, `consecutive` | `critical` | customer, developer, operator | Job `backup_policy.run` scheitert (bei 2. Fehlschlag in Folge, danach täglich) | `/backup-policies/{id}` |
| `backup_target.unreachable` | `target`, `code` | `critical` | operator | Rechte-/Erreichbarkeitsprüfung oder Sicherung scheitert am Ziel | `/system/backup-targets/{id}` |
| `backup_target.can_delete_warning` | `target`, `credentialClass` | `warning` | operator | `testBackupTarget`: Alltags-Zugangsdaten können löschen (N5) | `/system/backup-targets/{id}` |
| `backup.rule321_violated` | `policy`, `missing` (`copies`, `locations`, `offsite`) | `warning` | customer (Bereich), developer, operator | Bewertung der Richtlinie, gedrosselt 1/Tag | `/backup-policies/{id}` |
| `backup.restore_test_overdue` | `policy`, `days` | `warning` | developer, operator | kein bestandener Restore-Test innerhalb von 2 × Frequenz | `/restore-tests` |
| `monitor.down` | `monitor`, `target`, `since`, `locations` | `critical` | customer, developer, operator (Plattformziele nur operator) | Mehrheit der Standorte meldet `down` (nach `failuresBeforeDown`) | `/incidents/{id}` |
| `monitor.up` | `monitor`, `target`, `downSeconds` | `info` | wie `monitor.down` | Wiederherstellung | `/incidents/{id}` |
| `monitor.tls_expiring` | `monitor`, `host`, `days` | `warning` | customer, developer | `tls_expiry`-Monitor | `/monitors/{id}` |
| `monitor.location_silent` | `location`, `minutes` | `warning` | operator | Prüf-Agent meldet nicht | `/system/monitoring/locations` |
| `alert.fired` | `rule`, `severity`, `value`, `threshold`, `scope` | wie Regel | je `channels` der Regel (Benachrichtigung nur an Kanäle der Regel) | Alarmregel erfüllt | `/incidents/{id}` |
| `alert.resolved` | `rule`, `durationSeconds` | `info` | wie `alert.fired` | Bedingung wieder erfüllt | `/incidents/{id}` |
| `vulnerability.new_critical` | `cveId`, `component`, `count`, `kev`, `epss` | `critical` | operator; customer/developer (Bereich betroffen) | Abgleich findet neue kritische Schwachstelle (KEV: auch bei Schweregrad `high`) | `/vulnerabilities/{cveId}` |
| `vulnerability.kev_affected` | `cveId`, `component`, `count`, `dueDate` | `critical` | operator; customer/developer (Bereich betroffen) | betroffene Komponente mit Eintrag im CISA-KEV-Katalog; **immer sofort**, nie im Digest | `/vulnerabilities/{cveId}` |
| `vulnerability.digest` | `new`, `critical`, `kev`, `fixed`, `period` | `info` | je Benutzer nach `GET /me/vulnerability-digest` | täglich/wöchentlich; entfällt ohne Neues (`skipIfEmpty`) | `/vulnerabilities` |
| `vulnerability.feed_failed` | `source`, `code`, `hours` | `warning` | operator | Quelle länger als 2 Zyklen nicht abgleichbar | `/system/vulnerability-feeds` |
| `vulnerability.risk_accepted` | `cveId`, `scope`, `expiresAt` | `warning` | operator, customer (Bereich) | `acceptVulnerabilityRisk` | `/system/policy-exceptions` |
| `security.anomaly_detected` | `kind`, `target`, `metric`, `value`, `baseline` | `warning` (kritisch bei `capacity`/Ausfall) | operator; customer (eigene Ziele, Arten `traffic_spike`, `error_rate`) | Auffälligkeits-Erkennung (gedrosselt 1/h je Art und Ziel) | `/security/anomalies` |
| `security.situation_report_ready` | `range`, `highlights`, `model` | `info` | operator | `autoEveryMinutes` oder `createSituationReport` (nur wenn automatisch erzeugt) | `/security/situation-report` |

Hinweise: `waf.blocked`, `waf.detected`, `ips.banned`, `ips.unbanned`, `login.failed_burst`, `cert.expiring` sind **Typen des Live-Stroms** (`GET /security/live`, Schema `LiveEvent`), keine Benachrichtigungen; Hochfrequenz-Ereignisse erzeugen weder Posteingang noch Webhooks, nur die oben genannten Spitzen-Ereignisse. `cert.expiring` im Strom entspricht dem bestehenden `certificate.expiring`.
