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
- Ports unter 1024 und Ports der Plattform sind immer gesperrt. Möchten Sie eine bestimmte Nummer außerhalb des Bereichs (zum Beispiel einen festen Standardport), muss der Betreiber den Port für Sie vergeben.
- Wird der Server ausgesetzt oder die Umgebung gelöscht, sind die Ports geschlossen; sie öffnen sich wieder, wenn der Dienst wieder läuft.

## Grenzen

Wie viele Ports Sie freigeben dürfen, steht in Ihrem Abonnement unter **Limits** (`maxPublicPorts`, Standard 0). Ist das Limit erreicht, zeigt die Oberfläche das an; bitten Sie den Betreiber um mehr.

## Store-Vorlagen

Eine Vorlage aus dem Store kann Ports **vorschlagen** (zum Beispiel TCP 25565). Sie werden nach der Installation im Rahmen Ihres Limits freigegeben; was nicht passt, wird übersprungen, die Installation scheitert deshalb nie. Sie können den Port dann von Hand freigeben.

## Siehe auch

- [Temporäre Adresse ausstellen](temporaere-adresse.md) für Websites
- [Service-Einstellungen](service-einstellungen.md)
