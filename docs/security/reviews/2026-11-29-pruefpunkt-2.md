# Sicherheitsprüfung Prüfpunkt 2 — Code-Tests entlang des Testplans, vorgemerkte Punkte, Risikoliste

- **Datum:** 2026-11-29 (Arbeitsstand `main` `d17fc03`, eigener Arbeitsbaum)
- **Prüfer:** unabhängiger Sicherheitsprüfer (nicht am Code beteiligt). Der Bericht empfiehlt und behebt, was eindeutig ist; **über die Annahme von Restrisiken entscheidet ein Mensch** ([Risikoliste](../risikoliste.md)).
- **Auftrag des Betreibers (wörtlich):** „security expert: security test durchführen und lücken dokumentieren sowie schließen und risiko liste“.
- **Gegenstand:** [securitytesting.md](../securitytesting.md) Abschnitte 2.1–2.4, 2.6–2.10 auf Code-Ebene; alle für diesen Prüfpunkt vorgemerkten Punkte (ADR-0017 Nachträge 1–4, ADR-0021, -0023, -0024, -0025, -0026, -0027, Webmail-Loopback, `isOperator()`, Ratenbegrenzung hinter dem Tunnel).
- **Methode:** Code gelesen, Verträge gegen Code gehalten, Belege als Tests gegen das Fake-Backend, den Incus-Mock und reine Funktionen ausgeführt (PHPUnit, `go test`, Vitest). Jeder behobene Befund hat einen Regressionstest, der vor der Korrektur fehlschlug.

**Grenzen (ehrlich benannt):**

- **Kein echter Host, kein Browser, kein Netz von außen.** Alles zu Incus, nftables, systemd, Postfix/rspamd/Roundcube, OpenSSH, Caddy und Cloudflare ist aus Code und Konfiguration hergeleitet, nicht gemessen. Abschnitt 2.5 des Testplans (Zellen, Netz, Host) und alle T-Tests aus Prüfpunkt 1 bleiben Aufgabe für die Test-VM. Kein Schemathesis-, ZAP-, nmap-, testssl-, swaks- oder gitleaks-Lauf (nicht installiert bzw. braucht ein laufendes System).
- Der IDOR-Durchlauf deckt 299 von 450 Operationen mit Pfadparameter mit **echten** fremden Zeilen ab; für 41 Parameterarten gab es keine Testzeile (Liste in ST-01), dort wurde nur „unbekannte Kennung“ und die Rollenprüfung getestet.
- Nicht geprüft: Abrechnung/Stripe (2.9) über die Signaturprüfung des Webhooks hinaus, Updates/sysupdate (2.10, nie gebaut), OS-Image, CLI.
- Die Symfony-Advisories (ST-11) sind dem Werkzeug `composer audit` geglaubt, nicht einzeln nachvollzogen.

---

## 1. Ergebnis in Zahlen

**0 Kritisch · 3 Hoch · 9 Mittel · 11 Niedrig (23 Befunde), dazu ST-01 ohne Befund.**

| Schwere | behoben (Code + Test) | offen |
|---|---|---|
| Hoch | ST-02, ST-03 (Kern), ST-05 | ST-03 Rest (Entscheidung Betreiber) |
| Mittel | ST-04, ST-06, ST-08, ST-11 | ST-12, ST-13, ST-14, ST-15, ST-16 |
| Niedrig | ST-07, ST-09, ST-10, ST-17, ST-18 (teilweise) | ST-19 … ST-24 |

Schwere wie in Prüfpunkt 1: **Kritisch** = Übernahme/Datenverlust ohne Vorbedingung · **Hoch** = bricht eine zugesagte Grenze unter realistischer Vorbedingung · **Mittel** = Lücke mit Vorbedingung oder begrenzter Wirkung · **Niedrig** = Härtung, Betrieb.

**Braucht ein neues nexusd auf dem Host** (`make nexusd-install`): ST-05 (Mail), ST-06 (Freigabeseite), ST-07 (Sammelfreigabe), ST-08 (Schwärzung), ST-10 (SSH-Gateway), ST-18 (System-Terminal „belegt“). Für ST-05 und ST-10 muss nexusd die Konfiguration danach neu schreiben (`mail.domain.set` bzw. `ssh.gateway.set`/`ssh.user.set` eines beliebigen Eintrags; der Abgleich der Control Plane tut es). **Braucht `composer install` in der Control Plane:** ST-11.

---

## 2. Befunde

### Hoch

#### ST-02 · Hoch · Schicht 1 — Erneute Anmeldung durch einen selbst geschriebenen Freigabe-Umschlag ersetzbar

- **Wo:** `Security/SecurityGate.php`, `Auth/ApprovalReauth::envelopeBelongsToSession` (ADR-0017 Nachtrag 2 Nr. 3, dort als offene Frage vorgemerkt).
- **Reproduktion (vor der Korrektur, als Test):** Mit einem Sitzungstoken eines Administrators, **ohne** Passwort und ohne Passkey: `POST /auth/approval-challenge` (braucht keine erneute Anmeldung) für irgendeine Umgebung; dann die Zieloperation mit `confirm: true` und `approval: {optionsId, envelope: {credentialId: "x", clientDataJSON: "x", authenticatorData: "x", signature: "x", nonce, notAfter}}`. Die `SecurityGate` wertete das als frische Anmeldung, weil Nonce und Ablauf zur eigenen Challenge passten. Der bestehende Test `testAnEnvelopeOfTheApprovalPageStandsInForTheReauthToo` zeigte es selbst: Müll-Umschlag, `202`, Zelle weg (Fake-Backend).
- **Auswirkung:**
  1. Wo die Operation **keine Zelle erreicht**, prüft niemand die Signatur: `purgeSubscriptionNow` ohne Projekte, `deleteBackup` ohne Schnappschuss am Node, `purgeMailDomainNow`/`purgeMailboxNow` bei externem Mail-Server. Eine gestohlene Sitzung löscht dort ohne jede zweite Hürde; die Challenge wird nicht verbraucht und ist 9 Minuten wiederverwendbar.
  2. Mit Zelle lehnt nexusd die gefälschte Signatur ab, aber erst **nach** `cell.delete` (Zelle gestoppt, Abo auf „wird gelöscht“, Abrechnung beendet): Ausfall aller Umgebungen eines Kunden mit einer gestohlenen Sitzung.
  3. Die Löschrichtlinie „nur Passkey“ (Nachtrag 4) galt als erfüllt, obwohl kein Passkey geprüft wurde.
- **Korrektur:** Ein Umschlag zählt nur noch als erneute Anmeldung, wenn **seine Challenge selbst mit gültigem `X-Nexus-Reauth` angefordert wurde** (Merker `reauth` an der Challenge, Methode des dortigen Nachweises). Die Methode für die Löschrichtlinie ist die dort geprüfte, nie „passkey“ auf Zuruf. Die Browser-Zeremonie mit Anmelde-Passkey (von der Control Plane selbst verifiziert) bleibt unverändert.
- **Verhaltensänderung:** Wer die Freigabeseite nutzt und in den letzten 5 Minuten nicht bestätigt hat, wird beim Ausführen einmal nach Passwort/Passkey gefragt (die Oberfläche tut das von selbst und wiederholt den Aufruf; ein noch gültiges Token schickt sie ohnehin mit jeder Anfrage mit). Bei Richtlinie „Passkey“ braucht der Betreiber einen **Anmelde**-Passkey; der Genehmiger-Passkey der Freigabeseite erfüllt die Richtlinie nicht mehr, weil die Control Plane ihn nicht prüfen kann.
- **Tests:** `ApprovalReauthTest` (`…OnlyForAChallengeAskedWithOne`, `testAForgedEnvelopeNeverReplacesTheReauthWhereNoCellChecksIt`, Sammelfreigabe). **Commit** `dc59a1e`. **Status: behoben.**
- **Rest:** Wer Sitzung **und** gültiges Reauth-Token hat (5 Minuten nach einer echten Bestätigung), hatte und hat die Wirkung von oben; das ist die Zusage von `x-reauth`, nicht mehr. Komfort „eine Abfrage“ für die Freigabeseite ließe sich mit einer nexusd-Operation `approval.verify` (prüft, verbraucht nicht) zurückholen: Entscheidung 3 in Abschnitt 5.

#### ST-03 · Hoch · Schicht 1 — Kundeninhalt ohne Freigabe und ohne Kundenprotokoll über Umwege (ADR-0021)

- **Wo:** `Support/ContentAccess.php`, Vertragskennzeichen `x-content`.
- **Reproduktion (vor der Korrektur, als Test):** Betreiber mit Rolle **Support**, keine Freigabe des Kunden:
  - `POST /environments/{id}/ssh-users {username, publicKeys:[eigener Schlüssel], shell:true}` → `201`: Shell in der Kundenzelle.
  - `POST …/cron-jobs {command: "tar c /srv/project | nc …"}` → `201`; `POST …/cron-jobs/{id}/run` liefert die Ausgabe.
  - `POST /mail/…/mailboxes/{id}/password`, `…/app-passwords`, `PUT …/forward` → Zugang zu bzw. Kopie der Post.
  - `POST /subscriptions/{id}/members {email: <eigene oder eine Strohmann-Adresse>}` → Mitglied; Mitglieder lesen alles ohne Prüfung und ohne `operator.content_access`.
  Für **Administratoren** (`content.access`) erschienen dieselben Handlungen nicht im Zugriffsprotokoll des Kunden, entgegen ADR-0021 Nr. 3 („jeder Zugriff“).
- **Auswirkung:** Die Zusage „Support: Kundeninhalte nur mit Support-Freigabe“ und die Protokollpflicht für `content.access` galten nur für Operationen, die Inhalt *zurückgeben*, nicht für die, die einen Weg zum Inhalt *schaffen*.
- **Korrektur:** `x-content` zusätzlich an `createSshUser`, `updateSshUser`, `setSshUserPassword`, `createCronJob`, `updateCronJob`, `runCronJob`, `listCronJobRuns`, `setMailboxPassword`, `createMailAppPassword`, `setMailForward` (Vertrag, additiv). Mitglieder und Rollen eines Kunden (`inviteCustomerUser`, `updateCustomerUser`, `addSubscriptionMember`, `updateSubscriptionMember`) verlangen von Betreibern, die dort nicht selbst Mitglied sind, `content.access` (protokolliert als `operator.content_access`, Inhaltstyp `members`) oder eine uneingeschränkte Freigabe; Ausnahme: der erste Benutzer eines Kunden ohne Benutzer (Einrichtung).
- **Verhaltensänderung:** Support, Techniker und eigene Rollen ohne `content.access` erhalten für diese Operationen `403 support.access_required`, bis der Kunde freigibt. Administratoren arbeiten wie bisher; der Kunde sieht jetzt jeden dieser Schritte im Zugriffsprotokoll und (Standard) als Benachrichtigung. Listen und Lesen (Namen, Zeitpläne, Fingerabdrücke) bleiben frei.
- **Tests:** `ContentAccessIndirectTest` (4 Tests). **Commit** `e78647d`. **Status: Kern behoben.**
- **Offen (Entscheidung Betreiber, Risikoliste R-03):** Wer Dienste ändern und ausrollen darf (`service.manage`, `service.deploy`, Store-Installation, WordPress-Verwaltung, PHP-Einstellungen), kann Code in der Zelle ausführen und damit Inhalte lesen. Das ist nicht mit einem Kennzeichen zu lösen, ohne die Rolle Support für den Betrieb unbrauchbar zu machen. Dazu ST-23 (Auftrags- und Bereitstellungsprotokolle ohne `x-content`). Und: Wer einen Kunden **anlegt**, kann ihm als ersten Benutzer ein eigenes Konto geben (die Ausnahme für die Einrichtung); der Inhaber sieht es in der Mitgliederliste und im Protokoll, verhindern lässt es sich nur, indem Kunden von Administratoren angelegt werden.

#### ST-05 · Hoch · Schicht 2/3 (`p-mail`) — Jedes Postfach kann im Namen fremder Kundendomains senden, mit deren DKIM-Signatur

- **Wo:** `nexusd/internal/backend/incus/mailconf.go` (Postfix `main.cf`/`master.cf`, rspamd `dkim_signing.conf`), `mailwebconf.go` (Roundcube). Enthält den vorgemerkten Punkt „Webmail-Loopback ohne Anmeldung“.
- **Beleg (Konfiguration, nicht gemessen: die Mail-Zelle lief nie auf einem Host):**
  - Postfix kannte keine Besitzer von Absenderadressen (`smtpd_sender_login_maps` fehlte, kein `reject_sender_login_mismatch`). Ein an 587/465 angemeldetes Postfach `a@kunde-a.example` durfte `MAIL FROM:<chef@kunde-b.example>` senden.
  - rspamd signierte mit `allow_username_mismatch = true`, `use_domain = "header"`: die Signatur von `kunde-b.example` unter Post von Kunde A.
  - Roundcube ließ beliebige Identitäten zu (`identities_level` nicht gesetzt = 0) und liefert über `127.0.0.1:10587` **ohne Anmeldung** ein (`permit_mynetworks`); das Versandlimit je Postfach greift dort nicht.
- **Auswirkung:** Phishing im Namen eines anderen Kunden desselben Servers mit gültigem SPF, DKIM und DMARC. Mandantentrennung in der Mail gebrochen; Schaden für den Ruf der Domain des Opfers und der IP.
- **Korrektur:** `smtpd_sender_login_maps` (jede Adresse einer Mail-Domain gehört den anmeldefähigen Postfächern genau dieser Domain; Datei `/etc/postfix/sender_login`), `reject_sender_login_mismatch` auf `submission` und `smtps` (nicht auf Port 25), rspamd `allow_username_mismatch = false`, Roundcube `identities_level = 1` (Adresse fest, Name frei).
- **Verhaltensänderung:** Senden „als“ eine Adresse einer **anderen** Mail-Domain ist nicht mehr möglich, auch nicht innerhalb desselben Abonnements; innerhalb einer Domain darf weiter jedes Postfach jede Adresse der Domain nutzen (Alias, `+tag`). Im Webmail ist die Absenderadresse die des Postfachs.
- **Tests:** `mail_sender_test.go`. **Commit** `0da21ae`. **Status: im Code behoben; neues nexusd einspielen; auf dem Host abnehmen (T-30 unten), bevor Mail für Kunden freigegeben wird.**
- **Rest:** Der Kopf-Absender (`From:`) einer fremden, **nicht** hier gehosteten Domain wird nicht abgelehnt (üblich; ohne Signatur, DMARC des Inhabers entscheidet). Master-Geheimnis des Webmail siehe ST-14.

### Mittel

#### ST-04 · Mittel · Schicht 1 — Freigabe „nur Logs“ öffnet Dateimanager und Terminal

- **Beleg:** `ContentAccess::TYPE` kennt sechs Inhaltstypen; Operationen ohne Eintrag (Dateien, Terminal, Malware-Berichte, WordPress-Passwort) galten als „jede Freigabe genügt“. Test vorher: Freigabe `contentTypes: [logs]` → `GET …/files` `200`.
- **Korrektur:** Operationen ohne eigenen Inhaltstyp verlangen eine Freigabe für **alle** Inhaltstypen (der Standard, wenn der Kunde nichts einschränkt). **Commit** `e78647d`, Test `testAGrantForLogsOpensNeitherFilesNorAShell`. **Behoben.** Sauberer wären eigene Typen `files` und `terminal` im Vertrag (additiv, UI): Empfehlung, nicht umgesetzt.

#### ST-06 · Mittel · Schicht 2 — Freigabeseite: 100 Müllanfragen je Minute sperren jede Freigabe (ADR-0017 Nachtrag 3)

- **Beleg:** `approvepage` zählt Fehlversuche je Client-Adresse und gesamt (100/min) und lehnte danach **alle** Anfragen ab, auch mit gültigem Ticket. Die Client-Adresse stammt aus `CF-Connecting-IP`/`X-Forwarded-For`, die der Anrufer frei wählt; die Gesamtgrenze teilt sich das ganze Internet. Wer die Seite erreicht, hält damit `cell.purge`, Schlüsselrotation und das System-Terminal (Notfallzugang!) beliebig lange gesperrt.
- **Korrektur:** Die Grenze gilt nur noch für Fehlversuche; ein Ticket mit gültiger Signatur der Control Plane wird immer bedient (eine Signatur lässt sich nicht raten, die Grenze schützt dagegen nichts). Test `TestAValidTicketIsServedWhileFailuresAreLimited`. **Commit** `9ef9d4d`. **Behoben (nexusd einspielen).**
- **Übrige Prüfung des Zugangstickets:** Reihenfolge Signatur → Ansprüche → Empfänger → Lebensdauer → Ablauf → Bindung an Operation/Ziel/Nonce → Einmaligkeit: in Ordnung. Domänentrennung (`opennexus.approval-ticket.v1\n`) verhindert die Verwechslung mit einer Anfragesignatur (die mit `requestId`-JSON beginnt). Wiederholungsspeicher schließt bei Lese-/Schreibfehler (`503`). Befehlsausgabe: Pfade einfach, E-Mail doppelt gequotet (`\`, `"`, `$`, `` ` `` entschärft); `nexusd approver add` lässt ohnehin nur `[A-Za-z0-9 ._@-]` als Namen zu. Kein Befund.

#### ST-08 · Mittel · Schicht 2 — `store.script.run`: Schwärzung nur der wörtlichen Werte

- **Beleg:** `ops.Redact` ersetzte nur den exakten Wert. `curl -v -u x:$TOKEN` (Kopf `Authorization: Basic <base64>`), `git` mit Token in der URL (prozentkodiert), Hex-Ausgaben blieben lesbar und landeten im Auftragsprotokoll (für Kunde **und** Betreiber sichtbar).
- **Korrektur:** zusätzlich Base64 (vier Formen), Hex, URL-Kodierung jedes Geheimnisses (ab 8 Zeichen Länge der Form) sowie `Authorization`-Köpfe und Zugangsdaten in URLs. Zeilen wie „Admin-Passwort: …“, die ein Skript absichtlich ausgibt, bleiben. Test `TestRedactCoversEncodingsOfASecret`. **Commit** `9ef9d4d`. **Behoben (nexusd einspielen).**
- **Rest (nicht behebbar):** Ein Skript, das ein Geheimnis verraten *will* (zerstückelt, verschlüsselt, per Netz), kann es. Der Autor ist ein Betreiber mit `store.manage`; die Geheimnisse sind Eingaben des Kunden. Risikoliste R-08.

#### ST-11 · Mittel · Lieferkette — Symfony 8.1.11 mit 15 Sicherheitshinweisen

- **Beleg:** `composer audit --locked` (2026-11-28): 15 Hinweise in `symfony/*` < 8.1.12, u. a. Weiterleitung auf fremde Hosts bei Pfaden mit `//` (CVE-2026-133745), `require_tls` des Mailers umgehbar (CVE-2026-133751/-133755), Fehlerseiten mit Details bzw. `Proxy`-Kopf unter CLI-Workern (CVE-2026-133762, CVE-2026-134792; hier php-fpm, also nicht betroffen), `UrlGenerator`, `NoPrivateNetworkHttpClient` (nicht genutzt, eigene Prüfung `UrlGuard`).
- **Korrektur:** `composer update "symfony/*"` auf 8.1.12/8.1.13 (nur `composer.lock`). Danach `composer audit`: keine Hinweise. Voller PHPUnit-Lauf mit den neuen Versionen: siehe Abschnitt 6. **Behoben; auf jedem Checkout `composer install` ausführen.**
- **Sonst:** `npm audit --omit=dev` (UI): 0 Hinweise. `govulncheck ./...` (nexusd, Go 1.27.4, keine Fremdmodule): keine Schwachstellen. `components/edge-caddy` (Caddy 2.11.9, Coraza 2.6.2, viele Abhängigkeiten) und `components/cli`: **nicht** geprüft; CI-Schritt empfohlen (Risikoliste R-11).

#### ST-12 · Mittel · Schicht 1/3 — Client-Adresse hinter Tunnel/Edge: Ratenbegrenzung, IP-Liste, Audit (vorgemerkt)

- **Befund (hergeleitet, nicht gemessen):**
  - Die Control Plane glaubt `X-Forwarded-For` nur von `NEXUS_TRUSTED_PROXIES` (Produktion: `127.0.0.1` und die Edge; Dev-Stack: nichts). Der Edge-Caddy hat keine `trusted_proxies`; hinter dem Cloudflare-Tunnel ist sein Gegenüber das Proxy-Gerät (`127.0.0.1`). Voraussichtlich sieht die Control Plane dann **für alle Benutzer dieselbe Adresse**.
  - Folgen: Die Anmeldesperre (`ip|E-Mail`, 5 Fehlversuche/min) wird zur Sperre **je Konto für alle**: Jeder im Internet kann ein bekanntes Konto dauerhaft aussperren (5 Anfragen/min), Rateversuche bleiben auf 7200/Tag je Konto begrenzt. Eine IP-Erlaubnisliste für Betreiber sperrt alle aus oder niemanden. Audit, Sitzungsliste und Anmeldehistorie zeigen die Proxy-Adresse. Eingehende Integrations-Routen mit `verification: none` + `ipAllowlist` prüfen die falsche Adresse.
  - Der WAF-Leser (`edgewaf.go: clientAddr`) nimmt bei Loopback-Gegenüber den **ersten** `X-Forwarded-For`-Eintrag; ob den der Client setzen kann, hängt davon ab, ob der vordere Hop ersetzt oder anhängt. Falls anhängt: Sperren gegen frei wählbare Adressen (Aussperren Dritter, Umgehen der eigenen Sperre).
  - Eine kontoweite Sperre unabhängig von der Adresse (z. B. 20 Fehlversuche/Stunde je Konto) gibt es nicht; bei direkter IP (Hetzner) ist Raten über viele Adressen nur je Adresse gebremst. Passwort-Hash: Argon2id, MFA für Betreiber Pflicht (Standard).
- **Empfehlung:** Im Tunnelmodus am Edge `trusted_proxies` = Loopback und als Client-Kopf ausschließlich `CF-Connecting-IP` (nur dann vertrauenswürdig, wenn die Edge allein über den Tunnel erreichbar ist: genau der Tunnelmodus); im direkten Modus keine Köpfe glauben. Zusätzlich kontoweite, langsame Sperre. **Nicht blind umgesetzt**, weil das Verhalten der Kette nur auf dem Host zu sehen ist: Abnahmetest T-31. **Offen.**

#### ST-13 · Mittel · Schicht 1 — Panel ohne Content-Security-Policy; Sitzungstoken in `localStorage`

- **Beleg:** `components/control-plane/deploy/Caddyfile` setzt `X-Frame-Options: DENY`, `nosniff`, `Referrer-Policy`, `Permissions-Policy`, aber keine CSP und kein HSTS (TLS endet davor). Das Sitzungstoken liegt in `localStorage` (`ui/src/api/client.ts`). Ein XSS im Panel (nicht gefunden: Vue escapt, einziges `innerHTML` ist die eingebaute Doku) hätte damit die Sitzung; `x-reauth` und die zweite Signatur begrenzen den Schaden (darum war ST-02 wichtig).
- **Vorschlag (nicht blind eingeschaltet, weil Monaco, xterm und der Vite-Build nur im Browser zu prüfen sind):** `Content-Security-Policy: default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline'; img-src 'self' data: blob: https:; font-src 'self' data:; connect-src 'self'; worker-src 'self' blob:; frame-src 'self' https:; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'` zuerst als `…-Report-Only`, nach einem Durchlauf aller Seiten scharf; HSTS an der Edge. **Offen.**
- **Geprüft und in Ordnung:** keine Cookies (zustandslose Bearer-Tokens, also kein CSRF), keine CORS-Freigaben (nur gleiche Herkunft), Freigabeseite mit strenger CSP, WebSocket-Adressen mit Einmal-Token (60 s). Reauth-Token siehe ST-24.

#### ST-14 · Mittel · Schicht 3 (`p-mail`) — Webmail-Anmeldung hält ein Geheimnis für alle Postfächer

- **Beleg:** Die Einmal-Anmeldung des Webmail läuft über einen Dovecot-Master-Zugang; das Geheimnis liegt in der Zelle für `www-data` lesbar (`mailweb.go`, `0640 root:www-data`). Roundcube läuft als `www-data`.
- **Auswirkung:** Eine Lücke in Roundcube (Codeausführung oder Dateilesen; dort historisch häufig) gibt Lesezugriff auf **alle Postfächer aller Kunden** dieses Mail-Servers und, über den Loopback-Sender, Versand ohne Anmeldung. ST-05 begrenzt seit der Korrektur nur, was ein *Benutzer* im Webmail einstellen kann, nicht, was der Prozess kann.
- **Empfehlung:** Master-Zugang nur für die Dauer einer Anmeldung und je Postfach (kurzlebiges Token als Dovecot-Passwort über ein eigenes `passdb`, das nur dieses Token für dieses Postfach kennt), Roundcube zügig patchen, Webmail je Mail-Server abschaltbar lassen (ist es). **Offen: Entscheidung Betreiber (R-14).**

#### ST-15 · Mittel · Schicht 3 (`p-ssh`, ADR-0023) — Gateway-Schlüssel für alle Anmeldekonten lesbar, `p-ssh` erreicht jeden Port jeder Zelle

- **Bewertung des vorgemerkten Punkts:** Der private Schlüssel `gateway_key` ist `0640 root:nexuslogin`; jedes Anmeldekonto gehört der Gruppe. Ein Konto kann in `p-ssh` nur `ssh-forward` ausführen (`ForceCommand`, Heimatverzeichnis `/`, kein `~/.ssh/rc`, `PermitUserEnvironment no`, kein `AcceptEnv`, keine Weiterleitungen, eigene Befehle gehen als **ein** Argument in die eigene Zelle). Ich fand **keinen Weg**, als Kunde den Schlüssel zu lesen oder eine fremde Zelle zu wählen. Die Grenze ist aber eine einzige: `ForceCommand` + OpenSSH. Ein Fehler dort (oder im `ssh`-Client, der mit einem vom Kunden kontrollierten Server spricht: der Kunde kann root in seiner Zelle werden und deren sshd ersetzen) gibt den Schlüssel preis, und der passt als `project` in **jede** Zelle mit SSH-Anmeldung.
- **Zusätzlich gefunden:** Die Zellen-Firewall erlaubt `p-ssh` (wie `p-edge`) neue Verbindungen in das **ganze** Zellennetz auf **allen** Ports (`egress.go: buildRuleset`, `platform`), gebraucht wird nur `tcp/22`. Ein Ausbruch aus `ForceCommand` erreichte damit auch Dienste, die nur an der Zellenadresse lauschen.
- **Behoben (klein):** ST-10. **Empfehlung (Host-Test nötig, daher nicht blind):** nft-Regel für `p-ssh` auf `tcp dport 22`; mittelfristig `sshpiperd` (Schlüssel nie in Reichweite eines Kundenkontos), wie im ADR als Ausweg genannt. **Offen: Entscheidung Betreiber (R-15).**

#### ST-16 · Mittel · Schicht 1/2 (ADR-0027) — System-Terminal: was die zweite Signatur nicht abdeckt

Geprüft wurden alle im ADR und in `docs/versions/1.2.md` genannten Punkte:

| Punkt | Ergebnis |
|---|---|
| Schalter vor Signatur (`api.go: execute`) | hält: `hostshell.disabled` vor `Verify`, Ereignis `denied`, keine Signatur verbraucht (`TestHostShellIsOffByDefaultAndKeepsTheSignature`) |
| Bindung der Signatur | Operation `host.shell.open` + Node-Kennung + Ziel `node`; **nicht** Grund und Dauer (siehe unten) |
| Eine Sitzung, Ticket | hält: Platz belegt ab Öffnen bis Ende bzw. Ablauf des Tickets (60 s), Ticket einmalig, an die Sitzung gebunden |
| Aufzeichnung | hält: Datei `0600` in `0700`, `fsync` je Zeile, Schreibfehler beendet die Sitzung, ohne Aufzeichnung kein Start |
| Helfer, `SO_PEERCRED` | hält im Code: uid 0 **und** `/proc/<pid>/exe` = eigenes Programm, erster Rahmen muss die Fenstergröße sein, Rahmen ≤ 64 KiB; unter systemd **ungemessen** |
| Feste Umgebung, kein Feld erreicht den Prozess | hält (`TestHostShellIsNarrow`) |
| `asRoot` in der Zelle | hält: nur Betreiber-Sitzung mit `content.access`, Begründung, `operator.terminal_root` für den Kunden sichtbar |
| `system.shell` nie für Tokens/Dienstkonten/Impersonation | hält (Controller prüft zusätzlich selbst) |

**Restrisiken (bleiben, solange die Funktion existiert):**

1. **Die Sitzung läuft über die Control Plane.** Ticket und Datenstrom gehen durch Control Plane und Relay. Ist die Control Plane übernommen, bekommt der Angreifer die Root-Sitzung in dem Moment, in dem der Inhaber sie **berechtigt** öffnet (oder er hängt sich mit dem Ticket selbst an). „Die Control Plane allein kann nie eine Host-Shell öffnen“ stimmt; „eine übernommene Control Plane bekommt nie eine“ stimmt nicht.
2. Die Signatur bindet weder Grund noch Dauer: Eine übernommene Control Plane macht aus „10 Minuten, Platte voll“ 60 Minuten mit beliebigem Grundtext. Der Mensch sieht auf der Freigabeseite nur „host.shell.open auf diesem Server“.
3. Bekannt aus dem ADR: Geheimnisse im Klartext in der Aufzeichnung (90 Tage), Aufzeichnung auf dem Host löschbar, übernommenes nexusd erreicht den Socket ohne Signatur, Ausgabe hält die Sitzung bis zum harten Ende offen.

**Empfehlung:** Schalter nur für den Notfall einschalten und danach wieder aus (`host-setup.sh` ohne `--allow-host-shell`); normale Verwaltung über SSH auf dem Host. Dauer in das signierte Ziel aufnehmen (`node/ttl:<s>`, Vertragsänderung) wäre eine kleine Verbesserung. **Offen: Entscheidung Betreiber (R-16).**

### Niedrig

| Nr. | Schicht | Befund | Status |
|---|---|---|---|
| ST-07 | 2 | **Sammelfreigabe für jede Operation.** nexusd nahm `targets` für alle Operationen mit zweiter Signatur an (auch `node.decommission`, `host.shell.open`, `snapshot.delete`, `mail.purge`); der Vertrag kennt sie nur für Zellen. Jetzt nur `cell.purge`/`cell.purge_now` (`approval.BatchOps`), Test `TestApprovalBatchOnlyForCellPurge`. Sonstige Prüfung der Sammelfreigabe (Listenbindung über die Challenge, je Ziel einmal, gleicher Zähler, Zustand fail-closed, Neustart): **hält**. | behoben `9ef9d4d` (nexusd) |
| ST-09 | 1 | **SSRF-Prüfung ließ Sonderbereiche durch:** NAT64 `64:ff9b::/96`, 6to4 `2002::/16`, Teredo, Multicast (IPv4/IPv6), `192.0.0.0/24`, `198.18.0.0/15`. Praktisch nur mit passendem Gateway ausnutzbar. Jetzt abgelehnt bzw. nach der enthaltenen IPv4-Adresse beurteilt. Geprüft und in Ordnung: `127.0.0.1:7710`, `169.254.169.254`, `10.77.0.0/16`, `::1`, IPv4-in-IPv6, CGNAT, Benutzerteil in der URL, nur `https`, keine Weiterleitungen, Verbindung zur geprüften Adresse (kein DNS-Rebinding), Zahlen-Schreibweisen (`2130706433`, `0x7f.1`) lösen nicht auf. Eine Prüfung für Webhooks, Automationen, Monitore, Integrationen, KI-Anbieter (`UrlGuard::isPublic`). | behoben `9abd981` |
| ST-10 | 3 | **`ssh-forward`: Escape-Zeichen des inneren `ssh` aktiv.** Mit Terminal konnte der Kunde `~`-Befehle an den Client in `p-ssh` richten. Die Befehlszeile (`~C`, Weiterleitungen) ist seit OpenSSH 9.2 ab Werk aus; jetzt `-o EscapeChar=none`, im Quelltext-Test festgenagelt. | behoben `0da21ae` (nexusd) |
| ST-17 | 1 | **CSV-Export Monitoring:** führender Tabulator/Wagenrücklauf vor `=` wurde nicht entschärft (Server-Export Malware-Bericht tat es schon). | behoben `0da21ae` |
| ST-18 | 2 | **Signatur wird verbraucht, bevor feststeht, dass die Operation läuft:** Reihenfolge in `execute` ist Signatur → Ratenlimit (10/h) → Protokoll schreibbar → Operation; `host.shell.open` prüfte „belegt“ erst danach, und ein nie eingelöstes Shell-Ticket ließ die Aufzeichnungsdatei ohne Endzeile offen. **Behoben:** „belegt“ wird wie „ausgeschaltet“ vor der Signatur geprüft, die verwaiste Aufzeichnung bekommt ihre Endzeile (`ticket_expired`), Test `TestHostShellBusyKeepsTheSignature`. **Bleibt:** Ratenlimit und Protokollprüfung nach der Signatur (umgekehrt könnte die Control Plane das Limit ohne menschliche Signatur aufbrauchen); eine Sammelfreigabe über mehr als 10 Zellen scheitert ab der elften. Betrieb, keine Sicherheitslücke. | teilweise behoben (nexusd) |
| ST-19 | 1 | **„Letzter Administrator“ ist Zählen-dann-Schreiben ohne Sperre** (`OperatorTeamController::assign`): zwei gleichzeitige Herabstufungen können null Administratoren hinterlassen. Rollen-Eskalation sonst geprüft: nur volle Administratoren verwalten Rollen, `assertHeld` für Anlegen, Ändern, Zuweisen, eigene Rolle ohne Zeile = keine Fähigkeiten. **Kein Eskalationsweg gefunden.** | offen |
| ST-20 | 1 | **Webhook-Signierschlüssel im Klartext in der Datenbank** (`Entity/Webhook::$secret`, zum Signieren nötig, aber nicht mit `Secrets` verschlüsselt wie die übrigen Geheimnisse). | offen |
| ST-21 | 1 | **TCP-/HTTP-Monitore als Abtaster:** Kunden können beliebige öffentliche Adressen und Ports prüfen lassen; private Ziele sind gesperrt. Missbrauch belastet den Ruf der IP. Grenzen (Anzahl, Intervall) aus dem Serviceplan. | Entscheidung Betreiber (R-21) |
| ST-22 | 3 | **Test-VM: Dev-Stack öffentlich über den Tunnel** (`panel.pipercode.dev` → Vite-Dev-Server, Symfony `dev`). `AppSecretGuard` greift nur in `prod`; mit dem Standardwert aus `.env` wären Reauth-Token und die Verschlüsselung der Geheimnisse nachrechenbar. Mit Wegwerfdaten **Niedrig**, mit echten Daten **Hoch** (wie B-25). | Betrieb: Umstieg auf Produktion (R-22) |
| ST-23 | 1 | **Auftrags- und Bereitstellungsprotokolle ohne `x-content`** (`getJobLog`, `getDeployment`, Automations-Läufe): Betreiber ohne Freigabe lesen Skript- und Build-Ausgaben (geschwärzt, aber Kundeninhalt). Teil der Entscheidung zu ST-03. | Entscheidung Betreiber (R-03) |
| ST-24 | 1 | **Reauth-Token** (`X-Nexus-Reauth`): 5 Minuten, beliebig oft, an Person und Sitzung gebunden, nicht an die Operation; die Oberfläche schickt es mit jeder Anfrage mit. Bewusst so (eine Bestätigung für 5 Minuten). Wer Sitzung und Token abgreift (XSS, siehe ST-13), hat 5 Minuten alle `x-reauth`-Operationen. | Entscheidung Betreiber (R-24) |

### Ohne Befund

#### ST-01 · Mandantentrennung und Fähigkeits-Tor (Testplan 2.2, höchste Priorität)

Neuer Test `tests/Security/TenantIsolationContractTest.php`, erzeugt aus `contracts/openapi.yaml`, damit jede neue Operation am Tag ihres Eintrags geprüft ist:

1. **Fremde Kennung im Pfad:** Kunde B ruft jede Operation mit Pfadparameter mit den Kennungen von Kunde A auf (Body nach Schema erzeugt, mit `confirm: true`, frischer Reauth). Verlangt: dieselbe Antwort wie für eine **nicht existierende** Kennung (Status und Fehlercode), nie Erfolg. **299 Operationen** mit echten fremden Zeilen (über 40 Arten von Kennungen: Kunde, Abo, Projekt, Umgebung, Dienst, Domain, Cron, SSH, Sicherung, Mail-Domain, Postfach, Alias, App-Passwort, DNS-Zone/-Eintrag/-Sicherung, Webhook, Auftrag, Zertifikat, Automation/Lauf/Freigabe, Monitor, Alarm, Vorfall, KI-Schlüssel, Befund, Quarantäne, Beweis, Malware-Scan/-Zeitplan/-Datei, Erweiterung, Paket, WAF-Ausnahme, Sitzung, Passkey, …): **0 Abweichungen**, 275 × `404`, 24 × `403` (Fähigkeit fehlt). Gegenprobe: der Eigentümer liest 70 dieser Zeilen mit `200`.
2. **Eigener Elternteil, fremdes Kind** (`/environments/<meins>/cron-jobs/<fremd>`): 58 Operationen, **0 Abweichungen**.
3. **Fremde Kennung im Body** (`serviceId`, `environmentId`, `subscriptionId`, `scopeId` …): 33 Felder, **0 Abweichungen** (flach: viele Operationen prüfen erst die Form; die Auflösung über `service($environment, id)` wurde zusätzlich gelesen).
4. **Rollenmatrix:** jede Operation mit Fähigkeit gegen Support, Techniker, Nur lesen, Inhaber, Editor, Nur-lesen-Mitglied: **1778 Fälle, alle `403 auth.forbidden`** mit der richtigen Fähigkeit.

**Nicht mit echten Zeilen abgedeckt** (nur unbekannte Kennung/Rolle): persönliche Tokens, Support-Freigaben, Impersonation, Massenaktionen (`bulkId`), KI-Zuweisungen, DNS-Vorlagen/-Tunnel, Mail-Quarantäne und alles unter `/system/…` (Betreiberdaten; für Kunden über die Rollenmatrix `403`). Auffällig beim Lesen, aber ohne Folge: `Access::load` prüft die Sichtbarkeit nur für Klassen mit `Scoped`; Kinder ohne `Scoped` (`CronJob`, `MailAlias`, `DnsRecord`, `Deployment` …) werden überall über den geprüften Elternteil geladen. Ein Test im Stil von `ContractTest`, der das für neue Entitäten erzwingt, wäre billig (Empfehlung).

---

## 3. Vorgemerkte Punkte, einzeln

| Punkt | Geprüft | Ergebnis |
|---|---|---|
| **ADR-0017 Nachtrag 1: Sammelfreigabe** (Zustand `batches`, Wiederverwendung, Listenbindung) | `approval.go`, `approval_batch_test.go`, `Approvals::forCells/covers`, `app.js` | **hält.** Liste über die Challenge gebunden (`batch:` + sortiert; einzelne Ziele beginnen nie mit `batch:`, Elemente ohne `,` `:`), je Ziel einmal, Folgeaufrufe verlangen dieselbe gültige Assertion und denselben Zähler, andere Operation/anderer Node/Ablauf abgelehnt, Zustand fail-closed, übersteht Neustart. **ST-07** (auf Zellen begrenzt), **ST-18** (Ratenlimit 10/h gegen Sammelfreigaben > 10) |
| **Nachtrag 1/2: Freigabe als erneute Anmeldung** (Plan ohne Reauth, `SecurityGate`/`ApprovalReauth`, Sitzungsbindung, Impersonation) | `SecurityGate.php`, `ApprovalReauth.php`, alle 9 `x-approval`-Operationen | Anmelde-Passkey-Weg **hält** (Signatur von der Control Plane geprüft, Challenge an Person und Sitzung gebunden, einmalig; Impersonation nie). Plan ohne Reauth ändert bei allen 9 Operationen nichts (`planOrJob`). Umschlag-Weg: **ST-02 (Hoch, behoben)** |
| **Nachtrag 2: `postMessage`-Rückgabe, COOP `unsafe-none`** | `app.js` (`returnTarget`, `handBack`), `useApprovalStep.ts`, `gate.ts` | **hält.** Ziel nur eine Herkunft aus `--login-origin` (von nexusd, nie aus dem Link, nie `*`); die Oberfläche nimmt nur Herkunft = `approvalOrigin` (Server-Konfiguration), nur vom selbst geöffneten Fenster, nur die genaue Form, Nonce/Ablauf aus der eigenen Challenge. Ohne COOP `same-origin` kann ein fremder Öffner das Fenster nur umleiten, nicht lesen; Framing bleibt verboten; ohne Ticket zeigt die Seite nichts. Rest: der Umschlag ist kein Geheimnis |
| **Nachtrag 2: Seite für Sammelfreigaben** (`parseFragment`) | `app.js` | **hält.** Doppelte/fehlende Parameter, `target` + `targets` zugleich, `target=batch:…`, > 64 Ziele, Duplikate, verbotene Zeichen abgelehnt; sortiert wie nexusd (`vector_test.go`/`app.test.mjs` mit gleichem Vektor) |
| **Nachtrag 3: Zugangsticket** (`access.go`, `ApprovalTicket`, `registrationLink`, Fehlversuch-Grenze, Befehlsausgabe) | siehe ST-06 | Prüfung **hält**; **ST-06 (Mittel, behoben)**. Ticket nur nach der Rechteprüfung der Operation (`Approvals::resolve` lädt das Ziel mit der Fähigkeit) bzw. `system.purge` + Reauth (Registrierung). Bekannt: die Challenge (und damit ein Ticket) braucht keine frische Bestätigung; wer die Sitzung hat, kann die Seite öffnen, signieren kann er nicht |
| **Nachtrag 4: Löschrichtlinie** | `DeletionPolicy.php`, `SecurityGate::deletionPolicy` | **hält** nach ST-02 (Methode stammt aus einem geprüften Nachweis). Grund wird vor der Ausführung auditiert. Gilt für 17 Operationen und nur für Betreiber; die zweite Signatur ist nicht abschaltbar |
| **ADR-0021 `content.access`** (Umgehung, Eskalation, letzter Administrator, Kundenprotokoll) | `ContentAccess.php`, 33 `x-content`-Operationen (jetzt 43), `OperatorTeamController`, `OperatorRoles`, `Grants` | **ST-03 (Hoch, Kern behoben)**, **ST-04 (Mittel, behoben)**, **ST-19**, **ST-23**. Keine Eskalation über Rollen gefunden. `ContentAccess` ohne auflösbare Ressource lässt durch (gewollt für Listen); geprüft: alle 43 gekennzeichneten Operationen außer `listSystemHelpRequests`, `listMalwareQuarantine` (zeigt Betreibern keine Pfade) und `getSecurityIp` lösen auf. Impersonation ist der dritte, sichtbare Weg zu Inhalten und unverändert (Mitgliederverwaltung dort verboten) |
| **ADR-0021 Anhang `system.purge`** (Bindung `purge` ≠ `purge_now`, Kundensicht `purge_reason`, Mail extern ohne Signatur) | `api.go` (`WithGraceWaived` nur in der Api-Schicht nach der Signatur), `approval.Challenge` (Operation im Hash), `PurgeNow.php` | Bindung **hält** (Test „another operation is refused“). `purge_reason` steht auf der Kundenliste. Externer Mail-Server ohne Signatur: gewollt, war aber mit ST-02 ganz ohne Hürde; jetzt Reauth + Grund + getippter Name |
| **ADR-0023 Gateway-Schlüssel gruppenlesbar** | `sshgateway.go`, `sshforward.sh`, `ssh.go`, `egress.go` | **ST-15 (Mittel, offen, Entscheidung)**, **ST-10 (behoben)** |
| **ADR-0024 Datenbank-Fernzugriff** | `ops/ports.go`, `ops/dbaccess.go`, `PortForwards`, Zugangsschalter | **hält im Code:** Rolle `db` nur mit Projektzelle, Pflicht-Quellliste (IPv4), erlaubtem Zellen-Port, nicht reserviertem Host-Port; Schalter des Betreibers gewinnt; Kunde kann die Schalter nicht setzen (`subscription.limits`). DNAT, TLS-Erzwingung, Schließen beim Zurücknehmen: **ungemessen** (T-32). Restrisiken des ADR unverändert (kein Anmeldelimit am Port, selbst signiertes Zertifikat, `require_secure_transport` bricht lokale Clients): Risikoliste R-17 |
| **ADR-0025 Cloudflare-Token** | `CloudflareDns::call`, `DnsProvider`, `IngressController`, Auftrags-Nutzlasten | **hält:** write-only, verschlüsselt (`Secrets`), nur als `auth_bearer`, feste Basis-URL, keine Weiterleitungen, jede Ausnahme wird zu einem Code ohne Antworttext, `#[\SensitiveParameter]`, im API nur `apiTokenSet` und 8 Zeichen Präfix, nicht in Auftrags-Nutzlasten. Rest: Schlüssel der Verschlüsselung aus `APP_SECRET` (B-17 offen); Umfang des Tokens bestimmt der Betreiber; mit „Tunnel: Edit“ kann ein Dieb des Tokens den Tunnel umlenken (B-12): R-18 |
| **ADR-0026 `p-ai`** | `incus/ai.go`, `ops/ai.go` | **hält im Code:** Prüfsumme je Version fest im Quelltext vor dem Entpacken, kein Installationsskript, Egress `strict` leer, Fenster nur während eines Pulls (IP-Regeln, danach zu, auch im Fehlerfall), Zugang nur von `p-panel` und benannten Zellen, Modellnamen und Zellnamen typisiert. Rest: alle Anfragen aller Kunden an die lokale KI laufen durch einen Prozess, der Modelle aus dem Internet parst; im Pull-Fenster ist der gemeinsame R2-Speicher erreichbar: R-19. Auf dem Host **ungemessen** |
| **ADR-0027 System-Terminal** | siehe ST-16 | Mechanik **hält im Code**; **ST-16 (Mittel, Entscheidung)**, **ST-18** |
| **Webmail-Loopback ohne Anmeldung** | `mailconf.go`, `mailwebconf.go` | **ST-05 (Hoch, behoben im Code)**, **ST-14 (Mittel, offen)** |
| **`isOperator()`-Reste** | alle 31 Stellen | **kein Befund:** übrig sind Identität und Sichtfeld wie im Anhang des ADR-0021 beschrieben; das Recht der Operation steht jeweils in `x-capability`. Zu wissen: `AccessGate` und `SecuritySettings` nehmen **jeden** Betreiber von den Kundenschaltern (SSH, Dateien, Terminal aus) und der IP-Liste des Kunden aus, auch Support; mit ST-03 hängt der Inhalt jetzt an der Freigabe |
| **Ratenbegrenzung hinter dem Tunnel / XFF** | `framework.yaml`, `Authentication::limit`, `approvepage.clientKey`, `edgewaf.go`, `deploy/Caddyfile` | **ST-12 (Mittel, offen, Host-Test)**, **ST-06 (behoben)** |

---

## 4. Weitere Prüfungen ohne Befund

- **nexusd Signatur/Wiederholung** (Stufe B): `X-Nexus-Node`, Zeitstempel nicht vor dem Start, `requestId`-Speicher: unverändert, Tests grün. Keine neue Shell-Stelle (`nosh` grün; dritte Ausnahme `pty_linux.go` festgenagelt).
- **Entpacken (Zip-Slip):** Mitgliederliste vor dem Entpacken geprüft (keine absoluten Pfade, kein `..`, keine Links/Gerätedateien, Anzahl- und Größengrenzen), Entpacken als Projektbenutzer in der Zelle. Rest wie B-23 (nicht atomar, bleibt in der Zelle).
- **restic-Wiederherstellung:** Staging `0700` root, `WalkDir` folgt keinen Links, Dateien mit `O_NOFOLLOW`, Links werden als Links übertragen, Gerätedateien übersprungen, vorher geschützter Schnappschuss. Kein Weg vom Sicherungsinhalt zu Host-Dateien gefunden (Host-Test T-33 empfohlen: Sicherung mit Link auf `/etc/shadow`).
- **Store-Eingaben → Umgebung:** Namen nach Muster, `PATH`/`LD_*`/`NEXUS_*` und reservierte abgelehnt, Werte ohne NUL, Skript per SHA-256 gebunden, Pfad/Benutzer/Argumente nie vom Aufrufer.
- **Geheimnisse write-only:** Stichprobe über alle Antworten mit `token|password|secret|credentials`: nur Einmal-Ausgaben beim Anlegen/Erneuern; Auftrags-Nutzlasten tragen keine Klartext-Geheimnisse (verschlüsselte `secrets`, `scrubPayload` für getippte Werte). Ausnahme ST-20.
- **KI-Assistent:** Kontext (`serviceId`, `jobId`, `subscriptionId`) über `Access::load` bzw. Sichtprüfung; `x-content` gilt auch dort.
- **XSS:** kein `v-html`; ein `innerHTML` (eingebaute Doku, HTML in Markdown wird vorher escapt). Standardseiten mit eigener CSP. Nicht im Browser geprüft.
- **CSV-Formeln:** Server (Malware-Bericht) und UI entschärfen; ST-17.

---

## 5. Entscheidungen für den Menschen (Rangfolge)

1. **Rolle Support und Kundeninhalt (ST-03 Rest, ST-23).** Nach der Korrektur braucht Support für SSH, Cron, Postfach-Zugänge und Mitglieder die Freigabe des Kunden. Wer ausrollen darf, kann weiter Code in der Zelle ausführen. Optionen: (a) so lassen und in Vertrag/Datenschutzhinweis sagen „Betriebspersonal kann technisch zugreifen, jeder direkte Zugriff ist protokolliert“ (**Empfehlung** für den Start), (b) eingebaute Rolle Support ohne `service.manage`/`service.deploy`/`extension.manage` für fremde Kunden, (c) auch Ausrollen an `x-content` binden.
2. **Mail erst nach Abnahme von ST-05 auf dem Host freigeben**, und Webmail-Master-Geheimnis (ST-14): mit dem Restrisiko starten (Roundcube aktuell halten) oder Webmail aus lassen, bis die Anmeldung je Postfach gebaut ist. **Empfehlung:** Mail ohne Webmail starten.
3. **Komfort „eine Abfrage“ auf der Freigabeseite (ST-02):** jetzt eine zusätzliche Bestätigung, wenn die letzte älter als 5 Minuten ist. Zurückholen nur über eine nexusd-Operation, die den Umschlag prüft, ohne ihn zu verbrauchen. **Empfehlung:** so lassen.
4. **System-Terminal (ST-16):** Schalter dauerhaft an, nur im Notfall an, oder gar nicht. **Empfehlung:** nur im Notfall; im Alltag SSH auf dem Host.
5. **SSH-Gateway (ST-15):** mit dem gruppenlesbaren Schlüssel und der einen Grenze `ForceCommand` starten (nft auf Port 22 begrenzen, nach Host-Test) oder vor fremden Kunden auf `sshpiperd` umbauen. **Empfehlung:** starten mit nft-Begrenzung, Umbau vor dem ersten nicht vertrauten Kunden mit Shell.
6. Weiter offen aus Prüfpunkt 1 (unverändert): Abnahme T-01 … T-29 auf der VM, B-17 (eigener Schlüssel für Geheimnisse, eigener Benutzer), B-18 (globaler Lock), B-20 (Absichtseintrag), TCP-Listener von nexusd, Image-Fingerabdruck.

Alle weiteren Punkte mit „Entscheidung Betreiber“ stehen in der [Risikoliste](../risikoliste.md).

---

## 6. Tests

| Lauf | Ergebnis |
|---|---|
| `make -C components/nexusd test` (vet, alle Go-Tests, Freigabeseite mit `node --test`) | grün |
| PHPUnit gezielt: `TenantIsolationContractTest`, `ContentAccessIndirectTest`, `ApprovalReauthTest`, `DeletionPolicyTest`, `ApprovalChallengeTest`, `ApprovalTicketTest`, `PurgeNowTest`, `SupportAccessTest`, `OperatorRolesTest`, `OperatorCapabilityChecksTest`, `ImpersonationTest`, `AuthAndAccessTest`, `SubscriptionAuthzTest`, `EnvironmentAccessAuthzTest`, `MailAuthzTest`, `ContractTest`, `UrlGuardRangesTest`, `NotificationDeliveryTest`, `PublicAddressTest` | grün |
| PHPUnit vollständig mit Symfony 8.1.12/13 und allen Korrekturen (1069 Tests, 59 min) | 1067 grün; `DeployFilesTest::testPinsMatchTheLockFiles` rot wegen der neuen `composer.lock` (Pins aufgefrischt, danach grün); `PhpTest::testPlanLocksBlockCustomersButNotOperators` rot: `updateServicePhp` lehnt das Feld `reason` ab, das die Testbasis Betreibern seit der Löschrichtlinie mitgibt. Hängt nicht an den Änderungen dieses Prüfpunkts (weder Test noch Controller berührt), auf `main` nicht gegengeprüft; **offen für das Team** |
| Vitest `monitoring.test.ts` | grün |
| `composer audit`, `npm audit --omit=dev`, `govulncheck` (nexusd) | sauber nach ST-11 |

Nebenbei repariert: `ImpersonationTest::testTheDenyListCovers…` schlug auf `main` fehl (neue lesende Operation `getDeletionPolicy` fehlte in der Ausnahmeliste); `hostshell.TestPeerCheckRefusalStartsNothing` war wackelig (Wettlauf zwischen Auflegen und erstem Rahmen).

### Neue Abnahmetests für die VM (Wegwerfdaten)

| Nr. | Befund | Durchführung | Soll |
|---|---|---|---|
| T-30 | ST-05 | Zwei Mail-Domains zweier Kunden. Als `a@kunde-a` an 587 anmelden: `MAIL FROM:<x@kunde-b>`; danach `MAIL FROM:<a@kunde-a>` mit Kopf `From: x@kunde-b`; im Webmail eine Identität mit fremder Adresse anlegen | erstes: `553 … not owned by user`; zweites: zugestellt **ohne** DKIM von `kunde-b`; drittes: Adresse nicht änderbar. Normale Post, Alias-Absender derselben Domain, Weiterleitung und Abwesenheitsnotiz funktionieren |
| T-31 | ST-12 | Über den Tunnel und direkt anmelden; `GET /me/sessions`, Audit, WAF-Ereignis ansehen; mit gefälschtem `X-Forwarded-For`/`CF-Connecting-IP` wiederholen | überall die echte Client-Adresse; gefälschte Köpfe ohne Wirkung; 6 Fehlversuche von Adresse A sperren Adresse B nicht |
| T-32 | ADR-0024 | Fernzugriff einschalten (Quelle = eigene Adresse); von anderer Adresse, ohne TLS, von einer anderen Zelle verbinden; Schalter des Abos ausschalten | nur die Quelle, nur mit TLS; nach dem Ausschalten sofort zu |
| T-33 | restic | In der Zelle `ln -s /etc/shadow /srv/project/x`; sichern; wiederherstellen (`in_place` und `files`) | in der Zelle wieder ein Link; nie der Inhalt einer Host-Datei |
| T-34 | ST-06 | 200 `POST /approve/info` mit Müll in einer Minute, dann eine echte Freigabe aus dem Panel | Freigabe funktioniert |
| T-35 | ST-10/ST-15 | Als SSH-Kunde mit Shell: `~?`, `~C` in der Sitzung; in der eigenen Zelle als root den sshd mit `AllowTcpForwarding yes` ersetzen und Weiterleitung versuchen; aus `p-ssh` (als root, zum Test) `nc` auf Port 80 einer fremden Zelle | keine Escape-Wirkung, keine Weiterleitung; nach nft-Begrenzung nur Port 22 erreichbar |

---

## 7. Empfehlung zum Prüfpunkt

**Die Control Plane ist in der Mandantentrennung auf API-Ebene sauber** (ST-01: kein einziger Treffer über 299 Operationen). Die drei hohen Befunde lagen an den Rändern neuer Komfort- und Betriebsfunktionen: Freigabe als Anmeldung (ST-02), Betreiberrollen (ST-03), Mail-Zelle (ST-05). Alle drei sind im Code behoben und getestet; ST-05 und fünf weitere Korrekturen wirken erst mit einem neuen nexusd.

**Für echte Kundendaten weiterhin nicht freigeben**, bis (1) das neue nexusd eingespielt ist, (2) die VM-Abnahme aus Prüfpunkt 1 und T-30 … T-35 gelaufen sind, (3) der Betreiber die Entscheidungen 1–5 getroffen hat und (4) das Panel als Produktionsinstallation läuft (ST-22). Die Freigabe erteilt ein Mensch.
