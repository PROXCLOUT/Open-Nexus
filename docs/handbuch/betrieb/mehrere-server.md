# Mehrere Server

Wie mehrere Server zu einem Verbund werden, wie Rollen, Platzierung und Umzug funktionieren und was Multi-Node im Ziel bedeutet.

> Stand: verfügbar (Entwicklungsstand) für Beitritt, Rollen, Platzierung, Leeren und Umzug über das Fake-Backend. Replikation und automatischer Failover sind geplant (Stufe 5). Echte Zellen auf Incus laufen auf der Test-VM (ein einzelner Server).

## Worum geht es?

Ein Verbund besteht aus mehreren Servern, auf denen Zellen laufen. Jeder Server hat einen eigenen Agenten (nexusd), und die Control Plane spricht mit jedem einzeln. Ein Server ist eine Vertrauensgrenze, und die Verbindung läuft über ein eigenes WireGuard-Netz.

## Die Verbindung

- **Ein Agent je Server.** Die Control Plane hat für jeden Server eine eigene nexusd-Verbindung.
- **WireGuard-Netz.** Verwaltungsverkehr läuft nur über dieses Netz. nexusd lauscht dort und nicht öffentlich.
- **Identität.** Jeder Server hat einen Ed25519-Schlüssel. Er wird beim Beitritt gepinnt. Weicht er ab, bleibt der Server im Status „joining“.
- **Kein SSH.** Der Beitritt erfolgt über einen einmaligen Token ([Server verbinden](../admin/server-verbinden.md)).

## Rollen

| Rolle | Aufgabe |
|---|---|
| `web` | Websites und Anwendungen. |
| `mail` | Mailzelle (Stufe 3). |
| `db` | Datenbanken. |
| `backup` | Sicherungsziel. |
| `build` | Wegwerf-Zellen für Builds. |
| `ai` | Lokale KI-Modelle (Stufe 4). |

Ein Server kann mehrere Rollen tragen. Die Rolle entscheidet über das passende Erweiterungs-Image, nicht über Pakete. Ein Web-Server enthält keine Mail-Software, ein Mail-Server keine Build-Werkzeuge ([Festung 4.4](../../vision/festung-build-store.md)).

## Platzierung

Ein neues Abonnement landet auf einem Server mit der passenden Rolle, der **online** ist und die wenigsten Zellen trägt. Die Platzierung ist eine Entscheidung der Control Plane, die Sie später ändern können.

## Leeren und Umziehen

**Leeren (drain)** verschiebt alle Abonnements eines Servers auf andere Server mit passender Rolle. Der Server wechselt dann auf „draining“ und nimmt keine neuen Abonnements auf.

**Umzug** eines Projekts funktioniert so:

```text
Quell-Server                                   Ziel-Server
    │
    ├─ snapshot.create       (konsistenter Stand)
    ├─ cell.export           (Einmal-Token, 1 h gültig, nur WireGuard)
    │         ───────────── Datenstrom ─────────────►
    │                                             ├─ cell.import
    │                                             ├─ workload.deploy, route.set
    │                                             └─ Gesundheitsprüfung
    ├─ Zelle bleibt bis zur Bestätigung erhalten
    ▼
Route umgeschaltet ──► Quelle wird danach entfernt
```


## Verfügbarkeit

- Fällt ein Server aus, sind seine Dienste nicht erreichbar, bis er wieder da ist. Es gibt im heutigen Stand keine automatische Verlagerung.
- Automatische Verlagerung, Replikation und Failover sind Stufe 5. Das Ziel lautet: „Node-Ausfall ohne Datenverlust überstanden“.
- Der Status **offline** wird nach drei verpassten Abfragen gesetzt. Ein Alarm geht an den Betreiber.

## Gut zu wissen

- Mehrere Server brauchen mehr Sorgfalt bei Updates. Plan und Wartungsfenster gelten für jeden Server einzeln. Siehe [Updates und Wartung](../admin/updates-und-wartung.md).
- Der lokale Server ist der Ort, an dem die Control Plane läuft. Er lässt sich nicht leeren oder entfernen.
- Ein neuer Server muss die Basisprüfung bestehen, bevor er Kundenarbeit annimmt.

## Wenn etwas nicht klappt

| Zustand | Ursache | Nächster Schritt |
|---|---|---|
| `node.offline` mit `key_mismatch` | Der Schlüssel passt nicht zum registrierten Server. | Prüfen Sie, welcher Server beigetreten ist. Nicht ignorieren. |
| `node.not_empty` (409) | Der Server hat noch Zellen. | Leeren Sie ihn zuerst. |
| `node.no_target` (409) | Kein Ziel mit passender Rolle. | Fügen Sie einen Server mit der Rolle hinzu. |
| `node.role_missing` (422) | Die gewünschte Rolle fehlt. | Wählen Sie eine Rolle, die der Server trägt. |
| `cell.drift` | Soll und Ist weichen ab. | Prüfen Sie die Zelle, der Abgleich korrigiert nicht selbst. |
