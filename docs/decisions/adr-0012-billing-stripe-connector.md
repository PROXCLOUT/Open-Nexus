# ADR-0012: Abrechnung als Connector (Stripe zuerst), generischer Billing-Vertrag

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Ergänzt | [Gesamtkonzept Kapitel 10 und 16](../vision/gesamtkonzept-volltext.md), [Begleitdokument 1](../vision/festung-build-store.md) (2.2 „Berechtigung und Zahlung“, 5 Store), [ADR-0011](adr-0011-environments-security-contracts.md) |

## Kontext

Das Gesamtkonzept legt fest: Der Kern **rechnet nicht ab**; Rechnungen und Zahlung liefert ein Connector (Kapitel 10.1: ohne Connector „keine Abrechnung, Pläne manuell zuweisen“, mit Connector Invoice Ninja führend für alles Finanzielle). Connectoren sind eine Klasse von Erweiterungen aus dem signierten Store, mit eigenem Token und erklärten Netzzielen (10.3). Fest stehen außerdem die Zahlungsregeln: Zahlungsstatus nie aus Browser-Weiterleitung, vor Sperrung wegen Verzug immer aktiv abgleichen, nie Daten sofort löschen, Webhook-Eingang mit Signaturprüfung, Deduplizierung und Abgleich.

Neu gewünscht: Zahlungen über **Stripe**, inklusive Selbstregistrierung mit Bezahlseite. Zugleich soll Invoice Ninja weiter möglich bleiben.

## Entscheidung

1. **Ein generischer Billing-Vertrag** ([contracts/billing.md](../../contracts/billing.md)) in der Control Plane: Zuordnung Serviceplan ↔ Preis, Kunde ↔ Anbieter-Kunde, Abonnement-Lebenszyklus (`trial`, `active`, `past_due`, `unpaid`, `canceled`), Rechnungen nur lesend, Mahnablauf, Webhook-Regeln. Die Control Plane enthält die Zustandsmaschine und die Folgen (Sperren/Wiederaufnehmen); der **Anbieter-Adapter** (`BillingProvider`: Stripe, später Invoice Ninja) ist ein Connector (Store-Klasse `connector`, Netzziel nur `api.stripe.com:443`) und kennt nur Anbieter-Aufrufe. Wer den Connector nicht installiert, hat keine Abrechnung (Kern unverändert).
2. **Stripe-Connector** mit gehosteten Seiten: **Stripe Checkout** für Kauf, **Kundenportal** für Zahlungsmittel/Kündigung/Planwechsel. Das Panel verarbeitet nie Kartendaten (PCI **SAQ-A**) und bindet keine Kartenfelder ein.
3. **Zahlungsstatus nur aus verifiziertem Webhook oder aktivem API-Abgleich**, nie aus Rückkehr-URLs. Webhooks: Signatur + Zeitstempel-Toleranz, Deduplizierung nach `event.id`, Reihenfolge-sicher (neuerer Stand gewinnt), schnelle Quittung, Wiederholung im Messenger; ein Abgleichs-Job holt verpasste Ereignisse nach.
4. **Mahnablauf:** `past_due` → Benachrichtigung (Kunde + Betreiber) → konfigurierbare Karenzzeit (`graceDays`, Standard 14) → **aktiver Abgleich** → Sperren (`suspendedBy: billing`), **nie Löschen**, Wiederaufnahme bei Zahlung nur für Billing-Sperren. Abweichung zwischen lokalem Stand und Anbieter → Befund, **keine automatische Sperre**.
5. **Steuern** berechnet der Anbieter (Stripe Tax); das Panel zeigt nur an.
6. **Geheimnisse** (Schlüssel, Webhook-Secret) write-only, `x-reauth`, an der Quelle geschwärzt; eingeschränkte Schlüssel (`rk_`) empfohlen; Webhook-Endpunkt ratenbegrenzt.
7. **Selbstregistrierung** ist optional (Einstellung) und braucht den Connector: Planauswahl → gehostete Bezahlseite → bestätigter Webhook erzeugt Kunde, Inhaber-Einladung und Abonnement. Vorher existiert kein Konto.
8. **Fähigkeiten:** `billing.read`, `billing.checkout` (Inhaber/Admin), `billing.manage` (Betreiber). Betreiber lösen keine Zahlungen im Namen von Kunden aus.

## Begründung

- Folgt dem Konzept: ein führendes System je Datenart, Kern bleibt ohne Finanzfunktionen lauffähig, Ausfall des Connectors lässt Websites und Mail unberührt.
- Ein Vertrag statt Stripe-Sonderlogik hält Invoice Ninja (oder andere) offen und macht die Zahlungsregeln einmal testbar.
- Gehostete Seiten halten den PCI-Umfang minimal; Webhook plus Abgleich ist robust gegen verlorene und doppelte Ereignisse.
- Sperren statt Löschen entspricht „Backup zählt erst nach Restore“ und N5 (Löschen ist Markieren): ein Zahlungsproblem darf nie Datenverlust sein.

## Konsequenzen

- Neue API-Bereiche (Tags `Billing`, `Settings`, `Software`, `Bulk`) und Module in der Control Plane ([control-plane.md](../architecture/control-plane.md)); Ereignisse `billing.*` ([events.md](../../contracts/events.md)).
- Stripe-Abhängigkeit ist optional und austauschbar; Preise leben beim Anbieter, OpenNexus speichert nur Zuordnungen. Preisänderungen am Anbieter wirken nach Abgleich (`billing.sync_prices`).
- Tests: Webhook-Matrix (Signatur falsch, alt, doppelt, außer Reihenfolge), Mahnablauf mit Zeitraffer, „kein Sperren bei Abweichung“, „keine Sperre bei Connector-Ausfall“, Schwärzungstest für `sk_`/`rk_`/`whsec_`.
- Offen (nicht stillschweigend entschieden): Selbstregistrierung ohne Abrechnung (z. B. kostenlose Test-Pläne) ist vorerst **nicht** vorgesehen (`settings.signup_requires_billing`); Entscheidung in [open-decisions.md](open-decisions.md) Nr. 10. Rechtliche Fragen (Widerrufsbelehrung, Rechnungsstellung, AV-Vertrag mit dem Anbieter) vor Produktivbetrieb klären.
