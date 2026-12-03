# Öffentliche Ports von Diensten

Stand: umgesetzt im Entwicklungsstand (Mock- und Fake-getestet), **auf echtem Host ungetestet**. Vertrag: [nexusd-ops.md](../../contracts/nexusd-ops.md) (`port.set`, `port.delete`, `port.list`) und [openapi.yaml](../../contracts/openapi.yaml) (`/services/{serviceId}/ports`).

Die Edge (Caddy in `p-edge`) leitet nur HTTP und HTTPS nach Hostnamen weiter. Rohe Protokolle (Minecraft, ein eigener TCP- oder UDP-Dienst) brauchen einen eigenen Host-Port. Ein Kunde gibt dafür einen Port seines Dienstes frei.

## Wirkungsweise

```
Spieler → <Host>:20000 (tcp) → nftables DNAT → <Adresse der Projektzelle>:25565
```

- **Mechanismus: nftables-DNAT, kein Incus-Proxy-Gerät.** nexusd besitzt die Tabelle `inet opennexus_ports` (siehe `node.ports.set`); jeder Port ist eine DNAT-Regel mit der Rolle `service`. Gründe gegen ein Proxy-Gerät (`listen=tcp:0.0.0.0:<p>`): Ein lauschender Socket auf dem Host braucht eine Annahmeregel in der Tabelle `inet opennexus_host` (`policy drop`, gehört `scripts/host-setup.sh`, nexusd darf sie nicht ändern); er verbirgt die echte Client-Adresse (Einbruchsabwehr, Sperrlisten im Spiel); jeder Port kostet einen Prozess. Mit DNAT bleibt die Host-Tabelle unberührt, und es ist genau das offen, was in der Liste steht.
- Die Weiterleitungstabelle der Zellen lässt nur Flüsse mit der Marke dieser Tabelle in die Brücke (nach den Quarantäneregeln). Eine Zelle in Quarantäne bleibt abgeschnitten.
- Die Liste liegt in `<state-dir>/ports.json` (Feld `servicePorts`) und wird beim Start geladen und wie ein neuer Aufruf geprüft. `node.ports.set` (Plattformports) und `port.*` (Dienstports) verwerfen einander nie und dürfen keine gemeinsame Nummer belegen (`port.in_use`, 409).
- `cell.purge` schließt zuerst die Ports der Zelle: Die Adresse kann neu vergeben werden, eine veraltete Regel würde sonst die Ports einer fremden Zelle veröffentlichen.
- Nur IPv4 (das Zellennetz hat kein IPv6). `from` (IPv4-Netze) ist in nexusd vorhanden, die Control Plane nutzt es noch nicht.

## Gesperrte Ports

Immer `ports.forbidden` (nexusd) bzw. `422 port.reserved` (API): alle Ports unter 1024, 7700–7799 (nexusd, Entwicklungsstack), 18000–18999 (Tunnel-Ursprung), 20241, 5173, 2222 (SSH-Gateway-Standard), 3306 und 5432 (Datenbankfreigaben). Die Liste steht zweimal im Code (`ops.reservedPublicPort`, `ServicePorts::reserved`); nexusd hat das letzte Wort. Keine Bereiche, keine Platzhalter: ein Port je Aufruf, nur `tcp` und `udp`.

## Vergabe und Limits (Control Plane)

- Tabelle `service_ports` (Dienst, Protokoll, öffentlicher Port, Zielport, Name, Zeit) ist der Soll-Zustand; `GET/POST /services/{id}/ports`, `DELETE /services/{id}/ports/{portId}`. Capabilities `service.read` und `service.manage`; nicht für Datenbanken (`422 port.service_invalid`, die haben ADR-0024).
- Limit `maxPublicPorts` je Abonnement (und je Projekt, wenn es ein eigenes Limit hat), **Standard 0 = Funktion aus**, `409 limit.exceeded`. Der Einzelbetrieb setzt es auf praktisch unbegrenzt.
- Bereich für Kunden: Einstellung `ports.public` `{portMin, portMax}` (Standard 20000–29999; ungültige Werte fallen auf den Standard zurück). Ohne Wunschnummer vergibt das System die nächste freie Nummer des Bereichs auf dem Node (belegt sind auch die Datenbankfreigaben). Betreiber dürfen jede nicht gesperrte Nummer ab 1024 vergeben (zum Beispiel 25565). Eine Oberfläche für `ports.public` gibt es noch nicht.
- `host` / `address` der Antwort: öffentlicher Hostname, sonst öffentliche IPv4-Adresse des Nodes; ohne beides `null`.
- Die Freigabe ist synchron (kein Auftrag). Erst der Eintrag, dann `port.set`; scheitert der Node, wird der Eintrag zurückgenommen. Beim Schließen zuerst `port.delete`; ist der Node nicht erreichbar, bleibt der Eintrag.
- Audit-Ereignisse `service.port_opened` und `service.port_closed` (Protokoll, beide Ports, Umgebung).
- Beim Löschen eines Dienstes (auch beim Zurücksetzen der Umgebung) schließt `ServiceJobs::remove` zuerst seine Ports.

## Abgleich

`nexus:reconcile` (Schritt `ports`, `PortReconciler`, Muster `RouteReconciler`) vergleicht je Node `port.list` mit `service_ports`: fehlende oder abweichende Ports werden gesetzt (nach einem Neustart oder einer verlorenen Zustandsdatei, nach dem Verschieben einer Zelle auf einen anderen Node), nicht mehr gewollte geschlossen (gelöschter Dienst, verschobene Zelle). Gewollt sind nur Ports von Diensten eines aktiven Abonnements in einer nutzbaren Umgebung; ausgesetzte, gelöschte und isolierte Umgebungen halten keinen Port offen.

## Store-Vorlagen

Eine Vorlage kann `ports: [{name, protocol, targetPort, preferredPublicPort?}]` (höchstens 10) deklarieren. Nach der erfolgreichen Installation fordert `DeployRunner` sie mit den Rechten eines Kunden an: die Wunschnummer, wenn sie frei und im Bereich ist, sonst die nächste freie; nie erzwungen. Was nicht passt (Limit, Node nicht erreichbar), wird im Auftragsprotokoll als `port:<Name>` übersprungen, die Installation scheitert nie. Ein Update fragt erneut (idempotent). Nur Skript-Vorlagen.

## Offen

- Auf echtem Host ungetestet: DNAT von außen, UDP, Verhalten nach Neustart von Zelle und Host, Zusammenspiel mit der Einbruchsabwehr (`ips`).
- Die Basisprüfung `ports.expected` / `ports.platform_only` kennt die Dienstports noch nicht (sie lauschen nicht auf dem Host, DNAT erscheint nicht als Listener).
- Keine Obergrenze für Verbindungen oder Bandbreite je Port (DoS-Schutz auf Zellenebene offen).
- Quellfilter (`from`) und eine Oberfläche für den Bereich `ports.public` fehlen.
