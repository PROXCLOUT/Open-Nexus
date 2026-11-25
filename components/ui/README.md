# Komponente: UI

**Ein Panel, rollenbasiert.** Kunden → Abonnements → Services/Domains, dazu Automatisierungen, KI und Betrieb ([ADR-0007](../../docs/decisions/adr-0007-panel-structure.md)). Es gibt keine getrennten Sichten mehr (Studio/Workbench/Operator sind Rollen-Modi desselben Panels).

Vue 3 + TypeScript (strict) + Vite. Kein UI-Framework, kein Tailwind, keine Diagrammbibliothek. Icons: [Lucide](https://lucide.dev) (`lucide-vue-next`, je Icon importiert). Das Design-System sind Custom Properties in `src/styles/tokens.css` plus kleine Komponenten.

## Regeln

- Die UI ruft **ausschließlich** die API aus [`contracts/openapi.yaml`](../../contracts/openapi.yaml) auf (`npm run gen:api` erzeugt `src/api/schema.d.ts`; typisierter Client `openapi-fetch`). Es gibt keine erfundenen Endpunkte.
- Alle Texte über Schlüssel (`t('bereich.ding')`); keine festen Sätze in Templates. Das prüft ein Test.
- Zerstörende und weitreichende Aktionen laufen über **Plan → Bestätigen** (`PlanConfirm`). Nur wo die API keinen Plan kennt (Mitglied entfernen, Schlüssel widerrufen, Webhook löschen, …), steht ein einfacher `ConfirmDialog`.
- Logs, KI-Antworten und Belege sind **Daten**: sie werden nur als Text gerendert (`CodeBlock`, `EvidenceList`, Mustache). `v-html` ist verboten (Test).
- Geheimnisse (Umgebungsvariablen, API-Schlüssel, Anbieter-Schlüssel) sind write-only; einmalig gezeigte Werte erscheinen im `SecretDialog`.
- Fehler: `t(problem.code, problem.params)`, Rückfall auf `problem.title`.

## Struktur

```
src/
  api/          client.ts (Token, Middleware, rawCall für Assistenten-Vorschläge), types.ts,
                lists.ts (Fan-out über Abonnements, siehe „API-Lücken“), schema.d.ts (generiert)
  composables/  useApi (unwrap, useLoad, errorMessage), useAuth (me, Fähigkeiten, Kunden-Modus),
                useTable (Seiten/Sortierung/Suche/Filter), usePlanConfirm, useDialogs (Plan-/Geheimnis-Dialog),
                useJobAction, usePolling, usePrefs (Theme, Seitenleiste, einfache Ansicht), useShortcuts,
                useTabQuery (?tab=), useCrumbs, useNotifications, useToasts
  components/
    ui/         Design-System-Bausteine (siehe unten)
    domain/     ListView, PageHeader, LoadState, MembersPanel, WebhookManager, LocationBadge, EvidenceList, PlanSteps
    layout/     AppShell, SidebarNav (GlobalNav, ContextNav, NavLink), NotificationBell, UserMenu, CommandPalette, AssistantPanel
  views/        OverviewView · customers/ · subscriptions/ · services/ (+ kinds/) · domains/ · backups/ ·
                automations/ · ai/ · system/ (Pläne, Server, Updates, Protokoll) · help/ · settings/ · LoginView
  i18n/         de.json (Quelle), en.json, fr.json, es.json (flach: "bereich.ding": "Text") plus parts/; je Sprache ein eigener Chunk (bundle.<sprache>.ts), nur die aktive Sprache wird vor dem Start geladen, Englisch bei fehlenden Schlüsseln
  nav.ts        Navigationstabelle mit Fähigkeiten, Kurzbefehlen und Ebene (Haupt, Mehr, Fuß)
  navContext.ts Kontextkonfiguration je Objekttyp (Bereiche, Zurück-Ziel)
  router.ts     Routen, Fähigkeitsprüfung je Route (meta.capabilities)
  styles/       tokens.css (Design-Tokens), base.css (Elemente, Hilfsklassen)
  tests/        i18n, Navigation, Tabelle/Sortierung/Seiten, PlanConfirm, Komponenten (SSR)
```

## Seitenleiste: global und im Objekt

Die Seitenleiste ist eine Funktion der Route (`SidebarNav`):

- **Global** (kein Objekt): kurze Hauptliste (`tier: 'main'` in `nav.ts`, höchstens `MAIN_LIMIT` = 7 je Rolle; Betreiber 7, Kunde 6), darunter „Mehr“ mit den selten genutzten Bereichen (öffnet sich selbst, wenn die aktuelle Seite dort liegt; Zähler wandern auf „Mehr“). Im Fuß: Hilfe und Dokumentation (`/docs`, nur Betreiber und Entwickler, nicht in der einfachen Ansicht).
- **Im Objekt** (Kunde, Abonnement, Projekt, Umgebung, Service): Routen tragen `meta.context` und `:id`/`:section?` (z. B. `projects/:id/:section?`). Die Seitenleiste zeigt oben **„← Zurück zu <Eltern>“** (Hierarchie Kunde → Abonnement → Projekt → Umgebung/Service; ohne bekannten oder erreichbaren Elternteil: die Liste), darunter Objektname und Status und die Bereiche des Objekts mit Zählern und Statuspunkten. **Eine Konfiguration je Objekttyp** in `src/navContext.ts` (Bereiche, Fähigkeiten, nur-erweitert); die Beschriftungen sind die früheren Tab-Texte (`projects.tab.*` usw.). Detailansichten melden Name, Status, Elternteil und Zähler über `useObjectContext`. `?tab=` bleibt als Altlink gültig und hat Vorrang vor dem Pfadabschnitt.
- **Mobil:** dasselbe Schubfach, die „Zurück“-Schaltfläche ist groß; unter 900 px steht sie auch oberhalb der Seite statt der Brotkrumen, die Kopfleiste nennt den aktuellen Ort. Desktop behält die Brotkrumen.
- Tastatur und Screenreader: echte Links, `aria-current`, benannte Navigation je Ebene, Ansage beim Wechsel; der Wechsel wird weich animiert und bei `prefers-reduced-motion` nicht.

Hinweis zum Design: Dunkel ist Voreinstellung (`nexus.theme`), das helle Thema bleibt flach. Alles läuft über Tokens (`styles/tokens.css`: `--glass`, `--glow`, `--hl`, `--bg-texture`, `--mono-accent`).

## Navigation je Rolle

Die Seitenleiste wird aus der **Vereinigung** der Fähigkeiten von `GET /me` und aller `memberships[].capabilities` abgeleitet (`utils/caps.ts`, `effectiveCapabilities`); so können auch Kunden und Entwickler navigieren (Plattform-Fähigkeiten allein reichen nicht). Sie wird aus den **Fähigkeiten** (`src/nav.ts`), nie aus Rollennamen. Verbindlich ist die Tabelle in ADR-0007.

| Bereich (Gruppe) | Fähigkeit (eine genügt) | Betreiber | Inhaber/Admin | Entwickler | Redakteur | Nur lesen | Kurzbefehl |
|---|---|---|---|---|---|---|---|
| Übersicht (Hosting) | `authenticated` | ✓ | ✓ | ✓ | ✓ | ✓ | `g o` |
| Kunden | `customer.create` | ✓ | – | – | – | – | `g c` |
| Abonnements | `subscription.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g a` |
| Services | `service.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g s` |
| Domains | `domain.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g d` |
| Sicherungen | `backup.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g b` |
| Automatisierungen (Automatisierung & KI) | `automation.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g w` |
| KI | `ai.use` / `ai.manage` | ✓ | ✓ | ✓ | ✓ (nur Assistent) | – | `g k` |
| Servicepläne (System) | `serviceplan.manage` | ✓ | – | – | – | – | `g p` |
| Server | `node.manage` | ✓ | – | – | – | – | `g v` |
| Updates & Wartung | `system.update` | ✓ | – | – | – | – | `g u` |
| Protokoll | `system.read` | ✓ | – | – | – | – | `g l` |
| Projekte (Hosting) | `project.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g j` |
| Store (Hosting) | `extension.read` / `extension.manage` | ✓ | ✓ | ✓ | – | – | `g t` |
| Store verwalten (System, ADR-0018) | `store.manage` | ✓ | – | – | – | – | `g x` |
| Software-Updates (Hosting) | `software.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g f` |
| Sicherheit (System) | immer (Betreiber: Sicherheitszentrale, sonst eigene Konto-Sicherheit) | ✓ | ✓ | ✓ | ✓ | ✓ | `g y` |
| Abrechnung (System) | `billing.read` | ✓ | ✓ (Inhaber) | – | – | – | `g r` |
| Einstellungen (System) | `settings.read` | ✓ | – | – | – | – | `g i` |
| Hilfe | `help.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g h` |

Die Tabelle wird per Unit-Test (`src/tests/nav.test.ts`) gegen die Fähigkeiten-Matrix aus `docs/architecture/control-plane.md` geprüft.

### Kunden-Modus („Einfach oben, Erweitert aufklappbar“)

Die „Einfache Ansicht“ ist **standardmäßig an** für Personen, deren Mitgliedschaften nur Kunden-/Abonnement-Rollen `owner`, `admin`, `editor`, `readonly` sind (`simpleByDefault`), solange sie nichts anderes gewählt haben (`usePrefs`: `simplePref` = null bedeutet „Rollenstandard“). `useAuth().simple` ist wahr, wenn jemand keine technischen Fähigkeiten hat (`service.env.read` fehlt, also Redakteur/Nur lesen) **oder** die „Einfache Ansicht“ im Benutzermenü gewählt hat. Dann gelten:

- einfache Texte: Schlüssel `<schlüssel>.simple` (z. B. `services.empty.simple`);
- keine Fachreiter (Deployments, Logs, Umgebung) am Service; Datenbank-Details nur für Technische;
- Sätze statt Fachwörter in der Übersicht („Ihre Website ist online.“).

## Tastatur

`Strg/Cmd+K` Befehlspalette (Suche über `GET /search` plus Aktionen) · `g` dann Buchstabe: Navigation (siehe Tabelle; nur zu sichtbaren Bereichen) · `Esc` schließt Dialoge und Seitenpanel · Tab/Pfeile in Tabs und Palette. Fokus ist immer sichtbar; Ziele sind ≥ 44 px; `prefers-reduced-motion` wird beachtet.

## Design-Tokens (`src/styles/tokens.css`)

| Gruppe | Tokens |
|---|---|
| Flächen/Text | `--bg`, `--surface`, `--surface-2/-3`, `--border`, `--border-strong`, `--text`, `--text-2`, `--text-3` |
| Akzent (einer) | `--accent` (Text/Links), `--accent-fill` (Flächen), `--on-accent`, `--accent-soft` |
| Status | `--ok`, `--warn`, `--danger`, `--info` (immer mit Icon und Text, nie Farbe allein) |
| Datenvisualisierung | `--series-1…3`, `--viz-track`, `--viz-ok/-warn/-danger`, `--viz-grid` (validierte Palette, siehe Skill „dataviz“) |
| Abstände/Form | `--sp-1…7` (4-px-Raster), `--radius-s/-radius/-radius-l`, `--touch` (44 px), `--control-h`, `--row-h` (Tabellenzeile; `data-density="compact"` am `<html>` setzt 2,5 rem), `--page-w` |
| Schrift | `--font` (Systemschrift), `--mono`, `--fs-xs/-fs-s/-fs/-fs-l/-fs-xl`; Kennzahlen und Tabellen mit tabellarischen Ziffern |
| Tiefe/Bewegung | `--shadow-1`, `--shadow-2`, `--scrim`, `--ease` (kurze Übergänge; `prefers-reduced-motion` schaltet sie ab) |

Die Neutralen sind bewusst **kühl** (Schiefer mit leichtem Blaustich), der eine Akzent ist ein ruhiges Blau aus derselben Familie. Alle Text- und Statusfarben erreichen in Hell und Dunkel mindestens AA (Text ≥ 4,5:1, Steuerrahmen `--border-strong` ≥ 3:1). Hell ist die Basis; Dunkel ist **gewählt** (eigene Stufen, nicht invertiert) und folgt `prefers-color-scheme`. `data-theme="light|dark"` am `<html>` (Benutzermenü → Darstellung) überschreibt das System in beide Richtungen. Kontraste: AA für Text; Diagrammfarben sind nie die einzige Information (Legende, Beschriftung, Tabellenansicht).

## Komponenten

| Komponente | Zweck |
|---|---|
| `Button`, `IconButton` | Aktionen; Varianten primary/secondary/ghost/danger, `busy`, `to` für Links |
| `Badge`, `StatusBadge` | Status mit Icon + Text; ein Vokabular (`status.<art>.<wert>`, Rückfall `status.common.<wert>`) |
| `Card`, `PageHeader`, `EmptyState`, `Skeleton`, `LoadState` | Gerüst, leere Zustände (eine Hauptaktion), Laden/Fehler mit Wiederholen, ohne Layoutsprung |
| `DataTable`, `Pagination`, `ListView` | Tabelle (sortierbare Köpfe, `aria-sort`, haftender Kopf), Seitenwahl, komplette Liste mit Suche/Filter/Leerzustand (`useTable`) |
| `Tabs` (+ `useTabQuery`) | Reiter per Pfeiltasten, verlinkbar über `?tab=`, optionale Zähler (`badge`) |
| `Dialog`, `Drawer`, `FormDialog`, `ConfirmDialog`, `SecretDialog` | Native `<dialog>` (Fokusfalle, Esc), Formulare, einfache Bestätigung, Einmal-Geheimnis |
| `TextField`, `SelectField`, `Switch`, `Field`, `JsonField` | Formularfelder mit Label, Fehler und Erklärungen (`aria-describedby`): `hint` (kurz, immer sichtbar), `help` (längere Erklärung hinter dem Knopf „Was ist das?“, echter Button mit `aria-expanded`, kein Hover-Tooltip), `example` („Beispiel: …“) |
| `StepIntro`, `HowItWorks`, `HelpDisclosure` | „Was passiert hier / danach?“ am Anfang von Assistenten und Formularen; Schrittdiagramm (Symbole, Verbindungen, Zustand `done/current/todo/failed`, waagerecht, auf schmalen Bildschirmen senkrecht, mit Textalternative) – dasselbe Muster für Server verbinden, Deployment-Pipeline und Planschritte |
| `ToastHost` (+ `useToasts`) | Meldungen (`role=status/alert`) |
| `Meter`, `StatTile`, `Sparkline`, `UsageBars` | Auslastung (ab 75 % Warnung, ab 90 % Gefahr), Kennzahl, Verlauf, gestapelte Balken mit Legende, Tooltip und Tabellenansicht |
| `CopyField`, `CodeBlock` | Kopierbare Werte, reiner Text in Monospace |
| `EntityPicker` (`kind`: customer, subscription, project, environment) | Eine Auswahl für Kunde, Abonnement, Projekt und Umgebung: lädt ihre Optionen, bietet als letzte Option „+ Neu …“ an (nur mit der Fähigkeit zum Anlegen, Kunden nur für Betreiber), öffnet den passenden Anlegen-Dialog darüber (Teleport, verschachtelbar; Aufträge zeigen `JobProgress`) und wählt danach das neue Objekt aus, ohne andere Eingaben zu verlieren. `createWith` ersetzt den Dialog (muss `created(id)` oder `saved({id})` melden). Logik in `useEntityPicker`, Zuordnung in `entityKinds.ts`; `EnvironmentPicker` besteht aus zwei `EntityPicker`. |
| `PlanConfirm` (+ `PlanSteps`), `JobProgress` | Plan als Zeitleiste mit Symbolen (Sicherung zuerst → Aktion → Ergebnis, zerstörende Schritte rot abgesetzt) → bestätigen → Auftrag mit `aria-live`-Fortschritt; Logik in `usePlanConfirm` |
| `CommandPalette`, `Breadcrumbs`, `AssistantPanel`, `NotificationBell`, `UserMenu`, `SidebarNav`, `AppShell` | Rahmen: einklappbare Seitenleiste (Drawer < 900 px), Palette, Benachrichtigungen, Assistent (rechts, Drawer < 1180 px) |
| `LocationBadge`, `EvidenceList`, `MembersPanel`, `WebhookManager`, `PlanSteps` | Fachbausteine (KI „lokal/extern“, Belege, Team, Webhooks, Planschritte) |

## Layout-Muster (Betreiber/Entwickler)

- **Rahmen:** Seitenleiste mit Gruppen, aktivem Zustand und Zählern (offene Hilfeanfragen, wartende Freigaben; `useNavCounts`, 60 s Polling von `GET /overview`), einklappbar auf Symbole mit Tooltip; Topbar mit auffälliger Suche (`Strg/Cmd+K`); Seitenbreite `--page-w`.
- **Seitenkopf:** `PageHeader` mit Titel, Status (`#status`), Hauptaktion und Nebenaktionen; darunter optional eine **Faktenzeile** (`<dl class="facts">` im Slot `#meta`). Auf breiten Bildschirmen zweispaltig mit `.layout-side` (Hauptspalte + 20 rem Seitenfakten).
- **Tabellen:** haftender Kopf, Zeilen-Hover, Dichte **bequem/kompakt** (Umschalter in jeder `ListView`, pro Benutzer im Browser gespeichert: `usePrefs().density`), Schnellaktionen mit `.hover-actions` (bei Hover/Fokus sichtbar, auf Touch immer).
- **Übersicht (Betreiber):** zuerst „Handlungsbedarf“ (Hinweise, wartende Freigaben, offene Hilfeanfragen, verfügbares Update – nach Schwere sortiert), dann Bestand, Server-Kapazität (Meter) und Zeitleiste der letzten Aufträge.
- **Automatisierungen:** Editor als **Knoten-Diagramm** (`AutomationCanvas.vue`, `graph.ts` mit Auto-Layout von oben nach unten; Bedingungen verzweigen in „ja“/„nein“; Verschieben per Ziehen, Zoomen mit Strg+Mausrad/Pinch/Tasten, „Alles anzeigen“; „+“ auf Verbindungen fügt Schritte ein; Klick öffnet das Seitenpanel mit dem Schrittformular). Tastatur: Tab durch die Knoten, Pfeile folgen den Verbindungen, Enter öffnet, Entf entfernt (mit Bestätigung). Die **Listenansicht** ist die Textalternative. Läufe werden im selben Diagramm abgespielt (Knoten nach Ergebnis eingefärbt, Dauer, Klick springt zu Ein-/Ausgabe). Die Knotenpositionen sind Auto-Layout und werden nicht gespeichert (das Schema kennt kein `layout`-Feld). Pan/Zoom steckt wiederverwendbar in `composables/usePanZoom.ts`.
- **Abonnement und Limits:** Abonnement-Detail mit Einordnung (Kunde → Abonnement → Services/Domains, jeder Knoten navigiert) und Limit-Obergrenzen (Verbrauch als Balken, Plan-Obergrenze als Strich, eigenes Limit als Raute, mit Legende und Zahlen).
- **Bildschirmfotos:** `node scripts/screens.mjs <Ordner> [Präfix]` (Dev-Server auf :5181, API :8080) erzeugt Ansichten hell/dunkel, 1440×900 und 390×844 (`ONLY=overview,servers` schränkt ein).

## Seiten und Muster

Reiter am Abonnement sind datengetrieben (`TABS` in `SubscriptionView.vue`); Breadcrumbs entstehen aus `route.meta`.

Listen: Suche, Filter, sortierbare Spalten, Statusbadges, Schnellaktionen, Seiten über `{items,total,page,perPage}`. Details: Kopf mit Status + Hauptaktion, darunter Reiter.

Übersicht · Kunden (Übersicht · Abonnements · Benutzer · KI-Zuweisung · Notizen) · Abonnements (Übersicht mit Limit-Messern · Services · Domains · Sicherungen · Team · KI · Einstellungen) · Services (Assistent „Neuer Service“: Website, App aus Git, Docker-Image, Datenbank, Katalog; Reiter Übersicht · Deployments · Logs mit „Logs einschätzen“ · Umgebung · Domains · Einstellungen) · Domains (Assistent mit DNS-Einträgen) · Sicherungen (Zeitleiste, Wiederherstellen mit Plan, Restore-Test) · Automatisierungen (Liste, Freigaben, Vorlagen; Editor mit Auslöser und senkrechter Schrittliste, Testlauf als Plan, Läufe mit Eingabe/Ausgabe je Schritt) · KI (Betreiber: Anbieter, Modelle, Zuweisungen, Verbrauch; Kunde: Modelle mit lokal/extern-Kennzeichen, Einwilligung, Schlüssel, Kontingent) · Servicepläne · Server (Knoten, Zellen, Verbindungs-Token, „Server verbinden“) · Updates & Wartung · Protokoll · Hilfe · Benachrichtigungen.

**Datenbank im Browser:** auf der Seite einer Datenbank (Reiter Übersicht) und als Kurzaktion in der Service-Liste: „In phpMyAdmin öffnen“ (MariaDB/MySQL) bzw. „In Adminer öffnen“ (PostgreSQL), Schalter „Nur lesen“, Erneute Bestätigung über den üblichen Dialog, Anzeige „Sitzung aktiv bis …“ mit „Beenden“ (`DatabaseAdminPanel`, `useDbAdmin`, Logik in `utils/dbadmin.ts`). Die Adresse `/dbadmin/<token>/` wird nur geöffnet, wenn sie dem festen Muster entspricht; im Vite-Dev-Server wird `/dbadmin` zur Control Plane geleitet (Hinweisseite statt Werkzeug).

Der **Assistent** ist ein Seitenpanel in jeder Seite (Symbol oben rechts, Palette). Er sendet den Seitenkontext (`route.meta.context` + `:id`) an `POST /assistant/ask`, zeigt Antwort, Belege (Monospace, Zeitstempel) und Modell-Badge. Vorschläge (`plan.call`) laufen über `PlanConfirm` und werden erst nach Bestätigung mit den Rechten der Person aufgerufen.

## Kundenansicht

Im Kunden-Modus (`useAuth().simple`, kein Betreiber) ersetzen Seiten aus `src/components/customer/` die technischen Ansichten. Der Wechsel passiert in kleinen `*Route.vue`-Wrappern, die der Router lädt (`HomeView`, `ServicesRoute`, `NewServiceRoute`, `DomainsRoute`, `SubscriptionsRoute`, `BackupsRoute`, `HelpRoute`); die technische Ansicht bleibt unverändert.

Muster:

- **Sätze statt Fachwörter.** Zustände sind ganze Sätze („Ihre Website ist online.“) in einer `StateCard` mit Symbol, Ton (nie Farbe allein) und **genau einer** Hauptaktion. Kundentexte liegen unter `cust.*`.
- **Übersicht:** Begrüßung, ein Satz („Alles in Ordnung.“ oder was zuerst zu tun ist), die Karte „Ihr Hosting auf einen Blick“ (`HostingMap`: Website, Domain, Sicherung, Schutz, jeweils anklickbar), Zustandskarten nach Dringlichkeit, Schnellaktionen, einfache Messer (`Meter`) mit klaren Beschriftungen („3 von 10 GB belegt“).
- **Geführte Abläufe** (`WizardShell`): Fortschritt, Überschrift mit Fokus bei jedem Schritt, `aria-live`-Ansage, Zurück/Weiter, auf dem Handy eine untere Aktionsleiste mit Safe-Area. Jeder Schritt hat eine `StepIntro` („Was passiert hier? / Danach:“). Erfolgsseiten sagen, was als Nächstes passiert.
- **Erklärungen an jedem Feld:** `hint` (immer sichtbar), `help` (längerer Text hinter einem echten Knopf „Was ist das?“), `example` („Beispiel: …“) an `Field`, `TextField` und `SelectField`.
- **Live-Visualisierungen:** `ProgressMap` (Stationen leuchten auf, wenn der echte Status fortschreitet: Weg der Domain bis online, „Was passiert jetzt?“ nach dem Anlegen), `SitePreview` (Vorschau beim Tippen), `TimeTravel` (Zeitleiste der Sicherungen, „Das bleibt / Das geht verloren“, Schritte aus dem Plan der API), `DataFlow` (KI: „Bleibt auf diesem Server“ gegen „Daten gehen an <Anbieter>“ im Einwilligungsdialog). Alles ist SVG/CSS mit Textalternative und beachtet `prefers-reduced-motion`.
- **Leere Zustände** (`FriendlyEmpty`): Symbolgruppe, ein Satz, eine Aktion.
- **Mobil zuerst:** 390 px ist ein vollwertiges Layout; Karten statt Tabellen, Ziele mindestens 44 px.
- **Domain verbinden:** Anleitung ohne Anbieternamen (DNS-Bereich, Art/Name/Wert mit Kopierknöpfen, TXT/CNAME/A in Alltagssprache, „Mein Anbieter sieht anders aus“).
- **KI:** `ModelCard` nennt den Standort als Satz; Einmalschlüssel erscheinen im `SecretDialog` mit der Anweisung „jetzt kopieren“.

Bildschirmfotos: `scripts/screens-customer.mjs` und `scripts/screens-customer-flows.mjs` (Playwright; Umgebungsvariablen `PW`, `OUT`). Die Entwicklungs-API liefert für Nicht-Betreiber noch keine Fähigkeiten, die Skripte simulieren die Inhaber-Rolle.

## API-Lücken (gegenüber dem Panel-Konzept)

- Keine globalen Sammlungen für **Services**, **Sicherungen** und **Hilfeanfragen der Kunden**: die UI fächert über `GET /subscriptions` auf und sucht/sortiert/blättert clientseitig (`src/api/lists.ts`). Gewünscht: `GET /services`, `GET /backups`, `GET /help-requests`.
- `GET /services/{id}/logs` hat keinen `since`-Parameter: „Live mitlesen“ lädt die letzten Zeilen alle 3 s neu.
- `AiModelRef` enthält keine `providerId`: Kunden können `POST …/ai/consent` (verlangt `providerIds`) nur mit der ID senden, wenn sie von der API mitgeliefert wird; Betreiber lösen sie über `GET /system/ai/providers` auf.
- Domains lassen sich nicht nach Service filtern (`serviceId`): Der Reiter „Domains“ am Service filtert clientseitig.
- Katalog-Texte (`catalog.<id>.*`) und Vorlagen (`automation.template.<id>.*`) hängen von den IDs der API ab; unbekannte IDs fallen auf `name`/`definition.name` zurück.
- Das Format von `POST /automations/{id}/webhook/rotate-secret` ist nicht beschrieben (Antwort `object`); die UI zeigt alle String-Felder einmalig an.
- `DELETE`-Aktionen ohne Plan (Mitglied, Schlüssel, Webhook, Zuweisung, Automatisierung) nutzen einen einfachen Bestätigungsdialog.

## Eine Seite hinzufügen

1. Operation in `contracts/openapi.yaml` ergänzen, `npm run gen:api`.
2. View unter `src/views/<bereich>/` anlegen; Listen mit `useTable` + `ListView`, Details mit `LoadState` + `Tabs`.
3. Route in `src/router.ts` eintragen (`meta.title`, `meta.capabilities`, bei Details `detail: true` und `useCrumbTitle(name)`, für den Assistenten `context: 'service' | 'subscription'`).
4. Erscheint der Bereich in der Seitenleiste, Eintrag in `src/nav.ts` (Fähigkeit, Icon, Kurzbefehl) und Zeile in `nav.test.ts`.
5. Texte in alle vier Dateien unter `src/i18n/` (flache Schlüssel; für Kunden einfache Varianten `….simple`).

## Eine Sprache hinzufügen

1. `src/i18n/<code>.json` aus `de.json` kopieren und übersetzen (gleiche Schlüssel, gleiche `{Parameter}`; keine Zeichen `|` und `@`, die vue-i18n als Syntax liest).
2. In `src/i18n/index.ts` importieren und in `messages`, `LOCALES` und die Formatlisten eintragen; Typ `Locale` ergibt sich aus der API (`Locale`-Schema, nur freigegebene Codes).
3. `npm test` prüft gleiche Schlüssel und Parameter, fehlende Schlüssel im Code und rohe Texte in Templates.

## Editor (Monaco)

Alle Codefelder (Dateimanager-Reiter, Skript-Reiter im Store-Admin) nutzen **eine** Komponente: `src/components/editor/CodeEditor.vue`, ein Wrapper um den [Monaco Editor](https://github.com/microsoft/monaco-editor) (die VS-Code-Engine, MIT).

- **Props/Events:** `v-model`, `file-name` (Sprache wird aus Name/Endung erkannt, `languages.ts`) oder `language` (fest, z. B. `shell` im Store), `readonly`, `doc-key` (wechselt beim Laden einer anderen Datei), Ereignis `save` bei Strg/Cmd+S (nur wenn nicht schreibgeschützt). Dirty-Zustand und Konfliktlogik liegen wie bisher im Aufrufer (`FileEditorPane`).
- **Sprachen:** PHP, MySQL, HTML (auch Twig, Vue), CSS, SCSS (auch Sass), Less, JavaScript/JSX, TypeScript/TSX, JSON, Markdown, YAML, XML/SVG, Shell, INI (auch `.env`, `.htaccess`, nginx-`conf`, TOML), Dockerfile, Python, Go, Rust, Java, C, C++, C#, Ruby, Perl, Lua, GraphQL; Caddyfile und Unbekanntes als Text. Auswahl in der Statusleiste umstellbar.
- **IntelliSense/Formatieren:** JS/TS, CSS/SCSS/Less, HTML und JSON mit Monacos eingebauten Sprachdiensten (eigene Web Worker); „Dokument formatieren“ für diese Sprachen (Schaltfläche und Befehlspalette F1). PHP, MySQL und Shell haben Hervorhebung, aber keine Sprachdienste.
- **Bedienung:** Suchen/Ersetzen (Strg+F, Strg+H), Mehrfachcursor (Alt+Klick, Strg+Alt+Pfeil), Falten, Befehlspalette (F1), Minimap und Zeilenumbruch schaltbar. Statusleiste: Zeile/Spalte, Auswahl, Sprache, Zeilenende (LF/CRLF umstellbar), Kodierung (immer UTF-8).
- **Theme:** `monacoSetup.ts` definiert das Theme `nexus` aus den CSS-Tokens (`--surface`, `--text`, `--accent`, `--ok`, `--warn`, ...) und folgt Hell/Dunkel (`data-theme` und Systemeinstellung). Monacos eigene Texte erscheinen in der Panelsprache (de/fr/es; `monaco-editor/nls/lang`), sonst Englisch.
- **Selbst gehostet:** kein CDN, kein Netzwerkzugriff zur Laufzeit, kein `eval`. Die Worker werden von Vite gebündelt (`?worker`, Modul-Worker, `worker.format: 'es'`) und kommen von derselben Herkunft: `worker-src 'self'`; Monaco setzt Inline-Styles (`style-src 'unsafe-inline'`).
- **Größe:** Editor, Sprachen und Worker sind lazy (`loader.ts` lädt `monacoSetup.ts` erst beim Öffnen eines Editors); die Hauptdatei bleibt unverändert. Importiert werden nur die gebrauchten Editor-Funktionen und Sprachen (nicht `editor.main` mit rund 80 Sprachen); jede Sprache ist ein eigener kleiner Chunk, der TypeScript-Worker (groß) lädt nur bei JS/TS. Neue Sprache: Eintrag in `languages.ts` (`LANGUAGES`, `BY_EXT`) und `import 'monaco-editor/languages/definitions/<id>/register.js'` in `monacoSetup.ts`.
- **Tests:** `src/tests/editor.test.ts` (Spracherkennung, Speichern-Kürzel, schreibgeschützt; `session.ts` bekommt Monaco injiziert und ist mit einer Attrappe testbar).

## Befehle

```sh
npm ci
npm run gen:api   # Typen aus ../../contracts/openapi.yaml
npm run dev       # Vite, Proxy /api → 127.0.0.1:8080
npm run build     # vue-tsc (strict) + Vite
npm test          # Vitest (i18n, Navigation, Tabelle, PlanConfirm, Komponenten)
```

Hinweis: Auf Node 20 fehlt `Map.groupBy`; `src/tests/setup.ts` ersetzt es, damit der Reporter bei einem fehlschlagenden Test nicht abstürzt.

## Domain ändern und DNS

- **Domain-Detail** `/domains/:id/:section?` (Kontext `domain`: Übersicht, DNS mit `dns.read`). „Domain ändern“ (`DomainRenameDialog`): neuer Hostname (Prüfung und IDN-Umwandlung in `utils/hostname.ts`), Weiterleitung 0 bis 365 Tage (Regler), dann `PlanConfirm` mit `POST /domains/{id}/rename` und `JobProgress`; antwortet die API noch mit 501, steht der zentrale „Bald verfügbar“-Text im Dialog. Frühere Namen zeigt `PreviousHostnames` mit Weiterleitungsende.
- **DNS an der Domain** (`DomainDnsPanel`): mit `dnsZoneId` die Einträge der Zone (`DnsRecordsPanel`: Tabelle, Filter nach Art, Hinzufügen/Ändern je Typ in `DnsRecordDialog` mit Prüfung aus `utils/dns.ts`, Löschen per Plan, Zonen-Vorlage, „Jetzt prüfen“, Import/Export für Technische); ohne `dnsZoneId` die Anleitung für den Registrar (`DnsManualGuide`, Kopierknöpfe, aus `dnsTarget` und `verification`) und „DNS hier verwalten“ (`DnsCreateZoneDialog`, `createDnsZone`, danach die Nameserver zum Eintragen).
- **Geschützte Einträge** (Mail, Verifizierung, Zertifikat, Ingress, System) löscht man nicht aus Versehen: erst `DnsProtectedGuard` mit Folge und ausdrücklichem Haken, dann der Plan; `acknowledgeProtected` geht nur mit der bestätigenden Anfrage mit (`deleteBody`).
- **Kunden-Modus:** einfache Texte, nur A, AAAA, CNAME, MX und TXT sichtbar, SRV/CAA/NS unter „Erweitert“; keine TTL-Felder und kein Import/Export.
- Die Texte `plan.domain_rename_*` sind in der UI definiert, bis die Control Plane sie liefert (siehe `i18n/parts/dns.*.json`).

## Welt-Übersicht

Operator-Ansicht `/world` (Navigation „Welt“, Fähigkeit `system.read`, Kurzbefehl `g e`; `g w` gehört bereits den Automatisierungen): alles Verbundene als orbitale HUD-Karte in handgeschriebenem SVG, ohne Graph- oder 3D-Bibliothek.

- **Daten:** `useTopology()` (`src/composables/useTopology.ts`) aggregiert heute clientseitig aus `/system/nodes`, `/subscriptions` (+ Services und Sicherungen je Abonnement), `/domains`, `/system/ai/providers`, `/system/webhooks` und `/automations` (501/403 gelten still als „nicht vorhanden“) zu `{nodes, edges}` (Typ, Status `ok|warning|critical|unknown`, `parentId`, `metrics`, `link`; Kanten `contains|routes_to|uses|replicates_to|sends_to|triggers`). Sobald `GET /system/topology` existiert, wird nur `loadTopology()` ersetzt. Aktualisierung alle 15 s; unveränderte Antworten lösen weder Re-Render noch Layout aus.
- **Lücken:** Die API liefert keine Anfragenraten und keine Sicherungsziele als Objekte. Wandernde Punkte bedeuten „aktive Verbindung“ (feste Rate), keine Messung; je Server mit Sicherungen gibt es ein abgeleitetes Sicherungsziel; Kunden erscheinen nur als Angabe am Projekt.
- **Layout** (`src/components/world/layout.ts`): deterministisch; Server sind Kerne, Projekte umkreisen ihren Server, Services/Datenbanken/Automatisierungen ihr Projekt, Domains ihren Service; Externes (KI, Webhooks, Sicherungsziele, Internet) liegt auf dem äußeren Ring. Das Layout wird nur bei Strukturänderung neu berechnet, Positionswechsel werden weich eingeblendet.
- **Bedienung:** Mausrad/Pinch/Tasten zum Zoomen, Ziehen zum Verschieben, „Alles zeigen“; Hover-Karte; Klick oder Enter = Fokus (Zoom, Rest gedimmt, Seitenfenster mit Meter, Verbindungen und „Öffnen“), Esc = zurück; Suche mit Anflug; Filter nach Ebene und „Nur Probleme“; der Probleme-Zähler springt reihum durch die Probleme, kritische zuerst; helle Darstellung per Schalter.
- **Barrierefreiheit:** Status immer als Farbe, Symbol und Text; Typ als eigene Silhouette; Tab folgt der Hierarchie (Server, Projekt, Service, dann Externes); „Tabellenansicht“ zeigt dieselben Daten als Liste; `prefers-reduced-motion` schaltet Partikel, Puls und Flüge ab.
- **Demo-Daten (nur Entwicklung):** `/world?demo=1` (~150 Knoten) bzw. `?demo=2` (~300 Knoten) aus `src/views/world/demo.ts`, deutlich als „Demo-Daten“ gekennzeichnet; ohne den Parameter nie sichtbar.


## Phase 3: Projekte, Festung, Einstellungen, Updates, Sammelaktionen, Abrechnung

Datenmodell der Oberfläche: **Kunde → Abonnement → Projekt → Umgebung → Services/Domains/Sicherungen**. Services, Domains und Sicherungen kommen über die globalen Sammlungen `GET /services|/domains|/backups|/help-requests` (Filter `projectId`, `environmentId`, …; `src/api/lists.ts`) und werden unter `POST /environments/{id}/…` angelegt (`EnvironmentPicker`).

### Neue und angepasste Bereiche

| Bereich | Ort | Inhalt |
|---|---|---|
| Projekte | `views/projects/` | Liste; Detail mit Reitern Übersicht · Umgebungen · Services · Domains · Sicherungen · Erweiterungen · Ausgangsregeln · Einstellungen (verschieben, löschen markieren mit Karenzzeit-Anzeige, wiederherstellen, endgültig mit zweiter Unterschrift); Umgebungen (Produktion/Staging/Vorschau, klonen, übernehmen, Compose-Prüfung) |
| Store | `views/store/` | Vorlagen und Erweiterungen, Vertrauensstufen, Rechte in Alltagssprache; Installation und Update nur mit ausdrücklicher Annahme geänderter Rechte; Entfernen = Deaktivieren mit Aufbewahrungsdatum |
| Sicherheit | `views/security/` | Betreiber: Schichten mit Beleg und Prüfzeit (nie grün ohne Beleg), Befunde mit geführter Behebung, Regeln (nur verschärfen), Ausnahmen, Quarantäne mit Zeitlinie und Freigabe durch eine zweite Person, Beweise. Kunde (`account/`): MFA/TOTP, Passkeys, Sitzungen, Anmeldeverlauf, Team, Tokens, Warnungen, Verdacht melden, Support-Zugriff |
| Protokoll | `views/system/AuditView.vue` | Ereignisse, Prüfkette und Prüfpunkte, Kopie außerhalb, Sammelaktionen |
| Einstellungen | `views/settings/GlobalSettingsView.vue` | alle Abschnitte generisch aus `GET /system/settings/schema`; Speichern je Abschnitt mit `version` (409 → Neu laden), Geheimnisse write-only, Test-Mail, Marken-Vorschau |
| Update-Center | `views/software/`, `views/system/UpdatesView.vue` | Bestand mit EOL- und Sicherheitskennzeichen, Auswahl → Plan → optional zuerst im Staging → Bestätigen; Richtlinien (`UpdatePolicyForm`, Reiter „Updates“ am Abonnement, Karte im Projekt); Kunden sehen Sätze statt Versionen |
| Sammelaktionen | `components/domain/Bulk*`, `composables/useSelection.ts`, `views/bulk/` | Auswahl in Abonnements, Services, Domains, Kunden („alle auf dieser Seite / alle passenden“, höchstens 200) → Aktionsleiste → Vorschau je Element → Bestätigung mit `planHash` → Fortschritt je Element, Wiederholen, Abbrechen; Verlauf unter Protokoll |
| Abrechnung | `views/billing/` | Betreiber: Übersicht, Einstellungen (Schlüssel write-only), Preise, Abgleich, Webhook-Ereignisse. Kunde: „Rechnungen & Zahlung“, Zahlungsverzug-Banner; Rückkehrseite vertraut **nie** der Weiterleitung, sie fragt nur den Status ab (`useBillingReturn`) |
| Selbstregistrierung | `views/signup/` | öffentlich: Tarifwahl, Prüfung, Warteseite „Konto wird eingerichtet“ (`GET /signup/{token}`) |
| Als Kunde ansehen | `api/impersonation.ts`, `composables/useImpersonation.ts`, `components/layout/ImpersonationBanner.vue` | Betreiber öffnen das Portal 1:1 als Kundenperson (Ansehen / Im Auftrag, Grund Pflicht, 5–60 Minuten, erneute Bestätigung). Bearer-Token wird getauscht (Betreiber-Token in `sessionStorage`), dauerhaftes Banner mit Countdown und „Zurück zum Admin“, automatische Rückkehr bei Ablauf; im Ansichtsmodus sind schreibende Schaltflächen gesperrt (`Button`: primary/danger/submit, Ausnahme `safe`), `403 impersonation.read_only` zeigt einen freundlichen Hinweis |

### Erneute Bestätigung und zweite Unterschrift

- **Reauth** (`x-reauth`): `api/client.ts` (`withReauth`) fängt `403 auth.reauth_required` ab, `ReauthDialog` fragt Passwort, TOTP oder Passkey (`navigator.credentials.get` mit den Optionen der API), danach wird **einmal** mit `X-Nexus-Reauth` wiederholt; ein gültiges Token (5 Minuten) wird mitgesendet (`api/gate.ts`).
- **Zweite Unterschrift** (`x-approval`): `PlanConfirm` bekommt `approval: {op, target}`; enthält der Plan `plan.second_signature`, holt `ApprovalDialog` über `POST /auth/approval-challenge` eine Passkey-Signatur, die als `approval` im Bestätigen-Body mitgeht (`ConfirmRequest = (confirm, approval?)`).
- WebAuthn: nur die native API plus kleine Base64url-Helfer (`utils/webauthn.ts`), keine neue Abhängigkeit.

### Muster

- `Plan.impact` (N2) zeigt `PlanImpact` („Das geht verloren / Das bleibt“, Zahlen nur soweit messbar); Kundenzeitreise nutzt dasselbe.
- `diagnosis` (N13): `DiagnosisCard` (Ursache, Beleg, nächster Schritt als Knopf) an Jobs, Deployments, Services, Sammelaktionen. Deployments (N10): Pipeline `Quelle → Build → Prüfung → Beobachtung → Umschalten` aus echten `health`-Daten, Status `verifying`/`rolled_back`.
- Welt-Übersicht: `loadTopology()` nutzt `GET /system/topology`, nur bei `501` die alte Aggregation.
- **Texte pro Bereich:** `scripts/i18n/<bereich>.txt` (Zeilen `schlüssel|de|en|fr|es`) → `node scripts/i18n-part.mjs scripts/i18n/<bereich>.txt` erzeugt `src/i18n/parts/<bereich>.<sprache>.json`; `i18n/index.ts` und der Test mischen alle Teile in die Basisdateien (Schlüssel müssen eindeutig sein, gleiche `{Parameter}`, kein `|` oder `@`).
- **Bildschirmfotos Phase 3:** `scripts/screens-p3.mjs` führt `scripts/p3/<bereich>.mjs` aus (Mock-Schicht nur dort, nie im App-Code): `PW=<playwright> OUT=<ordner> BASE=http://127.0.0.1:5184 [ONLY=security] [THEME=dark] node scripts/screens-p3.mjs`.

### API-Lücken (Phase 3)

- Kein Endpunkt, der Betreiber-Fernzugriffe (Impersonation-Sitzungen) für die Kunden-Sicherheitsseite auflistet; die Liste dort fehlt, bis er im Vertrag steht.
- `BillingOverview` ohne Liste der Zahlungsrückstände; Kunden haben keine Tarifliste mit Preisen (`GET /plans` braucht `serviceplan.read`); Kunden nur mit Abonnement-Mitgliedschaft erreichen „Rechnungen & Zahlung“ nicht (Kunden-ID aus der Kunden-Mitgliedschaft).
- Hilfeanfragen kennen keine Sicherheitsmarkierung (Verdacht melden nutzt festen Betreff); Erweiterungsrechte sind freie Zeichenketten (übersetzt sind nur bekannte); Erweiterungs-Installation hat kein `environmentId`.
- `GET /system/topology` hat keinen Internet-Knoten; Einstellungsfelder vom Typ `object_list` haben nur einen JSON-Editor; `supportContact` muss als Blattfelder (`email`, `url`, `phone`) kommen.
- Kein QR-Code bei der TOTP-Einrichtung (Schlüssel und `otpauth`-Link statt Bild; keine Abhängigkeit).
- Fehlertexte neuer Codes: Die UI übersetzt `problem.code`, wo ein Schlüssel existiert, sonst gilt der vorübersetzte `title` der API.
- Tarif-/Preis-Filter und Statusfilter der Sammelaktions-Historie sind im Vertrag nicht beschrieben (werden mitgesendet).

## Werkzeuge (Skripte)

- `npm run contrast`: WCAG-2.2-AA-Kontraste aller Text-, Status- und Rahmen-Tokens, hell und dunkel (`scripts/contrast.mjs`).
- `npm run a11y`: axe-core über die Hauptseiten je Rolle (Betreiber, Entwickler, Kunde), hell und dunkel; braucht `vite preview --port 5187` (Build) und die Dev-API auf :8080; Exit 1 bei serious/critical.
- `npm run perf`: Startgröße (JS gzip) und FCP/LCP gegen `vite preview` in headless Chromium.
- `node scripts/i18n-unused.mjs [--only=<Regex>] [--delete]`: ungenutzte Schlüssel; Familien mit Server- oder berechneten Schlüsseln (`settings.*`, `finding.*`, `error_state.*`, `*.tab.*`) sind Fehlalarme.
