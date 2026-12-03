# Öffentliche Ports freigeben

So machen Sie einen TCP- oder UDP-Port Ihres Dienstes aus dem Internet erreichbar, zum Beispiel für einen Minecraft-Server.

> Stand: verfügbar (Entwicklungsstand, auf einem echten Host noch nicht geprüft). Ob Sie öffentliche Ports freigeben dürfen, hängt von Ihrem Abonnement ab: Im Standard ist die Funktion aus (Limit 0).

## Worum geht es?

Websites erreichen Besucher über Ihren Domainnamen (HTTP und HTTPS). Spieleserver und andere Dienste sprechen ein eigenes Protokoll auf einem eigenen Port. Dafür gibt es **öffentliche Ports**: Ein Port des Servers leitet Verbindungen an einen Port in Ihrem Dienst weiter. Ihr Dienst sieht dabei die echte Adresse des Spielers.

## Schritt für Schritt

1. Öffnen Sie Ihren **Service** und scrollen Sie zur Karte **Öffentliche Ports**.
2. Klicken Sie auf **Port freigeben**.
3. Wählen Sie das **Protokoll** (Minecraft Java nutzt TCP, Minecraft Bedrock UDP).
4. Tragen Sie den **Port im Dienst** ein, auf dem Ihr Dienst lauscht (bei Minecraft 25565).
5. Lassen Sie den **öffentlichen Port** leer, dann bekommen Sie den nächsten freien Port des Betreibers (Standard 20000 bis 29999), oder wünschen Sie sich eine Nummer aus diesem Bereich.
6. Klicken Sie auf **Port freigeben**. Die Liste zeigt die Adresse `Servername:Port` mit einem Kopieren-Knopf; diese Adresse tragen Spieler ein.

Zum Schließen klicken Sie in der Liste auf **Schließen**. Wird der Dienst gelöscht, schließen sich seine Ports von selbst.

## Wichtig

- Ihr Dienst muss auf **allen Adressen (`0.0.0.0`)** lauschen, nicht nur auf `127.0.0.1`. Sonst kommt keine Verbindung an.
- Steht in der Liste nur eine Nummer ohne Servernamen, hat der Betreiber noch keinen öffentlichen Namen für den Server eingetragen. Fragen Sie ihn nach der Adresse.
- Als **Port im Dienst** sind die Ports der Plattform gesperrt (`port.target_forbidden`): 22, 80, 443, 3306, 5432, 6379, TCP 19000 bis 19999, TCP 40000 bis 59999 und der Web-Port Ihres Dienstes (er wird über Ihre Domain mit HTTPS und Schutzfilter ausgeliefert). Ein Spielserver braucht deshalb einen eigenen Port neben seiner Weboberfläche (UDP 19132 für Minecraft Bedrock ist erlaubt).
- Ports unter 1024 und Ports der Plattform sind als öffentliche Nummer immer gesperrt.
- Pro Absender-Adresse und Port sind höchstens 64 gleichzeitige Verbindungen und 30 neue Verbindungen je Sekunde möglich; mehr wird verworfen. Viele Spieler hinter einer gemeinsamen Adresse (zum Beispiel ein Schulnetz) teilen sich dieses Limit.
- **Die Adresse des Servers wird öffentlich bekannt.** Spieler verbinden sich direkt mit dem Server, nicht über Ihre Domain-Absicherung (Cloudflare, Schutzfilter der Website). Der Schutz einer Website gilt für einen freigegebenen Port nicht. Sichern Sie Ihren Spielserver selbst (Zugriffsliste, Passwörter, Updates). Möchten Sie eine bestimmte Nummer außerhalb des Bereichs (zum Beispiel einen festen Standardport), muss der Betreiber den Port für Sie vergeben.
- Wird der Server ausgesetzt oder die Umgebung gelöscht, sind die Ports geschlossen; sie öffnen sich wieder, wenn der Dienst wieder läuft.

## Grenzen

Wie viele Ports Sie freigeben dürfen, steht in Ihrem Abonnement unter **Limits** (`maxPublicPorts`, Standard 0). Ist das Limit erreicht, zeigt die Oberfläche das an; bitten Sie den Betreiber um mehr.

## Store-Vorlagen

Eine Vorlage aus dem Store kann Ports **vorschlagen** (zum Beispiel TCP 25565). Sie werden nach der Installation im Rahmen Ihres Limits freigegeben; was nicht passt, wird übersprungen, die Installation scheitert deshalb nie. Sie können den Port dann von Hand freigeben.

## Siehe auch

- [Temporäre Adresse ausstellen](temporaere-adresse.md) für Websites
- [Service-Einstellungen](service-einstellungen.md)
