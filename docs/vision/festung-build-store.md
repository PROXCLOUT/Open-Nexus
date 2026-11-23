# OpenNexus OS — Festung, schlanker Build und Erweiterungs-Store

**Begleitdokument zum Gesamtkonzept v2.2**

> **Hinweis zur Ablage (2026-11-23):** Das Dokument wurde wörtlich übernommen. An drei Stellen war der eingefügte Text abgeschnitten (Abschnitt 2.3 „Laufender Schutz“, Tabelle in 5.1, Punkt 2 in Kapitel 10). Diese Stellen sind mit **[Text unvollständig – Original nachtragen]** markiert und wurden nicht ergänzt.

| | |
|---|---|
| Status | Verbindliche Ergänzung; ersetzt „Upgrade Specification" (Kurz- und Langfassung) |
| Version | 1.0 |
| Datum | 23. November 2026 |
| Priorität | Kritisch |
| Gilt für | Basis-Image, nexusd, Control Plane, Abonnements, Projektzellen, Erweiterungen |

**Konfidenz-Tags:** `[Sicher]` belegt · `[Wahrscheinlich]` starke Schlussfolgerung · `[Geraten]` vor Umsetzung prüfen.

---

## 0. Was fusioniert wurde und was sich dabei geändert hat

Die beiden Upgrade-Dokumente wurden für ein Panel auf einem normalen Linux geschrieben. Das Gesamtkonzept beschreibt ein unveränderliches OS mit einer Zelle pro Projekt. An neun Stellen passt das nicht zusammen; so ist es aufgelöst:

| Upgrade-Spezifikation | Hier | Grund |
|---|---|---|
| SSH härten (nur Schlüssel) | Host hat **kein** SSH; Härtung gilt für SFTP und für SSH in Kunden-VMs | Kein Zugang ist sicherer als ein gehärteter |
| Docker-Daemon des Hosts absichern | Es gibt keinen Host-Daemon; jede Zelle hat ihre eigene Engine | Compose-Regeln bleiben als zweite Schicht, der Schaden bleibt aber in der Zelle |
| AIDE-Dateiintegrität auf jedem Node | Systemintegrität durch geprüftes Nur-Lese-Root; Prüfung nur noch für Zustand und Konfiguration | Doppelte Arbeit vermeiden |
| Fail2ban **und** CrowdSec | Nur CrowdSec | Ein Werkzeug pro Aufgabe |
| osquery, Lynis als Dienste | Inventar meldet nexusd; Lynis prüft das Image im Build, nicht auf dem Node | Weniger Daemons |
| Node-Profile per Paketliste | Ein Basis-Image plus signierte Rollen-Erweiterungen | Kein Drift zwischen Nodes |
| Abhängigkeiten aus dem Quellcode bauen | Debian-Pakete als Standard, Quellbau nur für eine kurze, begründete Liste | Siehe 4.2 |
| Proxmox-Node-Profil | Incus | Gesamtkonzept |
| Eigene Roadmap A–F | In die Stufen 0–5 des Gesamtkonzepts einsortiert | Eine Reihenfolge, nicht zwei |

Neu gegenüber beiden Upgrade-Dokumenten: Abonnement als eigene Ebene im Ressourcenmodell, Ausgangssperre pro Zelle, Quarantäne mit Beweissicherung, Schutz der Update-Kette, Erweiterungen und Connectoren als ein Mechanismus, geteilte Vorlagen per Klon.

---

## 1. Grundsätze

1. **Jede Schicht hält allein.** Fällt eine, schützt die nächste. Keine Schicht vertraut der darunter oder darüber.
2. **Decken-Prinzip.** Server setzt die Obergrenze, Abonnement darf nur enger, Projekt nur noch enger. Lockern geht nur mit befristeter, begründeter, protokollierter Ausnahme auf der höheren Ebene.
3. **Bewährtes kombinieren, Eigenes nur für Zusammenhänge.** Wir schreiben keine Firewall, keine Kryptografie, keinen Virenscanner. Wir schreiben Regeln, Sichtbarkeit und Reaktion.
4. **Alles Wichtige hat Akteur, Bereich, Zeit, Ergebnis und Vorgangsnummer.**
5. **Kein Sicherheitstheater.** Eine Anzeige ist nur grün, wenn eine definierte Prüfung kürzlich bestanden wurde; jede Anzeige nennt Beleg und Zeitpunkt.
6. **Schwärzen an der Quelle.** Secrets gelangen nie in ein Protokoll, nicht erst in der Oberfläche versteckt.
7. **Grundschutz kostet nie extra.** Isolation, sichere Standards, MFA und Sitzungsverwaltung sind in jedem Plan enthalten.
8. **Jeder zusätzliche Dienst ist eine Schuld.** Er braucht Updates, Speicher und Alarme. Aufnahme nur mit Begründung.
9. **Einmal speichern, überall referenzieren.** Keine Kopien von Laufzeiten, Erweiterungen oder Vorlagen pro Projekt.
10. **Nichts ändert sich still.** Updates an Laufzeit oder Erweiterung eines Kunden erfolgen nach Regel und Ankündigung, nie nebenbei.

---

## 2. Die Festung: drei Schichten

```text
                        SICHERHEITSZENTRALE
              Regeln · Ereignisse · Befunde · Reaktion · Audit
                                 │
       ┌─────────────────────────┼─────────────────────────┐
       ▼                         ▼                         ▼
   SCHICHT 1                 SCHICHT 2                 SCHICHT 3
   SERVER                    ABONNEMENT                PROJEKT
   Image · Kernel            Identität · Sitzungen     Zelle · Laufzeit
   Netz · Agent              Rechte · Kontingente      Secrets · Daten
   Update-Kette              Tokens · Limits           Deployments
       │                         │                         │
       └─────────────────────────┼─────────────────────────┘
                                 ▼
              Ereignisstrom → manipulationssicheres Audit
```

### 2.0 Neue Ebene im Ressourcenmodell: Abonnement

```text
Organisation → Abonnement → Projekt → Umgebung → Ressource
```

Ein **Abonnement** bündelt Plan, Kontingente, Sicherheitsstufe und Limits. Es ist die Berechtigungs- und Schadensgrenze gegenüber anderen Kunden, aber nicht die einzige: Projekt- und Ressourcenrechte werden weiterhin einzeln geprüft.

`[Wahrscheinlich]` Nebeneffekt: Plesk kennt genau diese Ebene. Ein Plesk-Abonnement wird beim Import eins zu eins ein OpenNexus-Abonnement mit einem oder mehreren Projekten.

### 2.1 Schicht 1 — Server

Schützt das Fundament. Nichts davon ist für Kunden oder Workloads erreichbar oder umgehbar.

| Bereich | Maßnahme | Werkzeug |
|---|---|---|
| Systemintegrität | Signiertes Image, geprüftes Nur-Lese-Root, Secure Boot, A/B mit Rollback | dm-verity, UKI, systemd-sysupdate |
| Angriffsfläche | Keine Paketverwaltung, keine Compiler, kein SSH, keine Login-Shell | Image-Bau |
| Kernel | Strikte Kernel-Parameter, unprivilegierte Namensräume nur wo nötig, Modul-Sperre nach Boot | sysctl-Profil, Lockdown |
| Zugriffskontrolle | Pflichtprofile für jeden Systemdienst und jede Zelle | AppArmor, seccomp |
| Netz | Standard „alles zu" ein- **und** ausgehend; Verwaltungsnetz getrennt; nur deklarierte Ports | nftables, WireGuard |
| Privilegien | Genau ein privilegierter Prozess mit fester Operationsliste | nexusd |
| Control Plane | Eigene Zelle, nie zusammen mit Kunden-Workloads; jede Aktion serverseitig geprüft | – |
| Node-Identität | Eindeutig, widerrufbar, gegenseitig authentifiziert; Aufnahme nur nach Freigabe | mTLS, Einmal-Token |
| Notzugang | Zeitlich begrenzt, von zweiter Person oder zweitem Faktor freigegeben, vollständig aufgezeichnet | Break-Glass |
| Angriffserkennung | Gemeinsame Sperrlisten, Anmelde-Missbrauch | CrowdSec |
| Systemereignisse | Kleiner, fester Regelsatz für heikle Vorgänge | auditd `[Wahrscheinlich]` |
| Schwachstellen | Inventar aus SBOM des Images, Abgleich mit Meldungen | Grype oder Trivy, OSV |
| Update-Kette | Signaturen mit getrennten Rollen, Hauptschlüssel offline, Schutz gegen Zurückstufen | TUF-Modell `[Wahrscheinlich]` |

**Rollen statt Paketlisten:** Web, Container, Datenbank, Mail, DNS, Speicher, Control Plane, Virtualisierung, KI. Eine Rolle ist das Basis-Image plus signierte Erweiterung plus Firewall- und Prüfprofil.

**Abnahme Schicht 1**
- Ein Node erhält keine Produktiv-Workloads, bevor die Grundprüfung bestanden ist oder eine befristete Ausnahme vorliegt.
- Unerwartet offene Ports werden erkannt und gemeldet.
- Jeder privilegierte Vorgang ist einer Person oder Automatik zuordenbar.
- Ein kompromittierter Node lässt sich mit einem Befehl isolieren und widerrufen.
- Ein manipuliertes Image startet nicht.

### 2.2 Schicht 2 — Abonnement (Kundenseite)

Verhindert, dass ein Kunde fremde Daten erreicht oder seinen Rahmen überschreitet.

**Identität und Sitzungen**
- Passkeys als Standard, MFA Pflicht für Inhaber und Admins.
- Sitzungen und Geräte einsehbar und einzeln widerrufbar; Anmeldeverlauf.
- Erneute Bestätigung für heikle Aktionen (Löschen, Rollen ändern, Token erzeugen, Daten für KI freigeben).
- Drosselung und Erkennung bei Fehlversuchen; optional IP-Freigabeliste.

**Mandantentrennung**
- Jede Anfrage wird serverseitig gegen Organisation, Abonnement, Projekt und Ressource geprüft. Kennungen aus dem Browser sind nie vertrauenswürdig.
- Die Datenbank der Control Plane erzwingt die Trennung zusätzlich selbst (Zeilenschutz in PostgreSQL). `[Wahrscheinlich]` Fängt den Fehler ab, den jede Anwendung irgendwann macht: eine vergessene Prüfung im Code.
- Eigene Schlüssel pro Abonnement für Daten und Backups.

**Tokens und Schnittstellen**
- Tokens gebunden an Abonnement, Projekt und Fähigkeiten; kurzlebig; Rotation und Widerruf.
- Webhook-Geheimnisse getrennt von API-Tokens; Signatur und Wiederholungsschutz.
- Limits pro Abonnement für API, Deployments, Mailversand, CPU, Speicher, Bandbreite.

**Berechtigung und Zahlung**
- Funktionen und Kontingente werden von Plattform **und** Laufzeit durchgesetzt, nicht nur in der Oberfläche.
- Gesperrte Abonnements können nichts Neues anlegen; Daten werden nie sofort gelöscht.
- Zahlungsstatus nur aus geprüfter Quelle; vor jeder Folge aktiver Abgleich.

**Kundensicht „Sicherheit"**: MFA einschalten, Sitzungen prüfen und beenden, Anmeldungen ansehen, Team und Projektzugriffe prüfen, Token erneuern, Warnungen sehen, Verdacht melden. Mehr nicht.

| Kontrolle | Standard | Professionell | Unternehmen |
|---|---|---|---|
| Mandantentrennung, sichere Standards | Immer | Immer | Immer |
| MFA | Verfügbar, empfohlen | Pflicht für Admins | Pflicht für alle |
| Sitzungsverwaltung, begrenzte Tokens | Ja | Ja | Ja |
| IP-Freigabeliste | – | Ja | Ja |
| Audit-Aufbewahrung | Standard | Verlängert | Nach Vereinbarung |
| Externer Login-Anbieter, SCIM | – | Optional | Ja |
| Isolationsstufe der Zelle | Standard | Standard oder Gehärtet | Gehärtet oder eigener Node |

**Abnahme Schicht 2**
- Automatische Tests beweisen, dass Abonnement A nichts von Abonnement B lesen, ändern oder auflisten kann, auch bei direkten API-Aufrufen.
- Kontingente lassen sich nicht umgehen.
- Support-Zugriff ist befristet, begründet, für den Kunden sichtbar.

### 2.3 Schicht 3 — Projekt

Schützt die Anwendung und ihre Daten.

**Isolation**
- Eigene Zelle mit eigenem Dateisystem, Netz, Benutzer-Zuordnung, Limits (Gesamtkonzept Kapitel 6).
- Produktion, Staging und Vorschau getrennt; eigene Secrets je Umgebung.
- Verkehr zwischen Projekten nur nach ausdrücklicher Freigabe auf beiden Seiten.

**Ausgangssperre (neu)**
- Standard: Eine Zelle darf nach außen nur Web (80/443) und DNS.
- **Port 25 ist für alle Zellen gesperrt**; Mailversand läuft über die Mail-Zelle mit Limit und Anmeldung. `[Wahrscheinlich]` Das beendet die häufigste Folge einer gehackten Website: Spamversand, der die IP des ganzen Servers auf Sperrlisten bringt.
- Strenger Modus: nur freigegebene Ziele. Das begrenzt auch Datenabfluss.

**Deployment-Schutz**
- Webhooks signiert; Deploy-Schlüssel eng begrenzt; Build-Zugangsdaten kurzlebig.
- Build in Wegwerf-Zelle; Build- und Laufzeit-Secrets getrennt; Vorschau fremder Beiträge ohne Produktiv-Secrets und nur nach Freigabe.
- Compose-Prüfung vor dem Start. Standardmäßig abgelehnt: privilegierter Modus, Host-Netz, Host-Einhängungen außerhalb des Projekts, zusätzliche Kernel-Fähigkeiten, öffentliche Datenbank-Ports. Ausnahme nur mit erhöhter Berechtigung und Audit.
- Jedes Deployment: Quell-Commit, Image-Prüfsumme, SBOM, Auslöser.

**Daten und Secrets**
- Secrets liegen nie in gewöhnlichen Tabellen, Protokollen, Labels oder im Repository; Repository-Scan auf versehentlich eingecheckte Secrets.
- Datenbank: eigener Benutzer je Anwendung, minimale Rechte, kein geteiltes Root, nie öffentlich.
- Entfernen eines Mitglieds widerruft dessen Zugänge und stößt die Rotation geteilter Secrets an.

**Laufender Schutz**
- Schwacere, Zeitpunkt, Zuständigem, Lösungsweg. **[Text unvollständig – Original nachtragen]** Beispiele: keine öffentliche Datenbank · TLS aktiv · Sicherung aktuell und geprüft · keine kritischen offenen Befunde · Laufzeit unterstützt · Rollen angemessen.

**Abnahme Schicht 3**
- Ein Projekt erreicht keine fremden Secrets, Datenträger, Datenbanken oder Sicherungen.
- Unsichere Container-Einstellungen werden abgelehnt.
- Eine Zelle kann keine Mail an Port 25 senden.
- Jedes Deployment ist auf Commit und Person zurückführbar.

### 2.4 Quarantäne und Beweissicherung (neu)

Ein Klick oder eine Regel versetzt Zelle, Abonnement oder Node in Quarantäne:

1. Netz der Zelle trennen (Besucher sehen eine neutrale Wartungsseite).
2. Zelle einfrieren, **Schnappschuss von Dateisystem und Arbeitsspeicher** als Beweis sichern.
3. Tokens und Sitzungen des Bereichs widerrufen, Secrets zur Rotation vormerken.
4. Befund mit Zeitlinie erzeugen, Zuständige benachrichtigen.
5. Wiederherstellung: sauberer Stand aus Sicherung in neuer Zelle, Vergleich, Freigabe durch berechtigte Person.

`[Wahrscheinlich]` Zelle plus ZFS macht das billig. Auf einem klassischen Shared-Hosting-Server ist Beweissicherung praktisch unmöglich, hier ist sie ein Schnappschuss.

Automatische Quarantäne nur für eindeutige Fälle (z. B. Schadcode im Web-Verzeichnis **und** Spamversuch). Alles andere erzeugt einen Befund; ein Mensch entscheidet.

---

## 3. Sicherheitszentrale, Protokolle, Regeln

### 3.1 Ein Ereignisformat für alle Schichten

```json
{
  "event_id": "evt_…",
  "seq": 184223,
  "prev_hash": "sha256:…",
  "timestamp": "2026-11-23T12:00:00Z",
  "layer": "project",
  "severity": "warning",
  "category": "access_control",
  "action": "project.member.role_changed",
  "result": "success",
  "actor": { "type": "user", "id": "usr_…", "on_behalf_of": null },
  "source": { "ip": "…", "session_id": "ses_…", "token_id": null },
  "node_id": "node_…",
  "organization_id": "org_…",
  "subscription_id": "sub_…",
  "project_id": "prj_…",
  "environment": "production",
  "resource": { "type": "membership", "id": "…" },
  "request_id": "req_…",
  "policy_id": "pol_…",
  "metadata": { "previous_role": "developer", "new_role": "admin" }
}
```

`actor.type` ist eines von `user`, `automation`, `agent` (KI), `extension`, `support`, `system`. Handelt ein Agent oder Support für jemanden, steht dieser in `on_behalf_of`. Das Schema ist versioniert; Pflichtfelder, Aufbewahrung und Schwärzung sind Teil des Schemas.

**Wird protokolliert:** Anmeldung und Rechteentscheidung · privilegierte Vorgänge · Änderungen an Regeln, Firewall, Rechten, Konfiguration · Anlegen und Löschen von Ressourcen · Deployments und Builds · Lebenszyklus von Secrets und Tokens (nur Metadaten) · Sicherung und Wiederherstellung · Installation, Update, Abschaltung von Erweiterungen · KI-Aktionen und Datenfreigaben · Support- und Notzugriff · Export und Löschung von Daten · Befunde und deren Behebung.

**Wird nie protokolliert:** Passwörter, vollständige Tokens, private Schlüssel, Secret-Werte, Sitzungs-Cookies, Autorisierungs-Header, Kartendaten, Umgebungsdateien, personenbezogene Inhalte ohne festgelegten Zweck. Ein Test im Build sucht in erzeugten Protokollen aktiv nach eingeschleusten Test-Secrets.

### 3.2 Manipulationssicherheit

- Nur anfügen; eine einzige schreibende Identität; Lesen und Verwalten getrennt.
- Fortlaufende Nummer und Prüfsummen-Kette; Lücken lösen Alarm aus.
- Laufender Export auf ein Ziel außerhalb des Servers mit Löschsperre.
- Regelmäßig ein signierter Prüfpunkt der Kette an einen unabhängigen Ort.

`[Sicher]` Eine Prüfsummen-Kette allein beweist nichts, wenn ein Angreifer Anwendung und Speicher kontrolliert. Erst die Kopie außerhalb mit eigenen Zugangsdaten macht Manipulation erkennbar.

Aufbewahrung getrennt nach Audit, Systemprotokoll, Anwendungsprotokoll, Deployment-Protokoll, Metriken. `[Wahrscheinlich]` IP-Adressen und Anmeldeverläufe sind personenbezogen; Fristen vor dem Start rechtlich festlegen.

### 3.3 Regeln: klein anfangen

Geltungsbereiche: Plattform → Node-Rolle → Organisation → Abonnement → Projekt → Umgebung → Ressource. Stufen: **Beobachten · Warnen · Durchsetzen · Quarantäne**. Ausnahmen haben Besitzer, Begründung, Ablaufdatum.

`[Wahrscheinlich]` Eine frei konfigurierbare Regel-Engine ist die klassische Falle für Überentwicklung. Deshalb in zwei Schritten:
1. **Zuerst:** etwa 30 fest eingebaute, getestete Regeln im Code plus eine Ausnahme-Tabelle. Das deckt das Decken-Prinzip vollständig ab.
2. **Später, falls nötig:** eigene Regeln in einer bestehenden Regelsprache (Kandidaten: CEL oder Rego `[Geraten]`), mit Probelauf vor Aktivierung.

### 3.4 Befunde und Benachrichtigungen

Jede Meldung beantwortet: Was ist passiert? Welche Schicht, welcher Kunde, welches Projekt, welcher Server? Wie schwer? Welcher Beleg? Was tun? Wer ist zuständig? Wird es aktiv ausgenutzt? Bis wann?

Geführte Behebung, wo gefahrlos: Token erneuern, Sitzung beenden, Erweiterung abschalten, Port schließen, Deployment zurücksetzen, Zertifikat neu ausstellen, Zelle in Quarantäne. Folgenreiche Aktionen brauchen Bestätigung.

Gegen Meldungsmüdigkeit: Einstellungen nach Schwere, tägliche Sammelmeldung für Unkritisches, gleiche Befunde werden zusammengefasst. Kunden sehen nur eigene Befunde, in einfacher Sprache.

---

## 4. Schlanker Build

### 4.1 Ziel

Ein kleines, vorhersagbares, aus der Versionskontrolle vollständig neu baubares Basis-Image. Jeder Node enthält nur: Basis, Sicherheitsgrundlage, nexusd, und was seine Rolle braucht.

- Keine Handbücher, Übersetzungen, Compiler, Paketverwaltung, ungenutzten Kernel-Module oder Dienste im Image.
- Zielgrößen `[Geraten]`, nach Messung festlegen: Basis-Image unter 1 GB, Boot bis einsatzbereit unter 20 Sekunden, Grundlast ohne Zellen unter 500 MB RAM.
- Alles im Repository: Bauanleitung, Patches, Konfiguration, Paketlisten mit Prüfsummen.

### 4.2 „Aus dem Quellcode": wo ja, wo nein

**Ich widerspreche der Forderung „alles aus dem Quellcode bauen".** Wer Kernel, Bibliotheken und Datenbanken selbst baut, übernimmt die Sicherheitsarbeit einer ganzen Distribution: jede Lücke selbst verfolgen, patchen, testen. Das kann ein kleines Team nicht leisten, und es wäre unsicherer als Debian, nicht sicherer.

| Herkunft | Wofür | Absicherung |
|---|---|---|
| **Debian-Pakete** (Standard) | Kernel, Systembibliotheken, alles, was Debian aktuell und gepflegt liefert | Signiert; auf einen festen Archiv-Stand festgeschrieben, damit jeder Build dieselben Pakete bekommt |
| **Eigener Quellbau** | Nur: eigene Komponenten (nexusd, CLI); was Debian nicht oder zu alt liefert; was eigene Bauoptionen braucht | Pipeline in 4.3 |
| **Fertige Binärdateien fremder Herkunft** | Nie | – |

Voraussichtliche Quellbau-Liste `[Geraten]`: nexusd, Caddy mit WAF-Modul, FrankenPHP-Laufzeiten, Stalwart, gegebenenfalls Incus in aktueller Version. Jede Aufnahme braucht eine Entscheidungsnotiz mit Begründung und einem Verantwortlichen für Sicherheitsmeldungen.

**Gebaut wird zentral, nie auf dem Server.** Ein Produktiv-Node lädt keine Quellen und kompiliert nichts.

### 4.3 Die Pipeline

1. Verzeichnis zugelassener Quellen (Projekt, Repository, Signaturschlüssel, Lizenz, Verantwortlicher).
2. Abruf von der Originalquelle; Version, Tag oder Commit festgeschrieben.
3. Signatur und Prüfsumme prüfen.
4. Bau in sauberer, abgeschotteter Umgebung **ohne Netzzugang**.
5. **Zweiter, unabhängiger Bau; die Ergebnisse müssen bitgleich sein.** Abweichung stoppt die Veröffentlichung.
6. SBOM erzeugen (SPDX oder CycloneDX), Lizenzen prüfen.
7. Schwachstellen-Scan.
8. Signieren, Herkunftsnachweis anhängen.
9. Ablage im Artefakt-Speicher, adressiert über die Prüfsumme.
10. Verteilung: Testkanal → ein Vorab-Node → Rest, im Wartungsfenster, mit automatischem Rollback.
11. Nachverfolgung: welcher Node, welches Abonnement, welches Projekt nutzt welche Version.
12. Notfall-Widerruf: Ein Artefakt lässt sich zentral sperren; Nodes verweigern es danach.

### 4.4 Rollen ohne Paketlisten

Rollen werden als signierte, schreibgeschützte Erweiterungs-Images über das Basis-Image gelegt (systemd-sysext `[Wahrscheinlich]`). Ein Web-Node trägt keine Mail-Software, ein Mail-Node keine Build-Werkzeuge. Rolle wechseln heißt Erweiterung tauschen, nicht Pakete installieren.

### 4.5 Updates

Klassen: sicherheitskritisch · wichtig · Routine · brechend. Für jede gilt: anzeigen, welche Nodes und Projekte betroffen sind; Ergebnis protokollieren; Überfälliges melden; Support-Ende früh ankündigen.

Nie automatisch: Sprünge über brechende Versionen bei Kunden-Laufzeiten oder Datenbanken. Dafür Probelauf im Klon der Produktion, dann Freigabe durch den Kunden oder Entwickler.

### 4.6 Ressourcenbudget

| Rolle | Immer | Nur bei Bedarf |
|---|---|---|
| Web | Grundschutz, Edge, WAF | Schadcode-Scan der Web-Verzeichnisse |
| Container | Grundschutz, Laufzeitregeln | Image-Scan, gehärtete Zellen |
| Datenbank | Grundschutz, TLS, Audit | Überwachung auffälliger Zugriffe |
| Mail | Grundschutz, Versandlimits | Virenscan |
| DNS | Grundschutz, DNSSEC | Anomalie-Erkennung |
| Control Plane | Starke Identität, Audit, getrenntes Netz | Erweiterte Laufzeit-Erkennung |

`[Wahrscheinlich]` Der Virenscanner ClamAV belegt allein rund 1 GB RAM und gehört deshalb nur auf Mail-Nodes und optional für Datei-Uploads. Tatsächlicher Verbrauch wird je Rolle gemessen und veröffentlicht; vorher keine Versprechen.

---

## 5. Zentraler Erweiterungs-Store

### 5.1 Was eine Erweiterung ist

Erweiterungen und die Connectoren aus Kapitel 10 des Gesamtkonzepts sind **derselbe Mechanismu** **[Text unvollständig – Original nachtragen: Einleitung und Tabellenkopf sowie Zeile „Deklarativ“]**

| Klasse | Inhalt | Ausführung | Wer darf veröffentlichen |
|---|---|---|---|
| … | …Cache- und Schutzprofile, Regelpakete, Sprachpakete | Gar nicht (nur Daten) | Jeder, nach Prüfung |
| **Connector** | Anbindungen: DNS-Anbieter, Abrechnung, Dateien, Aufgaben, Benachrichtigung, Git, Speicher, Login | Eigener Prozess in eigener Zelle, nur mit seinem Fähigkeits-Token | Jeder, nach Prüfung; hohe Rechte brauchen Admin-Freigabe |
| **Systemmodul** | Node-Rollen, Kernel-nahe Teile, Agent-Module | Auf dem Host | Nur das Projekt selbst |

*(Spaltenköpfe der Tabelle aus dem Zusammenhang erschlossen.)*

Keine Erweiterung läuft im Prozess der Control Plane. Keine fremde Erweiterung läuft auf dem Host.

### 5.2 Ein Exemplar, viele Verweise

```text
Zentraler Store (signierter Katalog + Artefakte nach Prüfsumme)
        │  einmal laden, prüfen, entpacken
        ▼
Node:  /store/<prüfsumme>/      ← schreibgeschützt, genau einmal vorhanden
        │  nur-lesend eingehängt
        ├── Projekt A  (nutzt PHP 8.4 Build 12, WordPress-Vorlage 6.8)
        ├── Projekt B  (nutzt PHP 8.4 Build 12)
        └── Projekt C  (nutzt PHP 8.3 Build 40)
```

- **Verteilung** als signierte OCI-Artefakte. `[Wahrscheinlich]` Standardformat mit vorhandenen Werkzeugen für Signatur, Spiegelung und Schichten-Wiederverwendung.
- **Ablage** einmal pro Node als schreibgeschütztes Dataset, benannt nach Prüfsumme.
- **Nutzung** durch nur-lesendes Einhängen in die Zelle. Keine Kopie, kein Schreibzugriff, keine gegenseitige Beeinflussung.
- **Konfiguration, Daten, Secrets** bleiben immer im Projekt. Geteilt wird nur Unveränderliches.
- **Mehrere Versionen nebeneinander** sind normal. Ein Projekt ist auf eine Prüfsumme festgelegt, bis es bewusst wechselt.
- **Aufräumen** über Verweiszähler: Was kein Projekt und kein Rollback-Stand mehr nutzt, wird nach Frist entfernt.
- **Ohne Internet:** Der Store lässt sich vollständig spiegeln.

**Vorlagen per Klon:** Eine neue WordPress-Site ist ein Klon der Vorlage und belegt anfangs praktisch keinen Platz; nur Änderungen kosten Speicher. Optional kann der unveränderte Anwendungskern nur-lesend geteilt bleiben. `[Wahrscheinlich]` Bei 50 gleichartigen Sites spart das Gigabytes und macht Kern-Updates zu einem Verweiswechsel. `[Geraten]` Verträglichkeit mit Plugins, die in den Kern schreiben wollen, früh testen.

### 5.3 Manifest

```yaml
id: anbieter.name
name: Anzeigename
version: 1.2.3
class: connector            # declarative | connector | system
publisher: Anbieter
source:
  repository: https://example.invalid/anbieter/projekt
  commit: 4f2a…
license: AGPL-3.0-only
digest: sha256:…
compatibility:
  opennexus: ">=1.0 <2.0"
  api: v1
permissions:                # dieselben Fähigkeiten wie bei Tokens
  - project.metadata.read
  - dns.records.write
network:
  egress: ["api.example.invalid:443"]
resources: { memory_mb: 128, cpu: 0.25 }
provides:
  cards: ["invoices"]
  events: ["project.created"]
trust: verified             # official | verified | community
channel: stable
support: maintained
```

Das Schema ist versioniert und wird beim Veröffentlichen und beim Installieren geprüft. Fordert eine neue Version mehr Rechte oder neue Netzziele, ist das Update nie automatisch und zeigt die Unterschiede an.

### 5.4 Vertrauensstufen

| Stufe | Bedeutung | Standard |
|---|---|---|
| **Offiziell** | Vom Projekt gebaut und gepflegt | Installierbar |
| **Geprüft** | Quelle geprüft, zentral gebaut, signiert | Installierbar |
| **Gemeinschaft** | Signiert vom Autor, nicht geprüft | Ab Werk aus; nur deklarativ oder in streng isolierter Zelle, mit Warnung |

### 5.5 Aktualität und Benachrichtigung

Überwacht wird laufend: neue Version · Sicherheitsmeldung · Support-Ende · Schnittstellen-Abkündigung · Lizenzwechsel · geänderter Herausgeber oder Signaturschlüssel.

Nachverfolgt wird je Server, Abonnement und Projekt: installierte Version, verfügbare Version, Abstand, betroffene Ressourcen.

Meldungen bei: **Update verfügbar · angewendet · fehlgeschlagen · Sicherheitshinweis · Unverträglichkeit · Widerruf**. Inhalt wie in 3.4, zusätzlich: nötiger Neustart oder Umstellung. Betreiber erhalten alles; Kunden nur, was sie betrifft und was sie tun können.

**Update-Ablauf:** erkennen → Quelle und Herausgeber prüfen → bauen oder validieren → SBOM vergleichen → scannen → Verträglichkeit testen → im Katalog freigeben → melden → Vorab-Node → Ausrollen → Gesundheit beobachten → abschließen oder zurücksetzen → protokollieren. Dringende Korrekturen laufen schneller, überspringen aber weder Prüfung noch Test.

**Widerruf:** Eine Prüfsumme kann zentral gesperrt werden. Nodes schalten die Erweiterung ab, melden betroffene Projekte und bieten den letzten sicheren Stand an.

---

## 6. Unabhängige Prüfung („Fable"-Arbeitsstrang)

Ein eigener Prüf-Agent arbeitet als unabhängiger Sicherheitsarchitekt. Bedingung: Er hat an dem geprüften Teil nicht mitgebaut und bekommt nur Konzept, Code und laufendes System, nicht die Begründungen der Erbauer.

`[Sicher]` Ein KI-Prüfer findet viel, ersetzt aber keine Prüfung durch Menschen. Vor Version 1.0 sind ein externer Penetrationstest und ein Audit des Agenten und der Update-Kette Pflicht.

```text
ROLLE
Du bist der unabhängige Sicherheitsarchitekt von OpenNexus OS.
Dein Auftrag ist zu widerlegen, nicht zu bestätigen.

GRUNDLAGE
Gesamtkonzept v2.2 und das Begleitdokument „Festung, schlanker Build und
Erweiterungs-Store". Bei Widerspruch zwischen Dokument und Code zählt der
Code; melde den Widerspruch als Befund.

PRÜFE
- Bedrohungsmodell und Vertrauensgrenzen aller drei Schichten
- Jeden privilegierten Bestandteil, vor allem nexusd und seine Operationen
- Ausbruch aus der Zelle; Verkehr zwischen Zellen; Ausgangssperre
- Mandantentrennung in API und Datenbank
- Build-Isolation und Vorschau-Deployments
- Secrets: Ablage, Injektion, Rotation, Auftauchen in Protokollen
- API, Tokens, Webhooks
- Audit: Vollständigkeit, Schwärzung, Manipulationssicherheit
- Update-Kette: Schlüssel, Zurückstufen, Widerruf
- Erweiterungen: Rechte, Isolation, Lieferkette
- KI: Datenfreigabe, Trennung des Gelernten, eingeschleuste Anweisungen
- Quarantäne und Wiederherstellung
- Ressourcenverbrauch der Schutzmaßnahmen

REGELN
- Keine Sicherheitsversprechen erfinden.
- Abhängigkeiten von Anbietern und menschlichen Abläufen benennen.
- Jeden Befund mit einem reproduzierbaren Test belegen.
- Fehlalarme und Betriebsaufwand jeder Empfehlung benennen.
- Nach Schwere und Ausnutzbarkeit ordnen.

LIEFERE
1. Bedrohungsmodell mit Diagramm der Vertrauensgrenzen
2. Kontrollmatrix für drei Schichten
3. Befundliste
4. Testplan mit Angriffsszenarien
5. Geordnete Aufgabenliste
6. Offene Architekturentscheidungen

JE BEFUND
Schwere · Schicht · Beleg · Auswirkung · Gegenmaßnahme · Aufwand · Abnahmetest
```

**Prüfpunkte (verbindlich, vor der jeweiligen Freigabe):**
1. bevor nexusd die erste Zelle für echte Daten erzeugt;
2. bevor Builds aus fremden Repositories laufen;
3. bevor Kunden-Abonnements öffentlich werden;
4. bevor der Store fremde Erweiterungen annimmt;
5. bevor Mehr-Node-Betrieb und Kunden-VMs freigegeben werden;
6. vor jeder Version, die Anmeldung, Rechte, Secrets oder Update-Kette ändert.

Der Prüfer empfiehlt, er genehmigt nicht. Freigaben erteilt ein Mensch.

---

## 7. Tests und Freigabe-Sperren

**Automatisch bei jedem Build:** Rechteprüfung je Ressource und Ebene · Zugriff über Abonnement- und Projektgrenzen · Token-Fähigkeiten · Webhook-Signatur und Wiederholung · Secret-Suche in Protokollen · Compose-Regeln · Manifest-Prüfung · Abhängigkeits-, Lizenz- und Image-Scan · Grundprüfung des Images · Wiederherstellung aus Sicherung.

**Angriffsszenarien (regelmäßig, als Tests im Repository):**
- Kunde ändert die Projekt-Kennung in einer Anfrage.
- Entwickler liest Umgebungsvariablen eines fremden Projekts.
- Vorschau-Deployment greift nach Produktiv-Secrets.
- Compose-Datei verlangt privilegierten Modus oder Host-Einhängung.
- Zelle versucht Verbindung zu Nachbarzelle, Verwaltungsnetz und Port 25.
- Webhook wird wiederholt.
- Erweiterung nutzt eine nicht erklärte Fähigkeit oder ein nicht erklärtes Netzziel.
- Node-Zugang wird widerrufen.
- Admin-Konto ist übernommen.
- Control Plane fällt aus.
- Audit-Speicher fällt aus oder wird verändert.
- Eine Quelle liefert ein manipuliertes Paket.
- Ein kompromittierter Workload versucht, Sicherungen zu löschen.
- Protokollinhalt enthält Anweisungen an den KI-Assistenten.

**Keine Veröffentlichung mit:** offener kritischer Lücke in erreichbaren Teilen · bekanntem Zugriff über Mandantengrenzen · Secrets im Klartext in Protokollen · privilegierten Endpunkten ohne Anmeldung · ungeprüften Artefakten · ungetesteter Wiederherstellung geänderter Datenpfade. Akzeptierte Risiken brauchen Besitzer, Begründung, Ablaufdatum, Ausgleichsmaßnahme.

---

## 8. Einordnung in die Stufen des Gesamtkonzepts

| Stufe | Aus diesem Dokument |
|---|---|
| **0 – Beweis** | Ereignisformat in nexusd von der ersten Operation an · Ausgangssperre und Zellentrennung als Tests · Store-Minimalform: Laufzeit-Images einmal vorhanden, nur-lesend eingehängt · Messung des Ressourcenverbrauchs · Prüfpunkt 1 |
| **1 – Web** | Schicht 1 vollständig für einen Node · Abonnement im Datenmodell · Rechteprüfung plus Zeilenschutz · Passkeys, Sitzungen · Audit mit externer Kopie · Build-Pipeline mit festgeschriebenem Archiv-Stand |
| **2 – Entwickler** | Build-Zellen, Compose-Prüfung, Image-Scan, Herkunft je Deployment · Tokens mit Fähigkeiten · Prüfpunkt 2 |
| **3 – Mail & DNS** | Versandlimits, Missbrauchserkennung, Mail-Rolle · Virenscan nur dort |
| **4 – Umzug & Connectoren** | Store mit Manifest, Vertrauensstufen, Update-Meldungen · Sicherheitszentrale · Quarantäne · Schadcode-Scan · Prüfpunkte 3 und 4 |
| **5 – Größe** | Node-Aufnahme und -Widerruf, Rollen-Erweiterungen, bitgleicher Doppelbau, eigene Regeln, externer Audit · Prüfpunkt 5 |

---

## 9. Erledigt, wenn

**Sicherheit**
- [ ] Jede der drei Schichten hat benannte Verantwortung und eigene Durchsetzung.
- [ ] Tests beweisen Trennung zwischen Abonnements und zwischen Projekten.
- [ ] Zellen haben Ausgangssperre; Port 25 ist nachweislich zu.
- [ ] Secrets liegen außerhalb gewöhnlicher Tabellen und erscheinen in keinem Protokoll.
- [ ] Privilegierte Vorgänge stehen im Audit; das Audit hat eine Kopie außerhalb.
- [ ] Quarantäne mit Beweissicherung und Wiederherstellung ist geübt.
- [ ] Befunde der unabhängigen Prüfung sind erfasst und nachverfolgt.

**Build**
- [ ] Das Image ist aus dem Repository vollständig neu baubar.
- [ ] Jeder Bestandteil hat Quelle, Version, Prüfsumme, Lizenz.
- [ ] Quellbau-Liste ist begründet und hat Verantwortliche.
- [ ] SBOM je Image; Scan vor Freigabe.
- [ ] Updates laufen gestuft mit Rollback; Support-Enden sind sichtbar.
- [ ] Ressourcenverbrauch je Rolle ist gemessen und dokumentiert.

**Store**
- [ ] Manifest-Schema ist versioniert und wird geprüft.
- [ ] Jede Version liegt pro Node genau einmal; Projekte verweisen nur.
- [ ] Erweiterungen erklären Rechte und Netzziele; mehr Rechte heißt nie automatisches Update.
- [ ] Meldungen für verfügbar, angewendet, fehlgeschlagen, Sicherheitshinweis, Widerruf.
- [ ] Fremde Erweiterungen erreichen weder Host noch fremde Projekte.
- [ ] Installieren, Aktualisieren, Abschalten stehen im Audit.

---

## 10. Wo ich den Upgrade-Dokumenten widerspreche

**1. Alles aus dem Quellcode bauen.** Ich widerspreche, weil es die Sicherheitsarbeit einer Distribution auf ein kleines Team lädt. Stattdessen: Debian als Standard, kurze begründete Quellbau-Liste, zentral gebaut. Risiko des alten Ansatzes: ungepatchte Lücken in selbst gebauten Bibliotheken, die niemand verfolgt.

**2. La…** **[Text unvollständig – Original nachtragen]** …ver, dessen Alarme niemand mehr liest.

**3. Regel-Engine als frühes Kernstück.** Ich widerspreche, weil sie Monate kostet, bevor eine einzige Website sicherer ist. Stattdessen: feste Regeln zuerst. Risiko des alten Ansatzes: ein mächtiges Regelwerk ohne Produkt darunter.

**4. Abonnement als Sicherheitsgrenze genügt.** Ich widerspreche teilweise: Es ist die Berechtigungsgrenze, aber die harte technische Grenze ist die Zelle des Projekts. Risiko, wenn man es verwechselt: Zwei Projekte desselben Kunden infizieren sich gegenseitig.

**5. KI-Prüfer als Sicherheitsnachweis.** Ich widerspreche, weil ein Modell eigene Annahmen übersieht und keine Haftung trägt. Stattdessen: Prüf-Agent als ständiger Begleiter, Menschen als Freigabe, externer Audit vor 1.0.

**Was ich unverändert übernehme:** drei eigenständig durchsetzende Schichten, einheitliches Ereignisformat, Schwärzen an der Quelle, Prüfungen mit Beleg statt Punktzahl, kein Bezahlen für Grundschutz, Fähigkeitsmodell für Erweiterungen, geteilte unveränderliche Artefakte bei getrennten Daten, Freigabe-Sperren. Die Langfassung war in diesen Punkten bereits sehr gut.

---

## 11. Risiken und offene Entscheidungen

| Punkt | Einschätzung |
|---|---|
| Umfang | `[Sicher]` Dieses Dokument allein ist mehr als ein Jahr Arbeit. Ohne die Einordnung in Kapitel 8 blockiert es das Produkt |
| Schlüsselverwaltung | `[Wahrscheinlich]` Die Update-Kette ist der wertvollste Angriffspunkt des ganzen Projekts. Wer verwahrt den Hauptschlüssel, und wie viele Personen braucht eine Freigabe? |
| Ausgangssperre | `[Wahrscheinlich]` Bricht Anwendungen, die fremde Dienste auf ungewöhnlichen Ports ansprechen. Braucht eine einfache Freigabe in der Entwickleransicht |
| Geteilter Anwendungskern | `[Geraten]` Verträglichkeit unklar; als Option starten, nicht als Standard |
| Bitgleicher Doppelbau | `[Wahrscheinlich]` Für Debian-Pakete weitgehend erreichbar, für einzelne Quellbauten mühsam. Als Ziel führen, Abweichungen dokumentieren |
| Fremde Erweiterungen | `[Wahrscheinlich]` Ein Store mit Gemeinschafts-Beiträgen braucht dauerhafte Prüfarbeit. Erst öffnen, wenn jemand dafür zuständig ist |
| Datenschutz der Protokolle | `[Wahrscheinlich]` Aufbewahrungsfristen und Kundenauskunft vor dem Start rechtlich klären |

Nicht recherchiert, aus Vorwissen: systemd-sysext, TUF, Zeilenschutz-Eignung für dieses Datenmodell, Speicherbedarf von ClamAV, Werkzeugwahl für Schadcode-Scan und Regelsprache.
