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

Signatur: Datei `{channel}.json.sig` = Base64(Ed25519 über die rohen Bytes von `{channel}.json`). **Zweite Signatur (HP-08):** `{channel}.json.mldsa.sig` = Base64(ML-DSA-65, rein, leerer Kontext, über dieselben Bytes). `NEXUS_UPDATE_PUBKEY` ist ein **Schlüsselsatz**: genau ein Ed25519-Schlüssel und höchstens ein ML-DSA-65-Schlüssel (PEM-Blöcke, sonst nichts). Nennt er den ML-DSA-65-Schlüssel, müssen **beide** Signaturen gelten (fehlt die zweite: `signature`, kein Rückfall); sonst wird `.mldsa.sig` nicht geladen. Gilt gleich für `vulnerabilities.json`. Zweites Secret `OPENNEXUS_UPDATE_FEED_PQ_SIGNING_KEY`.
Öffentlicher Schlüssel: `NEXUS_UPDATE_PUBKEY` (PEM oder Pfad; in Produktion Pflicht, kein Standardwert).

**Frische (Schutz vor Rollback/Replay):** `generatedAt` (RFC 3339) ist Pflicht und Teil der Signatur. Die Control Plane merkt sich je Kanal das höchste gesehene `generatedAt` und verwirft ältere Feeds. Feeds, die älter sind als `NEXUS_UPDATE_MAX_AGE_DAYS` (Standard 14), werden ebenfalls verworfen; der Herausgeber muss den Feed also regelmäßig neu signieren.

Jeder Fehler (Signatur, Form, veraltet, fehlerhafte Release) → Feed wird verworfen, Operator-Benachrichtigung `update.feed_invalid` mit `params: {channel, reason}` (`signature`, `shape`, `release`, `generatedAt`, `stale`, `rollback`, `insecure`, `unavailable`).

**Feed fehlt oder ist nicht erreichbar (`unavailable`: 404, Netzfehler, Zeitüberschreitung, Größenlimit) ist vorübergehend.** Direkt nach einem Release fehlt `stable.json` bis `feeds.yml` es hochgeladen hat (Minuten; `release.yml` ruft `feeds.yml` direkt nach dem Veröffentlichen auf). Deshalb: Liegt die letzte gültige Prüfung (`update.feedOkAt`) weniger als **48 Stunden** zurück, bleibt der Zustand unverändert (`update.available`, `feedValid`) und es gibt weder `update.feed_invalid` noch eine Änderung. Danach (oder ohne je gültigen Feed) gilt `unavailable` wie jeder andere Fehler. Inhaltliche Fehler (`signature`, `shape`, `release`, `generatedAt`, `stale`, `rollback`, `insecure`) sind nie vorübergehend.

**Abruf-Grenzen (`FeedSource`):** höchstens 5 Weiterleitungen, 10 s ohne Daten, 30 s gesamt; gestreamt mit Größenlimit: Update-Feed 4 MiB, `vulnerabilities.json` 16 MiB, `.sig` 64 KiB. Überschreitung = `unavailable`.

## Veröffentlichung durch den Hersteller

Die Feeds liegen als Release-Dateien auf GitHub; die Control Plane folgt der Weiterleitung von `latest/download` (Symfony HttpClient, bis 5 Weiterleitungen):

- `NEXUS_UPDATE_FEED=https://github.com/PROXCLOUT/Open-Nexus/releases/latest/download` → `stable.json`, `stable.json.sig`, `vulnerabilities.json`, `vulnerabilities.json.sig` am jeweils neuesten Release. `scripts/install.sh` trägt das (und `NEXUS_UPDATE_PUBKEY`) in `panel.env` ein, auch bei Updates, wenn die Zeilen fehlen (`install-panel.sh ensure-env`; vorhandene Werte und `APP_SECRET` bleiben).
- **Eigener Feed-Schlüssel** (Ed25519, Secret `OPENNEXUS_UPDATE_FEED_SIGNING_KEY`, lokal `~/.opennexus-release-keys/update-feed-key.pem`), getrennt vom Release- und vom Store-Schlüssel: ein Feed-Schlüssel signiert nie Software, ein Release-Schlüssel nie einen Feed. Der öffentliche Teil ist das Release-Asset `update-feed-pubkey.pem`; es steht in `SHA256SUMS` und ist damit durch die Release-Signatur gedeckt (der Installer prüft es darüber und legt es als `NEXUS_UPDATE_PUBKEY` ab).
- `.github/workflows/release.yml` (Tag `v*`) baut das Release mit dem Asset und ruft danach `.github/workflows/feeds.yml` auf. Dieser Workflow läuft zusätzlich **täglich**, listet die veröffentlichten Releases (ohne Entwürfe und Vorabversionen, nur `vX.Y.Z`), erzeugt `stable.json` (`generatedAt` = jetzt, höchstens 20 Versionen), signiert es und hängt es mit `gh release upload --clobber` an das `latest`-Release. Die tägliche Erneuerung hält die Frist `NEXUS_UPDATE_MAX_AGE_DAYS` ein. Das Secret fehlt: der Lauf bricht mit einer klaren Meldung ab.
- **Release-Text** = Tag-Nachricht (`git tag -a v1.2.0`): deutscher Text, optional eine Zeile `---en---` und der englische Text (ohne ihn gilt Deutsch auch für `en`); höchstens 1000 Zeichen je Sprache. Die Marke `[security]` irgendwo im Text setzt `security: true` und wird aus den Notizen entfernt.
- Ein Release vor der Feed-Einführung hat kein `update-feed-pubkey.pem`: der Installer meldet es und richtet keinen Feed ein; ein neues Release behebt das.

## Ablauf

1. **Prüfen** — Befehl `bin/console nexus:updates:check` (stündlich per Timer) oder `POST /api/v1/system/updates/check`.
2. Vergleich Semver: höchste Release im gewählten Kanal > installierte Version (`host.info.version`)?
3. **Benachrichtigen** — je neuer Version genau eine Notification (idempotent):
   - `key: "update.available"`, `params: {version, channel}`, `severity: "info"`
   - bei `security: true`: `key: "update.security_available"`, `severity: "critical"`
   - Zielgruppe `operator`. Kunden (Studio) sehen nur angekündigte Wartung (`maintenance.scheduled`).
4. **Anzeigen** — Operator-UI: Glocke + Banner; Release-Notes in Benutzersprache, Fallback `en`, dann `de`.
5. **Einspielen** — `POST /api/v1/system/updates/apply` ohne `confirm` liefert den Plan (Body `{"version"}` optional); mit `{"confirm": true, "version": "<Version aus dem Plan>"}` startet ein Job. `version` ist Pflicht und muss der aktuell verfügbaren Version entsprechen, sonst `409 update.version_changed` (der Betreiber bestätigt nur, was er gesehen hat) → nexusd `system.update.apply`.
   Erfolg/Fehlschlag erzeugt `update.applied` bzw. `update.failed`, aber erst, wenn das Ergebnis feststeht (siehe 6.).
6. **Ergebnis** — der Job wertet die Antwort von `system.update.apply` aus:
   - Fehler `update.unsupported_host` (409; ebenso 404/`op.not_implemented` eines älteren nexusd ohne die Operation) lässt den Job mit `update.unsupported_host` scheitern, `update.in_progress` (409) hängt sich an, wenn `host.info.update` einen laufenden Lauf **derselben** Version zeigt (Zustand wie nach dem Start), sonst scheitert der Job mit `update.in_progress`; auf Image-Hosts, deren Anfrage ablief, wiederholt der Job den Aufruf (hängt sich dort an). Jeder andere Fehler scheitert bzw. wird wiederholt wie üblich. Nie erzeugt ein Fehler `update.applied`.
   - **Image-Host** (`rebootRequired: true`, oder `false` ohne `host.info.update`, d. h. Version schon aktuell): die Version ist bereitgestellt, sofort `update.applied` `{version, previous, rebootRequired}`; der Neustart ist ein eigener Schritt.
   - **Installer-Host** (`rebootRequired: false` und `host.info.update` vorhanden): der Lauf ist nur **gestartet**; er startet nexusd und das Panel (Worker) neu, daher wartet kein Prozess darauf. Der Job endet mit `result.phase: "waiting"` und merkt den Lauf (`update.run`: `state: running`, `version`, `jobId`, `previous`, `startedAt`). `nexus:updates:check` (Timer) und `GET /system/updates` rufen zuerst `host.info` ab und schließen den Lauf **genau einmal** ab (Dedupe-Schlüssel: Job): `update.state: succeeded` für die Zielversion, oder `host.info.version` ≥ Zielversion ohne `failed`/`running` für sie → `update.applied` (`rebootRequired: false`), `update.available` und offene Hinweise bis zu dieser Version werden zurückgenommen; `update.state: failed` → `update.failed` mit Code `update.install_failed`; nach 30 Minuten ohne Ergebnis → `update.failed` mit `update.timeout`. Nicht erreichbares nexusd/Panel während des Neustarts ist kein Ergebnis (nächster Versuch). Beim Abschluss wird der Job mitgeführt (`result.phase: "applied"`, bzw. Status `failed` mit dem Fehlercode).
   - `UpdateStatus.run` (`state: running|succeeded|failed`, `version`, `startedAt`, `finishedAt?`, `code?`) zeigt dem Betreiber „Update läuft“ und das Endergebnis (Operator-UI: Hinweiszeile, aktualisiert sich bis zum Ende).

Kanäle wechseln: `PUT /api/v1/system/updates/channel`.

## Automatische Sicherheitsupdates im Wartungsfenster

Sicherheitsupdates (`security: true` in der verfügbaren Version) werden laut Konzept automatisch im Wartungsfenster eingespielt. Einstellungen (nur Betreiber): `GET/PUT /api/v1/system/maintenance`

```json
{ "window": { "weekday": null, "start": "03:00", "durationMinutes": 60, "timezone": "Europe/Berlin" }, "autoApplySecurity": true }
```

`weekday`: ISO 1 (Montag) bis 7 (Sonntag), `null` = täglich. Das Fenster darf über Mitternacht gehen. Standard: täglich 03:00, 60 Minuten, UTC, `autoApplySecurity: true`. Nur Sicherheitsupdates werden automatisch eingespielt; normale Updates bleiben manuell.

Befehl `bin/console nexus:maintenance:run` (alle paar Minuten per Timer; prüft zuerst den Feed wie `nexus:updates:check`):

1. Gibt es kein Sicherheitsupdate oder ist `autoApplySecurity` aus: nichts tun.
2. **Ankündigung** (einmal je Version, idempotent): Notification `update.auto_scheduled` `{version, start}` (`info`, Zielgruppe `operator`) sowie je Projekt `maintenance.scheduled` `{start}` (`info`, Zielgruppe `customer`, Studio zeigt sie; E-Mail an die Inhaber). `start` ist der Beginn des laufenden oder nächsten Fensters (UTC, RFC 3339).
3. **Einspielen**: liegt „jetzt“ im Fenster und gibt es für diese Version noch keinen `system.update`-Job (auch keinen fehlgeschlagenen: wiederholen entscheidet der Betreiber), wird derselbe Job wie beim manuellen Einspielen angelegt, Akteur `system`. Der Plan (`plan.apply_update`, `plan.reboot_required`) steht im Audit-Log als Eintrag `system.update.auto`; Ergebnis wie gewohnt `update.applied` bzw. `update.failed`.

Das Ändern der Einstellungen steht im Audit-Log (`system.maintenance.update`).

Weitere Zustellwege (E-Mail, Webhook, Ruhezeiten; Push folgt) sind in [webhooks.md](webhooks.md) beschrieben.
