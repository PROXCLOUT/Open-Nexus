# ADR-0013: Integrationen (Admin-definierte, codefreie Connectoren)

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ergänzt | [Gesamtkonzept Kapitel 10 und 11](../vision/gesamtkonzept-volltext.md), [Begleitdokument 1](../vision/festung-build-store.md) (2.2, 3.1, 5), [ADR-0008](adr-0008-automation-engine.md), [ADR-0012](adr-0012-billing-stripe-connector.md) |

## Kontext

Betreiber wollen Fremdsysteme an OpenNexus hängen, zum Beispiel Plane für das Projektmanagement oder ein eigenes Client-Portal mit eigenen Routen. Dort soll etwas passieren können („neue Hilfe-Anfrage, also Plane-Issue“), und umgekehrt soll ein Ereignis im Fremdsystem („Vertrag unterschrieben“) in OpenNexus beim Kunden etwas auslösen. Das soll so frei konfigurierbar sein wie möglich, aber mit Tokens und Sicherheit.

Die Bausteine existieren bereits: Connectoren als Store-Klasse (Kap. 10: liefert Karten, Listen, Deep-Links, empfängt Ereignisse, darf eng begrenzte Aktionen anfordern, Webhook-Eingang mit Signatur, Deduplizierung, Wiederholung, Abgleich; ein führendes System je Datenart), Automatisierungen (ADR-0008), eingehende und ausgehende Webhooks ([webhooks.md](../../contracts/webhooks.md)) und Tokens (Kap. 11). Es fehlt eine einheitliche, codefreie Hülle darum.

## Entscheidung

1. **„Integration“** ist ein vom Betreiber definierter, **deklarativer** Connector auf Basis dieser Bausteine ([contracts/integrations.md](../../contracts/integrations.md)): Verbindung mit Authentifizierung, **eingehende Routen** (eigene Pfade unter `/hooks/i/{integration}/{route}`), **ausgehende Aktionen** (benannte, parametrisierte API-Abfragen), **Ereignis-Abonnements** (OpenNexus-Ereignisse an das Fremdsystem), **Datenkarten** (Hub-Modus) und **externe Kennungen** (`externalRefs`) zur Zuordnung. Die Logik bleibt in Automatisierungen: neuer Auslöser `integration_route`, neue Schritte `integration_action` und `lookup_ref`.
2. **Verhältnis zu Store-Connectoren:** Ein Store-Connector (Klasse `connector`) darf eine Integrations-**Vorlage** mitliefern. Die benutzerdefinierte Integration ist die codefreie Variante, die die **Control Plane selbst ausführt**; dabei läuft **kein Kundencode**. Schwerere Logik (Transformationen, Zustandsführung, eigene Datenhaltung) bleibt in Connector-Erweiterungen in eigenen Zellen mit eigenem Token und erklärten Netzzielen. Vorlagen (Plane, Client-Portal) liefert OpenNexus mit.
3. **Logikfrei:** Vorlagen ersetzen nur Platzhalter (`{{input.x}}`, `{{event.params.x}}`, …) mit wenigen geschlossenen Filtern; kein Code, kein `eval`, keine Schleifen. Nutzlasten sind Daten, nie Anweisungen.
4. **Geheimnisse write-only**, an der Quelle geschwärzt, `x-reauth` bei Änderung; SSRF-Schutz und Egress-Allowlist bei jedem Aufruf; Verifikation jeder eingehenden Route Pflicht (Ausnahme: `none` nur mit IP-Allowlist); Replay-Schutz, Größenlimits, Rate-Limits, Notschalter je Integration; jeder Aufruf wird (nur Metadaten) auditiert; Ausfälle blockieren nie Kernfunktionen.
5. **Schreibende Aktionen** (`sideEffects: write`) brauchen in Automatisierungen einen genehmigten `approval`-Schritt, außer ein Admin hat sie mit erneuter Bestätigung als `safeForAutomations` markiert.
6. **Dienstkonten** (`/system/service-accounts`): nicht-menschliche Identitäten für Fremdsysteme, die die OpenNexus-API aufrufen. Eigene Token (`nxsa_…`, ablaufend, höchstens 90 Tage, Regel `token.max_ttl`), Fähigkeiten nur als Teilmenge, Bereichsbindung, IP-Allowlist, Rate-Limit. Zerstörende Aktionen verlangen immer die Freigabe eines Menschen (wie bei MCP). Audit-Akteur `extension` mit `on_behalf_of`.
7. **Single Sign-on zum Portal** per kurzlebiger, signierter Assertion (JWT, EdDSA, höchstens 60 s, Zielgruppe = Integration, einmal verwendbar).

## Wer darf Integrationen anlegen

**Jetzt nur der Betreiber** (Fähigkeiten `integration.read|manage`, `serviceaccount.read|manage`). **Kundendefinierte Integrationen sind nicht Teil dieses Stands.** Sie sind später je Serviceplan über ein Planmerkmal (Arbeitstitel `allowCustomerIntegrations`) denkbar, dann mit eigener Fähigkeit, abonnementgebundenem Bereich, verschärfter Egress-Allowlist und zusätzlicher Prüfung. Die Verträge sind so geschnitten, dass das ohne Bruch möglich ist (Bereichsfeld je Integration ist vorbereitet, aber noch nicht in der API).

## Alternativen

- **Nur n8n/Activepieces im Katalog (ADR-0008):** bleibt für Power-User bestehen, kennt aber Rechte, Audit, Plan-und-Bestätigen und Kundenzuordnung nicht.
- **Eigener Code im Panel (Skripte/Plug-ins):** widerspricht Festung und Zelle-pro-Projekt; Kundencode im Kern ist ausgeschlossen.
- **Nur Store-Connectoren:** richtig für schwere Logik, aber zu schwer für „Plane anbinden“ oder ein einfaches Portal.

## Konsequenzen

- Neuer Tag `Integrations` (Operationen siehe Changelog) und Modul Integrations in der [Control Plane](../architecture/control-plane.md); Ereignisse `integration.*`, `service_account.*`; Audit-Aktionen, Fehlerzustände und i18n-Familien.
- Additive Änderungen: `externalRefs` an Kunde, Abonnement, Projekt, Service, Domain; Auslöser `integration_route`; Schritte `integration_action`, `lookup_ref`.
- Tests: Verifikationsmatrix (Signatur falsch, alt, doppelt, außer Reihenfolge, falsche IP, zu groß), SSRF und DNS-Rebinding, Schwärzungstest für Integrationsgeheimnisse, Karte bei Ausfall bricht keine Seite, `write`-Aktion ohne Freigabe wird abgelehnt, Dienstkonto kann nicht selbst bestätigen.
- Offene Fragen: siehe [integrations.md](../../contracts/integrations.md), Abschnitt „Offen“.
