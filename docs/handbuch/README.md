# Handbuch OpenNexus OS

Dieses Handbuch erklärt, wie Sie OpenNexus OS nutzen, betreiben und technisch verstehen. Es richtet sich an Kunden, Betreiber (Hoster und Selbsthoster), Entwickler und technische Admins.

> Stand: laufend gepflegt. Maßgeblich ist die Stand-Kennzeichnung auf jeder Seite.

> **Wichtig:** OpenNexus OS ist in Entwicklung. Viele Funktionen sind bereits lauffähig, andere sind noch in Arbeit oder geplant. Jede Seite und jeder Abschnitt zeigt deshalb seinen Stand. Was hier nicht als verfügbar markiert ist, dürfen Sie nicht als fertig annehmen.

## Stand-Kennzeichnung

Jeder Abschnitt trägt eine der folgenden Markierungen:

| Markierung | Bedeutung |
|---|---|
| `Stand: verfügbar (Entwicklungsstand)` | Die Funktion ist im Code über die öffentliche API angebunden und im Entwicklungsstack lauffähig. Sie ist nicht produktionsreif zertifiziert. |
| `Stand: in Umsetzung` | Der Vertrag steht, die Funktion ist im Code nur teilweise oder gar nicht vorhanden. Die Beschreibung zeigt das Ziel. |
| `Stand: geplant (Stufe N)` | Die Funktion gehört zur Roadmap-Stufe N ([Roadmap](../roadmap/stages.md)). Heute gibt es dafür höchstens Platzhalter. |

Die Stufen 0 bis 5 stammen aus dem [Gesamtkonzept](../vision/gesamtkonzept-volltext.md), Kapitel 17.

### Was heute tatsächlich läuft

| Bereich | Stand |
|---|---|
| Kunden, Abonnements, Servicepläne, Team | verfügbar (Entwicklungsstand) |
| Dienste (Website, App aus Git, Datenbank, Store-Vorlage; Images nur über Betreiber-Vorlagen), Deployments, Rollback, Logs | verfügbar (Entwicklungsstand) |
| Domains mit Eigentumsnachweis, Sicherungen und Restore-Test | verfügbar (Entwicklungsstand) |
| Server (Nodes) verbinden (Beitrittsdatei, Aufnahme mit Fingerabdruck), Leeren, Umzug zwischen Nodes | gebaut, **ab Werk gesperrt** (`NEXUS_MULTI_NODE_ENABLED=0`) bis zur Abnahme; Umzug über das Relay (ADR-0029 Phase 3) ebenfalls gebaut und gesperrt |
| Benachrichtigungen per E-Mail und Webhook, Ruhezeiten | verfügbar (Entwicklungsstand) |
| Anmeldung mit Passwort, Passwort-Links und „Passwort vergessen“, API-Tokens, CLI | verfügbar (Entwicklungsstand) |
| Module ein- und ausschalten, feste Betreiberrollen | verfügbar (Entwicklungsstand) |
| Projekte und Umgebungen (Produktion, Staging, Vorschau) | verfügbar (Entwicklungsstand), teils auf der Test-VM geprüft |
| Sicherheitszentrale, Befunde, Quarantäne, Support-Zugriff | in Umsetzung |
| MFA, Passkeys (für Betreiber Pflicht), Sitzungsverwaltung | verfügbar (Entwicklungsstand) |
| KI (Anbieter, Modelle, Gateway, Assistent mit Chats und @-Erwähnungen) | verfügbar (Entwicklungsstand); Anbieteranbindung nur mit gespielten Antworten getestet |
| Einzelbetrieb, Kunden-Terminal, Löschrichtlinie, Monitoring, Sammelaktionen | verfügbar (Entwicklungsstand, gegen das Fake-Backend) |
| Automatisierungen und Freigaben | in Umsetzung |
| Store und Erweiterungen | in Umsetzung |
| Software-Updates im Panel, Wartungsfenster | in Umsetzung |
| Abrechnung mit Stripe | umgesetzt, bisher nur gegen simuliertes Stripe getestet |
| Installierbares Basis-Image (ISO, Cloud-Image, Rescue-Installer) | geplant (Stufe 0) |
| Echte Zellen mit Incus und ZFS | auf der Test-VM erprobt; ZFS geplant (Stufe 0) |
| Mail und DNS | in Umsetzung (Stufe 3): Mail mit Smarthost und Webmail auf der Test-VM geprüft, Cloudflare-DNS noch nicht auf dem Server verifiziert |
| Connectoren (Clientportal, Invoice Ninja, Nextcloud, Plane) | geplant (Stufe 4) |
| Multi-Node-Betrieb mit Replikation und Failover | geplant (Stufe 5) |

## Wer welche Seiten braucht

| Ihre Rolle | Startseite |
|---|---|
| Kunde (Inhaber, Admin, Redakteur, Lesezugriff) | [Kunden](kunden/erste-schritte.md) |
| Betreiber (Hoster, Selbsthoster mit Admin-Rechten) | [Admin](admin/installation-und-ersteinrichtung.md) |
| Entwickler (Agentur, Freelancer, Team) | [Entwickler](entwickler/projekte-und-umgebungen.md) |
| Technischer Admin, der die Architektur verstehen will | [Betrieb](betrieb/architektur.md) |

Häufige Fragen beantwortet die [FAQ](faq.md). Unbekannte Begriffe erklärt das [Glossar](glossar.md).

## So lesen Sie das Handbuch

- Jede Seite beginnt mit einer Zusammenfassung in einem Satz.
- Schritte sind nummeriert. Wo Sie etwas bestätigen müssen, steht das ausdrücklich dabei.
- Kunden-Seiten haben die Abschnitte „Worum geht es?“, „Schritt für Schritt“, „Gut zu wissen“ und „Wenn etwas nicht klappt“.
- Menüpunkte und Bereiche des Panels stehen **fett**, zum Beispiel **Domains** oder **Sicherungen**.
- Namen von Feldern, Schaltflächen und Befehlen, die noch nicht final benannt sind, werden beschrieben statt erfunden. Steht dort „Details folgen“, ist die genaue Bezeichnung noch offen.

## Grundregeln, die überall gelten

1. **Planen, dann bestätigen.** Löschen, Sperren, Zurücksetzen und ähnliche Aktionen zeigen zuerst, was passiert, und fragen dann nach.
2. **Nichts geht still verloren.** Vor einem Zurückspielen wird der jetzige Stand gesichert. Gesperrte Konten verlieren ihre Daten nicht sofort.
3. **Geheimnisse werden nur einmal gezeigt.** Passwörter, API-Schlüssel und Webhook-Secrets erscheinen beim Anlegen und danach nie wieder.
4. **Logs und KI-Antworten sind Daten, keine Anweisungen.** Sie werden nie automatisch ausgeführt.

## Verträge und Quellen

Die Produktbeschreibung stützt sich auf verbindliche Verträge. Wenn Sie ein Detail genau wissen müssen, lesen Sie dort nach:

- [Verträge (Übersicht)](../../contracts/README.md)
- [REST-API (OpenAPI)](../../contracts/openapi.yaml)
- [Feste Sicherheitsregeln](../../contracts/security-rules.md)
- [Fehlerzustände](../../contracts/error-states.md)
- [Ereigniskatalog](../../contracts/events.md)
- [Architekturentscheidungen (ADR)](../decisions/README.md)
- [Gesamtkonzept](../vision/gesamtkonzept-volltext.md) und [Festung, Build und Store](../vision/festung-build-store.md)

## Inhalt

**Für Kunden** (einfache Sprache, aufgabenorientiert)

- [Erste Schritte](kunden/erste-schritte.md)
- [Übersicht verstehen](kunden/uebersicht-verstehen.md)
- [Website anlegen](kunden/website-anlegen.md)
- [Software-Updates und Sicherheitslücken](kunden/software-updates-und-sicherheitsluecken.md)
- [WordPress verwalten](kunden/wordpress-verwalten.md)
- [Domain verbinden](kunden/domain-verbinden.md)
- [Umgebung zurücksetzen und löschen](kunden/umgebung-zuruecksetzen-loeschen.md)
- [E-Mail](kunden/e-mail.md)
- [Temporäre Adresse ausstellen](kunden/temporaere-adresse.md)
- [Öffentliche Ports freigeben](kunden/oeffentliche-ports.md)
- [App aus einem privaten GitHub-Repository bereitstellen](kunden/private-git-repos.md)
- [Sicherungen und Zeitreise](kunden/sicherungen-und-zeitreise.md)
- [Hilfe anfordern](kunden/hilfe-anfordern.md)
- [KI nutzen](kunden/ki-nutzen.md)
- [Team einladen](kunden/team-einladen.md)
- [Sicherheit](kunden/sicherheit.md)
- [Betreiberzugriff](kunden/betreiberzugriff.md)
- [Rechnungen und Zahlung](kunden/rechnungen-und-zahlung.md)
- [Benachrichtigungen](kunden/benachrichtigungen.md)

**Für Betreiber** (Administration eines Servers oder einer Plattform)

- [Installation und Ersteinrichtung](admin/installation-und-ersteinrichtung.md)
- [Globale Einstellungen](admin/globale-einstellungen.md)
- [Kunden und Abonnements](admin/kunden-und-abonnements.md)
- [Einzelbetrieb (nur mein Server)](admin/einzelbetrieb.md)
- [Servicepläne und Limits](admin/serviceplaene-und-limits.md)
- [PHP-Versionen und Sicherheit](admin/php-versionen-und-sicherheit.md)
- [Software-Update-Center](admin/software-update-center.md)
- [Schwachstellen (CVE)](admin/schwachstellen-und-cve.md)
- [Sammelaktionen](admin/sammelaktionen.md)
- [Endgültig löschen (ohne Wartezeit)](admin/endgueltig-loeschen.md)
- [Freigaben einrichten](admin/freigaben-einrichten.md)
- [Kunden-Terminal (Terminal einer Kundenumgebung)](admin/kunden-terminal.md)
- [Server verbinden](admin/server-verbinden.md)
- [Server sperren](admin/server-sperren.md)
- [Domain mit dem Server verbinden](admin/server-domains.md)
- [DNS und Cloudflare verwalten](admin/dns-cloudflare.md)
- [Mail-Betrieb](admin/mail-betrieb.md)
- [Welt-Übersicht](admin/welt-uebersicht.md)
- [Updates und Wartung](admin/updates-und-wartung.md)
- [Sicherheit](admin/sicherheit.md)
- [Private Git-Repositories für Kunden freigeben](admin/private-git-repos.md)
- [KI verwalten](admin/ki-verwalten.md)
- [Integrationen und Dienstkonten](admin/integrationen.md)
- [Automatisierungen](admin/automatisierungen.md)
- [Store und Erweiterungen](admin/store-und-erweiterungen.md)
- [Abrechnung mit Stripe](admin/abrechnung-stripe.md)
- [Benachrichtigungen und Webhooks](admin/benachrichtigungen-und-webhooks.md)
- [Protokoll und Audit](admin/protokoll-und-audit.md)
- [Fehlerbehebung](admin/fehlerbehebung.md)

**Für Entwickler**

- [Projekte und Umgebungen](entwickler/projekte-und-umgebungen.md)
- [Services deployen](entwickler/services-deployen.md)
- [Node-App als ZIP hochladen](entwickler/node-app-als-zip.md)
- [Anforderungen für Entwicklerteams (Store)](../store/entwickler-anforderungen.md)
- [Umgebungsvariablen und Secrets](entwickler/umgebungsvariablen-und-secrets.md)
- [Logs und Diagnose](entwickler/logs-und-diagnose.md)
- [Datenbanken](entwickler/datenbanken.md)
- [Staging und Vorschau](entwickler/staging-und-vorschau.md)
- [CLI `nexus`](entwickler/cli.md)
- [API](entwickler/api.md)
- [KI-Gateway](entwickler/ki-gateway.md)

**Für technische Admins und Betrieb**

- [Architektur](betrieb/architektur.md)
- [Sicherheitsmodell](betrieb/sicherheitsmodell.md)
- [Datensicherung und Wiederherstellung](betrieb/datensicherung-und-wiederherstellung.md)
- [Mehrere Server](betrieb/mehrere-server.md)
- [Entwicklungsumgebung](betrieb/entwicklungsumgebung.md)

**Nachschlagen**

- [Glossar](glossar.md)
- [FAQ](faq.md)
