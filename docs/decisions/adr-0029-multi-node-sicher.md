# ADR-0029: Mehrknotenbetrieb sicher fertigstellen (mTLS 1.3 nur hybrid, kein WireGuard, Beitritt mit zweiter Signatur)

| | |
|---|---|
| Status | **angenommen (2026-12-06)**. Alle Empfehlungen O-1 bis O-12 wurden vom Betreiber übernommen (Abschnitt „Entscheidungen des Betreibers“). Umsetzung phasenweise: Phase 0 bis 4 umgesetzt (Phase 2 bis 4 hinter `NEXUS_MULTI_NODE_ENABLED` bis zur Abnahme; die Anfrageprüfung P7 kommt aus dem Sicherheitspaket); Stand im Abschnitt „Stand der Umsetzung“ |
| Datum | 2026-12-06 |
| Konfidenz | `[Wahrscheinlich]` für Transport, Vertrauensmodell und Beitrittsablauf; `[Geraten]` für die PQC-Authentisierung (Phase 4), den Weg `p-panel` → Relay und den Umzug über das Relay (jeweils als Messung oder Prüfung im Plan) |
| Baut auf | [ADR-0002](adr-0002-cell-per-project.md) (Zelle pro Projekt), [ADR-0003](adr-0003-agent-not-ssh.md) (typisierter Agent, kein SSH), [ADR-0014](adr-0014-hosting-stack-dev-host.md) (Plattformzellen, Zertifikate je Node), [ADR-0017](adr-0017-pruefpunkt-1-entscheidungen.md) (zweite Signatur, Genehmiger je Node), [ADR-0022](adr-0022-control-plane-production.md) (`p-panel`), [ADR-0028](adr-0028-container-workloads.md) (BC-04: Freigabeliste je Node) |
| Ersetzt | den Abschnitt „Node verbinden und mehrere nexusd“ in [contracts/nexusd-ops.md](../../contracts/nexusd-ops.md) (WireGuard, `POST /nodes/register`), sobald Phase 0 umgesetzt ist |
| Anlass | Prüfbericht [2026-12-haertung-pqc-minimierung.md](../security/reviews/2026-12-haertung-pqc-minimierung.md): HP-03, HP-08, HP-23, K-05, P4, P5, P7; [Usability-Review 2026-12](../qualitaet/usability-review-2026-12.md), Befund 2 |

Begriffe: **Hauptserver** = der Node, auf dem die Control Plane (`p-panel`) läuft. **Worker** = jeder weitere Node. **Relay** = `nexus-relay` auf dem Hauptserver.

## Kontext

Betreiberentscheidung vom 2026-12-06: Der Mehrknotenbetrieb wird **jetzt** fertig gebaut, so sicher wie möglich, mit PQC überall dort, wo beide Enden unsere sind. Produktrichtung: wenige Funktionen, alles Nötige. Das weicht von der Empfehlung E-4 des Prüfberichts („abschalten“) ab; dessen technische Vorgaben (P5) gelten weiter.

Ist-Stand (gelesen am Stand `eed5928`):

| Baustein | Ist | Problem |
|---|---|---|
| `nexusd join` (`components/nexusd/internal/node/join.go`) | Worker ruft `POST /api/v1/nodes/register` am öffentlichen Panel, sendet Einmal-Token, Ed25519- und WireGuard-Schlüssel; trägt den Schlüssel der Control Plane aus der Antwort in `trusted-keys.pem` ein | Vertrauen entsteht allein über das öffentliche TLS des Panels (heute ohne Hybrid, HP-01; im Tunnelbetrieb endet TLS beim Anbieter, HP-02). Ein öffentlicher Endpunkt ohne Anmeldung |
| `NodeRegistration.php` | verbraucht das Token atomar, legt den Node mit `joining` an, vergibt `10.77.0.N` | Kein Mensch bestätigt den Node. Wer das Token hat, registriert seinen eigenen Server |
| WireGuard | `wireguard.json` wird abgelegt, **niemand richtet es ein**; kein PSK | nicht quantensicher; Vorgabe `NEXUS_WG_NETWORK=10.77.0` (`config/services.yaml:28`) ist das Netz der Zellenbrücke `nexusbr0` (`host-setup.sh:33`): der erste Worker bekäme `10.77.0.2`, die Adresse von `p-edge` |
| Control Plane → Worker | `http://<WG-Adresse>:7701`, Klartext (K-05); Anfragen signiert (Ed25519, Zeitstempel, Wiederholungsschutz, Node-Bindung optional) | Geheimnisse im Body gingen im Klartext über fremde Netze |
| `nexus-relay` | verbindet Browser-Ströme (Terminal, Dateien) mit nexusd; nimmt als Ziel `http://<private IP>:<Port>` oder den Socket | Klartext, Ziel wird von der Control Plane frei genannt |
| Zweite Signatur (ADR-0017) | Genehmiger-Passkeys je Node, von nexusd selbst geprüft | wird beim Beitritt nicht verwendet |
| `scripts/install.sh` | kein Beitrittsmodus | die Oberfläche zeigt einen Weg, der ins Leere führt (Usability-Befund 2) |
| Schlüssel-Parser | vier Stück mit unterschiedlicher Strenge (HP-23) | ein fünfter käme hinzu |

Bausteine laut Prüfbericht (dort **[gemessen]**): Go 1.27.4 mit `X25519MLKEM768` in `crypto/tls` (ab 1.24) und `crypto/mldsa`; OpenSSL 3.5.9 mit denselben Verfahren; WireGuard ohne PQC, `rosenpass` nicht in Debian 13. nexusd hat keine fremden Abhängigkeiten; das bleibt so.

## Bedrohungsmodell

Schutzgüter: Kundendaten in den Zellen, Geheimnisse im Body der Operationen (Passwörter, Tokens, Schlüssel), die Befehlsgewalt über Hosts, die Trennung der Mandanten.

| Nr. | Angreifer / Ereignis | Was er kann | Gegenmaßnahme in diesem Entwurf | Rest |
|---|---|---|---|---|
| T1 | **Gestohlenes Beitrittstoken** (Zwischenablage, Shell-Verlauf, Ticket-System) | heute: eigenen Server als Node registrieren | Die Control Plane wählt die **vom Betreiber eingetragene Adresse** an, nicht umgekehrt; das Token beweist nur, dass der Server unter dieser Adresse die Beitrittsdatei hat. Einmalig, 15 Minuten, an Node-Kennung und Adresse gebunden. Danach **zweite Signatur** mit Vergleich des Fingerabdrucks | Angreifer müsste zugleich die Adresse des neuen Servers übernehmen **und** der Betreiber einen falschen Fingerabdruck bestätigen |
| T2 | **Fremder Node meldet sich an** (ohne Token) | heute: Endpunkt `nodes/register` ist öffentlich | Der Endpunkt entfällt. Es gibt keinen Weg, auf dem sich ein Server von außen anmeldet | – |
| T3 | **Netzangreifer, mitschneidend** (harvest now, decrypt later) | heute: Klartext lesen | TLS 1.3, Schlüsselaustausch **nur** `X25519MLKEM768`; keine Verbindung ohne PQC-Anteil | AES-128 in TLS 1.3 ist in Go nicht abwählbar (Prüfbericht 4.1: unkritisch) |
| T4 | **Netzangreifer, aktiv** (Mittelsmann, Umleitung, BGP) | Verbindungen fälschen | beidseitige Zertifikate, fest hinterlegte Schlüssel (kein Namens- oder CA-Vertrauen); zusätzlich Signatur jeder Anfrage. Erstkontakt: Token-Nachweis ist an den TLS-Kanal gebunden | Authentisierung bis Phase 4 klassisch (Ed25519). Kein Mitschnitt-Risiko: fälschen müsste man im Augenblick der Verbindung |
| T5 | **Wiederholung** (Replay) einer Anfrage, auch an einen anderen Node | Operation doppelt oder am falschen Ort ausführen | bestehend: Zeitstempel ±Fenster, Wiederholungsspeicher, „nicht vor Start signiert“. **Neu:** Node-Bindung (`X-Nexus-Node`) ist im Worker-Modus Pflicht. TLS 1.3 ohne 0-RTT | – |
| T6 | **Kompromittierter Worker greift die Control Plane an** | – | Der Worker hat **keine Zugangsdaten** und **keinen Kanal** zur Control Plane; er antwortet nur. Antworten sind fremde Eingaben: Größenlimit, strenges Schema, `node_id` kommt aus der Verbindung, nie aus der Antwort | Fehler im Antwort-Parser der Control Plane (Testpaket T-MN-6) |
| T7 | **Kompromittierter Worker greift andere Worker oder Mandanten an** | – | Sternförmig: Worker kennen einander nicht, Port 7701 nimmt nur den Hauptserver an (Firewall **und** hinterlegter Schlüssel). Zellen sind node-lokal; kein gemeinsames Netz zwischen Nodes. Ein Worker bekommt nur Geheimnisse seiner eigenen Zellen | Der Worker sieht alles, was auf ihm liegt (wie jeder Host) |
| T8 | **Kompromittierte Control Plane** (`p-panel`) | alle Operationen ohne zweite Signatur auf allen Nodes (wie heute lokal, ADR-0022) | Kann **keinen Node aufnehmen** und keinen hinterlegten Schlüssel tauschen (zweite Signatur, von nexusd geprüft). Der TLS-Schlüssel liegt beim Relay, nicht in `p-panel`. Image-Freigaben und Genehmiger bleiben je Node bei root | Der Hauptserver ist die Stelle mit dem höchsten Schutzbedarf (Risikoliste, Vorschlag R-50) |
| T9 | **Verlorener oder gestohlener Worker** (Platte, Anbieter) | Schlüssel und Daten dieses Nodes | Sperren ohne Mitwirkung des Workers (`node.revoke`), danach Geheimnisse dieses Nodes tauschen (Liste im Betriebsabschnitt) | ruhende Daten unverschlüsselt (HP-09, eigene Entscheidung E-6) |

Nicht im Umfang: Schutz vor root auf dem jeweiligen Host; Hochverfügbarkeit der Control Plane; Worker hinter NAT ohne eingehenden Port.

## Entscheidung

### 1. Leitlinien

1. **Stern, nicht Netz.** Genau eine Richtung: Hauptserver → Worker. Kein Worker ruft je die Control Plane, kein Worker spricht mit einem anderen.
2. **Ein Transport.** mTLS 1.3 nur hybrid, über das vorhandene Netz. **WireGuard entfällt** (Abschnitt 3).
3. **Vertrauen durch hinterlegte Schlüssel, keine CA** (Abschnitt 4).
4. **Kein Node ohne Menschen.** Aufnahme nur mit zweiter Signatur (ADR-0017) nach Fingerabdruck-Vergleich und grüner Basisprüfung.
5. **Ein Beitrittsweg:** `install.sh --join <Beitrittsdatei>`.
6. **Nichts Neues an Kryptografie von Hand.** Nur Go-Standardbibliothek; ein gemeinsamer Parser (HP-23), eine gemeinsame TLS-Stelle (`internal/tlspolicy`, HP-01/P4).

### 2. Transport: mTLS 1.3, nur hybrid

**Strecke:** Relay (Hauptserver, Go) → nexusd (Worker, Go), TCP-Port **7701** auf der Adresse des Workers. Beide Enden sind unsere und beide sind Go; „nur hybrid“ bricht nichts (Prüfbericht 4.2).

Festlegung für **beide** Seiten, in der gemeinsamen Stelle `internal/tlspolicy` (eingeführt mit der Transporthärtung HP-01/HP-02, `Server(hybridOnly)`/`Client(hybridOnly)`; **kein** paralleles `tlsconf`). Das ADR ergänzt dort zwei Konstruktoren, `ServerMutual` und `ClientPinned`, die auf `Server(true)`/`Client(true)` aufbauen und zusätzlich Folgendes setzen; keine zweite Stelle:

```go
MinVersion:       tls.VersionTLS13   // schon in tlspolicy.Server/Client
MaxVersion:       tls.VersionTLS13
CurvePreferences: []tls.CurveID{tls.X25519MLKEM768}   // genau diese eine Gruppe
ClientAuth:       tls.RequireAnyClientCert            // Server; Prüfung über den hinterlegten Schlüssel
InsecureSkipVerify + VerifyPeerCertificate            // nur zusammen: Vergleich des SPKI mit dem Hinterlegten, konstantzeitig
SessionTicketsDisabled: true                           // keine Wiederaufnahme, kein 0-RTT
NextProtos:       []string{"h2", "http/1.1"}
```

- **Go-Version:** `X25519MLKEM768` gibt es ab Go 1.24; für ML-DSA (Phase 4, HP-23 Nr. 4) braucht es Go ≥ 1.27. Die `go`-Zeile von `components/nexusd/go.mod` wird auf **1.27** gehoben; der Bau bricht mit älterem Werkzeug ab. Keine `GODEBUG`-Schalter für TLS im Dienst (Start bricht ab, wenn `tlsmlkem=0` gesetzt ist).
- **Kein Rückfall:** Es gibt keinen Schalter für Klartext oder klassische Gruppen im Worker-Listener. `http://` als Node-Adresse lehnen Relay und Control Plane ab (Ausnahme nur der Unix-Socket des lokalen Nodes und der Fake-Stack der Entwicklung).
- **Zweite Schicht bleibt:** Jede Anfrage trägt weiter die Signatur der Control Plane (Ed25519; S-01). TLS schützt Vertraulichkeit und den Kanal, die Signatur die einzelne Operation. Das Relay kann deshalb keine Operation erfinden.
- **Prüfbar:** nexusd schreibt beim Start die ausgehandelte Vorgabe ins Ereignisprotokoll; `node.baseline` bekommt die Prüfung `transport.hybrid_only`.

Warum das Relay und nicht PHP: Die Control Plane ist PHP in `p-panel`. Ob dessen libcurl/OpenSSL die Gruppe erzwingen kann, ist dort nicht gemessen (**[unsicher]** laut Prüfbericht); der private TLS-Schlüssel läge im Zugriff von PHP, und `p-panel` bräuchte Ausgang zu jedem Worker. Das Relay ist schon heute die Go-Brücke zu den Stream-Endpunkten von nexusd, läuft als eigener Benutzer und bekommt nur einen weiteren Weg: signierte Anfragen der Control Plane unverändert an einen **aufgenommenen** Node weiterreichen.

### 3. WireGuard: entfällt

| | WireGuard + PSK behalten | **mTLS über das vorhandene Netz + nftables (gewählt)** |
|---|---|---|
| PQC | nein (Noise IK, X25519); nur der PSK schützt vor späterem Entschlüsseln | ja, hybrid |
| Zusätzliche Geheimnisse | PSK je Peer: verteilen, tauschen, widerrufen (zweites Schlüsselsystem) | keine |
| Einrichtung | Hilfsprogramme und Schnittstelle auf dem Host; nexusd tut das bewusst nicht | keine; ein Listener |
| Adressplan | eigenes Overlay-Netz, heute mit der Zellenbrücke im Konflikt | kein Overlay |
| Was es zusätzlich brächte | Port 7701 von außen unsichtbar | dasselbe leistet eine nftables-Regel auf die Adresse des Hauptservers |

WireGuard wäre eine zweite Verschlüsselung unter einer bereits quantensicheren, mit eigenem Schlüsselbetrieb und ohne eigenen Schutzgewinn. **Entfernt werden:** `wireguard.key`, `wireguard.json`, `wireguardPublicKey` (Vertrag, `NodeInfo`, Registrierung), `NEXUS_WG_*`, `Nodes::nextWireguardAddress`. Das Kernelmodul `wireguard` kommt in die Sperrliste (`modblock/blocklist.txt`), weil nichts im System es mehr braucht.

**Adressplan (ohne Konflikt):**

- Verwaltungsverkehr: Adresse des Workers, wie der Betreiber sie beim Anlegen einträgt (öffentlich oder privates Netz des Anbieters), Port 7701/TCP. Gespeichert als `Node.address` = `<IP>:7701`; kein Name (eine Adresse wird nicht aufgelöst, DNS ist kein Vertrauensanker).
- Zellenbrücke `nexusbr0` (`10.77.0.0/24`): bleibt **je Node lokal**, auf jedem Node derselbe Bereich, nie zwischen Nodes geroutet.
- Sperren beim Anlegen und beim Start: Node-Adresse darf nicht Loopback, Link-Local oder im Brückennetz des Hauptservers liegen (`node.address_invalid`); nexusd im Worker-Modus weigert sich, den Listener auf eine Adresse der Brücke zu legen. Damit ist der Fehler aus HP-03 (c) auch bei falscher Eingabe ausgeschlossen.
- Firewall Worker (nftables, von `host-setup.sh` gesetzt, unabhängig von nexusd wie in ADR-0017): `tcp dport 7701` nur von den Adressen des Hauptservers aus der Beitrittsdatei. Firewall Hauptserver: ausgehend für den Benutzer `nexus-relay` nur zu aufgenommenen Adressen, Port 7701 (nexusd pflegt die Menge bei `node.admit`/`node.revoke`). `p-panel` bekommt **keinen** Ausgang zu Workern.

### 4. Identität und Vertrauen: hinterlegte Schlüssel, keine CA

| Frage | Entscheidung | Grund |
|---|---|---|
| Interne CA in der Control Plane? | **Nein.** | Ein CA-Schlüssel wäre ein Generalschlüssel genau dort, wo T8 den Einbruch annimmt; dazu Sperrlisten, Laufzeiten, Erneuerung. Im Stern mit einem Client und wenigen Servern ist die Liste der Schlüssel selbst die einfachste und stärkste Form |
| Was wird hinterlegt? | Der öffentliche Schlüssel (SPKI), nicht das Zertifikat | Zertifikate dürfen sich erneuern, ohne dass Vertrauen neu entsteht |
| Widerruf | Eintrag löschen (`node.revoke`); wirkt sofort, ohne Sperrliste | – |

**Schlüssel:**

| Schlüssel | Ort | Zweck | Wer vertraut ihm, und wodurch |
|---|---|---|---|
| Node-Identität Ed25519 (`node.key`, besteht) | je Node, 0600, verlässt den Node nie | TLS-Serverzertifikat des Workers (selbstsigniert, vom Dienst erzeugt) | das Relay: Liste der aufgenommenen Nodes, geschrieben von nexusd des Hauptservers **nur nach zweiter Signatur** |
| Relay-Transportschlüssel Ed25519 (neu, `relay-tls.key`) | Hauptserver, Benutzer `nexus-relay` | TLS-Clientzertifikat | der Worker: aus der Beitrittsdatei; Tausch nur mit zweiter Signatur auf dem Worker |
| Signierschlüssel der Control Plane (besteht) | `p-panel` | Signatur jeder Operation | der Worker: `trusted-keys.pem` aus der Beitrittsdatei; Tausch über `host.keys.rotate` (zweite Signatur) |
| Zweitschlüssel ML-DSA-65 (Phase 4) | je Node und Hauptserver | zweite Signatur der Identität | wie der jeweilige Erstschlüssel, als **Schlüsselsatz** |

- **Schlüsselsatz von Anfang an.** Verträge und Dateien führen die Identität als Liste (`keys: [SPKI-PEM, …]`). Der **Fingerabdruck**, den der Mensch vergleicht, ist SHA-256 über die sortierten Einzel-Fingerabdrücke (je SHA-256 über das DER, wie bei `host.keys.rotate`), angezeigt als 32 Hex-Zeichen in Viererblöcken. Kommt ML-DSA-65 hinzu, ändert sich kein Format.
- **Ein strenger Parser (HP-23)** `internal/pubkey`: `ParseOne`/`ParseMany`, genau `PUBLIC KEY`, kein Rest, Größengrenze, Verfahren aus einer vom Aufrufer genannten Menge. Der Beitritt nennt `{Ed25519}`, ab Phase 4 `{Ed25519, MLDSA65}`. Dieses ADR baut **keinen** fünften Parser; `publicKeyPEM` in `join.go` entfällt.
- **Kein Rückfall bei Hybrid:** Ist für einen Node oder den Hauptserver ein ML-DSA-65-Schlüssel hinterlegt, ist dessen Nachweis Pflicht (HP-23 Nr. 3).
- **Eigene Signaturen des Identitätsschlüssels** tragen immer ein festes Präfix (`opennexus-node-v1:<Zweck>\n`), damit sie nie mit einer TLS-Signatur oder untereinander verwechselbar sind.
- **Zertifikat:** selbstsigniert, zwei Jahre, nexusd erneuert es selbst bei unverändertem Schlüssel. Die Laufzeit ist kein Schutz (der hinterlegte Schlüssel ist es); sie hält nur die Datei sauber (HP-17).

**PQC-Authentisierung (Phase 4, geplant, nicht jetzt):** Der Schlüsselaustausch ist ab Phase 1 quantensicher; die Authentisierung der Verbindung bleibt zunächst Ed25519. Das ist kein Mitschnitt-Risiko. Geplant ist ein **kanalgebundener Zweitnachweis**: Jede Seite signiert einmal je Verbindung `Präfix || Node-Kennung || Rolle || TLS-Exporter` mit ihrem ML-DSA-65-Schlüssel; geprüft mit der gemeinsamen Hybrid-Funktion aus `internal/pubkey`. Gültig ist die Verbindung nur, wenn TLS (Ed25519) **und** der Zweitnachweis stimmen. Zusammen mit P7 (zweite Signatur der Anfragen) ist dann jede Richtung hybrid authentisiert. Alternative und Abwägung: offene Entscheidung O-8.

### 5. Beitritt

Grundsatz: **Die Control Plane wählt den Worker an.** `POST /api/v1/nodes/register` entfällt ersatzlos (ein öffentlicher Endpunkt weniger, HP-10; keine Abhängigkeit vom öffentlichen TLS des Panels, HP-01/HP-02).

**Ablauf:**

1. **Betreiber im Panel** („Server verbinden“): Name, **Adresse des neuen Servers**, Rolle. Die Control Plane legt den Node mit Status `joining` und fester Kennung an und erzeugt die **Beitrittsdatei** (einmalig sichtbar, eine Zeile `nxjoin1.<base64url>`):

   | Inhalt | Zweck |
   |---|---|
   | `nodeId`, `name`, `roles` | Node-Bindung der Signaturen gilt ab der ersten Anfrage |
   | `token` (256 Bit Zufall), `expiresAt` | Einmal-Nachweis; in der Datenbank steht nur der abgeleitete Prüfwert `SHA-256("nxjoin-v1" ‖ token)` |
   | Signierschlüssel der Control Plane (Schlüsselsatz) | wird `trusted-keys.pem` |
   | Transportschlüssel des Relays (Schlüsselsatz) | einziger zugelassener TLS-Client |
   | Adressen des Hauptservers | Firewall-Regel für Port 7701 |

   **Token:** gilt nur für diesen Node und diese Adresse, genau einmal, **15 Minuten** (höchstens 60). Es berechtigt zu nichts außer dem Nachweis in Schritt 4; es ist kein API-Zugang. Widerrufbar (besteht).

2. **Betreiber auf dem neuen Server** (Debian 13, Konsole des Anbieters oder SSH): Datei ablegen (`0600`), dann

   ```
   install.sh --join /root/opennexus-join
   ```

   Das ist der **einzige** dokumentierte Weg (Usability-Befund 2); kein Token auf der Befehlszeile. `install.sh` prüft das Release wie bei der Erstinstallation (eingebetteter Release-Schlüssel: der Worker vertraut für Programme nie der Control Plane), richtet den Host im Worker-Profil ein (`host-setup.sh --worker`: alles außer `p-panel`, Relay und `cloudflared`; Modulsperre, Firewall mit der 7701-Regel) und ruft `nexusd join --file …` auf. `nexusd join` ist nur noch dieser interne Schritt: Es stellt **keine Verbindung** her, sondern prüft die Datei (ein Parser, Ablauf, Adressen), erzeugt die Identität, schreibt `trusted-keys.pem`, den Relay-Schlüssel und `node.json`, und löscht das Token aus der Datei nach Erfolg.

   Am Ende zeigt der Installer groß den **Fingerabdruck dieses Servers** und den Fingerabdruck der Control Plane.

3. **Worker wartet:** nexusd (`--mode worker`) lauscht auf 7701 mit mTLS. Zustand `joined, nicht aktiv`: beantwortet nur `node.info`, `node.baseline` und den Beitrittsnachweis; alles andere `node.not_active` (409).

4. **Erstkontakt (Relay → Worker):** Der Beitrittsassistent fragt wie bisher im Takt nach. Das Relay verbindet sich zur eingetragenen Adresse (hybrid, Clientzertifikat), nimmt das Serverzertifikat **noch ungeprüft** entgegen und verlangt den Nachweis `HMAC-SHA256(Prüfwert, TLS-Exporter ‖ Fingerabdruck des Schlüsselsatzes)`. Der Nachweis hängt am TLS-Kanal: Ein Mittelsmann kann ihn nicht durchreichen. Stimmt er, verbraucht die Control Plane das Token atomar und merkt sich den Schlüsselsatz als **Kandidaten** (noch kein Vertrauen). Nach `expiresAt` beantwortet der Worker den Nachweis nicht mehr.

5. **Technische Prüfung:** `node.info` (Kennung, Version, `apiLevel`) und `node.baseline` über den Kandidaten. Status `pending_approval`, sobald alles grün ist; sonst bleibt `joining` mit den roten Prüfungen im Assistenten.

6. **Aufnahme durch den Betreiber, zweite Signatur:** `POST /system/nodes/{nodeId}/approve` (`x-approval: true`). Die Freigabeseite (ADR-0017, eigene Herkunft, Genehmiger-Passkey) zeigt Name, Adresse, Rolle und den **Fingerabdruck**, den der Betreiber mit der Ausgabe des Installers vergleicht. Ausgeführt wird die neue Operation **`node.admit` auf dem nexusd des Hauptservers**; Freigabe-Ziel `node/<nodeId>/<Fingerabdruck>/<Adresse>`. nexusd prüft die Signatur selbst und schreibt den Eintrag in die **Liste aufgenommener Nodes** (`/var/lib/nexusd/admitted-nodes.json`, root, vom Relay nur lesbar). **Nur aus dieser Liste nimmt das Relay Ziele und Schlüssel.** Eine kompromittierte Control Plane kann dem Relay also weder einen fremden Server noch einen anderen Schlüssel unterschieben.

7. **Aktivierung:** `node.activate` (signiert, node-gebunden) am Worker. nexusd führt die Basisprüfung selbst noch einmal aus und lehnt mit `node.baseline_failed` ab, wenn sie nicht grün ist. Danach Status `online`, Ereignis `node.joined`.

**Was der Worker vertraut und speichert:**

| Datei (root) | Inhalt | Herkunft |
|---|---|---|
| `node.key`, `node.pub` | eigene Identität | lokal erzeugt |
| `trusted-keys.pem` | Signierschlüssel der Control Plane | Beitrittsdatei |
| `peer-tls.pem` | Transportschlüssel des Relays | Beitrittsdatei |
| `node.json` | Kennung, Name, Rolle, Adressen des Hauptservers, `active` | Beitrittsdatei, `node.activate` |
| `/etc/opennexus/release.pub` | Release-Schlüssel | Installer |
| `approvers.json`, `approved-images` | Genehmiger, Image-Freigaben | **nur** root an der Konsole dieses Servers |

Der Worker speichert **keine** Zugangsdaten zur Control Plane; es gibt keine. Vertrauensanker des Beitritts ist die Beitrittsdatei, so wie der Betreiber sie überträgt; der gegenseitige Fingerabdruck-Vergleich in Schritt 6 deckt eine vertauschte Datei auf.

**Fehlerfälle:**

| Fall | Verhalten |
|---|---|
| Datei abgelaufen oder beschädigt | `install.sh` bricht **vor** jeder Änderung ab; neue Datei im Panel erzeugen |
| Server unter der Adresse nicht erreichbar (Anbieter-Firewall, falsche Adresse) | Assistent: „Port 7701 von `<Adresse des Hauptservers>` freigeben“; Token läuft ab, Node bleibt `joining` und lässt sich löschen |
| Nachweis falsch (fremder Server unter der Adresse) | kein Kandidat, Ereignis `node.join_proof_failed`, Token bleibt gültig bis zum Ablauf, höchstens 5 Versuche |
| Dieselbe Datei auf zwei Servern | nur der Server unter der eingetragenen Adresse wird angewählt; der andere wartet vergeblich und schließt das Fenster bei Ablauf |
| Basisprüfung rot | Aufnahme gesperrt (Knopf mit Grund; serverseitig `node.baseline_failed`) |
| Fingerabdruck stimmt nicht | Betreiber lehnt ab: Node wird gelöscht, Hinweis „Server neu aufsetzen“ |
| Schlüssel eines aufgenommenen Nodes weicht ab (Neuinstallation, Angriff) | Relay bricht ab (`node.pin_mismatch`), Status `offline`, Alarm; **nie** stilles Übernehmen, nur erneute Aufnahme |
| Uhr falsch | `time.synced` in der Basisprüfung; Signaturen scheitern mit `stale_timestamp` |
| Adresse des Hauptservers ändert sich | Worker nicht mehr erreichbar; an der Konsole des Workers `opennexus node panel-address …` (root), kein Fernweg |
| Hauptserver verloren | Wiederherstellung aus der Sicherung enthält Liste und Relay-Schlüssel; sonst jeden Worker neu beitreten lassen |

### 6. Berechtigungen

**Control Plane → Worker.** Derselbe typisierte Operationssatz wie lokal, mit diesen Grenzen, die **nexusd auf dem Worker** durchsetzt:

- Node-Bindung Pflicht: eine Anfrage ohne oder mit fremder `X-Nexus-Node` wird abgelehnt (`node.mismatch`).
- **Rollen-Erlaubnisliste:** Ein Node führt nur Operationen seiner Rollen aus, sonst `node.role_forbidden`. Phase 1 kennt für Worker genau die Rolle **`web`** (Zellen, Dienste, Routen, Sicherungen, Zertifikate dieses Nodes). `mail.*`, `dns.*`, `ai.*`, `panel.*` gibt es nur auf dem Hauptserver (offene Entscheidung O-5).
- Zweite Signatur wie bisher und **je Node**: `cell.purge`, `snapshot.delete`, `node.decommission`, `host.keys.rotate`, `host.shell.open` prüft der Worker gegen **seine** `approvers.json`. Ohne eingetragene Genehmiger bleiben diese Operationen dort gesperrt (schlägt sicher fehl).
- Ratenbegrenzung zerstörender Operationen je Node (besteht).
- **Geheimnisse sparsam:** Ein Worker bekommt nur Geheimnisse seiner eigenen Zellen. Nie an Worker: `APP_SECRET`, Signier- oder Audit-Schlüssel, DNS-Anbieter-Token, Zahlungs- und Integrationsschlüssel, Zugangsdaten anderer Nodes. Sicherungsziele: eigenes Repository und eigene Zugangsdaten je Node (liegen schon heute nur auf dem Node). Zertifikate je Node per ACME ohne DNS-Token (HTTP-01/TLS-ALPN); Wildcards bleiben beim Hauptserver.

**Worker → Control Plane: kein Kanal.** Ereignisse, Zustand und Messwerte werden abgeholt (`GET /v1/events`, `host.health`). Der Worker hat keinen API-Schlüssel, und seine Firewall braucht keine Regel zum Hauptserver.

**Worker ↔ Worker: nie.** Einziger Bedarf wäre der Zellen-Umzug (`cell.export`/`cell.import`, heute „nur über WireGuard“). Er läuft **über das Relay** (Quelle lesen, Ziel schreiben, beide Strecken mTLS hybrid; Prüfsumme wie bisher). Kosten: der Datenstrom geht durch den Hauptserver. Dafür kennt kein Worker einen anderen (offene Entscheidung O-7).

**Mandantentrennung über Nodes:**

- Eine Zelle liegt auf genau einem Node; es gibt kein Netz zwischen Zellen verschiedener Nodes. Projekte desselben Kunden auf zwei Nodes sprechen miteinander nur über öffentliche Adressen, wie heute zwei Zellen.
- Jeder `web`-Worker hat eigene Plattformzellen für Eingang und SSH (`p-edge`, `p-ssh`); kein Gateway greift in Zellen eines anderen Nodes. (**[Geraten]**: Verhalten des SSH-Gateways mit mehreren Nodes ist im Zwei-VM-Test zu zeigen.)
- Antworten und Ereignisse eines Workers werden seiner Kennung aus der Verbindung zugeordnet; ein Worker kann keine Ereignisse für einen anderen Node oder fremde Zellen einliefern (`audit.chain_broken` bzw. Verwerfen mit Alarm).
- Platzierung: nur auf `online`-Nodes mit grüner Basisprüfung.

**Image-Freigaben (BC-04):** Die Liste `/etc/opennexus/approved-images` bleibt **je Node** und bei root; die Control Plane kann sie auf keinem Node ändern und gleicht sie **nicht** ab. Das Panel zeigt den Stand je Node (`image.approvals.list`), platziert Image-Dienste nur auf Nodes mit Freigabe und nennt beim Veröffentlichen „auf N Servern nicht freigegeben“. Der Befehl ist auf jedem Server derselbe (`opennexus images approve …`).

### 7. Betrieb

| Vorgang | Ablauf |
|---|---|
| **Leeren** (`drainNode`, besteht) | Status `draining`, keine Platzierung; je Projekt `project.move` über das Relay; ohne Ziel `node.no_target` |
| **Entfernen, geordnet** (`removeNode`, `x-approval`) | nur wenn leer: `node.decommission` am Worker (zweite Signatur dort; löscht `trusted-keys.pem`, `peer-tls.pem`, schließt den Listener), dann `node.revoke` am Hauptserver |
| **Sperren, sofort** (Worker verloren oder verdächtig) | `node.revoke` am Hauptserver, **ohne** zweite Signatur (Sperren muss schnell gehen, Aufnehmen muss schwer sein): Eintrag und Firewall-Ziel weg, Status `revoked`. Danach: Routen/DNS dieses Nodes umstellen, Geheimnisse seiner Zellen tauschen (Datenbank-, Mail-, Anwendungs-Passwörter, Sicherungsziel), Zertifikate dieses Nodes widerrufen. Handbuchseite mit Checkliste |
| **Schlüssel des Workers tauschen** | an der Konsole des Workers `opennexus node rekey` (root); danach gilt der Node als unbekannt und wird wie beim Beitritt mit zweiter Signatur neu aufgenommen (ohne Token: Nachweis durch die alte Identität). Kein automatischer Tausch; Empfehlung jährlich und nach jedem Verdacht |
| **Transportschlüssel des Relays tauschen** | `host.keys.rotate` mit `kind: transport` je Worker (zweite Signatur am Worker), Übergang mit zwei hinterlegten Schlüsseln, dann den alten entfernen |
| **Signierschlüssel der Control Plane tauschen** | `host.keys.rotate` (besteht) je Node |
| **Update der Worker** | `system.update.apply` je Node (Installer-Modus besteht); das Release prüft der Worker selbst gegen seinen Release-Schlüssel. Reihenfolge: Hauptserver zuerst, dann Worker einzeln. `node.info.apiLevel` (Ganzzahl): Bei Abstand größer 1 sendet die Control Plane nur noch `node.info`, `node.baseline`, `host.health`, `system.update.*` |
| **Basisprüfung** | grün vor Aufnahme und vor Aktivierung; danach stündlich und nach jedem Neustart oder Update. Rot: laufende Zellen bleiben, **keine neue Platzierung**, Alarm |

Neue oder geänderte Prüfungen in `node.baseline` (Worker): `transport.hybrid_only` (Listener nur TLS 1.3, nur `X25519MLKEM768`, Clientzertifikat Pflicht), `management.isolated` (neu gefasst: nexusd lauscht nur auf dem Socket und auf 7701; Firewall lässt 7701 nur vom Hauptserver zu), `keys.pinned` (zusätzlich `peer-tls.pem`), `kernel.modules_blocked` (unverändert Pflicht, jetzt mit `wireguard`). `time.synced` und `ports.expected` gelten unverändert.

## Umsetzung in Phasen

Vertrag zuerst: Jede Phase beginnt mit den Verträgen; Code folgt.

### Phase 0: Entschärfen und Verträge (klein, sofort)

| Paket | Inhalt | Dateien |
|---|---|---|
| MN-00 | Heutigen Weg stilllegen, bis Phase 2 abgenommen ist: `POST /nodes/register` antwortet 404, Token-Erzeugung `409 node.multi_disabled`, `--mode worker` startet nicht mit Klartext-Listener (HP-03) | `control-plane/src/Node/NodeController.php`, `NodeRegistration.php`, `nexusd/cmd/nexusd/main.go` |
| MN-01 | Konflikt beseitigen: `NEXUS_WG_*` und `nextWireguardAddress` entfernen | `control-plane/config/services.yaml`, `src/Node/Nodes.php` |
| MN-02 | **Verträge:** `nexusd-ops.md` Abschnitt „Node verbinden“ neu (dieses ADR), Operationen `node.admit` (nur Hauptserver, 2. Signatur, Freigabe-Ziel), `node.revoke`, `node.activate`, `node.admitted.list`, `host.keys.rotate` mit `kind`; `NodeInfo` ohne `wireguardPublicKey`, mit `keys[]`, `fingerprint`, `apiLevel`, `active`; Fehlercodes `node.not_active`, `node.not_admitted`, `node.pin_mismatch`, `node.role_forbidden`, `node.address_invalid`, `node.join_proof_failed`; Basisprüfungen; Relay-Abschnitt (`/v1/nodes/{nodeId}/…`, Erlaubnisliste der Pfade, Beitrittsnachweis, Umzug). `openapi.yaml`: `/nodes/register` und `NodeRegistration*` streichen; `JoinTokenInput` (+`address` Pflicht, Ablauf 5–60, Standard 15), `JoinTokenCreated` (`joinFile` statt Befehl), `Node` (+`fingerprint`, `baseline`, `apiLevel`), `NodeStatus` (+`pending_approval`, `revoked`), `NodeRole` für Worker, `POST /system/nodes/{nodeId}/approve` (`x-approval`), `POST /system/nodes/{nodeId}/revoke`. `audit-events.md`/`events.md`: `node.admitted`, `node.revoked`, `node.pin_mismatch`, `node.join_proof_failed`, `node.rekeyed`. `error-states.md`, `i18n.md` (Assistent, Fehlertexte) | `contracts/*` |

### Phase 1: Fundament in nexusd

| Paket | Inhalt | Dateien |
|---|---|---|
| MN-10 | Gemeinsamer Parser `internal/pubkey` (HP-23) mit Tabellen- und Fuzz-Test; die vier bestehenden Stellen umstellen | neu `internal/pubkey/`; `api/keys.go`, `node/join.go`, `approval/approval.go`, `edgebuild/edgebuild.go` |
| MN-11 | Gemeinsame TLS-Vorgaben: `internal/tlspolicy` (besteht, HP-01/P4) um `ServerMutual`/`ClientPinned` erweitern (hybrid-only, mTLS, gepinnter SPKI, keine Wiederaufnahme); `go 1.27`, Bauprüfung, Test „keine `tls.Config` außerhalb von `tlspolicy`“ | `internal/tlspolicy/`; `go.mod`, `Makefile`/Bauskripte |
| MN-12 | Identität als Schlüsselsatz, selbstsigniertes Zertifikat, Fingerabdruck; WireGuard-Teile löschen | `node/node.go`, `ops` (`NodeInfo`) |
| MN-13 | Worker-Listener mTLS (hinterlegter Client-Schlüssel), Zustände `joined`/`active`, Erlaubnis vor Aktivierung, `node.activate`, Node-Bindung Pflicht, Rollen-Erlaubnisliste | `cmd/nexusd/main.go`, `api/api.go`, `ops/registry.go`, `ops/fortress.go` |
| MN-14 | `nexusd join --file`: Beitrittsdatei prüfen und anwenden, Beitrittsnachweis (Exporter-HMAC), Ablauf; HTTP-Client aus `join.go` entfernen | `node/join.go`, `node/join_test.go` |
| MN-15 | Basisprüfungen `transport.hybrid_only`, `management.isolated` neu, `keys.pinned` erweitert; `wireguard` in die Sperrliste | `backend/incus/incus.go`, `backend/fake/fake.go`, `modblock/blocklist.txt`, `scripts/host-setup.sh` |

### Phase 2: Hauptserver, Beitritt, Oberfläche (danach Freischaltung)

| Paket | Inhalt | Dateien |
|---|---|---|
| MN-20 | `node.admit`/`node.revoke`/`node.admitted.list` im nexusd des Hauptservers, Liste aufgenommener Nodes, Freigabe-Ziel, nftables-Menge für das Relay | `ops/`, `approval/approval.go`, `backend/incus/` (Firewall), `approvepage/` (Anzeige des Fingerabdrucks) |
| MN-21 | Relay als Node-Verbinder: Ziele **nur** aus der Liste, mTLS-Client, Weiterreichen signierter Anfragen (feste Pfade, Größen- und Zeitgrenzen), Erstkontakt mit Nachweis, Stream-Endpunkte über dieselbe Verbindung; `http://`-Ziele und `--allow-public-nodes` entfallen | `internal/relay/relay.go`, `cmd/nexus-relay/main.go`, `scripts/host-setup.sh` (Schlüssel, Dienst) |
| MN-22 | Control Plane: Beitrittsdatei statt Registrierung, Verbindungsauftrag (Nachweis, Info, Basisprüfung), `approve`/`revoke`, Status, Platzierung nur mit grüner Basisprüfung, `NexusdClients` für Worker über das Relay, Geheimnis-Regel (kein Versand fremder Geheimnisse), strenge Prüfung der Antworten | `src/Node/*`, `src/Entity/Node.php`, `JoinToken.php`, `src/Nexusd/HttpNexusdClients.php`, Migration |
| MN-23 | `install.sh --join <datei>` und `host-setup.sh --worker` (ohne `p-panel`, Relay, `cloudflared`; 7701-Regel), Trockenlauf, Ausgabe der Fingerabdrücke | `scripts/install.sh`, `scripts/host-setup.sh`, `scripts/opennexus.sh` (`node rekey`, `node panel-address`), `scripts/tests/` |
| MN-24 | Oberfläche: Assistent (Adresse, Beitrittsdatei, Live-Fortschritt, Aufnahme mit Fingerabdruck), Serveransicht (Basisprüfung, Sperren), Rollenwahl für Worker entfällt | `ui/src/views/system/JoinServerWizard.vue`, `ServerView.vue`, `ServersView.vue`, Sprachdateien |
| MN-25 | Doku: `handbuch/admin/server-verbinden.md` neu, `betrieb/installation.md` (Beitritt), neue Seite „Server sperren“, Risikoliste, README-Index der ADRs (0028 und 0029 fehlen dort) | `docs/` |
| MN-26 | **Prüfpunkt (unabhängiger Sicherheitsprüfer)** und Zwei-VM-Abnahme; erst danach MN-00 aufheben | – |

Vor MN-21/MN-22 zu klären (**[Geraten]**): auf welchem Weg `p-panel` heute das Relay auf dem Host erreicht und ob er für Operationen (bis 120 s, größere Bodies) trägt.

### Phase 3: Betrieb

| Paket | Inhalt |
|---|---|
| MN-30 | Umzug über das Relay (`cell.export` → Relay → neuer Import-Endpunkt), `project.move` und `drainNode` zwischen Nodes; bis dahin `node.move_unsupported` |
| MN-31 | Schlüsseltausch: `opennexus node rekey` mit erneuter Aufnahme; `host.keys.rotate kind: transport` |
| MN-32 | Updates: `apiLevel`, Reihenfolge, Sperre bei Abstand; Basisprüfung stündlich und nach Neustart |
| MN-33 | Sperr-Ablauf mit Checkliste der zu tauschenden Geheimnisse |

### Phase 4: PQC-Authentisierung (nach HP-08/P6/P7)

| Paket | Inhalt |
|---|---|
| MN-40 | ML-DSA-65 als zweiter Identitätsschlüssel je Node und Relay; `{Ed25519, MLDSA65}` im Parser für diese Aufrufer |
| MN-41 | Kanalgebundener Zweitnachweis je Verbindung; Pflicht, sobald ein ML-DSA-Schlüssel hinterlegt ist |
| MN-42 | P7 (`X-Nexus-Signature-PQ`) für Anfragen an Worker; vorher OpenSSL-Stand in `p-panel` messen |

## Testplan

| Nr. | Test | Art |
|---|---|---|
| T-MN-1 | `tlspolicy`: Client mit nur `X25519`, nur `SecP256r1`, TLS 1.2 scheitert; nur `X25519MLKEM768` gelingt; ohne Clientzertifikat und mit fremdem Zertifikat scheitert | Go, ohne Netz |
| T-MN-2 | Parser-Tabelle und Fuzz (HP-23 Nr. 5) | Go |
| T-MN-3 | Beitrittsdatei: abgelaufen, beschädigt, falsche Version, Adresse im Brückennetz, zweite Anwendung; es wird nichts geschrieben | Go |
| T-MN-4 | Beitrittsnachweis: richtiger Nachweis; Nachweis aus einer anderen TLS-Sitzung (Mittelsmann); nach Ablauf; sechster Versuch | Go, zwei Prozesse |
| T-MN-5 | Zustände: vor Aktivierung nur `node.info`/`node.baseline`; ohne Node-Bindung abgelehnt; Operation für andere Rolle abgelehnt; `node.activate` bei roter Basisprüfung abgelehnt | Go |
| T-MN-6 | Feindlicher Worker (Fake): zu große, fehlerhafte, fremd adressierte Antworten und Ereignisse; die Control Plane verwirft und alarmiert | PHP |
| T-MN-7 | `node.admit` ohne oder mit falscher zweiter Signatur, mit anderem Fingerabdruck als im Freigabe-Ziel: abgelehnt; Relay verbindet nicht zu Zielen außerhalb der Liste; `node.pin_mismatch` | Go |
| T-MN-8 | Vertragsprüfung OpenAPI ↔ Control Plane, i18n-Vollständigkeit | bestehende Läufe |
| T-MN-9 | `install.sh --join` und `host-setup.sh --worker` im Trockenlauf | Shell |
| T-MN-10 | **Zwei-VM-Test** (unten) | Skript `scripts/tests/multi-node-2vm.sh`, von Hand ausgelöst |

**Zwei-VM-Test** (zwei frische Debian-13-VMs, A = Hauptserver, B = Worker; auf dem Entwicklungshost wegen 8 GB nie parallel zu vollen Testläufen):

1. A mit `install.sh` installieren, Genehmiger eintragen. Im Panel Server B anlegen, Beitrittsdatei nach B.
2. B: `install.sh --join`; Fingerabdruck notieren. Assistent erreicht `pending_approval`.
3. Aufnahme mit Genehmiger-Passkey; B wird `online`. Projekt auf B anlegen, Website erreichbar, Sicherung und Wiederherstellung auf B.
4. Messungen von A aus (als Benutzer `nexus-relay`, mit dessen Zertifikat) und von einer dritten Adresse.
5. Gegenproben: Token ein zweites Mal; Datei auf dritter VM; falsche Adresse; B mit neuem Schlüssel (`node rekey`) ohne Aufnahme; `node.revoke` und erneuter Zugriff; `wg`-Schnittstelle anlegen und Modul laden (muss scheitern); Operation mit Node-Kennung von A an B.
6. Mitschnitt (`tcpdump`) zwischen A und B: kein Klartext, ClientHello bietet nur die eine Gruppe.

## Abnahmekriterien

| Nr. | Kriterium |
|---|---|
| A1 | `openssl s_client -connect <B>:7701 -tls1_3 -groups X25519MLKEM768 -cert <relay> -key <relay>` gelingt und meldet die Gruppe `X25519MLKEM768` |
| A2 | dasselbe mit `-groups X25519` scheitert; mit `-groups SecP256r1MLKEM768` scheitert; mit `-tls1_2` scheitert |
| A3 | ohne Clientzertifikat und mit einem fremden Clientzertifikat: Verbindung wird abgewiesen, keine HTTP-Antwort |
| A4 | Port 7701 von einer dritten Adresse: keine Antwort (Firewall). `curl http://<B>:7701/` von A: keine Klartext-Antwort |
| A5 | Auf keinem Node existiert eine WireGuard-Schnittstelle; `modprobe wireguard` scheitert; `node.baseline` ist auf A und B grün, einschließlich `kernel.modules_blocked` und `transport.hybrid_only` |
| A6 | Ohne zweite Signatur wird kein Node `online`; ein Node mit roter Basisprüfung bekommt keine Zelle |
| A7 | Ein wiederverwendetes oder abgelaufenes Token führt zu keinem Kandidaten; ein Server unter anderer Adresse wird nie angewählt |
| A8 | Nach `node.revoke` scheitert jede Operation an B innerhalb einer Sekunde mit `node.not_admitted`; kein Verbindungsversuch |
| A9 | Es gibt keinen öffentlichen Endpunkt mehr für Nodes: `POST /api/v1/nodes/register` → 404; `grep -ri wireguard components contracts scripts` trifft nur noch die Sperrliste und dieses ADR |
| A10 | B hat keine Datei mit Zugangsdaten zur Control Plane; die Firewall von B hat keine Ausgangsregel zu A |
| A11 | Go-Test: keine `tls.Config` außerhalb von `internal/tlspolicy`; Bau mit Go < 1.27 bricht ab |
| A12 | Image-Dienst: auf A freigegeben, auf B nicht → Platzierung auf B abgelehnt (`image.not_approved`), Panel zeigt den Stand je Node |
| A13 | Der unabhängige Prüfpunkt (MN-26) hat keine hohen offenen Befunde |

## Alternativen

| Alternative | Warum verworfen |
|---|---|
| WireGuard mit PSK, darüber Klartext-HTTP | nicht PQC ohne PSK-Betrieb; zweites Schlüsselsystem; Einrichtung fehlt; Adresskonflikt |
| WireGuard **und** mTLS | doppelter Betrieb ohne zusätzlichen Schutz gegenüber mTLS + Firewall |
| Rosenpass | nicht in Debian 13; fremde Krypto außerhalb von Go/OpenSSL (Prüfbericht 4.4 „nicht tun“) |
| Interne CA | Generalschlüssel am verwundbarsten Ort, Sperrlisten und Laufzeiten als neue Funktionen |
| Worker meldet sich am öffentlichen Panel an (heutiger Weg, gehärtet) | öffentlicher Endpunkt bleibt; hängt am Edge-TLS (HP-01) und am Eingangsweg (HP-02); Bindung an die Absenderadresse hinge an Proxy-Köpfen; ein gestohlenes Token bliebe nutzbar |
| mTLS direkt aus PHP | Erzwingen der Gruppe in `p-panel` ungemessen; TLS-Schlüssel und Ausgang zu Workern in der Zelle, die T8 als gefährdet annimmt |
| Reines ML-KEM, ML-DSA-Zertifikate ohne klassischen Anteil | kein Auffangen von Implementierungsfehlern (Prüfbericht 4.1) |
| Worker ziehen Umzugsdaten direkt voneinander | braucht Vertrauen und Firewall-Öffnung zwischen Workern |

## Konsequenzen

**Vorteile:** Kein Klartext und kein klassischer Schlüsselaustausch zwischen eigenen Komponenten. Ein öffentlicher Endpunkt, ein Schlüsselsystem (WireGuard) und ein Adressplan weniger. Ein gestohlenes Token ist praktisch wertlos. Eine kompromittierte Control Plane kann keinen Node einschleusen. Der Beitritt hat genau einen dokumentierten Weg.

**Nachteile und Kosten:**

- Worker brauchen eine vom Hauptserver erreichbare Adresse mit offenem Port 7701 (kein NAT-Worker).
- Das Relay wird Pflichtbestandteil des Mehrknotenbetriebs und trägt den gesamten Verwaltungsverkehr zu Workern, in Phase 3 auch Umzugsdaten.
- Der Betreiber vergleicht einen Fingerabdruck und braucht einen eingetragenen Genehmiger auf dem Hauptserver; zerstörende Operationen auf einem Worker brauchen Genehmiger **dort**.
- Bestehender Code für Registrierung und WireGuard wird gelöscht (gewollt); Verträge ändern sich inkompatibel. Es gibt keine produktiven Worker, daher keine Migration.
- Aufwand: Phase 0 klein, Phase 1 mittel, Phase 2 groß, Phase 3 mittel, Phase 4 mittel.

**Restrisiken (in die [Risikoliste](../security/risikoliste.md) übernommen, 2026-12-06):**

- **R-49:** Authentisierung des Transports bis Phase 4 nur klassisch (Ed25519).
- **R-50:** Der Hauptserver befiehlt allen Workern alles ohne zweite Signatur; sein Schutzbedarf steigt mit jedem Node.
- **R-51:** Umzugsdaten laufen durch den Hauptserver (Last; im Arbeitsspeicher des Relays kurz im Klartext).
- **R-52:** Die Beitrittsdatei ist auf dem Weg des Betreibers ungeschützt; nur der Fingerabdruck-Vergleich deckt eine Vertauschung auf.

## Entscheidungen des Betreibers (2026-12-06)

Der Betreiber hat am 2026-12-06 **alle Empfehlungen übernommen** und die vollständige Umsetzung beauftragt. Die Spalte „Entscheidung“ ist verbindlich; die Begründung steht in den Abschnitten oben. Randbedingung aus dem Prüfbericht ([HP-03, HP-08, HP-23](../security/reviews/2026-12-haertung-pqc-minimierung.md)): Der Parser aus HP-23 und die TLS-Stelle aus HP-01 sind die Grundlage; es entstehen keine Parallelstellen.

| Nr. | Frage | Entscheidung |
|---|---|---|
| O-1 | WireGuard ganz streichen (auch Modul sperren)? | **Ja.** mTLS hybrid plus Firewall; kein zweites Schlüsselsystem |
| O-2 | Hinterlegte Schlüssel oder interne CA? | **Hinterlegte Schlüssel**, keine CA |
| O-3 | Beitritt: Control Plane wählt an (Endpunkt `nodes/register` entfällt) oder Worker meldet sich am Panel? | **Control Plane wählt an.** Bedingung: Port 7701 am Worker vom Hauptserver erreichbar |
| O-4 | Verbindung zu Workern über das Relay (Go) oder direkt aus PHP? | **Relay.** Schlüssel und Ausgang bleiben außerhalb von `p-panel` |
| O-5 | Rollen für Worker in der ersten Ausbaustufe | **nur `web`**; Mail, DNS, KI bleiben auf dem Hauptserver; übrige Rollen aus der Auswahl entfernen |
| O-6 | Gültigkeit des Tokens | **15 Minuten, höchstens 60**; Adresse Pflicht |
| O-7 | Genehmiger auf Workern: je Node an der Konsole (ADR-0017 unverändert, eigene Freigabeseite je Worker) oder eine zentrale Freigabeseite, die auch für Worker gilt? | **Je Node, unverändert.** Bis ein Genehmiger eingetragen ist, bleiben zerstörende Operationen auf diesem Worker gesperrt. Eine zentrale Seite wäre bequemer, bräuchte aber einen neuen Vertrauensweg für Genehmiger-Schlüssel und eine eigene Prüfung |
| O-8 | Zellen-Umzug zwischen Workern: über das Relay oder direkt mit zeitlich begrenzter Freigabe? | **Über das Relay** (Stern bleibt rein); bei zu großer Last später neu entscheiden |
| O-9 | PQC-Authentisierung in Phase 4: kanalgebundener ML-DSA-65-Zweitnachweis neben Ed25519, oder ML-DSA-Zertifikat direkt in TLS? | **Zweitnachweis** (beide Verfahren müssen halten). Vorher messen, was Go 1.27 in TLS mit ML-DSA kann; Entscheidung erst nach HP-08/P6 nötig |
| O-10 | Sperren eines Nodes ohne zweite Signatur? | **Ja.** Sperren ist die sichere Richtung und muss im Notfall sofort gehen; Aufnehmen bleibt an die zweite Signatur gebunden |
| O-11 | Automatischer Schlüsseltausch der Worker? | **Nein.** Auf Anforderung, mit erneuter Aufnahme; Empfehlung jährlich |
| O-12 | Bis zur Abnahme: heutigen Beitrittsweg sofort stilllegen (MN-00)? | **Ja**, als erster Schritt; entspricht HP-03 und kostet nichts, weil der Weg heute nicht benutzbar ist |

## Stand der Umsetzung (2026-12-06)

Phase 0 (MN-00 bis MN-02) und die nexusd-Seite von Phase 1 (MN-10 bis MN-15) sind umgesetzt: eine strenge Schlüsselprüfung (`internal/pubkey`), `internal/tlspolicy` mit mTLS und gepinnten Schlüsseln, Go 1.27, Schlüsselsatz und Zertifikat des Nodes, mTLS-Listener des Workers mit Zustands- und Rollen-Gate und `node.activate`, `nexusd join --file` mit Beitrittsnachweis, Basisprüfung `transport.hybrid_only`, `keys.pinned` mit Relay-Schlüsseln, `wireguard` auf der Sperrliste. **Phase 2 ist umgesetzt, siehe unten.** Offen: `kind: transport` bei `host.keys.rotate` (Phase 3). Die Endpunkte `/system/nodes/{id}/approve|revoke` und die Token-Erzeugung antworten weiter mit `node.multi_disabled` (409), bis der Betreiber nach MN-26 den Schalter setzt.

### Phase 2 (MN-20 bis MN-25): umgesetzt, gesperrt bis zur Abnahme

- **MN-20:** `node.admit` (zweite Signatur, Ziel `node/<id>/<fingerprint>/<address>`), `node.revoke` (ohne zweite Signatur), `node.admitted.list`, `node.join.expect` (neu, nur Hauptserver) auf nexusd des Hauptservers; `admitted-nodes.json` und `joining-nodes.json` in `/etc/opennexus/relay`; nft-Tabelle `inet opennexus_relay` wird atomar ersetzt. Ereignisse `nexusd.node.joined|activated`, `nexusd.join_proof.answered|refused`.
- **MN-21:** `nexus-relay` als einziger Node-Verbinder (`/v1/nodes/{nodeId}/ops|events|join-proof`, `/v1/transport-key`), gepinnt, nur Ziele aus der Liste, Erstkontakt mit Beitrittsnachweis, feste Pfade, strenge Grenzen.
- **MN-22:** Control Plane (Beitrittsdatei, Erstkontakt, Aufnahme, Sperren) vollständig, aber hinter `NEXUS_MULTI_NODE_ENABLED` (Standard `0`, `409 node.multi_disabled`); Freischaltung siehe [Server verbinden](../handbuch/admin/server-verbinden.md#freischalten-erst-nach-der-abnahme).
- **MN-23:** `install.sh --join <datei>`, `host-setup.sh --worker`, Relay-Ausgangsbeschränkung per nftables (`opennexus-relay-firewall.service`), Trockenlauftest `scripts/tests/install-join-dryrun-test.sh`.
- **MN-24:** Oberfläche (Assistent, Serveransicht mit Fingerabdruck-Vergleich, Aufnehmen, Sperren, Status).
- **MN-25:** Handbuch ([Server verbinden](../handbuch/admin/server-verbinden.md), [Server sperren](../handbuch/admin/server-sperren.md)), [Installation](../betrieb/installation.md), Risiken R-49 bis R-52.
- **Abweichungen:** (1) neue Operation `node.join.expect`: der Vertrag verbietet Adressen aus dem Aufruf, und die Relay-Firewall erlaubt nur aufgenommene Ziele; die Control Plane kündigt die Adresse der Beitrittsdatei an, nexusd schreibt sie befristet (1 bis 60 Minuten) in `joining-nodes.json` und ein nft-Set mit Ablauf. (2) `host.keys.rotate kind: transport`, `opennexus node rekey` und `opennexus node panel-address` bleiben in Phase 3 (MN-31). (3) Der Worker kennt die Anmelde-Herkunft der Control Plane nicht (steht nicht in der Datei); seine Genehmiger prüft er nur gegen die eigene Freigabeseite.
- **Offen:** Prüfpunkt MN-26 und der echte Zwei-VM-Lauf (`scripts/tests/multi-node-2vm.sh`); erst danach den Schalter setzen.

### Phase 3 (MN-30 bis MN-33): umgesetzt (2026-12-09), gesperrt wie Phase 2

- **MN-30:** Umzug zwischen Nodes über das Relay, ohne Weg von Worker zu Worker und ohne Ausgang des Workers: `cell.import.prepare {sha256, sizeBytes}` am Ziel liefert `{importId, ticket}`; `POST /v1/transfers` am Relay (signiert, ohne Node-Bindung; Enden `unix:/…` oder `node:<id>`, Adressen nur aus `admitted-nodes.json`) liest `GET /v1/exports/{id}` an der Quelle und schreibt `PUT /v1/imports/{ticket}` am Ziel, strömend; Größe und SHA-256 prüfen Relay und Ziel; `cell.import` mit `from:{importId, sha256}` verbraucht den Eingang genau einmal. Eingangsbereich `<state>/imports` (`0700`), höchstens 8 wartende Importe, 1 h, 8 GiB; neue Fehler `transfer.busy`, `transfer.integrity`. `project.move` und `drainNode` nutzen den Weg, sobald ein Ende ein Worker ist.
- **MN-31:** `nexusd node rekey` / `opennexus node rekey` (neue Identität, alter Schlüssel bleibt bis zur Aktivierung, 24 h, höchstens 5 Antworten); Nachweis `POST /v1/rekey-proof` am Worker: Ed25519 der **alten** Identität über `opennexus-node-v1:rekey\n ‖ nodeId ‖ Exporter ‖ neuer Satz`; Relay `POST /v1/nodes/{id}/rekey-proof` macht den neuen Satz zum Kandidaten (nur `node.info`/`node.baseline`), Control Plane `POST /system/nodes/{id}/rekey` → Prüfung → Aufnahme mit zweiter Signatur. `host.keys.rotate kind: transport` (Freigabe-Ziel `node/transport/…`, nur Worker, mindestens ein Schlüssel bleibt); Relay-Schlüsseltausch `nexus-relay tls-key --next|--activate|--drop-old`, `GET /v1/transport-key` nennt `next`/`previous`. `nexusd node panel-address` / `opennexus node panel-address --set` mit nft-Mengen aus `/etc/opennexus/worker-panel.nft`.
- **MN-32:** `apiLevel`-Sperre in der Control Plane (`node.api_skew`; erlaubt bleiben `node.info`, `node.baseline`, `host.health`, `host.info`, `system.update.*`), Worker-Update `POST /system/nodes/{id}/update` (Version des Hauptservers, Hauptserver zuerst, Worker einzeln: `node.update_order`, `node.up_to_date`, `update.in_progress`), Basisprüfung stündlich und sofort nach Neustart oder Versionswechsel.
- **MN-33:** `GET /system/nodes/{id}/revoke-checklist` und Checkliste in der Serveransicht nach dem Sperren; Handbuch [Server sperren](../handbuch/admin/server-sperren.md).
- **Behoben aus Phase 2:** Das Relay erwartete beim Erstkontakt ein Feld `token`, Vertrag und Control Plane senden `checkValue`; jetzt `checkValue` (Prüfwert des Tokens) auf beiden Seiten.
- **Abweichungen:** (1) `host.info` zählt zu den Basis-Operationen bei Versionsabstand (nur lesend; der Update-Ablauf braucht es zum Anhängen an einen laufenden Lauf). (2) Ein Worker-Update endet für den Job mit dem Start (`phase: started`); den Abschluss sieht die Überwachung an der neuen Version und liest dann die Basisprüfung neu. (3) Ein ungültiger Schlüsseltausch-Nachweis löst denselben Alarm wie ein fremder Schlüssel aus (`node.pin_mismatch`), kein eigenes Ereignis.

### Phase 4 (MN-40 bis MN-42): umgesetzt (2026-12-09), gesperrt wie Phase 2

- **Messung Go 1.27 (O-9):** `crypto/mldsa` vorhanden (öffentlicher Schlüssel 1952 Byte, Signatur 3309 Byte); `crypto/tls` kennt `SignatureScheme` `MLDSA65` (`0x0905`), `crypto/x509` liest ML-DSA-Schlüssel. Ein ML-DSA-Zertifikat direkt in TLS wäre also möglich, ersetzte aber Ed25519 statt es zu ergänzen. Entscheidung O-9 bleibt: **kanalgebundener Zweitnachweis**, TLS bleibt Ed25519, beide müssen halten.
- **Messung PHP (MN-42):** PHP 8.4 mit OpenSSL 3.6.2 signiert und prüft ML-DSA-65 (`openssl_sign`/`openssl_verify`, 3309 Byte) aus einem PKCS-#8-Schlüssel nur mit Seed. Gemessen auf dem Entwicklungshost, **nicht** in `p-panel`; die Messung in `p-panel` bleibt Schritt der Abnahme.
- **MN-40:** Eine neue Identität (erster Start oder `node rekey`) ist `{Ed25519, ML-DSA-65}`: `node.mldsa.key` (`0600`, nur Seed), `node.pub` mit beiden Blöcken, Fingerabdruck über beide. Eine bestehende klassische Identität bleibt klassisch, bis `opennexus node rekey` läuft (ein zusätzlicher Schlüssel änderte den gepinnten Fingerabdruck). Das Relay hat `relay-tls.key.mldsa` neben `relay-tls.key`; `GET /v1/transport-key` und `nexus-relay tls-key` nennen beide. Jeder Schlüsselsatz braucht genau die Ed25519-Hälfte als TLS-Pin; ML-DSA-Schlüssel sind nie TLS-Pins. Parser: `{Ed25519, MLDSA65}` für Beitrittsdatei, `admitted-nodes.json`, `peer-tls.pem`; Control Plane `KeySets::validSet`.
- **MN-41:** Paket `internal/chanbind`. Das Relay bietet ALPN `opennexus-pq1` zuerst an; nach dem Handshake sendet der Worker einen Rahmen (Version 1, Länge 0 oder 3309, Signatur), dann das Relay. Signiert wird `opennexus-node-v1:channel\n ‖ Rolle ‖ \n ‖ Node-Kennung ‖ \n ‖ Exporter` (`EXPORTER-opennexus-pq-v1`, 32 Byte), Rollen `worker`/`relay`, geprüft mit `internal/pqsig`. Pflicht, sobald der für die Gegenseite gepinnte Satz einen ML-DSA-65-Schlüssel enthält: fehlt das ALPN, ist der Rahmen leer oder die Signatur falsch, wird die Verbindung vor dem ersten HTTP-Byte geschlossen (Relay: `node.pin_mismatch`). Beim Erstkontakt (Beitritt, Schlüsseltausch) prüft das Relay die Kanalsignatur gegen den Satz, den der Worker nennt; ein hybrider Satz ohne passende Signatur ist kein gültiger Nachweis. Der Schlüsseltausch-Nachweis trägt zusätzlich `signaturePQ` des alten ML-DSA-Schlüssels; ein Wechsel von hybrid zu klassisch wird abgelehnt.
- **MN-42:** Das Relay reicht `X-Nexus-Signature-PQ` unverändert an den Worker weiter. Die Prüfung der Anfragesignatur selbst (P7, `trusted-keys.pem` mit ML-DSA) liegt im Sicherheitspaket P7 und wird dort zusammengeführt.
- **Abweichungen:** (1) Klassische Identitäten werden nicht automatisch hybrid, sondern erst mit `node rekey`. (2) `host.keys.rotate kind: transport` tauscht nur die Ed25519-Hälfte des Relay-Schlüssels; der ML-DSA-Schlüssel des Relays wird beim Beitritt bzw. erneuten Beitritt übernommen. (3) MN-42 ohne eigene Prüfung im Worker (P7).
