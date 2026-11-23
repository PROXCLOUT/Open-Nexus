# Protokoll und Audit

Was im Protokoll steht, was niemals hineinkommt, wie die Prüfsummen-Kette funktioniert und wie Sie eine Kopie außerhalb des Servers einrichten.

> Stand: verfügbar (Entwicklungsstand) für das Anzeigen des Protokolls. Prüfung der Kette, signierte Prüfpunkte und die Kopie außerhalb des Servers sind in Umsetzung.

## Worum geht es?

Das Protokoll (Audit) beantwortet die Frage: Wer hat wann was getan, mit welchem Ergebnis? Es ist nur anfügbar. Einträge lassen sich nicht still ändern, und Lücken fallen auf.

## Was protokolliert wird

- Anmeldungen und Rechteentscheidungen, auch abgelehnte.
- Privilegierte Vorgänge und Änderungen an Regeln, Ausgangssperre, Rechten und Konfiguration.
- Anlegen und Löschen von Ressourcen, mit Markieren und endgültigem Löschen getrennt.
- Deployments und Builds, mit Herkunft.
- Lebenszyklus von Secrets und Tokens, nur als Metadaten.
- Sicherungen, Downloads und Wiederherstellungen.
- Support-Freigaben und jede Nutzung.
- Befunde, Quarantäne, Freigaben.
- Zweite Signaturen, mit Erfolg oder Ablehnung.

Jeder Eintrag enthält Zeitpunkt, Schweregrad, Kategorie, Aktion, Ergebnis (Erfolg, Fehler, abgelehnt), Akteur, Quelle, betroffene Ressource und eine Anfrage-ID. Die Anfrage-ID verbindet Eintrag, Auftrag und nexusd-Vorgang.

## Was niemals hineinkommt

Diese Werte werden schon beim Entstehen des Eintrags entfernt. Sie sind nicht nur in der Anzeige versteckt.

- Passwörter, Wiederherstellungscodes, TOTP-Geheimnisse, vollständige Tokens, Webhook-Secrets, private Schlüssel.
- Werte von Secrets und Umgebungsvariablen. Erlaubt ist nur der Name und die Angabe, dass es ein Secret ist.
- Datenbankpasswörter und Inhalte von `.env`-Dateien.
- Sitzungs-Cookies, Autorisierungs-Header, Signatur-Header, WebAuthn-Antworten (nur die Kennung).
- Kartendaten.
- Inhalte: Mail-Texte, Dateiinhalte, Logzeilen, KI-Fragen und -Antworten.

Ein Test im Build schleust eindeutige Test-Secrets durch alle Wege der API und von nexusd. Findet er einen davon im Protokoll, bricht der Build ab.

## Prüfsummen-Kette

Jeder Eintrag enthält die Prüfsumme des vorherigen. Ändern Sie einen älteren Eintrag, passt die Kette nicht mehr. Eine Lücke ergibt sich, wenn ein Eintrag fehlt.

Die Prüfung läuft über die Schnittstelle `GET /system/audit/verify` und als Regel `audit.chain_intact`. Ein Bruch erzeugt `audit.chain_broken` (kritisch).

Zusätzlich schreibt das System regelmäßig einen signierten Prüfpunkt. Er enthält Nummer und Prüfsumme des letzten Eintrags und liegt außerhalb der Datenbank.

## Kopie außerhalb des Servers

Die Kette allein genügt nicht, wenn ein Angreifer sowohl die Anwendung als auch den Speicher kontrolliert. Deshalb gehört eine Kopie an einen anderen Ort.

Mögliche Ziele:

- S3-kompatibler Speicher mit Object Lock (Löschschutz),
- SFTP,
- ein `https`-Empfänger.

Die Zugangsdaten zum Ziel erlauben nur Schreiben und Lesen. Löschen geht damit nicht. Ein Test prüft den Löschschutz (`POST /system/audit/export/test`). Ohne eine aktuelle Kopie ist die Regel `audit.offsite_copy` nicht grün.

Richten Sie die Kopie ein, bevor Sie Kunden anlegen.

## Aufbewahrung

| Stufe | Dauer des Protokolls |
|---|---|
| Standard | 12 Monate |
| Professionell | 24 Monate |
| Enterprise | nach Vereinbarung |

Anmeldeverlauf und IP-Adressen sind personenbezogen. Die Fristen legen Sie rechtlich fest, bevor Sie starten.

## Die Kundensicht

Kunden sehen nur Einträge ihres eigenen Abonnements. Nicht sichtbar sind Server-Kennungen. Bei Support-Vorgängen sehen Kunden die Freigabe-ID, nicht den Namen des Betreibers. Felder erscheinen nur, wenn sie für Kunden freigegeben sind.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `audit.chain_broken` | Die Kette ist unterbrochen. | Sichern Sie die Beweise, lassen Sie die Lücke prüfen. |
| `audit.export_failed` | Die Kopie kann nicht geschrieben werden. | Prüfen Sie Ziel, Zugangsdaten und Netz. Nach drei Fehlschlägen erscheint die Meldung. |
| `audit.export_not_delete_protected` | Das Ziel hat keinen Löschschutz. | Aktivieren Sie den Löschschutz am Ziel. |
