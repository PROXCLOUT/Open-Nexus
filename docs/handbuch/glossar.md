# Glossar

Die Begriffe in einfachen Worten. Wo ein Begriff technisch genauer festgelegt ist, steht der Verweis am Ende.

> Stand: verfügbar (Entwicklungsstand). Begriffe mit dem Hinweis „in Umsetzung“ oder „geplant“ beschreiben das Ziel, nicht den heutigen Stand.

## Kunden, Verträge und Zugang

**Kunde**: Die Firma oder Person, der Abonnements gehören. Ein Kunde hat Inhaber und Admins und kann mehrere Abonnements haben. Technisch: Kunde (`customer`). ([OpenAPI](../../contracts/openapi.yaml))

**Abonnement**: Ein gebuchter Tarif eines Kunden. Es ist die Grenze für Berechtigungen, Kontingente und Abrechnung. Ein Abonnement enthält Domains, Dienste, Sicherungen und das Team. Im Panel heißt es kurz **Abo**. ([ADR-0010](../decisions/adr-0010-project-layer-fortress.md))

**Serviceplan**: Eine Vorlage mit Limits, zum Beispiel Speicher, CPU, Anzahl Services und Aufbewahrungsdauer der Sicherungen. Abonnements werden aus einem Serviceplan gebucht und können innerhalb der Obergrenze angepasst werden. Siehe [Servicepläne und Limits](admin/serviceplaene-und-limits.md).

**Rolle**: Legt fest, was jemand darf. Beim Kunden gibt es Inhaber und Admin. Im Abonnement gibt es Entwickler, Redakteur (Editor) und Lesezugriff (Readonly). Betreiber haben eine der festen Betreiberrollen.

**Feste Rollen (Betreiberrollen)**: Betreiber haben genau eine von vier festen Rollen: **Administrator** (darf alles), **Support**, **Techniker** und **Nur lesen**. Neue Rollen lassen sich nicht anlegen. Ein Administrator kann einstellen, welche Berechtigungen Support, Techniker und Nur lesen haben; Kundeninhalte ohne Freigabe (`content.access`), Teamverwaltung und endgültiges Löschen bleiben dem Administrator vorbehalten. ([ADR-0021](../decisions/adr-0021-operator-roles-content-access.md))

**Einladung**: Ein einmaliger Link per E-Mail, mit dem eine Person einem Kunden oder Abonnement beitritt. Eine Einladung gewährt nichts, bis sie angenommen ist.

**Erneute Bestätigung**: Bevor Sie etwas Sensibles tun, etwa ein Token erzeugen oder einen Dienst löschen, bestätigen Sie kurz Ihre Identität mit Passwort, Code oder Passkey. Die Bestätigung gilt nur kurz, für Sie und diese Sitzung. Technisch: `X-Nexus-Reauth`.

**Sitzung**: Eine Anmeldung auf einem Gerät. Sitzungen können einzeln beendet werden. Stand: in Umsetzung.

**MFA und Passkey**: Zusätzliche Anmeldesicherung. MFA verlangt einen Code aus einer App, ein Passkey ist ein Gerätezugang ohne Passwort.

**Passkey-Pflicht (Betreiber)**: Jeder Betreiber braucht einen Passkey. Wer nach der ersten Anmeldung noch keinen hat, kann nur einen einrichten und sonst nichts tun. Den letzten Passkey eines Betreibers kann man nicht löschen. Für Kunden ist der Passkey freiwillig.

**API-Token**: Ein geheimer Schlüssel für Programme und die CLI. Er wird nur einmal angezeigt und kann jederzeit widerrufen werden.

**Support-Zugriff**: Die befristete, begründete Erlaubnis für Betreiber, Kundeninhalte zu sehen. Der Kunde sieht sie und kann sie widerrufen. Maximal 24 Stunden. Stand: in Umsetzung.

## Anwendungen und Infrastruktur

**Projekt**: Eine Anwendung mit eigenen Umgebungen. Ein Abonnement kann mehrere Projekte enthalten. Stand: in Umsetzung. Im heutigen Entwicklungsstand hängen Services direkt am Abonnement.

**Umgebung**: Eine Ausprägung eines Projekts: Produktion (immer vorhanden), Staging (Testkopie) oder Vorschau (zu einem Branch gehörend). Jede Umgebung läuft in einer eigenen Zelle (im Panel: Container).

**Zelle (Container)**: Der abgeschottete Raum, in dem die Dienste einer Umgebung laufen. Kunden sehen dafür das Wort **Container**; „Zelle“ ist der technische Begriff für Betreiber und Entwickler. Eigenes Dateisystem, eigenes Netz, eigene Limits. Ein Fehler in einer Zelle trifft nicht die Nachbarn. Stand der Umsetzung: auf der Test-VM mit Incus erprobt. Auf dem Entwicklungsstack simuliert ein Fake-Backend die Zellen. ([ADR-0002](../decisions/adr-0002-cell-per-project.md))

**Dienst (Service)**: Eine laufende Einheit in einer Zelle. Im Panel heißt sie **Dienst**, technisch `service`. Arten: **Website** (statisch, PHP oder PHP-Legacy), **App** (aus Git, Dockerfile oder Compose; fertige Images nur über Store-Vorlagen des Betreibers), **Datenbank** (MariaDB oder PostgreSQL) und **Store-Vorlage** (fertiger Dienst wie WordPress oder Nextcloud).

**Deployment**: Das Ausrollen einer bestimmten Version eines Services. Jedes Deployment hat eine Revision und einen Verlauf.

**Rollback**: Zurücksetzen auf ein früheres Deployment. Der aktuelle Stand wird vorher gesichert. Ein Rollback nennt vorher den möglichen Datenverlust.

**Umgebungsvariable und Secret**: Einstellungen, die eine Anwendung beim Start liest, zum Beispiel Zugangsdaten. Secrets sind nur schreibbar und werden nie im Klartext angezeigt. Variablen gehören genau einem Service.

**Domain**: Eine Adresse wie `www.beispiel.de`, die auf einen Service zeigt. Bevor sie aktiv wird, müssen Sie nachweisen, dass Ihnen die Domain gehört. Siehe [Domain verbinden](kunden/domain-verbinden.md).

**Plattform-Adresse**: Eine Adresse, die OpenNexus jedem Service automatisch gibt, im Format `<service>.<abonnement>.<domain>`. Sie funktioniert ohne eigene Domain.

**Node, Server**: Ein Rechner, auf dem Zellen laufen. Im Panel heißt er **Server**. Jeder Node hat einen Agenten (nexusd).

**Hauptserver und Worker**: Der **Hauptserver** trägt das Panel. Ein **Worker** ist ein weiterer Server ohne Panel, der nur Zellen ausführt. Der Hauptserver verbindet sich zum Worker, nie umgekehrt; der Worker hat keine Zugangsdaten zum Hauptserver. Mehrere Server sind ab Werk gesperrt, bis die Abnahme bestanden ist. ([ADR-0029](../decisions/adr-0029-multi-node-sicher.md))

**nexusd**: Der Agent auf jedem Server. Er ist der einzige Prozess mit Rechten auf dem Host. Er führt nur feste, signierte Operationen aus und niemals freie Shell-Befehle. ([ADR-0003](../decisions/adr-0003-agent-not-ssh.md))

**Control Plane**: Die Verwaltungsschicht: Oberfläche, API, Aufgaben (Jobs), Rechte, Protokoll. Wenn sie ausfällt, laufen Websites und Mail auf den Servern weiter.

**Beitrittsdatei (Join-Datei)**: Eine einmalige Datei (`nxjoin1.…`), mit der ein neuer Server als Worker beitritt (`install.sh --join <datei>`). Sie enthält das Beitrittstoken und die öffentlichen Schlüssel des Hauptservers und läuft nach kurzer Zeit ab. Aufgenommen wird der Server erst, nachdem Sie seinen Fingerabdruck im Panel verglichen haben. Siehe [Server verbinden](admin/server-verbinden.md).

**Drain (Leeren)**: Alle Abonnements eines Servers werden auf andere Server umgezogen, bevor der Server gewartet wird.

**Platzierung**: Die Auswahl, auf welchem Server ein neues Projekt oder Abonnement läuft.

## Schutz und Sicherheit

**Plan-und-Bestätigen**: Zerstörende oder weitreichende Aktionen laufen in zwei Schritten. Zuerst zeigt das System den Plan mit Wirkung und Verlust. Erst nach Ihrer Bestätigung wird die Aktion ausgeführt.

**Zweite Signatur**: Für unumkehrbare Aktionen verlangt der Server zusätzlich eine Freigabe eines Betreibers mit Passkey. Nexusd prüft diese Freigabe selbst. Stand: in Umsetzung.

**Festung**: Der Oberbegriff für die drei Schutzschichten Server, Abonnement und Projekt sowie die Sicherheitszentrale. ([Festung, Build und Store](../vision/festung-build-store.md))

**Sicherheitsregel**: Eine von 31 fest eingebauten Regeln, zum Beispiel „kein privilegierter Container“ oder „Port 25 ist gesperrt“. Jede Regel hat einen Modus: Beobachten, Warnen, Durchsetzen oder Quarantäne. ([Vertrag](../../contracts/security-rules.md))

**Befund**: Die Meldung, dass eine Sicherheitsregel verletzt ist. Ein Befund nennt den Beleg, die Schwere, eine Frist und die empfohlene Maßnahme.

**Ausnahme**: Eine befristete, begründete und protokollierte Erlaubnis, eine Regel zu lockern. Sie darf höchstens 90 Tage gelten.

**Ausgangssperre (Egress)**: Die Regel, wohin eine Zelle nach außen verbinden darf. Standard ist nur Web (80 und 443) und DNS. Port 25 ist für alle Zellen gesperrt.

**Quarantäne**: Eine Zelle, ein Abonnement oder ein Server wird vom Netz getrennt und eingefroren. Vorher wird ein Schnappschuss als Beweis gesichert. Die Freigabe der Wiederherstellung braucht einen Menschen. Stand: in Umsetzung.

**Beweis**: Ein gesicherter Schnappschuss oder Protokollauszug, der bei einem Vorfall aufbewahrt wird.

**Audit**: Das Protokoll aller wichtigen Vorgänge: Anmeldungen, Rechteänderungen, Löschungen, Deployments. Es ist mit einer Prüfsummen-Kette gegen nachträgliche Änderungen gesichert. ([Vertrag](../../contracts/audit-events.md))

**Modulsperre (Kernelmodule)**: Seltene Netzprotokolle des Linux-Kernels (zum Beispiel AF_ALG, vsock, SCTP), die ein Hosting-Server nie braucht, sind auf dem Server gesperrt und lassen sich nicht nachladen. Ist die Sperre nicht wirksam, startet der Server keine Dienste aus Images. Nicht zu verwechseln mit dem Ausschalten eines **Moduls** im Panel. ([Installation](../betrieb/installation.md#kernelmodule-seltene-protokolle-sind-gesperrt))

**Schwärzen**: Passwörter, Tokens, Schlüssel und Secret-Werte werden schon beim Erzeugen des Protokolls entfernt. Sie tauchen dort nie auf.

## Sicherungen

**Sicherung**: Ein gespeicherter Stand eines Abonnements oder Services. Sie kann manuell, geplant, vor einem Deployment oder vor einer Wiederherstellung entstehen.

**Restore-Test**: Eine Probe-Wiederherstellung in eine getrennte Umgebung. Eine Sicherung zählt erst als verlässlich, wenn ein Restore-Test bestanden hat.

**Konsistenz (Anwendung oder Absturz)**: Bei „Anwendung“ werden Datenbanken vor dem Sichern ruhig gestellt, sodass der Stand stimmt. Bei „Absturz“ wird der Stand gesichert, wie er gerade ist.

**Zeitreise**: Das Zurücksetzen auf einen früheren Stand, nach einer Vorschau. Stand: in Umsetzung.

**Aufbewahrung**: Die Anzahl Tage, die eine Sicherung bleibt. Sie hängt am Serviceplan.

## Betrieb und Updates

**Modul**: Ein Bereich des Panels, den der Betreiber unter Einstellungen › Module ein- und ausschalten kann: E-Mail und Webmail, Container-Dienste, Überwachung, KI, Integrationen und Automatisierungen (ab Werk an) sowie Abrechnung, WordPress-Verwaltung und eigener Namensserver (ab Werk aus). Ein ausgeschaltetes Modul ist auf dem Server gesperrt: Seine Seiten verschwinden, seine Schnittstellen antworten „nicht gefunden“, Hintergrundarbeit ruht. Daten bleiben erhalten.

**Update-Kanal**: Die Gruppe, aus der ein Server Updates bezieht: **stable** (stabil), **candidate** (Vorabversion) oder **edge** (neueste Version). Stand: in Umsetzung.

**Wartungsfenster**: Ein fester Zeitraum, in dem Updates eingespielt werden dürfen, zum Beispiel täglich um 03:00 Uhr. Sicherheitsupdates werden darin automatisch eingespielt. Stand: in Umsetzung.

**Sicherheitsupdate**: Ein Update, das eine Sicherheitslücke schließt. Es wird im Wartungsfenster automatisch eingespielt, wenn der Betreiber das erlaubt hat.

**Ereignis**: Ein Vorgang im System, zum Beispiel „Service ist ausgefallen“. Aus Ereignissen entstehen Benachrichtigungen, Webhooks und Automatisierungen. ([Ereigniskatalog](../../contracts/events.md))

**Benachrichtigung**: Eine Meldung an Personen, per E-Mail oder im Panel. Sie erscheint in Ihrer Sprache.

**Ruhezeit**: Ein Zeitraum, in dem keine E-Mails mit geringer Dringlichkeit gesendet werden. Kritische Meldungen kommen trotzdem sofort.

**Webhook**: Eine automatische HTTP-Nachricht an ein Fremdsystem, wenn ein Ereignis passiert. Sie ist mit einer Signatur versehen. Eingehende Webhooks starten Automatisierungen. ([Vertrag](../../contracts/webhooks.md))

**Hilfeanfrage**: Eine Anfrage an den Betreiber, die automatisch den technischen Kontext mitschickt.

**Fehlerzustand**: Eine bekannte Störung, zum Beispiel „Die neue Version startet immer wieder neu“. Jeder Zustand nennt Ursache, Beleg und den nächsten Schritt. ([Vertrag](../../contracts/error-states.md))

## KI

**KI-Anbieter**: Ein Dienst, der KI-Modelle bereitstellt: Claude (Anthropic), ChatGPT (OpenAI), Ollama (lokal oder extern) oder ein OpenAI-kompatibler Server. Anbieter sind ab Werk ausgeschaltet.

**Lokal und extern**: Lokal heißt: Die Daten bleiben auf Ihrem Server. Extern heißt: Die Daten verlassen den Server an den genannten Anbieter. Externe Modelle sind immer gekennzeichnet.

**KI-Modell**: Ein konkretes Sprachmodell eines Anbieters, zum Beispiel ein Claude-Modell oder ein lokal geladenes Ollama-Modell.

**Modellzuweisung**: Die Festlegung, welcher Kunde oder welches Abonnement welche Modelle, für welche Zwecke und mit welchem Kontingent nutzen darf.

**Kontingent**: Eine monatliche Obergrenze für Tokens, also die Textmenge, die ein Modell verarbeiten darf.

**Einwilligung**: Die ausdrückliche Zustimmung, dass Daten an ein externes Modell übertragen werden dürfen. Ohne sie geht nichts an externe Anbieter.

**KI-Schlüssel**: Ein Schlüssel für das KI-Gateway. Er gehört zu einem Abonnement und wird nur einmal angezeigt.

**KI-Gateway**: Die Schnittstelle unter `/ai/v1`, über die Programme die zugewiesenen Modelle im OpenAI-Format nutzen. Stand: in Umsetzung.

**Assistent**: Die KI-Hilfe im Panel. Sie erklärt Zustände und schlägt Pläne vor. Sie führt nie selbst etwas aus.

## Automatisierung, Erweiterungen und Abrechnung

**Automatisierung**: Eine Abfolge von Schritten, die durch einen Auslöser startet. Sie handelt nie mit mehr Rechten als ihr Besitzer. Stand: in Umsetzung.

**Auslöser, Schritt, Lauf**: Der Auslöser startet die Automatisierung (Ereignis, Webhook, Zeitplan oder manuell). Schritte werden der Reihe nach ausgeführt. Ein Lauf ist eine einzelne Ausführung mit Protokoll.

**Freigabe (Approval)**: Ein Schritt, der anhält und auf die Bestätigung eines Menschen wartet, bevor zerstörende Aktionen laufen.

**Store**: Der zentrale Katalog mit Vorlagen (Templates) und Erweiterungen. Stand: in Umsetzung.

**Erweiterung**: Ein signiertes Paket, das Funktionen ergänzt. Sie hat eine Vertrauensstufe: offiziell, geprüft oder Gemeinschaft.

**Connector**: Eine Anbindung an ein Fachsystem, etwa Rechnungen, Dateien oder Aufgaben. Connectoren laufen als eigene Prozesse mit eingeschränkten Rechten. Stand: geplant (Stufe 4).

**Stripe**: Der Zahlungsdienst, über den Abonnements abgerechnet werden sollen. Stand: in Umsetzung. Siehe [Abrechnung mit Stripe](admin/abrechnung-stripe.md).

## Weitere Begriffe

**Kanal, Stufe, Tarif**: Kanal siehe „Update-Kanal“. Stufe bezeichnet auch die Sicherheitsstufe eines Abonnements (Standard, Professionell, Unternehmen) und die Roadmap-Stufen 0 bis 5. Tarif ist umgangssprachlich der Serviceplan.

**Limit und Decke**: Ein Limit ist eine Obergrenze. Die Decke bedeutet: Der Server setzt die höchste Grenze, Abonnement und Projekt dürfen nur enger sein. ([Festung, Abschnitt 1](../vision/festung-build-store.md))

**Staging und Vorschau**: Staging ist eine Testkopie der Produktion ohne Produktiv-Secrets. Vorschau ist eine kurzlebige Umgebung für einen einzelnen Branch.

**Drift**: Der Unterschied zwischen dem, was laut Datenbank laufen soll, und dem, was tatsächlich läuft. Der Abgleich meldet Drift.
