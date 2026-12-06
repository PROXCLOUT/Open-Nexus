# Usability-Review 2026-12

Stand: `main` ab 5532b5c, 2026-12-06. Leitgedanke des Betreibers: **wenige Funktionen, aber alles Nötige, so sicher wie möglich.** Usability heißt hier: die nötigen Abläufe sind kurz, klar und standardmäßig sicher; Unnötiges wird entfernt oder versteckt.

## Methode und Grenzen

- **Code- und Textdurchsicht** (Vue-Ansichten, `nav.ts`, `router.ts`, i18n de/en/fr/es, `scripts/install.sh`, `scripts/host-setup.sh`, `docs/betrieb`, `docs/handbuch`). Keine Tests gestartet (8 GB RAM). Das laufende Dev-Panel wurde **nicht** im Browser durchgespielt; Aussagen zu Optik, Kontrast und Ladeverhalten stützen sich auf Code und frühere Berichte (`docs/ux/audit-2026-11*.md`), nicht auf neue Bildschirmfotos.
- Bereits behobene Punkte aus den UX-Audits vom 2026-11 (Benennung, Gruppen Betrieb/Verwaltung, Wiederholen-Knöpfe) werden nicht wiederholt.
- Tiefe Sicherheitsanalyse (und PQC) macht das parallele Sicherheits-Review. Hier nur Sicherheit **als Bedienungsfrage**; sicherheitsrelevante Punkte sind mit **[SEC]** markiert.

## 1. Kernabläufe

Zahlen = Klicks/Eingabeschritte, die ein erfahrener Nutzer mindestens braucht (ohne Warten).

### 1.1 Anmeldung und Passkey (Kunde und Betreiber)

Erstanmeldung des Betreibers: Installer zeigt Einmalpasswort einmalig am Ende (`install.sh:430-436`) → Anmeldung → Passwort ändern → Passkey registrieren. **Etwa 7 Schritte, davon 2 nur als Hinweis im Terminal** („nach der Anmeldung ändern, Passkey registrieren“), nicht erzwungen und im Panel nicht als Aufgabe sichtbar.

Probleme:

- **Zwei Wege zum Passkey, nicht erklärt.** `LoginView.vue:107`: der Knopf „Mit Passkey anmelden“ steht unter dem primären „Anmelden“, ohne Hinweis, dass E-Mail und Passwort dann entfallen. Danach (`:116-131`) gibt es den Passkey zusätzlich als **zweiten Faktor** nach dem Passwort („Zur Sicherheit brauchen wir noch einen zweiten Nachweis“). Nutzer wissen nicht, ob Passkey ersetzt oder ergänzt. Vorschlag: ein Satz „Mit Passkey brauchen Sie kein Passwort“ und Passkey als Standardweg, sobald einer registriert ist (z. B. Merken per `localStorage`).
- Sprachwahl nur im Anmeldeformular, nicht im Zweiter-Faktor-Schritt und nicht bei „Passwort vergessen“.
- `LoginView.vue:79`: `aria-hidden="false"` an `<aside>` ist wirkungslos, nur Rauschen.
- Einrichtungspfad nach Einladung (`SetPasswordView.vue`) ist gut: Passwort, danach Passkey-Angebot, „Überspringen“ möglich. **[SEC]** Mindestlänge 12 steht im Code; die Meldung dazu ist nur live sichtbar (`tooShort`). Für den Betreiber-Erstzugang gibt es keinen Zwang zu zweitem Faktor oder Passwortwechsel (im Code kein `mustChange*`-Mechanismus gefunden): dem Sicherheits-Review melden.

### 1.2 Projekt anlegen

`Projekte → Neues Projekt` (Dialog) → Name (Pflicht) → ggf. Abonnement (entfällt im Einzelbetrieb und bei genau einem Abo) → ggf. Server (nur Betreiber) → Anlegen → Fortschritt. **3 bis 5 Schritte.** Gut gelöst: `blocker`-Zeile erklärt, warum der Knopf grau ist (`ProjectCreateDialog.vue:43-48`), Auftragsfortschritt im Dialog.

Probleme:

- Feld „Kurzname“ (Slug) wird jedem gezeigt, obwohl optional. Für Kunden verstecken (hinter „Erweitert“), automatisch aus dem Namen ableiten.
- Betreiber sehen „Server“ mit Option „automatisch“. Bei einem einzigen Knoten ist das Feld Rauschen: ausblenden, wenn nur ein Webserver existiert.
- „Projekt“ legt still eine Produktionsumgebung samt Zelle an; der Dialog sagt das nur im Einleitungstext (`create_what`). Begriff **Umgebung** taucht in der Oberfläche 227-mal auf, bleibt für Einsteiger abstrakt.

### 1.3 Store-Vorlage installieren, inklusive Container-Dienst (Crafty)

Betreiber (einmalig): `Store-Katalog → Neu → Art „Vorlage“ → Reiter „Quelle“ → Art „Container-Image“` → Image-Name, Tag → „Digest auflösen“ → Ports, Datenträger, Variablen → Speichern → Karte „Auf Server freigeben“ → **per SSH auf den Server** → `sudo opennexus images approve '<registry/name@sha256:…>'` → Bestätigung durch Eintippen der letzten 8 Zeichen → zurück ins Panel → „Erneut prüfen“ → „Veröffentlichen“ (Plan bestätigen). **Etwa 14 Schritte, einer außerhalb des Panels.**

Kunde: `Services → Neu → „Aus Katalog“ → Vorlage wählen → Name → Eingaben → Anlegen` (bei Stacks zusätzlich Plan bestätigen) → Fortschritt. **5 bis 6 Schritte.** Danach Adresse verbinden (1.4).

Probleme (nach Wirkung):

1. **Der Kunden-Assistent bietet eine Art „Docker-Image“ an, die der Betreiber nicht will.** `NewServiceView.vue:48` listet immer sechs Arten, darunter „Docker-Image“ („Ein fertiges Image aus einer Registry betreiben“, Eingabe Image + Tag `latest`, `:97`). Das Handbuch (`container-dienste-aus-images.md`, „Kunden können kein Image eintippen, 403 image.operator_only“) und `ServiceSpec.php:97` verbieten das aber nur für `runtime: image`; der Assistent sendet `runtime: container` mit `source.type: image` (`ServiceSpec.php:121`, `image()` nimmt Name und Tag an). Entweder lehnt eine spätere Stufe ab (dann ist es ein Fehlerweg für jeden Kunden) oder es geht durch (dann widerspricht es dem Sicherheitsversprechen). **Beides nicht gut: Art für Nicht-Betreiber entfernen. [SEC]** Bitte vom Sicherheits-Review prüfen lassen, welche Stufe tatsächlich ablehnt.
2. **Die Freigabe ist der unklarste Schritt.** Die Karte (`ImageApprovalCard.vue`) zeigt den Befehl, aber nicht: *wo* (Name des Servers steht nur in der Statusliste), *womit* sich anmelden, *was danach*. Der Satz zur Prüfsumme (`storeadmin.approval.verify_digest`) duzt („Bevor **du** den Befehl ausführst“), der Rest der Karte siezt. Lange Hilfetexte stehen hinter „Was ist das?“, die entscheidende Warnung (Digest mit zweiter Quelle vergleichen) ist aber ein Fließtext in Kleingrau. Vorschlag: nummerierte Mini-Anleitung „1 Auf dem Server anmelden · 2 Befehl einfügen · 3 die letzten 8 Zeichen eintippen · 4 hier ‚Erneut prüfen‘“; Statuszeile pro Server mit Befehl direkt an der Zeile.
3. **Veröffentlichen ist trotz fehlender Freigabe möglich** (nur Hinweistext `plan.store_publish_image_approval`: „sonst scheitert die Installation“). Ein veröffentlichter, aber nicht installierbarer Eintrag erreicht Kunden. Vorschlag: Knopf „Veröffentlichen“ zeigt bei offener Freigabe eine rote Zeile „Noch auf 1 Server nicht freigegeben“ und verlangt ausdrückliche Bestätigung; oder Veröffentlichen blockieren.
4. **Der Kunde bekommt die Fehlermeldung `image.not_approved`** („…siehe Store, Vorlage, ‚Auf Server freigeben‘“, `containers.de.json:174`). Sie verweist einen **Kunden** auf eine Betreiber-Oberfläche, die er nicht hat, und nennt den Ort „Store, Vorlage“, die Navigation heißt „Store-Katalog“, das Handbuch „Store verwalten“. Kunde braucht: „Dieser Dienst ist auf dem Server noch nicht freigegeben. Ihr Betreiber wurde benachrichtigt.“ (und tatsächlich eine Benachrichtigung an den Betreiber).
5. **Vorlage ohne Digest-Auflösung zeigt dem Betreiber Fachwörter in Folge**: Image, Tag, Digest, Registry, Allowlist, Vertrauensstufe, Ports, Datenträger, Umgebungsvariablen, Bedienoberfläche. Sinnvoll als Reihenfolge „1 Image + Auflösen → 2 Ports/Daten → 3 Prüfen“; der Assistent gruppiert das schon in `ImageSourceForm.vue`, aber ohne Fortschrittsanzeige.
6. Das Handbuch sagt „Beispielvorlage Crafty laden“ als Einstieg; für einen zweiten Container-Dienst gibt es keinen kürzeren Weg („Vorlage duplizieren“ ist nicht dokumentiert).

### 1.4 Domains und TLS

`Domains → Domain hinzufügen` → Hostname, Umgebung, Dienst (optional) → Weiter → DNS-Einträge kopieren (TXT und CNAME/A) → beim DNS-Anbieter eintragen → „Jetzt prüfen“ → Auftrag → Ergebnis. **5 Schritte plus DNS-Arbeit außerhalb.** Das ist sauber (`DomainWizard.vue`, CopyField je Wert).

Probleme:

- Bei fehlgeschlagener Prüfung steht nur `domains.verify_failed` ohne Grund (welcher Eintrag fehlt/abweicht, wie lange die DNS-Verbreitung dauern kann). Das Ergebnis des Auftrags sollte den konkreten Befund zeigen („TXT-Eintrag `_nexus.example.com` nicht gefunden“).
- Nach „verifiziert“ wird das Zertifikat als Plakette gezeigt, aber **nicht beobachtet**: kein Hinweis „Zertifikat wird ausgestellt (bis ca. 2 Minuten)“ und kein automatisches Nachladen. Nutzer laden die Seite neu und sehen „nicht https“.
- Schließt man den Dialog nach Schritt 1 oder 2, bleibt eine „halbfertige“ Domain; Rückkehr nur über die Liste. Eine Zeile „Fortsetzen“ in der Liste (Status „wartet auf DNS“) fehlt.
- Dienst „später wählen“ ist erlaubt: eine Domain ohne Ziel ist ein Zustand, den es für den Nutzer nicht braucht. Standard auf den einzigen Dienst der Umgebung setzen.

### 1.5 Sicherungen und Wiederherstellung

Sicherung: `Sicherungen → Neue Sicherung → Anlegen` (3 Schritte). Wiederherstellen: Zeitpunkt in der Liste → „Wiederherstellen“ → Assistent (`BackupRestoreWizard`) → Plan bestätigen (mit Zweitfaktor/Freigabe, wo gefordert). Prüfen: „Wiederherstellung testen“ je Sicherung.

Positiv: Zeitleiste, Plakette „noch nicht geprüft“, Warnzeile „Noch keine dieser Sicherungen wurde getestet“ (`BackupsPanel.vue`), Regel „gilt erst als sicher, wenn die Wiederherstellung getestet wurde“. Das ist die richtige Botschaft.

Probleme:

- Der **Test** ist ein manueller Knopf je Sicherung und steht gleichrangig neben „Wiederherstellen“ und „Löschen“. Der sicherste Zustand wäre: automatischer Test nach jeder N-ten Sicherung (Betreiberentscheidung, siehe Abschnitt 6). Bis dahin: „Test“ als Primäraktion für nicht geprüfte Sicherungen.
- Vier Knöpfe je Zeile (Wiederherstellen, Testen, Herunterladen, Löschen) + Filter nach Art (`manual/scheduled/pre-deploy/pre-restore`). Die Art-Namen sind technisch („pre-restore“ ist im UI nur über `backups.kind_*` übersetzt; Kunden brauchen sie nicht). Filter für Kunden entfernen.
- **Zwei Orte**: `Sicherungen` (Kunde) und `Sicherungsspeicher` (Betreiber, früher „Sicherungsziele“). Wortnähe führt Betreiber in die falsche Ansicht. Im Wording: „Speicherort für Sicherungen“.
- Herunterladen **[SEC]**: Einmallink mit erneuter Anmeldung, gut; Hinweis auf Prüfsumme steht nur im Toast, der nach wenigen Sekunden verschwindet. Prüfsumme dauerhaft anzeigen.

### 1.6 Terminal

Es gibt zwei Terminals: Dienst-/Umgebungsterminal (`TerminalPanel.vue`, Sitzung mit frischer Bestätigung, Zeitablauf, Betreiber-Root mit Begründung, sichtbar für Kunden) und das **System-Terminal** (Host-Root-Shell, standardmäßig aus). Das Dienstterminal ist gut: ruhiger Zustand bei fehlendem Relay, Restzeit, Wiederverbinden.

Probleme:

- Das ausgeschaltete System-Terminal erklärt sich mit einem 500-Zeichen-Absatz (`sysshell.disabled_notice`), der zwei verschiedene Wege (`host-setup.sh … --allow-host-shell` und `systemctl enable --now …`) und das Zurückdrehen nennt. Das ist eine Betriebsanleitung im Panel. Kürzen auf einen Satz plus Link auf `docs/handbuch/admin/system-terminal.md`. **[SEC]**
- Ein dritter Weg zur Zelle: `sudo opennexus cell exec`. Drei Zugänge zu Shells, jeder mit anderer Protokollierung, sind für Betreiber schwer zu überblicken (siehe 2, Terminal-Konsolidierung).

### 1.7 Benutzer und Rollen

Betreiber: `Einstellungen → Team & Rollen`. Einladen (Passwort-Link), Rolle zuweisen per Auswahlliste, Rolle bearbeiten (Fähigkeitenmatrix mit Suche, Eskalationswarnung).

Probleme:

- **Rolleneditor mit freier Fähigkeitenliste** (`TeamRolesView.vue`, `operatorRoles.ts`: `groupCatalog`, `escalation`) ist ein Werkzeug für Konzerne. Für ein Produkt mit „wenige Funktionen“ reichen 3 feste Rollen (Inhaber/Administrator, Betreiber-Techniker, Nur-Lesen) und Zuweisung. Eigene Rollen hinter „Erweitert“ oder entfernen. **[SEC]** (weniger Rollenmatrix = weniger Fehlkonfiguration).
- Der Weg „Passwort-Link“ bietet die Optionen „E-Mail senden“, „Link anzeigen“ und „Gültigkeit in Stunden“ (`PasswordLinkDialog`): drei Entscheidungen für eine Aktion. Standard: E-Mail senden, 24 h, kein Dialog.
- Sammelaktionen (deaktivieren/entfernen) in einer Betreiberliste: bei 2 bis 5 Betreibern nicht nötig.

### 1.8 Sicherheitszentrale

Sieben Reiter (Übersicht, Befunde, Schwachstellen, Regeln, Ausnahmen, Quarantäne, Beweise) plus Erklärblock plus Zeile „Eigene Anmeldung & Passkeys“. Für Betreiber, die sich auf „sicher als Standard“ verlassen, ist das zu viel: gebraucht werden **Übersicht (grün/rot mit Beleg)** und **Befunde mit Handlung**. Regeln, Ausnahmen, Beweise sind Expertenansichten.

Probleme:

- „Beweise“ und „Befunde“, „Regeln“ und „Ausnahmen“: Begriffe sind für Laien nicht trennscharf (`security.tab.*`). „Beweise“ ist juristisch gefärbt (besser: „Nachweise“).
- Die Anmeldesicherheit (der häufigste Sicherheitsvorgang) liegt im Benutzermenü als „Anmeldung & Passkeys“, in der Zentrale nur als Randzeile; ältere Kunden-Navigation nennt es „Sicherheit“ (`nav.security` führt für Nicht-Betreiber auf das Konto). **Ein Wort, zwei Orte.** Betreiber sollten „Sicherheit“ = Zentrale und „Mein Konto“ = persönliche Anmeldung vor Augen haben.

### 1.9 Server verbinden / Host einrichten

Panel: `Server → Server verbinden` → Name, Rollen, Gültigkeit → Token erzeugen → Befehl kopieren → Befehl auf dem neuen Server ausführen → Fortschritt (5-Stufen-Anzeige, Abfrage alle 3 s). **4 Schritte im Panel, 3 außerhalb.**

Probleme:

- **Widerspruch zwischen UI und Installer:** der Schritt `servers.how_1` sagt „Starten Sie auf dem neuen Server das OpenNexus-Image“. Das Image gibt es nicht („Stufe 0, geplant“, `installation-und-ersteinrichtung.md`); der echte Weg ist Debian 13 plus `install.sh`/`host-setup.sh`, und der gezeigte Befehl `nexusd join --panel … --token …` (`NodeController.php:116`) setzt voraus, dass `nexusd` dort schon liegt. `install.sh` hat **keinen Beitritts-Modus** (`grep join scripts/install.sh` leer). Ein Betreiber, der dem Panel folgt, strandet.
- **Sechs Rollen** zur Auswahl (`JoinServerWizard.vue:21`: web, mail, db, backup, build, ai) mit Vorauswahl „web“. Mehrere sind für eine kleine Distribution unnötig (siehe 2).
- Docs: `docs/handbuch/admin/server-verbinden.md` zeigt `nexusd join`; `installation.md` kennt ihn nicht.

## 2. Funktions- und Optionsinventar

Maßstab: nötig für „Webprojekte betreiben, sichern, absichern“. Empfehlungen: **Entfernen** (E), **Verstecken** hinter Erweitert/Betreiber (V), **Behalten** (B). **[SEC]** = berührt Sicherheit.

Navigation für Betreiber: 7 Haupteinträge + „Mehr“ mit 18 weiteren (`nav.ts`). 69 Routen, 41 mit echten Daten, 3 nur Platzhalter oder Demo (`feature-status.md`).

| Bereich | Eintrag | Empfehlung | Begründung |
|---|---|---|---|
| Selbstregistrierung | `/signup`, `/signup/verify`, `/signup/:token` | **E** (bis umgesetzt) | Vier API-Operationen antworten 501; Ansichten sind öffentlich erreichbar, ohne Funktion. Verwirrt und vergrößert die öffentliche Angriffsfläche. **[SEC]** |
| Welt-Übersicht | `/world` (Netzdiagramm, Demo-Daten „nur Entwicklung“) | **V** (Betreiber, „Mehr“ ganz unten) oder E | Schön, aber keine Handlung; doppelt zu Übersicht + Server. Seitenzugriff ohne Nutzen im Alltag. |
| Auslastung vs. Monitoring | `/system/utilization` (Titel „Auslastung“) und `/monitoring` („Monitoring“) | **Zusammenführen** | Beide zeigen Auslastung und Schwellen; `util.subtitle` und `sysmon.subtitle` beschreiben fast dasselbe. Zwei Namen, zwei Orte. |
| Sammelaktionen | `/bulk/:id`, `BulkView`, Reiter „Sammelaktionen“ im Protokoll | **V** | Für ≤ 100 Objekte unnötig; Bulk-Löschdialog fordert Eintippen einer Zahl (Sicherheitsgewinn gering, Bedienaufwand hoch). |
| Automatisierungen | Canvas, Schritt-Editor, Trigger, Läufe, Katalogwähler (`views/automations/*`, 9 Dateien) | **V** (Betreiber, Erweitert) | Ein Workflow-Editor ist ein eigenes Produkt. Nur anbieten, wenn der Betreiber ihn bewusst einschaltet. |
| KI | Anbieter, Modelle, Zuweisungen, Nutzung, Laufzeit (Ollama) in `views/ai/*` und Einstellungskarte | **V** oder E | Fünf Reiter + eigene `p-ai`-Zelle. Nicht im Kernauftrag; ein Schalter „KI aktivieren“ in den Einstellungen genügt, solange nicht gebraucht. **[SEC]** (Datenabfluss an Anbieter) |
| Integrationen (Betreiber) | Verbindungen, Routen, Aktionen, Testbereich, Dienstkonten, Protokoll (7 Panels) | **V** | Eine zweite Automatisierungsschicht. Nur für Stripe/Webhooks nötig; die Einbindung gehört in „Abrechnung“, nicht in ein freies Integrationswerkzeug. |
| Abrechnung | 7 Reiter (Übersicht, Kunden, Preise, Ereignisse, Abgleich, Einstellungen, Rückkehr) | **V** im Einzelbetrieb (bereits), sonst **B** | Nur nötig bei Vermietung. Reiter „Abgleich“ und „Ereignisse“ sind Betriebsdiagnose. |
| Servicepläne, Kunden, Abonnements | | **B** (im Einzelbetrieb bereits versteckt) | Kernbegriffe der Vermietung. |
| WordPress | eigene Ansicht je Umgebung (`/environments/:id/wordpress…`) | **V** | Ein Katalogdienst wie jeder andere; eine Sonderansicht ist ein Sonderfall im Code und im UI. |
| Dateien | `/files`, eigene Hierarchie und Arbeitsbereich | **B**, aber prüfen | Doppelt zu SFTP und Dateien im Dienst. **[SEC]** (Dateibrowser = Angriffsfläche) |
| E-Mail | `/mail`, `/system/mail`, Domain-Ansicht | **B** | Nötig, aber nur anzeigen, wenn ein Mail-Dienst aktiv ist. |
| Monitoring-Tabellen | `/system/alerts`, `/system/databases`, `/system/certificates`, `/system/ssh`, `/system/cron`, `/system/dns`, `/system/ingress` | **Zusammenfassen** unter „Betrieb“ als Reiter einer Seite | Sieben „Übersichten“, die nur sammeln, was an anderer Stelle (Dienst, Domain) ohnehin steht. |
| PHP-Versionen | `/system/php` | **B** | Sicherheitsnotwendig (EOL-Versionen). |
| Standardseiten | `/system/default-pages` | **V** | Seltene Einstellung. |
| Terminals | Dienstterminal, System-Terminal (Host-Root, aus), `opennexus cell exec` | **System-Terminal im Panel E** oder nur CLI | Eine Root-Shell auf dem Host über eine Weboberfläche, nur für den Notfall, hinter drei Schaltern: das Gegenteil von „wenige, sichere Funktionen“. Der Notfallweg ist SSH. **[SEC]** |
| Knotenrollen | web, mail, db, backup, build, ai | **V** (nur web, mail, backup sichtbar; Rest erweitert) | Sechs Rollen für Setups mit meist einem Knoten. |
| Rollen-Editor | freie Fähigkeitsmatrix | **V** (feste drei Rollen) | s. 1.7. **[SEC]** |
| Backup-Kenndaten | Art-Filter, Richtlinien je Abo/Umgebung (`BackupPoliciesPanel`) | **B** Richtlinien, **E** Filter | Richtlinie nötig; Art-Filter nicht. |
| Store: Zustände | Entwurf, veröffentlicht, deaktiviert; Reiter Quelle, Skripte, Stack, Preise, Rechte, Version, Testlauf, Allgemein (9 Reiter) | **V** Skripte, Rechte, Preise, Testlauf | Image-Vorlagen brauchen 3 Reiter. Neun Reiter an jeder Vorlage sind für den Alltag zu viel. |
| Store-Import/Export | `StoreExportDialog`, `StoreUpdatesView` | **V** | Seltene Pflegeaktion. |
| Einstellungen | `hub` mit Suche und Tiles aus `settings/registry.ts` | **B**, Zahl der Felder prüfen | Die Suche ist gut. Jedes Feld, das nur „Standardwert bestätigen“ ist, gehört weg. |
| Sprachen | de, en, fr, es | **B** | Vollständig gepflegt (13 220 Schlüssel je Sprache, gleich). |
| Docs im Panel | `/docs`, Hilfe | **B** | Hilfe gut; `docs` nur für Betreiber/Entwickler. |

Als **Sicherheit durch Weglassen** sind besonders lohnend: Selbstregistrierung (501), System-Terminal im Browser, Kunden-Imageart, freie Rollen, Integrationen.

## 3. Betreibererfahrung (Installer und Skripte)

### 3.1 Flags

- `install.sh`: 14 Optionen (`--domain`, `--email`, `--ingress`, `--panel-port`, `--acme-staging`, `--tunnel-token-file`, `--allow-host-shell`, `--approval-listen`, `--approval-origin`, `--version`, `--yes`, `--dry-run`, `--download-only`, `--uninstall`, `--purge-data`, `--lang`). Für den Normalfall nötig: `--domain`, `--email`, bei Tunnel `--tunnel-token-file`. **Gut**: Pflichtangaben sind markiert, Token nie auf der Kommandozeile, Trockenlauf.
- `host-setup.sh`: **über 30 Optionen** (`--trust-key`, `--pool-size`, `--pool-driver`, `--bridge-addr`, `--allow-tcp`, `--ssh-gateway-port`, `--nexusd-port`, `--no-nexusd-tcp`, `--public-dns`, `--allow-host-shell`, `--approval-*`, `--expected-ports`, `--panel-egress`, `--image-fingerprint`, `--login-origin`, `--replace-trust-key`, `--no-relay`, `--relay-port`, `--edge-caddy`, `--edge-caddy-pubkey`, `--cloudflared-version`, `--swap-gb`, `--incus-source`, `--allow-incus-upgrade`, `--allow-vsock`, `--force-af-alg`, `--dev-redeploy` …). `install.sh` ruft es mit vernünftigen Vorgaben auf, aber `docs/betrieb/installation.md` und `opennexus-befehl.md` schicken Betreiber direkt dorthin. Empfehlung: **gruppieren** (`--help` in Abschnitte „Normal“, „Netz“, „Freigabe/Zweite Signatur“, „Selten/Notfall“), und alle Notfall-/Entwicklungsoptionen (`--dev-redeploy`, `--allow-vsock`, `--force-af-alg`, `--allow-incus-upgrade`, `--replace-trust-key`, `--edge-caddy*`, `--image-fingerprint`, `--relay-port`, `--nexusd-port`) aus der Standardhilfe nehmen oder mit `--help-all` zeigen.
- **Pflicht-Kopplungen sind nicht auf einen Blick sichtbar:** `--allow-host-shell` verlangt `--approval-listen/--approval-origin`; `--approval-origin` verlangt `--login-origin` mit **anderem** Hostnamen; `--panel-port` nur mit `--ingress direct`; `--acme-staging` nur mit direct. Das meldet der Installer erst beim Start einzeln (`install.sh:116-122`). Besser: eine Tabelle „gehört zusammen“ in der Hilfe und alle Verstöße gesammelt melden.
- **Zwei Sprachen im Skript** (Deutsch/Englisch je Zeile, `t()`), im Kopf und in `usage()` doppelte Zeilen. Funktioniert, ist aber doppelt zu pflegen; `--lang` ist ein weiterer Schalter.
- **Platzhalter im Quelltext:** `install.sh` trägt `GH_ORG="PROXCLOUT"`, `GH_REPO="Open-Nexus"` und einen echten `RELEASE_PUBKEY` (Zeilen um 48-58), während der `TODO(release)`-Kommentar und `installation.md` („`GH_ORG`/`GH_REPO` oben in `scripts/install.sh` setzen (TODO im Skript)“, Abschnitt „Veröffentlichen“ Punkt 2) noch von Platzhaltern sprechen. Doku und Skript widersprechen sich; ein Betreiber weiß nicht, ob er etwas ändern muss.

### 3.2 Fehlerausgabe

- Gut: `die()` nennt Option und Beispiel („`--domain <domain>` fehlt (z. B. `--domain example.com`)“), Token-Option wird mit Begründung abgewiesen.
- Schwach: `FEHLER/ERROR:` ist zweisprachig im selben Wort; bei Fehlern in `host-setup.sh` gibt es ein einzelnes `die` pro Fall, aber keine Schlussübersicht „was wurde schon geändert, wie zurück“. Bei Abbruch nach dem Host-Schritt weiß der Betreiber nicht, ob ein zweiter Lauf sicher ist (Doku sagt „idempotent“, das Skript sagt es im Fehlerfall nicht).
- Gut: Gesundheitswarte mit Journal-Hinweis (`install.sh:419`). Das Einmalpasswort wird am Ende gezeigt und im Lauf davor schon einmal (`install-panel.sh:461`); wer nur das Ende liest, hat es, wer das Terminal vorher geleert hat, nicht. Kurzer Hinweis „Passwort verloren? `sudo opennexus …`“ fehlt (gibt es einen Befehl dafür? Im `opennexus`-Befehl nicht dokumentiert).

### 3.3 Die sudo-Image-Freigabe

`sudo opennexus images approve|revoke|list` (`opennexus-befehl.md`). Konzept stark: die Control Plane kann die Liste nur lesen; Bestätigung durch Eintippen der letzten 8 Zeichen des Digests. **Das ist genau die richtige Sicherheitsreibung.** Bedienbar wird sie durch:

- Befehl wird fertig kopierbar angezeigt (gut), aber **ohne Server-Bezug** bei mehreren Knoten (Befehl gilt je Server einmal; die Karte zeigt den Befehl einmalig oberhalb der Serverliste).
- Der Befehl braucht SSH-Zugang und sudo; die Karte sagt nicht, welche Berechtigung gebraucht wird (`approval.help` erwähnt „als Administrator, mit sudo“ nur im Aufklapptext).
- `revoke` hält laufende Dienste erst bei der nächsten Prüfung an (fünf Minuten). Dieses Verhalten ist im Handbuch (`container-dienste-aus-images.md`, Abschnitt Freigabe) beschrieben, aber nicht im Panel dort, wo man widerruft (es gibt dort keinen Widerruf).
- Nach der Freigabe muss man **per Hand zurück ins Panel** und „Erneut prüfen“ drücken. Die Karte könnte alle 10 s von selbst prüfen, solange sie sichtbar und unvollständig ist (analog `usePolling` im Join-Assistenten).

### 3.4 `docs/betrieb/installation.md`

- Aufbau: **Befehl → Optionen → Ablauf → Incus Debian/Zabbly → Kernelmodule → Direktbetrieb → Autostart → Veröffentlichen → Fehlersuche.** Die Datei heißt „Installation mit einem Befehl“, enthält aber nach der ersten Bildschirmseite Details, die nur in Sonderfällen gelten (Zabbly-Opt-in, Migration von Hosts mit Instanzen, `--on-this-host-with-vm-snapshot`, 25 Kernelmodule, LUKS-Rückweg). Das ist Nachschlagewissen, kein Installationsweg.
- Der **Normalfall** (Tunnel, keine Sonderwünsche) ist ein Befehl, braucht aber drei Dinge vorher, die erst im Abschnitt „Direktbetrieb“ oder „Optionen“ stehen: DNS-Eintrag, Cloudflare-Tunnel samt Token, offener Port bei der Anbieter-Firewall. Es fehlt eine kurze Liste „Vorher bereithalten“ (Server Debian 13, 4 GB RAM, Domain, Tunnel-Token oder öffentliche IP, E-Mail-Adresse, Passkey-Gerät).
- **Doppelung:** `docs/handbuch/admin/installation-und-ersteinrichtung.md` (189 Zeilen) beschreibt dasselbe und zusätzlich den Dev-Stack; die Lesenden wissen nicht, welche Seite gilt. Eine Seite als Quelle, die andere verweist.
- Stand-Hinweise sind ehrlich („ein echter Lauf auf einem frischen Server steht aus“), aber stehen als Blocktext vor dem ersten Befehl. Für den Betreiber ist das eine wesentliche Information, besser als **gelbes Kästchen** in einem Satz: „Noch nie auf einem frischen Server ausprobiert. Erst auf einem Wegwerf-Server testen.“
- Fachwörter ohne Erklärung bei erster Nennung: BC-30, BC-39/40/43, R-38, ADR-xxxx, „Echtdaten-Marke“, „zweite Signatur“. Querverweise sind da, aber der Lesefluss bricht.
- Fehlersuche: 5 Zeilen. Es fehlen die häufigen Fälle: Tunnel nicht erreichbar, DNS noch nicht gesetzt (Direktbetrieb), Port 4200 blockiert, kein Passkey-Gerät.

## 4. Barrierefreiheit und i18n (nur klare Befunde)

- **i18n-Vollständigkeit:** de, en, fr, es haben je **13 220 Schlüssel** (Hauptdatei plus Teildateien), kein Schlüssel fehlt in einer Sprache. Sehr gut. Rund 13 bis 17 lange Texte je Sprache sind wortgleich mit Deutsch; vermutlich nur Beispiele/Marken (`ai.provider.type_anthropic`, `*_example`), prüfen: `ai.usage.row_summary` in en und es.
- **Fest eingebaute Texte:** in den Ansichten keine deutschen Literale in Vorlagen gefunden (Stichprobe `placeholder`, `title`, `aria-label`, Textknoten). `ImageFields.vue` setzt `placeholder="'nginx'"` (Beispiel, unkritisch).
- **Anrede uneinheitlich:** 1 447 Texte siezen („Sie, Ihr“), 14 duzen („du, dein“): `storeadmin.import.intro`, `storeadmin.import.note_new`, `services.wizard.stack_note`, `services.stack.members_intro`, `assistant.sugg.global_can`, `sysshell.rule_*`, `sysshell.cell.*`, `storeadmin.approval.verify_digest`. Mischung innerhalb derselben Karte (Freigabe) wirkt unprofessionell. Auf Sie vereinheitlichen. Aufwand S.
- **Begriffe:** „Service“ (222) und „Dienst“ (157) wechseln (`nav.services` = „Services“, Fehlertexte „Dienst“). „Abo“ (250) und „Abonnement“ (249) nebeneinander. „Server“ (482) vs. „Knoten“ (5, nur in der Welt-Ansicht) vs. „Node“ (37, in Entwicklertexten). „Zelle“ (119) ist Plattformjargon und erscheint auch in Kundentexten. „Store“ (Kunde), „Store-Katalog“ (Navigation), „Store verwalten“ (Handbuch), „Katalog“ (`Aus Katalog` im Assistenten): vier Namen für dieselbe Sache. „Sicherheit“ bezeichnet Zentrale und eigene Anmeldung. Empfehlung: Glossar festlegen (Docs: `docs/handbuch/glossar.md` existiert) und einmal per Skript gegen die Texte prüfen.
- **Tastatur und Fokus:** globaler `:focus-visible`-Ring (`styles/base.css:12`), Skip-Link (`AppShell.vue:109`), Tastenkürzel `g <taste>`, `/` für Suche, `prefers-reduced-motion` ist berücksichtigt (`base.css:73`). Gut. Offener Punkt: der Rollen-Editor und die Welt-Ansicht (Netzdiagramm) sind komplex für Tastatur- und Screenreader-Nutzung; die Welt-Ansicht hat eine Textalternative (`world.aria.canvas`).
- **Kontrast:** Skript `scripts/contrast.mjs` im Repo, im UX-Audit vom 2026-11-29 ohne Verstöße geprüft. Nicht neu gemessen. Auffällig bleibt kleiner, grauer Text für Sicherheitshinweise (`.muted.small` für `verify_digest`): wichtige Sicherheitsaussagen nicht als Kleingrau.
- **Live-Regionen:** wichtige Zustände nutzen `role="status"`/`aria-live` (Freigabestatus, Join-Fortschritt). Der Fortschritt der Domain-Zertifikatsausstellung hat keine.
- **Formulare:** Passwort- und MFA-Felder haben `autocomplete` (`username webauthn`, `current-password`, `one-time-code`). Gut. Der Passkey-Knopf in der Anmeldung (`LoginView.vue:107`) hat keine eigene Beschreibung für Screenreader, wann E-Mail nötig ist.

## 5. Die 15 wichtigsten Befunde nach Nutzerwirkung

Aufwand: S = bis 1 Tag, M = 2 bis 5 Tage, L = länger.

| # | Befund | Beleg | Vorschlag | Aufwand |
|---|---|---|---|---|
| 1 | **Kunden-Assistent bietet freie „Docker-Image“-Art**, obwohl nur der Betreiber Images veröffentlichen darf; der Handbuchtext und die Prüfung im Backend decken sich nicht (**[SEC]**, vom Sicherheits-Review klären lassen) | `NewServiceView.vue:48,97`; `ServiceSpec.php:97,121`; `container-dienste-aus-images.md` Kopf | Art für Nicht-Betreiber ausblenden; Backend: `source.type image` für Kunden ablehnen | S |
| 2 | **Server-Beitritt führt ins Leere:** UI verlangt „OpenNexus-Image starten“, Installer hat keinen Beitrittsmodus | `JoinServerWizard.vue` `how_1`; `NodeController.php:116`; `install.sh` ohne `join` | Dieselbe Anleitung wie `installation.md`: `install.sh --join <panel> --token-file …` oder ehrlicher Text „noch nicht verfügbar“ | M |
| 3 | **Kunde sieht Betreiberfehler** `image.not_approved` mit Verweis auf eine Oberfläche, die er nicht hat; Betreiber wird nicht benachrichtigt | `containers.de.json:174` | Kundentext „Der Dienst wartet auf Freigabe durch Ihren Betreiber“; Ereignis an Betreiber | S |
| 4 | **Image-Freigabe: Ablauf nicht geführt** (Server, Befehl, Prüfsumme prüfen, Wiederholen); Karte fragt nicht von selbst nach | `ImageApprovalCard.vue`; `containers.de.json` `approval.*` | Nummerierte Anleitung, Befehl je Server, Auto-Prüfung alle 10 s, Warnung zu Digest sichtbar, nicht Kleingrau | M |
| 5 | **Veröffentlichen trotz offener Freigabe möglich** | `plan.store_publish_image_approval` (nur Text) | Rotes Kästchen „Auf 1 Server noch nicht freigegeben“, ausdrückliche Bestätigung oder Sperre | S |
| 6 | **Selbstregistrierung-Seiten ohne Funktion** (501), öffentlich erreichbar **[SEC]** | `router.ts:135-137`; `feature-status.md` (4× 501) | Routen und Menü entfernen, bis fertig | S |
| 7 | **Erstzugang des Betreibers:** kein Zwang zu Passwortwechsel/Passkey, nur ein Terminalhinweis **[SEC]** | `install.sh` Abschnitt 10; kein `mustChange*` im Code | Nach erster Anmeldung Pflichtassistent „Passkey registrieren“, Einmalpasswort sofort entwerten | M |
| 8 | **Anmeldung: Passkey-Weg unklar,** zwei Rollen (Ersatz und Zweitfaktor) ohne Erklärung | `LoginView.vue:107,116-131` | Satz „Mit Passkey ohne Passwort“, Passkey als Standard, wenn einer vorhanden | S |
| 9 | **Rolleneditor und System-Terminal** sind zu mächtige Werkzeuge für ein „wenige Funktionen“-Produkt **[SEC]** | `TeamRolesView.vue`; `SystemShellView.vue`; `sysshell.disabled_notice` | Drei feste Rollen; System-Terminal nur per SSH/CLI, Panel-Variante entfernen | M-L |
| 10 | **Domain: Zertifikat und DNS-Fehler ohne Rückmeldung** (Grund, Wartezeit, Nachladen) | `DomainWizard.vue` (`verify_failed`, Zertifikat-Plakette) | Konkreter Befund je Eintrag, Zertifikatsstatus beobachten, „Fortsetzen“ in der Liste | M |
| 11 | **Navigation für Betreiber: 25 Einträge (7 + 18),** Duplikate (Monitoring und Auslastung, sieben Übersichten unter Betrieb) | `nav.ts`; `router.ts:80-81` | Zusammenlegen auf 3 Betriebsseiten (Zustand, Server, Protokoll); Rest als Reiter | M |
| 12 | **Begriffschaos:** Service/Dienst, Abo/Abonnement, Store/Store-Katalog/Katalog, Server/Knoten/Node, Zelle in Kundentexten | i18n (Zählungen in Abschnitt 4) | Glossar festlegen, Skriptprüfung, Texte vereinheitlichen | M |
| 13 | **`host-setup.sh` mit über 30 Optionen,** Pflicht-Kopplungen verstreut | `host-setup.sh` Hilfe, Zeilen um 105-185 | Hilfe in Gruppen, Notfall-/Dev-Optionen aus Standardhilfe, Kopplungen gesammelt melden | S-M |
| 14 | **`installation.md` mischt Normalfall und Sonderwissen;** Doppelung mit Handbuchseite; Skript und Doku widersprechen sich bei Platzhaltern | `installation.md` (Abschnitte); `install.sh` `GH_ORG`; `installation-und-ersteinrichtung.md` | Kurzfassung „Vorher bereithalten + 1 Befehl“, Rest in Anhang `installation-erweitert.md`, Doppelung entfernen | M |
| 15 | **Anrede-Mix Du/Sie** und zu viel Erklärtext in Karten (Sicherheitszentrale, Store, Freigabe) | 14 duzende Texte; `security.intro_what`; `docs/ux/audit-2026-11.md` Befund 8 | Auf Sie vereinheitlichen; Erklärblöcke einklappbar, Standard zu | S |

## 6. Entfernungskandidaten und Betreiberentscheidungen

**Entfernungskandidaten (kurz):**

1. Öffentliche Selbstregistrierung (Routen, Ansichten, Texte) bis zur Umsetzung.
2. Art „Docker-Image“ im Kunden-Assistenten.
3. System-Terminal im Panel (Notfall = SSH).
4. Freie Rollen mit Fähigkeitsmatrix (feste Rollen genügen).
5. Welt-Übersicht (oder ganz nach „Mehr“; Demo-Daten sind nur im Entwicklungsbetrieb).
6. Zusammenführen: Monitoring und Auslastung; sieben Betriebsübersichten in eine Seite.
7. Hinter „Erweitert/Betreiber“: Automatisierungen, KI, Integrationen, Sammelaktionen, WordPress-Sonderansicht, Store-Reiter Skripte/Rechte/Preise/Testlauf, Knotenrollen build/ai/db, Backup-Art-Filter.

**Entscheidungen, die der Betreiber treffen muss:**

1. Soll das Produkt **Einzelbetrieb** (ein Betreiber, wenige Projekte) als Normalfall behandeln und die Vermietung (Kunden, Abos, Pläne, Abrechnung, Selbstregistrierung) vollständig hinter einen Schalter stellen? Das bestimmt, wie viel der Navigation verschwindet.
2. **Kunden-Images:** Ausschließlich Betreibervorlagen (Handbuch) oder auch freie Images für Kunden? Wenn ersteres: Art ausblenden (Befund 1).
3. **System-Terminal:** Im Panel behalten (mit drei Schaltern) oder nur CLI/SSH?
4. **Rollenmodell:** Drei feste Rollen oder freie Rollen?
5. **Automatisierungen, KI und Integrationen:** Teil des Kernprodukts, optional zuschaltbar oder aus dem ersten Release streichen?
6. **Automatischer Wiederherstellungstest** von Sicherungen (z. B. wöchentlich) als Standard, statt manuell?
7. **Beitrittsweg für weitere Server** (`install.sh --join` vs. künftiges OS-Image): welcher Weg wird in UI und Doku genannt?
8. **Image-Freigabe:** Reicht der Terminalbefehl mit 8-Zeichen-Bestätigung, oder soll sie zusätzlich in der Freigabeseite (zweite Signatur) möglich sein? Bedienung und Sicherheit gegeneinander abwägen.
9. **Erstzugang:** Pflicht zu Passkey/zweitem Faktor beim ersten Login des Betreibers (Sicherheit gegen Reibung).
10. **Begriffe festlegen:** Service oder Dienst; Abo oder Abonnement; Store oder Katalog (ein Wort je Konzept).

## 7. Was gut ist (nicht anfassen)

Disabled-Gründe unter Formularen (`project-create-blocker`), Auftragsfortschritt im Dialog, Zeitleiste der Sicherungen mit „noch nicht geprüft“, Kopierfelder für DNS-Werte, Join-Assistent mit Live-Fortschritt, ehrliche Zustandsanzeigen (`unreachable`, `insecure`), Skip-Link und Fokusring, vollständige Übersetzungen, Token nie auf der Kommandozeile, Trockenlauf in beiden Skripten, `opennexus status`.
