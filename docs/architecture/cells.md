# Projektzellen — Isolationsmodell

Quelle: Gesamtkonzept Kapitel 6.

## Grundidee

Jedes Projekt bekommt eine **Zelle**: Incus-Instanz mit eigenem ZFS-Dataset, privatem Netz, CPU-/RAM-/IO-Limits und Benutzer-ID-Zuordnung.

`[Wahrscheinlich]` Incus verwaltet Systemcontainer und VMs über dieselbe API — „Container oder VM“ ist eine Einstellung, kein eigenes Produkt.

## Isolationsstufen

| Stufe | Technik | Für | Dichte |
|---|---|---|---|
| **Standard** | Unprivilegierter Systemcontainer | Vertrauenswürdige eigene Projekte | Hoch |
| **Gehärtet** | Kleine VM (eigener Kernel) | Fremder Code, Root-Wunsch, Compliance | Mittel |
| **Dediziert** | Volle VM, freies OS | Windows, Spezial-Kernel, „einfach ein Server“ | Niedrig |

Stufe wählbar und änderbar — Daten liegen auf dem Dataset, nicht in der Instanz.

## Workloads in der Zelle

| Workload | Ausführung |
|---|---|
| Statische Seite | Direkt vom Edge aus dem Dataset (keine laufende Zelle nötig) |
| PHP modern | FrankenPHP-Runtime, Worker-Modus |
| PHP Legacy (`.htaccess`) | Apache + PHP-FPM-Image |
| Node/Python/Go/Ruby | Dockerfile oder Auto-Erkennung → Container |
| Docker Compose | **Eigene** Engine in der Zelle |
| Datenbank | In der Zelle oder geteilte DB-Zelle |
| VM | Stufe „Dediziert“ |

## Zentraler Entscheid

Eigene Engine pro Projekt: ein Compose mit `privileged: true` kann höchstens die eigene Zelle beschädigen — nicht den Host und nicht Nachbarn.

**Kosten `[Geraten]`:** ca. 30–80 MB RAM Grundlast pro aktiver Zelle. Gegenmittel: leichte PHP-Zellen ohne Engine; Schlafmodus für Staging/Preview. **Stufe 0 misst das mit 100 Zellen.**

## ZFS-Vorteile pro Projekt

- Staging-Klon in Sekunden
- Snapshot vor jedem Deployment (Rollback Code **und** Daten)
- Inkrementelle Replikation / Node-Umzug
- Lokale Snapshots + verschlüsselter Export
