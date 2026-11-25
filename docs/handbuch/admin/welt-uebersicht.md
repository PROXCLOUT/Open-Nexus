# Welt-Übersicht und Lagezentrum

Die Welt ist Ihre Lagezentrale im Vollbild: Sie zeigt, woher Angriffe kommen, was sie treffen, wie es Ihren Servern geht und was als Nächstes Ihre Aufmerksamkeit braucht.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11). Alle Werte kommen aus echten Ereignissen der Plattform; erfundene Demo-Daten gibt es nur in Entwicklungsbauten (`?demo=1`). Die Herkunftsdaten brauchen einmal die lokale Geo-Datenbank (siehe unten).

## Worum geht es?

Ein Betreiber braucht einen Gesamtblick: Welche Server laufen, was greift sie an, wo ist es eng und was sagt die Plattform selbst dazu. Die Welt öffnen Sie über **Welt** in der Seitenleiste (`/world`). Sie ist ein eigenes Vollbild-Fenster ohne Seitenleiste; mit **Esc** kehren Sie zurück.

## Die fünf Ansichten

- **Lage:** Weltkarte mit den Herkunftsländern und Netzen (AS) der Angriffe, Kennzahlen (blockiert, erkannt, Sperren, Anmeldefehler, Malware, kritische Schwachstellen), die häufigsten Herkünfte, Auffälligkeiten und der Verlauf. Ein Klick auf eine Herkunft zeigt Ziele, häufigste Regeln und Adressen.
- **Infrastruktur:** Server, Projekte, Services, Domains, Sicherungen und KI-Anbieter als Graph mit Zählern je Knoten.
- **Sicherheit:** Befunde, Schwachstellen und Sperren in einer Liste mit Sprung in die Einzelansicht.
- **Kapazität:** CPU, Arbeitsspeicher und Speicherplatz je Server mit Live-Werten.
- **Gesundheit:** Überwachungen, Zertifikate und Sicherungen auf einen Blick.

Oben stellen Sie den Zeitraum ein (1 Stunde bis 30 Tage), filtern nach Art (WAF, Einbruchsabwehr, Anmeldung, Scanner, Malware) oder nach Server. Der Satz unter der Leiste fasst die Lage zusammen; nach einem Lagebericht zeigt er dessen ersten Satz.

## Woher die Daten kommen

Die Karte zählt nur, was wirklich passiert ist:

| Quelle | Wofür |
|---|---|
| WAF-Treffer | blockiert und erkannt, je Website und Regel |
| Einbruchsabwehr | verhängte Sperren (nur Betreiber) |
| Anmeldefehler | fehlgeschlagene und gesperrte Anmeldungen (nur Betreiber) |
| Scanner | WAF-Treffer der Kategorie „Scanner“ |
| Malware-Funde | Funde der Scans, ohne erlaubte Funde |
| Schwachstellen | offene kritische und hohe Befunde je Service |

Eine Quelle ohne Ereignisse zeigt eine Erklärung statt einer leeren Karte: „Noch keine Ereignisse“ nennt, woraus sich die Ansicht füllt.

## Länder und Netze: lokale Geo-Datenbank

Das Land und das Netz (AS) einer Adresse kommen aus der **lokalen** Datenbank DB-IP Lite. Beim Aufruf der Karte fragt die Plattform niemanden im Internet. Sie laden die Datenbank einmal pro Monat:

```
bin/console nexus:geoip:update
```

Der Befehl holt die Länder- und AS-Datei von db-ip.com, prüft und lädt sie in einem Zug (die alte Datenbank bleibt, bis die neue vollständig ist) und trägt den Monat ein. Er ist für den Zeitgeber gedacht: Er tut nichts, wenn der Monat schon geladen ist, und fragt höchstens zweimal am Tag nach. Ohne Netz laden Sie selbst heruntergeladene Dateien mit `--country-file=… --asn-file=…`. Unter **Einstellungen → Login und Sicherheit** (`geoip.enabled`) schalten Sie die Zuordnung ab; dann bleiben die Zähler je Ziel, nur die Herkunftsliste bleibt leer.

**Quellenangabe (Pflicht):** Die Lizenz CC BY 4.0 verlangt, dass die Quelle genannt wird. Die Karte zeigt deshalb immer „IP-Geolokalisierung: DB-IP Lite (CC BY 4.0), Karte: Natural Earth“. Entfernen Sie diese Zeile nicht, wenn Sie die Oberfläche anpassen.

## Datenschutz

- Die Karte enthält **keine IP-Adressen**, nur Land, Netz und Zahlen. Die Länderpunkte sind Landesmitten, keine Standorte von Personen.
- Kunden sehen nur Ereignisse auf ihren eigenen Websites und Services. Herkunftsgruppen mit weniger Anfragen als `threatMap.minGroupSize` (Standard 5) erscheinen gesammelt als „XX“.
- Adressen in der Herkunftsansicht sind maskiert (IPv4 als /24, IPv6 als /48). Betreiber sehen volle Adressen nur mit **Aufdecken**: Sie geben einen Grund an und bestätigen mit Ihrem Passwort; der Zugriff steht im Audit (`security.ip.unmasked`).
- Die **IP-Ansicht** (Land und Netz, WAF-Treffer, Sperren, Anmeldefehler, Einstufung und mögliche Aktionen wie Sperren, Entsperren, Vertrauen) ist nur für Betreiber, braucht einen Grund und frische Bestätigung und steht im Audit (`security.ip.viewed`). Sie zeigt nur, was innerhalb der Aufbewahrung der IP-Ebene liegt (`eventRetention.ipLevelDays`, Standard 14 Tage).

## Live-Strom

Das Feld **Live** rechts füllt sich ohne Neuladen. Der Server sendet Ereignisse als Server-Sent Events (`GET /security/live`). Damit er Sie nicht überrollt:

- Gleiche Regel von gleicher Herkunft auf gleichem Ziel innerhalb von 5 Sekunden wird zu einer Zeile „×N“ zusammengefasst.
- Pro Verbindung kommen höchstens `threatMap.liveMaxEventsPerSecond` (Standard 10) einzelne Ereignisse je Sekunde; der Rest wird gezählt, nicht gepuffert.
- Höchstens 3 gleichzeitige Verbindungen je Person.
- Nach einem Abbruch holt der Browser mit `Last-Event-ID` die verpassten Ereignisse der letzten 10 Minuten nach; Älteres meldet der Strom als „Lücke“.

Mit „Anhalten“ puffert die Oberfläche die Ereignisse, statt sie zu verlieren.

## Auffälligkeiten

Die Plattform vergleicht je Ebene die Ereignisse pro Stunde mit dem **Median der 7 Tage davor**. Eine Folge von Stunden über dem Dreifachen dieses Medians (mindestens 10) ist ein „Anstieg“ (bei Sperren eine „Sperrwelle“); ein Herkunftsland mit mindestens 10 Ereignissen, das in der Woche davor gar nicht vorkam, ist eine „Neue Herkunft“. Es ist reine Statistik ohne Modell. Die Erklärung dazu ist ein fester Satz; die Auffälligkeiten „Fehlerrate“ und „Kapazität“ des Vertrags erkennt diese Version noch nicht.

## Lagebericht mit KI

Der Lagebericht fasst die Lage in wenigen Sätzen zusammen und nennt zu jeder Aussage den Beleg (Herkunft, Ziel, Auffälligkeit), den Sie anklicken können. Er ist standardmäßig aus; Sie schalten ihn unter **Einstellungen → Login und Sicherheit → Lagebericht** ein.

- Das Modell bekommt **nur Zusammengefasstes**: Länder, Netze, Zahlen, Regeln, Ziele. Nie eine IP-Adresse, nie einen Pfad, nie ein Geheimnis. Das gilt auch für lokale Modelle.
- Belege schlägt das Modell nicht frei vor: Es nennt Zeilennummern, die Plattform schlägt sie nach. Erfundene Nummern fallen weg.
- Ohne KI (nicht erlaubt, kein Modell, keine Einwilligung, Anbieter nicht erreichbar) erzeugt die Plattform einen **regelbasierten Bericht** aus denselben Zahlen. Er ist als „Regelbasiert“ gekennzeichnet.
- Das Ergebnis bleibt `cacheMinutes` (Standard 15) gespeichert; „Neu erzeugen“ ist höchstens einmal pro Minute möglich.
- Der Bericht ändert nichts. Vorschläge laufen immer über die normale Oberfläche mit Bestätigung.

## Gut zu wissen

- Die Welt ist für Betreiber gedacht; Kunden sehen ihre eigene Lage unter Sicherheit.
- Fehlt eine Berechtigung oder ein Dienst, steht dort „Nicht verfügbar“ mit der Erklärung statt einer Fehlermeldung.
- Server und Zellen vergleicht die Plattform regelmäßig mit dem Soll (Abgleich); er meldet nur, die Korrektur entscheiden Sie.

## Wenn etwas nicht klappt

- **Die Herkunftsliste ist leer, aber es gibt Ereignisse:** Die Geo-Datenbank ist nicht geladen oder veraltet. Führen Sie `nexus:geoip:update` aus.
- **„Live“ bleibt auf „Daten folgen“ oder verbindet nicht:** Mehr als 3 Verbindungen offen, oder ein Proxy puffert den Strom. Der Server sendet `X-Accel-Buffering: no`; schalten Sie die Pufferung Ihres Proxys für diese Adresse ab.
- Abweichungen zwischen Soll und Ist erklärt [Fehlerbehebung](fehlerbehebung.md) unter „Zelle weicht ab“.
