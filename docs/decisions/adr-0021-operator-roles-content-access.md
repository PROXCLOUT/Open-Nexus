# ADR-0021: Betreiberrollen und Kundeninhalte ohne Support-Freigabe (`content.access`)

| | |
|---|---|
| Status | angenommen; **unabhängige Sicherheitsprüfung (Prüfpunkt) ausstehend**, siehe 6 |
| Datum | 2026-11-25 |
| Konfidenz | `[Wahrscheinlich]` (Rechtemodell und Protokollpflicht stehen; ob Kunden den Zugriff ohne Freigabe akzeptieren, ist eine Produktfrage je Installation) |
| Ändert | [ADR-0011](adr-0011-environments-security-contracts.md) (Support-Freigabe als einziger Weg zu Kundeninhalten), [ADR-0007](adr-0007-panel-structure.md) (Rollenmatrix: Betreiber war eine einzige Rolle) |
| Verträge | [openapi.yaml](../../contracts/openapi.yaml) (Tag `Team`: `/system/operator-roles*`, `/system/operators*`, `/system/operator-capabilities`; `Me.operatorRole`), [security-rules.md](../../contracts/security-rules.md), [support-access.md](../../contracts/support-access.md), [audit-events.md](../../contracts/audit-events.md), [events.md](../../contracts/events.md) |

## Kontext

Der Betreiber der Installation meldete: Im Dateimanager erscheint als Administrator „Dafür braucht der Betreiber eine aktive Supportfreigabe für den Kunden“. Gewünscht ist, **mit Berechtigungen zu steuern, wer was darf**, und dass **Administratoren überall Zugriff haben**.

Bisher war „Betreiber“ eine einzige Rolle, und jede Operation mit `x-content` (Dateien, Logs, Umgebungswerte, Datenbank-Verwaltung, Sicherungs-Download, Beweise, Webmail) verlangte für Betreiber ohne Mitgliedschaft im Kunden eine aktive, befristete Support-Freigabe des Kunden (`403 support.access_required`). Das schützt Kunden, blockiert aber den Inhaber der Installation bei seinen eigenen Servern und bietet keine Abstufung im Team.

## Entscheidung

1. **Betreiberrollen.** Jeder Betreiber hat genau eine Rolle: eingebaut `Administrator` (alle Fähigkeiten, einschließlich der neuen `content.access`), `Support` (alle Lese- und Betriebsfähigkeiten, Kundeninhalte nur mit Support-Freigabe: das bisherige Verhalten), `Techniker` (Betrieb ohne Kunden-, Abrechnungs- und Plattformverwaltung), `Nur lesen` (nur Lesefähigkeiten). Dazu **eigene Rollen** als Auswahl aus dem Katalog der Betreiberfähigkeiten.
2. **`content.access`** = Kundeninhalte ohne Support-Freigabe. Hält eine Rolle sie, entfällt die Freigabe-Prüfung für `x-content`-Operationen. Alle anderen Rollen unterliegen unverändert dem Freigabemodell.
3. **Jeder** Zugriff über `content.access` wird protokolliert (Audit `operator.content_access`: Operation, Bereich Abonnement/Projekt/Umgebung, Inhaltstyp, Betreiber) und erscheint im Zugriffsprotokoll des Kunden (`/subscriptions/{id}/audit`, Kunden-Metadaten `operation`, `content_type`, `scope`). Zusätzlich benachrichtigt ein Ereignis `operator.content_access` die Inhaber und Admins des Kunden; die Einstellung `security.notifyCustomerOnOperatorAccess` (Standard **an**, nur mit erneuter Bestätigung änderbar) schaltet **nur das Ereignis** ab, nie das Protokoll.
4. **Rollenverwaltung nur durch Administratoren**, mit erneuter Bestätigung (`x-reauth`) und Audit (`operator.role.created|updated|deleted|assigned`). Eine Rolle kann **nie mehr Fähigkeiten** enthalten oder zuweisen, als der Bearbeitende selbst hält (`403 operator.role_escalation`). Der **letzte aktive Administrator** kann nicht herabgestuft werden (`409 operator.last_administrator`). Eingebaute Rollen sind unveränderlich; eine Rolle mit zugewiesenen Betreibern lässt sich nicht löschen.
5. **Migration.** Alle bestehenden Betreiber werden `Administrator` (`memberships.operator_role = 'administrator'`); der erste Administrator der Installation verliert nichts. Neue Betreiber starten ebenfalls als Administrator, bis ein Administrator eine engere Rolle zuweist. Ein eigener Rollenverweis ohne Zeile gilt als „keine Fähigkeiten“, nie als Administrator.
6. **Weitergabe.** Dienstkonten und persönliche Tokens erben `content.access` und `operator.*` nie; sie tragen höchstens, was die Rolle des Besitzers im Moment der Anfrage hält.

**Nicht geändert:** „Als Kunde ansehen“ (Impersonation) behält eigene Regeln (Ziel nur Kundenbenutzer, höchstens 60 min, nie mehr Rechte als der Zielbenutzer, Banner, Sichtbarkeit für den Kunden). Mitglieder des Kunden sehen weiter ihre eigenen Inhalte ohne Prüfung. Die Support-Freigabe bleibt der Weg für alle Rollen ohne `content.access`.

## Gegenüber dem Freigabemodell

| | Support-Freigabe | `content.access` |
|---|---|---|
| Zustimmung des Kunden | ja, vorab, befristet | nein (Entscheidung des Betreibers) |
| Zeitliche Begrenzung | ≤ 24 h | keine (so lange die Rolle sie hält) |
| Begründung | Pflicht (Text) | keine; stattdessen Protokoll je Zugriff |
| Für den Kunden sichtbar | ja | ja (Protokoll immer, Benachrichtigung standardmäßig) |
| Widerruf durch den Kunden | ja | nein |

## Restrisiko

- **Der Kunde kann den Zugriff nicht mehr vorab verweigern.** Wer `content.access` hält, kann Inhalte lesen, ohne dass der Kunde zustimmt. Das ist die bewusste Verschiebung von „Erlaubnis vorab“ zu „Transparenz im Nachhinein“. Verträge und Datenschutzhinweise der Installation müssen den Zugriff des Betreibers nennen.
- **Ein kompromittiertes Administratorkonto** erreicht alle Kundeninhalte. Gegenmittel: MFA-Pflicht für Betreiber (Standard `required`), IP-Erlaubnisliste für Betreiber, erneute Bestätigung für Rollenänderungen, Dienstkonten ohne `content.access`, Protokoll mit Hash-Kette und Export.
- **Das Protokoll ist nur so gut wie sein Schutz.** Die Prüfkette (`audit.chain_broken`) und der externe Export gelten unverändert; ein Administrator kann das Protokoll nicht löschen, aber Export-Ziele ändern (auditiert).
- **Grobe Prüfungen im Code.** Einige Stellen fragen weiterhin nur `isOperator()` (z. B. Quarantäne-Ansichten); die Operationsebene (`x-capability`) trennt die Rollen, innerhalb einer erlaubten Operation gilt aber „Betreiber“. Bei einem Ausbau des Katalogs sind diese Stellen auf Fähigkeiten umzustellen.
- **Benachrichtigungen können abgeschaltet werden** (`notifyCustomerOnOperatorAccess`), das Protokoll im Kundenbereich nicht.

## Prüfpunkt

Diese Änderung berührt die Vertrauensgrenze zwischen Betreiber und Kundendaten. Sie ist im nächsten **unabhängigen Sicherheits-Prüfpunkt (Fable)** zu prüfen: Umgehungen von `ContentAccess` (Operationen mit `x-content`, die ihn nicht erreichen), Eskalation über Rollenzuweisung, Rennen beim „letzten Administrator“, Vollständigkeit des Protokolls für den Kunden (Sichtbarkeit der Metadaten, keine Inhalte im Audit). Vermerkt in [docs/versions/1.2.md](../versions/1.2.md).
