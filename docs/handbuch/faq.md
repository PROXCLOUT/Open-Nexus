# Häufige Fragen (FAQ)

Kurze Antworten auf die Fragen, die am häufigsten gestellt werden. Für Details folgen Sie dem Verweis.

> Stand: verfügbar (Entwicklungsstand), soweit nicht anders angegeben.

## Allgemein

**Was ist OpenNexus OS?**
Ein offenes Betriebssystem-Image für Hosting. Es vereint eine Hosting-Verwaltung für Kunden und Abonnements, Git- und Container-Dienste, Automatisierungen und KI in einem Panel. Siehe [Glossar](glossar.md).

**Ist es fertig?**
Nein. Der Entwicklungsstand zeigt den Kern: Kunden, Abonnements, Services, Domains, Sicherungen und Server. Das installierbare Image ist geplant. Echte Zellen laufen auf der Test-VM, viele Schutzfunktionen sind in Arbeit oder nur gegen simulierte Dienste getestet. Der [Stand auf der Startseite](README.md#was-heute-tatsächlich-läuft) listet alles.

**Kann ich es produktiv einsetzen?**
Nicht heute. Der Entwicklungsstack nutzt ein Fake-Backend für Zellen. Für den produktiven Einsatz fehlen Image, Zellen und Teile der Festung.

**Ist es Open Source?**
Das Projekt ist unter der AGPL-3.0 geplant. Die Lizenzfrage ist im Projekt noch in Abstimmung ([Lizenz und Editionen](../governance/license-and-editions.md)).

## Kunden

**Wie komme ich an mein Konto?**
Über die Einladung per E-Mail. Der Link ist einmal gültig. Siehe [Erste Schritte](kunden/erste-schritte.md).

**Warum ist meine Website nicht erreichbar?**
Meist ist sie noch in der Einrichtung oder der Dienst ist gestoppt. Der Status im Bereich **Services** nennt den Grund. Siehe [Website anlegen](kunden/website-anlegen.md).

**Wie verbinde ich meine eigene Domain?**
Mit einem TXT-Nachweis und einem Eintrag beim Domain-Anbieter. Siehe [Domain verbinden](kunden/domain-verbinden.md).

**Verliere ich Daten, wenn meine Zahlung ausbleibt?**
Nein. Eine Sperre hält Dienste an und löscht nichts. Details folgen im Zahlungsablauf. Siehe [Rechnungen und Zahlung](kunden/rechnungen-und-zahlung.md).

**Kann der Betreiber auf meine Dateien zugreifen?**
Nur mit einer befristeten Freigabe, die Sie erteilen und widerrufen können. Siehe [Sicherheit](kunden/sicherheit.md).

**Wo bleiben meine Daten, wenn ich KI nutze?**
Bei lokalen Modellen bleiben sie auf dem Server des Betreibers. Bei externen Modellen werden sie an den Anbieter übertragen, dafür müssen Sie zustimmen. Stand: in Umsetzung. Siehe [KI nutzen](kunden/ki-nutzen.md).

## Betreiber

**Brauche ich SSH, um einen Server aufzunehmen?**
Nein. Der Server tritt mit einer einmaligen Beitrittsdatei bei und wird erst mit Ihrer zweiten Signatur (Passkey) aufgenommen. Es gibt keinen SSH-Zugang als Orchestrierungsweg. Siehe [Server verbinden](admin/server-verbinden.md).

**Kann ich mehrere Server verbinden?**
Technisch vorbereitet, aber ab Werk gesperrt (`NEXUS_MULTI_NODE_ENABLED=0`), bis die Abnahme auf zwei Testservern und eine unabhängige Sicherheitsprüfung bestanden sind. Bis dahin läuft alles auf einem Server.

**Warum verlangt das Panel einen Passkey, bevor ich etwas tun kann?**
Für Betreiber ist der Passkey Pflicht. Ohne Passkey können Sie nach der Anmeldung nur einen einrichten. Danach merken Sie nichts mehr davon. Den letzten Passkey können Sie nicht löschen, damit Sie sich nicht aussperren.

**Wie schalte ich Bereiche ab, die ich nicht brauche?**
Unter Einstellungen › **Module**. Ein ausgeschaltetes Modul ist auf dem Server gesperrt, nicht nur ausgeblendet; Daten bleiben erhalten. Abrechnung, WordPress-Verwaltung und der eigene Namensserver sind ab Werk aus.

**Kann ich eigene Betreiberrollen anlegen?**
Nein. Es gibt vier feste Rollen (Administrator, Support, Techniker, Nur lesen). Die Berechtigungen von Support, Techniker und Nur lesen stellen Sie unter Einstellungen › Team & Rollen ein.

**Wo ist das System-Terminal geblieben?**
Es ist entfernt: Eine Root-Shell auf dem Server über das Panel gibt es nicht mehr. Wartung am Server erledigen Sie per SSH mit Schlüssel (`sudo opennexus …`). In den Container eines Kunden kommen Sie über das [Kunden-Terminal](admin/kunden-terminal.md).

**Warum ist kein Plesk-Import dabei?**
Der Importer ist für Stufe 4 geplant. Siehe [Roadmap](../roadmap/stages.md).

**Wann bekommt mein Server automatisch Updates?**
Nur Sicherheitsupdates, und nur im Wartungsfenster. Alle anderen Updates spielen Sie selbst ein. Siehe [Updates und Wartung](admin/updates-und-wartung.md).

**Warum kann ich eine Sicherheitsregel nicht lockern?**
Lockern geht nur über eine befristete Ausnahme mit Begründung und Ablaufdatum. Einige Regeln erlauben gar keine Ausnahme. Siehe [Sicherheit (Betreiber)](admin/sicherheit.md).

**Warum ist Port 25 gesperrt?**
Damit eine gehackte Website nicht Spam versenden kann. Der Mailversand läuft über die Mail-Zelle mit Limit. Siehe [Sicherheitsmodell](betrieb/sicherheitsmodell.md).

## Entwickler

**Wie deploye ich von Git?**
Legen Sie einen Service der Art App an, geben Sie das Repository an und starten Sie ein Deployment. Siehe [Services deployen](entwickler/services-deployen.md).

**Warum wartet mein Deployment, obwohl der Build fertig ist?**
Eine neue Version wird erst umgeschaltet, wenn sie die Zustandsprüfung und die Beobachtungszeit bestanden hat. Siehe [Services deployen](entwickler/services-deployen.md).

**Kann ich einen Rollback rückgängig machen?**
Ja. Vor jedem Rollback wird der jetzige Stand gesichert. Der Plan nennt, was verloren geht.

**Wie speichere ich Passwörter sicher?**
In den Umgebungsvariablen als Geheimnisse. Sie werden nicht angezeigt und nicht protokolliert. Siehe [Umgebungsvariablen und Secrets](entwickler/umgebungsvariablen-und-secrets.md).

**Gibt es eine API?**
Ja, eine REST-API unter `/api/v1`. Das Panel und die CLI nutzen sie auch. Siehe [API](entwickler/api.md) und die [OpenAPI-Datei](../../contracts/openapi.yaml).

**Warum passt ein CLI-Befehl nicht zu meinem Projekt?**
Die CLI spricht derzeit noch das ältere Modell an. Siehe [CLI](entwickler/cli.md).

## Technik

**Auf welchem Betriebssystem läuft es?**
Auf einem eigenen, unveränderlichen Image auf Debian-Basis. Die Installation als Image ist geplant (Stufe 0). Siehe [Architektur](betrieb/architektur.md).

**Brauche ich Docker auf dem Server?**
Nein. Jede Zelle hat ihre eigene Container-Engine. Auf dem Host gibt es keinen gemeinsamen Docker-Daemon.

**Warum nicht Proxmox?**
Die Entscheidung fiel für ein eigenes Image mit Incus als Virtualisierung ([ADR-0001](../decisions/adr-0001-distribution-not-panel.md), [ADR-0004](../decisions/adr-0004-tech-stack.md)).

**Wo finde ich die Architekturentscheidungen?**
Im Ordner [Entscheidungen](../decisions/README.md).
