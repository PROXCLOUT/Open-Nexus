# Domain verbinden

So verbinden Sie eine eigene Adresse wie `www.ihre-firma.de` mit Ihrer Website.

> Stand: verfügbar (Entwicklungsstand). Der Nachweis per Eintrag und das automatische Zertifikat sind umgesetzt. Die Beschriftungen im Panel können sich noch ändern.

## Worum geht es?

Eine Domain ist die Adresse, unter der Besucher Sie finden. Die Adresse gehört Ihnen, aber sie zeigt im Moment noch auf niemanden. Damit das System weiß, dass Ihnen die Domain gehört, und sie auf Ihre Website lenkt, sind zwei Schritte nötig: der Nachweis und der Eintrag beim Domain-Anbieter.

## Was ist DNS?

DNS ist das Telefonbuch des Internets. Es übersetzt einen Namen wie `www.ihre-firma.de` in eine Adresse eines Servers. Ihr Domain-Anbieter (zum Beispiel bei dem Sie die Domain gekauft haben) führt dieses Telefonbuch für Sie. Sie tragen dort Einträge ein, die sagen: „Diese Adresse führt zu diesem Server.“

Es gibt drei Eintragsarten, die Sie vermutlich sehen werden:

| Eintrag | Bedeutung | Wann nutzen |
|---|---|---|
| **A** | Führt zu einer IPv4-Adresse. | Wenn das Panel eine Adresse nennt. |
| **AAAA** | Wie A, aber für IPv6. | Wenn das Panel es nennt. |
| **CNAME** | Verweist auf einen anderen Namen. | Wenn das Panel einen Namen nennt. |
| **TXT** | Ein frei wählbarer Text. Hier dient er dem Nachweis. | Nur für den Nachweis. |

Das Panel sagt Ihnen genau, welcher Eintrag mit welchem Wert nötig ist.

## Schritt für Schritt

1. Öffnen Sie **Domains** und legen Sie die Domain an. Wählen Sie die Website, auf die sie zeigen soll.
2. Das Panel zeigt Ihnen den **Nachweis**: einen TXT-Eintrag mit einem Namen (so beginnend: `_opennexus-challenge.` gefolgt von Ihrer Domain) und einem Wert.
3. Melden Sie sich bei Ihrem Domain-Anbieter an und legen Sie den TXT-Eintrag mit genau diesem Namen und Wert an.
4. Warten Sie einige Minuten. Klicken Sie dann auf die Prüfung im Panel. Der Nachweis wird geprüft.
5. Sobald der Nachweis gelingt, zeigt das Panel den Ziel-Eintrag (A, AAAA oder CNAME) mit dem Wert, auf den Ihre Domain zeigen soll.
6. Setzen Sie diesen Eintrag beim Domain-Anbieter. Ersetzen Sie einen alten Eintrag für denselben Namen, falls einer existiert.
7. Das System besorgt danach automatisch ein Zertifikat. Das kann einige Minuten dauern.

## So läuft es ab

```text
Domain anlegen
    │
    ▼
Panel zeigt TXT-Nachweis ──► Sie setzen TXT beim Domain-Anbieter
    │                                     │
    ▼                                     │
Prüfung durch das Panel ◄─────────────────┘
    │  Nachweis gefunden?
    ├── nein ──► Panel wartet und prüft erneut
    │
    ▼ ja
Panel zeigt Ziel-Eintrag (A/AAAA/CNAME)
    │
    ▼
Sie setzen Ziel-Eintrag ──► Zertifikat wird ausgestellt ──► Domain ist online
```

## Gut zu wissen

- Der Nachweis ist nötig, damit niemand fremde Domains auf Ihre Website lenkt. Ohne bestätigten Nachweis wird nichts geroutet.
- Nach einer Wartezeit von sieben Tagen ohne gefundenen Nachweis meldet das System den Vorgang als fehlgeschlagen. Sie können dann neu beginnen.
- Besucher, die `http://` aufrufen, werden automatisch auf `https://` umgeleitet.
- Die Plattform-Adresse Ihres Services funktioniert immer, auch wenn Ihre eigene Domain noch nicht bestätigt ist.
- Änderungen bei DNS brauchen Zeit, bis sie überall bekannt sind. Das kann je nach Anbieter einige Stunden dauern.

## Wenn etwas nicht klappt

| Zustand | Was es bedeutet | Nächster Schritt |
|---|---|---|
| Nachweis ausstehend | Der TXT-Eintrag fehlt oder ist falsch. | Prüfen Sie Name und Wert genau. Kopieren Sie sie und fügen Sie sie ein. |
| Die Domain zeigt nicht auf diesen Server | Ein anderer Eintrag steht noch im Weg. | Ersetzen Sie den alten Eintrag durch den angegebenen Wert. |
| Das Zertifikat konnte nicht ausgestellt werden | Die DNS-Einträge stimmen noch nicht. | Prüfen Sie den Ziel-Eintrag und lösen Sie danach die Prüfung erneut aus. |

Die Begriffe TXT, A und CNAME finden Sie auch im [Glossar](../glossar.md).
