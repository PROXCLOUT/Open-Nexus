# OpenNexus OS — Schwachstellen-Matrix Plesk und Coolify

**Begleitdokument 2 zum Gesamtkonzept v2.3**

> **Hinweis zur Ablage (2026-11-23):** Das Dokument wurde wörtlich übernommen. Bei N1 war der eingefügte Text abgeschnitten; die Stelle ist mit **[Text unvollständig – Original nachtragen]** markiert.

| | |
|---|---|
| Zweck | Jede bekannte Schwäche von Plesk und Coolify einer Antwort im Konzept zuordnen, Lücken finden, neue Anforderungen ableiten |
| Grundlage | Zwei Marktanalysen (zusammen 40 Punkte, hier auf 36 zusammengeführt) |
| Version | 1.0 · 23. November 2026 |

**Konfidenz:** `[Sicher]` belegt · `[Wahrscheinlich]` starke Schlussfolgerung · `[Geraten]` vor Umsetzung prüfen.

**Status je Zeile:**
- **Gelöst** – durch die Architektur erledigt, keine zusätzliche Arbeit
- **Geplant** – im Konzept vorgesehen, spätere Stufe
- **Neu** – bisher nicht im Konzept, hier als Anforderung aufgenommen (Kapitel 4)
- **Offen** – trifft uns selbst oder ist nicht durch Software lösbar (Kapitel 3)

Verweise: **GK** = [Gesamtkonzept](gesamtkonzept-volltext.md), **FB** = Begleitdokument [„Festung, schlanker Build und Erweiterungs-Store"](festung-build-store.md).

---

## 0. Zur Belastbarkeit der beiden Analysen

Die Analysen nennen viele Quellen nur als Kürzel („Plesk+2", „Coolify Docs+1"), ohne prüfbaren Verweis. Ich habe drei tragende Behauptungen nachgeprüft:

- `[Sicher]` **Plesk-Preise:** Erhöhung zum 1. Januar 2026 um durchschnittlich etwa 26 %.
- `[Sicher]` **Coolify-Sicherheitslücken:** Im Januar 2026 wurden elf kritische Lücken bekannt, überwiegend eingeschleuste Befehle, mit Bewertungen von 9,4 bis 10,0. Eine davon ließ gering berechtigte Nutzer den privaten SSH-Schlüssel des Root-Benutzers auslesen.
- `[Sicher]` **Coolify als privilegierte Verwaltung:** Die eigene Dokumentation beschreibt Coolify als privilegierte Steuerungsebene, die Zugangsdaten speichert und sich per SSH mit den Servern verbindet, und warnt, dass eine Schwäche dort jeden verbundenen Server betreffen kann.

Alle anderen Punkte sind plausibel, aber von mir nicht belegt. Punkte aus Nutzerbewertungen (Support, Bedienung, Codequalität) sind Meinungen, keine Messungen.

---

## 1. Plesk

| # | Schwäche | Antwort OpenNexus | Wo | Status |
|---|---|---|---|---|
| P1 | Hohe, jährlich steigende Lizenzkosten | Open Source (AGPL), kein Lizenzserver, läuft ohne Verbindung nach außen | GK 16 | Gelöst |
| P2 | Zusatzlizenzen für Standardfunktionen und Sicherheit | Grundschutz, Backup und Isolation sind in jedem Plan enthalten und nie hinter einer Bezahlschranke | FB 1 | Gelöst |
| P3 | Tarifsprünge durch Domain-Limits | Keine künstlichen Zähler im Kern; Kontingente bilden nur echte Ressourcen ab und gehören dem Betreiber, nicht uns | GK 16, FB 2.2 | Gelöst |
| P4 | Eine überladene Oberfläche für alle | Drei Sichten, Kundensicht mit sieben Punkten | GK 9 | Gelöst |
| P5 | Hoher Grundverbrauch | Schlankes Image, Rollen statt Vollinstallation. Aber: Zellen kosten selbst Speicher | FB 4, GK 6.3 | Offen (messen) |
| P6 | Erweiterungen uneinheitlich; Entfernen kann Daten vernichten | Ein Store, ein Manifest, signiert, eigene Zelle. Deinstallation mit Datenschutz fehlt bisher | FB 5 | Neu (N1) |
| P7 | Git, Container, Previews wirken angebaut | Entwickleransicht als gleichwertiger Kern | GK 9.2 | Geplant (Stufe 2) |
| P8 | Backup-Ebenen und Restore-Wege uneinheitlich; Restore überschreibt Neueres | Ein Dataset pro Projekt, Zeitreise mit Vorschau, einzelne Ressource zurückholen. Sicherung vor dem Zurückspielen fehlt bisher | GK 6.4, 7.6, 9.1 | Gelöst + Neu (N2) |
| P9 | Abhängig von Fremd-Betriebssystem und dessen Versionen | Eigene Distribution; OS-Upgrade ist ein Image-Wechsel mit Rollback | GK 5 | Gelöst |
| P10 | Apache und NGINX verschachtelt, mehrere Konfigurationsebenen | Ein Edge. Apache existiert nur innerhalb der Legacy-Zelle | GK 7.1, 6.3 | Gelöst |
| P11 | Kunde sieht nicht, was er hat, was es kostet, ob es läuft | Zustandskarten in Sätzen, Verträge und Rechnungen per Connector | GK 9.1, 10 | Gelöst |
| P12 | Smart Updates brauchen vollständige Kopien | Klon belegt anfangs keinen Platz | GK 6.4, FB 5.2 | Gelöst |
| P13 | Wenig Freiheit für eigene Systemanpassungen | Wir sind hier **strenger** als Plesk, mit Absicht | – | Offen |
| P14 | Steile Lernkurve bei Migration und Sonderfällen | Importer mit Probelauf, Assistent | GK 15, 7.11 | Geplant (Stufe 4) |
| P15 | Veralteter Dateimanager und Editor | Kunden nutzen Nextcloud; Entwickler brauchen einen brauchbaren Editor | GK 7.5 | Neu (N3) |
| P16 | Zäher Support bei schwierigen Fällen | Keine Software löst das | – | Offen |

---

## 2. Coolify

| # | Schwäche | Antwort OpenNexus | Wo | Status |
|---|---|---|---|---|
| C1 | Kritische Lücken durch eingeschleuste Befehle; ausgelesener SSH-Schlüssel | Kein SSH, kein Schlüssel, keine zusammengesetzten Shell-Befehle; nur typisierte Operationen | GK 8.1, FB 2.1 | Gelöst + Neu (N4) |
| C2 | Verwaltung ist Generalschlüssel für alle Server | Agent mit fester Operationsliste, signierte Aufträge. Reicht allein nicht | GK 8, FB 2.1 | Offen + Neu (N5) |
| C3 | Härtung, Firewall, OS-Updates bleiben beim Betreiber | Übernimmt die Distribution | GK 5, FB 2.1 | Gelöst |
| C4 | Mehr-Server-Betrieb eingeschränkt; Compose und Speicher nicht verteilbar | Replikation und Umschalten ganzer Zellen statt verteiltem Speicher | GK 8.2 | Geplant (Stufe 5) |
| C5 | Sicherung je Ressourcentyp verschieden; manche Datenbanken ohne geplante Sicherung | Ein Schnappschuss erfasst alles im Projekt, egal welcher Dienst. Konsistenz laufender Datenbanken fehlt bisher | GK 7.6 | Gelöst + Neu (N6) |
| C6 | Datenbanken nur als Einzelcontainer, keine Replikation | Replik auf zweitem Node | GK 8.2 | Geplant (Stufe 5) |
| C7 | Compose-Oberfläche anspruchsvoll; Variablen nicht je Dienst getrennt | Einfach/Erweitert. Variablen je Dienst fehlen bisher | GK 9.4 | Gelöst + Neu (N7) |
| C8 | Builds können den Server lahmlegen | Wegwerf-Zellen mit festen Limits und Warteschlange | GK 7.10 | Gelöst + Neu (N8) |
| C9 | Überwachung nicht als vollständiges Betriebswerkzeug | Metriken, Protokolle, externe Prüfung, Sicherheitszentrale | GK 7.9, FB 3 | Geplant |
| C10 | Für Nicht-Entwickler unverständlich | Kundensicht ohne Fachbegriffe | GK 9.1 | Gelöst |
| C11 | Betrieb bleibt aufwendig; kleines Kernteam | Trifft uns stärker | – | Offen |
| C12 | Hoher Platzbedarf durch Images und Build-Zwischenstände | Unsere Architektur ist hier zunächst **schlechter** | – | Offen + Neu (N9) |
| C13 | „Erfolgreich", obwohl die App in einer Neustart-Schleife hängt | Bisher nur als „Health-Checks" erwähnt | GK 9.2 | Neu (N10) |
| C14 | Rückschritte durch hohes Veröffentlichungstempo | Bisher keine Regel | – | Neu (N11) |
| C15 | Automatische Updates greifen unerwartet ein | Auch wir aktualisieren automatisch; der Unterschied muss festgeschrieben werden | GK 5.2 | Neu (N12) |
| C16 | Veröffentlichte Container-Ports umgehen die Firewall | Zellen haben keine öffentlichen Ports; nur der Edge ist erreichbar | GK 6, FB 2.3 | Gelöst (als Test) |
| C17 | Bei Fehlern geht es nur über die Kommandozeile weiter | Assistent und Protokollansicht; kein Anspruch auf Vollständigkeit | GK 7.11 | Neu (N13) |
| C18 | Feste interne Dienst- und Containernamen | Bisher keine Regel | – | Neu (N14) |
| C19 | Aussetzer beim erneuten Ausrollen und Zurücksetzen | „Zero-Downtime" nur beiläufig genannt | GK 9.2 | Neu (N10) |
| C20 | Zu viele Funktionen, zu wenig Aufräumen und Tests | Bisher keine Regel | – | Neu (N11) |

**Bilanz:** 14 gelöst durch Architektur · 6 geplant · 14 neue Anforderungen · 6 offen.

---

## 3. Diese Schwächen haben wir selbst

Die unbequemste Erkenntnis aus beiden Listen: Sechs Punkte treffen OpenNexus genauso oder härter.

**1. Die Verwaltung bleibt ein Generalschlüssel (C2).**
`[Sicher]` Typisierte Operationen verhindern eingeschleuste Befehle. Sie verhindern nicht, dass eine übernommene Control Plane gültige Operationen sendet: „lösche Zelle" für alle Projekte ist eine erlaubte Operation. Signierte Aufträge helfen nicht, wenn der Angreifer den Signaturschlüssel der Control Plane hat. Antwort in N5.

**2. Platzbedarf (C12).**
`[Wahrscheinlich]` Eine eigene Container-Engine pro Zelle heißt: Jede Zelle lädt ihre Images selbst. Zwanzig Projekte mit demselben Datenbank-Image belegen den Platz zwanzigmal. Coolify teilt Schichten über einen gemeinsamen Daemon; wir geben das für die Isolation auf. Antwort in N9.

**3. Grundverbrauch (P5).**
`[Geraten]` 30–80 MB pro Zelle. Bei 50 Websites sind das bis zu 4 GB nur für Trennung. Auf kleinen Servern ist Plesk damit sparsamer. Die Messung in Stufe 0 entscheidet.

**4. Freiheit (P13).**
`[Sicher]` Ein unveränderliches System ohne Shell ist für Bastler restriktiver als jedes Panel. Das ist der Preis für „kein Drift". Ausweg: eine dedizierte VM-Zelle mit vollem Root, und geprüfte Überschreibungen in der Entwickleransicht. Wer am Host schrauben will, ist nicht die Zielgruppe; das muss die Dokumentation offen sagen.

**5. Kleines Team, großer Umfang (C11, C20).**
`[Sicher]` Coolify wird für Tempo vor Stabilität kritisiert, mit einem Kernteam und deutlich kleinerem Umfang als unserem. Wir planen Hosting, Mail, DNS, VMs, KI und eine Distribution. Ohne die Regeln in N11 wiederholen wir denselben Fehler in größer.

**6. Support (P16).**
`[Sicher]` Ein Open-Source-Projekt ohne bezahltes Team hat schlechteren Support als Plesk, nicht besseren. Software-Antworten (Diagnose, Assistent, Dokumentation) verringern den Bedarf, ersetzen ihn aber nicht. Bezahlter Support ist deshalb Teil des Geschäftsmodells, nicht Beiwerk.

---

## 4. Neue Anforderungen

Jede ist als Abnahmekriterium formuliert und einer Stufe zugeordnet.

**N1 – Erweiterung entfernen ohne Datenverlust** (Stufe 4)
Entfernen deaktiviert zuerst. Daten, die e… **[Text unvollständig – Original nachtragen]** …Rückweg.

**N2 – Jedes Zurückspielen ist selbst rückgängig zu machen** (Stufe 1)
Vor jeder Wiederherstellung entsteht automatisch ein Schnappschuss des aktuellen Stands. Die Anzeige nennt vorher, welche Änderungen seit dem gewählten Zeitpunkt verloren gingen (geänderte Dateien, neue Datenbankeinträge in Zahlen).

**N3 – Brauchbarer Editor in der Entwickleransicht** (Stufe 2, niedrige Priorität)
Ein eingebetteter, aktueller Code-Editor für schnelle Eingriffe, mit Schnappschuss vor dem Speichern. Kein Eigenbau.

**N4 – Die Agent-Schnittstelle wird aktiv angegriffen** (ab Stufe 0)
Jede Operation hat ein strenges Schema; Namen, Pfade und Kennungen werden gegen feste Muster geprüft. Zufallstests (Fuzzing) gegen jede Operation laufen in jedem Build. Kein Aufruf einer Shell im Agenten, durch einen Test im Build erzwungen. Öffentliche Meldestelle für Lücken ab der ersten Veröffentlichung.

**N5 – Die Control Plane allein darf nichts Unumkehrbares** (Entwurf ab Stufe 0, Umsetzung Stufe 1)
- Zerstörende Operationen (Zelle löschen, Sicherung löschen, Schlüssel tauschen, Node entfernen) tragen zusätzlich die Passkey-Signatur eines berechtigten Menschen. **Der Agent prüft diese Signatur selbst**, nicht die Control Plane. `[Geraten]` Machbarkeit mit WebAuthn früh prüfen.
- Der Agent hat eigene Grenzen: höchstens eine kleine Zahl zerstörender Operationen pro Stunde; darüber Sperre und Alarm.
- Löschen ist zunächst nur Markieren; endgültig erst nach Frist.
- Die Zugangsdaten zum externen Sicherungsziel erlauben Schreiben, aber nicht Löschen. Die Control Plane kann Sicherungen nicht vernichten.
- Das Operationsformat sieht das Feld für die zweite Signatur von Anfang an vor.

**N6 – Schnappschüsse von Datenbanken sind verwendbar** (Stufe 1)
Vor dem Schnappschuss einer Zelle mit laufender Datenbank wird diese kurz in einen sicheren Zustand gebracht (je Dienst ein mitgelieferter Haken). Ohne Haken gilt die Sicherung als „absturzkonsistent" und wird so gekennzeichnet. Der wöchentliche Wiederherstellungstest prüft, ob die Datenbank startet und antwortet.

**N7 – Variablen und Secrets je Dienst** (Stufe 2)
In einem Compose-Stapel erhält jeder Dienst nur die Variablen, die ihm zugewiesen sind. Standard ist „keine gemeinsamen".

**N8 – Ein Build kann den Server nicht aushungern** (Stufe 2, Test ab Stufe 0)
Build-Zellen haben harte Grenzen für CPU, RAM, Platte und Laufzeit, und laufen mit niedriger Priorität. Ein Test baut absichtlich ein speicherfressendes Projekt, während Websites weiter antworten müssen.

**N9 – Platzbedarf begrenzen** (Messung Stufe 0, Umsetzung Stufe 2)
- Laufzeiten für PHP und andere Standardfälle kommen aus dem Store und liegen einmal pro Node (FB 5.2).
- Ein lokaler Zwischenspeicher für Images spart Bandbreite und Zeit.
- Für Container-Zellen prüfen, ob ein gemeinsamer, nur lesbarer Image-Speicher eingehängt werden kann. `[Geraten]` Podman kennt zusätzliche schreibgeschützte Image-Speicher; das wäre ein starkes Argument für Podman statt Docker in der Zelle. Früh testen.
- Automatisches Aufräumen ungenutzter Images und Build-Zwischenstände, mit Anzeige des belegten Platzes je Projekt.
- Der Messbericht aus Stufe 0 enthält neben RAM auch Plattenplatz bei 20 gleichartigen Projekten.

**N10 – Grün heißt: läuft nachweislich** (Stufe 2)
- Jede Anwendung hat eine Zustandsprüfung, auch wenn der Entwickler keine angibt (Standard: Antwort auf der Hauptroute).
- Ein Deployment ist erst erfolgreich, wenn die neue Version die Prüfung besteht **und** über eine Beobachtungszeit stabil bleibt. Neustart-Schleifen gelten als Fehlschlag.
- Der Verkehr wechselt erst nach bestandener Prüfung; die alte Version läuft so lange weiter.
- Bei Fehlschlag automatisches Zurücksetzen, ohne Aussetzer.
- `[Sicher]` Grenze: Anwendungen, die exklusiv auf einen Datenträger schreiben, können nicht doppelt laufen. Dort gibt es einen kurzen, angekündigten Aussetzer; die Oberfläche sagt das vorher.

**N11 – Stabilität vor Funktionen** (ab sofort)
- Eine Funktion ist erst fertig mit Test, Dokumentation und Messung ihres Verbrauchs.
- Ein Rückschritt in einer bestehenden Funktion blockiert die Veröffentlichung.
- Zwei Linien: eine langfristig gepflegte stabile Linie, eine schnelle.
- Feste Modulgrenzen; Abkündigungen mit Frist und Hinweis in der Oberfläche.
- Pro Stufe ein Zeitraum nur für Aufräumen und Fehlerbehebung.
- Die Abnahme jeder Stufe läuft gegen eine frische Installation **und** gegen eine Aktualisierung der vorherigen Version.

**N12 – Automatische Updates, aber vorhersehbar** (Stufe 1)
- Automatisch: nur Sicherheitskorrekturen, im Wartungsfenster, mit Zustandsprüfung und Rollback.
- Nie automatisch: neue Funktionen, Versionssprünge von Kunden-Laufzeiten und Datenbanken.
- Jedes Update wird vorher angekündigt und danach gemeldet; der Betreiber kann verschieben oder den Kanal festhalten.
- Kein Update verändert das Verhalten eines Kundenprojekts ohne Ankündigung.

**N13 – Jeder Fehlerzustand ist ohne Kommandozeile lösbar** (Stufe 2)
Für jeden Fehlerzustand, den das System kennt, gibt es in der Oberfläche: Ursache in einem Satz, Beleg (Protokollzeile, Messwert), nächster Schritt. Maßstab: Das Team dokumentiert jeden Fall, in dem es selbst zur Shell greifen musste, und schließt die Lücke.

**N14 – Kennungen statt Namen** (ab Stufe 0)
Kein Bestandteil verlässt sich auf den Namen eines Dienstes, Containers oder Netzes. Zuordnung über stabile Kennungen und Markierungen. Umbenennen bricht nichts; ein Test belegt das.

---

## 5. Wo ich den Lösungsvorschlägen der Analysen widerspreche

**1. „Native Mehr-Node-Architektur mit verteilter Orchestrierung und gemeinsamem Speicher."**
Ich widerspreche, weil das Kubernetes nachbaut, was die Analyse selbst im nächsten Satz ausschließt. Stattdessen: ganze Zellen replizieren und umschalten. Risiko des Vorschlags: Jahre Arbeit an verteiltem Speicher, bevor ein Kunde etwas davon hat.

**2. „Apache und NGINX als konfigurierbare Provider."**
Ich widerspreche, weil genau diese Wahlmöglichkeit die Plesk-Komplexität aus P10 erzeugt. Stattdessen: ein Edge, Apache nur in der Legacy-Zelle. Risiko: doppelte Testmatrix für jede Funktion.

**3. „Prometheus, Grafana, Alertmanager, Fail2ban, Dateiintegritätsprüfung."**
Ich widerspreche teilweise, weil die Liste P5 (Grundverbrauch) wieder einführt. Die Entscheidungen stehen in GK 7.9 und FB 0. Offene Schnittstellen dafür bleiben, damit Betreiber ihre eigenen Werkzeuge anschließen können.

**4. „Proxmox und gegebenenfalls Kubernetes über Adapter."**
Ich widerspreche für den Kern (Incus ist eingebaut), nicht für spätere Adapter. Kubernetes gehört nicht in die ersten fünf Stufen.

**5. „Sicherungsziele S3, SFTP, WebDAV und Nextcloud."**
Ich widerspreche bei Nextcloud als Ziel für Systemsicherungen: Es ist ein Zusammenarbeitswerkzeug ohne Löschsperre und liegt oft auf demselben Server. Als Ablage für Kunden-Exporte ja, als Sicherungsziel nein.

**6. „Datenbank-Cluster für PostgreSQL, MariaDB, Redis als Abstraktion."**
Ich widerspreche beim Zeitpunkt. Eine Replik mit Umschalten in Stufe 5 ist realistisch; verwaltete Cluster für drei Systeme sind ein eigenes Produkt.

**Was die Analysen richtig treffen und ich unverändert übernehme:** die vier Lehren am Ende der zweiten Analyse (Trennung von Anfang an, echte Zustandsprüfung, schlank und ohne Kopien, Stabilität vor Tempo). Sie stehen jetzt als N5, N10, N9 und N11 im Konzept.

---

## 6. Folgen für die laufende Stufe 0

Vier Punkte betreffen die Arbeit, die das Team gerade beginnt:

1. **N4:** Schema und Zufallstests für jede Agent-Operation von der ersten an; Verbot von Shell-Aufrufen als Test.
2. **N5:** Feld für die zweite Signatur im Operationsformat reservieren; Löschen als Markieren mit Frist.
3. **N9:** Messbericht um Plattenplatz erweitern; Docker gegen Podman mit geteiltem Image-Speicher vergleichen.
4. **N14:** Kennungen statt Namen als Grundregel.

---

## 7. Quellen

Geprüft am 23.11.2026:
- Coolify, elf kritische Lücken: https://thehackernews.com/2026/01/coolify-discloses-11-critical-flaws.html · https://www.scworld.com/news/nearly-a-dozen-coolify-flaws-put-servers-at-risk · https://ccb.belgium.be/advisories/warning-critical-coolify-vulnerabilities-patch-immediately
- Coolify, Sicherheitsmodell: https://coolify.io/docs/core/security-model · https://coolify.io/docs/core/what-is-coolify
- Plesk-Preise 2026: https://webhosting.today/?p=3683

Nicht geprüft: alle übrigen Einzelbehauptungen der beiden Analysen; Podman-Funktion „zusätzliche Image-Speicher"; Machbarkeit der Passkey-Prüfung im Agenten.
