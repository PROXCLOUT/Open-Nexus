# Vertrag: Fehlerzustände (N13)

Für **jeden Fehlerzustand, den das System kennt**, gibt es in der Oberfläche drei Dinge: **Ursache in einem Satz**, **Beleg** (Protokollzeile, Messwert) und einen **nächsten Schritt** mit Knopf. Die API liefert das als `diagnosis` (`ErrorDiagnosis` in [openapi.yaml](openapi.yaml)) an Jobs (`Job.diagnosis` bei `failed`), Deployments und Services (`status: error`).

```json
{ "state": "deployment.restart_loop",
  "causeKey": "error_state.deployment.restart_loop.cause", "params": { "restarts": 5, "seconds": 60 },
  "evidence": [ { "source": "service:logs", "time": "2026-11-23T12:00:03Z", "text": "Error: connect ECONNREFUSED db:5432" } ],
  "nextStep": { "actionId": "service.rollback", "key": "error_state.deployment.restart_loop.next",
    "call": { "operationId": "rollbackService", "method": "POST", "path": "/services/01J…/rollback", "body": { "deploymentId": "01J…" } } } }
```

Regeln:

- `causeKey` und `nextStep.key` sind i18n-Schlüssel (`error_state.<zustand>.cause|next`, jeweils mit `.simple` für Kunden ohne Entwicklerrolle). Beleg ist Daten, nie Anweisung (wie bei KI-Diagnosen); Secrets sind geschwärzt.
- `nextStep.call` ist, wenn vorhanden, eine **normale API-Anfrage** mit Plan und Bestätigung (nie ein verstecktes Kommando). Ohne `call` (z. B. „DNS-Eintrag beim Anbieter setzen“) steht der Schritt als Text mit Parametern.
- Der Katalog ist vollständig, wenn jede `Job.error.code`/`Deployment`-Fehlerursache der Control Plane einen Eintrag hat; ein Test prüft, dass jeder in der Control Plane erzeugte Fehlercode auf einen Zustand abgebildet ist oder ausdrücklich als „unbekannt“ (`state: unknown`, nächster Schritt: Hilfe anfordern mit Kontext) gilt.
- **Maßstab:** Jeder Fall, in dem das Team selbst zur Shell greifen musste, wird hier ergänzt (Pflicht-Eintrag in der Nachbesprechung).

## Katalog (Anfang)

| Zustand | Ursache (sinngemäß) | Beleg | Nächster Schritt (`actionId` → Aufruf) |
|---|---|---|---|
| `deployment.restart_loop` | Die neue Version startet immer wieder neu. | Neustartzahl, letzte Logzeilen | `service.rollback` → `rollbackService`; sonst Logs ansehen |
| `deployment.health_check_failed` | Die Zustandsprüfung (`path`) antwortet nicht mit Erfolg. | Prüfpfad, Antwortcode, Zeit | Prüfpfad ändern → `updateService`; Rollback ist bereits erfolgt |
| `deployment.build_failed` | Der Build ist fehlgeschlagen. | letzte Build-Zeilen | Logs; Quelle ändern → `updateService` |
| `deployment.build_resource_limit` | Der Build hat Zeit- oder Speichergrenze überschritten. | `outcome: timeout\|oom`, Grenzwert | Build-Limits des Plans prüfen → Hilfe/Plan wechseln |
| `deployment.policy_violation` | Die Konfiguration verletzt eine Sicherheitsregel. | Regel-IDs, Fundstelle | Einstellung korrigieren; Ausnahme beantragen (Hilfe) |
| `deployment.image_pull_failed` | Das Image konnte nicht geladen werden. | Image, Fehlermeldung | Name/Tag prüfen → `updateService` |
| `service.out_of_memory` | Der Service wurde wegen Speichermangels beendet. | OOM-Zeile, Speicherlimit | Plan/Limit erhöhen → `changeSubscriptionPlan` bzw. Hilfe |
| `service.disk_full` | Der Speicherplatz ist voll. | Belegung/Limit | Daten bereinigen; Limit erhöhen |
| `service.crashed` | Der Service ist abgestürzt. | Exit-Code, letzte Zeilen | `service.restart` → `restartService` |
| `service.secret_missing` | Ein Geheimnis hat keinen Wert (z. B. nach dem Klonen). | Schlüsselnamen | Wert setzen → `patchServiceEnv` |
| `domain.dns_not_pointing` | Die Domain zeigt nicht auf diesen Server. | erwartetes Ziel, gefundenes Ziel | DNS beim Anbieter ändern (Text, `dnsTarget`) |
| `domain.verification_pending` | Der Eigentumsnachweis (TXT) fehlt. | `txtName`, `txtValue`, geprüft um | TXT setzen, dann `verifyDomain` |
| `domain.certificate_failed` | Das Zertifikat konnte nicht ausgestellt werden. | ACME-Fehler | DNS prüfen; `verifyDomain` |
| `backup.failed` | Die Sicherung ist fehlgeschlagen. | Fehlercode, freier Platz | `createBackup` erneut; Platz schaffen |
| `backup.restore_test_failed` | Die Sicherung ließ sich nicht wiederherstellen/die Datenbank antwortet nicht. | `restoreTestChecks` | neue Sicherung → `createBackup`; Hilfe |
| `egress.blocked_connection` | Der Service wollte nach außen verbinden, das ist gesperrt. | Ziel `host:port`, Regel | Ziel freigeben → `setEnvironmentEgress` (Port 25 nie) |
| `node.offline` | Der Server antwortet nicht. | letzte Antwort, Zeit | Betreiber: Netz/Strom prüfen; Dienste laufen auf diesem Node nicht |
| `node.baseline_failed` | Die Grundprüfung des Servers ist durchgefallen. | `checks[]` | Befund ansehen; `node.baseline` wiederholen |
| `cell.drift` | Soll und Ist der Zelle weichen ab. | Soll/Ist | Reconciler korrigiert; sonst `listCells` prüfen |
| `subscription.quota_exceeded` | Ein Kontingent ist ausgeschöpft. | Ressource, Wert, Limit | Plan wechseln → `changeSubscriptionPlan` |
| `quarantine.awaiting_approval` | Die Wiederherstellung wartet auf Freigabe. | Vergleich (Zahlen) | `decideQuarantineRelease` |
| `audit.chain_broken` | Die Audit-Kette ist unterbrochen. | `seq`, Grund | Betreiber: Befund prüfen; Beweise sichern |
| `update.failed` | Das Update ist fehlgeschlagen und wurde zurückgesetzt. | Fehlercode | später erneut; Hilfe |
| `ai.provider_unreachable` | Der KI-Anbieter ist nicht erreichbar. | Anbieter, Code | `checkAiProvider` |
| `integration.unreachable` | Das verbundene System antwortet nicht (Zeitüberschreitung oder Netzwerkfehler). | Host, Fehlercode, letzte erfolgreiche Antwort | `testIntegration`; Adresse prüfen → `updateIntegration` |
| `integration.auth_failed` | Das verbundene System lehnt die Anmeldung ab (401/403). | HTTP-Status, Zeit (nie der Schlüssel) | Geheimnis erneuern → `setIntegrationSecret`; dann `testIntegration` |
| `integration.url_forbidden` | Die Adresse zeigt auf ein nicht erlaubtes (privates/reserviertes) Ziel oder nicht auf die Allowlist. | Host, Regel | Adresse oder `egressAllowlist` ändern → `updateIntegration` |
| `integration.route_verification_failing` | Eingehende Anfragen einer Route werden wiederholt abgewiesen (Signatur falsch oder Uhr weicht ab). | Zahl, `reason`, Zeitabweichung | Secret abgleichen → `setIntegrationSecret`; Zustellprotokoll ansehen |
| `integration.disabled_after_failures` | Die Integration wurde nach wiederholten Fehlern automatisch ausgeschaltet. | Fehlerzahl, letzter Code | Ursache beheben, `testIntegration`, dann `setIntegrationEnabled` |
| `integration.mapping_failed` | Aus der Nutzlast fehlt ein Pflichtfeld. | Parametername, Pfad | Zuordnung ändern → `updateIntegrationRoute`; `redeliverIntegrationDelivery` |
| `integration.card_unavailable` | Eine Datenkarte konnte nicht geladen werden. | Aktion, Code | Karte zeigt „nicht erreichbar“; `testIntegrationAction` |
| `service_account.token_expiring` | Ein Dienstkonto-Token läuft bald ab. | Ablaufdatum | neues Token → `createServiceAccountToken`, altes widerrufen |
| `capacity.exceeded` | Die Zuteilung übersteigt die zuteilbare Kapazität des Servers. | Ressource, zugeteilt/zuteilbar, Überschuss (für Kunden nur Prozent) | Limit senken → `updateProject`; anderen Node prüfen → `previewCapacity`; Ausnahme beantragen → `createPolicyException` (Betreiber) |
| `impersonation.expired` | Die Sitzung „Als Kunde ansehen“ ist abgelaufen oder beendet. | Ablaufzeit, Ende-Grund | zur Betreiberansicht zurück; bei Bedarf neu starten → `createImpersonation` |
| `impersonation.read_only` | Die Ansicht ist schreibgeschützt. | Modus `view`, Anfrage | Modus `act` anfordern (neue Sitzung, ggf. Freigabe des Kunden) |
| `impersonation.forbidden_action` | Diese Aktion ist in der Kundenansicht immer gesperrt (Zugangsdaten, Token, Zahlung, Löschen, Freigaben). | Aktion (`operationId`) | als Kunde selbst bzw. mit Betreiberrechten außerhalb der Kundenansicht erledigen |
| `metrics.unavailable` | Es liegen keine Messwerte vor (Sammler oder Metrikspeicher nicht erreichbar). | letzter Messzeitpunkt | Betreiber: Metrikdienst prüfen; Anzeige zeigt Lücke, keine Nullwerte |
| `unknown` | Unbekannter Fehler. | Fehlercode, `requestId` | `createHelpRequest` (Kontext wird beigelegt) |
