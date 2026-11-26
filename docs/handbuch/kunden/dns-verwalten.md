# DNS-Einträge Ihrer Domain verwalten

Unter *Domains › Ihre Domain › DNS* sehen Sie alle Einträge der Zone und ändern sie.

> Stand: verfügbar (Entwicklungsstand).

## Woher ein Eintrag kommt

| Kennzeichen | Bedeutung |
|---|---|
| (keines) | von Ihnen angelegt |
| Vorlage | von einer DNS-Vorlage angelegt (die Version steht im Tooltip) |
| Von Hand | ein Vorlagen-Eintrag, den Sie geändert haben: Vorlagen überschreiben ihn nie |
| Extern | direkt beim DNS-Anbieter angelegt und übernommen |
| Geschützt | gehört zu Mail, Zertifikat oder Tunnel: nur mit Bestätigung änderbar |
| Gesperrt | nur der Betreiber darf ihn ändern |
| Ohne Synchronisierung | Vorlagen fassen ihn nie an |
| Beim Anbieter geändert / fehlt | der Anbieter hat etwas anderes als wir (siehe „Abweichungen“) |

## Vorlagen

*Vorlagen* weist der Domain oder einer Subdomain (zum Beispiel `shop`) eine Vorlage zu. Es passiert erst etwas, wenn Sie die **Vorschau** ansehen und **Anwenden** bestätigen. Sie sehen je Eintrag, ob er angelegt, geändert oder übersprungen wird und warum. Ihre eigenen Einträge gewinnen immer. Veraltete Einträge werden nur gelöscht, wenn Sie den Schalter setzen.

## Abweichungen und Sicherungen

*Abweichungen* (bei Cloudflare-Domains) vergleicht mit dem Anbieter. Pro Eintrag: **Übernehmen** (der Wert des Anbieters gilt) oder **Überschreiben** (unser Wert wird beim Anbieter gesetzt). *Sicherungen* zeigt frühere Stände, die vor Vorlagen-Anwendung, Import mit Ersetzen und Wiederherstellung angelegt wurden; **Wiederherstellen** zeigt zuerst, was sich ändern würde.

## E-Mail-Einträge

Für E-Mail setzt die Plattform die Einträge selbst, wenn sie die DNS-Zone verwalten kann. Sonst zeigt die E-Mail-Seite die Werte zum Kopieren. Wenn Ihr Mail-Server Mail über einen Dienst wie Mailjet verschickt, bleibt dessen SPF-Eintrag erhalten und wird ergänzt, es gibt immer nur einen SPF-Eintrag.
