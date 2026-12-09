# Globale Einstellungen

Die plattformweiten Einstellungen, nach Bereichen geordnet, und wo Sie sie heute setzen.

> Stand: in Umsetzung. Eine eigene Einstellungsseite im Panel ist noch nicht vorhanden. Heute setzen Sie die meisten Werte über Umgebungsvariablen und Befehle. Die Bereiche unten sind das Ziel.

## Worum geht es?

Als Betreiber legen Sie fest, wie der gesamte Server arbeitet: Adresse, E-Mail, Updates, Sicherheitsregeln, Protokoll und KI. Die Einstellungen sind in Bereiche gegliedert, wie man es von klassischen Hosting-Panels kennt. Einfache Werte sind sofort sichtbar. Erweiterte Werte liegen darunter und sind aufklappbar.

## Die Bereiche

| Bereich | Was Sie hier festlegen | Heute gesetzt über |
|---|---|---|
| **Allgemein** | Panel-Adresse, Standardsprache, Name des Servers | `DEFAULT_URI`, Sprache der Oberfläche |
| **E-Mail** | Versandweg und Absender für Benachrichtigungen und Einladungen | `MAILER_DSN`, `MAILER_FROM` |
| **Domains und Adressen** | Basis-Domain für Plattform-Adressen, Ziel für eigene Domains | `NEXUS_BASE_DOMAIN`, `NEXUS_EDGE_HOSTNAME`; die öffentliche Adresse des Servers tragen Sie auf der Server-Seite ein (`NEXUS_PUBLIC_IPV4`/`NEXUS_PUBLIC_IPV6` gelten nur noch als Ersatz) |
| **Updates** | Update-Feed, Kanal, Wartungsfenster, automatische Sicherheitsupdates | `NEXUS_UPDATE_FEED`, `NEXUS_UPDATE_PUBKEY`, `NEXUS_UPDATE_MAX_AGE_DAYS`; Wartung über die API |
| **Sicherheit** | Standardmodus der Regeln, Ausnahmen, Mindestanforderungen je Sicherheitsstufe | Regelkatalog im Code, Ausnahmen über die API |
| **Löschen & Bestätigung** | Ob Betreiber für zerstörerische Aktionen einen Grund nennen müssen und ob die erneute Anmeldung ein Passkey sein muss | Einstellungen › Löschen & Bestätigung, siehe [Löschen und Bestätigung](loeschen-und-bestaetigung.md) |
| **Protokoll** | Aufbewahrung, Kopie außerhalb des Servers | Audit-Export über die API |
| **KI** | Anbieter, Modelle, Standardeinstellungen | Über die API, Oberfläche folgt |
| **Module** | Welche Bereiche des Panels eingeschaltet sind (E-Mail, Container-Dienste, Überwachung, KI, Integrationen; Abrechnung, WordPress-Verwaltung, eigener Namensserver ab Werk aus). Ein ausgeschaltetes Modul ist serverseitig gesperrt, Daten bleiben | Einstellungen › Module |
| **Team & Rollen** | Betreiber einladen, eine der vier festen Rollen zuweisen, Berechtigungen von Support, Techniker und Nur lesen einstellen. Jeder Betreiber braucht einen Passkey | Einstellungen › Team & Rollen |
| **Weitere Server** | Mehrknotenbetrieb (Worker per Beitrittsdatei, kein WireGuard mehr); ab Werk gesperrt bis zur Abnahme | `NEXUS_MULTI_NODE_ENABLED` (Standard `0`), siehe [Server verbinden](server-verbinden.md) |

## Wichtige Werte im Detail

### Panel-Adresse

`DEFAULT_URI` muss die öffentliche Adresse des Panels sein, mit `https`. Sie steckt in Links der E-Mails und im Installationsbefehl für neue Server. Ein falscher Wert führt zu defekten Links.

### Update-Feed

- `NEXUS_UPDATE_PUBKEY` ist in Produktion Pflicht. Ohne ihn werden keine Updates angenommen.
- Der Feed muss `https` nutzen. Ein unverschlüsselter Feed wird abgelehnt.
- `NEXUS_UPDATE_MAX_AGE_DAYS` (Standard 14) verwirft alte Feeds. Dadurch kann niemand einen älteren Stand einschleusen.

### Protokoll-Kopie

Eine Kopie des Protokolls außerhalb des Servers ist wichtig. Ohne sie kann ein Angreifer mit Zugriff auf den Server auch das Protokoll manipulieren. Die Kopie muss löschgeschützt sein. Das Panel prüft das über den Test des Ziels. Details: [Protokoll und Audit](protokoll-und-audit.md).

## Gut zu wissen

- Einstellungen mit Wirkung auf die Sicherheit können Sie verschärfen, aber nicht lockern. Lockern braucht eine befristete Ausnahme, siehe [Sicherheit](sicherheit.md).
- Geheimnisse wie `APP_SECRET`, Zugangsdaten für E-Mail oder KI-Schlüssel werden nie im Klartext angezeigt.
- Jede Änderung an Einstellungen landet im Protokoll.

## Wenn etwas nicht klappt

| Symptom | Ursache | Nächster Schritt |
|---|---|---|
| Links in E-Mails zeigen auf `localhost`. | `DEFAULT_URI` ist nicht gesetzt. | Setzen Sie die öffentliche Adresse und starten Sie den Worker neu. |
| Updates werden als ungültig gemeldet (`update.feed_invalid`). | Signatur, Frische oder Adresse des Feeds passen nicht. | Siehe [Updates und Wartung](updates-und-wartung.md). |
| E-Mails kommen nicht an. | `MAILER_DSN` ist ein Testwert. | Setzen Sie einen echten Versandweg. |
