# Endgültig löschen (ohne Wartezeit)

Wie Administratoren etwas sofort und unwiderruflich löschen, statt die Wartezeit abzuwarten, und warum dafür trotzdem eine zweite Signatur mit dem Passkey nötig sein kann.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11-27). Auf einem echten Host noch nicht gelaufen.

## Worum es geht

Umgebungen, Projekte, Abonnements, Mail-Domains und Postfächer werden beim Löschen zuerst **markiert** („in Löschung“). Die Daten bleiben eine Wartezeit lang erhalten (Standard 7 Tage, Mail 30 Tage), man kann **wiederherstellen**, erst danach geht das **Endgültig löschen**. Als Administrator wollen Sie manchmal nicht warten: eine Anfrage nach Datenschutzrecht, ein Testsystem, ein beendeter Vertrag. Dafür gibt es **Endgültig löschen**: sofort, ohne Wartezeit, ohne Wiederherstellung.

Kunden können das nicht. Sie löschen weiter mit Wartezeit und dürfen erst danach endgültig löschen.

## Wer darf das

Nur wer die Fähigkeit **`system.purge`** hat („endgültig löschen, ohne Karenzzeit“):

| Rolle | `system.purge` |
|---|---|
| Administrator | ja (Standard) |
| Support, Techniker, Nur lesen | nein |
| Ältere eigene Rolle (Altbestand) | nur, wenn sie früher vergeben wurde; eigene Rollen lassen sich nicht mehr anlegen, ihre Rechte sind eingefroren. Für Support, Techniker und Nur lesen ist `system.purge` nicht einstellbar |
| Kunden, persönliche Tokens, Dienstkonten | nie |

## Grund und Passkey: die Löschrichtlinie

Standardmäßig müssen Betreiber bei „Jetzt endgültig löschen“ (und bei jeder anderen zerstörerischen Aktion) einen **Grund** angeben; ob das so bleibt und ob die erneute Anmeldung ein **Passkey** sein muss, stellen Sie unter Einstellungen › Löschen & Bestätigung ein: [Löschen und Bestätigung](loeschen-und-bestaetigung.md). Die zweite Signatur von nexusd gilt unabhängig davon immer.

## Wo finden Sie es

- **Beim Löschen:** Im Löschen-Dialog von Umgebung, Projekt, Abonnement, Mail-Domain und Postfach steht unter dem Plan **„Stattdessen sofort endgültig löschen …“** (nur sichtbar, wenn Sie die Fähigkeit haben).
- **Bei Dingen in Löschung:** Neben **Wiederherstellen** und **Endgültig löschen** (nach Ablauf der Wartezeit) steht **„Jetzt endgültig löschen“**, auch mitten in der Wartezeit.
- Bei Mail-Domain und Postfach finden Sie **„Sofort endgültig löschen“** im roten Kasten der Einstellungen.

Die Produktionsumgebung eines Projekts lässt sich nur über das Projekt endgültig löschen.

## So läuft es ab

1. **Begründung** eintippen (Pflicht, mindestens 3 Zeichen). Sie steht im Protokoll und ist für den Kunden sichtbar.
2. **Namen tippen:** Den Namen der Ressource (bei Mail die Domain bzw. die Adresse) erneut eintippen, damit nichts Falsches gelöscht wird.
3. **Plan lesen.** Er nennt genau, was vernichtet wird (Zellen mit Daten, Services, Domains, Sicherungsverweise, Postfächer samt Nachrichten, Ende der Abrechnung) und dass es nicht rückgängig zu machen ist. Es ist noch nichts passiert.
4. **Bestätigen.** Wenn der Plan eine zweite Signatur nennt und Sie einen Passkey haben, folgt **genau eine** Passkey-Abfrage: Sie bestätigen am Gerät (PIN oder Fingerabdruck), fertig. Diese Unterschrift gilt zugleich als erneute Anmeldung, das Panel fragt nicht noch einmal nach Passwort oder Handy-Code. Der Passkey-Dialog startet von selbst; bis Sie am Gerät bestätigt haben, steht dort „Warte auf Ihren Passkey …“. Klappt es nicht (Abbruch, Zeitüberschreitung nach 90 Sekunden, falsche Adresse), sagt der Dialog warum und bietet „Erneut versuchen“ an.
5. Ohne Passkey (nur Passwort oder Handy-Code) bleibt es bei der erneuten Anmeldung, und die zweite Signatur gibt es über die Freigabeseite des Servers (siehe unten).

## Mehrfachauswahl: viele Dinge auf einmal

In den Listen **Services, Projekte, Abonnements und Kunden** (und bei den Umgebungen eines Projekts) steht vor jeder Zeile ein Kästchen. Sobald Sie etwas auswählen, erscheint die Leiste mit **„Auswahl löschen“** (normal, mit Wartezeit) und, mit der Fähigkeit `system.purge`, **„Sofort endgültig löschen“**. Die Einträge müssen einzeln angehakt sein („alle passenden“ gilt hier nicht), höchstens 200 pro Auftrag.

1. **Ein Grund für alles** (Pflicht, wenn die [Löschrichtlinie](loeschen-und-bestaetigung.md) es verlangt). Er steht bei jedem Eintrag im Protokoll und ist für den jeweiligen Kunden sichtbar.
2. **Ein gemeinsamer Plan.** Er nennt, was alles geht (Zellen, Services, Datenbanken, Domains, Sicherungen), und führt Übersprungenes mit Grund auf: die Produktion allein („Die Produktion lässt sich nicht löschen“, sie geht nur mit ihrem Projekt), Dinge, die schon mit einem anderen gewählten Eintrag gelöscht werden („wird mit Projekt X gelöscht“), Kunden mit Abonnements, Dinge in Anlage. Ihnen fehlende Rechte werden **je Eintrag** vom Server geprüft: Das sehen Sie als „Nicht erlaubt“, der Rest läuft. Schon zum Löschen markierte Dinge sind beim sofortigen Löschen dabei.
3. **Bei „sofort endgültig“:** die Zahl der Einträge eintippen, dann die Passkey-Unterschrift(en). **Eine Unterschrift gilt für alle Zellen eines Servers** (höchstens 64; mehr werden ohne Zutun in Gruppen zu 64 geteilt). Liegen Zellen auf mehreren Servern, fragt der Dialog „Unterschrift 1 von 2 (Server A)“, „Unterschrift 2 von 2 (Server B)“. Die erneute Anmeldung ist mit dabei (eine Abfrage für alles). Die Unterschrift prüft nexusd selbst; fehlt eine, passiert nichts.
4. **Ausführung als ein Sammelauftrag** mit einem Unterauftrag je Eintrag (Seite „Sammelaktionen“, Schrittprotokoll am Auftrag). Schlägt ein Eintrag fehl, laufen die übrigen weiter; der Fehler steht beim Eintrag. Beim normalen Löschen können Sie die fehlgeschlagenen wiederholen; beim sofortigen Löschen brauchen Sie dafür eine neue Unterschrift (eine Unterschrift gilt nur einmal), also einfach die übrigen erneut auswählen.
5. **Protokoll je Eintrag:** `environment.purged`, `project.purged`, `subscription.purged` bzw. `<art>.deleted` mit Grund (`purge_reason` / `delete_reason`), sichtbar für den betroffenen Kunden.

Services und Kunden haben keine Wartezeit: sie werden in beiden Modi wie beim Einzellöschen entfernt. Mail-Domains und Postfächer sind nicht Teil der Mehrfachauswahl (dort gilt weiter das Einzel-„Endgültig löschen“).

## Warum trotzdem eine zweite Signatur

Der Server (nexusd) verlangt für **jede unumkehrbare Löschung einer Zelle oder von Mail-Postfachdaten** eine zweite Signatur mit einem eigenen Genehmiger-Passkey, auch von Administratoren. Das ist die Schutzschicht aus [ADR-0017](../../decisions/adr-0017-pruefpunkt-1-entscheidungen.md): Eine übernommene Verwaltung (Control Plane) soll nichts Endgültiges vernichten können. Beim sofortigen Löschen **entfällt nur die Wartezeit, nicht diese Schicht**.

- Die Signatur gilt für **diese eine Operation** (`cell.purge_now`, `mail.purge_now`), nicht für das normale Löschen. Eine Signatur fürs normale Löschen reicht nicht, um die Wartezeit zu überspringen.
- Bei einem Projekt oder Abonnement mit mehreren Zellen auf demselben Server unterschreiben Sie **nur einmal**: Die Unterschrift gilt für genau diese Aktion und genau die aufgelisteten Zellen, der Server nimmt sie für jede dieser Zellen genau einmal an. Liegen die Zellen auf mehreren Servern oder nutzen Sie die Freigabeseite des Servers, unterschreiben Sie einmal je Zelle („Unterschrift n von m“).
- Bei einem **externen Mail-Server** gibt es keine Zelle, der Plan sagt es („keine zweite Signatur“).
- Vor dem Löschen legt nexusd bei Dateioperationen automatisch geschützte Schnappschüsse an. Beim Entfernen einer ganzen Zelle gehen diese mit der Zelle.

## Was passiert danach

- Dasselbe wie beim Endgültig löschen nach der Wartezeit: Zelle weg, Datenbankzeilen (Services, Domains, Sicherungen, Erweiterungen) entfernt, Abonnement mit dem letzten Projekt entfernt. Die **Abrechnung endet** wie bei einer normalen Löschung (Kündigung zum Ende des bezahlten Zeitraums, Store-Installationen verschwinden mit dem Projekt).
- Ein **Protokolleintrag** `environment.purged`, `project.purged`, `subscription.purged`, `mail.domain.purged` oder `mail.mailbox.purged` mit Akteur und Begründung. Der Kunde sieht ihn in seinem Protokoll (Abonnement → Protokoll), siehe [ADR-0021](../../decisions/adr-0021-operator-roles-content-access.md).
- Hinweis: nexusd begrenzt zerstörende Operationen auf 10 je Stunde und Node. Ein Löschen einer noch nicht markierten Zelle zählt doppelt (markieren, löschen).

## Was es (noch) nicht gibt

Wiederherstellbares Löschen mit Wartezeit gibt es heute nur für Umgebungen, Projekte, Abonnements, Mail-Domains und Postfächer. Kunden, Domains, DNS-Zonen, Store-Einträge, Erweiterungen und Benutzer werden ohne Wartezeit gelöscht; dort gibt es nichts zu überspringen. Sicherungen und Schnappschüsse löschen Sie weiter über deren eigene Aktion (mit zweiter Signatur bei geschützten Schnappschüssen).

## Fehlerbilder

| Meldung | Bedeutung |
|---|---|
| `403 auth.forbidden` (`system.purge`) | Ihre Rolle hat die Fähigkeit nicht |
| `422 validation.failed` (`reason` oder `confirmName`) | Begründung fehlt oder der getippte Name stimmt nicht |
| `403 approval.required` / `approval.invalid` | Zweite Signatur fehlt, ist abgelaufen oder gehört zu einer anderen Operation |
| `409 environment.production_protected` | Produktion nur über das Projekt |
| `429 destructive.rate_limited` | Zu viele zerstörende Operationen in der Stunde auf diesem Node |
