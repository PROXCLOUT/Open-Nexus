# Server verbinden

So nehmen Sie einen weiteren Server in Ihren Verbund auf. Es braucht keinen SSH-Zugang.

> Stand: verfügbar (Entwicklungsstand) für den Beitrittsablauf und die Verwaltung der Server. Auf der Test-VM laufen echte Zellen mit Incus. Der Beitritt mehrerer Server ist bisher nur gegen das Fake-Backend getestet.

## Worum geht es?

Ein Server ist ein Rechner, auf dem Zellen laufen. Viele Hosting-Panels verbinden sich mit Servern per SSH und speichern dafür Schlüssel. OpenNexus OS macht das anders ([ADR-0003](../../decisions/adr-0003-agent-not-ssh.md)): Der neue Server meldet sich selbst an, über einen einmaligen Schlüssel. Es gibt keinen Shell-Zugang von außen und keinen gespeicherten Root-Schlüssel.

## Der Beitritt in Schritten

```text
Betreiber: Join-Token erzeugen (einmalig, läuft ab)
    │
    ▼
Neuer Server: nexusd join --panel <Adresse> --token <Token>
    │   erzeugt lokal Identität (Schlüssel) und WireGuard-Paar
    ▼
Panel prüft Token, verbraucht es (einmalig), legt den Server an (Status: joining)
    │   vergibt WireGuard-Adresse, speichert den öffentlichen Schlüssel
    ▼
Neuer Server richtet WireGuard ein, vertraut dem Panel
    │
    ▼
Panel fragt Identität über WireGuard ab und vergleicht den Schlüssel (Pinning)
    │  stimmt er überein?
    ├── nein ──► Server bleibt „joining“, Warnung „key_mismatch“
    ▼ ja
Server ist „online“, Meldung „Server beigetreten“
```

## Schritt für Schritt

1. Öffnen Sie **Server** und wählen Sie **Server verbinden** (die Beschriftung kann abweichen).
2. Legen Sie die Rolle des neuen Servers fest: **Web**, **Mail**, **Datenbank**, **Backup**, **Build** oder **KI**.
3. Das Panel erzeugt einen Join-Token mit Ablauf (Standard 60 Minuten) und einen Befehl. Beides wird nur einmal angezeigt.
4. Installieren Sie auf dem neuen Server das Image im Modus „Worker“ und führen Sie den Befehl aus.
5. Warten Sie, bis der Server auf **online** steht.
6. Prüfen Sie in der Basisprüfung, ob der Server alle Grundprüfungen besteht. Erst danach nimmt er Kundenarbeit an.

## Status eines Servers

| Status | Bedeutung |
|---|---|
| **joining** | Der Beitritt läuft oder wartet auf die Schlüsselprüfung. |
| **online** | Der Server ist betriebsbereit. |
| **offline** | Der Server antwortet nicht mehr. Nach drei verpassten Abfragen wechselt der Status. |
| **draining** | Der Server wird geleert. Keine neuen Abonnements werden platziert. |
| **quarantined** | Der Server ist isoliert. Siehe [Sicherheit](sicherheit.md). |

## Platzierung

Ein neues Abonnement landet auf einem Server mit der Rolle **Web**, der online ist und die wenigsten Zellen trägt. Sie können ein Abonnement auf einen anderen Server umziehen.

## Leeren und Umziehen

**Leeren (Drain):** Der Server gibt alle Abonnements ab, damit Sie ihn warten können. Jedes Abonnement wird auf einen anderen passenden Server kopiert, dann wird das Original entfernt. Die Aktion läuft nach Plan-und-Bestätigen. Das Leeren schlägt fehl, wenn kein Ziel mit passender Rolle online ist.

**Umziehen eines Projekts:** Der Umzug läuft über einen Schnappschuss, eine kontrollierte Übertragung über das WireGuard-Netz und das Anlegen auf dem Ziel. Die Übertragung ist nur über das interne Netz möglich.

## Gut zu wissen

- Der Join-Token ist einmalig. Ein zweiter Versuch braucht einen neuen Token.
- Der lokale Server, auf dem das Panel läuft, lässt sich nicht leeren oder entfernen.
- Die Basisprüfung prüft unter anderem: nur erwartete Ports offen, Image verifiziert, kein SSH-Dienst, Standard „alles zu“ ausgehend, Verwaltungsschnittstelle nur über das interne Netz.
- Multi-Node mit Replikation und automatischem Failover ist geplant (Stufe 5). Siehe [Mehrere Server](../betrieb/mehrere-server.md).

## Wenn etwas nicht klappt

| Meldung | Ursache | Nächster Schritt |
|---|---|---|
| Der Token ist ungültig (`jointoken.invalid`). | Er ist abgelaufen oder schon verbraucht. | Erzeugen Sie einen neuen Token. |
| Der Server bleibt auf „joining“ mit Schlüsselfehler. | Der Schlüssel des Servers stimmt nicht mit dem registrierten überein. | Prüfen Sie, ob der richtige Server beigetreten ist. Erzeugen Sie bei Zweifel einen neuen Token und entfernen Sie den alten Eintrag. |
| Der Server ist „offline“. | Netz, Strom oder der Dienst fehlt. | Prüfen Sie den Server vor Ort. Solange er offline ist, laufen dort keine Dienste neu an. |
| Das Leeren schlägt fehl. | Kein Zielserver mit passender Rolle. | Fügen Sie einen Server mit derselben Rolle hinzu. |

Weitere Zustände: [Fehlerbehebung](fehlerbehebung.md).

## Öffentliche Adresse eintragen

Auf der Seite eines Servers (**System → Server**, dann der Server) steht die Karte **Öffentliche Adresse**. Dort hinterlegen Sie die öffentliche IPv4- und IPv6-Adresse und den öffentlichen Hostnamen des Servers. Sie brauchen sie für **Mail und DNS**; Webseiten laufen über den Cloudflare Tunnel und brauchen sie nicht. Private und reservierte Adressen (zum Beispiel 192.168.x.x, 10.x.x.x, 100.64.x.x) lehnt das System ab, die Änderung steht im Protokoll (`node.public_address.changed`).

- **Prüfen** vergleicht per DNS, ob der Hostname auf die Adresse zeigt (A/AAAA) und ob der Rückwärtseintrag (PTR) auf den Hostnamen lautet. Zeigt der Hostname bei Cloudflare auf Cloudflare-Adressen, steht der Eintrag auf „Proxy“; stellen Sie ihn auf „Nur DNS“.
- **Portweiterleitung:** Im Router TCP 25, 465, 587 und 993 an den Server weiterleiten (Mail), bei eigenem Nameserver zusätzlich TCP und UDP 53.
- **PTR:** Ihn setzt der Anbieter der IP-Adresse. Geht das nicht, nutzen Sie für ausgehende Mail ein Relay (siehe [Mail-Betrieb](mail-betrieb.md)).
- Ohne Eintrag gelten weiter die Umgebungsvariablen `NEXUS_PUBLIC_IPV4` und `NEXUS_PUBLIC_IPV6` (nur für den lokalen Server).
