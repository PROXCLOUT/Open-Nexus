# Vertrag: Abrechnung (Billing-Connector)

Quelle: Gesamtkonzept Kapitel 10 (Connectoren, Zahlungsregeln), Begleitdokument 1 Kapitel 2.2 („Berechtigung und Zahlung“), [ADR-0012](../docs/decisions/adr-0012-billing-stripe-connector.md). Schnittstelle: Tag `Billing` in [openapi.yaml](openapi.yaml); Ereignisse: [events.md](events.md#abrechnung-connector).

**Abrechnung gehört nicht in den Kern.** Ohne aktivierten Connector gibt es keine Abrechnung; Pläne werden manuell vergeben (Gesamtkonzept 10.1), alle Kunden-Endpunkte antworten `409 billing.not_enabled`. Die Control Plane kennt nur diesen **generischen Billing-Vertrag**; Stripe ist die erste Umsetzung (Adapter `BillingProvider`, Store-Klasse `connector`), Invoice Ninja kann später hinter demselben Vertrag stehen.

## Rollen und Quelle der Wahrheit

| Datenart | Führend | OpenNexus speichert |
|---|---|---|
| Kunde (Zahlungspflichtiger) | Anbieter | Referenz `providerCustomerId` je Kunde |
| Abonnement (Vertrag, Preis, Zahlungsstatus) | Anbieter | Referenz `providerSubscriptionId`, zuletzt geprüfter Status mit `lastVerifiedAt`/`lastVerifiedBy` (`webhook` \| `reconciliation`) |
| Rechnungen, Steuern, PDF | Anbieter | nichts außer Zwischenspeicher (≤ 5 Min.) |
| Zahlungsmittel | Anbieter | nur Zusammenfassung (Marke, letzte 4, Ablauf) |
| Plan (Limits), Sperre, Daten | OpenNexus | alles |

Zuordnungen: **Serviceplan ↔ Preis** (`/system/billing/prices`, je Plan ein Preis je Intervall `month`/`year`), **Kunde ↔ Anbieter-Kunde**, **OpenNexus-Abonnement ↔ Anbieter-Abonnement** (genau eins zu eins; ein Anbieter-Abonnement hat genau einen Plan-Preis).

## Zustände eines abgerechneten Abonnements

`BillingStatus`: `none` · `trial` · `active` · `past_due` · `unpaid` · `canceled`.

```
(Bezahlseite) ──Webhook bestätigt──▶ trial | active ──Zahlung scheitert──▶ past_due
                                                                              │
              ◀─── Zahlung gelingt (Webhook oder Abgleich) ──────────────────┤
                                                                              ▼ Karenzzeit (graceDays) läuft
                                                              Erinnerungen (reminderDays), Vorwarnung (graceEndingNoticeDays)
                                                                              ▼ Karenzzeit abgelaufen
                                                       **aktiver Abgleich mit dem Anbieter** (immer, vor jeder Folge)
                          ┌───────────────────────────────┴───────────────────────────────┐
                 Anbieter: bezahlt/active                                   Anbieter: past_due | unpaid
                 → zurück zu active, keine Folge                            → Job subscription.suspend (suspendedBy: billing)
                                                                            → billing.suspended_for_nonpayment
                          Zahlung später: Webhook/Abgleich → subscription.resume → billing.resumed
```

Abbildung von Stripe: `trialing` → `trial`; `active`, `paused` → `active`; `past_due` → `past_due`; `unpaid` → `unpaid`; `canceled` → `canceled`; `incomplete`/`incomplete_expired` → kein Abonnement, nur offene bzw. abgelaufene Bezahlsitzung (`pendingCheckout`).

### Regeln der Mahnstufen (verbindlich)

1. `past_due` löst `billing.past_due` aus (Kunde **und** Betreiber) und startet die Karenzzeit `graceDays` (Standard 14, 1–60). Erinnerungen zu `reminderDays` (Tage ab Beginn, Standard 0, 3, 7, 10), `billing.grace_ending` `graceEndingNoticeDays` (Standard 3) vor Ablauf.
2. **Vor jeder Folge wird aktiv abgeglichen**: Der Anbieter wird per API nach Abonnement und offener Rechnung gefragt (nicht nur dem letzten Webhook geglaubt). Nur wenn der Anbieter `past_due`/`unpaid` bestätigt, folgt die Sperre. Bei Widerspruch zwischen lokalem und Anbieter-Stand: keine Folge, `billing.reconciliation_mismatch` + Befund (`SecurityFinding.source: billing`, ohne `ruleId`, Schicht `server`, Schweregrad `warning`, Schlüssel `finding.billing.reconciliation_mismatch.title|what|action.*`; Maßnahmen: `reconcile` → `reconcileBilling`, Preise abgleichen → `syncBillingPrices`); **keine automatische Sperre bei Abweichung**. Gleiche Abweichungen werden zusammengefasst (`fingerprint`).
3. **Sperren, nie löschen:** Folge ist ausschließlich `subscription.suspend` mit `suspendedBy: billing` (Services stoppen, Domains zeigen Sperrseite, Daten, Sicherungen und Konfiguration bleiben unbegrenzt erhalten). Kein Löschen, kein Karenzablauf der Daten, keine Quarantäne wegen Zahlung.
4. **Wiederaufnahme:** Zahlung (bestätigter Webhook oder Abgleich) → `subscription.resume`, aber **nur**, wenn `suspendedBy == billing`. Eine Sperre durch Betreiber oder Kunden hebt Zahlung nie auf; ist beides der Fall, bleibt es gesperrt, bis die andere Sperre aufgehoben ist.
5. `canceled` (Kündigung durch den Kunden im Portal zum Periodenende oder durch den Betreiber am Anbieter): zum Periodenende `subscription.suspend` (`billing`), Ereignis `billing.subscription_canceled`; Löschen nur ausdrücklich (`deleteSubscription`, Karenzzeit).
6. Connector ausgefallen/abgeschaltet: **keine** Sperre, kein Löschen; Zahlungsstatus bleibt eingefroren, Karte zeigt Hinweis (Gesamtkonzept 10.3). Karenzzeiten laufen in dieser Zeit nicht weiter (Uhr ruht, solange `connection.state != ok`).
7. Manuelle Planänderung durch den Betreiber an einem abgerechneten Abonnement ist erlaubt, erzeugt aber bei der nächsten Abstimmung eine Abweichung (`billing.reconciliation_mismatch`, Grund `plan_price`), damit der Preis am Anbieter nachgezogen wird.

## Zahlungsstatus: nur aus geprüfter Quelle

- **Nie aus Browser-Weiterleitungen.** Die Rückkehrseite nach der Bezahlseite (`success_url`) ist reine Anzeige („wird bestätigt“); sie ändert keinen Zustand, löst keine Freischaltung aus und enthält keine Zustandsparameter, denen vertraut wird. Weder die `session_id` noch Query-Parameter sind Nachweis.
- Zwei zulässige Quellen: (a) **verifizierter Webhook** (Signatur + Zeitstempel), (b) **aktiver Abgleich** per Anbieter-API (`POST /customers/{id}/billing/refresh`, Job `billing.reconcile`, planmäßig alle `reconcileIntervalMinutes`). Jeder gespeicherte Status trägt `lastVerifiedBy` und `lastVerifiedAt`.
- Entscheidungen mit Folgen (Freischalten, Sperren, Wiederaufnehmen) lesen das Objekt zusätzlich per API nach (Ereignis ist Auslöser, nicht Beweis); Plan, Preis und Betrag der Bezahlsitzung werden gegen die eigene `pendingCheckout` und die Preiszuordnung geprüft, nie nur gegen `metadata` des Ereignisses.

## Webhook-Verarbeitung (`POST /billing/webhooks/stripe`)

1. **Signatur** prüfen (`Stripe-Signature`, HMAC-SHA256 über `t.` + **Rohkörper**, mit dem Webhook-Geheimnis; konstante Zeit), **Zeitstempel-Toleranz 5 Minuten** (`401 billing.webhook_timestamp_stale`), bei Fehler `401 billing.webhook_signature_invalid`. Mehrere Geheimnisse (Rotation) sind für 24 Stunden gleichzeitig gültig.
2. **Deduplizierung** nach `event.id` (Tabelle `billing_events`, eindeutiger Schlüssel; 90 Tage). Wiederholung → `200 {status: duplicate}`, keine zweite Wirkung. Verarbeitung ist idempotent: gleiche Ereignis-ID, gleiche Wirkung, unabhängig von Wiederholung und Parallelität (Sperre je Abonnement).
3. **Reihenfolge egal:** Zustand wird aus dem Objekt im Ereignis abgeleitet und nur übernommen, wenn es **neuer** ist als der gespeicherte Stand (`created` bzw. Objekt-Version); ältere Ereignisse werden als `out_of_order` protokolliert und ändern nichts. Ereignisse für noch unbekannte Abonnements werden zurückgestellt (bis 24 h) bzw. per Abgleich nachgeholt.
4. **Antwort schnell:** Webhook speichert und quittiert (`200`), Wirkung läuft im Messenger (Wiederholung mit Backoff); unbekannte Ereignisarten `200`/`ignored`. Nur Signatur-/Größenfehler und „nicht aktiviert“ liefern Fehler.
5. **Abgleich bei verpassten Ereignissen:** `billing.reconcile` (planmäßig und manuell) vergleicht alle verknüpften Abonnements mit dem Anbieter, holt `events` seit dem letzten verarbeiteten Stand nach und korrigiert. Fehlende Ereignisse > 1 h trotz erreichbarem Anbieter → Befund.
6a. **Rechnungsprofil des Kunden:** Das Panel ist die Quelle für Name, Rechnungs-E-Mail, Adresse und USt-IdNr. Nach jeder Änderung (und beim Anlegen des Anbieter-Kunden) überträgt der Job `billing.sync_customer` sie: `POST /v1/customers/{id}` mit `address`, dazu `eu_vat`-Steuer-IDs (nur gültige EU-/`XI`-Nummern; geänderte ersetzen die alte, gelöschte werden entfernt, andere Typen bleiben unberührt). Ein Fehler blockiert das Speichern nie; `CustomerBilling.profileSync` (`pending|ok|failed`, `errorCode`, `syncedAt`) zeigt ihn, erneutes Speichern wiederholt. Rückrichtung gibt es nicht (`customer.updated` liest nur die Zahlungsart). Keine VIES-Abfrage.
6. **Abonnierte Ereignisse (Stripe):** `checkout.session.completed`, `customer.subscription.created|updated|deleted`, `invoice.paid`, `invoice.payment_failed`, `invoice.finalized`, `customer.updated`. Mehr nicht.
7. **Schutz:** 120 Anfragen/Minute je Quell-IP, fehlerhafte Signaturen höchstens 20/Minute je IP (danach `429`); Größe ≤ 256 KiB (`413 billing.webhook_payload_too_large`); Rohkörper wird nie protokolliert (nur ID, Art, Ergebnis); der Endpunkt ist nur erreichbar, wenn der Connector aktiv ist.

## Geheimnisse und PCI

- **Kartendaten berühren das Panel nie.** Zahlungsmittel werden nur auf den gehosteten Seiten des Anbieters erfasst (Stripe Checkout, Kundenportal); das Panel bindet kein Kartenformular, keine Stripe.js-Eingabefelder und keine Kartenfelder in API-Bodies ein. Geltungsbereich PCI DSS: **SAQ-A**. Das Panel zeigt nur `PaymentMethodSummary`.
- `secretKey` und `webhookSecret` sind **write-only** und werden **an der Quelle geschwärzt** (Audit, Protokolle, Jobergebnisse, Fehlertexte; Muster `sk_`, `rk_`, `whsec_` stehen auf der Schwärzliste, [audit-events.md](audit-events.md)). Lesen zeigt `secretKeySet`/`secretKeyHint` (Präfix + letzte 4). Setzen/Ändern: `x-reauth`, Fähigkeit `billing.manage`, auditiert (`billing.settings.changed`, nie Werte).
- Empfohlen: **eingeschränkter** Stripe-Schlüssel (`rk_`) mit nur den benötigten Rechten (Kunden, Abonnements, Rechnungen, Preise lesen; Checkout- und Portal-Sitzungen anlegen). Der Connector erlaubt als Netzziel nur `api.stripe.com:443`.
- Modus `test`/`live` sind getrennt (eigene Schlüssel, eigene Preise, eigene Kunden); der Schlüsselmodus muss zum Modus passen (`billing.mode_mismatch`). Im Modus `test` zeigt die Oberfläche dauerhaft ein Kennzeichen.

## Steuern

Der Anbieter berechnet Steuern (Stripe Tax; `taxMode: provider_automatic`); das Panel zeigt Beträge, Steuer und Rechnungen nur an und rechnet nichts selbst. Kein eigenes Steuerregister im Kern. `pricesIncludeTax` beschreibt nur, wie Preise angezeigt werden.

## Selbstregistrierung und Kauf

Nur wenn `customerDefaults.selfServiceSignup` an ist (setzt aktiven Connector voraus: `409 settings.signup_requires_billing`):

1. `GET /signup/plans` (Pläne aus `selfServicePlanIds` mit `ok`-Preis) → `POST /signup` (E-Mail, Kundenname, Plan, Intervall, Sprache, Bedingungen) → immer `202`, E-Mail mit Einmal-Token (keine Benutzer-Aufzählung; Begrenzung je IP/E-Mail).
2. `POST /signup/verify` → gehostete Bezahlseite (`checkoutUrl`) + Status-Token. Bis hier existiert **kein** Kunde und **kein** Benutzer.
3. Anbieter meldet per Webhook `checkout.session.completed` + Abonnement `active|trial` → die Control Plane prüft Plan/Preis gegen die vorläufige Anmeldung, legt **Kunde**, Inhaber-Einladung (Passwort und MFA setzt der Inhaber selbst über `accept-invitation`) und **Abonnement** (`subscription.provision`) an. Fehlt der Webhook, holt der Abgleich es nach. Der Status-Aufruf (`GET /signup/{token}`) zeigt nur Fortschritt.
4. Bezahlseite abgebrochen/abgelaufen: nichts angelegt; vorläufige Anmeldungen verfallen nach 7 Tagen und werden gelöscht.
5. Bestehende Kunden kaufen/wechseln über `POST /customers/{id}/billing/checkout` (Planwechsel eines bezahlten Abonnements: gehostete Plan-Änderung; die Limits wechseln erst, wenn der Webhook den neuen Preis bestätigt: `subscription.change_plan`).

## Fähigkeiten

| Fähigkeit | Betreiber | Inhaber | Admin | Entwickler/Redakteur/Lesen |
|---|---|---|---|---|
| `billing.read` (Status, Rechnungen, Übersicht, Preise, Ereignisse; Kunden nur eigener Kunde) | ✓ | ✓ | ✓ | – |
| `billing.checkout` (Bezahlseite, Kundenportal) | – | ✓ | ✓ | – |
| `billing.manage` (Einstellungen, Preise, Abgleich, Verbindungstest) | ✓ | – | – | – |

Betreiber öffnen keine Bezahlseiten im Namen von Kunden. Zahlungsaktionen sind für Kunden nie `x-content`.

## Audit

`billing.settings.changed`, `billing.prices.mapped`, `billing.checkout.created`, `billing.portal.created`, `billing.webhook.received` (Ergebnis, Art, ID), `billing.status.changed` (Akteur `system:billing`, `metadata` mit Vorher/Nachher-Status und `verified_by`), `billing.suspend.triggered`, `billing.resume.triggered`, `billing.reconcile.run`. Nie: Schlüssel, Kartendaten, Nutzlasten.

## Ausfallverhalten

Anbieter nicht erreichbar → Lesen aus Zwischenspeicher mit `stale: true`, Aktionen `502 billing.provider_error`; Websites, Mail und laufende Abonnements bleiben unberührt, nichts wird gesperrt. Der Abgleich holt nach.

## Umsetzung (Arbeitsplan Q16)

Stand der Control Plane (`components/control-plane/src/Billing`), nur gegen simulierte Stripe-Antworten getestet:

- **Umgesetzt:** alle Operationen des Tags `Billing` außer Selbstregistrierung (`/signup*` bleibt 501, Beta, Backlog B1). Der Webhook verarbeitet **synchron** in der Anfrage (statt über den Messenger): ein Fehler beim Nachlesen beim Anbieter liefert `503`, das Ereignis bleibt `failed` und wird bei der Wiederholung des Anbieters erneut verarbeitet (Deduplizierung greift nur bei nicht fehlgeschlagenen Ereignissen). Unbekannte Abonnements werden mit `ignored` quittiert; der Abgleich oder das Ereignis `checkout.session.completed` verknüpft sie.
- **Additive Vertragsfelder:** `BillingOverview.subscriptions` (Zahlungsstand je verknüpftem Abonnement für die Betreiber-Sicht), `BillingPriceMappingInput.prices[].amount` (Produkt und Preis beim Anbieter anlegen, wenn `providerPriceId` fehlt), `BillingSettings(Input).invoicePrefix` (Stripe `invoice_prefix` je neuem Kunden, ergänzt um vier Zeichen der Kunden-ID), `Me.billingEnabled` (damit die Oberfläche ohne Connector `…/billing` nicht abfragt), `suspendedBy: billing` auch am Projekt.
- **Betreiber-Endpunkte** (`/system/billing*`, `/billing/overview`) verlangen `billing.manage`, auch wenn der Vertrag `billing.read` nennt: Inhaber und Admins halten `billing.read` nur für ihren Kunden.
- **Nicht umgesetzt:** nutzungsabhängige Positionen (der Vertrag definiert keine), Invoice Ninja (`422 billing.provider_unsupported`), Befund „fehlende Ereignisse über 1 h“, Rechnungsversand/Mahnschreiben (bleiben beim Anbieter). `nextInvoice` ist eine Näherung aus Periodenende und Preis (ohne Steuer).
- **Zeitgeber:** `nexus:billing:run` (alle paar Minuten) führt den planmäßigen Abgleich (`reconcileIntervalMinutes`) und den Mahnlauf aus.
