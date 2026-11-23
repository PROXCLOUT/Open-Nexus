# ADR-0001: Distribution statt Panel

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Quelle | Gesamtkonzept Kap. 0.2, 3, 18 |

## Kontext

Blueprint und Concept v1.0 beschreiben ein Panel auf Debian/Ubuntu. Jede Installation driftet (Pakete, Kernel, Handgriffe). OS-Upgrades werden Risikoprojekte; Supportfälle sind nicht reproduzierbar.

## Entscheidung

OpenNexus wird als **eigenes Betriebssystem-Image** ausgeliefert (unveränderlich, signiert, A/B-Updates), nicht als Installationspaket auf Fremd-OS.

## Alternativen

- Panel-Paket auf Debian/Ubuntu (verworfen: gibt Kernargument auf)
- Proxmox als Pflicht-Unterbau (verworfen: zwei Distributionen, zwei Update-Zyklen)

## Konsequenzen

+ Kontrollierte Lieferkette, Rollback, kein Drift  
− Aufwand Kernel/Treiber/Hardware-Vielfalt  
− Rescue-Installer und Image-Pipeline sind Pflichtarbeit ab Stufe 0  
