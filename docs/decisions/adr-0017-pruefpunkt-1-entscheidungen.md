# ADR-0017: Entscheidungen aus Prüfpunkt 1 (zweite Signatur, Unumkehrbares, nexusd-Ausfall)

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-24 |
| Konfidenz | `[Wahrscheinlich]` |
| Anlass | [Unabhängige Prüfung Prüfpunkt 1](../security/reviews/2026-11-pruefpunkt-1.md), Abschnitt 6 (offene Architekturentscheidungen) |

## Kontext

Die unabhängige Prüfung vor dem ersten Einsatz mit echten Daten fand 8 hohe Befunde. Drei davon brauchen Grundsatzentscheidungen: Wie unabhängig muss die zweite Signatur sein (B-04/B-05)? Was gilt als unumkehrbar (B-03)? Was passiert bei einem Ausfall von nexusd (B-01/B-07)?

## Entscheidungen

1. **Eigene Genehmiger-Passkeys, an den Node gebunden.** Genehmiger werden nur lokal am Server registriert (`nexusd approver add`). Sie haben eine eigene Herkunft (`origin`/`rpId`) und sind getrennt von den Anmelde-Passkeys der Control Plane. Ein Anmelde-Passkey wird als Genehmigung abgelehnt. Die Challenge enthält die Node-Kennung, sodass eine Freigabe nur auf genau einem Server gilt. Hardware-Schlüssel sind empfohlen, aber keine Pflicht.
2. **Automatischer Schnappschuss vor jeder Datenvernichtung.** Vor `files.delete`, `files.write` (Überschreiben), `files.move` über Bestehendes, `workload.delete` mit `purgeData`, `database.delete` und `snapshot.restore` legt **nexusd selbst** einen geschützten Schnappschuss an. Dieser lässt sich nur mit zweiter Signatur löschen und läuft nach einer Frist ab. Endgültig verloren ist etwas nur durch Löschen einer Zelle oder eines geschützten Schnappschusses mit zweiter Signatur. Der Alltag bleibt damit schnell, und eine übernommene Control Plane kann nichts endgültig vernichten.
3. **Firewallregeln unabhängig von nexusd laden (sicher geschlossen).** nexusd schreibt die Zellenregeln atomar auf Platte. Ein eigener systemd-Dienst (`opennexus-cell-firewall`) lädt sie vor `incus.service`. Schlägt das Laden fehl, starten die Zellen nicht. Gestoppte oder zum Löschen markierte Zellen bekommen `boot.autostart=false`. Ein Ausfall von nexusd nimmt laufende Websites nicht vom Netz, aber keine Zelle läuft je ohne Regeln.

## Konsequenzen

- Der nexusd-Vertrag ändert sich: Die Challenge enthält die Node-Kennung, und eine Genehmigung mit dem Typ Anmelde-Passkey ist ausgeschlossen. Dazu kommt `snapshot.protected` mit eigener Ablauffrist sowie der Firewall-Dienst samt Abnahmetest (T-01).
- Die Umsetzung erfolgt in Stufe A der Aufgabenliste aus dem Prüfbericht. Danach folgt eine erneute Vorlage „echte Daten“ mit den Abnahmetests auf der VM.

## Nachtrag 2026-11-28: eine Unterschrift für mehrere Zellen, eine Abfrage statt zwei

Anlass (Betreiber, echter Host, „Endgültig löschen“ eines Projekts mit drei Umgebungen): erst Anmelde-Bestätigung (Passwort/Passkey/Handy), dann „Mit Passkey unterschreiben“, dann noch zweimal; der Passkey-Dialog schien nach der PIN nichts zu tun.

1. **Sammelfreigabe.** Eine Signatur deckt eine Menge von Zielen **eines Servers** ab. Challenge = `SHA-256(op "\n" nodeId "\n" "batch:" + sortierte Ziele "\n" nonce "\n" notAfter)`; nexusd nimmt dieselbe Assertion für jedes gelistete Ziel genau einmal an (je Nonce die verbrauchten Ziele und der `signCount`, fail-closed persistiert). Keine Wiederverwendung für andere Ziele, andere Operationen (`cell.purge` ≠ `cell.purge_now`), andere Server, nach Ablauf oder zweimal für dasselbe Ziel. Die Einzelfreigabe je Zelle bleibt unverändert gültig (Rückfall, Freigabeseite Stufe B). Sicherheitsniveau: weiterhin eine menschliche Passkey-Signatur über genau diese Aktion und genau diese Ziele, von nexusd geprüft; die Menge der Ziele steht in der signierten Challenge. Vertrag: [nexusd-ops.md](../../contracts/nexusd-ops.md), „Sammelfreigabe“.
2. **Die Passkey-Signatur gilt als frische Anmeldebestätigung.** Eine gültige Freigabe-Assertion des angemeldeten Benutzers (Browser-Zeremonie, Passkey mit Benutzerverifikation, Challenge dieser Sitzung, einmalig) beweist dieselbe Person und ist frisch; die Control Plane akzeptiert sie bei `x-approval`-Operationen anstelle von `X-Nexus-Reauth` (sie prüft die Signatur selbst gegen den Anmelde-Passkey; nexusd prüft sie unabhängig davon als Zweitsignatur). Der Plan (`confirm: false`, ändert nichts) verlangt bei diesen Operationen keine erneute Anmeldung mehr, wenn die Person einen Passkey hat; ausgeführt wird nur mit Token **oder** Signatur. Ohne Passkey (Passwort/TOTP) und für alle Operationen ohne zweite Signatur bleibt `X-Nexus-Reauth` unverändert Pflicht. Impersonation erfüllt es nie.
3. Für den **nächsten Fable-Prüfpunkt** vorgemerkt: Sammelfreigabe (Zustand `batches`, Wiederverwendungsgrenzen, Listenbindung), Reauth-durch-Freigabe (Plan ohne Reauth, Prüfung der Assertion in `SecurityGate`/`ApprovalReauth`, Sitzungsbindung der Challenge).


## Nachtrag 2026-11-28 (2): Freigabeseite mit Rückgabe, Sammelfreigabe und Reauth durch Umschlag

Entscheidung des Betreibers: Zweite Signaturen laufen über die eigene Freigabeseite von nexusd auf eigener Herkunft (`approve.<domain>`, B-04) mit einem **eigenen Genehmiger-Passkey**, nie mit dem Anmelde-Passkey des Panels. Damit das angenehm bleibt:

1. **Automatische Rückgabe.** Die Oberfläche öffnet die Seite per `window.open` (Opener bleibt erhalten); nach der Signatur sendet die Seite den Umschlag per `window.opener.postMessage` **nur** an eine Anmelde-Herkunft, die nexusd selbst kennt (`--login-origin`, über `/approve/info`), nie `*` und nie an eine Herkunft allein aus dem Link. Die Oberfläche nimmt Nachrichten nur von `ApprovalChallenge.approvalOrigin` (aus `NEXUSD_APPROVAL_URL`), nur vom selbst geöffneten Fenster und nur in der Form `{type:"opennexus.approval", envelope}` an; Nonce und Ablauf setzt sie aus der eigenen Challenge. Rückfall: Kopieren und Einfügen; blockiertes Pop-up: Knopf „Freigabeseite öffnen“. Folge: Die Seite sendet `Cross-Origin-Opener-Policy: unsafe-none` statt `same-origin` (sonst kein `window.opener`); Framing bleibt verboten. Restrisiko: Ein Fenster, das die Seite öffnet und `window.opener` hat, kann nichts lesen; die Nachricht enthält nur die Signatur, die ohnehin an die Control Plane gehen soll.
2. **Sammelfreigabe auf der Seite.** Fragment mit `targets=a,b,c`; die Seite zeigt Operation, Server, Zellenliste, Ablauf, sortiert und signiert `batch:`+Liste exakt wie nexusd prüft. Die Control Plane erlaubt Sammel-Challenges auch mit `NEXUSD_APPROVAL_URL` (`approval.batch_unsupported` bleibt nur für Operationen ohne Sammelfreigabe).
3. **Reauth durch Umschlag.** Für Benutzer ohne Anmelde-Passkey ersetzt ein Umschlag der Freigabeseite die Passwort-Reauth beim ausführenden Request, wenn er zu einer unverbrauchten Challenge **dieser Person und Sitzung** gehört, vollständig ist und Nonce, Ablauf (und bei einer Sammelfreigabe die Zellenliste) der Challenge nennt. Die Control Plane kann die Signatur nicht prüfen (Genehmiger-Schlüssel liegen nur bei nexusd); die Bindung an genau Operation und Ziel und das Verbrauchen der Challenge macht `Approvals::fromAssertion` im selben Request, die Signatur prüft nexusd. Ein gefälschter Umschlag öffnet also nichts, scheitert aber erst dort (`approval.invalid`) statt vorher an der Reauth.
4. Für den **nächsten Fable-Prüfpunkt** vorgemerkt: `postMessage`-Rückgabe (Zielherkunft, Nachrichtenprüfung, COOP `unsafe-none`), Seite für Sammelfreigaben (Listenbindung, `parseFragment`), `ApprovalReauth::envelopeBelongsToSession` (Reauth ohne Signaturprüfung durch die Control Plane: reicht die Bindung an Sitzung/Challenge, oder soll `X-Nexus-Reauth` für Umschläge bleiben?).
