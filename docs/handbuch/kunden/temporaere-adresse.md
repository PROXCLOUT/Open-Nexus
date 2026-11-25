# Temporäre Adresse ausstellen

So bekommen Sie in Sekunden eine Adresse wie `blue-fox-4f2a.apps.example.com` für Ihre Website, zum Testen oder zum Zeigen an Kunden.

> Stand: verfügbar (Entwicklungsstand). Ob Sie temporäre Adressen selbst ausstellen dürfen, hängt von Ihrem Abonnement und davon ab, ob der Betreiber eine Domain dafür freigegeben hat.

## Worum geht es?

Eine temporäre Adresse ist ein Name unterhalb einer Domain Ihres Betreibers. Sie brauchen keinen Nachweis und kein eigenes Zertifikat: Die Adresse funktioniert sofort, mit gültigem Schloss im Browser. Sie können ein **Ablaufdatum** setzen (24 Stunden, 7 Tage, 30 Tage oder keins). Nach Ablauf wird die Adresse entfernt; 24 Stunden vorher bekommen Sie eine Benachrichtigung.

## Die temporäre Domain ist die Standard-Adresse

Hat der Server eine verbundene Domain und besitzt Ihr Service keine andere Adresse (keine eigene Domain, noch keine temporäre Adresse), bekommt er **automatisch** eine temporäre Domain ohne Ablaufdatum. Das gilt für neue Services und, sobald der Betreiber eine Domain mit dem Server verbindet oder zur Standard-Domain macht, auch für bestehende Websites und Apps (Datenbanken haben keine Adresse). Diese automatischen Adressen zählen nicht gegen Ihr Limit und werden nicht doppelt angelegt. Als Adresse Ihres Services zeigt die Oberfläche immer die beste vorhandene: eigene Domain, sonst temporäre Domain. Die interne Plattform-Adresse (`…nexus.localhost`) sehen nur Betreiber, klein und mit dem Hinweis „Intern“.

## Schritt für Schritt

1. Öffnen Sie Ihren **Service**. Auf der Übersicht steht neben der Adresse die Schaltfläche **Temporäre Domain** (alternativ unter **Domains** die Schaltfläche **Temporäre Adresse ausstellen**).
2. Klicken Sie darauf. Steht noch keine Domain bereit, erklärt das Fenster, warum: Betreiber kommen mit **Domain mit dem Server verbinden** direkt zu den Domains des Servers, Kunden bitten den Betreiber darum.
3. Wählen Sie die **Domain** (meist gibt es nur eine).
4. Nehmen Sie den vorgeschlagenen Zufallsnamen, würfeln Sie mit **Neu würfeln** einen anderen oder geben Sie einen **eigenen Namen** ein (Kleinbuchstaben, Ziffern und Bindestriche, 3 bis 40 Zeichen, beginnt mit einem Buchstaben). Namen wie `www`, `mail`, `admin`, `panel` oder `api` sind nicht möglich.
5. Wählen Sie, wie lange die Adresse gelten soll. Die Vorschau zeigt die komplette Adresse.
6. Klicken Sie auf **Ausstellen** und kopieren Sie die Adresse mit dem Kopieren-Knopf.

## Verlängern und in eine eigene Domain umwandeln

Temporäre Adressen tragen das Zeichen **Temporär** mit einem Countdown. **Verlängern** setzt ein neues Ablaufdatum oder hebt es auf. **In eigene Domain umwandeln** startet den Ablauf zum Umbenennen: Sie geben Ihre eigene Domain ein, weisen sie nach, und die temporäre Adresse endet.

## Grenzen

Wie viele temporäre Adressen Sie selbst ausstellen dürfen, steht in Ihrem Abonnement unter **Limits** (Standard 5). Adressen, die ein Service automatisch bekommt (beim Anlegen oder nachträglich, wenn eine Domain mit dem Server verbunden wird), zählen nicht mit, und sie ignorieren die Freigabe für Kunden: Sie sind vom Betreiber ausgestellt.

## Siehe auch

- [Domain verbinden](domain-verbinden.md) für eine eigene Adresse
- [Website anlegen](website-anlegen.md)
