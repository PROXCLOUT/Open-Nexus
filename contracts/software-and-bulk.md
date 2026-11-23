# Vertrag: Software-Update-Center, Sammelaktionen, globale Einstellungen

Ergänzung zu [openapi.yaml](openapi.yaml) (Tags `Software`, `Bulk`, `Settings`). Quelle: Gesamtkonzept 5.2, Begleitdokument 1 (4.5 Updates, 5 Store), Schwachstellen-Matrix N11/N12/N13.

## 1. Update-Center (`Software`)

**Ein Ort** für alles, was sich aktualisieren lässt:

| `SoftwareKind` | Quelle der Versionen | Ziel (`targetId`) | Wer spielt ein |
|---|---|---|---|
| `platform` | Update-Feed ([update-feed.md](update-feed.md)); bestehender Pfad `/system/updates*` bleibt maßgeblich | `platform` | nur Betreiber (`system.update`, `x-reauth`) |
| `runtime` (PHP, Node, …) | signierter Store-Feed mit EOL-Daten | Service-ID | Kunde/Entwickler (`software.update`) |
| `extension` | Store, Installation je Projekt (`extension.update` bleibt Einzelweg) | Installations-ID | Entwickler |
| `template` / `app_package` (WordPress-Kern, Plugins, Themes) | Vorlage, **nur wenn sie Updates im Dienst unterstützt** (`StoreItem`), sonst `software.template_unsupported` | Service-ID | Kunde/Entwickler |
| `database` (Nebenversionen) | Store-Feed | Service-ID | Entwickler; Hauptversionen nur `breaking` mit Bestätigung |

**Regeln (N12, bindend):**

1. **Automatisch** (Wartungsfenster, mit Zustandsprüfung und Rollback): höchstens Sicherheitskorrekturen; **nie** neue Funktionen, **nie** Hauptversionen, **nie** Sprünge von Laufzeit oder Datenbank. Der Kunde darf für **seine** Services zusätzlich `minor` einschalten (bewusst, nicht Standard), höchstens bis zur Server-Decke `updates.customerAutoMax`. Die wirksame Stufe ist die **strengere** aus Server, Abonnement, Projekt (Decke wie bei Limits).
2. **Breaking-Sprünge** (`breaking: true`) nur manuell und mit `acknowledgeBreaking: true` je Ziel; der Plan nennt Breaking Changes, betroffene Services, Ausfallzeit und die Sicherung vorher (`plan.backup_before`, immer vor Datenbank-/App-Updates).
3. **Vor dem Einspielen** wird angekündigt (`software.update_auto_scheduled`, `notifyDaysBefore`, Standard 3), **danach** gemeldet (`software.update_applied` / `software.update_failed`). Kein Update verändert das Verhalten eines Kundenprojekts ohne Ankündigung.
4. **Zustandsprüfung + Rollback:** wie Deployments (N10): erst nach bestandener Prüfung und Beobachtungszeit gilt ein Update als erfolgreich; Fehlschlag setzt zurück (`software.update_failed`, Fehlerzustand `update.failed` bzw. `deployment.health_check_failed`).
5. **Pins** (`pins[]`: Komponente + Version/Muster) verhindern **automatische** Updates; ein manuelles Einspielen darf sie bewusst überschreiben (`overridePins: true`, auditiert). EOL-Versionen lassen sich pinnen, lösen aber weiter `software.eol_*`-Hinweise aus.
6. **Probelauf:** `trialInStaging: true` wendet das Update ausschließlich auf einem frischen Klon der Staging-Umgebung an (Secrets werden nicht kopiert, `plan.secrets_not_copied`); Produktion bleibt unberührt. Voraussetzung: Platz im Limit `maxEnvironmentsPerProject`.
7. **Kundentauglich:** Kunden ohne Entwicklerrolle sehen `summaryKey.simple` („Für Ihre Website ist ein Sicherheitsupdate bereit.“), keine Versionsnummern als Hauptinformation; Entwickler und Betreiber sehen Versionen, Stufe, Hinweise.
8. **Plattform-Updates** erscheinen in `GET /software/updates` nur für Betreiber (`targetType: platform`); `POST /software/updates/apply` leitet sie auf denselben Pfad wie `POST /system/updates/apply` (gleiche Bindung an die verfügbare Version, `409 update.version_changed`). Die Plattform wird nie in einem Stapel mit Kundenzielen verändert (`422 software.platform_not_batchable`, wenn gemischt).

Ereignisse: [events.md](events.md#software-update-center). Jobs: `software.update` (Eltern) mit Kind-Jobs je Ziel.

## 2. Sammelaktionen (`Bulk`)

- **Einheitlicher Ablauf** für `/bulk/subscriptions|services|domains|customers` und `POST /software/updates/apply`: `ids` (≤ 200) oder `filter` → **Plan** (`200`, `BulkPlan`: je Element `would_change` / `skipped` + Grund / `forbidden`, Summen, `planHash`) → **Bestätigen** (`confirm: true` + `planHash`, sonst `409 bulk.plan_changed`) → `202` Eltern-Job (`bulk.run`, `id` = `bulkId`) mit je einem **Kind-Job** je Element (dessen normale Job-Art, `parentJobId`).
- **Fähigkeit je Element** (`x-item-capability`): derselbe Prüfer wie bei der Einzelaktion; fehlt sie, ist das Element `forbidden` (im Plan sichtbar) und wird nie ausgeführt. Nicht sichtbare Elemente erscheinen gar nicht (`404`-Semantik: sie fehlen im Plan, `ids`-Treffer ohne Sicht werden als `skipped` mit `*.not_found` gemeldet, ohne Existenz zu verraten).
- **Nicht stapelbar:** Aktionen mit zweiter Signatur (`x-approval`: Projekt/Umgebung/Sicherung endgültig löschen, Node entfernen) → `422 bulk.action_not_allowed`. `delete` markiert nur (Karenzzeit, N5). Bei `confirm` ist `X-Nexus-Reauth` Pflicht, wenn die Einzelaktion `x-reauth` trägt (`delete`, `apply_settings`, `set_security_tier`, `add_member`).
- **Grenzen:** ≤ 200 Elemente je Anfrage; ≤ 10 bestätigte Sammelaktionen/Minute/Benutzer; ≤ 3 gleichzeitig laufende je Benutzer (`409 bulk.limit_reached`); Parallelität `concurrency` (Standard 5, höchstens 10), je Node höchstens 2 schwere Kind-Jobs gleichzeitig (Verschieben, Neustart); je Kunde höchstens eine Sammelaktion mit `move_node`/`delete`.
- **Teilfehler:** `onError: continue` (Standard) arbeitet weiter, `stop` bricht offene Elemente ab (`canceled`; laufende Kind-Jobs laufen zu Ende). Eltern-Job: `succeeded`, wenn alles `succeeded`/`skipped`; sonst `failed` (Sammelaktion-Status `partial` bzw. `failed`). Je Element `error` (Code + Parameter) und `diagnosis` (N13).
- **Wiederholen:** `POST /bulk/operations/{id}/retry-failed` legt eine **neue** Sammelaktion (`retryOf`) nur für fehlgeschlagene Elemente an; Rechte und Zustand werden neu geprüft. **Abbrechen:** `…/cancel` (sofort, zerstört nichts).
- **Sicherheit:** Sammelaktionen setzen keine Schutzregeln außer Kraft: `set_security_tier` darf nur verschärfen (`security.loosening_forbidden` je Element → `skipped`); `apply_settings` unterliegt der Decke; Quarantäne-Bereiche werden übersprungen (`quarantine.already_active`). Jede Elementaktion wird einzeln auditiert (Akteur = auslösender Benutzer, `metadata.bulk_id`).
- **Idempotenz:** `idempotencyKey` (24 h) → gleicher Eltern-Job bei Wiederholung.

## 3. Globale Einstellungen (`Settings`)

- **Abschnitte:** `general`, `customerDefaults`, `hostingDefaults`, `dns`, `mail`, `backups`, `security`, `notifications`, `updates`, `store`, `legal`, `capacity` (Überbuchung, Warnschwelle, Systemreserve: [capacity.md](capacity.md)), `certificates`, `files`, `terminal`, `ssh`, und seit ADR-0016 `waf`, `intrusionPrevention`, `malware`, `vulnerabilities`, `monitoring` (Fachsichten `/system/waf`, `/system/intrusion-prevention`, `/system/malware`, `/system/vulnerability-feeds` liefern **dieselben Daten** wie `/system/settings/<abschnitt>`; Fähigkeiten dort `waf.system.*`, `ips.*`, `malware.system.*`, `vulnerability.feed.*`). Neue Felder in `security`: `geoip`, `threatMap`, `situationReport`, `eventRetention`. Abrechnung bleibt eigener Bereich (`/system/billing`), erscheint in der UI aber im selben „Werkzeuge und Einstellungen“.
- **Fähigkeiten:** `settings.read` (Betreiber lesen), `settings.manage` (ändern); Abrechnung `billing.manage`. Die UI zeigt Abschnitte, deren Fähigkeit fehlt, nicht.
- **Standardwerte wirken nur auf Neues.** Bestehende Abonnements/Projekte/Services behalten ihre Werte; wer bestehende ändern will, nutzt eine Sammelaktion (`apply_settings`, `set_update_policy`, …). Ausnahmen mit sofortiger Wirkung: Sicherheitsboden (`security.*` gilt als Mindestmaß für alle), Aufbewahrung, Benachrichtigungen, Branding.
- **Boden und Decke:** Sicherheitsstandards sind ein **Boden** (Abonnements dürfen nur strenger); `updates.customerAutoMax` ist eine **Decke**. `hostingDefaults` darf Cache, WAF und Bot-Schutz nicht ausschalten (Regeln ab Werk). `aiCrawlerDefault` (offene Entscheidung 8) ist konfigurierbar, Standard `slow`.
- **Geheimnisse** (SMTP-Passwort) write-only, geschwärzt, `reauth`. **Erneute Bestätigung bedingt** je Feld (`SettingsField.reauth`): Panel-Hostname, SMTP-Zugang, `dns.baseDomain`/Adapter, Sicherung-Ziele, alle `security.*`, `customerDefaults.selfServiceSignup`, `store.*`, `legal.*`.
- **Sperrschutz:** `security.operatorIpAllowlist` muss die IP des Änderers enthalten; `security.mfaPolicy.operator` darf nicht gelockert werden, solange ein Betreiber ohne MFA existiert (`422 settings.invalid`, `reason: operator_without_mfa`).
- **Audit/Ereignis:** `settings.section.changed` (Feldnamen, Vorher/Nachher ohne Geheimnisse), Ereignis `settings.changed`. Optimistische Sperre über `version` (`409 settings.version_conflict`).
- **Formular-Erzeugung:** `GET /system/settings/schema` liefert je Feld `labelKey`, `hintKey`, `helpKey`, `exampleKey` (siehe [i18n.md](i18n.md)); ein Test stellt sicher, dass jedes Feld der Abschnittsschemas im Schema vorkommt und alle vier Schlüssel in `de` und `en` existieren.
