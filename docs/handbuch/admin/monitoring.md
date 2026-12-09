# Monitoring: Auslastung des ganzen Servers

Das Monitoring zeigt Ihnen als Betreiber, wie stark der Server ausgelastet ist und wer wie viel verbraucht: nach Kunden, Abonnements, Projekten, Umgebungen und Services.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11-28). Auf dem echten Host sind die Werte erst nach dem Einspielen des neuen nexusd vollständig (Last, Platte je Umgebung, siehe „Platte je Umgebung“ unten).

## Worum geht es?

Sie öffnen **Monitoring** in der Seitenleiste unter **Mehr** (Tastenkürzel `g 1`). Der Bereich ist nur für Betreiber sichtbar und braucht die Fähigkeit `metrics.system.read`. Kunden sehen ihn nicht (die Schnittstelle antwortet ihnen mit 403); Betreiberrollen, die nur lesen dürfen, behalten ihn; nimmt ein Administrator einer Rolle diese Fähigkeit, sieht sie ihn nicht.

Es gibt zwei Reiter.

## Reiter „Server“

- Ganz oben wählen Sie **Alle Server** oder einen einzelnen Server.
- Fünf Karten zeigen **CPU, Arbeitsspeicher, Speicherplatz, Netzwerk (ein und aus zusammen) und Last** als große Zahl mit Veränderung seit Beginn des Zeitraums und Minigrafik. Ein Klick auf eine Karte öffnet den großen Verlauf.
- Den **Zeitraum** schalten Sie zwischen 1 Stunde, 24 Stunden, 7 Tagen und 30 Tagen um. Im großen Verlauf fahren Sie mit der Maus (oder dem Finger) über die Kurve und lesen den Wert zu jedem Zeitpunkt ab.
- Die Werte kommen vom Host selbst (`metrics.sample` von nexusd) und aktualisieren sich live alle 5 Sekunden.
- Darunter steht die **Kapazität je Server** für CPU, Arbeitsspeicher und Speicherplatz: ein Balken aus Systemreserve, zugeteilt (Summe der Limits aller Projekte) und frei, dazu eine Marke für das, was wirklich belegt ist. Zugeteilt, zuteilbar und belegt stehen als Zahlen darunter. Der Status steht immer als Wort und Symbol da, nie nur als Farbe.

## Reiter „Aufschlüsselung“

Die Tabelle zeigt **eine Ebene** der Hierarchie **Kunde → Abonnement → Projekt → Umgebung → Service**. Mit dem Pfeil hinter einem Namen gehen Sie eine Ebene tiefer; die Brotkrumen oben bringen Sie zurück.

Je Zeile sehen Sie:

| Spalte | Bedeutung |
|---|---|
| CPU | Prozent eines Kerns (100 % = ein Kern), darunter das Limit der Zeile |
| RAM | belegt / Limit, mit Balken |
| Platte | belegt / Limit, mit Balken (nicht je Service) |
| Netz ein / aus | Durchsatz je Sekunde (nicht je Service) |
| Anfragen | nur, wenn der Edge sie zählt, sonst ein Strich |
| Anteil am Server | wie viel Prozent der Kapazität des **ganzen Servers** die Zeile belegt |
| Verlauf | Minigrafik der gewählten Metrik |

Bedienung:

- **Sortieren:** Klick auf eine Spaltenüberschrift (nochmal = Richtung umkehren). Zeilen ohne Messwert stehen immer am Ende.
- **Filter:** sucht im Namen und in den übergeordneten Namen (Kunde, Abonnement, Projekt).
- **Nur die Top 10:** zeigt die zehn größten Verbraucher nach der gewählten Metrik.
- **Verlauf und Anteil von:** welche Metrik die Minigrafik, den Anteilsbalken und die Top-10-Reihenfolge bestimmt.
- **Zeile anklicken:** öffnet darunter die Verlaufsgrafiken der Zeile (wie im Reiter „Server“, mit Zeitraum und Live-Werten). Bei einem Kunden ist es die Summe seiner Abonnements.
- **Live-Modus:** aktualisiert die Tabelle alle 5 Sekunden.
- **Als CSV exportieren:** lädt die angezeigten Zeilen (und die in Löschung) als Datei; Zahlen in Grundeinheiten (Byte, Prozent), Punkt als Dezimaltrenner.

### Was zählt, was nicht: Objekte in Löschung

Alles, was gelöscht ist und auf die endgültige Entfernung wartet (Projekt, Umgebung, Abonnement in Wartezeit), erscheint **getrennt** unter „In Löschung“. Es zählt nicht in die Summen der Kunden und Abonnements, und nicht in den Top 10. In der Zeile des Kunden steht, wie viele Umgebungen deshalb nicht mitgezählt sind. Die Daten gelöschter Umgebungen belegen weiter Platz, bis Sie endgültig löschen ([Endgültig löschen](endgueltig-loeschen.md)).

### Platte je Umgebung

nexusd meldet die belegte Plattengröße je Zelle jetzt als **Größe der Dateien** (`du` in der Zelle, höchstens alle 10 Minuten je Zelle). Davor zeigte Incus auf btrfs nur den exklusiven Anteil, geklonte Zellen standen bei 16384 Bytes. Mit einem **älteren nexusd** ist der Wert deshalb **ungenau**; die Tabelle weist darauf hin. Neues nexusd einspielen (nur Betreiber mit sudo):

`sudo install -m 0755 components/nexusd/bin/nexusd /usr/local/libexec/opennexus/nexusd && sudo systemctl restart nexusd`

## Gut zu wissen

- Alle Werte sind Zahlen und Kennungen, nie Kundeninhalt; dafür braucht es keine Support-Freigabe.
- Die Messwerte werden alle 30 Sekunden erhoben und in drei Stufen aufbewahrt (15 Sekunden für 2 Tage, 5 Minuten für 30 Tage, 1 Stunde für 13 Monate). Lange Zeiträume werden auf dem Server verdichtet, damit die Seite schnell bleibt.
- Schwellwerte für Warnung und Kritisch stellen Sie unter Einstellungen › Auslastung ein.
- Technische Beschreibung: [contracts/metrics.md](../../../contracts/metrics.md), Schnittstelle `GET /metrics/monitoring`.
