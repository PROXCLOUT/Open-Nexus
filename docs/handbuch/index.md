# Handbuch: Seitenübersicht

Alle Seiten des Handbuchs nach Zielgruppe, jeweils mit einer Zeile Zusammenfassung und Stand. Diese Seite wird von `scripts/build-docs.mjs` erzeugt.

> Stand: generiert aus den Handbuchseiten.

## Kunden

- [Benachrichtigungen](kunden/benachrichtigungen.md) [Stand: verfügbar (Entwicklungsstand) für E-Mail, Benachrichtigungen im Panel und Ruhezeiten]: Welche Meldungen Sie bekommen, wie Sie sie einstellen und wann Sie nachts in Ruhe gelassen werden.
- [DNS-Einträge Ihrer Domain verwalten](kunden/dns-verwalten.md) [Stand: verfügbar (Entwicklungsstand)]: Unter Domains › Ihre Domain › DNS sehen Sie alle Einträge der Zone und ändern sie.
- [Domain verbinden](kunden/domain-verbinden.md) [Stand: verfügbar (Entwicklungsstand)]: So verbinden Sie eine eigene Adresse wie www.ihre-firma.de mit Ihrer Website.
- [E-Mail](kunden/e-mail.md) [Stand: in Umsetzung (Entwicklungsstand, gegen ein simuliertes Backend)]: So aktivieren Sie E-Mail für Ihre Domain, richten Postfächer ein und lesen Ihre Post im Mailprogramm, im Browser oder auf dem Handy.
- [Erste Schritte](kunden/erste-schritte.md) [Stand: verfügbar (Entwicklungsstand)]: So melden Sie sich zum ersten Mal an, finden sich im Panel zurecht und legen Ihre erste Website an.
- [Hilfe anfordern](kunden/hilfe-anfordern.md) [Stand: verfügbar (Entwicklungsstand)]: So schicken Sie eine Anfrage an den Betreiber, die den technischen Kontext gleich mitliefert.
- [KI nutzen](kunden/ki-nutzen.md) [Stand: verfügbar (Entwicklungsstand)]: So nutzen Sie die KI-Modelle, die Ihnen zugewiesen sind, und verstehen, wo Ihre Daten bleiben.
- [Rechnungen und Zahlung](kunden/rechnungen-und-zahlung.md) [Stand: umgesetzt, bisher nur gegen simulierte Antworten des Zahlungsdienstes getestet (Entwicklungsstand 2026-11)]: Wie Ihr Abonnement bezahlt wird, wo Sie Rechnungen finden und was bei einer ausbleibenden Zahlung passiert.
- [Service-Einstellungen](kunden/service-einstellungen.md) [Stand: verfügbar (Entwicklungsstand)]: Hier stellen Sie Startverzeichnis, PHP, Webserver, Adressen und Ressourcen eines Services ein: Service › Einstellungen.
- [Betreiberzugriff](kunden/betreiberzugriff.md) [Stand: verfügbar (Entwicklungsstand)]: Was der Betreiber je nach Rolle sehen und tun kann, was wir bewusst in Kauf nehmen und wie Sie jeden Zugriff nachvollziehen.
- [Sicherheit](kunden/sicherheit.md) [Stand: in Umsetzung]: So schützen Sie Ihr Konto, sehen Ihre Anmeldungen und beenden Zugriffe, die Sie nicht mehr wollen.
- [Sicherungen und Zeitreise](kunden/sicherungen-und-zeitreise.md) [Stand: verfügbar (Entwicklungsstand) für Sicherungen, Wiederherstellung und Restore-Test]: So sichern Sie Ihre Daten, prüfen die Sicherung und stellen einen früheren Stand wieder her.
- [Software-Updates und Sicherheitslücken](kunden/software-updates-und-sicherheitsluecken.md) [Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11)]: Was Sie tun, wenn Ihre Website ein Update oder eine Sicherheitslücke meldet.
- [Stack-Anwendungen (z. B. KIWI)](kunden/stack-anwendungen.md) [Stand: verfügbar (Entwicklungsstand)]: Wo: Services. Manche Store-Vorlagen, zum Beispiel KIWI , legen bei der Installation mehr als einen Service an: die Vorlage selbst, eine PHP-Website und eine Datenbank. Im Panel sehen Sie das als eine Anwendung .
- [Einen Service aus dem Store aktualisieren](kunden/store-vorlagen-aktualisieren.md) [Stand: umgesetzt gegen das Fake-Backend und den Incus-Mock (Entwicklungsstand 2026-11-28)]: Wo: Services › Ihr Service › Übersicht. Wie Sie einen Service, der aus einer Store-Vorlage stammt (zum Beispiel KIWI), auf eine neuere Version bringen, was dabei passiert und was Sie tun, wenn es schiefgeht.
- [Team einladen](kunden/team-einladen.md) [Stand: verfügbar (Entwicklungsstand)]: So laden Sie Kollegen oder Dienstleister ein, mit einer Rolle, die genau zu ihrer Aufgabe passt.
- [Temporäre Adresse ausstellen](kunden/temporaere-adresse.md) [Stand: verfügbar (Entwicklungsstand)]: So bekommen Sie in Sekunden eine Adresse wie blue-fox-4f2a.apps.example.com für Ihre Website, zum Testen oder zum Zeigen an Kunden.
- [Übersicht verstehen](kunden/uebersicht-verstehen.md) [Stand: verfügbar (Entwicklungsstand)]: Die Übersicht zeigt Ihnen auf einen Blick, ob alles läuft, was Sie haben und was Aufmerksamkeit braucht.
- [Umgebung zurücksetzen und löschen](kunden/umgebung-zuruecksetzen-loeschen.md) [Stand: verfügbar (Entwicklungsstand)]: Wo: Umgebung › Einstellungen › Gefahrenbereich. Beides ist eine sensible Aktion: Sie sehen zuerst einen Plan , bestätigen ihn und geben dafür Ihr Passwort noch einmal ein.
- [Umgebungsvariablen](kunden/umgebungsvariablen.md) [Stand: verfügbar (Entwicklungsstand)]: Variablen, die alle Services einer Umgebung erhalten: Umgebung › Variablen. Einzelne Services können sie überschreiben.
- [Website anlegen](kunden/website-anlegen.md) [Stand: verfügbar (Entwicklungsstand)]: So legen Sie eine Website an, die sofort unter einer Plattform-Adresse erreichbar ist.
- [WordPress verwalten](kunden/wordpress-verwalten.md) [Stand: umgesetzt, bisher nur gegen das Fake-Backend und den Incus-Mock getestet (Entwicklungsstand 2026-11); auf echter Hardware noch nicht erprobt]: Wie Sie WordPress-Websites finden, aktualisieren, absichern und im Notfall zurücksetzen. Das Werkzeug ist für Kunden und Betreiber gleich; Betreiber sehen es in jeder Umgebung, Kunden in ihren eigenen.

## Betreiber (Admin)

- [Abrechnung mit Stripe](admin/abrechnung-stripe.md) [Stand: umgesetzt, bisher nur gegen simulierte Stripe-Antworten getestet (Entwicklungsstand 2026-11); ein Lauf mit einem echten Stripe-Testkonto steht noch aus]: Wie Sie den Zahlungsdienst Stripe anbinden, Preise zuordnen, Webhooks einrichten und den Zahlungsverzug steuern.
- [Automatisierungen](admin/automatisierungen.md) [Stand: verfügbar (Entwicklungsstand)]: Wie Sie Abläufe automatisieren, die auf Ereignisse, Webhooks oder einen Zeitplan reagieren, und wie Freigaben dabei funktionieren.
- [Benachrichtigungen und Webhooks](admin/benachrichtigungen-und-webhooks.md) [Stand: verfügbar (Entwicklungsstand) für E-Mail, Webhooks, Ruhezeiten und die Wiederholung von Zustellungen]: Wie Meldungen an Personen und Fremdsysteme verteilt werden, welche Empfänger es gibt und wie Sie einen Webhook sicher prüfen.
- [DNS und Cloudflare verwalten](admin/dns-cloudflare.md) [Stand: verfügbar (Entwicklungsstand), nur gegen einen nachgebauten Cloudflare-Server getestet]: Dieses Kapitel richtet sich an Betreiber. Hintergrund und Entscheidungen: ADR-0025 .
- [Endgültig löschen (ohne Wartezeit)](admin/endgueltig-loeschen.md) [Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11-27)]: Wie Administratoren etwas sofort und unwiderruflich löschen, statt die Wartezeit abzuwarten, und warum dafür trotzdem eine zweite Signatur mit dem Passkey nötig sein kann.
- [Externe Sicherungen: Ziele, Richtlinien und Wiederherstellung](admin/externe-sicherungen.md) [Stand: verfügbar (Entwicklungsstand) mit simuliertem nexusd]: So sichern Sie Ihre Server und Kundenprojekte auf einen anderen Ort (zum Beispiel einen FTPS-, SFTP- oder S3-Server) und stellen sie bei Bedarf wieder her.
- [Fehlerbehebung](admin/fehlerbehebung.md) [Stand: verfügbar (Entwicklungsstand) für die Fehlerzustände der Dienste, Domains, Sicherungen und Server]: Die wichtigsten Fehlerzustände in einfachen Worten: Was ist passiert, woran erkennen Sie es, und was tun Sie als Nächstes.
- [Freigaben einrichten](admin/freigaben-einrichten.md) [Stand: umgesetzt (Entwicklungsstand 2026-11-28), mit Fake-Backend und Browser-Tests geprüft]: Wie Sie die Freigabeseite (zweite Signatur) auf einem Server einrichten, einen eigenen Genehmiger-Passkey registrieren und danach unwiderrufliche Aktionen mit einem Klick freigeben.
- [Globale Einstellungen](admin/globale-einstellungen.md) [Stand: in Umsetzung]: Die plattformweiten Einstellungen, nach Bereichen geordnet, und wo Sie sie heute setzen.
- [Installation und Ersteinrichtung](admin/installation-und-ersteinrichtung.md) [Stand: verfügbar (Entwicklungsstand) für den Entwicklungsstack]: Wie Sie OpenNexus OS lokal ausprobieren, auf einem Server (Hetzner-VPS) produktiv installieren und wie die Installation als fertiges Image später aussehen soll.
- [Integrationen und Dienstkonten](admin/integrationen.md) [Stand: verfügbar (Entwicklungsstand)]: Wie Sie andere Systeme (zum Beispiel Plane oder ein eigenes Kundenportal) ohne Programmcode an OpenNexus anbinden und wie sich Fremdsysteme mit eng begrenztem Zugang bei OpenNexus melden.
- [KI verwalten](admin/ki-verwalten.md) [Stand: verfügbar (Entwicklungsstand)]: Wie Sie KI-Anbieter einrichten, Modelle freigeben, Kunden zuweisen und den Verbrauch überwachen.
- [Kunden und Abonnements](admin/kunden-und-abonnements.md) [Stand: verfügbar (Entwicklungsstand) für Kunden, Abonnements, Sperren, Plan wechseln und Team]: So legen Sie Kunden an, buchen Abonnements, sperren und entsperren sie und verwalten Mitglieder.
- [Löschen und Bestätigung (Löschrichtlinie)](admin/loeschen-und-bestaetigung.md) [Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11-28)]: Wo: Einstellungen › Sicherheit › Löschen & Bestätigung . Hier legen Sie fest, ob Betreiber für zerstörerische Aktionen einen Grund nennen müssen und ob die erneute Anmeldung mit einem Passkey erfolgen muss.
- [Mail-Betrieb](admin/mail-betrieb.md) [Stand: in Umsetzung (Entwicklungsstand, gegen ein simuliertes Backend)]: So richten Sie den Mailserver ein, betreiben ihn mit Warteschlange, Replikation und Quarantäne und stellen die globalen Mail-Einstellungen ein, einschließlich Webmail, Kalender und Virenprüfung.
- [Monitoring: Auslastung des ganzen Servers](admin/monitoring.md) [Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11-28)]: Das Monitoring zeigt Ihnen als Betreiber, wie stark der Server ausgelastet ist und wer wie viel verbraucht: nach Kunden, Abonnements, Projekten, Umgebungen und Services.
- [PHP-Versionen, Einstellungen und Sicherheitsupdates](admin/php-versionen-und-sicherheit.md) [Stand: umgesetzt gegen das Fake-Backend und den Incus-Mock (Entwicklungsstand 2026-11); `php]: Wie Sie sehen, welche PHP-Version mit welchem Patchstand auf Ihrem Server läuft, bekannte Sicherheitslücken erkennen und Websites schnell aktualisieren.
- [Protokoll und Audit](admin/protokoll-und-audit.md) [Stand: verfügbar (Entwicklungsstand) für das Anzeigen des Protokolls]: Was im Protokoll steht, was niemals hineinkommt, wie die Prüfsummen-Kette funktioniert und wie Sie eine Kopie außerhalb des Servers einrichten.
- [Sammelaktionen](admin/sammelaktionen.md) [Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11)]: Wie Sie viele Abonnements, Services, Domains oder Kunden auf einmal ändern: mit Vorschau je Element, gestaffelter Ausführung, Ergebnis je Element und Abbruch.
- [Schwachstellen (CVE) erkennen und beheben](admin/schwachstellen-und-cve.md) [Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11)]: Wie Sie sehen, welche bekannten Sicherheitslücken auf Ihrem Server und bei Ihren Kunden vorkommen, wie Sie sie beheben, abschwächen oder befristet akzeptieren und wie Sie regelmäßig davon erfahren.
- [Domain mit dem Server verbinden](admin/server-domains.md) [Stand: verfügbar (Entwicklungsstand) für das Verbinden, die Gesundheitsprüfung und die temporären Adressen]: So verbinden Sie eine eigene Domain mit einem Server, damit Ihre Kunden und Sie temporäre Adressen wie blue-fox-4f2a.apps.example.com ausstellen können.
- [Server verbinden](admin/server-verbinden.md) [Stand: verfügbar (Entwicklungsstand) für den Beitrittsablauf und die Verwaltung der Server]: So nehmen Sie einen weiteren Server in Ihren Verbund auf. Es braucht keinen SSH-Zugang.
- [Servicepläne und Limits](admin/serviceplaene-und-limits.md) [Stand: verfügbar (Entwicklungsstand) für Servicepläne, Limits und Obergrenzen]: Wie Sie Servicepläne als Vorlagen anlegen, welche Limits sie setzen und wie die Decke funktioniert.
- [Sicherheit](admin/sicherheit.md) [Stand: in Umsetzung]: Wie die Festung aufgebaut ist, welche Regeln gelten, wie Befunde, Quarantäne und Ausnahmen funktionieren und was Sie als Betreiber tun müssen.
- [Software-Update-Center](admin/software-update-center.md) [Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11)]: Wie Sie sehen, welche Software wo läuft, Updates für viele Websites auf einmal einspielen und festlegen, was automatisch geschehen darf.
- [Standardseiten](admin/standardseiten.md) [Stand: verfügbar (Entwicklungsstand) für Einstellungen, Vorschau und Verteilung an die Server]: Welche Seite Besucher sehen, wenn eine Website noch keine Inhalte hat oder ein Dienst nicht erreichbar ist, und wie Sie sie mit Ihrer eigenen Marke versehen.
- [Store-Vorlagen mit Stack](admin/store-stack-vorlagen.md) [Stand: simuliert getestet (Fake-Backend, Incus-Mock)]: Wie eine Vorlage im Store die Datenbank und die Website selbst anlegt und verknüpft, wie Sie den Stack im Editor einstellen und was bei einem Fehlschlag passiert.
- [Store und Erweiterungen](admin/store-und-erweiterungen.md) [Stand: in Umsetzung]: Wie der Store aufgebaut ist, was Vorlagen und Erweiterungen unterscheidet und wie Sie Vertrauen, Updates und Entfernen steuern.
- [System-Terminal (Root-Shell auf dem Server)](admin/system-terminal.md) [Stand: umgesetzt gegen Fakes und einen echten Pseudo-Terminal im Test (Entwicklungsstand 2026-11-28)]: Wie Sie als Inhaber im Notfall eine Shell als root direkt auf dem Server öffnen („wie per SSH als Administrator“), wie Sie sie einschalten, was dabei aufgezeichnet wird und wie Sie jede Zelle eines Kunden öffnen.
- [Updates und Wartung](admin/updates-und-wartung.md) [Stand: in Umsetzung]: Wie Sie Updates für die Plattform prüfen, einspielen, verschieben und automatisch im Wartungsfenster erlauben.
- [Welt-Übersicht und Lagezentrum](admin/welt-uebersicht.md) [Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11)]: Die Welt ist Ihre Lagezentrale im Vollbild: Sie zeigt, woher Angriffe kommen, was sie treffen, wie es Ihren Servern geht und was als Nächstes Ihre Aufmerksamkeit braucht.

## Entwickler

- [API](entwickler/api.md) [Stand: verfügbar (Entwicklungsstand) für Anmeldung, Tokens, Listen, Aufträge, Benachrichtigungen und Webhooks]: So sprechen Sie die öffentliche REST-API an: Anmeldung, Tokens, Plan-und-Bestätigen, Listen, Fehler und Webhooks prüfen.
- [CLI `nexus`](entwickler/cli.md) [Stand: verfügbar]: Die Kommandozeile für OpenNexus OS: anmelden, Services deployen, Logs verfolgen, Sicherungen anlegen und wiederherstellen.
- [Datenbanken](entwickler/datenbanken.md) [Stand: verfügbar (Entwicklungsstand) für MariaDB und PostgreSQL als Service, Passwort-Erneuerung und Sicherungen mit Konsistenz]: Wie Sie eine Datenbank als eigenen Service anlegen, sie mit Ihrer Anwendung verbinden und Passwörter erneuern.
- [KI-Gateway](entwickler/ki-gateway.md) [Stand: in Umsetzung]: Wie Sie die Ihrem Abonnement zugewiesenen KI-Modelle aus eigenen Programmen nutzen, über eine Schnittstelle im OpenAI-Format.
- [Logs und Diagnose](entwickler/logs-und-diagnose.md) [Stand: verfügbar (Entwicklungsstand) für Logs, Gesundheit und Fehlerzustände mit nächstem Schritt]: Wie Sie Logzeilen lesen, den Zustand eines Services prüfen und die Diagnose durch die KI nutzen.
- [Projekte und Umgebungen](entwickler/projekte-und-umgebungen.md) [Stand: in Umsetzung]: Wie Ihre Anwendungen im Panel organisiert sind: Abonnement, Projekt, Umgebung und die Dienste darin.
- [Services deployen](entwickler/services-deployen.md) [Stand: verfügbar (Entwicklungsstand) für Deployments aus Git und Images, Verlauf, Logs, Start, Stopp, Neustart und Rollback]: Wie Sie Ihre Anwendung aus Git, aus einem Dockerfile, aus Compose oder aus einem Image ausrollen, prüfen lassen und bei Bedarf zurücksetzen.
- [Staging und Vorschau](entwickler/staging-und-vorschau.md) [Stand: in Umsetzung]: Wie Sie Änderungen gefahrlos testen: in einer Testkopie der Produktion (Staging) und in einer kurzlebigen Umgebung pro Branch (Vorschau).
- [Umgebungsvariablen und Secrets](entwickler/umgebungsvariablen-und-secrets.md) [Stand: verfügbar (Entwicklungsstand)]: Wie Sie Konfiguration und Zugangsdaten an einen Service übergeben, ohne dass sie in Protokollen, im Repository oder in der Oberfläche auftauchen.

## Betrieb

- [Architektur](betrieb/architektur.md) [Stand: verfügbar (Entwicklungsstand) für Control Plane, API, Agent mit Fake-Backend und die Oberfläche]: Wie die Teile von OpenNexus OS zusammenspielen: Oberfläche, API, Verwaltung, Agent, Zellen und Ereignisse.
- [Datensicherung und Wiederherstellung](betrieb/datensicherung-und-wiederherstellung.md) [Stand: verfügbar (Entwicklungsstand) für Sicherungen, Restore-Tests und Aufbewahrung]: Wie Sicherungen entstehen, wann eine Sicherung als verlässlich gilt, wie Aufbewahrung und Kopie außerhalb des Servers zusammenhängen und wie Sie eine Wiederherstellung durchführen.
- [Entwicklungsumgebung](betrieb/entwicklungsumgebung.md) [Stand: verfügbar (Entwicklungsstand)]: So richten Sie OpenNexus OS lokal ein, starten den Entwicklungsstack, führen die Tests aus und arbeiten vertragsorientiert.
- [Mehrere Server](betrieb/mehrere-server.md) [Stand: verfügbar (Entwicklungsstand) für Beitritt, Rollen, Platzierung, Leeren und Umzug über das Fake-Backend]: Wie mehrere Server zu einem Verbund werden, wie Rollen, Platzierung und Umzug funktionieren und was Multi-Node im Ziel bedeutet.
- [Sicherheitsmodell](betrieb/sicherheitsmodell.md) [Stand: in Umsetzung]: Die Zusammenfassung der Festung: drei Schichten, feste Regeln und die Anforderungen N1 bis N14, mit Verweisen auf die Quellen.

## Nachschlagen

- [Glossar](glossar.md): Die Begriffe in einfachen Worten. Wo ein Begriff technisch genauer festgelegt ist, steht der Verweis am Ende.
- [Häufige Fragen (FAQ)](faq.md): Kurze Antworten auf die Fragen, die am häufigsten gestellt werden. Für Details folgen Sie dem Verweis.

