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
    layout/     AppShell, SidebarNav, NotificationBell, UserMenu, CommandPalette, AssistantPanel
  views/        OverviewView · customers/ · subscriptions/ · services/ (+ kinds/) · domains/ · backups/ ·
                automations/ · ai/ · system/ (Pläne, Server, Updates, Protokoll) · help/ · settings/ · LoginView
  i18n/         de.json (Quelle), en.json, fr.json, es.json (flach: "bereich.ding": "Text")
  nav.ts        Navigationstabelle mit Fähigkeiten und Kurzbefehlen
  router.ts     Routen, Fähigkeitsprüfung je Route (meta.capabilities)
  styles/       tokens.css (Design-Tokens), base.css (Elemente, Hilfsklassen)
  tests/        i18n, Navigation, Tabelle/Sortierung/Seiten, PlanConfirm, Komponenten (SSR)
```

## Navigation je Rolle

Die Seitenleiste wird aus den **Fähigkeiten** von `GET /me` abgeleitet (`src/nav.ts`), nie aus Rollennamen. Verbindlich ist die Tabelle in ADR-0007.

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
| Sicherheit (reserviert, ausgeblendet) | `security.read` (existiert noch nicht) | – | – | – | – | – | `g y` |
| Hilfe | `help.read` | ✓ | ✓ | ✓ | ✓ | ✓ | `g h` |

Die Tabelle wird per Unit-Test (`src/tests/nav.test.ts`) gegen die Fähigkeiten-Matrix aus `docs/architecture/control-plane.md` geprüft.

### Kunden-Modus („Einfach oben, Erweitert aufklappbar“)

`useAuth().simple` ist wahr, wenn jemand keine technischen Fähigkeiten hat (`service.env.read` fehlt, also Redakteur/Nur lesen) **oder** die „Einfache Ansicht“ im Benutzermenü gewählt hat. Dann gelten:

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
| Abstände/Form | `--sp-1…7`, `--radius-s/-radius/-radius-l`, `--touch` (44 px), `--control-h` |
| Schrift | `--font` (Systemschrift), `--mono`, `--fs-s/-fs/-fs-l/-fs-xl` |
| Tiefe | `--shadow-1`, `--shadow-2`, `--scrim` |

Hell ist die Basis; Dunkel ist **gewählt** (eigene Stufen, nicht invertiert) und folgt `prefers-color-scheme`. `data-theme="light|dark"` am `<html>` (Benutzermenü → Darstellung) überschreibt das System in beide Richtungen. Kontraste: AA für Text; Diagrammfarben sind nie die einzige Information (Legende, Beschriftung, Tabellenansicht).

## Komponenten

| Komponente | Zweck |
|---|---|
| `Button`, `IconButton` | Aktionen; Varianten primary/secondary/ghost/danger, `busy`, `to` für Links |
| `Badge`, `StatusBadge` | Status mit Icon + Text; ein Vokabular (`status.<art>.<wert>`, Rückfall `status.common.<wert>`) |
| `Card`, `PageHeader`, `EmptyState`, `Skeleton`, `LoadState` | Gerüst, leere Zustände (eine Hauptaktion), Laden/Fehler mit Wiederholen, ohne Layoutsprung |
| `DataTable`, `Pagination`, `ListView` | Tabelle (sortierbare Köpfe, `aria-sort`, haftender Kopf), Seitenwahl, komplette Liste mit Suche/Filter/Leerzustand (`useTable`) |
| `Tabs` (+ `useTabQuery`) | Reiter per Pfeiltasten, verlinkbar über `?tab=` |
| `Dialog`, `Drawer`, `FormDialog`, `ConfirmDialog`, `SecretDialog` | Native `<dialog>` (Fokusfalle, Esc), Formulare, einfache Bestätigung, Einmal-Geheimnis |
| `TextField`, `SelectField`, `Switch`, `Field`, `JsonField` | Formularfelder mit Label, Hinweis, Fehler (`aria-describedby`) |
| `ToastHost` (+ `useToasts`) | Meldungen (`role=status/alert`) |
| `Meter`, `StatTile`, `Sparkline`, `UsageBars` | Auslastung (ab 75 % Warnung, ab 90 % Gefahr), Kennzahl, Verlauf, gestapelte Balken mit Legende, Tooltip und Tabellenansicht |
| `CopyField`, `CodeBlock` | Kopierbare Werte, reiner Text in Monospace |
| `PlanConfirm`, `JobProgress` | Plan zeigen → bestätigen → Auftrag mit `aria-live`-Fortschritt; Logik in `usePlanConfirm` |
| `CommandPalette`, `Breadcrumbs`, `AssistantPanel`, `NotificationBell`, `UserMenu`, `SidebarNav`, `AppShell` | Rahmen: einklappbare Seitenleiste (Drawer < 900 px), Palette, Benachrichtigungen, Assistent (rechts, Drawer < 1180 px) |
| `LocationBadge`, `EvidenceList`, `MembersPanel`, `WebhookManager`, `PlanSteps` | Fachbausteine (KI „lokal/extern“, Belege, Team, Webhooks, Planschritte) |

## Seiten und Muster

Reiter am Abonnement sind datengetrieben (`TABS` in `SubscriptionView.vue`); Breadcrumbs entstehen aus `route.meta`.

Listen: Suche, Filter, sortierbare Spalten, Statusbadges, Schnellaktionen, Seiten über `{items,total,page,perPage}`. Details: Kopf mit Status + Hauptaktion, darunter Reiter.

Übersicht · Kunden (Übersicht · Abonnements · Benutzer · KI-Zuweisung · Notizen) · Abonnements (Übersicht mit Limit-Messern · Services · Domains · Sicherungen · Team · KI · Einstellungen) · Services (Assistent „Neuer Service“: Website, App aus Git, Docker-Image, Datenbank, Katalog; Reiter Übersicht · Deployments · Logs mit „Logs einschätzen“ · Umgebung · Domains · Einstellungen) · Domains (Assistent mit DNS-Einträgen) · Sicherungen (Zeitleiste, Wiederherstellen mit Plan, Restore-Test) · Automatisierungen (Liste, Freigaben, Vorlagen; Editor mit Auslöser und senkrechter Schrittliste, Testlauf als Plan, Läufe mit Eingabe/Ausgabe je Schritt) · KI (Betreiber: Anbieter, Modelle, Zuweisungen, Verbrauch; Kunde: Modelle mit lokal/extern-Kennzeichen, Einwilligung, Schlüssel, Kontingent) · Servicepläne · Server (Knoten, Zellen, Verbindungs-Token, „Server verbinden“) · Updates & Wartung · Protokoll · Hilfe · Benachrichtigungen.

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

## Befehle

```sh
npm ci
npm run gen:api   # Typen aus ../../contracts/openapi.yaml
npm run dev       # Vite, Proxy /api → 127.0.0.1:8080
npm run build     # vue-tsc (strict) + Vite
npm test          # Vitest (i18n, Navigation, Tabelle, PlanConfirm, Komponenten)
```

Hinweis: Auf Node 20 fehlt `Map.groupBy`; `src/tests/setup.ts` ersetzt es, damit der Reporter bei einem fehlschlagenden Test nicht abstürzt.
