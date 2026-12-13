# Sicherheitsprüfung: Kryptografie-Inventar, PQC-Plan und Minimierung der Angriffsfläche

- **Datum:** 2026-12-06 (Arbeitsstand `main` `0495e4c`; Abschnitt 7a gegen `5532b5c` gelesen, Go-Verhalten laut Umbau unverändert)
- **Prüfer:** unabhängiger Sicherheitsprüfer (nicht am Code beteiligt). Nur gelesen und gemessen, kein Code geändert. Über Restrisiken entscheidet ein Mensch.
- **Auftrag des Betreibers:** „wenige Features, aber alles Nötige; so sicher wie überhaupt möglich; möglichst nur der neueste Verschlüsselungsstandard, PQC“.
- **Gegenstand:** nexusd und nexus-relay (Go), Control Plane (Symfony/PHP), UI, `scripts/host-setup.sh`, `scripts/install.sh`, Edge-Caddy, Verträge, ADRs.
- **Befundkürzel:** HP-01 … HP-23.

**Wie die Aussagen belegt sind**

| Kennzeichen | Bedeutung |
|---|---|
| **[gemessen]** | auf diesem Host oder am öffentlichen Endpunkt ausgeführt und beobachtet (2026-12-06) |
| **[Code]** | aus dem Quelltext gelesen, nicht ausgeführt |
| **[unsicher]** | aus Wissen des Prüfers, hier nicht nachprüfbar; vor einer Entscheidung gegenprüfen |

**Grenzen:** Keine Test-Suite gelaufen (Speichergrenze der VM, paralleler Umbau in einem Worktree). Die Control Plane hat 705 API-Operationen; geprüft wurden Kryptografie, Listener, Schalter und Standardwerte, nicht jede Route. Das Innere der Zellen (`p-mail`, `p-dns`, `p-ai`) wurde nur über die von nexusd erzeugte Konfiguration gelesen. Der öffentliche Endpunkt `panel.pipercode.dev` (77.216.188.43) wurde mit je einem TLS-Handshake und einer `HEAD`-Anfrage geprüft, mehr nicht.

---

## 1. Ergebnis in Kürze

**0 Kritisch · 3 Hoch · 9 Mittel · 11 Niedrig.**

1. **Der Schlüsselaustausch nach außen ist heute nicht quantensicher**, obwohl die Bausteine im Repository liegen. Der öffentliche Edge verhandelt nur X25519 und nimmt TLS 1.2 an **[gemessen]**. Ursache: Installer und Release liefern den eigenen Edge-Caddy (2.11.9, hybrid ab Werk) nicht aus; in `p-edge` läuft Debians Caddy 2.6.2, der zudem kein WAF hat (HP-01).
2. **Reines PQC („PQC-only“) ist heute nirgends sinnvoll erzwingbar, hybrid schon.** Go, OpenSSL, OpenSSH und Caddy auf Debian 13 können hybrid (klassisch + ML-KEM-768). Reines ML-KEM ohne klassischen Anteil würde Browser, Mail-Server und ACME aussperren und ist kryptografisch nicht die empfohlene Wahl (ein Fehler in der jungen ML-KEM-Implementierung wäre dann ein Totalausfall). Empfehlung: **„hybrid-only“ überall, wo beide Enden uns gehören; „hybrid bevorzugt“ zum Browser; TLS 1.3 als Untergrenze**.
3. **Signaturen sind durchgehend Ed25519.** Das ist heute sicher und nicht „jetzt mitschneiden, später entschlüsseln“-relevant. Für die langlebigen Vertrauensanker (Release-Schlüssel, Update-Feed, Store) ist eine zweite ML-DSA-65-Signatur machbar: Go 1.27 hat `crypto/mldsa`, PHP signiert und prüft ML-DSA-65 über OpenSSL **[gemessen]**.
4. **Der Funktionsumfang widerspricht dem Ziel „wenige Features“:** 705 API-Operationen, 146 nexusd-Operationen, 47 UI-Seiten, sechs Plattformzellen, zwei Eingangswege, zwei Edge-Varianten, ein halb gebauter Mehrknotenbetrieb. Es gibt keinen Schalter, der ganze Bereiche (KI, Automatisierungen, Integrationen, Abrechnung, Webmail) samt Routen abschaltet (HP-10).

---

## 2. Werkzeugstand (Grundlage aller Aussagen)

| Baustein | Version | Quelle | PQC-Fähigkeit |
|---|---|---|---|
| Debian | 13.8, Kernel 6.12 | **[gemessen]** | – |
| Go (Host-Toolchain, Edge-Pin) | 1.27.4 | `go version`, `components/edge-caddy/pins.json` | `crypto/tls`: X25519MLKEM768 ab 1.24 Standard, SecP256r1MLKEM768 und SecP384r1MLKEM1024 ab 1.26; `crypto/mlkem`; **`crypto/mldsa` vorhanden**; TLS-Signaturschemata `MLDSA44/65` vorhanden; **kein `crypto/slhdsa`** **[gemessen: `go doc`]** |
| `go`-Zeile nexusd, cli, os-image | `go 1.24` | `components/nexusd/go.mod:3` | bestimmt die GODEBUG-Vorgaben: Stand 1.24 = X25519MLKEM768 an, die beiden SecP-Hybride aus |
| nexusd-Abhängigkeiten | keine (nur Standardbibliothek) | `components/nexusd/go.mod` | gut: keine fremde Krypto |
| Edge-Caddy (eigener Bau) | Caddy 2.11.9, Coraza 2.6.2, CRS 4.25.0 | `components/edge-caddy/go.mod` | Standardkurven `x25519mlkem768, x25519, secp256r1`; Untergrenze TLS 1.2 **[gemessen: Modulquelltext `caddytls/values.go:113`]** |
| Debians Caddy | 2.6.2-12+deb13u1 | `apt-cache policy` | **kein** X25519MLKEM768 **[gemessen am Endpunkt]** |
| OpenSSL (System) | 3.5.9 | `openssl version` | ML-KEM-512/768/1024, X25519MLKEM768, SecP256r1MLKEM768, ML-DSA-44/65/87, SLH-DSA **[gemessen: `openssl list`]** |
| PHP | 8.4.23, gegen OpenSSL 3.6.2 gebunden, **ohne `sodium`** | `php -r` | `openssl_sign`/`openssl_verify` mit ML-DSA-65: funktioniert (Signatur 3309 Byte) **[gemessen]**. In `p-panel` (Debians PHP gegen OpenSSL 3.5) nicht gemessen **[unsicher]** |
| OpenSSH | 10.0p2 | `ssh -V` | KEX `mlkem768x25519-sha256`, `sntrup761x25519-sha512`; **keine** PQC-Signaturen (Hostschlüssel, Benutzerschlüssel, `ssh-keygen -Y`) **[gemessen: `ssh -Q`]** |
| restic | 0.18.0 (Go 1.24.4) | `restic version` | Inhalt AES-256-CTR + Poly1305, Schlüssel aus scrypt: symmetrisch, quantenfest genug; Transport über Go-TLS (hybrid, wenn der Server es kann) |
| Incus | 7.0.2 (dieser Host, Zabbly) | `incus --version` | – |
| WireGuard | `wireguard-tools` 1.0.20210914 | `apt-cache policy` | Noise IK mit X25519: **nicht** quantensicher; einziger Schutz ist ein vorab verteilter Schlüssel (PSK). `rosenpass` ist nicht in Debian 13 **[gemessen: kein Kandidat]** |

---

## 3. Kryptografie-Inventar

Spalte „HNDL“: Ist ein heute mitgeschnittener Verkehr später mit einem Quantenrechner entschlüsselbar („harvest now, decrypt later“)? Das betrifft nur Schlüsselaustausch und asymmetrische Verschlüsselung, nicht Signaturen.

### 3.1 Transport (Schlüsselaustausch) — hohe Priorität

| Nr. | Stelle | Ist-Zustand | Beleg | HNDL | Stärkste Wahl heute |
|---|---|---|---|---|---|
| K-01 | Öffentlicher Edge (`p-edge`, :443, Panel :4200) | TLS 1.3 **und 1.2**; Schlüsselaustausch **X25519**; ein Handshake nur mit X25519MLKEM768 wird mit Alarm 40 abgelehnt; Zertifikat ECDSA (Let's Encrypt). Richtlinie leer: `tls_connection_policies: [{}]` | **[gemessen]** `panel.pipercode.dev:443`; `components/nexusd/internal/backend/caddy/tls.go:152` | **ja** | eigener Edge-Caddy 2.11.9; `protocol_min: tls1.3`, `curves: [x25519mlkem768, x25519]` (hybrid bevorzugt, klassisch als Rückfall für alte Browser) |
| K-02 | Eingang über Cloudflare Tunnel (Installer-Standard) | TLS endet bei Cloudflare; Strecke cloudflared → Cloudflare ist QUIC/TLS von Cloudflare, außerhalb unserer Kontrolle; Cloudflare sieht Klartext (R-18) | `scripts/install.sh:62` (`INGRESS=tunnel`), `scripts/host-setup.sh:771-860` | ja, bei Dritten | Direktbetrieb; Tunnel nur auf ausdrücklichen Wunsch |
| K-03 | Freigabeseite von nexusd (`--approval-tls-cert`) | Go-`ServeTLS` ohne eigene `tls.Config`: TLS 1.2+, X25519MLKEM768 bevorzugt. Ohne Zertifikat Klartext hinter einem fremden Terminator | `components/nexusd/cmd/nexusd/main.go:105`, `:431-433` | gering (Inhalt: Challenge, Signatur) | `MinVersion: tls.VersionTLS13` |
| K-04 | Control Plane → nexusd, lokaler Node | Klartext-HTTP über Unix-Socket (`0660`, Gruppe `opennexus`) **und** TCP `127.0.0.1:7710` | `scripts/host-setup.sh:36-37`, `:1011`; `components/control-plane/src/Nexusd/HttpNexusdClients.php:25-26` | nein (verlässt den Host nicht) | nur Unix-Socket (HP-05) |
| K-05 | Control Plane → nexusd, Worker-Node | Klartext-HTTP `http://<WG-Adresse>:7701`; Vertraulichkeit hängt allein an WireGuard, das **niemand einrichtet** (nur `wireguard.json` wird abgelegt); kein PSK | `components/control-plane/src/Node/NodeRegistration.php:53`, `components/nexusd/internal/node/join.go:92-94`, `node.go:91-93` | **ja**, sobald benutzt (Geheimnisse im Body: Tokens, Passwörter, Schlüssel) | mTLS 1.3 **hybrid-only** (beide Enden unsere), Schlüssel an Node-Identität gebunden; WireGuard höchstens zusätzlich und dann mit PSK (HP-03) |
| K-06 | `nexusd join` → Control Plane | HTTPS mit Go-Standard (TLS 1.2+, hybrid angeboten); `--insecure-dev` erlaubt `http://` | `components/nexusd/internal/node/join.go:66-83`, `cmd/nexusd/main.go:458` | ja (Join-Token, einmalig) | TLS 1.3; Schalter aus dem Produktions-Binary |
| K-07 | nexus-relay (Terminal, Dateien) | Klartext auf `127.0.0.1:7720`, TLS am Edge; zu Nodes Klartext in privaten Netzen | `components/nexusd/cmd/nexus-relay/main.go:46`, `scripts/host-setup.sh:1174` | nein lokal; wie K-05 für Worker | wie K-05 |
| K-08 | Edge → Zellen, Edge → `p-panel` | Klartext-HTTP auf der Zellenbrücke (ein Host) | `components/control-plane/deploy/Caddyfile:1-4` | nein | so lassen (ein Host, nftables trennt die Zellen) |
| K-09 | OCI-Registry-Client von nexusd | `MinVersion: tls.VersionTLS12`, hybrid angeboten | `components/nexusd/internal/registry/registry.go:91` | gering (öffentliche Images) | TLS 1.3 |
| K-10 | Health-Probe auf HTTPS-Workloads | `InsecureSkipVerify: true`, nur zellenintern, nichts Geheimes | `components/nexusd/internal/backend/incus/workload.go:282` | nein | so lassen, begründet |
| K-11 | PHP-HTTP-Clients (Update-Feed, CVE-Feed, Cloudflare-API, Stripe, Webhooks, KI-Anbieter, Monitore) | Symfony HttpClient mit Vorgaben; Untergrenze und Gruppen kommen aus der OpenSSL der Zelle (3.5: X25519MLKEM768 im Standard-Angebot **[unsicher]**: in `p-panel` nicht gemessen) | keine `crypto_method`/`ciphers`-Angabe in `components/control-plane/src` und `config` | ja (API-Tokens) | einmal zentral: TLS 1.3 als Untergrenze für die festen Ziele; für Kundenziele (Webhooks) 1.2 lassen |
| K-12 | Skripte (`curl`) | `--proto '=https' --tlsv1.2` | `scripts/install.sh:255`, `scripts/host-setup.sh:442`, `:780` | gering | `--tlsv1.3` (GitHub, Zabbly, Cloudflare können es) |
| K-13 | Host-`sshd` | von `host-setup.sh` **gar nicht** konfiguriert; nur das Hetzner-`cloud-init` schreibt `00-opennexus.conf`, ohne `KexAlgorithms`/`Ciphers`/`MACs`. Auf diesem Host: kein Drop-in, Debian-Vorgaben. OpenSSH 10 bevorzugt `mlkem768x25519-sha256`, erlaubt aber klassische Verfahren als Rückfall | `scripts/hetzner/cloud-init.yaml:40-52`; `/etc/ssh/sshd_config.d/` leer **[gemessen]** | **ja** (Admin-Sitzungen) | `KexAlgorithms mlkem768x25519-sha256,sntrup761x25519-sha512` (= hybrid-only; Clients: OpenSSH ≥ 9.0, PuTTY ≥ 0.83 **[unsicher]**) |
| K-14 | SSH-Gateway `p-ssh` (Kunden) | `PasswordAuthentication yes`, RSA zulässig, kein `KexAlgorithms`/`Ciphers`/`MACs` | `components/nexusd/internal/ops/sshgateway.go:110-128` | ja | hybrid bevorzugt, klassisch `curve25519-sha256` als Rückfall (Kunden-Clients wie FileZilla/WinSCP **[unsicher]**); als Sicherheitseinstellung „nur hybrid“ je Abonnement anbieten |
| K-15 | Gateway → Zellen-`sshd` | `ssh -F /dev/null …` ohne Kex-Angabe; Zellen-`sshd` ohne Kex-Angabe | `components/nexusd/internal/backend/incus/sshforward.sh:17-20`, `ops/sshgateway.go:144-149` | nein (ein Host) | trotzdem `-o KexAlgorithms=mlkem768x25519-sha256` auf beiden Seiten: kostet nichts, beide Enden unsere |
| K-16 | Mail (`p-mail`) | Postfix `smtpd_tls_security_level = may`, `>=TLSv1.2`; ausgehend `may`; Dovecot `ssl = required`; Platzhalter-Zertifikat RSA-2048 selbstsigniert | `components/nexusd/internal/backend/incus/mailconf.go:171-177`, `:358`; `mail.go:157` | ja, unvermeidbar (SMTP zwischen Servern) | Submission/IMAPS (unsere Kunden): TLS 1.3 als Untergrenze prüfen; Port 25 bleibt opportunistisch. PQC-Gruppen kommen aus OpenSSL 3.5 der Zelle **[unsicher]** |
| K-17 | Datenbank-Fernzugriff (Opt-in) | TLS Pflicht, selbstsigniert RSA-3072, kein Schutz gegen aktiven Mittelsmann (R-17) | `components/nexusd/internal/backend/incus/dbaccess.go:38`, `:84` | ja | ab Werk aus lassen; SSH-Tunnel über das Gateway als einziger Weg (HP-10) |
| K-18 | Backups zu S3/REST/SFTP (restic) | Transport Go-TLS bzw. SSH; Inhalt vorher verschlüsselt | `components/nexusd/internal/backend/incus/restic.go:150-188` | nein (Inhalt symmetrisch verschlüsselt) | so lassen |

### 3.2 Signaturen und Identitäten — niedrigere Priorität (kein HNDL)

| Nr. | Stelle | Ist | Beleg | Stärkste Wahl heute |
|---|---|---|---|---|
| S-01 | Control Plane → nexusd, Anfragesignatur (Zeitstempel, Akteur, Node-Bindung, Body-Hash SHA-256, Replay-Cache) | Ed25519, `trusted-keys.pem` nimmt **nur** Ed25519 | `components/control-plane/src/Nexusd/Signer.php:27`, `components/nexusd/internal/api/api.go:703-740`, `api/keys.go:36-39` | Hybrid Ed25519 **und** ML-DSA-65 (beide müssen gelten); zweiter Header, Schlüsseltyp in `ParseKeys` zulassen |
| S-02 | Zugangsticket der Freigabeseite, Relay-Tickets | Ed25519 mit demselben Schlüssel | `components/nexusd/internal/approvepage/access.go`, `relay/relay.go` | mit S-01 |
| S-03 | Release (`SHA256SUMS.sig`) | OpenSSH-Signatur Ed25519, Schlüssel in `install.sh` eingebettet | `scripts/build-release.sh:206`, `scripts/install.sh:259` | zweite Signatur ML-DSA-65 über `openssl pkeyutl` (OpenSSH kann kein PQC); Installer verlangt beide |
| S-04 | Store-Einträge, Panel-Release, Edge-Caddy-Eintrag | Ed25519 (`openssl pkeyutl -rawin`) | `scripts/build-panel-release.sh:168`, `components/edge-caddy/build.sh:87`, `components/nexusd/internal/edgebuild/edgebuild.go` | wie S-03 |
| S-05 | Update-Feed, CVE-Feed | Ed25519 (`openssl_verify(..., 0)`; Schlüsseltyp wird nicht geprüft, er kommt aus der Konfiguration) | `components/control-plane/src/Update/UpdateChecker.php:154-156`, `Vulnerability/FeedSync.php:140-142` | wie S-03 |
| S-06 | Node-Identität | Ed25519 | `components/nexusd/internal/node/node.go:61-79` | mit S-01 |
| S-07 | Audit-Kontrollpunkte | Ed25519; Kette SHA-256 | `components/control-plane/src/Audit/AuditCheckpoints.php:39`, `:86` | Hash-Kette ist quantenfest; Signatur später hybrid. Wichtiger: Kontrollpunkte außer Haus ablegen |
| S-08 | Ereignisprotokoll nexusd | SHA-256-Kette, keine Signatur | `components/nexusd/internal/eventlog/eventlog.go` | so lassen |
| S-09 | Passkeys der Anmeldung (WebAuthn) | ES256 (P-256) und EdDSA, Attestation `none`, UV Pflicht; **eigene** WebAuthn-, CBOR- und TOTP-Implementierung | `components/control-plane/src/Auth/WebAuthn.php:19-20`, `:161-165`; `Auth/Cbor.php`, `Auth/Totp.php` | **kein PQC verfügbar**, siehe 4.3 |
| S-10 | Genehmiger-Passkeys (zweite Signatur, nexusd) | ECDSA P-256 und Ed25519 | `components/nexusd/internal/approval/approval.go` | wie S-09 |
| S-11 | Portal-SSO (JWT EdDSA, JWKS öffentlich) | Ed25519, privater Schlüssel **deterministisch aus `APP_SECRET`** abgeleitet | `components/control-plane/src/Integration/Sso/SsoKeys.php:53-60` | Funktion abschalten, solange ungenutzt (HP-10); sonst eigener Schlüssel |
| S-12 | SSH-Hostschlüssel, Gateway-Schlüssel | Ed25519 | `components/nexusd/internal/backend/incus/ssh.go:33-34`, `ops/sshhostkey.go` | kein PQC in OpenSSH 10 **[gemessen]**; so lassen |
| S-13 | DKIM | RSA-2048 | `components/nexusd/internal/backend/incus/mail.go:250` | so lassen: Ed25519-DKIM wird von großen Empfängern nicht zuverlässig geprüft **[unsicher]**; PQC-DKIM gibt es nicht |
| S-14 | TLS-Zertifikate (Let's Encrypt) | ECDSA P-256, Kette ECDSA P-384 **[gemessen]** | Endpunkt | keine öffentliche CA stellt ML-DSA-Zertifikate aus **[unsicher, Stand Wissen des Prüfers]**; nicht beeinflussbar |
| S-15 | OS-Image (Secure Boot, dm-verity) | Schlüssel nur zur Bauzeit; UEFI kennt nur RSA/ECDSA | `components/os-image/mkosi.conf:30-32` | nicht beeinflussbar |

### 3.3 Symmetrisch, Hashes, Passwörter, Zufall — bereits ausreichend

| Nr. | Stelle | Ist | Beleg | Urteil |
|---|---|---|---|---|
| Y-01 | Geheimnisse in der Datenbank | AES-256-GCM, 96-Bit-Zufalls-IV, Schlüssel HKDF-SHA256 aus `APP_SECRET`, **ohne** zugehörige Daten (AAD), **ohne** Schlüssel-ID | `components/control-plane/src/Security/Secrets.php:12-28` | Verfahren gut, 256 Bit quantenfest genug. Schwäche ist die Schlüsselverwaltung (HP-07) |
| Y-02 | Reauth-Token, signierte Kurzadressen | HMAC-SHA256, Schlüssel aus `APP_SECRET` | `Security/ReauthTokens.php:20`, `Hosting/Files/SignedLinks.php:22` | gut |
| Y-03 | Sitzungs-, API-, Dienstkonto-Token | 32 Byte aus `random_bytes`, gespeichert als SHA-256 | `Security/TokenService.php`, `Integration/ServiceAccount/ServiceAccounts.php:126-129` | gut; Token der Sitzung liegt im Browser in `localStorage` (R-13) |
| Y-04 | Passwörter Betreiber/Kunden | Argon2id (Symfony-Vorgaben) | `config/packages/security.yaml:4` | gut; Parameter festschreiben (Speicher ≥ 64 MiB, t ≥ 3), damit ein Bibliothekswechsel sie nicht senkt |
| Y-05 | Postfach-Passwörter | `{ARGON2ID}` | `Hosting/Mail/MailPasswords.php:12` | gut |
| Y-06 | Zugangsschutz einer Website (Basic Auth) | bcrypt | `Service/WebSettings.php:227` | nötig (Caddy `basic_auth`), gut |
| Y-07 | SSH-Passwörter des Gateways | yescrypt oder sha512-crypt | `components/nexusd/internal/ops/ssh.go:93` | nur yescrypt zulassen |
| Y-08 | TOTP | HMAC-SHA1 (RFC 6238) | `Auth/Totp.php:51` | protokollbedingt; Passkey bevorzugen |
| Y-09 | Webhook-Signaturen ein/aus, Stripe | HMAC-SHA256 | `Notification/Delivery/DeliverWebhookHandler.php:99`, `Billing/StripeSignature.php:39` | gut; Signierschlüssel im Klartext in der DB (R-30) |
| Y-10 | Zufall | Go `crypto/rand`, PHP `random_bytes`; `mt_rand` nur in Simulatoren, `sha1`/`md5` nur für IDs und Cache-Schlüssel | `SecurityOps/Ips/IpsSimulator.php:26`, `Situation/SituationReports.php:54` | unkritisch; Simulatoren gehören nicht ins Produktionspaket (HP-18) |
| Y-11 | WebSocket-Handshake | SHA-1 (RFC 6455) | `components/nexusd/internal/ws/ws.go` | protokollbedingt |
| Y-12 | Backups | restic: AES-256 + Poly1305, scrypt | `backend/incus/restic.go:188` (`--password-file`) | gut |
| Y-13 | Ruhende Daten auf dem Host | **keine** Verschlüsselung durch `host-setup.sh`/`install.sh` (kein LUKS, keine ZFS-Verschlüsselung); das Sicherheitsmodell nennt „Dataset-Verschlüsselung“ | `scripts/host-setup.sh` (kein Treffer außer BC-43), `docs/security/README.md` Zeile „Daten“ | Lücke zwischen Doku und Stand (HP-09) |

---

## 4. PQC-Plan

### 4.1 Was „PQC“ heute konkret heißt

- **Schlüsselaustausch (dringend, HNDL):** standardisiert ist ML-KEM (FIPS 203). Im Einsatz ist praktisch nur die **Hybridform** X25519MLKEM768 (TLS 1.3) bzw. `mlkem768x25519-sha256` (SSH). Hybrid heißt: Der Sitzungsschlüssel ist sicher, solange **eines** der beiden Verfahren hält.
- **„PQC-only“ (reines ML-KEM):** Go kennt den Bezeichner `MLKEM1024` in TLS, OpenSSL die Gruppen `MLKEM768/1024`. Kein verbreiteter Browser, kein ACME-Client und kein Mail-Server bietet das allein an **[unsicher]**. Reines ML-KEM wäre zudem schwächer abgesichert als hybrid, weil ein Implementierungsfehler nicht mehr vom klassischen Teil aufgefangen wird. **Empfehlung: nicht verfolgen.** Das Ziel des Betreibers wird mit „hybrid-only“ erreicht: Verbindungen ohne PQC-Anteil werden abgelehnt.
- **Signaturen (nicht dringend):** ML-DSA (FIPS 204) und SLH-DSA (FIPS 205) sind in OpenSSL 3.5 vorhanden, ML-DSA auch in Go 1.27. Ein Angreifer muss eine Signatur **zum Zeitpunkt der Prüfung** fälschen; mitgeschnittene Signaturen nützen ihm später nichts. Wichtig wird es für Vertrauensanker, die Jahre gelten.
- **Symmetrisch:** AES-256, ChaCha20-Poly1305, SHA-256/384, HMAC, Argon2id sind ausreichend (Grover halbiert die effektive Schlüssellänge: 256 → 128 Bit). AES-128 in TLS 1.3 (`TLS_AES_128_GCM_SHA256`) lässt sich in Go nicht abwählen; nach heutiger Einschätzung unkritisch.

### 4.2 Wo „hybrid-only“ erzwingbar ist und wo nicht

| Strecke | Beide Enden unsere? | Empfehlung | Was bräche bei „hybrid-only“ |
|---|---|---|---|
| Control Plane/Relay ↔ nexusd auf Worker-Nodes | ja | **hybrid-only**, TLS 1.3, mTLS | nichts |
| `nexusd join` → Control Plane | ja (über den Edge) | hybrid-only im Client (`CurvePreferences: [X25519MLKEM768]`) | nichts, sobald HP-01 behoben ist |
| Gateway `p-ssh` → Zellen-`sshd` | ja | **hybrid-only** | nichts |
| Host-`sshd` (Betreiber) | Betreiber wählt den Client | **hybrid-only** | Clients vor OpenSSH 9.0; alte PuTTY/Termius-Stände **[unsicher]** |
| Freigabeseite | Browser des Genehmigers | TLS 1.3, hybrid bevorzugt; hybrid-only als Schalter | Safari vor 26 und ältere Geräte **[unsicher]** |
| Panel (Betreiber, Kunden) | nein | TLS 1.3, hybrid bevorzugt; **Schalter „nur hybrid“** für den Panel-Listener, ab Werk an für Betreiber-Hostnamen, wenn der Betreiber das will | ältere Browser, API-Clients mit OpenSSL < 3.5, `curl` älterer Distributionen, CLI-Bauten mit Go < 1.24 |
| Kunden-Websites am Edge | nein | TLS 1.3 **und 1.2 abschaltbar je Domain**, hybrid bevorzugt | hybrid-only bräche Besucher, Suchmaschinen-Crawler, Zahlungs-Webhooks, Let's-Encrypt-Prüfung über TLS-ALPN (HTTP-01 läuft über Port 80 und ist nicht betroffen) |
| SSH-Gateway (Kunden) | nein | hybrid bevorzugt; Sicherheitsregel je Abonnement „nur hybrid“ | FileZilla/WinSCP/IDE-Clients älteren Stands **[unsicher]** |
| SMTP Port 25 | nein | opportunistisch lassen | Zustellung |
| Ausgehend zu festen Anbietern (GitHub, Let's Encrypt, Cloudflare-API, Stripe) | nein | TLS 1.3 als Untergrenze, hybrid angeboten | einzelne Anbieter ohne PQC; deshalb nicht erzwingen |

### 4.3 Was es nicht gibt (ehrlich gesagt)

- **WebAuthn/Passkeys:** Kein Authenticator und kein Browser erzeugt heute PQC-Passkeys; die Verfahren sind ES256, EdDSA, RS256 **[unsicher: Stand der FIDO-/COSE-Arbeit]**. Folge: Anmeldung und zweite Signatur bleiben klassisch. Das ist kein HNDL-Risiko. Sobald ein Quantenrechner P-256 bricht, kann er aus dem **öffentlichen** Schlüssel eines Passkeys den privaten berechnen; öffentliche Passkey-Schlüssel liegen in der Datenbank bzw. in `approvers.json` und sind nicht geheim, sollten aber so behandelt werden. Vorbereitung: Das Feld `alg` je Passkey existiert schon (`Passkey::getAlg`), ein neues Verfahren ist später ohne Umbau des Datenmodells ergänzbar.
- **WireGuard:** nicht PQC. PSK (256 Bit, je Peer, außerhalb des Kanals verteilt) macht mitgeschnittenen Verkehr quantenfest, solange der PSK geheim bleibt; Rosenpass wäre die saubere Lösung, ist in Debian 13 nicht paketiert.
- **OpenSSH-Signaturen, DKIM, öffentliche TLS-Zertifikate, Secure Boot, apt-Signaturen von Debian:** kein PQC verfügbar oder nicht in unserer Hand.
- **SLH-DSA:** nicht in der Go-Standardbibliothek 1.27 **[gemessen]**; nur über OpenSSL. Für uns nicht nötig; ML-DSA-65 neben Ed25519 genügt.

### 4.4 Änderungsliste, nach Nutzen und Risiko geordnet

| Rang | Änderung | Wirkung | Risiko | Aufwand |
|---|---|---|---|---|
| P1 | Eigenen Edge-Caddy ins Release aufnehmen und in `install.sh` zur Pflicht machen; Rückfall auf Debians Caddy entfernen (HP-01) | hybrider Schlüsselaustausch für **allen** Web-Verkehr, WAF wirklich an | gering; Bau ist reproduzierbar und signiert | M |
| P2 | Edge-Richtlinie ausdrücklich setzen statt `[{}]`: `protocol_min: tls1.3`, `curves: [x25519mlkem768, x25519]`; für Panel- und Freigabe-Hostnamen optional nur `x25519mlkem768` | TLS 1.2 weg; Hybrid nicht mehr von Vorgaben einer Bibliothek abhängig | Kunden mit sehr alten Clients; deshalb „TLS 1.2 erlauben“ als Schalter je Domain, ab Werk aus | S |
| P3 | SSH: Drop-in für den Host in `host-setup.sh` (nicht nur Hetzner) mit `KexAlgorithms mlkem768x25519-sha256,sntrup761x25519-sha512`, `Ciphers chacha20-poly1305@openssh.com,aes256-gcm@openssh.com`, kein Passwort, kein Root; Gateway→Zelle hybrid-only; Gateway nach außen hybrid bevorzugt | Admin- und Kunden-SSH quantenfest gegen Mitschnitt | Aussperren bei altem Client: vorher `ssh -Q kex` am Client prüfen, Rückweg über Konsole des Anbieters | S |
| P4 | Go: `MinVersion: tls.VersionTLS13` an allen eigenen `tls.Config` (Freigabeseite, Registry, Join); eine gemeinsame Funktion statt verstreuter Vorgaben; `go`-Zeile in `go.mod` auf 1.26+ heben | einheitliche Untergrenze, weitere Hybride | sehr gering | S |
| P5 | Mehrknotenbetrieb: bis zur Fertigstellung abschalten (HP-03). Beim Bau: mTLS 1.3 hybrid-only zwischen Control Plane und Worker-nexusd; WireGuard nur zusätzlich, dann mit PSK | schließt die einzige eigene Klartext-Strecke über fremde Netze | keiner (Funktion ist heute nicht nutzbar) | S (abschalten) / L (bauen) |
| P6 | Zweite Signatur ML-DSA-65 für Release, Update-Feed, Store/Edge-Einträge; Installer und nexusd verlangen **beide**. Schlüssel getrennt lagern | Vertrauensanker überstehen einen Bruch von Ed25519 | Schlüsselverwaltung wird doppelt; Signaturgröße 3,3 kB unkritisch | M |
| P7 | Zweite Signatur ML-DSA-65 für Control Plane → nexusd (Header `X-Nexus-Signature-PQ`, `trusted-keys.pem` nimmt ML-DSA) | nexusd bleibt gegen gefälschte Operationen geschützt | PHP-Seite hängt an OpenSSL ≥ 3.5 in `p-panel` (vorher messen); etwa 0,3 ms je Anfrage **[unsicher]** | M |
| P8 | PHP-HttpClient: TLS 1.3 als Untergrenze für feste Ziele (`crypto_method`) | einheitlich | einzelne Kunden-Webhook-Ziele; dort 1.2 lassen | S |
| P9 | Ruhende Daten: Entscheidung LUKS2/ZFS-Verschlüsselung (HP-09) | Schutz bei Datenträger-Zugriff, Rückgabe von Mietservern | Entsperren beim Booten auf Mietservern (Betreiberentscheidung) | L |
| – | **Nicht** tun: reines ML-KEM; eigene PQC-Bibliotheken außerhalb von Go-Standardbibliothek/OpenSSL; Passkeys durch Eigenbau ersetzen | – | – | – |

**Abnahme (messbar):** `openssl s_client -connect <host>:443 -groups X25519MLKEM768` muss gelingen und `-tls1_2` scheitern; `ssh -o KexAlgorithms=curve25519-sha256 <host>` muss scheitern; ein Go-Test prüft, dass keine `tls.Config` im Baum ohne `MinVersion` bleibt.

---

## 5. Angriffsfläche und Funktionsumfang

### 5.1 Listener und Dienste

Gemessen auf dem Testhost (`ss -ltnp`, `systemctl is-active`):

| Listener/Dienst | Woher | Nötig? | Empfehlung | Gewinn |
|---|---|---|---|---|
| nexusd `127.0.0.1:7710` (TCP) neben `/run/nexusd/nexusd.sock` | `scripts/host-setup.sh:37` (`NEXUSD_TCP=1` ab Werk) | nein: `install-panel.sh:369` nutzt den Socket; nur `opennexus-status.sh:113` und der Dev-Stack hängen daran | **ab Werk aus** (`--nexusd-tcp` als Ausnahme), Status über den Socket prüfen | jeder lokale Prozess und jede SSRF auf Loopback erreicht heute den privilegierten Agenten (Signatur schützt, `/v1/health` und Parser bleiben erreichbar) |
| `cloudflared` (aktiv, Metrik `127.0.0.1:20241`, eigene apt-Drittquelle, eigener Benutzer, nft-Regeln) | `scripts/host-setup.sh:771-860`, **immer** installiert | nur im Tunnel-Modus | **nur mit `--ingress tunnel` installieren**; Standard des Installers auf `direct`; bei `direct` Paket, Quelle, Schlüssel, Einheit, Benutzer und die Operationen `ingress.tunnel.*` nicht anbieten | eine root-gleiche Drittquelle weniger (B-13), kein fernsteuerbarer Eingang (B-12), TLS endet bei uns |
| Freigabeseite `127.0.0.1:18730` (hier hinter dem Tunnel) | `--approval-listen` | **ja** (zweite Signatur) | behalten; eigenes TLS (`--approval-tls-cert`) statt fremdem Terminator; TLS 1.3 | Genehmigung hängt nicht am Anbieterkonto |
| nexus-relay `127.0.0.1:7720` | `scripts/host-setup.sh:1174` | nur für Terminal und Binär-Dateitransfer | behalten, wenn Terminal Teil des Kerns ist; sonst `--no-relay` als Standard. Schalter `--allow-public-nodes` aus dem Produktions-Binary nehmen (`cmd/nexus-relay/main.go:49`) | – |
| Host-Shell-Einheit (`opennexus-hostshell.socket`) | `--allow-host-shell`, ab Werk aus | Notfall | so lassen (R-16 entschieden) | – |
| `sshd :22` | Debian | ja | härten (P3) | – |
| Incus `unix.socket.user` (Gruppe `incus`), `incus-user.socket` aktiv | Paket | nein | `systemctl disable --now incus-user.socket` in `host-setup.sh`; Gruppe `incus` leer halten und prüfen | kein zweiter Weg zu Incus an nexusd vorbei |
| dnsmasq `10.77.0.1:53` | Incus | ja | behalten (R-36 offen) | – |
| CUPS `127.0.0.1:631`, Avahi `0.0.0.0:5353/udp` | Desktop-Reste der Test-VM, nicht aus unseren Skripten | nein | auf dem Testhost entfernen; `host-setup.sh` sollte fremde aktive Netzdienste **melden** (die Basisprüfung kennt nur TCP-Ports auf Nicht-Loopback) | Hygiene |
| Dev-Stack `127.0.0.1:8080` (PHP), `:18173` (Vite) | `opennexus-dev` | nur Entwicklung | R-22 (entschieden: keine echten Daten) | – |
| Edge `:80`, `:443`, `:443/udp` (HTTP/3), Panel `:4200` | `node.ports.set` | ja | HTTP/3 ist eine zweite Protokoll-Implementierung am Rand: **ab Werk aus**, bis gebraucht | kleinere Parser-Fläche |

### 5.2 Doppelte Wege (jeweils einer genügt)

| Doppelung | Beleg | Empfehlung |
|---|---|---|
| Zwei Eingangswege: Tunnel und direkt | `scripts/install.sh:20`, `:62` | **Betreiberentscheidung:** einer. Für das Ziel „Verschlüsselung in eigener Hand“ nur `direct` |
| Zwei Edge-Varianten: Debians Caddy (kein WAF, kein Hybrid) und eigener Bau | `components/nexusd/internal/backend/incus/platform.go:230-233` | nur eigener Bau; Rückfallzweig löschen |
| Zwei nexusd-Transporte: Unix-Socket und TCP | oben | nur Socket |
| Zwei ACME-Wege (HTTP-01, DNS-01 über Cloudflare-Token im Edge) | `components/nexusd/internal/backend/caddy/tls.go:60-74` | DNS-01 nur, wenn Platzhalter-Zertifikate gebraucht werden; sonst Modul `caddy-dns/cloudflare` aus dem Bau nehmen (ein API-Token weniger in `p-edge`) |
| Zwei Datenbank-Werkzeuge mit automatischer Anmeldung: phpMyAdmin und Adminer | `docs/status.md:52` | eines (Adminer deckt MariaDB und PostgreSQL ab) |
| Zwei Einbruchsabwehren hinter einem Adapter: CrowdSec und Fail2Ban (ADR-0016) | ADR-0016 | eine |
| Zwei Backends in einem Binary: `fake` (Standard!) und `incus` | `components/nexusd/cmd/nexusd/main.go:91` | Produktions-Binary ohne `fake` bauen (Build-Tag) oder mindestens Standard `incus` (HP-12) |
| Passwort **und** Schlüssel am SSH-Gateway | `components/nexusd/internal/ops/sshgateway.go:113` | ab Werk nur Schlüssel; Passwort als Sicherheitsregel je Abonnement |
| Drei zweite Faktoren: TOTP, Passkey, (Passwort-Reauth) | `Auth/` | für Betreiber Passkey zur Pflicht machen; TOTP nur für Kunden |

### 5.3 Funktionsbereiche, die für „Hosting-Kern“ nicht nötig sind

Kern nach Lesart des Prüfers: Kunden/Abonnements/Projekte, Zellen und Dienste, Domains und TLS, Dateien, Datenbanken, Backups mit Wiederherstellung, Anmeldung/Rollen/Freigaben, Audit, Updates. Alles andere ist Zusatz. Zeilenzahlen aus `components/control-plane/src/<Bereich>`.

| Bereich | Umfang | Fläche | Empfehlung |
|---|---|---|---|
| KI: Anbieter, Gateway `/ai/v1`, Assistent, Lageberichte, lokale KI `p-ai` | `Ai` 4025, `Situation` 1710 Zeilen; 5 nexusd-Operationen; eigene Zelle | ausgehende Aufrufe mit Kundendaten, Schlüssel fremder Anbieter, Modell-Parser (R-19) | **ab Werk aus und nicht geladen** |
| Integrationen: codefreie Connectoren, eingehende Hooks (öffentlich), Dienstkonten, Portal-SSO mit JWKS | `Integration` 4034 Zeilen; öffentliche Pfade `/api/v1/hooks/`, `integrations/sso/jwks` (`security.yaml:26`, `:28`) | SSRF-Fläche, öffentlicher Endpunkt, Signierschlüssel aus `APP_SECRET` | aus und nicht geladen |
| Automatisierungen (eingebaut, mit Webhook-Auslöser) | `Automation` 2619 Zeilen | öffentlicher Auslöser, Ausführung im Namen von Benutzern | aus und nicht geladen |
| Abrechnung (Stripe-Connector, öffentlicher Webhook) | `Billing` 2192 Zeilen | öffentlicher Endpunkt, Zahlungsstatus | aus, bis verkauft wird |
| Selbstregistrierung (`signup`, antwortet 501, ist aber öffentlich geroutet) | `security.yaml:28`, `docs/feature-status.md` | öffentliche Pfade ohne Funktion | Routen entfernen, bis gebaut |
| Webmail (Roundcube), Kalender/Kontakte (Radicale) | ADR-0020 | R-14 (ein Geheimnis für alle Postfächer) | aus (entschieden); Code nicht ausliefern, solange aus |
| Mail insgesamt (`p-mail`: Postfix, Dovecot, Rspamd, ClamAV) | 19 + 2 nexusd-Operationen | größte Einzelfläche nach dem Edge; Port 25 | **Betreiberentscheidung:** Mail als Kern oder extern |
| Eigener Nameserver `p-dns` (PowerDNS, Port 53 öffentlich) | 6 nexusd-Operationen, `--public-dns` | öffentlicher UDP-Dienst | aus (ist ab Werk aus); nur Anbieter-DNS **oder** eigener Nameserver |
| WordPress-Verwaltung, Klonen | `Wordpress` 1166 Zeilen, 7 Operationen | führt Code in Zellen aus | Zusatzmodul |
| Monitoring mit Prüf-Agenten (Firewall `security: false`), Netz-Probes | `security.yaml:12-15`, `Monitoring` 2523 Zeilen | R-21 (Portscanner), eigener Token-Weg ohne Security-Schicht | Agenten-Endpunkt aus, bis gebraucht |
| Sammelaktionen, Store-Editor mit Installationsskripten, Container-Dienste aus Images | `Bulk`, `Store` 4761 Zeilen, ADR-0018/0028 | Skripte und fremde Images als root im Userns (R-08, R-34) | Store nur signierte Einträge des Herstellers; Editor und freie Images aus |
| Datenbank-Fernzugriff, veröffentlichte Dienstports | ADR-0024, `node.ports.set` | offene Ports ohne Anmeldelimit (R-17) | aus; SSH-Tunnel über das Gateway |
| Mehrknotenbetrieb (Worker, Join, WireGuard) | `Node` 783 Zeilen, `nexusd join`, `--mode worker`, öffentlicher Pfad `nodes/register` | HP-03 | aus, bis fertig |
| Impersonation-Token `nxi_`, Support-Zugriff | `Security/BearerTokenAuthenticator.php` | zweiter Identitätsweg | behalten (Support braucht es), aber mit Passkey-Reauth |
| CLI (92 Befehle), MCP, Terraform | `components/cli` | weiterer Client mit gespeichertem Token | CLI behalten; MCP/Terraform erst bei Bedarf |
| Simulatoren, Seed-Befehle, Dev-Relays, `SignFeedCommand` im Produktionsbaum | `SecurityOps/*/…Simulator.php`, `Console/SeedCommand.php`, `Hosting/*DevRelay.php` | durch `FakeBackendGuard`/`environment` gesperrt, aber ausgeliefert | aus dem Release-Paket ausschließen (HP-18) |

**Kernvorschlag:** ein Modulschalter je Bereich in der Control Plane (Symfony-Bundle oder Routen-Lader), **ab Werk aus**, der Routen, Worker-Handler und nexusd-Operationen des Bereichs gar nicht registriert. nexusd bekommt eine Positivliste der Operationsgruppen in der Konfiguration (`--ops core,mail,…`); alles andere antwortet `op.disabled`. Ein kompromittiertes Panel kann dann abgeschaltete Bereiche nicht benutzen.

### 5.4 Schalter und Entwickleroptionen im Produktions-Binary

| Schalter | Beleg | Empfehlung |
|---|---|---|
| `nexusd --backend fake` als Vorgabe, `--listen 127.0.0.1:7701` als Vorgabe | `cmd/nexusd/main.go:89`, `:91` | Vorgabe `incus`, Vorgabe Socket; `fake` nur mit Build-Tag |
| `nexusd join --insecure-dev` | `cmd/nexusd/main.go:458` | Build-Tag |
| `nexus-relay --allow-public-nodes` | `cmd/nexus-relay/main.go:49` | Build-Tag |
| `--image-fingerprint` leer = Pin beim ersten Abruf | `cmd/nexusd/main.go:100`, B-15 | Installer setzt den Fingerabdruck aus dem signierten Release |
| `--approval-tls-cert` leer = Klartext | `cmd/nexusd/main.go:105` | bei Nicht-Loopback-Adresse verweigern |
| `--destructive-limit` bis 200 (Testhost: 50) | `cmd/nexusd/main.go:115`, Drop-in des Testhosts **[gemessen]** | Obergrenze senken; Abweichung in der Basisprüfung anzeigen |
| `NEXUS_WEBHOOK_ALLOW_PRIVATE`, `NEXUS_AI_ALLOWED_HOSTS` | `config/services.yaml:39`, `:47` | in `prod` verweigern bzw. im Status anzeigen |
| `host-setup.sh --allow-tcp`, `--allow-vsock`, `--allow-incus-upgrade`, `--incus-source zabbly` | `scripts/host-setup.sh:100`, `:135-138` | behalten, aber jede gesetzte Ausnahme in `opennexus status` rot anzeigen |

---

## 6. Bedienung, soweit sie die Sicherheit trifft (kurz)

1. **Der sichere Weg braucht die meisten Schritte.** WAF und hybrider Schlüsselaustausch hängen an einem eigenen Bau samt Signatur und zwei Optionen (`--edge-caddy`, `--edge-caddy-pubkey`); ohne sie läuft alles weiter, nur schwächer, und nur eine `note`-Zeile sagt es (`scripts/host-setup.sh:1008`). Gleiches Muster: Freigabeseite (ohne sie nur ein Hinweis), Image-Fingerabdruck, TLS der Freigabeseite.
2. **Vorgaben zeigen in die schwächere Richtung:** Eingang `tunnel`, nexusd-TCP an, Backend `fake`, SSH-Gateway mit Passwort, CSP nur `Report-Only`, kein HSTS.
3. **`host-setup.sh` hat rund 40 Optionen** und heißt im Kopf „Entwicklungs-Host einrichten“, wird aber vom Produktions-Installer aufgerufen. Ein Profil `--profile production`, das alle sicheren Werte setzt und Abweichungen ausdrücklich verlangt, verhindert Fehlbedienung.
4. **`APP_SECRET` ist ein einziger Hebel:** Wer ihn ändert, verliert alle gespeicherten Geheimnisse („APP_SECRET changed?“, `Security/Secrets.php:38`); wer ihn verliert, verliert alles. Es gibt keinen dokumentierten Tausch.
5. **Fehlertexte:** Die Control Plane antwortet mit Schlüsseln statt Sätzen, Ausnahmen gehen ins Log (`Api/ExceptionListener.php:45`); nexusd schwärzt Backend-Fehler (`api.go:612`). Kein Leck gefunden. `Server: Caddy` wird am Edge gesendet **[gemessen]**, im Panel-Caddy entfernt: am Edge ebenfalls entfernen.
6. **Der Status sagt nicht, wie verschlüsselt wird.** `opennexus status` sollte TLS-Untergrenze, ausgehandelte Gruppe am eigenen Edge, SSH-Kex und jede gesetzte Ausnahme anzeigen. Dann sieht der Betreiber HP-01 selbst.
7. **Freigabe des Container-Images** verlangt die letzten acht Zeichen des Digests, `--yes` schaltet das ab (R-37): `--yes` für diesen Befehl streichen.

---

## 7. Die zehn wichtigsten Befunde

| Rang | Nr. | Schwere | Befund | Beleg | Maßnahme | Aufwand |
|---|---|---|---|---|---|---|
| 1 | HP-01 | **Hoch** | Öffentlicher Edge ohne hybriden Schlüsselaustausch, mit TLS 1.2 und ohne WAF: Installer und Release liefern den eigenen Edge-Caddy nicht aus, `p-edge` läuft mit Debians Caddy 2.6.2. Der Anspruch „WAF ab Werk an“ ist auf einer Installation nach Anleitung nicht erfüllt | **[gemessen]** `panel.pipercode.dev`: X25519, Handshake nur-X25519MLKEM768 abgelehnt, TLS 1.2 angenommen. **[Code]** kein `edge-caddy` in `scripts/install.sh`, `scripts/build-release.sh`; `platform.go:230-233`; `tls.go:152`. **Unsicher:** Zuordnung des Endpunkts zur Installer-Version; WAF-Zustand dort nicht gemessen | P1 + P2 | M |
| 2 | HP-02 | **Hoch** | Installer-Standard ist der Cloudflare-Tunnel: TLS endet beim Anbieter, eigener Schlüsselaustausch ist dort wirkungslos; `cloudflared` wird samt apt-Drittquelle auch im Direktbetrieb installiert und aktiviert | `scripts/install.sh:62`, `scripts/host-setup.sh:771-860`; Dienst aktiv **[gemessen]** | Standard `direct`; `cloudflared` nur im Tunnel-Modus; bei `direct` Operationen `ingress.tunnel.*` sperren | M |
| 3 | HP-03 | **Hoch** (sobald benutzt; heute Mittel) | Mehrknotenbetrieb ist halb gebaut und unsicher zusammengesetzt: (a) WireGuard wird nirgends eingerichtet, kein PSK; (b) nexusd-API zu Workern ist Klartext-HTTP; (c) das WireGuard-Netz hat dieselbe Vorgabe wie die Zellenbrücke (`10.77.0`): der erste Worker bekäme `10.77.0.2`, die Adresse von `p-edge`, und signierte Aufträge samt Geheimnissen im Body gingen an eine Zelle | `config/services.yaml:28`, `Node/Nodes.php:86-90`, `Node/NodeRegistration.php:53`, `scripts/host-setup.sh:33`, `node/join.go:92-94`. **Unsicher:** ob die Ausgangsregeln von `p-panel` den Port 7701 zu Zellen sperren | jetzt: `nodes/register` und `--mode worker` abschalten; später P5; Netze trennen und beim Start prüfen | S / L |
| 4 | HP-04 | Mittel | Kein HSTS am Panel, CSP nur `Report-Only`, Sitzungstoken in `localStorage`, `Server`-Kopf am Edge (R-13 offen) | **[gemessen]** `HEAD https://panel.pipercode.dev:4200/`; `deploy/Caddyfile` | HSTS (`max-age=63072000; includeSubDomains`) am Panel-Listener und an der Freigabeseite (dort ohne `includeSubDomains` vorhanden, `approvepage.go:314`); CSP scharf; Token in `HttpOnly`-Cookie | S–M |
| 5 | HP-05 | Mittel | nexusd lauscht ab Werk zusätzlich auf TCP `127.0.0.1:7710`; die Produktion braucht nur den Socket | `scripts/host-setup.sh:37`, `:1011`; `install-panel.sh:369`; **[gemessen]** | Vorgabe `NEXUSD_TCP=0`; `opennexus-status.sh:113` auf den Socket umstellen | S |
| 6 | HP-06 | Mittel | SSH ohne festgelegte Verfahren: Host-`sshd` wird vom Setup nicht gehärtet (nur im Hetzner-`cloud-init`, ohne Kex/Ciphers), Gateway und Zellen-`sshd` ohne `KexAlgorithms`, Gateway ab Werk mit Passwort und RSA-Option | `scripts/hetzner/cloud-init.yaml:40-52`, `ops/sshgateway.go:110-128`, `:144-149`, `sshforward.sh:17`; leeres `sshd_config.d` **[gemessen]** | P3 | S |
| 7 | HP-07 | Mittel | Ein Geheimnis für alles: aus `APP_SECRET` entstehen AES-Schlüssel aller gespeicherten Geheimnisse, HMAC der Reauth-Token und Kurzadressen und der SSO-Signierschlüssel; kein Schlüsseltausch, keine Schlüssel-ID, keine AAD (Chiffrate sind zwischen Feldern austauschbar). Dazu der Signierschlüssel für nexusd im Web-Prozess (B-17 offen) | `Security/Secrets.php:18-28`, `ReauthTokens.php:20`, `Files/SignedLinks.php:22`, `Sso/SsoKeys.php:53-60` | getrennte Schlüsseldateien je Zweck (root-lesbar, per systemd-Credential), Schlüssel-ID im Chiffrat, AAD = Tabelle+Spalte+ID, Befehl zum Umschlüsseln; Signierer in eigenen Prozess (B-17) | M |
| 8 | HP-08 | Mittel | Alle Vertrauensanker sind rein klassisch (Ed25519): Release-Schlüssel im Installer, Update-Feed, Store, Control Plane → nexusd. Kein HNDL, aber die Anker leben Jahre, und ein Tausch braucht ein signiertes Update mit dem alten Schlüssel | `scripts/install.sh:259`, `Update/UpdateChecker.php:154`, `api/keys.go:36-39`, `edgebuild/edgebuild.go` | zuerst der gemeinsame Schlüssel-Parser (HP-23, Abschnitt 7a), dann P6, dann P7; Bausteine vorhanden (`crypto/mldsa` **[gemessen]**, PHP+OpenSSL **[gemessen]**) | M–L |
| 9 | HP-09 | Mittel | Ruhende Daten sind auf einem installierten Host nicht verschlüsselt; das Sicherheitsmodell nennt „Dataset-Verschlüsselung“. Env-Geheimnisse der Container-Dienste liegen im Klartext in der Incus-Datenbank (R-34), Aufzeichnungen des System-Terminals im Klartext (R-16) | `scripts/host-setup.sh` (keine Einrichtung), `docs/security/README.md`. **Unsicher:** ein Betreiber kann LUKS selbst vorgeschaltet haben; BC-43 rechnet damit | Doku an den Stand angleichen; Entscheidung LUKS2 (Argon2id, AES-256-XTS) oder ZFS `aes-256-gcm` für den Zellen-Pool; Entsperrweg festlegen | L |
| 10 | HP-10 | Mittel | Umfang gegen das Ziel: 705 API-Operationen, 146 nexusd-Operationen, mehrere öffentliche Endpunkte für Zusatzfunktionen (`hooks`, `billing/webhooks/stripe`, `integrations/sso/jwks`, `signup` mit 501), keine Abschaltung ganzer Bereiche | `docs/feature-status.md`, `config/packages/security.yaml:25-28`, Abschnitt 5.3 | Modulschalter ab Werk aus (Control Plane) plus Positivliste der Operationsgruppen in nexusd | L |

### Weitere Befunde

| Nr. | Schwere | Befund | Beleg | Maßnahme | Aufwand |
|---|---|---|---|---|---|
| HP-11 | Mittel | Zwei Edge-Varianten und zwei Eingangswege verdoppeln die zu prüfenden Zustände; die schwächere Variante ist die Vorgabe | Abschnitt 5.2 | je eine streichen | M |
| HP-12 | Mittel | nexusd ohne Angaben startet das `fake`-Backend auf TCP; ein falsch geschriebener Dienst läuft „grün“ ohne Wirkung | `cmd/nexusd/main.go:89-91` | Vorgabe `incus`; `fake` nur mit Build-Tag | S |
| HP-13 | Niedrig | Eigene Implementierung von WebAuthn, CBOR und TOTP statt geprüfter Bibliothek. Gelesen: Typ, Challenge, Herkunft, `rpIdHash`, UP/UV, Zähler, Signatur werden geprüft; kein Fehler gefunden, aber Parser für Angreifer-Eingaben vor der Anmeldung | `Auth/WebAuthn.php`, `Auth/Cbor.php`, `Auth/Totp.php` | Fuzz-Test für `Cbor` und `coseToPem`; W3C-Testvektoren; oder Bibliothek | M |
| HP-14 | Niedrig | `incus-user.socket` aktiv: zweiter Zugang zu Incus neben nexusd (Gruppe `incus`, derzeit leer) | **[gemessen]** | im Setup abschalten, Gruppe prüfen | S |
| HP-15 | Niedrig | TLS-Untergrenze 1.2 im Registry-Client und in `curl`-Aufrufen | `registry/registry.go:91`, `scripts/install.sh:255` | 1.3 | S |
| HP-16 | Niedrig | Freigabeseite ohne Zertifikat lauscht im Klartext, auch auf Nicht-Loopback möglich (`0.0.0.0:7720` steht als Beispiel im Skript) | `cmd/nexusd/main.go:433`, `scripts/host-setup.sh:40` | Klartext nur auf Loopback zulassen; Beispiel ändern | S |
| HP-17 | Niedrig | Datenbank-Fernzugriff und Mail-Platzhalter nutzen selbstsignierte RSA-Zertifikate mit 10 Jahren Laufzeit | `dbaccess.go:84`, `mail.go:157` | ECDSA P-256, kürzere Laufzeit; DB: Zertifikat der Plattform (R-17) | S |
| HP-18 | Niedrig | Simulatoren, Seed- und Dev-Relays liegen im Produktionspaket (gesperrt über Umgebung und `FakeBackendGuard`) | `SecurityOps/Command/*SimulateCommand.php`, `Console/SeedCommand.php`, `Hosting/*DevRelay.php` | beim Paketbau ausschließen | S |
| HP-19 | Niedrig | Argon2id-Parameter nicht festgeschrieben (Vorgaben von Symfony/PHP) | `config/packages/security.yaml:4`, `Mail/MailPasswords.php:12` | Werte ausdrücklich setzen und testen | S |
| HP-20 | Niedrig | SSH-Gateway nimmt sha512-crypt-Hashes an | `ops/ssh.go:93` | nur yescrypt | S |
| HP-21 | Niedrig | HTTP/3 (QUIC, UDP 443) am Edge ab Werk an **[gemessen: `alt-svc`]** | Endpunkt | ab Werk aus | S |
| HP-22 | Niedrig | Fremde Netzdienste auf dem Testhost (CUPS, Avahi); das Setup meldet sie nicht | **[gemessen]** | entfernen; Meldung im Setup | S |
| HP-23 | Niedrig (Voraussetzung für HP-08) | Vier Parser für öffentliche Schlüssel in nexusd mit unterschiedlicher Strenge | Abschnitt 7a | ein strenger gemeinsamer Parser, über den auch ML-DSA-65 kommt | S |

### 7a. HP-23: vier Schlüssel-Parser, ein strenger genügt

Hinweis aus dem Duplikat-Umbau, vom Prüfer am Quelltext bestätigt (`components/nexusd/internal`, Stand `5532b5c`):

| Stelle | Blocktyp geprüft | Rest nach dem Block | Mehrere Schlüssel | Verfahren |
|---|---|---|---|---|
| `api/keys.go:21-44` (`trusted-keys.pem`, auch Relay und Freigabeseite) | ja | Lesen endet still am ersten Nicht-PEM-Rest | ja | Ed25519 |
| `node/join.go:184-197` (Schlüssel der Control Plane beim Join) | ja | abgelehnt | nein | Ed25519 |
| `approval/approval.go:66-84` (Genehmiger) | ja | ignoriert | erster gewinnt | Ed25519, ECDSA P-256 |
| `edgebuild/edgebuild.go:208-220` (Store-Schlüssel für den Edge-Caddy) | **nein** | ignoriert | erster gewinnt | Ed25519 |

**Bewertung.** Keine heute ausnutzbare Lücke: Alle vier Eingaben stammen aus Dateien, die root gehören, oder aus der TLS-geschützten Join-Antwort; ein falscher Blocktyp scheitert in `edgebuild` ohnehin an `ParsePKIXPublicKey`, und jeder Pfad verlangt am Ende den erwarteten Go-Typ. Deshalb **Niedrig** und kein eigener Platz unter den ersten zehn. Die Unterschiede sind aber echte Fehlerquellen im Betrieb:

- `trusted-keys.pem` mit einem beschädigten zweiten Block (abgeschnittene Zeile, Windows-Zeilenende im Kopf) verliert diesen Schlüssel **ohne Meldung**. Bei einem Schlüsseltausch gilt dann nur der alte oder nur der neue Schlüssel, und nexusd startet trotzdem.
- Eine Schlüsseldatei für den Edge-Eintrag oder einen Genehmiger mit zwei Blöcken benutzt still den ersten. Wer einen neuen Schlüssel anhängt statt ersetzt, prüft weiter gegen den alten.
- Vier Stellen heißen vier Stellen, an denen ein neues Verfahren nachgezogen werden muss. Genau das steht mit P6/P7 an.

**Empfehlung: ja, ein gemeinsamer strenger Parser** (Vorschlag `internal/pubkey`), und **ML-DSA gehört dort hinein**, weil die Entscheidung „welche Verfahren gelten wofür“ dann an einer Stelle steht:

1. `ParseOne(pem, erlaubt)`: genau ein Block, Typ `PUBLIC KEY`, kein Rest außer Leerraum, Größengrenze, Verfahren aus einer **vom Aufrufer genannten Menge** (`Ed25519`, `ECDSAP256`, `MLDSA65`). `ParseMany` für `trusted-keys.pem`: jeder Rest, der kein vollständiger Block ist, ist ein Fehler (nexusd startet nicht, statt mit weniger Schlüsseln zu laufen).
2. Genehmiger behalten `{Ed25519, ECDSAP256}` (Passkeys, Abschnitt 4.3), alle anderen Aufrufer `{Ed25519}` und nach P6/P7 `{Ed25519, MLDSA65}`. Kein Aufrufer darf „alles, was der Parser kennt“ sagen: sonst würde ein später ergänztes Verfahren überall still gültig.
3. Dazu eine gemeinsame Prüffunktion für das Hybrid-Paar: gültig nur, wenn die Ed25519- **und** die ML-DSA-65-Signatur stimmen. Solange nur Ed25519-Schlüssel hinterlegt sind, bleibt das Verhalten wie heute; ein hinterlegter ML-DSA-Schlüssel macht die zweite Signatur zur Pflicht (kein Rückfall, den ein Angreifer wählen könnte).
4. Machbarkeit **[gemessen]** mit Go 1.27.4: `x509.ParsePKIXPublicKey` liest einen von OpenSSL erzeugten ML-DSA-65-Schlüssel (SPKI-PEM) als `*mldsa.PublicKey`, und `mldsa.Verify` bestätigt eine mit `openssl pkeyutl -sign -rawin` erzeugte Signatur. Die bestehenden Werkzeuge (`openssl pkeyutl` in den Bau-Skripten, `openssl_sign` in PHP) können also die Gegenseite stellen. Bedingung: nexusd wird mit Go ≥ 1.27 gebaut (heute `go 1.24` in `go.mod`); im Bau prüfen.
5. Tests: eine Tabelle für alle Aufrufer (falscher Blocktyp, Rest, zwei Blöcke, falsches Verfahren, RSA, leere Datei) plus ein Fuzz-Ziel. Die Control Plane hat dieselbe Frage an zwei Stellen (`Update/UpdateChecker.php:154`, `Vulnerability/FeedSync.php:140` prüfen den Schlüsseltyp nicht, `Node/NodeRegistration.php:45-46` prüft ihn): dort gleich mitziehen.

Reihenfolge: HP-23 vor P6/P7 erledigen (Aufwand S, keine Verhaltensänderung für gültige Dateien außer dem gewollten Abbruch bei beschädigten).

---

## 8. Entscheidungen, die der Betreiber treffen muss

| Nr. | Frage | Empfehlung des Prüfers |
|---|---|---|
| E-1 | **Eingang:** Tunnel oder direkt als einziger Weg? (HP-02, R-18) | direkt; `cloudflared` ganz aus dem Standardweg |
| E-2 | **TLS-Strenge zum Browser:** TLS 1.3 als Untergrenze für alle Domains? „Nur hybrid“ für Panel und Freigabeseite? | 1.3 für alle ab Werk, 1.2 als Schalter je Kunden-Domain; „nur hybrid“ für Panel/Freigabe einschalten, nachdem die eigenen Geräte geprüft sind |
| E-3 | **SSH „nur hybrid“** am Host (Aussperr-Risiko bei altem Client) und Passwort-Anmeldung am Kunden-Gateway | Host: ja, nach Client-Prüfung; Gateway: Passwort ab Werk aus |
| E-4 | **Mehrknotenbetrieb:** jetzt abschalten oder fertig bauen? (HP-03) | abschalten; ein Node „muss perfekt sein“ (Architektur-Übersicht) |
| E-5 | **Kernumfang:** Welche Bereiche aus 5.3 gehören zum Produkt? Insbesondere Mail, KI, Integrationen, Automatisierungen, Abrechnung, Store-Editor, freie Container-Images | alles außer dem Kern ab Werk aus und nicht geladen; Mail als bewusste Einzelentscheidung |
| E-6 | **Ruhende Daten:** Plattenverschlüsselung ja/nein und wie entsperrt wird (HP-09) | ja; Entsperrweg vor dem ersten Kundenhost festlegen |
| E-7 | **Zweite PQC-Signatur** für Release/Update/Store jetzt (P6) oder nach dem Kern? | nach HP-01 bis HP-06; vor dem ersten öffentlichen Release, weil der Anker danach schwer zu tauschen ist |
| E-8 | **HTTP/3** am Edge an oder aus | aus, bis gebraucht |
| E-9 | **Passkeys bleiben klassisch** (kein PQC verfügbar): annehmen | annehmen und in der Risikoliste führen; öffentliche Passkey-Schlüssel nicht exportieren |

Vorschlag für die Risikoliste: HP-01 bis HP-10 als R-39 … R-48 aufnehmen (HP-04 = Nachtrag zu R-13, HP-02 = Nachtrag zu R-18, HP-09 berührt R-34).

---

## 9. Reihenfolge

1. **Sofort (klein, kein Betreiberentscheid nötig):** HP-05, HP-12, HP-14, HP-15, HP-16, HP-20, P4, HSTS aus HP-04.
2. **Vor echten Kundendaten:** HP-01 (P1, P2), HP-06 (P3), HP-02 nach E-1, HP-03 abschalten, HP-07.
3. **Vor dem ersten öffentlichen Release:** HP-23 (gemeinsamer Parser), dann HP-08 (P6), HP-10 (Modulschalter), HP-09 nach E-6.
4. **Danach:** P7, mTLS für Worker (falls Mehrknotenbetrieb gewünscht), Bibliotheksfrage HP-13.

Nachmessung nach Schritt 2 mit den drei Befehlen aus 4.4 („Abnahme“) am öffentlichen Endpunkt und am Host.

---

## Umsetzung Transport (2026-12-06)

Entscheidungen des Betreibers (E-1, E-2, E-3, E-8 aus Abschnitt 8) und ihre Umsetzung. Nicht Teil dieses Stands: Mehrknotenbetrieb/WireGuard (HP-03), Modulschalter (HP-10), zweite PQC-Signatur (HP-08). Risikoliste: R-39 (HP-01), R-40 (HP-02), R-43 (HP-05), R-44 (HP-06); R-41/R-42 sind für HP-03/HP-04 freigehalten.

| Befund | Entscheidung | Umsetzung | Stand |
|---|---|---|---|
| HP-01 Edge | signierter Edge-Caddy Pflicht, kein Debian-Rückfall; TLS 1.3, `x25519mlkem768` + `x25519`; HSTS; kein `Server`-Kopf; HTTP/3 aus (E-8) | `scripts/build-release.sh` baut und signiert `opennexus-edge-caddy-<version>-linux-amd64` (+ Eintrag, Signatur; Eintrag wird beim Signieren neu aus `pins.json` erzeugt, Hash und Signatur gegengeprüft), `release.yml` baut mit der Go-Version aus `pins.json`; `scripts/install.sh` lädt (über die signierte `SHA256SUMS`), legt nach `/opt/opennexus-os/edge/` und übergibt `--edge-caddy`; ohne Edge-Caddy im Release oder auf arm64 bricht der Installer ab. nexusd: `provisionEdge` ohne Binary scheitert mit `backend.error`; `tls.go` setzt die Richtlinie auf beiden Listenern, `protocols: [h1, h2]`, Header `Server` entfernt, HSTS (`max-age=63072000; includeSubDomains`) nur am Panel-Listener; der udp-443-Forward entfällt (Installer, `PortForwards.php`). Eine TLS-1.2-Ausnahme je Domain gibt es nicht und wurde nicht gebaut | Code und Mock-Tests grün; Edge-Caddy-Bau und TLS-Abnahme **auf dem Host offen** |
| HP-02 Eingang | Standard `direct` (E-1) | `install.sh`/`host-setup.sh --ingress direct\|tunnel`, Standard `direct`; `cloudflared`, Cloudflare-apt-Quelle, Benutzer, nft-Regeln, systemd-Einheit und `--cloudflared-dir`/`ReadWritePaths` nur im Tunnel-Modus; Host mit vorhandenem Tunnel ohne `--ingress tunnel`: Abbruch mit Anleitung (im `--dry-run` Warnung), nichts wird entfernt; Migration in `docs/betrieb/installation.md` | Dry-run-Tests grün |
| HP-05 nexusd-TCP | aus ab Werk | `NEXUSD_TCP=0`, `--nexusd-tcp` (Dev-Stack); `opennexus-status.sh` und `opennexus.sh` über den Socket (TCP nur als zusätzliche Warnung, wenn `OPENNEXUS_NEXUSD_PORT` gesetzt ist); `opennexus.env` schreibt den Port nur noch mit `--nexusd-tcp`. Der Dev-Stack des Betreibers (`NEXUSD_URL=http://127.0.0.1:7710` in `.env.local`) braucht `--nexusd-tcp`, sonst nicht erreichbar | Dry-run-Tests grün |
| Go-TLS-Untergrenze (P4) | TLS 1.3, X25519MLKEM768 zuerst; hybrid-only, wo beide Enden unsere sind | `internal/tlspolicy` (`Server`, `Client`, je mit `hybridOnly`); Freigabeseite `Server(false)`, Registry-Client `Client(false)` (TLS 1.2 → 1.3), `nexusd join` hybrid-only; die Health-Probe zu Zellen-Diensten (`InsecureSkipVerify`, Kundensoftware) bleibt bewusst ohne Untergrenze und ist im Quelltext-Test mit Begründung ausgenommen. `nexus-relay` hat keine eigene `tls.Config`. PHP: `TlsFloor` (eigene https-Endpunkte TLS 1.3), Framework-Vorgabe TLS 1.2 für alle anderen Clients (GitHub-Feed, Cloudflare-API, Stripe, KI-Anbieter, Kunden-Webhooks; ACME läuft im Caddy der Edge, nicht in PHP) | Tests: Konfiguration, Quelltext-Scan ohne `MinVersion`, Handshakes lokal (hybrid-only-Client gelingt; TLS-1.2-Client und X25519-only-Client scheitern gegen die hybrid-only-Konfiguration) |
| HP-06 SSH | strikt (E-3) | `host-setup.sh` schreibt `sshd_config.d/00-opennexus-hardening.conf` (Kex nur `mlkem768x25519-sha256`, `sntrup761x25519-sha512`, `…@openssh.com`, gefiltert gegen `ssh -Q kex`; Ciphers `chacha20-poly1305`, `aes256-gcm`; MACs Etm; `PasswordAuthentication no` nur mit gültigem `authorized_keys` für root oder den aufrufenden Benutzer), `sshd -t` vor `reload`, bei Fehler Drop-in wieder entfernt; `--no-ssh-hardening`, `--ssh-keep-password`. Gateway: nur Schlüssel, `AuthenticationMethods publickey`, RSA ≥ 3072, Kex hybrid zuerst + `curve25519-sha256` als Rückfall für Kunden-Clients; Zellen-`sshd` und Gateway → Zelle nur hybrid; `passwordHash` ≠ `null` wird mit `args.invalid` abgelehnt; Control Plane: `SshPassword::allowed()` fest `false`, Vertrag, UI-Texte de/en/fr/es | Tests grün; **Host-Test offen** |

**Messung lokal (kein Ersatz für die Abnahme am Host):** `go test ./...` in `components/nexusd` grün; die Handshake-Tests belegen, dass ein Client, der nur X25519MLKEM768 anbietet, gegen die Server-Konfiguration verbindet und ein TLS-1.2-Client scheitert. `ConnectionState.CurveID` gibt es erst ab Go 1.25 (`go.mod` steht auf 1.24): die Hybrid-Gruppe wird daher indirekt bewiesen (ein hybrid-only-Server nimmt nur Clients an, die sie anbieten). `ssh -Q kex` dieses Hosts (OpenSSH 10.0p2) listet alle drei Hybrid-Namen.

**Abnahme am Host (offen, Befehle aus 4.4):** `openssl s_client -connect panel.<domain>:4200 -groups X25519MLKEM768` gelingt und `-tls1_2` scheitert; `ssh -o KexAlgorithms=curve25519-sha256 <host>` scheitert; `ss -ltn` zeigt kein `127.0.0.1:7710` ohne `--nexusd-tcp`; `systemctl is-enabled cloudflared` ist im Direktbetrieb `not-found`.

**Nebenbefund:** Die Prüfung von `--approval-listen` in `host-setup.sh` (`^[A-Za-z0-9.:\[\]-]+:[0-9]+$`) lehnte unter bash 5.2 jede Adresse ab (`\]` beendet die Zeichenklasse nicht); korrigiert zu `^[][A-Za-z0-9.:-]+:[0-9]+$`.

**Offen:** Edge-Caddy nur für amd64 (arm64-Installationen brechen ab, bis `pins.json` eine zweite Architektur kennt); `ingress.tunnel.*` im Direktbetrieb scheitert nur über das fehlende Schreibrecht (`backend.error`), nicht mit einem eigenen Fehlercode; kein API-Schalter für HTTP/3 und keine TLS-1.2-Ausnahme je Domain; `hetzner/cloud-init.yaml` setzt weiter eigene sshd-Werte (das neue Drop-in mit `00-` hat Vorrang, aber beide Stellen sollten zusammengeführt werden); `docs/llms-full.txt` ist nicht neu erzeugt.

---

## Umsetzung Restbefunde (2026-12-07)

Umsetzung der übrigen Befunde ohne Betreiberentscheid, Ziel des Betreibers: wenig Funktionen, alles Nötige, so sicher wie möglich, neueste Kryptografie (PQC oder hybrid, wo beide Enden unsere sind).

| Befund | Umsetzung | Stand |
|---|---|---|
| HP-23 | gemeinsames Paket `components/nexusd/internal/pqsig` (strenger ML-DSA-65-Parser, `Verifier` mit Hybridregel, Fuzz-Ziel, Interop-Fixtures OpenSSL und PHP) | **erledigt** (Commit `ac854b7`); Ergänzung `NewVerifierFrom` (abwärtskompatibel) |
| HP-08 / E-7 P7 | Control Plane → nexusd: Kopf `X-Nexus-Signature-PQ`, dritter Teil des Freigabe-Tickets, Relay; Schlüsselsatz Ed25519 + ML-DSA-65 in `trusted-keys.pem`, `host.keys.rotate` ohne Rückschritt | **erledigt im Code**; Worker-Anfragen (ADR-0029) gehören dem Mehrknoten-Strang |
| HP-08 / P6 | Release: `SHA256SUMS.mldsa.sig` (`build-release.sh`, `install.sh` mit OpenSSL, Selbst-Update von nexusd mit `/etc/opennexus/release-mldsa.pub`); Store-Einträge Panel und Edge-Caddy: `<eintrag>.mldsa.sig`, `store-pubkey.pem` als Satz (nexusd `edgebuild`, `build-panel-release.sh verify`, `edge-caddy/build.sh verify`); Update- und Schwachstellen-Feed: `<feed>.json.mldsa.sig`, `NEXUS_UPDATE_PUBKEY` als Satz (`App\Security\HybridSignature`). Build ohne OpenSSL 3.5: Go-Werkzeug `nexus-pqsign`, `scripts/lib/pqsig.sh` | **erledigt im Code**; **Betreiber:** Schlüssel erzeugen und eintragen ([release-signieren.md](../../betrieb/release-signieren.md#8-zweite-signatur-ml-dsa-65-hp-08-hybrid)) |
| HP-04 | CSP ab Werk scharf (Caddy des Panels, `NEXUS_CSP=enforce`, unbekannter Wert = scharf); Sitzung im Cookie `__Host-nexus_session` (`HttpOnly; Secure; SameSite=Strict`), CSRF doppelt (`__Host-nexus_csrf` = HMAC des Tokens, Kopf `X-Nexus-Csrf` für jede ändernde Anfrage); nur Anmelde-Sitzungen per Cookie, API- und Impersonation-Token nur per Bearer; Token nicht mehr in `localStorage` (alter Eintrag wird gelöscht); HSTS und `Server`-Kopf waren schon erledigt (HP-01) | **erledigt im Code**; offen: Browser-Durchlauf mit scharfer CSP am Host |
| HP-07 | Schlüsselbund je Zweck (`secrets`, `reauth`, `signed-links`, `sso`, `csrf`) in `NEXUS_KEYRING_DIR` (`install-panel.sh keygen`, 0400, gruppen-/weltlesbar wird verweigert); Chiffrat `v2.<kid>.<…>` mit AAD `v2\|kid\|kontext`; Altformat bleibt lesbar; `nexus:secrets:rewrap` (findet Chiffrate in jeder Tabelle und in JSON, AES-GCM authentifiziert, Fremdes bleibt unberührt); `install-panel.sh rotate-key <zweck>`; ohne Schlüsselbund unverändert wie vorher | **erledigt im Code**; offen: AAD je Feld an den Aufrufstellen, Signierer in eigenem Prozess (B-17) |
| HP-09 | Doku richtiggestellt (Sicherheitsmodell sagte „Dataset-Verschlüsselung“); Betreiberabschnitt LUKS2/ZFS/Anbieter mit Entsperrwegen | **Doku erledigt**; Einrichtung: Entscheidung E-6 |
| BC-42 | `CONFIG_MPTCP=y` **[gemessen am Entwicklungs-Host, Debian 13]**; Seccomp-Regel `socket errno 93 [2,262,SCMP_CMP_MASKED_EQ,4294967295]` (EPROTONOSUPPORT, Programme fallen auf TCP zurück); Golden-File und Kopie in der Probe angeglichen | **erledigt für x86-64/arm64**; i386 wie BC-30 nicht erreichbar |
| HP-14 | `host-setup.sh` schaltet `incus-user.socket` ab und maskiert ihn; Mitglieder der Gruppe `incus` werden gemeldet | **erledigt** |
| HP-15 | `curl --tlsv1.3` in `install.sh` und `host-setup.sh` (Registry-Client war schon TLS 1.3, P4) | **erledigt** |
| HP-19 | Argon2id fest: 64 MiB, 4 Durchläufe (Anmeldung und Postfächer) | **erledigt** |
| HP-20 | gegenstandslos: das Gateway nimmt seit HP-06 gar keine Passwort-Hashes mehr an | – |

**Bewusst nicht gemacht (mit Empfehlung):**

- **`net.mptcp.enabled=0` je Dienst** (BC-42, wirkt auch für i386): ein neuer fester Wert `linux.sysctl.net.mptcp.enabled` würde auf einem Kernel ohne MPTCP den Start jedes Dienstes verhindern und gilt für vorhandene Instanzen als Abweichung. Empfehlung: am Host messen (Start einer Instanz mit dem Wert, `checkDrift` an einer alten Instanz), dann als vierten festen Wert ergänzen.
- **HP-16** (Freigabeseite im Klartext auf `0.0.0.0`): der Edge in `p-edge` erreicht die Seite über die Zellenbrücke; Loopback allein geht nicht. Empfehlung: an die Brückenadresse binden und `host-setup.sh` erzwingt Brücke oder Loopback (kleine Änderung, aber am Host zu prüfen).
- **HP-12** (`fake`-Backend als Vorgabe): betrifft den Dev-Stack; Empfehlung `incus` als Vorgabe, `fake` nur mit `--backend fake` und Warnung (Abstimmung mit dem Dev-Stack nötig).
- **HP-17, HP-18, HP-21, HP-22:** HP-21 ist mit HP-01 erledigt (kein HTTP/3). HP-17 (ECDSA statt RSA, kürzere Laufzeit) und HP-18 (Simulatoren aus dem Paket) sind klein, berühren aber Kundendienste bzw. die Paketliste; HP-22 ist ein Hinweis im Setup.
- **HP-10, HP-11, HP-13:** Umfang- und Bibliotheksfragen, Entscheidung des Betreibers.

**Messung lokal (Entwicklungs-VM, 2026-12-07; kein Ersatz für die Abnahme am Host):** `go test` für `cmd/nexusd`, `cmd/nexus-pqsign`, `internal/{edgebuild,hostexec,installer,backend/incus,api,approvepage,relay,pqsig}` grün; PHPUnit `tests/Security/{Keys,SessionCookie,PanelCsp,SignIn,HybridSignature}Test.php` und `tests/Update` grün; `scripts/tests/pqsig-test.sh` (9, Interop OpenSSL 3.5 ↔ Go), `host-setup-dryrun-test.sh` (325), `install-direct-dryrun-test.sh` (47), `release-hardening-test.sh` (88) grün; `vue-tsc` ohne Fehler. **Nicht gemessen:** PHP der Zelle `p-panel` (Debian-PHP mit OpenSSL 3.5) mit ML-DSA, Browser-Durchlauf mit scharfer CSP und Cookie-Sitzung, MPTCP-Regel auf dem Host (`socket(AF_INET, SOCK_STREAM, 262)` muss `EPROTONOSUPPORT` liefern).

**Nachtrag 2026-12-13 (HP-06, Entscheidung des Betreibers):** Nach einem Update muss die SSH-Passwort-Anmeldung des Hosts weiter funktionieren. Das Drop-in `00-opennexus-hardening.conf` enthält deshalb kein `PasswordAuthentication`/`KbdInteractiveAuthentication` mehr; der PQ-Hybrid-Kex samt Chiffren und MACs bleibt Standard. Abschalten der Passwort-Anmeldung ist ein ausdrücklicher Opt-in (`host-setup.sh --ssh-disable-password` oder `opennexus ssh password off`, eigenes Drop-in `01-opennexus-password.conf`, nur mit gültigem `authorized_keys`); `--ssh-keep-password` bleibt als wirkungsloser Alias. Hosts mit dem alten Standard behalten ihre Wahl (Migration schreibt das `01-`Drop-in). Die obige Tabellenzeile beschreibt den Stand vom 2026-12-06.
