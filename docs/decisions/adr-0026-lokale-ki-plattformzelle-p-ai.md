# ADR-0026: Lokale KI in der Plattformzelle p-ai — Ollama nie auf dem Host, nie über einen privilegierten Helfer

| | |
|---|---|
| Status | angenommen; **auf einem echten Host nicht erprobt** (Incus-Mock- und Fake-getestet), siehe „Folgen“ |
| Datum | 2026-11-26 |
| Konfidenz | `[Wahrscheinlich]` (Aufbau, Trennung und Netzregeln stehen; Ollama-Start in der Zelle, Speicherverhalten und die Registry-Hosts beweist erst der echte Host) |
| Baut auf | [ADR-0003](adr-0003-agent-not-ssh.md) (Agent, nicht SSH), [ADR-0004](adr-0004-tech-stack.md) (nur nexusd ist privilegiert), [ADR-0009](adr-0009-ai-adapter.md) (KI-Adapter), [ADR-0014](adr-0014-hosting-stack-dev-host.md) (Hosting-Software in Zellen, nicht auf dem Host), [ADR-0022](adr-0022-control-plane-production.md) (`p-panel`), [ADR-0023](adr-0023-ssh-gateway-reverse-proxy.md) (`p-ssh`) |
| Verträge | [nexusd-ops.md](../../contracts/nexusd-ops.md) (Abschnitt „Lokale KI“: `ai.runtime.set`, `ai.runtime.status`, `ai.model.pull`, `ai.model.delete`, `ai.model.list`), [openapi.yaml](../../contracts/openapi.yaml) (`SettingsAi`, `/system/ai/runtime`) |

## Kontext

Ein erster Entwurf der lokalen KI („Lokale KI“ in den Einstellungen, Grenzen, Schalter, Sperren für Modell-Operationen) installierte Ollama **auf dem Host**: ein Hilfsskript (`scripts/ai-runtime.sh`) legte eine systemd-Unit `opennexus-ollama` mit `MemoryMax` an, lauschte auf `127.0.0.1:11434` und lief als root, aufgerufen von der Control Plane über einen `ProcessAiRuntimeDriver` (oder über einen sudo-Wrapper, `NEXUS_AI_RUNTIME_HELPER`).

Das verletzt zwei Grundsätze:

1. **Nur nexusd ist privilegiert** (ADR-0003, ADR-0004). Die Control Plane startet keine Hilfsprogramme mit erhöhten Rechten und kennt kein sudo. Ein Hilfsskript, das die Control Plane als root aufruft, ist genau die SSH-/Shell-Brücke, die ADR-0003 ausschließt, nur mit einem anderen Namen.
2. **Hosting-Software läuft in Zellen, nicht auf dem Host** (ADR-0014). Ollama ist ein großer, aus dem Internet gespeister Dienst, der **fremde Gewichte** (Modelldateien) lädt und parst. Auf dem Host hätte ein Fehler im Parser oder in einem Modell die Rechte des Hosts.

Entscheidung des Betreibers (2026-11-26): „bau die KI-Laufzeit auf nexusd und p-ai um“.

## Entscheidung

### 1. Eine Plattformzelle `p-ai`, angelegt nur von nexusd

Die lokale KI läuft in der Plattformzelle **`p-ai`** mit der festen Adresse **`.8`** des Zellennetzes (`p-edge` .2, `p-dns` .3, `p-mail` .4, `p-ssh` .5, `p-scan` .6, `p-panel` .7, **`p-ai` .8**; Projektzellen ab .10). Die Zelle entsteht und verschwindet ausschließlich mit der nexusd-Operation `ai.runtime.set`. Sie ist **kein** Fall für `platform.cell.ensure` (die Rolle `ai` ist dort nicht erlaubt): der Lebenszyklus gehört den Einstellungen des Betreibers, nicht einer Versions-Anhebung des Plattformabgleichs.

Operationen (Vertrag: nexusd-ops.md): `ai.runtime.set {enabled, version?, limits:{memoryMB, diskGB, cpus, keepAliveMinutes}, allowCells?}`, `ai.runtime.status`, `ai.model.pull {name}`, `ai.model.delete {name}`, `ai.model.list`. Alle sind additiv, typisiert, mit festem Argumentvektor, ohne Shell.

### 2. Installation aus dem offiziellen Release mit festgeschriebener Prüfsumme

nexusd lädt das Release-Archiv **in die Zelle** (`curl --fail --proto =https --tlsv1.2`, fester Argumentvektor, **keine Pipe, kein Installationsskript**), berechnet `sha256sum` und vergleicht mit der **in nexusd festgeschriebenen** Prüfsumme der Version und Architektur (Tabelle im Quelltext, aus den vom Anbieter veröffentlichten Digests übernommen). Weicht sie ab, löscht nexusd die Datei und bricht ab (`ai.checksum_mismatch`); nichts wird entpackt. Nur Versionen dieser Tabelle sind installierbar (`ai.version_unknown`). Ollama läuft als Systembenutzer `ollama` in einer systemd-Unit der Zelle.

Das Archiv ist mit rund 1,7 GB größer, als eine Operation dauern darf (Grenze 140 s). `ai.runtime.set` antwortet deshalb sofort mit `installing`; nexusd arbeitet im Hintergrund, die Control Plane fragt `ai.runtime.status` im Auftrag ab (Messenger-Job, Plan-und-Bestätigen beim Entfernen, Audit-Eintrag). Dasselbe gilt für `ai.model.pull` (ein Modell zugleich, Fortschritt in `ai.model.list`).

### 3. Grenzen sind Incus-Grenzen

Die Einstellungen des Betreibers (Arbeitsspeicher, Platte, CPU-Kerne, Freigabe bei Leerlauf) werden zu `limits.memory`, Größe des `root`-Geräts, `limits.cpu` und `OLLAMA_KEEP_ALIVE`. Der Kernel setzt die Grenzen durch, nicht eine Absprache. Auf einem 8-GB-Server sind 2 bis 3 GiB und ein Modell wie `llama3.2:1b` das Äußerste.

### 4. Netz: nur das Panel hinein, fast nichts hinaus

- **Hinein:** Ollama lauscht nur auf der Adresse von `p-ai`. Die nftables-Tabelle `inet opennexus` erlaubt neue Verbindungen zu `<p-ai>:11434` **nur von `p-panel`** (.7). Der Host erreicht die Brücke ohnehin (Entwicklung, Control Plane auf dem Host). **Projektzellen erreichen `p-ai` nicht.** Ein Betreiber kann einzelne Projektzellen mit `allowCells` benennen (Vorgabe: keine); die Regel nennt genau eine Quell- und eine Zieladresse und einen Port. (Die Oberfläche bietet diese Einstellung noch nicht an: Nachrüstung, wenn ein Kunde sie braucht.)
- **Hinaus:** Egress-Modus `strict` mit **leerer** Liste, auch DNS ist zu. Während eines `ai.model.pull` öffnet nexusd genau `registry.ollama.ai:443` und den Objektspeicher, auf den die Registry mit `307` weiterleitet (`dd20bb891979d25aebc8bec07b2b3bbc.r2.cloudflarestorage.com:443`, Cloudflare R2; am 2026-11-26 gegen die echte Registry geprüft), als **IP-Regeln** (einmal aufgelöst) und pinnt dieselben Adressen in der `/etc/hosts` der Zelle; danach, auch bei Fehlern, schließt nexusd beides wieder. Die Installation selbst braucht den Standard-Egress einmalig (Debian-Pakete, GitHub-Release), danach ist die Zelle zu.
- Die Gast-API der Zelle ist aus. `p-ai` ist, wie jede Plattformzelle, nicht port-isoliert; die Sperre gegen Projektzellen leistet die nftables-Regel „kein neuer Fluss in das Zellennetz außer von den genannten Plattformzellen“, und `p-ai` selbst darf (anders als `p-edge` und `p-ssh`) **keine** Verbindung in das Zellennetz öffnen.

### 5. Die Control Plane: Treiber statt Skript

`NexusdAiRuntimeDriver` (Muster `Hosting\Platform`) ersetzt den `ProcessAiRuntimeDriver`; `FakeAiRuntimeDriver` bleibt für Tests (Ollama wird in Tests nie gestartet). `scripts/ai-runtime.sh`, der Pfad `NEXUS_AI_RUNTIME_HELPER` und jede sudo-Anbindung entfallen. Der Anbieter `ollama` ohne eigene Adresse löst zur Adresse auf, die nexusd für `p-ai` meldet (`NEXUS_AI_OLLAMA_URL` überschreibt nur noch für einen selbst betriebenen Ollama). Lokale Modelle werden über `ai.model.pull|delete` geladen und entfernt, nicht mehr über HTTP an Ollama (die Zelle hätte dafür keinen Weg ins Internet).

Aus dem ersten Entwurf bleiben: der Abschnitt **Einstellungen → Lokale KI** (ab Werk aus), die Sperren `ai.runtime_disabled` und `ai.runtime_not_ready` für lokale Modell-Operationen, die Karte mit Installieren/Entfernen als Aufträge, Handbuchseite und Tests.

## Verworfene Alternativen

- **Ollama auf dem Host mit systemd-`MemoryMax`:** Grenzen ohne Zelle, aber Parser und Gewichte mit Host-Rechten, ein Helfer als root; bricht ADR-0003 und ADR-0014.
- **Ollama in einer Projektzelle oder als Dienst eines Kunden:** vermischt Betreiber- und Kundenressourcen, kein fester Platz in der Netzmatrix.
- **Installation per `curl | sh` (offizielles Installationsskript):** lädt und führt unbekannten Code mit Root-Rechten der Zelle aus; die Prüfsumme gilt dann nicht dem, was läuft.
- **Dauerhaft offenes Egress oder `OLLAMA_HOST=0.0.0.0` mit Firewall allein:** ein Fehler in einer Regel öffnet dann die ganze Zelle; strikt-zu mit Fenster ist die einfachere Aussage.
- **Namen statt Adressen im Egress:** nftables kennt keine Namen; die Auflösung erfolgt einmal je Pull und wird gepinnt.

## Folgen

- Neuer Betreiberaufwand: RAM und Platte der Zelle müssen zum Server passen (Handbuch „KI verwalten“).
- **Nicht auf einem echten Host erprobt.** Offen bis zum Host-Test: Start von Ollama in der Zelle ohne Grafikkarte, tatsächliche Redirect-Hosts weiterer Modelle (die Registry kann den Speicherort ändern; dann scheitert der Pull mit `ai.model_pull_failed`, und der Host-Test nennt den neuen Namen), Verhalten von `limits.memory` bei Modellen größer als das Limit (Ollama beendet sich, der Dienst startet neu), Verkleinern der Platte unter den belegten Platz (Incus verweigert).
- **Prüfpunkt für Fable (Sicherheit):** (1) Modelle kommen aus dem Internet und werden von Ollama geparst: Isolation der Zelle (kein Zugang für Projektzellen, Egress zu), (2) Lieferkette: Prüfsumme der Release-Datei, Pflege der Tabelle, (3) die Cloudflare-R2-Adressen gehören mehreren Kunden, (4) Cell-Egress-Fenster während eines Pulls, (5) Modellnamen-Muster.
- Die Tabelle der Prüfsummen ist Quelltext: ein neues Ollama-Release braucht eine Änderung an nexusd (bewusst).
