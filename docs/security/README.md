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
| Daten | Backups verschlüsselt (restic, AES-256); Geheimnisse der Control Plane AES-256-GCM mit Schlüssel je Zweck (HP-07). **Platten und Zellen-Pool richtet OpenNexus nicht verschlüsselt ein** (HP-09): Verschlüsselung ruhender Daten ist Sache des Betreibers, siehe [installation.md](../betrieb/installation.md#ruhende-daten-verschlusselung-ist-betreibersache-hp-09) |
| Identität | Passkeys für Betreiber (Pflicht), vier feste Betreiberrollen, zeitlich begrenzter Support, Step-up |
| Edge | WAF, Rate-Limits, CrowdSec, Bot-Schutz ab Werk |
| KI | Freigabe, Trennung, Training offline, signierte Modelle |
| Mail | Eigene Zelle/IP, Limits, Missbrauchssperre |
| Audit | Unveränderlich, exportierbar |

## Host-Härtung: Kernelmodule (BC-30)

`scripts/host-setup.sh` sperrt das Nachladen seltener Socket-Familien und Protokolle (AF_ALG, vsock, RDS, TIPC, SCTP, DCCP, L2TP, X.25, AX.25, AppleTalk, CAN, ATM, PHONET, IEEE 802.15.4, CAIF, NFC, KCM, SMC, RXRPC, QRTR, MCTP, PPPoE, Bluetooth u. a.) in `/etc/modprobe.d/opennexus-blocklist.conf` mit `install <modul> /bin/false`. Das gilt für jede ABI und jede Zelle, auch für 32-Bit-Programme, deren `socket`-Aufrufe die Seccomp-Regeln von nexusd nicht erreichen (liblxc legt sie auf i386 nicht an), und für Protokolle innerhalb von `AF_INET`/`AF_INET6`. Liste, Ausnahmen und Rückbau: [installation.md](../betrieb/installation.md#kernelmodule-seltene-protokolle-sind-gesperrt). Die Seccomp-Socket-Regeln von nexusd sind eine Erlaubnisliste (nur `AF_UNIX`, `AF_INET`, `AF_INET6`, `AF_NETLINK`).

## Transport und quantensicherer Schlüsselaustausch (Härtung HP-01, HP-02, HP-05, HP-06; 2026-12-06)

Ziel: Mitschnitte von heute sollen auch gegen spätere Quantenrechner sicher bleiben (Harvest now, decrypt later). Genutzt wird **nur der hybride Schlüsselaustausch** (X25519MLKEM768 in TLS 1.3, `mlkem768x25519-sha256` bzw. `sntrup761x25519-sha512` in SSH); reines ML-KEM wird bewusst nicht verwendet. Signaturen bleiben klassisch (Ed25519): eigener Arbeitsstrang. Details und Belege: [Prüfbericht HP-01 bis HP-23](reviews/2026-12-haertung-pqc-minimierung.md), Abschnitt „Umsetzung Transport“.

| Strecke | Stand |
|---|---|
| Öffentlicher Edge (`p-edge`, Panel-Listener) | signierter Edge-Caddy 2.11.x ist Pflicht, kein Debian-Caddy; TLS 1.3 Pflicht, Gruppen `x25519mlkem768`, `x25519`; kein HTTP/3; kein `Server`-Kopf; HSTS am Panel-Listener |
| Eingang | Standard `direct` (TLS endet am eigenen Edge); Cloudflare Tunnel nur mit `--ingress tunnel` (R-18) |
| nexusd, nexus-relay (Go) | jede `tls.Config` TLS 1.3 mit X25519MLKEM768 zuerst (`internal/tlspolicy`, Test verbietet Konfigurationen ohne `MinVersion`); `nexusd join` hybrid-only; Registry- und Freigabeseite-Clients mit Rückfall X25519 |
| nexusd lokal | nur Unix-Socket; TCP `127.0.0.1:7710` nur mit `--nexusd-tcp` (Dev-Stack) |
| Control Plane (PHP) | eigene https-Endpunkte TLS 1.3 Minimum; externe Ziele (Update-Feed, Cloudflare-API, Stripe, KI-Anbieter, Kunden-Webhooks, ACME) **TLS 1.2 Minimum**, damit nichts bricht |
| Host-`sshd` | Drop-in: nur PQ-Hybrid-Kex, AEAD-Chiffren, Etm-MACs; Passwort aus, wenn ein Schlüssel für den Betreiber vorhanden ist |
| SSH-Gateway (Kunden) | nur Schlüssel (kein Passwort, RSA ab 3072 Bit); Gateway → Zellen-`sshd` nur hybrid |

| Server untereinander (Mehrknoten, ADR-0029) | kein WireGuard mehr; Hauptserver → Worker nur mTLS 1.3 mit ausschließlich `X25519MLKEM768` und gepinnten Schlüsseln; Beitritt per Datei mit Fingerabdruck-Vergleich; ab Werk gesperrt (`NEXUS_MULTI_NODE_ENABLED=0`) bis zur Abnahme |

Die zweite Signatur ML-DSA-65 (HP-08) ist nachgezogen: [release-signieren.md](../betrieb/release-signieren.md#8-zweite-signatur-ml-dsa-65-hp-08-hybrid).

## Weniger Angriffsfläche (HP-10, 2026-12-06)

- **Entfernt:** System-Terminal (Root-Shell auf dem Host über das Panel, ADR-0027), Selbstregistrierung, freie Docker-Images für Kunden (nur Betreiber-Vorlagen), das Anlegen eigener Betreiberrollen.
- **Modulschalter:** ausgeschaltete Bereiche sind serverseitig gesperrt (API `404 module.disabled`, keine Hintergrundarbeit, nexusd lehnt `wp.*`/`ai.*` ab); Abrechnung, WordPress-Verwaltung und eigener Namensserver sind ab Werk aus.
- **Passkey-Pflicht für Betreiber:** ohne Passkey nach der ersten Anmeldung nur dessen Einrichtung; der letzte Passkey lässt sich nicht löschen.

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
- Unabhängige Prüfungen: [Prüfpunkt 1](reviews/2026-11-pruefpunkt-1.md) (nexusd, Host, Netz), [Prüfpunkt 2](reviews/2026-11-29-pruefpunkt-2.md) (Control Plane, Rollen, Freigaben, Mail, vorgemerkte Punkte), [Prüfpunkt B/C Container](reviews/2026-12-pruefpunkt-b-c-container.md) (BC-30 bis BC-43), [Härtung und PQC](reviews/2026-12-haertung-pqc-minimierung.md) (HP-01 bis HP-23)
- [Risikoliste](risikoliste.md): offene Risiken und die Entscheidungen, die der Betreiber treffen muss

