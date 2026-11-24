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
