# ADR-0031: Private Git-Repositories für Kunden-Services (Deploy-Key je Service, Zugangsdaten in URLs verboten)

| | |
|---|---|
| Status | **angenommen (2026-12-13)**, Entscheidung des Betreibers. Umgesetzt mit Mock-Tests (nexusd, Control Plane, Oberfläche); **auf echtem Host (Debian, Incus 6.0.4) ungetestet**, Messliste siehe Abschnitt 9. |
| Datum | 2026-12-13 |
| Konfidenz | `[Wahrscheinlich]` für Schlüsselmodell, Host-Pinning und Verbot der URL-Zugangsdaten; `[Geraten]` für den lokalen Fetch-Image-Bau auf Debians Incus 6.0.4 und das Verhalten von GitHub mit dem hybriden Schlüsselaustausch |
| Baut auf | [ADR-0030](adr-0030-compose-stacks-aus-git.md) (Deploy-Key auf dem Server, gepinnter Host-Key, Fetch in Wegwerf-Instanz), [ADR-0011](adr-0011-environments-security-contracts.md) (Zellen sehen sich nicht), [ADR-0017](adr-0017-pruefpunkt-1-entscheidungen.md) |
| Schließt | Offene Entscheidung 5 des [Prüfberichts Prüfpunkt 1](../security/reviews/2026-11-pruefpunkt-1.md) („Zugangsdaten in `source.git`“) |
| Verträge | [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md) (`git.key.*`, `git.check`, `source.private`), [contracts/openapi.yaml](../../contracts/openapi.yaml), [contracts/error-states.md](../../contracts/error-states.md) |

## Entscheidung

Kunden dürfen „App aus Git“ und die Git-Quelle einer Website aus einem **privaten GitHub-Repository** bereitstellen, gelesen mit einem **serverseitig erzeugten, nur lesenden Deploy-Key je Service**. Das gilt **nur, wenn der Betreiber es erlaubt**. **Zugangsdaten in einer Git-URL (`https://user:token@…`) sind ab jetzt überall verboten.**

1. **Nur GitHub**, nur `ssh://git@github.com/<owner>/<repo>.git`; die Formen `git@github.com:owner/repo.git` und `https://github.com/owner/repo` werden beim Speichern dazu normalisiert. Host-Key von github.com **fest hinterlegt** (`SHA256:+DiY3wvvV6TuJJhbpZisF/zLDA0zPMSvHdkr4UvCOqU`), kein Trust-on-first-use, `StrictHostKeyChecking=yes`. Andere Hosts: `422 git.private_host_unsupported`.
2. **Zwei Schalter, beide nötig:**
   - Einstellung des Betreibers **„Private Git-Repos erlauben“** (`security.privateGit.enabled`, Standard **aus**). Aus gilt für **alle**, auch für Betreiber.
   - Zugangsschalter **`privateGit`** je Tarif und Abonnement (`Access::OFF_BY_DEFAULT`). Betreiber bestehen den Schalter, nicht die Einstellung.
   Beim Bereitstellen werden beide erneut geprüft (kein Betreiber-Vorbeigehen in Jobs).
3. **Ein Schlüssel je Service**, Ed25519, in Go auf dem Node erzeugt. Der private Teil liegt nur unter `<state>/gitkeys/<zelle>/<service>/deploy_key` (`0600`), verlässt den Node nie, erscheint in keiner Antwort, keinem Protokoll und keinem Ereignis, und wird mit dem Service gelöscht. API: Schlüssel anzeigen (nur öffentlicher Teil, Fingerabdruck), erneuern, löschen, Verbindung prüfen.
4. **Der Abruf läuft außerhalb der Kundenzelle** in einer Wegwerf-Instanz mit eigenem Netz, Ausgang nur `github.com:22` und DNS nur dafür. Der Schlüssel kommt mit `0400` in diese Instanz und stirbt mit ihr. In die Zelle gelangt **nur der Baum** (`git archive`, ohne `.git`), als Archiv per Datei-API und entpackt als Projektbenutzer. Öffentliche Repositories laufen unverändert in der Zelle.
5. **Kein OCI.** Der produktive Host ist Debian mit Incus 6.0.4 **ohne OCI-Unterstützung**; die Fetch-Instanz ist ein **normaler System-Container** aus einem lokal gebauten Image (Debian-Basis, `git`, `openssh-client`, `ca-certificates`). nexusd baut es einmal beim ersten Bedarf in einer Wegwerf-Instanz, deren Ausgang nur die Debian-Spiegel (`deb.debian.org`, `security.debian.org`) erlaubt, veröffentlicht es und bindet es per Fingerabdruck (`incus-images.json`, Schlüssel `gitfetch`).
6. **Zugangsdaten in URLs:** abgelehnt beim Anlegen und Ändern (`422 git.url_credentials`), in nexusd (`args.invalid`), und **nie im Klartext ausgegeben** (Dienst-Ansicht, Protokolle, Fehlertexte zeigen `https://***@…`).

## Bedrohungsmodell

| Bedrohung | Maßnahme |
|---|---|
| Ein Schlüssel öffnet mehr als nötig | Deploy-Key gilt bei GitHub für genau **ein** Repository und ist **nur lesend**; je Service ein eigener Schlüssel, nie geteilt zwischen Services oder Kunden. Die Anleitung sagt ausdrücklich: „Allow write access“ **nicht** ankreuzen. |
| Kunde oder Code der Zelle liest den Schlüssel | Der Schlüssel betritt die Zelle nie. Der Abruf läuft in einer anderen Instanz; die Zelle bekommt nur Dateien. Ein bösartiges Repository kann den Schlüssel nicht erreichen, weil dort kein Repository-Code ausgeführt wird (`core.hooksPath` leer, keine Submodule, kein LFS, nur `git archive`). |
| Schlüssel bleibt liegen | Privater Teil nur auf dem Node, `0600`, wird mit dem Service gelöscht; in der Fetch-Instanz `0400`, zerstört mit der Instanz auf jedem Ausgang (auch Fehler, Abbruch, Zeitlimit). |
| Man-in-the-Middle auf dem Weg zu GitHub | Gepinnter Host-Key, kein TOFU, Abweichung bricht ab (`git.host_key_mismatch`, Ereignis `security`). |
| Fetch-Instanz als Sprungbrett | Eigenes Netz ohne NAT, Ausgang nur `github.com:22`, DNS antwortet nur für diesen Namen, unprivilegiert, isolierte idmap, 1 CPU, 1 GB, Größen- und Zeitlimit. |
| Gestohlene Zugangsdaten in URLs | Verboten (siehe unten); Deploy-Keys statt Tokens. |
| Offenlegung über Fehlertexte | Ausgaben von git/ssh werden bereinigt; Meldungen enthalten nie Schlüsselmaterial. |

**Warum nicht Personal Access Token oder GitHub App?** Ein PAT gilt für ein Konto und viele Repositories, steht meist im Klartext in der URL oder im Speicher des Web-Prozesses und ist bei Abfluss ein Vollzugriff auf alles, was der Kunde besitzt. Eine GitHub App braucht eine Installation des Betreibers bei jedem Kunden-Konto, ein App-Geheimnis in der Control Plane (Kompromittierung = alle Kunden-Repositories) und kurzlebige Tokens, die wieder in URLs landen. Ein Deploy-Key ist das kleinste Recht, das GitHub kennt, und das Geheimnis liegt dort, wo es gebraucht wird.

**Warum außerhalb der Zelle?** In der Zelle läuft Kundencode (auch Build-Skripte des Repositories). Läge der Schlüssel dort, wäre er für den Kunden lesbar und damit weitergebbar; ein Deploy-Key ist zwar nur lesend, aber sein Besitz wäre dauerhaft, nicht an das Deployment gebunden.

**Warum Ed25519?** GitHub kennt keine Post-Quanten-Signaturschlüssel für Deploy-Keys. Ed25519 ist der kleinste, am breitesten unterstützte Typ. Wo PQ möglich ist, gilt es: der **Schlüsselaustausch** der Verbindung ist hybrid (`mlkem768x25519-sha256` zuerst, `curve25519-sha256` als Rückfall); ob GitHub ihn anbietet, misst Abschnitt 9.

## Verbot von Zugangsdaten in URLs und Übergang

- Neu: `source.url` darf keine Zugangsdaten tragen (Passwort, `user:token@`, anderer Benutzer als `git@` bei ssh). Control Plane: `422 git.url_credentials`. nexusd lehnt dieselben URLs ab.
- **Bestehende Services** mit Zugangsdaten in der gespeicherten URL: **weitere Bereitstellungen werden verweigert** (`service.git_url_credentials`, Zustand `deployment.git_url_credentials`) mit klarer Anweisung („URL ohne Zugangsdaten setzen, für private Repositories den Deploy-Key nutzen“). Die URL wird **nicht stillschweigend gekürzt**: der Kunde soll wissen, dass das Token kompromittiert gelten und bei GitHub widerrufen werden sollte.
- Die gespeicherte URL erscheint in API-Antworten und Protokollen nur mit `***@`. Der Wert in der Datenbank bleibt, bis der Kunde ihn ändert (kein Datenverlust, kein stilles Verhalten).
- Laufende Services bleiben unberührt; nur die **nächste** Bereitstellung wird gestoppt.

## Folgen und Abweichungen

- Die erste Bereitstellung eines neuen privaten Services scheitert mit `git.auth_failed`, bis der Kunde den öffentlichen Schlüssel bei GitHub eingetragen hat (der Schlüssel entsteht beim ersten Anzeigen oder Bereitstellen). Die Oberfläche zeigt die Karte mit Schlüssel und Anleitung direkt nach dem Anlegen.
- `git.key.rotate` ersetzt den Schlüssel **sofort** (kein Zwei-Phasen-Wechsel wie bei Stacks); bis zum Eintragen des neuen scheitern Abrufe.
- Löschen des Schlüssels beendet den privaten Modus (`source.private` fällt weg, Neu-Bereitstellung nötig). Der Eintrag bei GitHub muss dort entfernt werden.
- Bau aus Dockerfile (`build.run`) ist im Incus-Backend noch nicht umgesetzt; `source.private` wird durchgereicht, mehr nicht.
- Sechste geprüfte Ausnahme in der `nosh`-Regel N4: das feste Abrufskript (`internal/gitfetch`) hat einen Shebang; der Eintrittspunkt ist das Skript selbst, nexusd startet keine Shell.

## 9. Messungen auf dem echten Host (Debian, Incus 6.0.4)

1. System-Container aus dem lokal gebauten Image startet mit `security.idmap.isolated`, ohne die `raw.lxc`-Reduktion der OCI-Dienste (sie würde systemd stoppen).
2. DHCP und dnsmasq auf der Build-Brücke für einen Nicht-OCI-Container.
3. nft-Ausgang nur zu `github.com:22` plus DNS nur für diesen Namen; Verhalten bei wechselnden GitHub-Adressen.
4. Image-Bau mit Ausgang nur zu den Debian-Spiegeln (CDN-Adressen zwischen der Auflösung auf dem Host und im Container können abweichen).
5. `POST /1.0/images` mit `source.type=instance` und das Pinnen.
6. Größen- und Zeitlimits, Entpacken als Projektbenutzer.
7. Verhalten bei falschem Host-Key (Abbruch, Ereignis).
8. Nimmt GitHub den Ed25519-Schlüssel mit `mlkem768x25519-sha256` an, oder fällt die Verbindung auf `curve25519-sha256` zurück?
9. Der Host-Key-Fingerabdruck gegen die GitHub-Dokumentation, außerhalb des Kanals bestätigt.
