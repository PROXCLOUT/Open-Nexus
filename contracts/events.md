# Vertrag: Ereigniskatalog

**Eine Liste** für drei Verbraucher: Benachrichtigungen (Posteingang, E-Mail), ausgehende Webhooks ([webhooks.md](webhooks.md)) und Auslöser von Automatisierungen (`trigger.type: event`, [ADR-0008](../docs/decisions/adr-0008-automation-engine.md)). Ein Ereignis wird einmal ausgelöst und von allen drei Verbrauchern gelesen. Neues Ereignis = neue Zeile hier, Übersetzungen in allen vier Sprachen ([i18n.md](i18n.md)) und ein Test.

## Form

```json
{ "key": "service.health_failed", "params": { "service": "shop-web", "subscription": "Shop" },
  "severity": "warning", "ids": { "customerId": "01J…", "subscriptionId": "01J…", "serviceId": "01J…" }, "time": "2026-11-23T08:00:00Z" }
```

- `key`: Punktnotation `bereich.ereignis`; passt zu Mustern wie `service.*` oder `*`.
- `params`: sprachneutrale Werte, nie fertige Sätze. Namen sind **Anzeigewerte** (`service`, `subscription`, `customer`, `node`, `hostname`, `automation`); technische Details (`code`, `reason`, `detail`) nur für Betrieb/Entwickler anzeigen.
- `ids`: IDs der betroffenen Ressourcen (`customerId`, `subscriptionId`, `serviceId`, `domainId`, `backupId`, `nodeId`, `automationId`, `runId`, `approvalId`). Sie stehen in Webhooks unter `data.ids`, in Automatisierungen als `trigger.params.<name>` (zusammen mit `params`; bei Namenskonflikt gewinnt `params`) und in der Benachrichtigung als `customerId`/`subscriptionId`.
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
| `update.auto_scheduled` | `version`, `start` | `info` | operator | Wartungsplaner | `/system/updates` |
| `maintenance.scheduled` | `start` | `info` | customer (je Abonnement) | Wartungsplaner | `/subscriptions/{id}` |
| `cell.drift` | `name`, `desired`, `actual` | `warning` | operator | Reconciler | `/system/cells` |
| `node.joined` | `node` | `info` | operator | Node-Registrierung (Schritt 6, nexusd-ops.md) | `/system/nodes` |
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
| `subscription.moved` | `subscription`, `node` | `info` | – | Job `subscription.move` |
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
| `domain.verified` | `hostname` | `info` | customer | Job `domain.verify` | `/domains/{id}` |
| `domain.verification_failed` | `hostname` | `warning` | customer | TXT-Nachweis nach 7 Tagen nicht gefunden | `/domains/{id}` |
| `domain.certificate_failed` | `hostname` | `warning` | customer, developer | Edge (ACME) | `/domains/{id}` |
| `backup.created` | `subscription`, `label`, `kind` | `info` | – | Job `backup.create` | `/subscriptions/{id}` |
| `backup.failed` | `subscription`, `label`, `code` | `critical` | customer, developer, operator | Job `backup.create` | `/subscriptions/{id}` |
| `backup.restore_test_failed` | `subscription`, `label`, `code` | `critical` | customer, developer, operator | Job `backup.restore_test` | `/subscriptions/{id}` |
| `backup.restore_tested` | `subscription`, `label` | `info` | – | Job `backup.restore_test` | `/subscriptions/{id}` |

## Hilfe, Automatisierungen

| Schlüssel | Parameter | Schweregrad | Zielgruppe | Ausgelöst von | Link |
|---|---|---|---|---|---|
| `help.request_created` | `subject`, `subscription`, `customer` | `info` | operator | neue Hilfeanfrage | `/help` |
| `help.request_updated` | `subject`, `status` (`open`, `in_progress`, `resolved`) | `info` | customer (Abonnement der Anfrage) | Antwort oder Statuswechsel; Status-Texte `help.status.*` | `/help` |
| `automation.run_failed` | `automation`, `run`, `step`, `code` | `warning` | owners der Automatisierung (`customer`/`developer` des Abonnements, plattformweit `operator`) | Lauf endet mit `failed` | `/automations/{id}/runs/{runId}` |
| `approval.requested` | `automation`, `approval`, `message` | `info` | customer, developer (Abonnement), plattformweit `operator`; nur Benutzer mit Fähigkeit `approval.decide` | Schritt `approval` | `/approvals` |

Zusätzlich löst die Automatisierungs-Engine selbst Ereignisse aus, auf die wiederum Automatisierungen hören dürfen: `automation.run_failed` (oben). Es gibt keine Ereignisse für erfolgreiche Läufe (Läufe sind über die API abrufbar); eine Automatisierung, die auf eigene Ereignisse lauscht, wird bei Rekursion nach Tiefe 3 abgebrochen (`automation.loop_detected`).

## Benachrichtigungstext

Jeder Schlüssel mit Zielgruppe hat `notification.<schlüssel>.subject` und `.body` im Control-Plane-Wörterbuch und einen UI-Text (`events.<schlüssel>`). Unbekannte Schlüssel fallen auf `notification.generic.*` zurück. Automatisierungs-Schritte `notify` senden den Schlüssel `automation.message` mit `{subject, message, automation}`: der Text stammt vom Besitzer der Automatisierung und wird nicht übersetzt.
