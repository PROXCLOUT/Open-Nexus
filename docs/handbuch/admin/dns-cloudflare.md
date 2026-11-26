# DNS und Cloudflare verwalten

Dieses Kapitel richtet sich an Betreiber. Hintergrund und Entscheidungen: [ADR-0025](../../decisions/adr-0025-dns-management-cloudflare.md).

> Stand: verfügbar (Entwicklungsstand), nur gegen einen nachgebauten Cloudflare-Server getestet. Der Lauf mit einem echten Konto ist noch nicht abgenommen.

## Was die Plattform macht

- Die Plattform führt zu jeder Zone den **Sollzustand** (Einträge, Vorlagen, Herkunft). Änderungen gehen zuerst an Cloudflare; ein Eintrag gilt erst nach der Antwort von Cloudflare als „angewendet“.
- Cloudflare-Zonen werden über ihre **Zonen-Kennung** geführt, nicht über den Namen. Mehrere Cloudflare-Konten sind möglich (je Konto ein Anbieter).
- Der **Abgleich** liest den echten Stand. Einträge, die jemand direkt bei Cloudflare angelegt hat, werden als „Extern“ übernommen (nie gelöscht, nie von Vorlagen verändert). Weicht ein Eintrag ab oder fehlt, erscheint die **Abweichung**; sie wird nie stillschweigend überschrieben, Sie entscheiden je Eintrag: *Übernehmen* oder *Überschreiben*.
- Eigener PowerDNS (`p-dns`) bleibt als zweiter Anbieter unverändert.

## Cloudflare-Konto verbinden

**Einstellungen › DNS und Cloudflare › Konten › Konto verbinden.**

1. In Cloudflare unter *Mein Profil › API-Tokens* ein **API-Token** mit den geringsten nötigen Rechten anlegen (nie den Global API Key):

   | Aufgabe | Berechtigung |
   |---|---|
   | Zonen lesen, importieren | Zone › Zone › Lesen |
   | Einträge setzen | Zone › DNS › Bearbeiten (für die gewünschten Zonen) |
   | Fehlende Zonen anlegen (nur wenn gewollt) | Zone › Zone › Bearbeiten (auf Kontoebene) |
   | Tunnel und Hostnamen | Konto › Cloudflare Tunnel › Bearbeiten (zum Lesen genügt „Lesen“) |
2. Name, Token und (für Tunnel und das Anlegen fehlender Zonen) die **Konto-Kennung** eintragen. Das Token wird nur gespeichert und nie wieder angezeigt. Beim Verbinden wird der Zugang sofort geprüft.
3. Token erneuern: das Konto ändern und ein neues Token eintragen (erneute Bestätigung), danach „Zugang prüfen“.

## Zonen übernehmen

*Konten › Zonen übernehmen* zeigt die Zonen des Kontos. „Übernehmen“ ordnet eine Zone einem Abonnement zu; alle vorhandenen Einträge werden als „Extern“ geführt. Es wird nichts bei Cloudflare geändert und beim Registrar muss nichts neu delegiert werden. Legt ein Kunde eine Zone an, die bei Cloudflare fehlt, erstellt die Plattform sie **nur**, wenn am Konto eine Konto-Kennung steht; die zu setzenden Nameserver zeigt die Zone dann an (Zustand „Wartet auf Delegation“, solange der Registrar nicht umgestellt ist).

## Vorlagen

Reiter *Vorlagen*: eingebaute Vorlagen (Standard-Hosting, WordPress, Mail, Statische Website, Cloudflare-Tunnel) sind unveränderlich und kopierbar. Eigene Vorlagen gelten für alle, einen Kunden oder ein Servicepaket. Jede Eintragsregel hat Typ, Name (relativ zum Ziel-Host), Inhalt mit Variablen und einen Geltungsbereich; MX, TXT, CAA, NS und SRV gelten nie blind für alle Subdomains. Variablen: `DOMAIN`, `HOSTNAME`, `ROOT_DOMAIN`, `SERVER_IPV4`, `SERVER_IPV6`, `MAIL_HOST`, `TUNNEL_TARGET` (fehlt ein Wert, wird nichts geändert und die Fehlermeldung nennt die Variable).

Anwenden geht an der Zone (*Vorlagen*): zuweisen, **Vorschau** (anlegen, ändern, löschen, übersprungen mit Grund), bestätigen. Von Hand angelegte oder geänderte, gesperrte und von der Synchronisierung ausgenommene Einträge werden nie überschrieben; veraltete Einträge löscht nur der ausdrückliche Schalter. Vor jedem Anwenden entsteht eine **Sicherung**, aus der die Zone wiederhergestellt werden kann.

## Tunnel

Reiter *Tunnel*: nach „Mit Cloudflare abgleichen“ erscheinen die Tunnel des Kontos. Ein Hostname braucht **zwei getrennte Dinge**, DNS-Eintrag (CNAME auf `<uuid>.cfargotunnel.com`, über Cloudflare geleitet) und Route in der Tunnel-Konfiguration; beide haben einen eigenen Zustand und werden getrennt überwacht. Bestehende Einträge und fremde Routen werden nie überschrieben (Fehler `dns.tunnel_dns_conflict`, `dns.tunnel_hostname_in_use`, `dns.tunnel_route_conflict`). Einen Tunnel können Sie einem Kunden zuweisen; der sieht ihn nur lesend.

## Mail-DNS automatisch

Wird eine Mail-Domain angelegt und die Zone ist verwaltbar (Zone des Abonnements oder Zone im Cloudflare-Konto), setzt die Plattform MX, SPF, DMARC und DKIM selbst (Besitzer „Mail“, geschützt). Danach bietet die Diagnose genau einen Schritt „DNS-Einträge automatisch setzen“ (`POST /mail/domains/{id}/dns`, Plan, dann bestätigen). Besonderheiten:

- **SPF wird zusammengeführt**: ein vorhandener Eintrag (zum Beispiel `include:spf.mailjet.com`) bleibt, `mx`, die Server-Adressen und bei Versand über ein bekanntes Relais (Mailjet, Brevo, SendGrid, Mailgun, Amazon SES, Postmark) dessen Include kommen dazu; nie zwei SPF-Einträge, höchstens 10 DNS-Abfragen. Die Prüfung akzeptiert den Relais-Include.
- **DKIM**: der eigene Schlüssel `nx1` wird veröffentlicht. Die eigenen DKIM- und Bestätigungswerte des Relais stehen im Konto des Relais (zum Beispiel Mailjet) und werden dort kopiert und als eigene TXT-/CNAME-Einträge an der Zone angelegt.
- **Eingehende Mail**: ist der Server nur über den Cloudflare Tunnel erreichbar (keine öffentliche Adresse), wird **kein MX** gesetzt und die Prüfung sagt es („eingehende Mail kann nicht ankommen“). Öffentliche Adresse eintragen oder MX bei einem anderen Mail-Dienst setzen; Senden über ein Relais geht weiter. Die A/AAAA-Einträge des Mail-Hosts sind immer nur DNS (nie über den Cloudflare-Proxy).
- Ist die Zone nicht verwaltbar, zeigt die Oberfläche die Einträge zum Kopieren; es wird nie ein Aufruf mit leerer Zonen-ID angeboten.

## Fehler und Wiederholung

Cloudflare-Fehler erscheinen als Code (`dns.provider_auth_failed`, `dns.provider_rate_limited`, `dns.provider_unreachable`, `dns.provider_rejected`), nie mit Text von Cloudflare. Bei Zeitüberschreitung, `429` und `5xx` wiederholt die Plattform bis zu viermal mit Wartezeit (bei `429` nach `Retry-After`, höchstens 10 s) und danach als Auftrag; wiederholte Aufträge legen nichts doppelt an. Der Abgleich läuft automatisch höchstens alle 6 Stunden je Zone.

## Noch nicht auf einem echten Konto geprüft

Alles ist gegen einen nachgebauten Cloudflare-Server getestet (Seiten, 429, 5xx, Doppelte). Beim ersten Lauf auf einem echten Konto prüfen: Seitenumbruch großer Zonen, Fehlerformen, TXT-Anführungszeichen, SRV/CAA, Tunnel-Konfiguration.
