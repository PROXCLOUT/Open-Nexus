# Architektur

Wie die Teile von OpenNexus OS zusammenspielen: Oberfläche, API, Verwaltung, Agent, Zellen und Ereignisse.

> Stand: verfügbar (Entwicklungsstand) für Control Plane, API, Agent mit Fake-Backend und die Oberfläche. Stand: auf der Test-VM erprobt für Incus-Zellen und die Caddy-Edge; das Basis-Image ist geplant (Stufe 0).

## Worum geht es?

Dieser Abschnitt richtet sich an technische Admins. Er erklärt, welche Schicht was tut und warum sie so getrennt ist. Die Grundlage ist das [Gesamtkonzept](../../vision/gesamtkonzept-volltext.md), Kapitel 4 bis 8, und die [Architekturübersicht](../../architecture/overview.md).

## Die Schichten

```text
┌──────────────────────────────────────────────────────────────────┐
│  Clients                                                         │
│  Panel (Vue 3)  ·  CLI nexus (Go)  ·  Ihre Programme             │
└───────────────┬──────────────────────────────────────────────────┘
                │  ausschließlich öffentliche REST-API /api/v1
                ▼
┌──────────────────────────────────────────────────────────────────┐
│  Control Plane (PHP 8.4, Symfony)                                │
│  Rechte · Pläne · Jobs · Audit · Ereignisse · Benachrichtigung   │
│  Reconciler (Soll/Ist) · Update-Prüfung · Wartungsfenster        │
│  Datenbank: PostgreSQL (Produktion), SQLite (Entwicklung)        │
│  Job-Queue: PostgreSQL über Messenger, kein Redis                │
└───────────────┬──────────────────────────────────────────────────┘
                │  signierte, typisierte Operationen (Ed25519)
                │  je Node über WireGuard, lokal über Unix-Socket
                ▼
┌──────────────────────────────────────────────────────────────────┐
│  nexusd (Go) – je Node eine Instanz, einziger privilegierter     │
│  Prozess. Keine Shell, keine freien Befehle, feste Operationen.  │
│  Backends: fake (Entwicklung), incus (Test-VM)                   │
└───────────────┬──────────────────────────────────────────────────┘
                │
                ▼
┌──────────────────────────────────────────────────────────────────┐
│  Zellen (je Umgebung eine)                                       │
│  Services (Website · App · Datenbank · Katalog) · Netz · Daten   │
│  Eigene Container-Engine je Zelle, eigene Limits                 │
└──────────────────────────────────────────────────────────────────┘
```

## Was jede Schicht tut

| Schicht | Aufgabe | Was sie nicht darf |
|---|---|---|
| **Panel und CLI** | Anzeigen, Eingaben, Bestätigungen. | Keine versteckten Endpunkte, kein direkter Zugriff auf die Datenbank. |
| **Control Plane** | Entscheidet, was sein soll, prüft Rechte, speichert, stößt Aufträge an. | Keine Shell-Befehle, nie als root, startet keine Prozesse. |
| **nexusd** | Führt genau die festen Operationen aus, prüft zweite Signaturen selbst. | Keine freien Befehle, nimmt keine Befehle entgegen, die nicht im Vertrag stehen. |
| **Zellen** | Führen die Anwendungen aus. | Haben keinen Zugriff auf andere Zellen oder den Host. |

Die Trennung hat einen Grund: Eine Schwachstelle in der Oberfläche soll nicht direkt auf dem Server wirken. Der Weg vom Klick zum Host führt immer über die Control Plane und über nexusd, und nexusd prüft die Signatur selbst.

## Der Weg einer Aktion

Ein Beispiel: Ein Entwickler startet ein Deployment.

```text
1. Panel oder CLI sendet POST /services/{id}/deployments   (mit Bearer-Token)
2. Control Plane prüft Token, Rolle, Fähigkeit und Rahmen des Abonnements
3. Control Plane legt einen Auftrag (Job) an und antwortet mit 202 und Location
4. Der Worker bearbeitet den Auftrag in Schritten, jeder Schritt mit einer eindeutigen Anfrage-ID
5. nexusd erhält eine signierte Operation (workload.deploy), prüft Signatur und Operation
6. nexusd führt sie im Backend aus und meldet das Ergebnis zurück
7. Der Auftrag endet mit Erfolg oder Fehler. Beides landet im Protokoll mit derselben Anfrage-ID
```

Wiederholbare Fehler (nexusd nicht erreichbar, Server-Fehler) werden bis zu dreimal wiederholt. Alle anderen Fehler beenden den Auftrag sofort.

## Ereignisse und Protokoll

Jeder wichtige Vorgang erzeugt ein Ereignis. Aus den Ereignissen entstehen Benachrichtigungen, ausgehende Webhooks und Auslöser für Automatisierungen. Dasselbe Ereignis ist überall gleich. Die Schlüssel stehen im [Ereigniskatalog](../../../contracts/events.md).

Das Protokoll (Audit) ist eine Kette. Control Plane und nexusd schreiben jeweils eine eigene, verknüpfte Kette, die sich prüfen lässt. Details: [Protokoll und Audit](../admin/protokoll-und-audit.md).

## Der Reconciler

Die Datenbank beschreibt, was laufen soll. Der Reconciler läuft regelmäßig, fragt den Ist-Zustand ab und vergleicht. Er meldet Abweichungen als `cell.drift`. Er korrigiert nicht selbst. Das entscheidet ein Mensch.

## Ports (lokale Entwicklung)

| Dienst | Adresse |
|---|---|
| nexusd | `127.0.0.1:7701` (Produktion: Unix-Socket `/run/nexusd/nexusd.sock`) |
| Control Plane | `127.0.0.1:8080` |
| Oberfläche (Vite) | `127.0.0.1:5173` |

## Gut zu wissen

- Workloads überleben die Control Plane. Fällt die Verwaltung aus, laufen Websites und Mail weiter ([Grundsatz 6](../../vision/principles.md)).
- Das Host-System ist unveränderlich. Es gibt keine Paketinstallation und keine Handkonfiguration auf dem Host ([Grundsatz 7](../../vision/principles.md)).
- Vertrag und Code bleiben synchron. Ein Test prüft, dass jede Operation im Vertrag steht und umgekehrt.

## Weiterlesen

- [Sicherheitsmodell](sicherheitsmodell.md)
- [Mehrere Server](mehrere-server.md)
- [Verträge](../../../contracts/README.md), insbesondere [nexusd-Operationen](../../../contracts/nexusd-ops.md)
- [Komponenten](../../../components/control-plane/README.md) und [nexusd](../../../components/nexusd/README.md)
