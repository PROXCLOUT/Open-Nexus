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
| `store.script_failed` | Das Installationsskript einer Store-Vorlage ist mit Fehler beendet. | letzte Skriptzeilen (`store:script`, Geheimnisse geschwärzt) | `store.item.test` (Testlauf unter Store verwalten); sonst Eingaben prüfen und erneut installieren |
| `store.test_run_failed` | Der Testlauf einer Store-Vorlage ist abgebrochen, weil ein Schritt in der Kopie (Sicherung, Klon, Datenbank, Website, Netzfreigabe, Skript) mit einem nexusd-Fehler scheiterte. | fehlgeschlagener Schritt mit Operation, Fehlercode und der bereinigten Meldung von nexusd (`store:test_run`), letzte Zeilen der letzten Skriptausgabe (`store:script`, Geheimnisse geschwärzt); das vollständige Protokoll steht am Job (`getJobLog`) | `store.item.test` (Meldung lesen, Ursache beheben, Testlauf wiederholen) |
| `deployment.restart_loop` | Die neue Version startet immer wieder neu. | Neustartzahl, letzte Logzeilen | `service.rollback` → `rollbackService`; sonst Logs ansehen |
| `deployment.health_check_failed` | Die Zustandsprüfung (`path`) antwortet nicht mit Erfolg. | Prüfpfad, Antwortcode, Zeit | Prüfpfad ändern → `updateService`; Rollback ist bereits erfolgt |
| `deployment.build_failed` | Der Build ist fehlgeschlagen. | letzte Build-Zeilen | Logs; Quelle ändern → `updateService` |
| `deployment.build_resource_limit` | Der Build hat Zeit- oder Speichergrenze überschritten. | `outcome: timeout\|oom`, Grenzwert | Build-Limits des Plans prüfen → Hilfe/Plan wechseln |
| `deployment.policy_violation` | Die Konfiguration verletzt eine Sicherheitsregel. | Regel-IDs, Fundstelle | Einstellung korrigieren; Ausnahme beantragen (Hilfe) |
| `deployment.image_pull_failed` | Das Image konnte nicht geladen werden. | Image, Fehlermeldung | Name/Tag prüfen → `updateService` |
| `deployment.git_auth_failed` | GitHub hat den Deploy-Key des Services nicht akzeptiert (nicht eingetragen, nur mit Schreibrecht neu angelegt, Repository falsch) oder der Service hat noch keinen Schlüssel. | Repository, Fingerabdruck des Schlüssels | Öffentlichen Schlüssel bei GitHub eintragen (Repository → Settings → Deploy keys, nur lesend), dann „Verbindung prüfen“ → `getServiceGitKey` |
| `deployment.git_fetch_failed` | Das private Repository konnte nicht gelesen werden (Branch oder Tag fehlt, Host-Schlüssel von github.com weicht ab, zu groß, Zeitüberschreitung, Netz). | nexusd-Code (`git.ref_not_found`, `git.host_key_mismatch`, `git.too_large`, `git.timeout`, `git.fetch_failed`) | Branch prüfen, „Verbindung prüfen“ → `checkServiceGitKey`; bei `git.host_key_mismatch` Betreiber verständigen |
| `deployment.git_url_credentials` | Die gespeicherte Git-URL enthält Zugangsdaten (`user:token@`); sie werden nicht verwendet und nicht stillschweigend entfernt (ADR-0031). | – (die URL erscheint nie im Klartext) | URL ohne Zugangsdaten setzen, für private Repositories den Deploy-Key nutzen → `updateService` |
| `deployment.private_git_disabled` | Private Git-Repos sind abgeschaltet (Einstellung des Betreibers oder Zugangsschalter `privateGit` des Abonnements). | Code | Betreiber um Freigabe bitten (Hilfe) |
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
| `node.multi_disabled` | Der Mehrknotenbetrieb ist bis zur Abnahme (ADR-0029, Phase 2) stillgelegt. | – | keine; Server lassen sich noch nicht verbinden |
| `node.not_active` | Der Worker ist beigetreten, aber noch nicht aktiviert. | Zustand `joined` | Aufnahme abschließen (`node.admit`, `node.activate`) |
| `node.not_admitted` | Der Server steht nicht in der Liste aufgenommener Nodes oder wurde gesperrt; es gab keinen Verbindungsversuch. | Kennung | Server aufnehmen; bei Sperre: neu aufsetzen und neu aufnehmen |
| `node.pin_mismatch` | Der Schlüssel des Servers weicht vom aufgenommenen ab (Neuinstallation oder Angriff). | erwartet/gefunden (Fingerabdrücke) | Server prüfen; nur erneute Aufnahme, nie stilles Übernehmen |
| `node.role_forbidden` | Die Aktion ist für die Rolle dieses Servers nicht erlaubt (z. B. Mail auf einem Web-Worker). | Operation, Rolle | Aktion auf dem Hauptserver ausführen |
| `node.address_invalid` | Die Adresse ist für einen Server nicht zulässig (Loopback, Link-Local, Zellennetz, Name statt IP). | Adresse | gültige IP-Adresse mit Port 7701 eintragen |
| `node.join_proof_failed` | Der neue Server konnte sich nicht ausweisen (falscher Server unter der Adresse, Datei abgelaufen, zu viele Versuche). | Versuch | Adresse prüfen; neue Beitrittsdatei erzeugen |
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
| `certificate.dns_not_pointing` | Let's Encrypt erreicht die Domain nicht (Challenge `http-01`): sie zeigt nicht auf diesen Server (oder liegt hinter einem Proxy). | erwartetes Ziel, gefundenes Ziel, ACME-Fehler | DNS ändern (Text, `dnsTarget`) oder `dns-01` wählen → `updateCertificate`; danach `renewCertificate` |
| `certificate.rate_limited` | Der Aussteller hat zu viele Anfragen für diese Domain abgelehnt. | Grenze, frühester neuer Versuch | warten (`retryAfter`); zum Testen `letsencrypt-staging` → `updateCertificate`; Platzhalter statt vieler Einzel-Zertifikate |
| `certificate.caa_forbids` | Ein CAA-Eintrag der Domain erlaubt Let's Encrypt nicht. | gefundene CAA-Einträge | CAA ergänzen → `createDnsRecord` (`0 issue "letsencrypt.org"`); dann `renewCertificate` |
| `certificate.dns01_failed` | Der DNS-Eintrag für die Prüfung (`_acme-challenge`) konnte nicht gesetzt oder gefunden werden. | Anbieter, Fehlercode, Zone | DNS-Anbieter prüfen → `testDnsProvider`; Zone vorhanden? → `getDnsZone` |
| `certificate.expiring` | Die Erneuerung scheitert, das Zertifikat läuft bald ab. | `notAfter`, letzter Fehler | Ursache der letzten Ausstellung beheben, `renewCertificate`; eigenes Zertifikat: neues hochladen → `uploadCustomCertificate` |
| `certificate.expired` | Das Zertifikat ist abgelaufen, Besucher sehen eine Warnung. | `notAfter` | `renewCertificate`; bei eigenem Zertifikat neues hochladen |
| `dns.delegation_mismatch` | Die Nameserver beim Registrar stimmen nicht mit denen dieser Zone überein; Einträge hier wirken nicht. | erwartete und gefundene NS | Nameserver beim Registrar ändern (Text mit Kopierknöpfen) → danach `checkDnsZone` |
| `dns.dnssec_ds_missing` | DNSSEC ist an, aber der DS-Eintrag fehlt beim Registrar. | `dsRecords` | DS-Eintrag beim Registrar setzen (Text); bis dahin ist DNSSEC wirkungslos |
| `dns.sync_lag` | Ein zweiter Nameserver hinkt hinterher; Antworten können kurz abweichen. | Seriennummer je Node, Verzug | `syncDnsZone`; Node/Netz prüfen (Betreiber) |
| `dns.provider_auth_failed` | Der DNS-Anbieter lehnt den Zugang ab. | Anbieter, HTTP-Status (nie das Token) | neues Token → `updateDnsProvider`; `testDnsProvider` |
| `dns.record_conflict` | Der Eintrag verträgt sich nicht mit vorhandenen (z. B. CNAME neben anderen Einträgen). | Name, Typ, Konflikt | Eintrag ändern → `updateDnsRecord` bzw. `deleteDnsRecord` |
| `mail.rdns_missing` | Die Absender-IP hat keinen oder einen falschen Reverse-DNS-Namen; viele Empfänger lehnen Mail ab. | IP, gefundener PTR, erwartet | PTR beim Hoster setzen (Text, Betreiber); `checkMailServer` |
| `mail.spf_invalid` | Der SPF-Eintrag fehlt oder erlaubt unseren Server nicht. | gefundener Wert, erwartet | Verwaltbare Zone (eigene Zone oder Cloudflare-Konto): **ein** Schritt `publishMailDomainDns` („DNS-Einträge automatisch setzen“, SPF wird mit vorhandenem Eintrag und Relais-Include zusammengeführt); sonst nur der Text mit dem Wert zum Kopieren, **nie ein Aufruf mit leerer Zonen-ID** |
| `mail.dkim_missing` | Der DKIM-Schlüssel steht nicht im DNS. | Selektor, erwarteter Name | `publishMailDomainDns` bei verwaltbarer Zone, sonst Wert (`dnsValue`) zum Kopieren; danach `checkMailDeliverability` |
| `mail.dmarc_missing` | Ein DMARC-Eintrag fehlt. | gefundener Wert | `publishMailDomainDns` bei verwaltbarer Zone (Vorschlag `p=none`), sonst Wert zum Kopieren |
| `mail.incoming_unreachable` | Der Mail-Server ist nur über den Cloudflare Tunnel erreichbar (keine öffentliche Adresse, kein Port 25): eingehende Mail kann nicht ankommen; es wird kein MX auf ihn gesetzt. | Host | Öffentliche Adresse am Server eintragen (Betreiber) oder MX bei einem anderen Mail-Dienst; kein Aufruf |
| `mail.blacklisted` | Die Versand-IP steht auf einer Sperrliste; Mail kommt nicht an. | Listenname (nur Betreiber), IP | Ursache klären (Missbrauch?), Austragung beim Listenbetreiber beantragen (Text); Kunde: Hilfe anfordern |
| `mail.port25_blocked` | Der Hoster blockiert Port 25; Mail kann nicht zugestellt/empfangen werden. | Richtung, Test | Betreiber: Freischaltung beim Hoster oder Smarthost → `updateMailServer` |
| `mail.server_offline` | Der Mail-Server antwortet nicht. | letzte Antwort, Node | `checkMailServer`; Node prüfen (Betreiber) |
| `mail.replication_lag` | Der Standby-Mailserver hinkt hinterher. | Verzug, Peer | `getMailQueue`; Netz zwischen den Nodes prüfen (Betreiber) |
| `mail.quota_exceeded` | Das Postfach ist voll; neue Mail wird abgelehnt. | Belegung, Kontingent | Kontingent erhöhen → `updateMailbox`; aufräumen |
| `mail.sending_blocked` | Der Versand dieses Postfachs ist gesperrt (Limit oder Missbrauchsverdacht). | Grund, Zähler | Betreiber prüft; Passwort ändern → `setMailboxPassword`; Hilfe anfordern |
| `ingress.tunnel_down` | Der Cloudflare Tunnel ist nicht verbunden; Websites sind von außen nicht erreichbar. | Verbindungen, letzter Kontakt | `testIngress`; Token prüfen → `updateIngress` (Betreiber) |
| `ingress.token_invalid` | Das Tunnel-Token oder das API-Token wird abgelehnt. | HTTP-Status (nie das Token) | neues Token → `updateIngress` |
| `package.vulnerable` | Das Paket enthält bekannte Sicherheitslücken. | Kennungen, Schwere, behoben in | andere Version wählen → `lookupPackage`; Ausnahme beantragen (Betreiber) |
| `package.integrity_mismatch` | Die Prüfsumme des Pakets stimmt nicht mit der erwarteten überein; Installation abgebrochen. | erwartet, gefunden (gekürzt) | erneut planen → `installProjectPackage`; Quelle prüfen (Betreiber); Hilfe |
| `package.license_forbidden` | Die Lizenz des Pakets ist nach der Richtlinie nicht erlaubt. | SPDX-Kennung, Richtlinie | anderes Paket; Richtlinie ändern (Betreiber) |
| `package.script_blocked` | Das Paket braucht ein Installationsskript, das nicht erlaubt ist. | Paket, Hook | mit Begründung erlauben → `installProjectPackage` (`allowScripts`) |
| `package.source_unreachable` | Die Quelle (Spiegel) ist nicht erreichbar. | Quelle, Fehlercode | später erneut; `syncStoreSource` (Betreiber) |
| `runtime.eol` | Die gewählte Laufzeit-Version erhält keine Sicherheitsupdates mehr. | Version, EOL-Datum | auf unterstützte Version wechseln → `updateService` |
| `runtime.lockfile_missing` | Für die Node.js-App fehlt die Lockfile. | erwartete Dateien | Lockfile ins Repository legen (Text); Ausnahme beantragen |
| `runtime.command_invalid` | Der Install-, Build- oder Startbefehl enthält nicht erlaubte Zeichen oder ein nicht erlaubtes Programm. | Feld, Zeichen | Befehl vereinfachen → `updateService` |
| `runtime.start_undetected` | Im hochgeladenen Archiv wurde kein Startbefehl gefunden und keiner angegeben. | Kandidaten (Dateien) | Startbefehl eintragen (z. B. `node server.mjs`) → `createDeployment` mit neuem Archiv oder `updateService` |
| `upload.not_found` | Das hochgeladene Archiv gibt es nicht (mehr) (abgelaufen oder bereits verwendet). | Archiv-Kennung | Archiv erneut hochladen → `createServiceUpload` |
| `env.platform_managed` | `PORT`, `PUBLIC_URL` und `TRUST_PROXY` setzt die Plattform für hochgeladene Node-Apps; eigene Werte sind nicht erlaubt. | Variablenname | Variable entfernen; die Adresse ändert sich über Domains |
| `files.conflict` | Die Datei wurde inzwischen geändert (anderer Benutzer oder Deployment). | eigene und aktuelle `mtime` | neu laden und Änderungen zusammenführen (Editor zeigt Unterschied) |
| `files.path_denied` | Dieser Pfad ist nicht zugänglich. | Pfad, Regel | anderen Pfad wählen |
| `files.archive_unsafe` | Das Archiv enthält Pfade oder Verknüpfungen außerhalb des Zielordners oder überschreitet die Grenzen. | erster Eintrag, Regel | Archiv prüfen/neu packen |
| `terminal.unavailable` | Das Terminal ist ausgeschaltet oder die Zelle läuft nicht. | Einstellung, Zellenzustand | Service starten → `startService`; Betreiber: `settings.terminal` |
| `dbadmin.unavailable` | Die Datenbank-Verwaltung im Browser ist ausgeschaltet, das Werkzeug passt nicht zur Engine oder die Datenbank läuft nicht. | Einstellung `database.adminTools`, Engine, Dienstzustand | Datenbank starten → `startService`; Betreiber: Einstellung `database.adminTools` |
| `ssh.key_invalid` | Der öffentliche Schlüssel ist nicht zulässig (Typ, Länge, Format oder Optionen). | Grund | anderen Schlüssel erzeugen (Text: `ssh-keygen -t ed25519`) |
| `waf.rule_invalid` | Die eigene WAF-Regel ist ungültig oder verwendet nicht erlaubte Direktiven. | Zeile, Fehlercode der Prüfung | Regel ändern → `updateWafCustomRule`; erneut prüfen → `validateWafCustomRule` |
| `waf.false_positive_suspected` | Die WAF blockiert wiederholt dieselbe Anfrage einer eigenen Funktion; vermutlich Fehlalarm. | Regel-ID, Pfad, Zahl der Treffer | Ausnahme mit Grund und Ablauf → `createWafExclusion`; zuerst Modus `detect` → `updateSiteWaf` |
| `waf.apply_failed` | Die WAF-Konfiguration konnte in der Edge nicht geladen werden; die vorige Fassung bleibt aktiv. | Fehler der Prüfung (`caddy validate`), Regel | Betreiber: eigene Regel deaktivieren → `deactivateWafCustomRule` |
| `ips.engine_unhealthy` | Die Einbruchsabwehr antwortet nicht; Angriffe werden zurzeit nicht automatisch gesperrt. | Node, Engine, letzter Kontakt | Betreiber: Zustand prüfen → `getIntrusionPreventionStatus`; Engine wechseln → `switchIntrusionPreventionEngine` |
| `ips.self_ban_blocked` | Die Sperre betrifft eine geschützte Adresse (eigene, erlaubnislistete oder Betreiber-IP). | Ziel, Regel | anderes Ziel wählen |
| `malware.scanner_unavailable` | Auf diesem Node läuft kein Scanner (Rolle `scanner` fehlt oder Scanner nicht gesund). | Node, Rolle, Zustand | Betreiber: Rolle zuweisen → `updateNode`; Kunde: Hilfe anfordern |
| `op.not_implemented` | Das Backend dieses Servers kennt die Operation noch nicht (Incus-Meldung „not implemented“). Wird nicht wiederholt, der Auftrag endet mit diesem Code. | Operation, Backend | Betreiber: Funktion steht auf diesem Backend noch nicht zur Verfügung; Version prüfen |
| `malware.scan_failed` | Der Scan ist fehlgeschlagen oder blieb unvollständig. | Fehlercode, Zahl übersprungener Dateien, Zeitüberschreitung | erneut starten → `createMalwareScan`; Pfade einschränken; Grenzen prüfen (Betreiber) |
| `malware.signatures_outdated` | Die Virensignaturen sind veraltet; neue Schadsoftware wird möglicherweise nicht erkannt. | Stand, Alter, Quelle | Betreiber: `updateMalwareSignatures`; Spiegel prüfen → `getSystemMalware` |
| `malware.quarantine_restore_conflict` | Die Datei kann nicht zurückgeholt werden, weil am Ort schon eine Datei liegt. | Pfad | vorhandene Datei prüfen (Dateimanager); später erneut |
| `wordpress.update_failed` | Das WordPress-Update ist fehlgeschlagen; der vorige Stand wurde wiederhergestellt. | Komponente, WP-CLI-Fehlercode (gekürzt), Zustandsprüfung | Probelauf im Staging → `updateWordpress` mit `trialInStaging`; Plugin prüfen → `updateWordpressPlugin` |
| `wordpress.not_detected` | In diesem Pfad wurde keine WordPress-Installation gefunden. | Pfad | Bestand neu erfassen → `scanWordpress` |
| `wordpress.staging_unavailable` | Es gibt keine Staging-Umgebung oder das Limit ist erreicht. | Limit, vorhandene Umgebungen | Umgebung anlegen → `createEnvironment`; Limit prüfen |
| `backup.policy_failing` | Die Sicherung nach dieser Richtlinie schlägt wiederholt fehl. | Ziel, Fehlercode, Zahl der Fehlschläge | Ziel prüfen → `testBackupTarget` (Betreiber); jetzt ausführen → `runBackupPolicy` |
| `backup_target.can_delete` | Die Zugangsdaten dieses Ziels dürfen Sicherungen löschen; ein Angreifer mit dem Server könnte sie vernichten (N5). | Ziel, Klasse `write` | Schlüssel nur mit Schreib- und Lese-Recht neu erstellen (Anleitung je Anbieter, Text) → `updateBackupTarget`; Objektsperre einschalten |
| `backup_target.unreachable` | Das Sicherungsziel ist nicht erreichbar oder lehnt die Zugangsdaten ab. | Ziel, Fehlercode (nie Zugangsdaten) | `testBackupTarget`; Zugangsdaten erneuern → `updateBackupTarget` |
| `backup.repository_corrupt` | Die Prüfung des restic-Repositories hat Fehler gefunden. | Zahl der Fehler, Pack-Kennungen (gekürzt) | weitere Kopie nutzen; Betreiber: `checkResticRepository` mit Datenprüfung; Hilfe anfordern |
| `backup.rule321_violated` | Die Sicherung erfüllt die 3-2-1-Regel nicht (zu wenige Kopien, Orte oder keine Kopie außerhalb). | fehlende Teile (`missing`) | weiteres Ziel hinzufügen → `updateBackupPolicy` |
| `monitor.target_not_owned` | Das Ziel gehört nicht zu Ihrem Bereich und darf nicht geprüft werden. | Ziel | eigene Domain wählen; Domain verifizieren → `verifyDomain` |
| `monitor.location_silent` | Ein Prüfstandort meldet nicht; Ausfälle werden dort nicht erkannt. | Standort, letzte Meldung | Betreiber: Agent prüfen; Token erneuern → `updateMonitorLocation` |
| `vulnerability.feed_failed` | Eine Schwachstellen-Quelle konnte nicht abgeglichen werden; die Bewertung kann veraltet sein. | Quelle, Fehlercode, Alter | Betreiber: `syncVulnerabilityFeeds`; Spiegel prüfen |
| `vulnerability.no_fix` | Für diese Schwachstelle gibt es noch kein Update. | Komponente, Version | abschwächen (Plugin deaktivieren, WAF-Regel) → `setVulnerabilityMitigation`; Risiko übernehmen (Betreiber) → `acceptVulnerabilityRisk` |
| `security.geoip_unavailable` | Die Länderzuordnung ist nicht verfügbar; die Karte zeigt keine Herkunft. | Datenbankstand | Betreiber: Einstellungen `security.geoip` prüfen |
| `security.situation_report_unavailable` | Der KI-Lagebericht ist nicht verfügbar (ausgeschaltet, kein Modell oder keine Einwilligung). | Grund (`disabled`, `not_assigned`, `consent_required`, `provider_unreachable`) | Modell zuweisen → `createAiAssignment`; Einwilligung erteilen; Regelbasierte Auffälligkeiten bleiben → `listSecurityAnomalies` |
| `unknown` | Unbekannter Fehler. | Fehlercode, `requestId` | `createHelpRequest` (Kontext wird beigelegt) |
