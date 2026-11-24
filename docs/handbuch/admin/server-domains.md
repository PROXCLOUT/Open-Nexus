# Domain mit dem Server verbinden

So verbinden Sie eine eigene Domain mit einem Server, damit Ihre Kunden und Sie temporäre Adressen wie `blue-fox-4f2a.apps.example.com` ausstellen können.

> Stand: verfügbar (Entwicklungsstand) für das Verbinden, die Gesundheitsprüfung und die temporären Adressen. Der Lauf mit echtem Cloudflare und echtem Edge ist noch nicht abgenommen.

## Worum geht es?

Eine **Server-Domain** ist eine Domain, die Ihnen gehört und die Sie mit einem Server verbinden. Unterhalb dieser Domain vergibt das System **temporäre Adressen**: `<zufallsname>.apps.example.com`. Jeder neue Service bekommt so automatisch eine erreichbare Adresse, und Sie können weitere für Tests oder Vorschauen ausstellen, mit oder ohne Ablaufdatum.

## Was ist ein Platzhalter und warum nur eine Ebene?

Ein **Platzhalter** (englisch Wildcard) ist ein DNS-Eintrag `*.apps.example.com`. Das Sternchen steht für **einen** beliebigen Namen: `blue-fox-4f2a.apps.example.com` passt, `a.b.apps.example.com` nicht. Dazu gehört ein **Platzhalter-Zertifikat**, damit alle diese Adressen ein gültiges Schloss im Browser bekommen, ohne dass für jede Adresse ein eigenes Zertifikat bestellt werden muss.

Warum nur eine Ebene? Cloudflare und die meisten Zertifikate decken mit einem Platzhalter **genau ein** Namensstück ab. Eine Adresse mit zwei Ebenen davor (`shop.shop.nexus.localhost`) bekäme dort kein gültiges Zertifikat. Darum sind die Adressen immer einstufig: `<name>.<Ihre Server-Domain>`.

## Schritt für Schritt

1. Öffnen Sie **Server**, wählen Sie den Server und dann den Reiter **Domains**.
2. Klicken Sie auf **Domain verbinden** und geben Sie die Domain ein, z. B. `apps.example.com` (eine Subdomain Ihrer Hauptdomain ist üblich).
3. Wählen Sie den **DNS-Anbieter**, bei dem die Domain liegt (z. B. Cloudflare), oder **manuell**. Einen neuen Anbieter legen Sie über **+ Neu** an. Mit einem Anbieter prüft das System den Zugriff und setzt den Platzhalter-Eintrag selbst; bei manuell setzen Sie zuerst einen TXT-Eintrag als Nachweis und danach den Platzhalter-Eintrag selbst.
4. Prüfen Sie den **Plan** und bestätigen Sie. Das System legt den Platzhalter-Eintrag an und fordert das Platzhalter-Zertifikat an. Sie sehen den Fortschritt live.
5. Sobald der Status **Bereit** zeigt, können temporäre Adressen ausgestellt werden.

Optional: **Standard** (der Stern in der Liste) bestimmt, welche Domain neue Services automatisch nutzen. **Kunden dürfen nutzen** erlaubt Ihren Kunden, selbst temporäre Adressen darauf auszustellen.

## Gesundheitsprüfung

**Prüfen** liest, ob der Platzhalter-Eintrag im DNS antwortet und ob das Zertifikat gültig ist. Fehlt etwas, wechselt die Domain auf **Fehler** und Sie bekommen eine Meldung; sobald es behoben ist, wird sie von selbst wieder **Bereit**. Die Prüfung läuft auch regelmäßig im Hintergrund.

## Trennen

**Trennen** zeigt zuerst einen Plan: wie viele temporäre Adressen darunter mit entfernt werden (ihre Links funktionieren danach nicht mehr), dann Zertifikat und Platzhalter-Eintrag. Erst nach Ihrer Bestätigung passiert etwas.

## Alte Adressen (Umstieg)

Bestehende Services behalten ihre bisherige Plattformadresse. Gibt es auf dem Server keine bereite Server-Domain, bekommen neue Services weiterhin die alte Form. Wer umsteigen möchte, stellt eine temporäre Adresse aus; die alte kann danach entfernt werden.

## Entwicklungs-Host mit Cloudflare Tunnel

Wie Sie die Cloudflare-Domain Ihres Testservers als Server-Domain verbinden, steht in [Entwicklungs-Host](../../betrieb/entwicklungs-host.md#cloudflare-domain-als-server-domain-verbinden).

## Siehe auch

- [Temporäre Adresse ausstellen](../kunden/temporaere-adresse.md)
- [Server verbinden](server-verbinden.md)
- [ADR-0019](../../decisions/adr-0019-server-domains-temporary-addresses.md)
