# Vertrag: Support-Zugriff und „Als Kunde ansehen“

Schemas und Operationen: [openapi.yaml](openapi.yaml), Tag `Security` (`/subscriptions/{id}/support-access*`, `/impersonations*`). Grundlage: [ADR-0011](../docs/decisions/adr-0011-environments-security-contracts.md), [Begleitdokument 1](../docs/vision/festung-build-store.md) 3.1. Es gibt zwei Wege, auf Kundendaten zuzugreifen; beide sind **für den Kunden sichtbar** und auditiert.

| | Support-Freigabe (`kind: grant`) | Als Kunde ansehen (`kind: impersonation`) |
|---|---|---|
| Wer handelt | Betreiber mit eigener Identität | Betreiber **als** Kundenbenutzer (Sitzung des Zielbenutzers) |
| Rechte | Bereich und Inhaltstypen der Freigabe, höchstens 24 h | genau die Rechte des Zielbenutzers, höchstens 60 min |
| Zweck | Logs, Umgebungswerte, Datenbank, Sicherungen, Beweise | Kundenansicht 1:1 nachvollziehen („so sieht der Kunde das“) |

## Support-Freigaben (Kurzfassung)

Befristete (≤ 24 h), begründete, widerrufbare `SupportAccessGrant` je Bereich und Inhaltstyp; ohne sie `403 support.access_required` an Operationen mit `x-content`. Jede Nutzung: `support_access.used`. Details in der OpenAPI-Beschreibung der Operationen und in [events.md](events.md). Neu: Feld `kind: grant | impersonation` an `SupportAccessGrant`, damit Kunden **eine** Liste sehen.

## Betreiberrollen und `content.access` (ADR-0021)

Betreiber haben eine Rolle (`Administrator`, `Support`, `Techniker`, `Nur lesen` oder eine eigene). Hält die Rolle die Fähigkeit **`content.access`** (Administrator immer), entfällt die Support-Freigabe für Operationen mit `x-content`; **jeder** solche Zugriff wird trotzdem festgehalten:

**Was als Kundeninhalt zählt (Stand 2026-11-29, Prüfpunkt 2):** nicht nur Operationen, die Inhalt zurückgeben, sondern auch die, die einen Weg zum Inhalt schaffen: SSH-Benutzer anlegen/ändern/Passwort setzen, Cron-Aufträge anlegen/ändern/ausführen samt Läufen, Postfach-Passwort, App-Passwort und Weiterleitung. Mitglieder und Rollen eines Kunden (`inviteCustomerUser`, `updateCustomerUser`, `addSubscriptionMember`, `updateSubscriptionMember`) verlangen von einem Betreiber, der dort nicht selbst Mitglied ist, `content.access` (Audit `operator.content_access`, `content_type: members`) oder eine uneingeschränkte Freigabe (`403 support.access_required`); der erste Benutzer eines Kunden ohne Benutzer ist frei. **Inhaltstyp:** Operationen mit eigenem Typ (`logs`, `env`, `database`, `backups`, `evidence`, `mail`) brauchen eine Freigabe, die diesen Typ nennt; alle anderen `x-content`-Operationen (Dateien, Terminal, SSH, Cron, Mitglieder, Malware-Berichte, WordPress-Passwort) brauchen eine Freigabe für **alle** Typen (der Standard, wenn `contentTypes` fehlt).

- Audit `operator.content_access` (Kategorie `support`; `metadata`: `operation`, `content_type`, `scope {type, id}`, `operator_role`), mit `customer_id` und `subscription_id`; im Zugriffsprotokoll des Kunden (`GET /subscriptions/{id}/audit`) mit den Kunden-Metadaten `operation`, `content_type`, `scope`.
- Ereignis `operator.content_access` an Inhaber und Admins des Kunden, solange `security.notifyCustomerOnOperatorAccess` (Standard `true`, erneute Bestätigung bei Änderung) gesetzt ist. Abschalten verhindert nur die Benachrichtigung, nie den Audit-Eintrag.
- Rollen mit **Support-Rolle** (ohne `content.access`) verhalten sich wie bisher: `403 support.access_required` ohne aktive Freigabe, `support_access.denied` im Audit.
- Dienstkonten und persönliche Tokens erhalten `content.access` nie.

Rollen und Zuweisungen: nur Administratoren, `x-reauth`, nie mehr Fähigkeiten als der Bearbeitende hält (`403 operator.role_escalation`), der letzte Administrator bleibt (`409 operator.last_administrator`). Fehlercodes: `operator.role_escalation` (403), `operator.last_administrator`, `operator.role_builtin`, `operator.role_in_use` (409), `operator.not_found`, `operator.role_not_found` (404).

## Als Kunde ansehen

### Ablauf

1. Betreiber ruft `POST /impersonations` auf (Fähigkeit `support.impersonate`, `X-Nexus-Reauth` Pflicht) mit `{targetUserId, reason (10–500 Zeichen), mode: view|act, durationMinutes (5–60, Standard 30)}`.
2. Prüfungen: Feature an (`security.impersonation.enabled`, sonst `409 impersonation.disabled`); Ziel ist ein Kundenbenutzer (hat der Zielbenutzer eine Plattformrolle: `403 impersonation.forbidden_target`); Dauer ≤ `maxMinutes`; `mode: act` braucht zusätzlich `support.impersonate.act`.
3. Ist `mode: act` und `requireCustomerApprovalForAct` gesetzt: Antwort **`202`** mit `status: pending_approval`. Der Kunde (Inhaber/Admin, `support.access.manage`) sieht den Eintrag in der Support-Liste und bestätigt über den vorhandenen Ablauf `POST /subscriptions/{subscriptionId}/support-access/{id}/approve` (die `id` ist die der Impersonation) oder lehnt per `DELETE …/support-access/{id}` ab (`denied`). Die Frist beginnt mit der Bestätigung. Der in der `202`-Antwort gelieferte Token ist bis dahin unwirksam (`401 impersonation.pending_approval`).
4. Sonst **`201`** mit `Impersonation {id, token, mode, status: active, expiresAt, startedAt, reason, operator, target}`. `token` erscheint nur hier. Die UI öffnet damit die Kundenansicht (eigener Tab/Fenster, eigenes Token; die Betreibersitzung bleibt unberührt) mit **dauerhaftem, nicht schließbarem Banner**.
5. `GET /impersonations/current` (mit dem Impersonationstoken) liefert die Sitzung mit `remainingSeconds` fürs Banner; nach Ablauf `401 impersonation.expired`. `GET /me` mit dem Token enthält `impersonation: {id, mode, expiresAt, reason, operator}` (sonst `null`).
6. Ende: `DELETE /impersonations/{id}` (mit Impersonationstoken oder Betreibertoken), Ablauf der Frist, Widerruf durch den Kunden (`DELETE …/support-access/{id}`) oder Ausschalten des Features. Wirkt sofort; das Token ist danach ungültig.

### Rechte: nie mehr als der Zielbenutzer

- Fähigkeiten und Mitgliedschaften der Sitzung sind **genau** die des Zielbenutzers zum Zeitpunkt jeder Anfrage (kein Zuschlag aus Betreiberrechten, keine Plattformfähigkeiten). Verliert der Zielbenutzer Rechte, gilt das sofort.
- **`view`:** jede Anfrage außer `GET`/`HEAD` → `403 impersonation.read_only`. Gelesen wird genau, was der Zielbenutzer sieht.
- **`act`:** schreibende Aktionen nach den Rechten des Zielbenutzers, mit den Einschränkungen unten. Zerstörende Aktionen behalten ihre normalen Schutzmechanismen (Plan und Bestätigen, `x-reauth` und `x-approval` gelten für die imitierte Sitzung nicht als erfüllt: sie sind für den Betreiber **nicht** erreichbar, `403 auth.reauth_required` bzw. `approval.required` bleibt bestehen und kann nicht über die Betreiberidentität nachgeholt werden).
- **Inhaltszugriff ist für den Kunden sichtbar:** jede Anfrage auf `x-content`-Daten (Logs, Umgebungswerte, Sicherungen, …) erzeugt `support_access.used` mit `content`, zusätzlich zum Eintrag der Impersonation in der Support-Liste des Kunden.

### Immer verboten (auch in `act`): `403 impersonation.forbidden_action`

Passwort-, MFA-, Passkey-, Sitzungsverwaltung des Zielbenutzers (`updateMe` ist ebenfalls gesperrt, das Profil ist nur lesbar; `listMySessions`, `revokeMySession`, `revokeOtherSessions`, `startTotpEnrollment`, `verifyTotpEnrollment`, `disableTotp`, `regenerateRecoveryCodes`, `registerPasskey`, `getPasskeyRegistrationOptions`, `deletePasskey`, `getMfaStatus`, `listLoginHistory`), Anlegen und Widerrufen von API- und KI-Token (`createApiToken`, `revokeApiToken`, `createAiKey`, `revokeAiKey`), Zahlungsmittel/Bezahlseite/Kundenportal der Abrechnung (`createCheckoutSession`, `createBillingPortalSession`), Konto- und Kundenlöschung (`deleteCustomer`, Mitglied entfernen/Inhaber ändern), Einladungen annehmen, **eine weitere Impersonation starten** (`createImpersonation`), **Support-Freigaben bestätigen oder widerrufen** (`approveSupportAccessGrant`, `revokeSupportAccessGrant`, `createSupportAccessGrant`), Integrations- und Dienstkonto-Verwaltung (nicht Kundensache, ohnehin ohne Rechte). Die Sperrliste ist eine feste Menge von `operationId`s in der Control Plane; ein Test prüft, dass jede Operation für Token, Zugangsdaten, Zahlung, Löschung des Kontos entweder dort steht oder dem Zielbenutzer ohnehin fehlt.

### Ziele

Nur Kundenbenutzer. Hat der Zielbenutzer eine Plattformrolle (Betreiber): `403 impersonation.forbidden_target`. Nicht gefundene oder nicht sichtbare Benutzer: `404 user.not_found`. Gesperrte Kunden/Abonnements: Ansehen (`view`) ist erlaubt, `act` ist wie für den Benutzer selbst eingeschränkt (`customer.suspended`).

### Einstellungen (`security.impersonation`, Abschnitt `security`, `settings.manage`, bedingte erneute Bestätigung)

| Feld | Standard | Bedeutung |
|---|---|---|
| `enabled` | `true` | Feature an/aus; aus beendet laufende Sitzungen |
| `maxMinutes` | `60` | Obergrenze für `durationMinutes` (5–60) |
| `requireCustomerApprovalForAct` | `false` | `act` wartet auf Bestätigung des Kunden (`202`) |
| `notifyCustomer` | `true` | Benachrichtigung bei Start und Ende; Abschalten ist auditiert. Die Sichtbarkeit in der Support-Liste des Kunden besteht **immer** |

Je Feld i18n: `settings.security.impersonation.<feld>.label|hint|help|example`.

### Audit und Ereignisse

- Audit ([audit-events.md](audit-events.md)): `support.impersonation.requested|approved|denied|started|ended|expired|revoked` **immer**; in `act` zusätzlich **jede Anfrage** der Sitzung mit `actor: {type: support, id: <operator>, on_behalf_of: <target>}`, `metadata.impersonation_id`, `metadata.mode`; in `view` jede Anfrage auf `x-content`. Kategorie `support`.
- Ereignisse ([events.md](events.md)): `support.impersonation_requested` (Kunde, bei `pending_approval`), `support.impersonation_started`, `support.impersonation_ended` (Zielgruppe `customer` und `operator`). Kunden-Benachrichtigung standardmäßig an (`notifyCustomer`).
- Das Banner zeigt Modus, Betreiber, Grund und die Restzeit (`metrics`-unabhängig aus `remainingSeconds`); bei Ablauf kehrt die UI automatisch zur Betreiberansicht zurück.

### Fehlercodes

`impersonation.not_found` (404), `impersonation.expired` (401), `impersonation.pending_approval` (401), `impersonation.read_only` (403), `impersonation.forbidden_action` (403, `params.operationId`), `impersonation.forbidden_target` (403), `impersonation.disabled` (409), `impersonation.duration_invalid` (422, `params.max`). Texte: [i18n.md](i18n.md).

### Regel

**Nie mehr Rechte als der Zielbenutzer, nie unsichtbar:** Der Kunde sieht jede Impersonation (Zeit, Betreiber, Modus, Grund) in seiner Support-Liste und jeden Inhaltszugriff als Ereignis; ein Betreiber kann weder die Sichtbarkeit noch das Protokoll abschalten.
