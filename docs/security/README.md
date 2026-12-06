# Sicherheitsmodell

Quelle: Gesamtkonzept Kapitel 12–14. Meldeweg: [SECURITY.md](../../SECURITY.md).

## Ebenen

| Ebene | Maßnahmen |
|---|---|
| Lieferkette | Reproduzierbare Images, Signaturen, SBOM, Transparenz-Log |
| Boot & System | Secure Boot, Nur-Lese-Root, keine Paketverwaltung, A/B + Rollback |
| Host | `nexusd` mit Operationsliste, kein SSH-Orchestrierung, nftables default-deny, AppArmor; seltene Socket-/Protokollmodule per `modprobe.d` gesperrt (`install <modul> /bin/false`, BC-30) |
| Mandanten | Zelle pro Projekt, eigenes Netz, optional VM |
| Builds | Wegwerf-Zellen, keine Produktiv-Secrets |
| Daten | Dataset-Verschlüsselung, verschlüsselte Backups, Object-Lock |
| Identität | Passkeys für Betreiber, zeitlich begrenzter Support, Step-up |
| Edge | WAF, Rate-Limits, CrowdSec, Bot-Schutz ab Werk |
| KI | Freigabe, Trennung, Training offline, signierte Modelle |
| Mail | Eigene Zelle/IP, Limits, Missbrauchssperre |
| Audit | Unveränderlich, exportierbar |

## Host-Härtung: Kernelmodule (BC-30)

`scripts/host-setup.sh` sperrt das Nachladen seltener Socket-Familien und Protokolle (AF_ALG, vsock, RDS, TIPC, SCTP, DCCP, L2TP, X.25, AX.25, AppleTalk, CAN, ATM, PHONET, IEEE 802.15.4, CAIF, NFC, KCM, SMC, RXRPC, QRTR, MCTP, PPPoE, Bluetooth u. a.) in `/etc/modprobe.d/opennexus-blocklist.conf` mit `install <modul> /bin/false`. Das gilt für jede ABI und jede Zelle, auch für 32-Bit-Programme, deren `socket`-Aufrufe die Seccomp-Regeln von nexusd nicht erreichen (liblxc legt sie auf i386 nicht an), und für Protokolle innerhalb von `AF_INET`/`AF_INET6`. Liste, Ausnahmen und Rückbau: [installation.md](../betrieb/installation.md#kernelmodule-seltene-protokolle-sind-gesperrt). Die Seccomp-Socket-Regeln von nexusd sind eine Erlaubnisliste (nur `AF_UNIX`, `AF_INET`, `AF_INET6`, `AF_NETLINK`).

## Verantwortungsgrenze

Plattform sichert System und Isolation. Veraltete App in der Zelle bleibt unsicher — Schaden soll in der Zelle bleiben. Scan + verständliche Meldung sind Produktfeature.

`[Wahrscheinlich]` Externer Audit vor 1.0 ist Pflicht.

## Erreichbarkeit und Zugänglichkeit

- Workloads unabhängig von Control Plane
- Selbstheilung: Health-Check → Neustart → Rollback → Alarm
- WCAG 2.2 AA; Kundensicht mobil zuerst; DE/EN
- Bot-Prüfungen brauchen barrierefreien Ausweg

## Prüfungen und Risiken

- Testplan: [securitytesting.md](securitytesting.md)
- Unabhängige Prüfungen: [Prüfpunkt 1](reviews/2026-11-pruefpunkt-1.md) (nexusd, Host, Netz), [Prüfpunkt 2](reviews/2026-11-29-pruefpunkt-2.md) (Control Plane, Rollen, Freigaben, Mail, vorgemerkte Punkte)
- [Risikoliste](risikoliste.md): offene Risiken und die Entscheidungen, die der Betreiber treffen muss

