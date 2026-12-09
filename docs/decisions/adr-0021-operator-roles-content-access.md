# ADR-0021: Betreiberrollen und Kundeninhalte ohne Support-Freigabe (`content.access`)

| | |
|---|---|
| Status | angenommen; **teilweise abgelöst (2026-12-06, HP-10):** eigene Rollen werden nicht mehr angelegt, es gibt nur die vier festen Rollen, deren Berechtigungen (außer Administrator) einstellbar sind; bestehende eigene Rollen bleiben als eingefrorene Altlast lesbar ([CHANGELOG](../../CHANGELOG.md), „Feste Rollen“). `content.access` gilt unverändert. **Unabhängige Sicherheitsprüfung (Prüfpunkt) ausstehend**, siehe 6 |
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
- **Grobe Prüfungen im Code.** Behoben im Anhang (2026-11-26): alle `isOperator()`-Stellen, bei denen es um eine Berechtigung geht, prüfen jetzt die Fähigkeit; übrig sind nur Prüfungen, ob jemand Betreiber ist (Identität, Sichtfeld).
- **Benachrichtigungen können abgeschaltet werden** (`notifyCustomerOnOperatorAccess`), das Protokoll im Kundenbereich nicht.

## Prüfpunkt

Diese Änderung berührt die Vertrauensgrenze zwischen Betreiber und Kundendaten. Sie ist im nächsten **unabhängigen Sicherheits-Prüfpunkt (Fable)** zu prüfen: Umgehungen von `ContentAccess` (Operationen mit `x-content`, die ihn nicht erreichen), Eskalation über Rollenzuweisung, Rennen beim „letzten Administrator“, Vollständigkeit des Protokolls für den Kunden (Sichtbarkeit der Metadaten, keine Inhalte im Audit). Vermerkt in [docs/versions/1.2.md](../versions/1.2.md).

## Anhang (2026-11-26): `isOperator()` durch Fähigkeitsprüfungen ersetzt

`User::isOperator()` sagt nur, dass jemand die Plattformrolle hat, nicht, was die Rolle darf. Wo ein Rechtsentscheid am Ergebnis hing, gilt jetzt `User::operatorCan(<Fähigkeit>)` (Betreiber **und** Rolle/Token hält genau diese Fähigkeit). Neue Fähigkeit nur eine: `customer.notes.manage` (Betreiber, Standard: Administrator und Support, nicht Techniker und Nur lesen; Beschriftung `team.action.notes.manage` in de/en/fr/es; kein eigener Vertragsvorgang, geprüft im Körper von `updateCustomer`, daher im ContractTest ausgenommen).

| Stelle | vorher | jetzt | Wirkung |
|---|---|---|---|
| `CustomerController::update` (Feld `notes`) | `isOperator()` (Meldung nannte `customer.create`) | `customer.notes.manage` | Techniker und Nur lesen können Notizen nicht mehr ändern |
| `SubscriptionController::create` (Plan nicht selbst buchbar) | `isOperator()` | `serviceplan.manage` | Techniker dürfen nur selbst buchbare Pläne zuweisen (404 `serviceplan.not_found`) |
| `SearchController` (Kunden in der Suche) | `isOperator()` | `customer.read` | eigene Rollen ohne Kundenzugriff sehen keine Kundentreffer |
| `FindingsController::remediate` (Aktion `cell.quarantine`) | `isOperator()` | `security.quarantine` | eine Rolle mit `security.manage` ohne `security.quarantine` kann nicht über den Umweg einer Befund-Aktion isolieren |
| `QuarantineController::view` (Details, Begründung, Zeitleiste) | `isOperator()` | `security.evidence.read` | ohne Belegrecht die Kundensicht |
| `PhpController`, `ServiceController`, `PhpPolicy::assertChange` (Plan-Sperren überschreiben, Betreiber-Ansicht) | `isOperator()` | `php.system.manage` / `php.system.read` | |
| `OverviewController` (Alarme Knoten offline, Update verfügbar) | `isOperator()` | `system.read` | |
| `LocalStore::visibleTo/installableFor` | `isOperator()` | `store.read` | |
| `StoreEntitlements::freeReason/listing` (Betreiber installiert ohne Zahlung) | `isOperator()` | `store.manage` | Umgehung der Abrechnung nur mit Store-Verwaltungsrecht |
| `MalwareScanCommand` (CLI wählt den ausführenden Betreiber) | `isOperator()` | `malware.scan` | |

**Bewusst unverändert** (Identität oder Sichtfeld, keine Berechtigung, das Recht der Operation steht schon in `x-capability`): `ContentAccess` (Mitgliedschaft und `content.access`), `AccessGate` und `SecuritySettings::sessionHours/ipAllowed` (Betreiber unterliegen den Kundenschaltern nicht), `Visibility`/`Policy`-Listen (Betreiber sehen alle Kunden, Einschränkung über die Operation), `ImpersonationController` und `SupportAccessController` (Ziel muss Betreiber bzw. Kunde sein), `RulesController`/`FindingsController::load` (Ebene Server nur für Betreiber, Operation prüft `security.rules.manage`/`security.manage`), `SubscriptionAiController` (`onBehalf`), `VulnerabilityController::visible`, `MeController`, `PlanController` (Sichtbarkeit von Plänen).

Tests: `tests/Security/OperatorCapabilityChecksTest.php` (je Rolle Administrator, Support, Techniker, Nur lesen, eigene Rolle) und `PlatformOperationsAuthzTest` (Befund-Quarantäne mit und ohne `security.quarantine`).

## Anhang (2026-11-27): „Endgültig löschen“ (`system.purge`)

Wunsch des Betreibers: „als admin will ich immer die option haben etwas endgültig zu löschen.“ Überall, wo Löschen eine Wartezeit mit Wiederherstellung hat, kann ein Betreiber mit der neuen Fähigkeit **`system.purge`** sofort und unwiderruflich löschen, beim Löschen („sofort endgültig löschen“ im Dialog) und später bei Dingen in Löschung („Jetzt endgültig löschen“).

1. **Fähigkeit.** Eine einzige, `system.purge` (Matrix `o`). Administrator hat sie, Support, Techniker und Nur lesen nicht (`OperatorRoles::PURGE` wird aus der Support-Menge genommen, die Techniker und Nur lesen erben), eigene Rollen können sie bekommen (im Katalog als „sensibel“ markiert; Eskalationsregel Nr. 4 gilt: nur wer sie selbst hält, kann sie vergeben). Persönliche Tokens und Dienstkonten halten sie **nie** (wie `content.access`). Kunden haben sie nicht: sie löschen weiter mit Wartezeit und dürfen danach wie bisher endgültig löschen (`project.delete`), die Rechte der Kunden sind nicht erweitert.
2. **Umfang.** Alles, was heute eine Wartezeit mit Wiederherstellung hat: Umgebung, Projekt, Abonnement (über seine Projekte), Mail-Domain, Postfach. Vorgänge `purgeEnvironmentNow`, `purgeProjectNow`, `purgeSubscriptionNow`, `purgeMailDomainNow`, `purgeMailboxNow` (`POST …/purge-now`), jeweils Plan, dann Bestätigung, mit `x-reauth`; sie funktionieren bei aktiven **und** bei schon markierten Dingen. Kunden, Domains, DNS-Zonen, Store-Einträge, Erweiterungen, Benutzer, Sicherungen haben **keine** Wartezeit (sie werden hart gelöscht oder haben eine eigene Schutzfrist mit zweiter Signatur), also gibt es dort nichts zu überspringen.
3. **Pflichtangaben.** `reason` (3 bis 500 Zeichen) und bei `confirm: true` `confirmName` (der Name der Ressource, auch im API geprüft, nicht nur in der Oberfläche). Der Plan nennt gezählt, was vernichtet wird (Zellen, Services, Domains, Sicherungsverweise, Postfächer), das Ende der Abrechnung, die Begründung und dass es nicht rückgängig zu machen ist.
4. **Zweite Signatur bleibt.** nexusd-Schutz (ADR-0017) wird **nicht** umgangen: Zellen und Mail-Postfachdaten verlangen weiter die zweite Signatur eines Genehmigers, auch vom Administrator. Neu sind die **eigenen nexusd-Operationen `cell.purge_now` und `mail.purge_now`**. Sie sind wie `cell.purge`/`mail.purge` Operationen mit zweiter Signatur und Zählung als zerstörend (10 je Stunde), tun dasselbe und überspringen nur die Karenzzeit. Die Operation steckt in der Challenge (`op`), deshalb gilt die Signatur für `cell.purge` **nicht** für den Sofort-Weg und umgekehrt: Wer die Signatur für ein normales Löschen mitschneidet, kann damit nie eine Wartezeit überspringen. Das Überspringen setzt nur die Api-Schicht von nexusd nach der Prüfung der Signatur (`ops.WithGraceWaived`). Projekte und Abonnements mit mehreren Zellen brauchen eine Signatur je Zelle (`approvals`), ein externer Mail-Server hat keine Zelle und keine Signatur. Eine noch nicht markierte Zelle wird im selben Auftrag zuerst markiert (`cell.delete`), dann sofort entfernt.
5. **Gleiche Aufräumarbeit.** Der Auftrag nutzt dieselben Wege wie das Löschen nach der Wartezeit (`CellLifecycle::purgeEnvironment`, `Removal`, `MailPurge`, `SubscriptionJobs`), die Abrechnung endet über `cancelAtPeriodEnd` wie beim normalen Löschen des Abonnements; Store-Installationen verschwinden mit dem Projekt.
6. **Sichtbarkeit für den Kunden.** Audit `environment.purged`, `project.purged`, `subscription.purged`, `mail.domain.purged`, `mail.mailbox.purged` mit Akteur und `metadata`: `name`, `purge_reason`, `purged_kind`, `immediate: true`. `purge_reason` und `purged_kind` stehen auf der Liste der kundentauglichen Metadaten: Der Kunde sieht im Zugriffsprotokoll des Abonnements, wer wann was mit welcher Begründung vernichtet hat (Sichtbarkeitsregel aus Nr. 3).

Restrisiko: Ein kompromittiertes Administratorkonto kann Kundendaten sofort vernichten, braucht dafür aber Passwort (erneute Bestätigung), den eigenen Genehmiger-Passkey auf dem Node und hinterlässt Begründung und Protokoll. Beim nächsten Prüfpunkt prüfen: Umgehung der Signaturbindung (`cell.purge` gegen `cell.purge_now`), Kundensicht auf `purge_reason`, Mail-Löschung bei externem Server (ohne Signatur).

## Anhang (2026-11-29): Ergebnis des Prüfpunkts 2

[Prüfbericht Prüfpunkt 2](../security/reviews/2026-11-29-pruefpunkt-2.md), ST-03, ST-04, ST-19, ST-23.

- **Umwege zum Inhalt geschlossen (ST-03, Hoch).** `ContentAccess` griff nur bei Operationen, die Inhalt zurückgeben. Ein Betreiber ohne `content.access` konnte sich ohne Freigabe einen Weg schaffen (SSH-Benutzer mit eigenem Schlüssel, Cron-Befehl, Postfach-Passwort, sich selbst als Mitglied), und bei Administratoren fehlten diese Schritte im Zugriffsprotokoll des Kunden. Jetzt tragen `createSshUser`, `updateSshUser`, `setSshUserPassword`, `createCronJob`, `updateCronJob`, `runCronJob`, `listCronJobRuns`, `setMailboxPassword`, `createMailAppPassword`, `setMailForward` das Kennzeichen `x-content`; Mitglieder und Rollen eines Kunden (`inviteCustomerUser`, `updateCustomerUser`, `addSubscriptionMember`, `updateSubscriptionMember`) verlangen von Betreibern, die dort nicht selbst Mitglied sind, `content.access` (protokolliert als `operator.content_access`, Inhaltstyp `members`) oder eine uneingeschränkte Freigabe. Ausnahme: der erste Benutzer eines Kunden ohne Benutzer.
- **Inhaltstyp der Freigabe (ST-04).** Operationen ohne eigenen Inhaltstyp (Dateien, Terminal, SSH, Cron, Mitglieder, Malware-Berichte) brauchen eine Freigabe für **alle** Inhaltstypen; eine auf `logs` beschränkte Freigabe öffnet nur noch Logs.
- **Bleibt (Entscheidung Betreiber, [Risikoliste](../security/risikoliste.md) R-03):** Wer Dienste ändern und ausrollen darf, kann Code in der Zelle ausführen; Auftrags- und Build-Protokolle sind ohne Freigabe lesbar. „Kundeninhalte nur mit Freigabe“ gilt für die direkten Wege, nicht als harte Grenze gegen böswilliges Betriebspersonal mit Ausroll-Rechten.
- Rollen-Eskalation: kein Weg gefunden. „Letzter Administrator“ ist ohne Sperre gezählt (ST-19, Wettlauf möglich).

