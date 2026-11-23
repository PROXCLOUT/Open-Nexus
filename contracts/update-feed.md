# Vertrag: Update-Feed und Update-Benachrichtigung

Ziel: Betreiber erfahren **ohne Shell** und **in ihrer Sprache**, dass ein Update bereitsteht — und spielen es per Plan-und-Bestätigen ein.

## Feed

Pro Kanal eine Datei: `{feed_base}/{channel}.json` (`stable`, `candidate`, `edge`).
Konfiguration in der Control Plane: `NEXUS_UPDATE_FEED` (`https://`-URL oder lokaler Pfad; `http://` wird abgelehnt; Entwicklung: `components/control-plane/fixtures/update-feed`).

```json
{
  "channel": "stable",
  "generatedAt": "2026-11-23T08:00:00Z",
  "releases": [
    {
      "version": "0.2.0",
      "publishedAt": "2026-11-20T10:00:00Z",
      "security": true,
      "notes": { "de": "Sicherheitsupdate für den Edge.", "en": "Security update for the edge." }
    }
  ]
}
```

Signatur: Datei `{channel}.json.sig` = Base64(Ed25519 über die rohen Bytes von `{channel}.json`).
Öffentlicher Schlüssel: `NEXUS_UPDATE_PUBKEY` (PEM oder Pfad; in Produktion Pflicht, kein Standardwert).

**Frische (Schutz vor Rollback/Replay):** `generatedAt` (RFC 3339) ist Pflicht und Teil der Signatur. Die Control Plane merkt sich je Kanal das höchste gesehene `generatedAt` und verwirft ältere Feeds. Feeds, die älter sind als `NEXUS_UPDATE_MAX_AGE_DAYS` (Standard 14), werden ebenfalls verworfen; der Herausgeber muss den Feed also regelmäßig neu signieren.

Jeder Fehler (Signatur, Form, veraltet, fehlerhafte Release) → Feed wird verworfen, Operator-Benachrichtigung `update.feed_invalid` mit `params: {channel, reason}` (`signature`, `shape`, `release`, `generatedAt`, `stale`, `rollback`, `insecure`, `unavailable`).

## Ablauf

1. **Prüfen** — Befehl `bin/console nexus:updates:check` (stündlich per Timer) oder `POST /api/v1/system/updates/check`.
2. Vergleich Semver: höchste Release im gewählten Kanal > installierte Version (`host.info.version`)?
3. **Benachrichtigen** — je neuer Version genau eine Notification (idempotent):
   - `key: "update.available"`, `params: {version, channel}`, `severity: "info"`
   - bei `security: true`: `key: "update.security_available"`, `severity: "critical"`
   - Zielgruppe `operator`. Kunden (Studio) sehen nur angekündigte Wartung (`maintenance.scheduled`).
4. **Anzeigen** — Operator-UI: Glocke + Banner; Release-Notes in Benutzersprache, Fallback `en`, dann `de`.
5. **Einspielen** — `POST /api/v1/system/updates/apply` ohne `confirm` liefert den Plan (Body `{"version"}` optional); mit `{"confirm": true, "version": "<Version aus dem Plan>"}` startet ein Job. `version` ist Pflicht und muss der aktuell verfügbaren Version entsprechen, sonst `409 update.version_changed` (der Betreiber bestätigt nur, was er gesehen hat) → nexusd `system.update.apply`.
   Erfolg/Fehlschlag erzeugt `update.applied` bzw. `update.failed`.

Kanäle wechseln: `PUT /api/v1/system/updates/channel`. Sicherheitsupdates werden laut Konzept automatisch im Wartungsfenster eingespielt — **nicht Teil dieses Durchgangs** (nur Benachrichtigung + manuelles Einspielen).

Weitere Zustellwege (E-Mail, Push, Webhook, Ruhezeiten) folgen; die Notification-Struktur (Schlüssel + Parameter) ist dafür schon sprachneutral.
