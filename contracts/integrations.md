# Vertrag: Integrationen und Dienstkonten

Quelle: [ADR-0013](../docs/decisions/adr-0013-integrations.md). Schemas und Operationen: [openapi.yaml](openapi.yaml), Tag `Integrations`. Fähigkeiten: `integration.read|manage`, `serviceaccount.read|manage` (nur Betreiber; Matrix in [control-plane.md](../docs/architecture/control-plane.md)). Ereignisse: [events.md](events.md); Audit: [audit-events.md](audit-events.md).

Eine **Integration** ist ein vom Betreiber definierter, codefreier Connector, den die Control Plane selbst ausführt (kein Kundencode). Sie besteht aus:

| Teil | Zweck | API |
|---|---|---|
| Verbindung | `baseUrl`, Authentifizierung, Standard-Header, Zeitlimits, Rate-Limit, Notschalter | `/system/integrations` |
| Geheimnisse | write-only, per Name referenziert | `/system/integrations/{id}/secrets/{name}` |
| Eingehende Routen | „Custom Routes“: Fremdsystem ruft OpenNexus, daraus entsteht ein Ereignis | `…/routes`, `POST /hooks/i/{integrationKey}/{routeKey}` |
| Zustellprotokoll | jede eingehende Anfrage, auch abgewiesene | `…/deliveries` |
| Ausgehende Aktionen | „Custom-API-Abfragen“: benannte, parametrisierte Anfragen | `…/actions` |
| Ereignis-Abonnements | OpenNexus-Ereignisse an das Fremdsystem schicken | `…/subscriptions` |
| Datenkarten | Hub-Modus: Daten des Fremdsystems im Kundenkontext anzeigen | `…/cards`, `GET /cards` |
| Externe Kennungen | `externalRefs` an Kunde, Abonnement, Projekt, Service, Domain | `/external-refs/*` |
| Portal-Anmeldung | kurzlebige signierte Assertion für Deep Links | `POST /integrations/{id}/sso-link` |
| Dienstkonten | nicht-menschliche Identitäten, die OpenNexus aufrufen | `/system/service-accounts` |

Die Logik (wenn dies, dann das) liegt in **Automatisierungen** ([ADR-0008](../docs/decisions/adr-0008-automation-engine.md)): Auslöser `integration_route`, Schritte `integration_action`, `lookup_ref`.

## 1. Verbindung

- `key`: `^[a-z][a-z0-9_]{1,30}$`, unveränderlich; Teil der URL und des Ereignisschlüssels.
- `baseUrl`: nur `https`. SSRF-Schutz wie bei Webhooks ([webhooks.md](webhooks.md)): private, Loopback-, Link-Local-, reservierte Bereiche (inkl. IPv4-mapped IPv6, 100.64.0.0/10) werden mit `422 integration.url_forbidden` abgelehnt; die Prüfung wird bei **jedem Aufruf** wiederholt, verbunden wird nur mit der geprüften IP (kein DNS-Rebinding), Weiterleitungen werden nie verfolgt. `egressAllowlist` nennt zusätzliche Hostnamen (z. B. `tokenUrl`); leer = nur der Host von `baseUrl`. Nur Entwicklung: `NEXUS_WEBHOOK_ALLOW_PRIVATE=1` gilt auch hier (in `prod` wirkungslos).
- `auth.type`:

| Typ | Wirkung | Pflichtfelder |
|---|---|---|
| `none` | keine Anmeldung | – |
| `api_key` | Schlüssel als Header oder Query-Parameter | `secretRef`, `in` (`header`\|`query`), `name` |
| `bearer` | `Authorization: Bearer <secret>` | `secretRef` |
| `basic` | `Authorization: Basic …` | `username`, `secretRef` |
| `oauth2_client_credentials` | Token holen (`grant_type=client_credentials`), bis kurz vor Ablauf zwischenspeichern, bei 401 einmal erneuern | `tokenUrl`, `clientId`, `secretRef`, optional `scopes` |
| `hmac` | ausgehende Anfrage signieren: HMAC über `signedParts` (in Reihenfolge, getrennt durch `\n`; `method`, `path`, `query`, `timestamp`, `body`), Ergebnis im Header `header` im `signatureFormat`; bei `timestamp` zusätzlich Header `X-Nexus-Timestamp` | `algorithm`, `header`, `signedParts`, `secretRef` |

- **Geheimnisse sind write-only:** `PUT /system/integrations/{id}/secrets/{name}` (`x-reauth`) mit `value` oder `generate: true` (Wert nur in dieser Antwort). Lesen zeigt nur `set`, Zeitpunkte und Verwendung, auch kein Präfix. Eine Integration lässt sich nur einschalten, wenn alle referenzierten Geheimnisse gesetzt sind (`409 integration.secret_missing`). Änderungen an `baseUrl`, `egressAllowlist`, `auth` verlangen `x-reauth` (bedingt).
- `defaultHeaders`: Werte dürfen `{{secret:NAME}}` enthalten; nie `Authorization`, `Cookie`, `Host`.
- `timeoutSeconds` (1–30, Standard 10), `rateLimit.outboundPerMinute` (Standard 60, gemeinsam für Aktionen, Abonnements, Karten), Antwortgrenze je Aktion (`responseMaxBytes`, höchstens 1 MiB).
- `status`: `{state: unknown|ok|error|disabled, lastCheckAt, lastSuccessAt, lastError{code,params,at}, consecutiveFailures, diagnosis}` ([error-states.md](error-states.md)). `POST …/test` prüft Namensauflösung, SSRF, TLS, Anmeldung, eine leichte GET-Anfrage (`healthPath` oder `baseUrl`).
- **Notschalter:** `PATCH …` mit `enabled: false` wirkt sofort: Routen antworten ununterscheidbar `404`, Aktionen/Abonnements/Karten ruhen. Nach 20 aufeinanderfolgenden ausgehenden Fehlern schaltet sich die Integration selbst aus (`integration.disabled_after_failures`).
- Neue Integrationen sind **ausgeschaltet**, bis Geheimnisse gesetzt und der Test erfolgreich ist.

## 2. Platzhalter und Vorlagen (logikfrei)

Alle Vorlagen (Pfad, Query, Header, Body, Antwort-Body, `transform`, Karten-Eingaben) ersetzen nur Platzhalter. Kein Code, kein `eval`, keine Bedingungen oder Schleifen (die gehören in Automatisierungen).

| Platzhalter | Wo | Inhalt |
|---|---|---|
| `{{input.<name>}}` | Aktionen | Eingaben des Aufrufers (Schritt, Test, Karte), gegen `inputSchema` geprüft |
| `{{trigger.<pfad>}}`, `{{steps.<id>.output.<pfad>}}` | Automatisierungsschritte | wie ADR-0008 |
| `{{event.key\|severity\|time\|params.<n>\|ids.<n>}}` | Abonnements | das Ereignis |
| `{{resource.id\|externalId\|name}}` | Karten | die angezeigte Ressource und ihre Kennung in dieser Integration |
| `{{body.<pfad>}}`, `{{delivery.id}}`, `{{route.key}}` | Antwort einer Route | nur dort |
| `{{run.id}}`, `{{step.id}}` | Idempotenzschlüssel | Lauf und Schritt |
| `{{secret:NAME}}` | Header, `defaultHeaders` | Geheimnis der Integration, nur serverseitig eingesetzt, in Vorschau und Protokoll `***` |

Filter (geschlossene Liste): `| json`, `| urlencode`, `| default:"x"`, `| truncate:N`. Ein Wert, der nur aus einem Platzhalter besteht, behält den Typ (Zahl, Liste, Objekt), sonst wird Text eingesetzt. Unbekannter Platzhalter oder Filter: `422 integrationaction.template_invalid`. Platzhalter im **Pfad** werden vor dem Einsetzen URL-kodiert; ein Host oder Schema im Pfad ist unzulässig (`reason: host_in_path`). JSONPath nach RFC 9535, nur lesend.

## 3. Eingehende Routen („Custom Routes“)

`POST /hooks/i/{integrationKey}/{routeKey}`: ohne Bearer. Jede Route legt fest, wie sie sich ausweist:

```json
{
  "key": "issue_updated", "description": "Plane: Issue geändert", "enabled": true,
  "verification": { "type": "hmac", "secretRef": "plane_webhook", "algorithm": "hmac-sha256", "signatureHeader": "X-Plane-Signature",
                    "signatureFormat": "hex", "signedPayload": "body", "timestampHeader": null, "toleranceSeconds": 300 },
  "ipAllowlist": [], "dedupeKeyPath": "$.event_id", "dedupeWindowMinutes": 1440, "maxBodyBytes": 262144,
  "payloadSchema": { "type": "object", "required": ["event", "data"] },
  "mapping": { "params": { "issueId": "$.data.id", "state": "$.data.state.group", "title": "$.data.name" },
               "required": ["issueId"], "resolve": [ { "param": "issueId", "resourceType": "project" } ], "severity": "info" },
  "response": { "status": 202 }
}
```

### Verifikation (Pflicht)

| `type` | Prüfung |
|---|---|
| `hmac` | HMAC (`algorithm`) über `signedPayload` (`body` = rohe Bytes; `timestamp_dot_body` = `<ts>.<body>`; `timestamp_newline_body` = `<ts>\n<body>`) mit dem Secret; Vergleich in konstanter Zeit gegen den Header `signatureHeader` im Format `signatureFormat` (`hex`; `prefixed_hex` = `<signaturePrefix><hex>`, z. B. `sha256=<hex>`; `base64`). Mit `timestampHeader`: Abweichung höchstens `toleranceSeconds` (30–3600, Standard 300), sonst `401 integration.hook_timestamp_stale`. |
| `shared_token` | Header `signatureHeader` enthält das Secret (konstante Zeit). Schwächer (kein Schutz gegen Mitlesen im Transit-Log des Absenders); nur wenn das Fremdsystem nichts anderes kann. |
| `none` | **nur** mit nicht leerer `ipAllowlist` (`422 integrationroute.verification_required`). |

`ipAllowlist` (IP/CIDR) gilt **zusätzlich** zu jeder Verifikation. Die Quell-IP ist die vom Edge gesetzte, nicht ein frei sendbarer `X-Forwarded-For`. Ohne `timestampHeader` gibt es keinen Zeitfensterschutz; dann schützt nur `dedupeKeyPath` gegen Replay (Hinweis in der Oberfläche, `integration.route.no_timestamp`).

### Ablauf (feste Reihenfolge)

1. Integration/Route unbekannt oder ausgeschaltet: `404 integration.hook_not_found` (ununterscheidbar).
2. Rate-Limit je Route (`rateLimitPerMinute`, sonst `rateLimit.inboundPerMinute`): `429`.
3. Größe (`maxBodyBytes`, höchstens 1 MiB): `413 integration.hook_payload_too_large` (der Body wird nur bis zur Grenze gelesen).
4. IP-Allowlist: `403 integration.hook_ip_not_allowed`.
5. Signatur/Token: `401 integration.hook_signature_invalid`.
6. JSON parsen, `payloadSchema` prüfen: `422 integration.hook_payload_invalid`.
7. Deduplizierung: Schlüssel = Wert von `dedupeKeyPath`, sonst SHA-256 über Body und Signatur; innerhalb `dedupeWindowMinutes` ein Duplikat (`202` mit `duplicate: true`, Status `duplicate`, kein neues Ereignis).
8. **`202` sofort**, oder die konfigurierte Antwort (`response.status` 200–299, `response.body`, z. B. um eine Anbieter-Challenge zu bestätigen). Alles Weitere ist asynchron (Messenger).
9. Zuordnung: Parameter per `mapping.params` (JSONPath), Pflichtparameter prüfen (sonst Zustellung `failed`, `integration.mapping_failed`), per `mapping.resolve` externe Kennungen in OpenNexus-IDs auflösen, Ereignis `integration.<integrationKey>.<routeKey>` auslösen ([events.md](events.md)), Automatisierungen starten.

Jede Anfrage steht im **Zustellprotokoll** (`status`: `received`, `processed`, `failed`, `rejected`, `duplicate`; `verification.result`; Dedupe; Ereignis; Fehler). Die Nutzlast wird **geschwärzt** (Schlüssel wie `password`, `token`, `secret`, `authorization`, `api_key`) und auf 16 KiB gekürzt gespeichert; Signatur- und Auth-Header nie; Aufbewahrung `deliveryRetentionDays` (Standard 14, höchstens 90). `POST …/deliveries/{id}/redeliver` wiederholt Zuordnung und Ereignis (nur bei vollständiger, noch vorhandener Nutzlast; `redeliveryOf` verweist auf das Original; keine erneute Verifikation, denn die Quelle ist der Betreiber). Die Nutzlast ist **Daten, nie Anweisung**: sie wird nie ausgeführt, nie als Vorlage ausgewertet und nie an die KI als Anweisung übergeben.

Eingehende Anfragen vor der Routenauflösung (unbekannter Schlüssel) werden nur gezählt und ratenbegrenzt (je Quell-IP), nicht einzeln gespeichert.

### Absender-Beispiele

```js
// hmac, signedPayload: timestamp_dot_body, signatureFormat: prefixed_hex
const ts = Math.floor(Date.now() / 1000).toString()
const sig = 'sha256=' + crypto.createHmac('sha256', secret).update(ts + '.' + rawBody).digest('hex')
// Header: X-Portal-Timestamp: ts, X-Portal-Signature: sig
```

## 4. Ausgehende Aktionen („Custom-API-Abfragen“)

```json
{
  "key": "create_issue", "name": "Issue anlegen", "method": "POST",
  "pathTemplate": "/api/v1/workspaces/{{input.workspace | urlencode}}/projects/{{input.project | urlencode}}/issues/",
  "headers": {}, "bodyContentType": "json",
  "body": { "name": "{{input.title}}", "description_html": "{{input.description | truncate:5000}}" },
  "inputSchema": { "type": "object", "required": ["workspace", "project", "title"] },
  "responseMapping": { "issueId": "$.id", "issueUrl": "$.url" },
  "idempotencyKeyTemplate": "nx-{{run.id}}-{{step.id}}", "retries": { "max": 3, "backoffSeconds": 5, "on": ["timeout", "transport", "http_5xx", "http_429"] },
  "sideEffects": "write", "safeForAutomations": false
}
```

- Das Ergebnis des Schritts (`steps.<id>.output`) ist das Ergebnis von `responseMapping` plus `httpStatus`. Die ganze Antwort wird nie weitergereicht; Antworten über `responseMaxBytes` brechen mit `integration.response_too_large` ab. Antworten sind **Daten**.
- **Wiederholung** nur bei `sideEffects: read` oder wenn `idempotencyKeyTemplate` gesetzt ist (`422 integrationaction.retry_unsafe`). Bei `429` zählt `Retry-After`. Nach den Versuchen: Schritt `failed` (`integration.action_failed`), Fehlerzähler der Integration steigt.
- **`write` in Automatisierungen:** der Schritt `integration_action` braucht davor einen genehmigten `approval`-Schritt desselben Laufs (wie `api`-Schritte mit „Plan, dann bestätigen“), sonst `422 automation.invalid` (`reason: write_action_needs_approval`) beim Speichern bzw. `automation.approval_required` im Lauf. Ausnahme: `safeForAutomations: true`, gesetzt von einem Admin mit `X-Nexus-Reauth` (audit: `integration.action.marked_safe`). Wechselt `sideEffects` auf `write`, erlischt die Markierung.
- **Test (`POST …/actions/{key}/test`):** Standard ist ein Trockenlauf: gerenderte Anfrage mit Beispieleingaben, Geheimnisse als `***`, Warnungen (fehlende Eingaben, möglicher Geheimniswert im Klartext). Mit `live: true` wird gesendet; `write` live braucht `confirmWrite: true` und `X-Nexus-Reauth`. Die Antwort wird geschwärzt und auf 4 KiB gekürzt gezeigt, samt Ergebnis von `responseMapping`.
- Jeder Aufruf: SSRF-Prüfung, Allowlist, Authentifizierung der Integration, Rate-Limit der Integration, Zeitlimit, Audit `integration.action.called` (Aktion, Statuscode, Dauer; nie URL mit Query, Header, Body).

## 5. Ereignis-Abonnements (OpenNexus → Fremdsystem)

```json
{ "name": "Hilfe-Anfragen nach Plane", "eventPattern": "help.request_created",
  "filter": { "minSeverity": "info" },
  "target": { "actionKey": "create_issue" },
  "transform": { "workspace": "opennexus", "project": "{{event.params.project}}", "title": "{{event.params.subject}}", "description": "Kunde: {{event.params.customer}}" } }
```

- `target.actionKey`: `transform` liefert die Eingaben der Aktion. `target.rawPath`: POST an den Pfad; `transform` ist der JSON-Body, leer = CloudEvents wie bei Webhooks ([webhooks.md](webhooks.md)).
- `filter` (Kunde, Abonnement, Mindest-Schweregrad, Parameter-Gleichheit) engt ein; Sichtbarkeit wie bei plattformweiten Webhooks. Gesendet werden nur `params` und `ids` des Ereignisses (keine Kundeninhalte).
- Zustellung asynchron, Zeitlimit und Wiederholung wie Webhooks (1 min, 5 min, 25 min, 2 h), idempotent je (Ereignis, Abonnement). **Schleifenschutz:** Ereignisse `integration.<eigener key>.*` sind ausgeschlossen; Rekursionstiefe wie `automation.loop_detected` (3).
- Eine `write`-Aktion als Ziel eines Abonnements ist zulässig (es gibt keinen Menschen im Weg); sie wird deshalb beim Speichern mit `warnings` markiert, und der Admin bestätigt per `x-reauth` an der Aktion die `write`-Natur (nicht `safeForAutomations`).

## 6. Externe Kennungen (`externalRefs`)

`externalRefs: [{integrationId, integrationKey, externalId, url?, linkedAt}]` an Customer, Subscription, Project, Service, Domain (nur für Benutzer mit `integration.read` gefüllt).

- Setzen/Entfernen: `PUT|DELETE /external-refs/{resourceType}/{resourceId}/{integrationId}` (`integrationId`: ULID oder `key`); eindeutig je (Integration, Ressourcenart, `externalId`) (`409 externalref.exists`). Als `api`-Schritt in Automatisierungen nutzbar (`setExternalRef`).
- Auflösen: `GET /external-refs/resolve?integrationId=&externalId=&resourceType=` für eingehende Nutzlasten; in Routen automatisch über `mapping.resolve`, in Automatisierungen über den Schritt `lookup_ref`.
- Verwaiste Verweise (Ressource gelöscht) werden mit ihr entfernt.

## 7. Datenkarten (Hub-Modus)

```json
{ "key": "open_invoices", "title": { "de": "Offene Rechnungen", "en": "Open invoices" }, "type": "list", "placement": "customer_overview",
  "actionKey": "list_invoices", "actionInput": { "customer": "{{resource.externalId}}" }, "cacheTtlSeconds": 300,
  "itemsPath": "$.items", "fields": { "title": "$.number", "value": "$.amount", "status": "$.state", "link": "$.url" },
  "statusMap": { "paid": "ok", "open": "warning", "overdue": "critical" }, "visibilityCapability": "billing.read" }
```

- `GET /cards?placement=&resourceId=`: nur Karten, bei denen die Ressource einen Verweis auf die Integration hat, die Ressource im Bereich des Betrachters liegt und er `visibilityCapability` an ihr hat. Die Aktion muss `sideEffects: read` haben (`422 integrationcard.action_not_read`).
- **Nie die Seite kaputt machen:** Fehler, Zeitüberschreitung, ausgeschaltete Integration oder Rate-Limit ergeben `200` mit `state: unavailable` (Text `integration.card.unreachable`, „nicht erreichbar“) oder `stale` (zwischengespeicherter Wert); Abrufe laufen parallel mit hartem Zeitlimit (höchstens 3 s je Karte).
- `link` wird nur ausgegeben, wenn der Host zu `baseUrl`/`egressAllowlist` gehört und das Schema `https` ist. Texte des Fremdsystems werden als Text, nie als HTML dargestellt. Zwischenspeicher je (Karte, Ressource), nie zwischen Kunden geteilt.
- Ein Fremdsystem ist das **führende System seiner Datenart**: Karten zeigen an, OpenNexus kopiert nichts zurück (außer über ausdrücklich konfigurierte Automatisierungen).

### Portal-Anmeldung (Deep Link)

`POST /integrations/{integrationId}/sso-link` mit `{path, scopes, resourceType?, resourceId?}` liefert `{url, expiresAt}`: `baseUrl + path + ?nx_sso=<JWT>`. Voraussetzungen: `sso.enabled`, `path` passt zu `sso.allowedPaths`, `scopes` ⊆ `sso.allowedScopes`, Betrachter darf die Ressource sehen (sonst `404`).

JWT (`alg: EdDSA`, `typ: JWT`, `kid`):

| Claim | Inhalt |
|---|---|
| `iss` | Ursprung der Control Plane (`https://<panel>`) |
| `aud` | `integration:<integrationKey>` |
| `sub` | Benutzer-ID in OpenNexus |
| `iat`, `exp` | höchstens 60 s Lebensdauer (`sso.ttlSeconds`, Standard 60) |
| `jti` | zufällige Einmal-ID |
| `scope` | Liste der angeforderten Scopes |
| `customerId`, `subscriptionId`, `ext` | Kontext; `ext` = `externalId` der Ressource in dieser Integration, falls vorhanden |
| `email`, `name`, `locale` | nur wenn der Scope `profile` enthalten ist |

**Prüfung auf der Portalseite (verbindlich):**
1. Schlüssel aus `GET /api/v1/integrations/sso/jwks` (JWKS, Ed25519, `kid`; zwischenspeichern bis zu 10 Minuten, bei unbekanntem `kid` einmal neu laden).
2. Signatur mit `EdDSA` prüfen; **nur** diesen Algorithmus zulassen (kein `none`, kein HS256).
3. `iss` = erwartete Control Plane, `aud` = eigener `integration:<key>`, `exp` nicht überschritten (Uhrenabweichung höchstens 5 s), `iat` nicht in der Zukunft.
4. `jti` genau einmal annehmen (Speicher bis `exp`); sonst ablehnen.
5. Eine eigene Sitzung des Portals anlegen und **sofort** auf eine URL ohne `nx_sso` weiterleiten (das Token gehört nicht in Zugriffsprotokolle oder `Referer`); Berechtigungen nur aus `scope` und Portal-Daten ableiten.
6. Fehlschlag: normale Anmeldeseite des Portals, keine Details preisgeben.

Der Schlüssel liegt in der Schlüsselverwaltung der Control Plane (nicht in der Anwendung, wie die Audit-Prüfpunkte). Rotation: neuer `kid` wird zuerst veröffentlicht, dann benutzt; alter bleibt 24 h im JWKS. Jede Ausstellung wird auditiert (`integration.sso.issued`, mit `jti`, ohne Token).

## 8. Automatisierungen

Additiv zu [ADR-0008](../docs/decisions/adr-0008-automation-engine.md):

- **Auslöser** `integration_route`: `{type, integrationKey, routeKey, filter?}`. `trigger.eventKey` = `integration.<integrationKey>.<routeKey>`; `trigger.params` = die zugeordneten Parameter zusammen mit `ids` (wie bei `event`). Eine Automatisierung eines Abonnements bekommt nur Zustellungen mit passender aufgelöster `subscriptionId`; plattformweite alle. Gleichwertig bleibt `event` mit Muster `integration.*`.
- **Schritt** `integration_action`: `{integrationKey, actionKey, input}`; Ausgabe = `responseMapping` plus `httpStatus`. Für `write` gilt Abschnitt 4.
- **Schritt** `lookup_ref`: `{integrationKey, externalId, resourceType?}`; Ausgabe `{found, resourceType, resourceId, customerId, subscriptionId, projectId, matches}`. Kein Treffer ist kein Fehler; weiter mit `condition` auf `steps.<id>.output.found`.
- Beim Speichern prüft die Engine, dass Integration, Route und Aktion existieren (`automation.invalid`, `reason: integration_unknown|route_unknown|action_unknown`). Die Automatisierung handelt weiter mit den Rechten ihres Besitzers; zerstörende `api`-Schritte brauchen weiterhin `approval`.

## 9. Dienstkonten (nicht-menschliche Identitäten)

Für Fremdsysteme, die die OpenNexus-API aufrufen (z. B. das Portal legt einen Kunden an).

- `ServiceAccount`: `name`, `capabilities` (Teilmenge der **eigenen** Fähigkeiten des Anlegers; nie `serviceaccount.manage`, `approval.decide`, `audit.manage`, `support.*`), `scope` (`platform` | `customers` + IDs | `subscriptions` + IDs, höchstens der eigene Bereich), `ipAllowlist`, `tokenTtlMax` (≤ 90 Tage, Regel `token.max_ttl`), `rateLimitPerMinute` (je Token), optional `integrationId`.
- Tokens: `POST /system/service-accounts/{id}/tokens` (`x-reauth`): Wert `nxsa_…` **einmalig**, `expiresInDays` Pflicht und ≤ `tokenTtlMax`, optional `rotationReminderDays` (Standard 7; Ereignis `service_account.token_expiring`). Liste maskiert (Präfix). Widerruf sofort, ohne Plan. Verkleinern von Fähigkeiten oder Bereich wirkt auch auf bestehende Tokens; Ausschalten des Kontos macht sie unwirksam (`401 serviceaccount.disabled`).
- Aufrufe tragen im Audit `actor.type: extension`, `actor.id: sa_<id>`, `on_behalf_of` = Anleger, `source.token_id`.
- **Zerstörende Aktionen:** Ein Dienstkonto-Token kann „Planen, dann bestätigen“-Aktionen nur planen. `confirm: true` führt nicht aus, sondern legt eine Freigabe (`/approvals`, Ereignis `approval.requested`, gebunden an `planHash`) an und antwortet `403 serviceaccount.human_approval_required` mit `params.approvalId`. Nach Genehmigung durch einen Menschen mit `approval.decide` wiederholt das Dienstkonto den Aufruf mit Header `X-Nexus-Approval: <approvalId>`; die Freigabe gilt einmal für genau diesen Plan. Das entspricht der MCP-Regel („Mensch bestätigt“). Aktionen mit `x-approval` (zweite Signatur) bleiben Menschen vorbehalten und sind für Dienstkonten nicht erreichbar.
- Dienstkonten können keine Sitzungen, Passkeys, MFA, Dienstkonten oder Integrationen verwalten.

## 10. Vorlagen

`GET /system/integrations/templates`. Mit `POST /system/integrations` (`templateId`, `applyTemplate: true`) entstehen Verbindung, Routen, Aktionen, Abonnements und Karten, alle ausgeschaltet; vorgeschlagene Automatisierungen (`automations`) werden **nie** automatisch angelegt. Angaben, die sich nicht belegen lassen, stehen mit `[Geraten] vor Umsetzung prüfen` und in `unverified`. Titel: `integration.template.<id>.name|description`.

### 10.1 Plane (`plane`)

```json
{
  "id": "plane",
  "integration": {
    "key": "plane", "name": "Plane", "templateId": "plane",
    "baseUrl": "https://plane.example.org", "healthPath": "/api/v1/users/me/",
    "auth": { "type": "api_key", "secretRef": "plane_api_key", "in": "header", "name": "X-API-Key" },
    "timeoutSeconds": 10, "enabled": false
  },
  "requiredSecrets": [
    { "name": "plane_api_key", "labelKey": "integration.template.plane.secret.plane_api_key" },
    { "name": "plane_webhook", "labelKey": "integration.template.plane.secret.plane_webhook", "generate": true }
  ],
  "routes": [
    { "key": "issue_updated", "description": "Issue angelegt oder geändert",
      "verification": { "type": "hmac", "secretRef": "plane_webhook", "algorithm": "hmac-sha256", "signatureHeader": "X-Plane-Signature", "signatureFormat": "hex", "signedPayload": "body", "timestampHeader": null },
      "dedupeKeyPath": "$.webhook_id", "mapping": { "params": { "issueId": "$.data.id", "title": "$.data.name", "stateGroup": "$.data.state.group", "action": "$.action" }, "required": ["issueId"], "resolve": [], "severity": "info" } }
  ],
  "actions": [
    { "key": "create_issue", "method": "POST", "sideEffects": "write", "pathTemplate": "/api/v1/workspaces/{{input.workspace | urlencode}}/projects/{{input.project | urlencode}}/issues/",
      "body": { "name": "{{input.title}}", "description_html": "{{input.description | truncate:5000}}" },
      "inputSchema": { "type": "object", "required": ["workspace", "project", "title"] },
      "responseMapping": { "issueId": "$.id" }, "idempotencyKeyTemplate": "nx-{{run.id}}-{{step.id}}" },
    { "key": "add_comment", "method": "POST", "sideEffects": "write", "pathTemplate": "/api/v1/workspaces/{{input.workspace | urlencode}}/projects/{{input.project | urlencode}}/issues/{{input.issueId | urlencode}}/comments/",
      "body": { "comment_html": "{{input.text | truncate:5000}}" },
      "inputSchema": { "type": "object", "required": ["workspace", "project", "issueId", "text"] }, "responseMapping": { "commentId": "$.id" } },
    { "key": "list_projects", "method": "GET", "sideEffects": "read", "pathTemplate": "/api/v1/workspaces/{{input.workspace | urlencode}}/projects/",
      "inputSchema": { "type": "object", "required": ["workspace"] }, "responseMapping": { "projects": "$.results" } }
  ],
  "unverified": [
    "integration.baseUrl (selbst gehostet: vom Betreiber)",
    "integration.healthPath", "integration.auth.name (Header `X-API-Key`)",
    "routes[issue_updated].verification.signatureHeader (`X-Plane-Signature`), signatureFormat, signedPayload",
    "routes[issue_updated].dedupeKeyPath, mapping.params (Feldnamen der Nutzlast)",
    "actions[*].pathTemplate (Pfade der API v1), body-Feldnamen (`description_html`, `comment_html`), responseMapping"
  ]
}
```

`[Geraten] vor Umsetzung prüfen`: Alles unter `unverified` (genaue Headernamen, Signaturformat, Pfade und Feldnamen der Plane-API und -Webhooks) ist aus dem Gedächtnis angenommen und muss vor der Umsetzung gegen die Dokumentation der eingesetzten Plane-Version geprüft werden.

**Beispiel-Automatisierungen** (Vorschläge in `automations`):

1. *Neue Hilfe-Anfrage → Plane-Issue* (plattformweit, Besitzer: Betreiber; `write`-Aktion braucht entweder `safeForAutomations` oder einen `approval`-Schritt):

```json
{ "name": "Hilfe-Anfrage nach Plane", "enabled": false,
  "trigger": { "type": "event", "pattern": "help.request_created" },
  "steps": [
    { "id": "issue", "type": "integration_action", "config": { "integrationKey": "plane", "actionKey": "create_issue",
        "input": { "workspace": "opennexus", "project": "support", "title": "{{trigger.params.subject}}", "description": "Kunde: {{trigger.params.customer}} / {{trigger.params.subscription}}" } } },
    { "id": "link", "type": "api", "config": { "operationId": "setExternalRef",
        "params": { "resourceType": "subscription", "resourceId": "{{trigger.ids.subscriptionId}}", "integrationId": "plane" },
        "body": { "externalId": "{{steps.issue.output.issueId}}" } } }
  ] }
```

(Hinweis: die Hilfeanfrage selbst ist keine verknüpfbare Ressourcenart; die Kennung wird in diesem Beispiel am Abonnement abgelegt. Ob `help_request` eine eigene Art wird, ist offen.)

2. *Plane-Issue erledigt → Hilfe-Anfrage schließen*: Auslöser `integration_route` (`plane`/`issue_updated`), `condition`: `trigger.params.stateGroup == 'completed'`, Schritt `lookup_ref` (`externalId: {{trigger.params.issueId}}`), `condition` auf `found`, Schritt `api` `updateHelpRequest` mit `status: resolved` (Betreibersicht, mit Besitzerrechten).
3. *Deployment fehlgeschlagen → Kommentar am verknüpften Issue*: Auslöser `event` `service.deploy_failed`; `lookup_ref` am Service (`resourceType: service`, Kennung = Plane-Issue); `integration_action` `add_comment` mit `text: "Deployment fehlgeschlagen: {{trigger.params.code}}"`. (`write`: `approval`-Schritt oder `safeForAutomations`.)

### 10.2 Client-Portal (generisch, `client_portal`)

Ein eigenes Portal (eigene Anwendung mit eigenen Routen) meldet Verträge und zeigt Daten im Kundenkontext. Das Portal ist **führend** für Verträge und Rechnungen; OpenNexus legt Kunden und Abonnements an.

```json
{
  "id": "client_portal",
  "integration": {
    "key": "portal", "name": "Client-Portal", "templateId": "client_portal",
    "baseUrl": "https://portal.example.org", "healthPath": "/api/health",
    "auth": { "type": "bearer", "secretRef": "portal_api_token" },
    "sso": { "enabled": true, "allowedPaths": ["/customers/*", "/contracts/*", "/invoices/*"], "allowedScopes": ["profile", "portal"], "ttlSeconds": 60 },
    "enabled": false
  },
  "requiredSecrets": [
    { "name": "portal_api_token", "labelKey": "integration.template.client_portal.secret.portal_api_token" },
    { "name": "portal_webhook", "labelKey": "integration.template.client_portal.secret.portal_webhook", "generate": true }
  ],
  "routes": [
    { "key": "customer_created", "verification": { "type": "hmac", "secretRef": "portal_webhook", "algorithm": "hmac-sha256", "signatureHeader": "X-Portal-Signature", "signatureFormat": "prefixed_hex", "signaturePrefix": "sha256=", "signedPayload": "timestamp_dot_body", "timestampHeader": "X-Portal-Timestamp", "toleranceSeconds": 300 },
      "dedupeKeyPath": "$.id", "mapping": { "params": { "portalCustomerId": "$.customer.id", "name": "$.customer.name", "email": "$.customer.email", "kind": "$.customer.kind" }, "required": ["portalCustomerId", "name", "email"] } },
    { "key": "contract_signed", "verification": { "...": "wie customer_created" },
      "dedupeKeyPath": "$.id", "mapping": { "params": { "portalCustomerId": "$.customer.id", "contractId": "$.contract.id", "planKey": "$.contract.plan" }, "required": ["portalCustomerId", "contractId", "planKey"], "resolve": [ { "param": "portalCustomerId", "resourceType": "customer" } ] } },
    { "key": "contract_cancelled", "verification": { "...": "wie customer_created" },
      "dedupeKeyPath": "$.id", "mapping": { "params": { "portalCustomerId": "$.customer.id", "contractId": "$.contract.id" }, "required": ["portalCustomerId", "contractId"], "resolve": [ { "param": "portalCustomerId", "resourceType": "customer" } ] } }
  ],
  "actions": [
    { "key": "list_contracts", "method": "GET", "sideEffects": "read", "pathTemplate": "/api/customers/{{input.customer | urlencode}}/contracts", "responseMapping": { "items": "$.items" } },
    { "key": "list_invoices", "method": "GET", "sideEffects": "read", "pathTemplate": "/api/customers/{{input.customer | urlencode}}/invoices", "responseMapping": { "items": "$.items" } },
    { "key": "notify_provisioned", "method": "POST", "sideEffects": "write", "pathTemplate": "/api/customers/{{input.customer | urlencode}}/provisioned", "body": { "subscriptionId": "{{input.subscriptionId}}" }, "idempotencyKeyTemplate": "nx-{{run.id}}-{{step.id}}" }
  ],
  "cards": [
    { "key": "contracts", "title": { "de": "Verträge", "en": "Contracts" }, "type": "list", "placement": "customer_overview", "actionKey": "list_contracts", "actionInput": { "customer": "{{resource.externalId}}" }, "cacheTtlSeconds": 300, "itemsPath": "$.items", "fields": { "title": "$.title", "value": "$.state", "status": "$.state", "link": "$.url" }, "statusMap": { "active": "ok", "cancelled": "neutral" }, "visibilityCapability": "customer.read" },
    { "key": "invoices", "title": { "de": "Rechnungen", "en": "Invoices" }, "type": "list", "placement": "customer_overview", "actionKey": "list_invoices", "actionInput": { "customer": "{{resource.externalId}}" }, "cacheTtlSeconds": 300, "itemsPath": "$.items", "fields": { "title": "$.number", "value": "$.amount", "status": "$.state", "link": "$.url" }, "statusMap": { "paid": "ok", "open": "warning", "overdue": "critical" }, "visibilityCapability": "billing.read" }
  ],
  "unverified": ["Alle Pfade und Feldnamen sind Vorgaben an das eigene Portal, kein Fremdprodukt: im Portal gleich umsetzen"]
}
```

**Beispiel-Automatisierungen:**

1. *Kunde angelegt → OpenNexus-Kunde*: `integration_route` `portal/customer_created` → `lookup_ref` (`portalCustomerId`, `customer`) → `condition` `not found` → `api` `createCustomer` (`name`, `kind`, `contactEmail`, `owner.email`) → `api` `setExternalRef` (customer, `integrationId: portal`, `externalId = portalCustomerId`).
2. *Vertrag unterschrieben → Abonnement*: `integration_route` `portal/contract_signed` → `lookup_ref` (Kunde, sonst Abbruch) → `api` `createSubscription` (`customerId`, `planId` aus einer Zuordnung Plan-Schlüssel → Plan, z. B. über `condition`-Zweige je `planKey`) → `api` `setExternalRef` (subscription, `externalId = contractId`) → `integration_action` `notify_provisioned` (`write`; `approval`-Schritt oder `safeForAutomations`).
3. *Vertrag gekündigt → Abonnement sperren*: `integration_route` `portal/contract_cancelled` → `lookup_ref` (`resourceType: subscription`, `externalId = contractId`) → `approval` („Abonnement {{…}} sperren?“) → `api` `suspendSubscription` (Sperren, nie Löschen, wie bei der Abrechnung: ADR-0012).

Die Zahlungsregeln bleiben unberührt: Zahlungsstatus kommt nur aus dem Abrechnungs-Connector ([billing.md](billing.md)); das Portal darf Abonnements anlegen oder sperren lassen, aber keinen Zahlungsstatus setzen.

## 11. Sicherheit

1. **Geringste Rechte:** Integrationen und Dienstkonten sind Betreibersache; Automatisierungen handeln nie mit mehr Rechten als ihr Besitzer; Dienstkonten haben nur Teilmengen mit Bereich und IP-Bindung.
2. **Geheimnisse:** write-only, `x-reauth` beim Setzen/Entfernen/Erzeugen, Schwärzung **an der Quelle** (Audit, Protokolle, Läufe, Vorschau, Fehlermeldungen; Liste in [audit-events.md](audit-events.md)); ein Test schleust eindeutige Geheimnisse durch alle Wege (Routen, Aktionen, Tests, Karten) und bricht den Build bei jedem Fund.
3. **Netz:** `https` nur; SSRF-Schutz bei jedem Aufruf mit geprüfter IP, keine Weiterleitungen, Egress-Allowlist je Integration; Antwort- und Zeitlimits.
4. **Eingehend:** Verifikation Pflicht (außer `none` mit IP-Allowlist); konstante Zeit beim Vergleich; Zeitstempelfenster; Deduplizierung; Größenlimit; Rate-Limit je Route und je Quell-IP; ununterscheidbares `404`.
5. **Nutzlast = Daten:** nie ausgeführt, nie als Vorlage ausgewertet, nie als Anweisung an Automatisierungen oder KI; Vorlagen sind logikfrei.
6. **Schreibende Aktionen** brauchen Freigabe (Mensch) oder die ausdrückliche, mit erneuter Bestätigung gesetzte Markierung `safeForAutomations`.
7. **Notschalter** je Integration (manuell und automatisch nach Dauerfehlern); Dienstkonto ausschaltbar, Tokens sofort widerrufbar.
8. **Audit:** jeder ein- und ausgehende Aufruf, nur Metadaten ([audit-events.md](audit-events.md)).
9. **Ausfälle blockieren nie Kernfunktionen:** Karten fallen auf „nicht erreichbar“, Abonnement-Zustellung und Aktionen laufen asynchron mit Wiederholung, die Panel-Seiten und Kernoperationen hängen nie an einem Fremdsystem. Ausfall einer Integration sperrt, löscht oder ändert nichts.
10. **Keine Kundendaten ohne Zweck:** Ereignisse an Fremdsysteme tragen nur `params` und `ids`; Karten laden nur, was der Betrachter sehen darf; Kundeninhalte (`x-content`) werden nie an Fremdsysteme gesendet.

## 12. Fähigkeiten

| Fähigkeit | Betreiber | alle anderen |
|---|---|---|
| `integration.read` (Integrationen, Routen, Aktionen, Protokolle, externe Kennungen ansehen, `resolve`) | ✓ | – |
| `integration.manage` (anlegen, ändern, Geheimnisse, Tests, Notschalter, Kennungen setzen) | ✓ | – |
| `serviceaccount.read`, `serviceaccount.manage` | ✓ | – |
| `GET /cards`, `POST /integrations/{id}/sso-link`, `GET /integrations/sso/jwks` | Karten und Anmeldelinks: `authenticated` mit Sichtbarkeitsprüfung je Ressource; JWKS öffentlich | |

## Umsetzung (Q15, Entwicklungsstand)

- **Dienstkonten-Tokens** werden im Bearer-Authenticator erkannt (`nxsa_`): die Anfrage läuft als Anleger, aber nur mit den Fähigkeiten und dem Bereich des Kontos (Fähigkeiten UND aktuelle Rechte des Anlegers). Aufrufe unter `/me`, `/auth`, `/system/service-accounts` und `/system/integrations` antworten `403 serviceaccount.operation_not_allowed`. `confirm: true` antwortet `403 serviceaccount.human_approval_required`; die Freigabe-Warteschlange (`X-Nexus-Approval`) ist noch nicht gebaut, solche Aktionen führt ein Mensch aus.
- **Aufruf-Limit** je Token (`429 serviceaccount.rate_limited`), Adressliste (`403 auth.ip_not_allowed`), ausgeschaltetes Konto `401 serviceaccount.disabled`.
- **Eingehende Routen** verarbeiten die Zuordnung über Messenger nach der `202`-Antwort; die Rohnutzlast (höchstens 16 KiB) liegt nur verschlüsselt für die Wiederholung vor, angezeigt wird die geschwärzte Fassung.
- **Ereignisse** `integration.<key>.<route>` sind dynamisch (nur Ereignis, ohne Benachrichtigung).
- **Portal-Schlüssel:** Ed25519, per HKDF aus `APP_SECRET` abgeleitet (`purpose integration.sso`); `kid` = erste 16 Hexzeichen des SHA-256 des öffentlichen Schlüssels.
- **Fehlercodes** (zusätzlich): `integration.sso_path_not_allowed`, `integration.sso_scope_not_allowed`, `integrationsubscription.loop`, `integrationroute.exists`, `integrationaction.exists`, `integrationcard.exists`, `serviceaccount.scope_invalid`, `serviceaccount.operation_not_allowed`, `serviceaccount.rate_limited`, `integration.rate_limited`.

## Offen

- Plane: Headernamen, Signaturformat, Pfade und Feldnamen belegen (`unverified`).
- Kundendefinierte Integrationen je Serviceplan (Planmerkmal, Bereich, Allowlist): bewusst später.
- Ressourcenart `help_request` für `externalRefs` (Hilfe-Anfragen verknüpfen) ja/nein.
- Wo liegt der Signaturschlüssel der Assertions konkret (Schlüsselverwaltung Stufe 1)? Bis dahin: lokaler Schlüssel in der Control-Plane-Konfiguration, in Produktion Pflicht aus der Schlüsselverwaltung.
- Audit-Volumen bei hohen Zustellraten: ob Zustellungen unter Last verdichtet werden dürfen (Zähler statt Einzelereignis) ist zu entscheiden; bis dahin Einzelereignisse, begrenzt durch Rate-Limits.
- Genehmigungen für Dienstkonten brauchen am `Approval` ein Herkunftsfeld (`source: service_account`); Änderung am Approval-Schema folgt bei der Umsetzung.
- JSONPath-Bibliothek und exakter RFC-9535-Umfang (Filterausdrücke bleiben ausgeschlossen).
