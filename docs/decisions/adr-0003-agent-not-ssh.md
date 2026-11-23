# ADR-0003: Typisierter Agent statt SSH-Orchestrierung

| | |
|---|---|
| Status | angenommen |
| Datum | 2026-11-23 |
| Konfidenz | `[Wahrscheinlich]` |
| Quelle | Gesamtkonzept Kap. 8, 18.2 |

## Kontext

„Ansible/SSH zuerst, Agent später“ verdoppelt Orchestrierung und öffnet die klassische Panel-Lücke: Shell aus Benutzereingaben.

## Entscheidung

**nexusd** von Tag 1: einzige privilegierte Schnittstelle, signierte typisierte Operationen, keine freien Befehle. Kein SSH als Orchestrierungspfad. Break-Glass nur zeitlich begrenzt und auditiert.

## Alternativen

- SSH + Ansible zuerst (verworfen)
- Agent später nachziehen (verworfen: zweimal bauen)

## Konsequenzen

+ Kleinste privilegierte Angriffsfläche  
+ Eine Orchestrierungs-Semantik für Ein- und Mehr-Node  
− Mehr Vorarbeit in Stufe 0 (Agent-Grundgerüst vor Panel-Features)  
