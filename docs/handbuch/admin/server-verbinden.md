# Server verbinden

So nehmen Sie einen weiteren Server (Worker) in Ihren Verbund auf. Es braucht keinen SSH-Zugang und kein VPN.

> Stand: Code vollständig, aber **gesperrt**: Die Funktion bleibt ausgeschaltet (`node.multi_disabled`), bis Sie nach dem Zwei-Server-Test den Schalter setzen (siehe [Freischalten](#freischalten-erst-nach-der-abnahme)). Ein echter Lauf mit zwei Servern steht aus. Entwurf und Gründe: [ADR-0029](../../decisions/adr-0029-multi-node-sicher.md).

## Worum geht es?

Ein Server ist ein Rechner, auf dem Zellen laufen. Viele Hosting-Panels verbinden sich mit Servern per SSH und speichern dafür Schlüssel. OpenNexus OS macht das anders ([ADR-0003](../../decisions/adr-0003-agent-not-ssh.md), [ADR-0029](../../decisions/adr-0029-multi-node-sicher.md)):

- Der Hauptserver (mit dem Panel) verbindet sich zum Worker, nie umgekehrt. Der Worker hat **keine Zugangsdaten** zum Hauptserver.
- Die Verbindung ist TLS 1.3 mit beidseitiger Schlüsselprüfung und **nur** dem Austausch `X25519MLKEM768` (hybrid, gegen späteres Entschlüsseln). Es gibt keine Zertifizierungsstelle und keinen Rückfall auf Schwächeres.
- Ein Server wird **nur mit Ihrer zweiten Signatur** (Passkey eines Genehmigers) aufgenommen. Ein bloßes Token genügt nie.

## Der Beitritt in Schritten

```text
Panel: Server anlegen -> Beitrittsdatei (einmalig, läuft ab)
    │  Datei auf den neuen Server bringen (chmod 600)
    ▼
Neuer Server: sudo bash install.sh --join /root/opennexus-join
    │   erzeugt Schlüssel, zeigt SEINEN Fingerabdruck, lauscht auf Port 7701 (nur für den Hauptserver)
    ▼
Panel (Assistent): erreicht den Server, prüft den Nachweis aus der Datei, zeigt den Fingerabdruck
    │   Status: Aufnahme ausstehend (pending_approval)
    ▼
Sie vergleichen beide Fingerabdrücke und geben mit dem Passkey frei (zweite Signatur)
    ▼
Server ist „online“; erst dann nimmt er Kundenarbeit an
```

## Schritt für Schritt

1. Öffnen Sie **System → Server** und wählen Sie **Server verbinden**.
2. Tragen Sie Namen, Rolle (für Kundenarbeit: **Web**) und die **öffentliche IP-Adresse** des neuen Servers ein (nur eine IP, kein Name; keine private oder Link-Local-Adresse). Das Panel erzeugt die **Beitrittsdatei** mit Ablauf (5 bis 60 Minuten, Standard 15). Das Token steht nur in dieser Datei und wird nur einmal angezeigt.
3. Bringen Sie die Datei auf den neuen Server (zum Beispiel `scp` mit Schlüssel) und setzen Sie `chmod 600`. Das Token gehört **nie** auf die Befehlszeile.
4. Installieren Sie auf dem neuen Server (frisches Debian 13):

   ```bash
   sudo bash install.sh --join /root/opennexus-join
   ```

   Der Installer prüft die Datei, **bevor** er etwas ändert (Format, Version, Ablauf, Adresse). Danach richtet er den Worker ein und zeigt den **Fingerabdruck dieses Servers** groß an. Notieren Sie ihn.
5. Der Assistent im Panel erreicht den Server und zeigt dessen Fingerabdruck. **Vergleichen Sie beide Fingerabdrücke Zeichen für Zeichen.** Der Weg der Beitrittsdatei ist ungeschützt; nur dieser Vergleich deckt eine Vertauschung auf. Stimmt er nicht überein: **nicht aufnehmen**, Server neu aufsetzen.
6. Geben Sie mit dem Passkey eines Genehmigers frei. Die Freigabeseite zeigt die Adresse und den Fingerabdruck, die Sie freigeben.
7. Der Server steht auf **online**. Prüfen Sie die Basisprüfung (alle Punkte grün, insbesondere `transport.hybrid_only` und `kernel.modules_blocked`). Erst danach nimmt er Kundenarbeit an.
8. Richten Sie auf dem Worker einen **Genehmiger dort** ein (`sudo opennexus approver add …`): zerstörende Aktionen auf dem Worker verlangen eine Freigabe an diesem Server, nicht am Hauptserver.

Firewall des Anbieters: Port **7701/TCP** des Workers muss vom Hauptserver aus erreichbar sein, von sonst niemandem.

## Freischalten (erst nach der Abnahme)

Die Funktion ist ab Werk aus. Nach dem Prüfpunkt (MN-26) und dem Zwei-Server-Test (`scripts/tests/multi-node-2vm.sh`, Kriterien A1 bis A13) schalten Sie sie ein:

1. In `/etc/opennexus-panel/panel.env` (liegt in der Zelle `p-panel`; bearbeiten mit `sudo incus file edit p-panel/etc/opennexus-panel/panel.env`) die Zeile `NEXUS_MULTI_NODE_ENABLED=1` eintragen. Sie fehlt standardmäßig; `RELAY_URL=http://127.0.0.1:7720` steht dort schon (der Installer schreibt es).
2. Die Control Plane neu starten (`sudo opennexus restart panel`).
3. Zurückstellen: Wert `0` und Neustart. Vorhandene Server bleiben; neue Dateien und Aufnahmen sind wieder gesperrt.

Solange der Schalter aus ist, antworten die Endpunkte mit `409 node.multi_disabled`, und es entsteht nichts.

## Status eines Servers

| Status | Bedeutung |
|---|---|
| **joining** | Die Beitrittsdatei ist erzeugt, der Server hat sich noch nicht gemeldet. |
| **pending_approval** | Der Server ist erreicht und geprüft; er wartet auf Ihre Freigabe (zweite Signatur). Noch keine Zellen. |
| **online** | Der Server ist betriebsbereit. |
| **offline** | Der Server antwortet nicht mehr. Nach drei verpassten Abfragen wechselt der Status. |
| **draining** | Der Server wird geleert. Keine neuen Abonnements werden platziert. |
| **quarantined** | Der Server ist isoliert. Siehe [Sicherheit](sicherheit.md). |
| **revoked** | Der Server ist gesperrt, das Panel verbindet sich nicht mehr. Siehe [Server sperren](server-sperren.md). |

## Platzierung

Ein neues Abonnement landet auf einem Server mit der Rolle **Web**, der online ist und die wenigsten Zellen trägt. Sie können ein Abonnement auf einen anderen Server umziehen.

## Leeren und Umziehen

**Leeren (Drain):** Der Server gibt alle Abonnements ab, damit Sie ihn warten können. Jedes Abonnement wird auf einen anderen passenden Server kopiert, dann wird das Original entfernt. Die Aktion läuft nach Plan-und-Bestätigen. Das Leeren schlägt fehl, wenn kein Ziel mit passender Rolle online ist.

**Umziehen eines Projekts:** Der Umzug läuft über einen Schnappschuss, eine kontrollierte Übertragung und das Anlegen auf dem Ziel. Die Daten laufen durch das Relay auf dem Hauptserver, nie direkt zwischen Workern: das Ziel meldet einen erwarteten Eingang an, das Relay liest die Quelle und schreibt ins Ziel, Größe und Prüfsumme prüfen Relay und Ziel. Stimmt etwas nicht, wird nichts übernommen (`transfer.integrity`), und das Original bleibt. Warten am Ziel schon acht Übertragungen, kommt `transfer.busy`: später erneut versuchen.

## Server aktualisieren

Zuerst aktualisieren Sie den **Hauptserver** (**System → Updates**). Danach jeden weiteren Server **einzeln**: **System → Server**, den Server wählen, **Auf Version des Hauptservers aktualisieren**. Der Server bekommt genau die Version, die der Hauptserver fährt, und startet neu. Nach dem Neustart liest das Panel die Basisprüfung sofort neu, nicht erst nach einer Stunde.

Liegt ein Server mehr als eine Stufe hinter dem Hauptserver (`apiLevel`), schickt ihm das Panel nur noch Abfragen und das Update (`node.api_skew` bei allem anderen). Aktualisieren Sie ihn dann zuerst.

## Schlüssel eines Servers tauschen

Wenn Sie den Schlüssel eines Servers erneuern wollen (etwa nach Wartung durch Dritte):

1. Auf dem Server: `sudo opennexus node rekey`. Der Befehl zeigt den alten und den **neuen Fingerabdruck**; nexusd startet neu. Ab jetzt ist der Server für den Hauptserver unbekannt (Alarm „Schlüssel weicht ab“, Status offline). Das ist gewollt.
2. Im Panel: **System → Server**, den Server wählen, **Neuen Schlüssel übernehmen**. Der Hauptserver fragt an der bekannten Adresse nach; der Server muss mit seinem **alten** Schlüssel bestätigen, dass der neue zu ihm gehört. Ein fremder Server unter der Adresse kann das nicht.
3. Der Server erscheint wieder zur **Aufnahme**: Fingerabdruck mit der Ausgabe aus Schritt 1 vergleichen, mit Passkey aufnehmen. Erst danach bekommt er wieder Arbeit; der alte Schlüssel wird auf dem Server gelöscht.

Der Tausch muss innerhalb von 24 Stunden abgeschlossen werden. Scheitert Schritt 2, ändert sich nichts; prüfen Sie den Server und [sperren](server-sperren.md) Sie ihn bei Verdacht.

Seit Phase 4 bekommt ein Server beim Tausch (und bei jedem neuen Beitritt) zusätzlich einen **ML-DSA-65-Schlüssel**: Der Fingerabdruck umfasst dann beide Schlüssel, und jede Verbindung zwischen Hauptserver und Server wird zusätzlich mit diesem Schlüssel bestätigt. Ältere Server bleiben klassisch, bis Sie den Schlüssel einmal tauschen; wir empfehlen das für jeden Server, der vor Phase 4 verbunden wurde.

## Adresse des Hauptservers ändert sich

Port 7701 eines Servers ist nur für die Adressen des Hauptservers offen. Ändern sich diese, auf **jedem** Server:

```bash
sudo opennexus node panel-address --set 198.51.100.9,2001:db8::9
```

Der Befehl prüft die Adressen, schreibt sie in `node.json` und lädt die Firewall neu. Ohne `--set` zeigt er die hinterlegten Adressen.

## Gut zu wissen

- Die Beitrittsdatei ist einmalig und läuft ab. Ein zweiter Versuch braucht eine neue Datei. Löschen Sie sie nach dem Beitritt (`shred -u`).
- Das Panel verbindet sich nur zur eingetragenen Adresse. Ändert sich die Adresse des Servers, erzeugen Sie eine neue Beitrittsdatei. Ändert sich die Adresse des **Hauptservers**, siehe unten „Adresse des Hauptservers ändert sich“.
- Der lokale Server, auf dem das Panel läuft, lässt sich nicht leeren oder entfernen.
- Die Basisprüfung prüft unter anderem: nur erwartete Ports offen, Image verifiziert, kein SSH-Dienst, Standard „alles zu“ ausgehend, Verwaltungsschnittstelle nur über den gesicherten Verbindungsweg (Port 7701, nur Hauptserver), `transport.hybrid_only`, kein WireGuard.
- Multi-Node mit Replikation und automatischem Failover ist geplant (Stufe 5). Siehe [Mehrere Server](../betrieb/mehrere-server.md).

## Wenn etwas nicht klappt

| Meldung | Ursache | Nächster Schritt |
|---|---|---|
| Der Installer meldet „abgelaufen“ oder „beschädigt“. | Die Datei ist älter als ihr Ablauf oder wurde verändert. | Erzeugen Sie im Panel eine neue Datei. Es wurde nichts verändert. |
| Der Assistent erreicht den Server nicht (`node.unreachable`). | Port 7701 ist in der Firewall des Anbieters zu, oder die Adresse stimmt nicht. | Port für den Hauptserver öffnen; bei falscher Adresse neue Datei erzeugen. Der Hauptserver wählt nie eine andere Adresse an. |
| Der Nachweis scheitert (`node.join_proof_failed`). | Die Datei gehört zu einem anderen Server, oder das Token ist verbraucht (höchstens fünf Antworten). | Neue Datei erzeugen. Bei unerwartetem Server nicht aufnehmen. |
| Die Schlüssel passen nicht (`node.pin_mismatch`). | Der Server hat einen anderen Schlüssel als aufgenommen. | Nicht freigeben; Server prüfen, bei Verdacht [sperren](server-sperren.md). |
| Der Server ist „offline“. | Netz, Strom oder der Dienst fehlt. | Prüfen Sie den Server vor Ort. Solange er offline ist, laufen dort keine Dienste neu an. |
| Das Leeren schlägt fehl. | Kein Zielserver mit passender Rolle. | Fügen Sie einen Server mit derselben Rolle hinzu. |

Weitere Zustände: [Fehlerbehebung](fehlerbehebung.md).

## Öffentliche Adresse eintragen

Auf der Seite eines Servers (**System → Server**, dann der Server) steht die Karte **Öffentliche Adresse**. Dort hinterlegen Sie die öffentliche IPv4- und IPv6-Adresse und den öffentlichen Hostnamen des Servers. Sie brauchen sie für **Mail und DNS**; Webseiten laufen über den Cloudflare Tunnel und brauchen sie nicht. Private und reservierte Adressen (zum Beispiel 192.168.x.x, 10.x.x.x, 100.64.x.x) lehnt das System ab, die Änderung steht im Protokoll (`node.public_address.changed`).

- **Prüfen** vergleicht per DNS, ob der Hostname auf die Adresse zeigt (A/AAAA) und ob der Rückwärtseintrag (PTR) auf den Hostnamen lautet. Zeigt der Hostname bei Cloudflare auf Cloudflare-Adressen, steht der Eintrag auf „Proxy“; stellen Sie ihn auf „Nur DNS“.
- **Portweiterleitung:** Im Router TCP 25, 465, 587 und 993 an den Server weiterleiten (Mail), bei eigenem Nameserver zusätzlich TCP und UDP 53.
- **PTR:** Ihn setzt der Anbieter der IP-Adresse. Geht das nicht, nutzen Sie für ausgehende Mail ein Relay (siehe [Mail-Betrieb](mail-betrieb.md)).
- Ohne Eintrag gelten weiter die Umgebungsvariablen `NEXUS_PUBLIC_IPV4` und `NEXUS_PUBLIC_IPV6` (nur für den lokalen Server).
