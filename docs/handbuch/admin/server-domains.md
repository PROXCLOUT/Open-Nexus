# Domain mit dem Server verbinden

So verbinden Sie eine eigene Domain mit einem Server, damit Ihre Kunden und Sie temporäre Adressen wie `kiwi-meinprojekt.apps.example.com` ausstellen können.

> Stand: verfügbar (Entwicklungsstand) für das Verbinden, die Gesundheitsprüfung und die temporären Adressen. Der Lauf mit echtem Cloudflare und echtem Edge ist noch nicht abgenommen.

## Worum geht es?

Eine **Server-Domain** ist eine Domain, die Ihnen gehört und die Sie mit einem Server verbinden. Unterhalb dieser Domain vergibt das System **temporäre Adressen**: `<dienst>-<projekt>.apps.example.com` (außerhalb der Produktion `<dienst>-<umgebung>-<projekt>`). Wer selbst eine Adresse ausstellt, bekommt einen Zufallsnamen wie `blue-fox-4f2a` oder wählt einen eigenen. Jeder neue Service bekommt so automatisch eine erreichbare Adresse, und Sie können weitere für Tests oder Vorschauen ausstellen, mit oder ohne Ablaufdatum.

## Was ist ein Platzhalter und warum nur eine Ebene?

Ein **Platzhalter** (englisch Wildcard) ist ein DNS-Eintrag `*.apps.example.com`. Das Sternchen steht für **einen** beliebigen Namen: `kiwi-meinprojekt.apps.example.com` passt, `a.b.apps.example.com` nicht. Dazu gehört ein **Platzhalter-Zertifikat**, damit alle diese Adressen ein gültiges Schloss im Browser bekommen, ohne dass für jede Adresse ein eigenes Zertifikat bestellt werden muss.

Warum nur eine Ebene? Cloudflare und die meisten Zertifikate decken mit einem Platzhalter **genau ein** Namensstück ab. Eine Adresse mit zwei Ebenen davor (`shop.shop.nexus.localhost`) bekäme dort kein gültiges Zertifikat. Darum sind die Adressen immer einstufig: `<name>.<Ihre Server-Domain>`; bei den automatischen Adressen ist der Name `<dienst>-<projekt>` in einem Stück. Ist er vergeben oder länger als 63 Zeichen, wird er gekürzt und um die letzten 6 Zeichen der Dienst-ID ergänzt.

## Eine Ebene unter der Basisdomain

Die Basisdomain des Servers (bei der Installation `--domain`, z. B. `example.com`) und alles darunter gehört der Plattform. Eine Ausnahme gibt es: Die Server-Domain darf **genau eine Ebene** darunter liegen, also `apps.example.com`. Das System lehnt sie ab, wenn

- sie der Panel-Host oder die Basisdomain selbst ist oder tiefer liegt (`a.b.example.com`): `domain.reserved`;
- ein Projekt den Kurznamen `apps` hat: `serverdomain.slug_in_use` (Projekt umbenennen, dann erneut verbinden);
- darunter schon Adressen existieren: `serverdomain.namespace_in_use`.

Sobald die Domain verbunden ist, kann kein Projekt mehr `apps` als Kurznamen bekommen (`project.slug_reserved`).

## Schritt für Schritt

1. Öffnen Sie **Server**, wählen Sie den Server und dann den Reiter **Domains**.
2. Klicken Sie auf **Domain verbinden** und geben Sie die Domain ein, z. B. `apps.example.com` (eine Subdomain Ihrer Hauptdomain ist üblich).
3. Wählen Sie den **DNS-Anbieter**, bei dem die Domain liegt (z. B. Cloudflare), oder **manuell**. Einen neuen Anbieter legen Sie über **+ Neu** an. Mit einem Anbieter prüft das System den Zugriff und setzt den Platzhalter-Eintrag selbst; bei manuell setzen Sie zuerst einen TXT-Eintrag als Nachweis und danach den Platzhalter-Eintrag selbst.
4. Prüfen Sie den **Plan** und bestätigen Sie. Das System legt den Platzhalter-Eintrag an und fordert das Platzhalter-Zertifikat an. Sie sehen den Fortschritt live.
5. Sobald der Status **Bereit** zeigt, können temporäre Adressen ausgestellt werden.

Optional: **Standard** (der Stern in der Liste) bestimmt, welche Domain neue Services automatisch nutzen. **Kunden dürfen nutzen** erlaubt Ihren Kunden, selbst temporäre Adressen darauf auszustellen.

## Bei der Installation anlegen

Der Installer legt die Standard-Domain `apps.<domain>` selbst an, wenn Sie ihm ein Cloudflare-Token geben (Berechtigung **Zone › DNS › Edit** für die Zone der Domain). Das Token liegt in einer Datei, nie auf der Befehlszeile:

1. Datei anlegen, die nur root lesen darf, und das Token eintragen:
   ```
   sudo install -m 600 /dev/null /root/cf-token
   sudo nano /root/cf-token
   ```
2. Installer (auch auf einem schon installierten Server, dann als Update) mit der Datei starten:
   ```
   sudo bash install.sh --domain example.com --email admin@example.com --ingress direct --server-domain-token-file /root/cf-token
   ```
   Einen anderen Namen wählen Sie mit `--server-domain dienste.example.com` (immer genau eine Ebene unter `--domain`).
3. Der Installer legt den Cloudflare-Anbieter an (Token verschlüsselt), verbindet die Domain als **Standard** und setzt den Platzhalter-Eintrag `*.apps.example.com` und das Zertifikat. Den Stand sehen Sie unter **Server › Domains**.
4. Danach `sudo shred -u /root/cf-token`, wenn Sie die Datei nicht mehr brauchen.

Die Datei muss `root` gehören und Modus `0600` oder strenger haben, sonst bricht der Installer ab. Ohne die Option ändert sich nichts. Gibt es die Domain schon, meldet der Installer das und tut nichts. Scheitert das Anlegen (z. B. Token ungültig), bleibt die Installation gültig; verbinden Sie die Domain dann im Panel (Schritt für Schritt oben).

## Gesundheitsprüfung

**Prüfen** startet bei einer Domain im Zustand **Fehler** den Verbindungsauftrag erneut (jeder Schritt ist wiederholbar); sonst liest es, ob der Platzhalter-Eintrag im DNS antwortet und ob das Zertifikat gültig ist. Fehlt etwas, wechselt die Domain auf **Fehler** und Sie bekommen eine Meldung; sobald es behoben ist, wird sie von selbst wieder **Bereit**. Die Prüfung läuft auch regelmäßig im Hintergrund.

## Trennen

**Trennen** zeigt zuerst einen Plan: wie viele temporäre Adressen darunter mit entfernt werden (ihre Links funktionieren danach nicht mehr), dann Zertifikat und Platzhalter-Eintrag. Erst nach Ihrer Bestätigung passiert etwas.

## Alte Adressen (Umstieg)

Bestehende Services behalten ihre bisherige Plattformadresse. Gibt es auf dem Server keine bereite Server-Domain, bekommen neue Services weiterhin die alte Form. Wer umsteigen möchte, stellt eine temporäre Adresse aus; die alte kann danach entfernt werden.

## Platzhalter-Zertifikat braucht einen Cloudflare-Anbieter

Im Direktbetrieb (öffentliche IP) bestellt der Server das Platzhalter-Zertifikat über die DNS-Bestätigung (DNS-01). Dafür gibt das System das API-Token des Cloudflare-Anbieters der Domain an die Edge weiter (nur an nexusd, nie in Protokollen). Ist die Domain **manuell** oder über einen anderen Anbieter verbunden, scheitert das Verbinden mit der Meldung, dass ein DNS-Anbieter mit API-Zugriff (Cloudflare) fehlt. Legen Sie dann die Domain neu mit einem Cloudflare-Anbieter an. Ein Update des Panels (`install-panel.sh`) setzt den DNS-Anbieter der Edge nicht mehr zurück.

## Entwicklungs-Host mit Cloudflare Tunnel

Wie Sie die Cloudflare-Domain Ihres Testservers als Server-Domain verbinden, steht in [Entwicklungs-Host](../../betrieb/entwicklungs-host.md#cloudflare-domain-als-server-domain-verbinden).

## Siehe auch

- [Temporäre Adresse ausstellen](../kunden/temporaere-adresse.md)
- [Server verbinden](server-verbinden.md)
- [ADR-0019](../../decisions/adr-0019-server-domains-temporary-addresses.md)
