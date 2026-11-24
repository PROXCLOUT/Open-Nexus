# Integrationen und Dienstkonten

Wie Sie andere Systeme (zum Beispiel Plane oder ein eigenes Kundenportal) ohne Programmcode an OpenNexus anbinden und wie sich Fremdsysteme mit eng begrenztem Zugang bei OpenNexus melden.

> Stand: verfügbar (Entwicklungsstand). Verbindung, Geheimnisse, eigene API-Abfragen, eingehende Routen, Ereignis-Abonnements, Datenkarten, externe Kennungen, Portal-Anmeldung, Dienstkonten und die Schritte in Automatisierungen sind umgesetzt und mit gespielten Antworten getestet (kein echter Aufruf eines Fremdsystems). Siehe „Grenzen“ unten, [ADR-0013](../../decisions/adr-0013-integrations.md) und [contracts/integrations.md](../../../contracts/integrations.md).

## Worum geht es?

Eine **Integration** ist eine Verbindung zu einem anderen System, die Sie selbst beschreiben, ohne Code. Sie besteht aus:

| Teil | Wofür |
|---|---|
| **Verbindung** | Adresse, Anmeldung (API-Schlüssel, Bearer-Token, Benutzername und Passwort, OAuth 2 oder Signatur), Zeit- und Mengenlimits, Notschalter |
| **Geheimnisse** | Schlüssel und Passwörter. Sie sind nur schreibbar: OpenNexus zeigt nie einen Wert, auch kein Anfangsstück |
| **Aktionen** | Benannte Abfragen an das andere System („Issue anlegen“, „Rechnungen lesen“), mit Platzhaltern statt Code |
| **Eingehende Routen** | Adressen bei OpenNexus, die das andere System aufruft („Vertrag unterschrieben“). Jeder Aufruf wird geprüft und zu einem Ereignis |
| **Abonnements** | OpenNexus-Ereignisse, die an das andere System gehen |
| **Karten** | Daten des anderen Systems im Kundenkontext (zum Beispiel offene Rechnungen) |
| **Externe Kennungen** | Welche Kunde, welches Abonnement oder Projekt in OpenNexus zu welcher Kennung im anderen System gehört |

Die Logik („wenn dies, dann das“) bleibt in den [Automatisierungen](automatisierungen.md): Auslöser **Eingehende Route**, Schritte **Aktion einer Integration** und **Externe Kennung nachschlagen**.

Wer darf das? Nur der Betreiber (Fähigkeiten `integration.read|manage` und `serviceaccount.read|manage`). Integrationen für Kunden gibt es in diesem Stand nicht.

## Eine Integration anlegen

1. **Einstellungen → Integrationen → Integration anlegen.** Wählen Sie eine **Vorlage** (Plane, eigenes Kundenportal) oder beginnen Sie leer. Eine Vorlage legt Routen, Aktionen und Karten gleich mit an, alle zunächst ausgeschaltet.
2. Tragen Sie Name, Schlüssel und Adresse ein. Der Schlüssel steckt in den Adressen eingehender Routen und lässt sich später nicht ändern.
3. Auf dem Reiter **Verbindung** unter **Geheimnisse** setzen Sie die Werte (oder lassen OpenNexus einen starken Wert erzeugen, den Sie genau einmal sehen).
4. **Verbindung testen.** Der Test prüft Namensauflösung, Zieladresse, verschlüsselte Verbindung, Anmeldung und eine leichte Leseanfrage.
5. Schalten Sie die Integration ein. Das geht nur, wenn alle genannten Geheimnisse gesetzt sind.

Der Schalter oben ist ein **Notschalter**: Ausgeschaltet antworten eingehende Routen mit „nicht gefunden“, und Aktionen, Abonnements und Karten ruhen sofort. Nach 20 Fehlern in Folge schaltet sich die Integration selbst aus und meldet das.

### Sicherheit der Verbindung

- Nur `https`. Adressen im privaten Netz, auf dem Server selbst oder reservierte Bereiche sind gesperrt (auch IPv6 und IPv4-in-IPv6).
- Bei **jedem** Aufruf wird die Adresse neu geprüft und nur mit der geprüften IP verbunden (kein Umbiegen per DNS). Weiterleitungen werden nie verfolgt. Zeit- und Größenlimits gelten immer.
- Ein Aufruf darf nur den Host der Integration (und die zusätzlich erlaubten Hostnamen) erreichen.
- Änderungen an Adresse, Anmeldung und Geheimnissen verlangen Ihr Passwort erneut.

## Aktionen (eigene API-Abfragen)

Eine Aktion beschreibt Methode, Pfad, Parameter, Kopfzeilen und Inhalt. Texte dürfen Platzhalter enthalten: `{{input.name}}` für Eingaben, dazu `run.id` und `step.id`. Vier Filter gibt es: `json`, `urlencode`, `default:"x"` und `truncate:N`. Es gibt keine Bedingungen, keine Schleifen und keinen Code; ein unbekannter Platzhalter wird beim Speichern abgelehnt.

- **Pfad:** Werte werden vor dem Einsetzen URL-kodiert. Ein Host oder ein Schema im Pfad ist nicht möglich.
- **Antwort auswerten:** Ein Feldname und ein Pfad in der Antwort (JSONPath nach RFC 9535, nur lesend, ohne Filter und ohne rekursive Suche). Weitergegeben werden nur diese Felder und der Statuscode, nie die ganze Antwort. Die Antwort ist Daten, nie eine Anweisung.
- **Eingaben prüfen:** Ein JSON-Schema (ohne Verweise nach außen) prüft die Eingaben, bevor etwas gesendet wird.
- **Wirkung:** *Lesend* oder *schreibend*. Eine schreibende Aktion wird nur mit Idempotenz-Schlüssel wiederholt. In Automatisierungen braucht sie davor einen genehmigten Freigabe-Schritt, außer Sie markieren sie mit erneuter Passwort-Bestätigung als **ohne Freigabe nutzbar**. Wechselt eine Aktion von lesend auf schreibend, erlischt die Markierung.

### Testlauf

Auf dem Reiter **Testlauf** wählen Sie eine Aktion und geben Beispiel-Eingaben ein.

- **Probelauf:** zeigt die Anfrage, wie sie gesendet würde, mit maskierten Geheimnissen. Es wird nichts gesendet. Steht ein Geheimnis im Klartext in einer Vorlage, warnt der Probelauf und maskiert es.
- **Echtlauf:** ruft das andere System wirklich auf. Die Antwort sehen Sie geschwärzt und auf 4 KiB gekürzt, dazu die ausgewerteten Felder. Eine schreibende Aktion läuft nur nach ausdrücklicher Bestätigung.

## Eingehende Routen („eigene Routen“)

Das andere System ruft `POST /api/v1/hooks/i/<Integration>/<Route>` auf. Jede Route legt fest, woran OpenNexus den Absender erkennt:

| Verfahren | Prüfung |
|---|---|
| **Signatur (HMAC)** | HMAC-SHA256 oder -SHA512 über den Inhalt, optional mit Zeitstempel. Der Vergleich geschieht in konstanter Zeit. Mit Zeitstempel gilt ein Zeitfenster (Standard 5 Minuten), alte Anfragen werden abgewiesen |
| **Gemeinsames Token** | Eine Kopfzeile enthält das Geheimnis. Schwächer: nur wenn das andere System nichts anderes kann |
| **Nur erlaubte Adressen** | Ohne Prüfverfahren ist mindestens eine erlaubte Absender-Adresse Pflicht |

Die Reihenfolge ist fest: unbekannte oder ausgeschaltete Route (immer dasselbe „nicht gefunden“), Anfragen je Minute, Größe, erlaubte Adressen, Signatur oder Token, Aufbau (JSON-Schema), Doppelte. Danach antwortet OpenNexus sofort (`202` oder Ihr eingestellter Status), alles Weitere läuft im Hintergrund.

**Schutz gegen Wiederholung:** Mit Zeitstempel schützt das Zeitfenster; zusätzlich erkennt OpenNexus Nachrichten mit derselben Kennung (Pfad der Kennung einstellbar, sonst ein Hash aus Inhalt und Signatur) und verarbeitet sie nur einmal.

**Zuordnung:** Aus der Nachricht werden mit Pfaden benannte Parameter gezogen (keine Ausdrücke), Pflichtparameter geprüft und externe Kennungen in OpenNexus-Kennungen übersetzt. Daraus entsteht das Ereignis `integration.<Integration>.<Route>`. Automatisierungen starten darauf über den Auslöser **Eingehende Route** (oder ein `event`-Muster wie `integration.*`).

### Zustellprotokoll

Reiter **Protokoll**: jede Anfrage an eine Route, auch abgewiesene, mit Ergebnis der Prüfung. Der Inhalt ist geschwärzt (Schlüssel wie `password`, `token`, `secret`) und auf 16 KiB gekürzt; Signatur-Kopfzeilen werden nie gespeichert. Aufbewahrung: einstellbar, Standard 14 Tage. **Erneut verarbeiten** wiederholt Zuordnung und Ereignis aus dem gespeicherten Inhalt (nur bei erfolgreicher oder fehlgeschlagener Zuordnung, nicht bei abgewiesenen oder doppelten Anfragen). Der Inhalt ist Daten des anderen Systems: er wird nie ausgeführt und nie als Vorlage ausgewertet.

## Ereignis-Abonnements, Karten, Portal-Anmeldung

- **Abonnements** senden OpenNexus-Ereignisse an das andere System, über eine Aktion oder als POST an einen Pfad (ohne Umformung im CloudEvents-Format). Es gehen nur Parameter und Kennungen hinaus, nie Kundeninhalte. Eigene Ereignisse der Integration sind ausgeschlossen (Schleifenschutz). Zustellung im Hintergrund mit Wiederholung.
- **Karten** zeigen Daten des anderen Systems im Kundenkontext. Sie nutzen nur lesende Aktionen, nur bei Ressourcen, die mit der Integration verknüpft sind, und nur für Personen, die die Ressource sehen dürfen. Fällt das andere System aus, bleibt die Seite heil: „nicht erreichbar“ oder der letzte gute Wert, markiert als veraltet.
- **Portal-Anmeldung:** `POST /integrations/<Integration>/sso-link` liefert eine Adresse mit einer signierten, höchstens 60 Sekunden gültigen Bestätigung (JWT, EdDSA). Das Portal prüft sie mit dem öffentlichen Schlüssel von `GET /integrations/sso/jwks`.
- **Externe Kennungen:** `PUT /external-refs/<Art>/<ID>/<Integration>` verknüpft eine Ressource mit einer Kennung im anderen System; eindeutig je Integration und Art.

## Dienstkonten

Ein **Dienstkonto** ist ein Zugang für ein System statt für einen Menschen, zum Beispiel Ihr Kundenportal, das OpenNexus aufruft.

- **Fähigkeiten:** nur eine Teilmenge Ihrer eigenen, nie die Verwaltung von Dienstkonten oder Integrationen, Freigaben, Audit oder Support. Wird Ihnen später eine Fähigkeit entzogen, verliert sie auch das Konto.
- **Bereich:** die ganze Plattform oder ausgewählte Kunden bzw. Abonnements, nie mehr als Ihr eigener Bereich.
- **Erlaubte Adressen:** empfohlen. Ein gestohlenes Token funktioniert dann nur von dort (`403`).
- **Tokens** (`nxsa_…`): höchstens 90 Tage gültig, von OpenNexus nur als Hash gespeichert; den Wert sehen Sie nur einmal beim Erstellen. Erinnerung vor dem Ablauf (Ereignis `service_account.token_expiring`), Widerruf wirkt sofort, „zuletzt benutzt“ mit Adresse, Aufruf-Limit je Token. Ausschalten des Kontos macht alle Tokens unwirksam.
- **Kein Mensch:** Ein Dienstkonto verwaltet keine Sitzungen, Passkeys oder Mehrfaktor-Anmeldung (alles unter `/me` und `/auth`) und bestätigt eine zerstörende Aktion nie selbst: `confirm: true` führt nicht aus, sondern wird mit `serviceaccount.human_approval_required` abgelehnt.
- **Audit:** Aufrufe tragen als Akteur die Erweiterung `sa_<ID>` und den Anleger als „im Auftrag von“.

## Die Beispiele

**Plane** (Vorlage `plane`): Hilfe-Anfrage → Plane-Issue (Ereignis `help.request_created`, Schritt „Aktion einer Integration“ `create_issue`); Plane-Issue erledigt → Hilfe-Anfrage schließen (Route `issue_updated`, Schritt „Externe Kennung nachschlagen“). Die genauen Header, Feldnamen und Pfade der Vorlage sind aus dem Gedächtnis angenommen (`unverified`) und vor dem Einsatz gegen Ihre Plane-Version zu prüfen.

**Eigenes Kundenportal** (Vorlage `client_portal`): Routen `customer_created`, `contract_signed`, `contract_cancelled` mit Signatur und Zeitstempel; Karten „Verträge“ und „Rechnungen“; Portal-Anmeldung. Das Portal ist führend für Verträge und Rechnungen, OpenNexus legt Kunden und Abonnements an. Zahlungsstatus kommt nur aus der Abrechnung.

## Grenzen

- Nur mit gespielten Antworten getestet: kein Aufruf eines echten Plane oder Portals.
- Ein Dienstkonto kann zerstörende Aktionen noch nicht zur Freigabe vorlegen (die Freigabe-Warteschlange für Dienstkonten fehlt): Solche Aufrufe werden abgelehnt und müssen von einem Menschen ausgeführt werden.
- Der Signaturschlüssel der Portal-Anmeldung wird aus dem Geheimnis der Control Plane abgeleitet; in Produktion soll er aus der Schlüsselverwaltung kommen.
- Karten haben in der Oberfläche noch keinen Editor (nur über die API und Vorlagen).
- Kundendefinierte Integrationen, eine Bereichsgrenze für Integrationen und `externalRefs` an den Ressourcen-Antworten selbst folgen später.
