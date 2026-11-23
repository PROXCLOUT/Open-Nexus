# Control Plane

Quelle: Gesamtkonzept Kapitel 8.

## Komponenten

| Komponente | Technik | Aufgabe |
|---|---|---|
| **Control Plane** | Symfony (modularer Monolith), PostgreSQL | Produktlogik, Rechte, Soll-Zustand, API, Jobs, Audit |
| **Reconciler** | Teil der Control Plane | Vergleicht Soll und Ist, korrigiert, meldet Drift |
| **Jobs** | Symfony Messenger auf PostgreSQL | Asynchron mit Status, Wiederholung, Idempotenz |
| **UI** | Vue 3 + TypeScript | Drei Sichten, ein Komponenten-Set |

Härte Grenze: PHP läuft **nie** als root. Geschäftslogik bleibt hier; privilegierte Arbeit nur in [`nexusd`](agent-nexusd.md).

**Kein RabbitMQ/Redis in der Control Plane:** `[Wahrscheinlich]` Wenige tausend Jobs/Tag — PostgreSQL als Queue reicht. Jeder Extra-Dienst muss gesichert und überwacht werden.

## Ressourcenmodell

```text
Organisation
└── Projekt                      ← Besitz-, Sicherheits-, Abrechnungsgrenze = Zelle(n)
    ├── Umgebung (Produktion / Staging / Vorschau)
    │   ├── Websites & Apps
    │   ├── Domains & Routen
    │   ├── Datenbanken
    │   ├── Postfächer
    │   ├── Speicher
    │   ├── Geplante Aufgaben
    │   └── Sicherungen
    ├── Team & Rechte
    └── Verknüpfungen (Dateien, Aufgaben, Verträge, Rechnungen)
```

## Rollen und Fähigkeiten

Rollen = Bündel aus Fähigkeiten (lesen, Secrets lesen, deployen, schreiben, löschen, verwalten), vergeben auf Organisation, Projekt, Umgebung oder Ressource.

Mitgeliefert: Inhaber, Admin, Entwickler, Redakteur, Buchhaltung, Nur-Lesen, Support (zeitlich begrenzt, protokolliert).

KI-Fähigkeiten (`ki.nutzen`, `ki.inferenz`, `ki.trainieren`, `ki.daten.freigeben`, `ki.gpu`, `ki.modell.verwalten`) folgen demselben Schema — siehe [platform/ai.md](../platform/ai.md).

## Komponente

[components/control-plane/README.md](../../components/control-plane/README.md)
