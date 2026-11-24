# UI-Abnahme 2026-11-24 (Aufgabe Q7 von Version 1.2)

Alle neuen Oberflächen wurden in einem echten Browser angesehen (headless Chromium über Playwright), gegen den lokalen Entwicklungs-Stack mit der nexusd-Attrappe. Betrachtet wurden Betreiber (`admin@example.test`) und Kunde (`kunde@example.test`), Desktop 1440×900 und Handy 390×844, dunkles Design; ausgewählte Seiten zusätzlich hell.

Je Seite geprüft: lädt ohne Konsolenfehler und ohne fehlgeschlagene API-Aufrufe, kein waagerechter Überlauf (`scrollWidth > innerWidth`), keine rohen Übersetzungsschlüssel, kein `{{…}}`/`undefined`/`NaN`, Leerzustände mit Erklärung, Tabellen lesbar, Schaltflächen auf dem Handy erreichbar, Bildqualität nach den Regeln aus `components/ui/README.md`. Screenshots liegen nicht im Repository, sondern im Arbeitsordner der Sitzung (`…/scratchpad/q7/`); Dateinamen folgen dem Muster `<rolle>-<d|m>-<dark|light>-<seite>.png` (`d` Desktop, `m` Handy).

Legende: **ok** = ohne Befund, **behoben** = Fehler gefunden und in dieser Aufgabe korrigiert, **offen** = bekannt, nicht in dieser Aufgabe behoben.

## Ergebnis je Bereich

| Bereich | Route | Ergebnis | Screenshots |
|---|---|---|---|
| Einstellungs-Hub | `/system/settings` | ok; Kacheln SSH und Cron sind jetzt aktiv (vorher „bald“). Noch inaktiv: Datenbanken, Zertifikate, Alarme, Integrationen (Seiten fehlen, siehe offen) | `admin-d-dark-system_settings`, `admin-m-dark-system_settings`, `admin-d-light-system_settings`, `admin-m-light-system_settings` |
| Allgemeine Formulare (waf, intrusionPrevention, malware) | `/system/settings/waf` u. a. | **behoben**: Feldnamen wie `disabledRuleIds`, Titel „waf“ statt Texten | `admin-d-dark-system_settings_waf` (vorher), `admin-d-dark-system_settings_intrusionPrevention`, `admin-m-dark-system_settings_waf`, `admin-m-dark-system_settings_malware` |
| Auslastung | `/system/utilization` (3 Tabs) | **behoben**: bei fehlenden Messwerten stand „Niedrigster ∞ %“ und „Höchster -∞ %“; Handy: Beschriftung „Festplatte“ brach um | `admin-d-dark-system_utilization`, `admin-m-dark-system_utilization`, `admin-d-dark-util-breakdown`, `admin-d-dark-util-thresholds`, `admin-m-dark-util-breakdown` |
| Dashboard Betreiber | `/` | **behoben**: Handy, Live-Kachel „Festplatt/e“; Zeilen mit „keine Messung“ sind in der Attrappe normal (CPU und Platte liefert sie nicht) | `admin-d-dark-root`, `admin-m-dark-root`, `admin-m-light-root` |
| Dashboard Kunde | `/` | ok | `kunde-d-dark-root`, `kunde-m-dark-root`, `kunde-d-light-root` |
| Benachrichtigungen und Einstellungen | `/notifications`, `/settings/notifications` | ok (Leerzustand erklärt) | `admin-d-dark-notifications`, `admin-d-dark-settings_notifications`, `kunde-m-dark-notifications`, `kunde-m-dark-settings_notifications` |
| PHP (System) | `/system/php` | **behoben**: Handy, Tabelle brach Buchstabe für Buchstabe um; „Patchstan/d“ auch am Desktop | `admin-d-dark-system_php`, `admin-m-dark-system_php`, `admin-d-light-system_php` |
| PHP (Service-Tab) | `/services/:id?tab=php` | ok | `admin-d-dark-services_01M87B4PC74B8EPWH9SN4MAJ7N_tab_php`, `admin-m-dark-services_01M87B4PC74B8EPWH9SN4MAJ7N_tab_php` |
| Sicherungsziele, Assistent, Richtlinien | `/system/backup-targets` | **behoben**: Typkarten im Assistenten ungleich ausgerichtet; Auswahlfeld „Auswahl“ in der Richtlinie ohne „Bitte wählen“ | `admin-d-dark-system_backup_targets`, `admin-m-dark-system_backup_targets`, `admin-d-dark-wiz-target-1`, `admin-d-dark-wiz-target-2`, `admin-d-dark-dlg-policy` |
| Wiederherstellungs-Assistent | Abo → Sicherungen | **behoben**: Handy, Symbol der Auswahlkarten gequetscht | `kunde-d-dark-wiz-restore`, `kunde-m-dark-wiz-restore`, `kunde-m-dark-subscriptions_01M87B4P89VR9CM3Z3X6XFPVWT_backups` |
| Sicherheit: WAF | `/system/security/waf` | **behoben**: Handy, Seite 449 px breit (unsichtbare Tabelle des Diagramms ragte heraus) | `admin-d-dark-system_security_waf`, `admin-m-dark-system_security_waf`, `admin-d-light-system_security_waf` |
| Sicherheit: Einbruchsabwehr, Virenscan | `/system/security/ips`, `…/malware` | ok (Anmerkung: Engine „Gestört“ ist der Zustand der Attrappe) | `admin-d-dark-system_security_ips`, `admin-d-dark-system_security_malware`, `admin-m-dark-system_security_ips`, `admin-m-dark-system_security_malware` |
| Website-WAF-Karte | Domain-Übersicht | ok | `admin-d-dark-domain-waf` |
| Mail (Kunde) | `/mail`, Domain-Ansicht mit 6 Tabs | **behoben**: Brotkrumen/Kopfzeile „Wird geladen …“; Schalter „Virenprüfung“ im einfachen Modus als runder Klecks; Spam-Tab bei externem Anbieter zeigte einen Fehler | `kunde-d-dark-mail`, `kunde-d-dark-mail_domains_…_tab_spam`, `kunde-m-dark-mail_domains_…`, `kunde-d-dark-mail_domains_…_tab_setup` |
| Mail (Betreiber) | `/system/mail?tab=servers|queue|settings|spam|webmail` | **behoben**: Spam-Tab bei externem Mail-Server (Erklärung statt 409-Fehler) | `admin-d-dark-system_mail_tab_servers`, `admin-d-dark-system_mail_tab_queue`, `admin-d-dark-system_mail_tab_settings`, `admin-d-dark-system_mail_tab_spam` |
| Dateien | `/files`, Abo-Tab Dateien | **behoben**: „1 Umgebungen“ (Einzahl) | `admin-d-dark-files`, `kunde-d-dark-subscriptions_01M87B4P89VR9CM3Z3X6XFPVWT_files` |
| SSH und SFTP (Abo-Tab, Umgebung) | `/subscriptions/:id/ssh`, `/environments/:id/sftp` | ok | `admin-d-dark-subscriptions_01M87B4PM2WJ5MCXG2WM6BFKB0_ssh`, `kunde-m-dark-environments_01M87B4PA4Z7231TK1KPWB9YGZ_sftp` |
| SSH-Übersicht (neu) | `/system/ssh` | **neu** (siehe unten) | `admin-d-dark-system_ssh`, `admin-m-dark-system_ssh`, `admin-d-light-system_ssh` |
| Cron (Umgebung) | `/environments/:id/cron` | ok (Leerzustand erklärt) | `admin-d-dark-environments_01M87B4PNJ686FQN6Y7VX5XEKB_cron`, `kunde-m-dark-environments_01M87B4PA4Z7231TK1KPWB9YGZ_cron` |
| Cron-Übersicht (neu) | `/system/cron` | **neu** (siehe unten) | `admin-d-dark-system_cron`, `admin-m-dark-system_cron` |
| Abo-Baum („Aufbau“) | Abo-Übersicht | **behoben**: Handy/schmale Spalte brach „production“, „Umgebung“, „Service“ Buchstabe für Buchstabe um | `kunde-d-light-subscriptions_01M87B4P89VR9CM3Z3X6XFPVWT`, `admin-d-dark-subscriptions_01M87B4PM2WJ5MCXG2WM6BFKB0` |
| Standardseiten | `/system/default-pages` | **behoben**: Häkchen-Kontrast (Seiten und Vorschau); Farbfeld saß neben der Hilfetext-Unterkante | `admin-d-dark-system_default_pages`, `admin-d-light-system_default_pages`, `admin-m-dark-system_default_pages` |
| Store-Verwaltung | `/system/store-items` | ok (Leerzustand erklärt) | `admin-d-dark-system_store_items`, `admin-m-dark-system_store_items` |
| Server-Domains | `/system/nodes/:id` | **behoben**: Brotkrume „Wird geladen …“ | `admin-d-dark-system_nodes_01M87B4NBDB6KTBHWY5BB7AGQB`, `admin-m-dark-system_nodes_…` |
| Domain umbenennen, DNS | Domain → „Domain ändern“, `…/dns` | ok | `kunde-d-dark-dlg-rename`, `kunde-m-dark-dlg-rename`, `admin-d-dark-domains_01M87B4PQ71MVR0VBWZDRHWC9Q_dns`, `kunde-m-dark-domains_01M87B4PHM6J3ZVY445F0BH3GD_dns` |
| Datenbank-Dienst, Adminer-Bereich | `/services/:id` (Datenbank) | **behoben**: Seitenleiste bot Deployments, Domains, PHP, Dateien, Terminal für eine Datenbank an | `admin-d-dark-services_01M87B4PRPDCDR0AN78R4BGGB4`, `admin-m-dark-services_01M87B4PRPDCDR0AN78R4BGGB4` |

## Behoben (Zusammenfassung)

- Auslastung/Dashboard: „∞ %“ ohne Messwerte (`UtilizationPanel.vue`), Handy-Raster der Live-Kacheln (`LiveCapacity.vue`).
- PHP-Tabelle: Mindestbreite und kein Umbruch der Kopfzeile (`PhpView.vue`).
- WAF-Diagramm: unsichtbare Tabelle verursachte Überlauf (`SecChart.vue`).
- Schalter im einfachen Modus: Kopfhöhe „Touch“ machte den Schalter rund (`Switch.vue`).
- Brotkrumen „Wird geladen …“ bei Server und Mail-Domain (`useCrumbTitle`).
- Seitenleiste eines Datenbank-Dienstes zeigt nur zutreffende Bereiche (`ObjectState.hidden`).
- Abo-Baum, Sicherungs-Assistent, Wiederherstellungs-Assistent, Richtlinien-Auswahl: Layout und „Bitte wählen“.
- Einzahl bei „1 Umgebung“/„1 Service“ (neue Schlüssel `…_one`, die Prüfung verbietet `|` in Texten).
- Spam-Statistik bei externem Mail-Anbieter: Erklärung statt Fehlermeldung (409 `mailserver.external` wird abgefangen).
- Allgemeine Formulare für `waf`, `intrusionPrevention`, `malware`: Titel, Hinweise, Feldtexte und Auswahltexte in de, en, fr, es (`settingsops.*.json`, 65 Felder).
- Standardseite: Häkchen mit 2 px Rand in der Akzentfarbe, kräftigerer Strich und stärkerer Ring (`components/default-pages`, neu gebaut; Tests grün, auch die Kopie in nexusd).

## Bekannte Punkte aus der Aufgabe

- **Wartungsfenster:** eine Quelle der Wahrheit. `MaintenanceSettings` ist jetzt eine Fassade über dem Teilbaum `maintenance` des allgemeinen Abschnitts `updates` (`settings.updates`). `/system/maintenance` (Update-Seite, Update-Lauf, PHP-Wartung) und `/system/settings/updates` (Einstellungs-Hub) lesen und schreiben dasselbe. Der alte Schlüssel `maintenance.settings` wird nur noch als Rückfall gelesen, solange der Abschnitt keine eigenen Werte hat. Test: `MaintenanceTest::testMaintenanceWindowHasOneSourceOfTruth`.
- **Übersicht SSH:** `GET /system/ssh` (`ssh.system.read`, nur Betreiber): alle SSH-Zugänge über alle Abonnements mit Ort, Zugangsart, Zustand, letzter Anmeldung; Kennzahlen; Zustand des Gateways je Server. Seite `/system/ssh`. Nur lesend, Zeilenklick führt in die Umgebung.
- **Übersicht Cron:** `GET /system/cron` (`cron.system.read`, nur Betreiber): alle Jobs mit letztem Lauf, Kennzahlen (Jobs, aktiv, mit Fehler, nie gelaufen), die zehn jüngsten Fehlläufe mit Ausgabe, Filter „nur mit Fehler“. Seite `/system/cron`.
- Beide sind im Vertrag (`contracts/openapi.yaml`, Schemas `SshOverview`, `CronOverview`), im Typ-Schema der UI und in `docs/feature-status.md`. Test: `HostingOverviewTest`.

## Offen

- Hub-Kacheln „Datenbanken und phpMyAdmin“, „Zertifikate“, „Alarme“, „Integrationen“ sind weiter inaktiv („bald“): die Zielseiten gibt es nicht. phpMyAdmin selbst ist nur als Adminer-Bereich in der Datenbank-Dienstseite vorhanden; im Entwicklungs-Stack gibt es statt des Werkzeugs nur eine Meldung.
- Kunden-Konten rufen auf jeder Seite `GET /customers/:id/billing` auf und erhalten im Entwicklungs-Stack 501 (Abrechnungsanschluss nicht eingebaut). Die Oberfläche fängt es ab (kein Banner), der Browser protokolliert es trotzdem.
- `GET /metrics/live` antwortet 429 (`metrics.live_limit`, höchstens 3 offene Datenströme je Person), wenn man in kurzer Zeit zwischen Dashboard und Auslastung wechselt; die Verbindungen werden erst nach einigen Sekunden freigegeben. Kein Fehler im Betrieb, aber sichtbar bei schnellem Wechseln.
- Spam-Statistik für externe Mail-Anbieter: der Server antwortet 409 (beabsichtigt), im Browser erscheint die Zeile in der Konsole.
- Adminer-Bereich: der dritte Absatz des Erklärtexts beginnt klein („läuft nur für …“), die drei Sätze sind unverbunden.
- Auslastung, Handy: die Aufschlüsselungs-Tabelle ist breiter als der Bildschirm und scrollt innen (kein Seitenüberlauf, aber nicht auf einen Blick lesbar).
- Zeit-Eingabefelder zeigen im Browser mit englischer Systemsprache „AM/PM“ (Browserverhalten, kein Fehler der Oberfläche).
- Der Entwicklungs-Stack der nexusd-Attrappe kennt `platform.cell.ensure` nicht: lokale Mail-Zelle und SSH-Zugang anlegen scheitern dort (502). Für die Abnahme wurden ein externer Mail-Server und direkt eingetragene SSH-Zugänge verwendet.
- Nur Deutsch wurde visuell geprüft; fr/es/en nur über die Schlüsselprüfung (`i18n.test.ts`).

## Geändert für die Abnahme

`components/ui/vite.config.ts`: Ports des Entwicklungs-Stacks über `NEXUS_UI_PORT` und `NEXUS_API_PORT` einstellbar (Standard unverändert 5173 und 8080), damit ein zweiter Stack neben dem Haupt-Checkout laufen kann.
