# Komponente: UI

Drei Sichten, ein Komponenten-Set, eine API: **Studio** (Kunden) · **Workbench** (Entwickler) · **Operator** (Betreiber).
Vue 3 + TypeScript + Vite. Kein UI-Framework, kein Tailwind — das Design-System steckt in `src/styles/base.css` (Custom Properties, hell/dunkel per `prefers-color-scheme`).

## Regeln

- Die UI ruft **ausschließlich** die API aus [`contracts/openapi.yaml`](../../contracts/openapi.yaml) auf (typisierter Client `openapi-fetch`).
- Einfach oben, darunter aufklappbar „Erweitert“ (`<Advanced>`).
- Zerstörende Aktionen: erst Plan anzeigen, dann bestätigen (`<PlanConfirm>`), Fortschritt über `<JobProgress>`.
- Alle Texte über Schlüssel (`t('bereich.ding')`); keine festen Sätze in Templates (wird per Test geprüft).
- Fehler: `t(problem.code, problem.params)`, Rückfall auf `problem.title`.

## Struktur

```
src/
  api/          client.ts (Token, Middleware), types.ts, schema.d.ts (generiert)
  composables/  useApi (unwrap, useLoad), useAuth, usePolling, useNotifications, useToasts
  components/   AppShell, StateCard, Badge, Button, Dialog, PlanConfirm, JobProgress,
                EmptyState, Field, Advanced, NotificationBell, CommandPalette, LogViewer, …
  views/        studio/ · workbench/ · operator/ · LoginView
                studio/HelpView (Hilfeanfrage „Etwas stimmt nicht“), studio/DomainWizard (DNS-Anleitung, „Jetzt prüfen“),
                operator/RequestsView (Anfragen mit aufklappbarem technischem Kontext, Status und Antwort)
  i18n/         de.json (Quelle), en.json, fr.json, es.json
  router.ts     Routen /login, /studio, /workbench, /operator; Rechteprüfung
  nav.ts        Navigation je Sicht
```

## Die drei Sichten

Nach der Anmeldung wählt `GET /me` die Startsicht: Fähigkeit `system.read` → Operator; Mitgliedschaft als `developer`/`admin` → Workbench; sonst Studio. Der Sichtwechsler erscheint nur, wenn mehrere Sichten erlaubt sind.

| Sicht | Regeln | Seiten |
|---|---|---|
| Studio | Einfache Sprache, mobil zuerst, Touch-Ziele ≥ 44 px, max. 7 Navigationspunkte, leere Bereiche ausgeblenden (E-Mail, Dateien, Verträge folgen mit der API) | Übersicht, Websites (+Assistent), Domains (+Assistent), Wiederherstellen (Zeitreise), Hilfe |
| Workbench | Fachbegriffe erlaubt, dichter; Befehlspalette mit Strg/Cmd+K | Projekte, Projekt (Sites, Snapshots, Domains, Aufträge), Site (Deployments, Rollback, Live-Logs) |
| Operator | Betrieb im Blick; Banner bei ungelesener `update.security_available` | Nodes, Zellen (Drift), Aufträge, Audit, Updates (mit Abschnitt „Wartung“: Wartungsfenster und automatische Sicherheitsupdates) |

Die Glocke (`GET /notifications`, Abfrage alle 60 s) gibt es in allen Sichten; Text = `t(notification.key, notification.params)`.

## Mehrsprachigkeit

- Quelle ist `src/i18n/de.json`; `en.json` ist vollständig und Rückfall für alle Sprachen.
- **Neue Sprache = eine Datei**: `src/i18n/<code>.json` mit denselben Schlüsseln anlegen und in `src/i18n/index.ts` importieren sowie in `LOCALES` eintragen (der Code muss im API-Schema `Locale` vorkommen).
- `fr.json` und `es.json` enthalten vorerst englische Platzhalter.
- Sprachwahl: Benutzermenü → `PATCH /me {locale}`, zusätzlich lokal gespeichert; vor der Anmeldung gilt die Browsersprache.
- Datum und Zahlen: `d()` / `n()` (Intl, aktive Sprache).
- Server-Schlüssel (Fehlercodes, Benachrichtigungen, `plan.*`) stehen im selben Wörterbuch.

## API-Typen neu erzeugen

```sh
npm run gen:api   # schreibt src/api/schema.d.ts aus ../../contracts/openapi.yaml
```

## Starten, bauen, testen

```sh
npm install
npm run dev     # http://127.0.0.1:5173, /api → http://127.0.0.1:8080
npm run build   # vue-tsc --noEmit + vite build
npm test        # Vitest: Sprachdateien, Schlüssel, keine festen Texte in Templates
```

TypeScript ist auf 5.9 gepinnt (`openapi-typescript` unterstützt 7.x noch nicht).

## Barrierefreiheit — Checkliste

- Semantisches HTML, Sprunglink „Zum Inhalt springen“, sichtbarer Fokus
- Dialoge als natives `<dialog>` (Fokusfalle, Esc, Fokus zurück)
- `aria-live` für Job-Fortschritt und Hinweise; Fehler mit `role="alert"`
- Status nie nur über Farbe (Text/Form zusätzlich); Kontrast AA in Hell und Dunkel
- Komplett per Tastatur bedienbar; Studio: Touch-Ziele ≥ 44 px
- Responsiv ab 360 px; Tabellen scrollen in eigenem Container
- Logs und andere Serverdaten werden nur als Text gerendert, nie als HTML
