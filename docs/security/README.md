# Sicherheitsmodell

Quelle: Gesamtkonzept Kapitel 12–14. Meldeweg: [SECURITY.md](../../SECURITY.md).

## Ebenen

| Ebene | Maßnahmen |
|---|---|
| Lieferkette | Reproduzierbare Images, Signaturen, SBOM, Transparenz-Log |
| Boot & System | Secure Boot, Nur-Lese-Root, keine Paketverwaltung, A/B + Rollback |
| Host | `nexusd` mit Operationsliste, kein SSH-Orchestrierung, nftables default-deny, AppArmor |
| Mandanten | Zelle pro Projekt, eigenes Netz, optional VM |
| Builds | Wegwerf-Zellen, keine Produktiv-Secrets |
| Daten | Dataset-Verschlüsselung, verschlüsselte Backups, Object-Lock |
| Identität | Passkeys für Betreiber, zeitlich begrenzter Support, Step-up |
| Edge | WAF, Rate-Limits, CrowdSec, Bot-Schutz ab Werk |
| KI | Freigabe, Trennung, Training offline, signierte Modelle |
| Mail | Eigene Zelle/IP, Limits, Missbrauchssperre |
| Audit | Unveränderlich, exportierbar |

## Verantwortungsgrenze

Plattform sichert System und Isolation. Veraltete App in der Zelle bleibt unsicher — Schaden soll in der Zelle bleiben. Scan + verständliche Meldung sind Produktfeature.

`[Wahrscheinlich]` Externer Audit vor 1.0 ist Pflicht.

## Erreichbarkeit und Zugänglichkeit

- Workloads unabhängig von Control Plane
- Selbstheilung: Health-Check → Neustart → Rollback → Alarm
- WCAG 2.2 AA; Kundensicht mobil zuerst; DE/EN
- Bot-Prüfungen brauchen barrierefreien Ausweg
