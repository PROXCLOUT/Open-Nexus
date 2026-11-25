# Store und Erweiterungen

Wie der Store aufgebaut ist, was Vorlagen und Erweiterungen unterscheidet und wie Sie Vertrauen, Updates und Entfernen steuern.

> Stand: in Umsetzung. Der Vertrag und das Manifest sind festgelegt. Der Store-Katalog ist im Code noch nicht vorhanden.

## Worum geht es?

Der **Store** ist der zentrale Katalog für alles, was einem Kunden zusätzlich zur Verfügung steht. Er unterscheidet zwei Arten: **Vorlagen** und **Erweiterungen** ([ADR-0011](../../decisions/adr-0011-environments-security-contracts.md)).

## Vorlagen und Erweiterungen

| Art | Was es ist | Beispiel |
|---|---|---|
| **Vorlage** (template) | Ein fertiger Dienst, der als Service in der Zelle des Kunden läuft. Er bekommt keine besonderen Rechte. | WordPress, Nextcloud, Vaultwarden, n8n, Uptime Kuma, Plausible. |
| **Erweiterung** (extension) | Ein signiertes Paket, das Funktionen ergänzt, mit eigenem Manifest und Rechten. | Ein Cache-Profil, eine Anbindung an einen Fachdienst. |

Vorlagen und Erweiterungen teilen Signatur, Vertrauensstufe und Hinweise zur Aktualität.

## Klassen von Erweiterungen

| Klasse | Inhalt | Ausführung |
|---|---|---|
| **Deklarativ** | Nur Daten: Regelpakete, Sprachpakete, Profile. | Nichts läuft. |
| **Connector** | Anbindung an ein Fremdsystem. | Eigener Prozess in einer eigenen Zelle, nur mit seinem eigenen Fähigkeits-Token. |
| **System** | Kernnahe Module, etwa für Serverrollen. | Auf dem Server. Nur das Projekt selbst veröffentlicht solche Pakete. |

Keine Erweiterung läuft im Prozess der Control Plane. Keine fremde Erweiterung läuft auf dem Host.

## Vertrauensstufen

| Stufe | Bedeutung | Standard |
|---|---|---|
| **Offiziell** | Vom Projekt gebaut und gepflegt. | installierbar |
| **Geprüft** | Quelle geprüft, zentral gebaut, signiert. | installierbar |
| **Gemeinschaft** | Vom Autor signiert, nicht geprüft. | Ab Werk aus. Nur deklarativ oder streng isoliert, mit Warnung. |

## Berechtigungen und Netz

Ein Manifest nennt die Berechtigungen und die Netzziele einer Erweiterung. Sie entsprechen den Fähigkeiten von API-Tokens. Fordert eine neue Version mehr Rechte oder neue Netzziele, ist das Update nie automatisch. Das Panel zeigt die Unterschiede, und der Kunde muss zustimmen (`extension.permission_change_requires_consent`).

## Installieren und aktualisieren

1. Öffnen Sie den **Store** und wählen Sie den Eintrag.
2. Prüfen Sie Vertrauensstufe, Herausgeber, Lizenz und Berechtigungen.
3. Installieren Sie. Der Plan zeigt, was dazukommt.
4. Updates sind Plan-und-Bestätigen. Bei geänderten Rechten ist die Zustimmung nötig.

## Entfernen ohne Datenverlust

Eine entfernte Erweiterung behält ihre Daten für eine festgelegte Frist (`dataRetainedUntil`). Erst danach können Sie die Daten endgültig löschen. Diese Regel ist Teil von N1: Entfernen darf nie unbemerkt Daten vernichten.

## Widerruf

Ein Herausgeber oder ein Sicherheitsvorfall kann eine Prüfsumme zentral sperren (`extension.revoked`). Die betroffenen Server schalten die Erweiterung ab, melden die betroffenen Projekte und bieten den letzten sicheren Stand an.

## Aktualität

Der Store überwacht neue Versionen, Sicherheitshinweise, Support-Ende und geänderte Herausgeber. Sie erhalten dazu Meldungen (`extension.update_available`, `extension.security_advisory`).

## Preis und Freischaltung

Im Editor eines eigenen Eintrags legt der Reiter „Preis & Freischaltung“ fest, ob der Eintrag etwas kostet:

1. Wählen Sie „Kostenpflichtig“ und tragen Sie Betrag, Währung (wie in der Abrechnung gewählt) und Abrechnung ein: einmalig, monatlich oder jährlich.
2. Legen Sie fest, für wen der Eintrag gratis ist: für alle, für ausgewählte Service-Pläne, Kunden oder einzelne Abonnements. Die Gruppen wirken zusammen. Betreiber installieren immer kostenlos.
3. Optional verknüpfen Sie einen vorhandenen Stripe-Preis. Ohne Angabe legt die Abrechnung Produkt und Preis beim ersten wiederkehrenden Kauf selbst an; ändern Sie den Betrag, entsteht ein neuer Preis.

Preis und Freischaltung gehören nicht zur Version: Änderungen gelten sofort und erzeugen keine neue Version.

Kunden sehen im Store „Kostenlos“, „Kostenlos in Ihrem Paket“ (mit durchgestrichenem Normalpreis) oder den Preis. Bei der Installation eines kostenpflichtigen Eintrags, für den das Abonnement nicht freigeschaltet ist, zeigt der Plan den Preis. Mit der Bestätigung entsteht bei Stripe eine einmalige Rechnungsposition oder eine Position am Abonnement des Kunden (wiederkehrend, anteilig abgerechnet). Beim Entfernen der Erweiterung (oder beim Löschen des Dienstes bei Vorlagen) endet die wiederkehrende Position; bereits berechnete Einmalposten bleiben. Installierte kostenpflichtige Einträge stehen in „Rechnungen und Zahlung“ des Kunden.

Ist die Abrechnung nicht aktiviert, hat der Kunde keine Zahlungsart oder ist das Abonnement nicht über Stripe abgerechnet (nur bei wiederkehrenden Preisen), wird die Installation mit `store.payment_required` abgelehnt und der Kunde an den Betreiber verwiesen. Hinweis: Stripe verlangt für alle Positionen eines Abonnements dasselbe Intervall; ein jährlicher Eintrag passt daher nur zu einem jährlich abgerechneten Abonnement.

## Gut zu wissen

- Ein Eintrag im Store ist nicht automatisch sicher. Die Vertrauensstufe ist die Entscheidung, nicht die Beschreibung.
- Vorlagen sind keine Erweiterungen. Sie laufen als Dienst in der Zelle und bekommen keine Rechte über die Plattform.
- Der Store lässt sich vollständig spiegeln, wenn Ihr Server kein Internet hat.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `extension.permissions_mismatch` | Das Manifest passt nicht zu den angeforderten Rechten. | Prüfen Sie das Manifest des Herausgebers. |
| `extension.class_not_allowed` | Die Klasse ist für diesen Kunden nicht erlaubt. | Wählen Sie eine andere Erweiterung oder ändern Sie die Freigabe. |
| `extension.permission_change_requires_consent` | Die neue Version braucht eine Zustimmung. | Der Kunde bestätigt die Änderung. |
| `extension.revoked` | Die Erweiterung wurde gesperrt. | Schalten Sie sie ab und wählen Sie den letzten sicheren Stand. |
