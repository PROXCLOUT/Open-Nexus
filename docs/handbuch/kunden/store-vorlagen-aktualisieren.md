# Einen Service aus dem Store aktualisieren

Wo: Services › Ihr Service › Übersicht. Wie Sie einen Service, der aus einer Store-Vorlage stammt (zum Beispiel KIWI), auf eine neuere Version bringen, was dabei passiert und was Sie tun, wenn es schiefgeht.

> Stand: umgesetzt gegen das Fake-Backend und den Incus-Mock (Entwicklungsstand 2026-11-28). Auf einem echten Host noch nicht gelaufen.

## Woran Sie ein Update erkennen

Hat der Betreiber eine neuere **veröffentlichte** Version der Vorlage bereitgestellt, steht in der Service-Liste neben dem Namen die Marke **„Update 1.0.1“**, und die Übersicht des Services zeigt die Karte **„Update aus dem Store“** mit **„Update verfügbar: 1.0.0 → 1.0.1“**. Entwürfe und zurückgezogene (deaktivierte) Vorlagen bieten kein Update an.

Betreiber sehen alle betroffenen Services auf einen Blick unter **Store verwalten › Store-Updates**.

## Aktualisieren

1. **Aktualisieren** wählen. Sie sehen zuerst den **Plan**, es passiert nichts.
2. Der Plan nennt die Versionen, die **Änderungshinweise** aller Versionen dazwischen („Was ist neu“), den Schnappschuss vorab, das Update-Skript, die Gesundheitsprüfung und die Angaben, die Sie noch einmal machen müssen.
3. **Geheimnisse** wie ein GitHub-Token werden bei jedem Update erneut abgefragt. Was Sie hier tippen, gilt **nur für diesen Lauf** und wird nirgends gespeichert. Lassen Sie ein Feld leer, nimmt das Update den bei der Installation gespeicherten Wert. Die übrigen Angaben der Installation gelten weiter; vom Betreiber vorbelegte (versteckte) Felder nehmen den Standardwert der neuen Version.
4. Verlangt die neue Version **mehr Rechte oder neue Netzziele**, steht das im Plan, und Sie müssen es ausdrücklich erlauben. Ohne Ihre Zustimmung ändert sich nichts.
5. **Bestätigen.** Ablauf: Schnappschuss der Umgebung, Update-Skript der neuen Version, Gesundheitsprüfung. **Erst danach** trägt der Service die neue Version ein.

## Wenn das Update fehlschlägt

- Die **alte Version bleibt eingetragen** und läuft weiter. Die Karte zeigt „Das letzte Update ist fehlgeschlagen“.
- **Protokoll ansehen** zeigt jeden Schritt und die Ausgabe des Skripts (Geheimnisse stehen als `***`).
- **Aus Schnappschuss wiederherstellen** bringt die Umgebung auf den Stand vor dem Update (Plan, dann bestätigen). Ein Wiederherstellen ist nur nötig, wenn das Skript halb gelaufen ist und etwas verändert hat.
- Danach können Sie es erneut versuchen, sobald der Betreiber die Version repariert und veröffentlicht hat.

## Wenn sich der Stack geändert hat

Brachte Version 1.0.0 keinen Stack mit und Version 1.0.1 bringt MariaDB und eine PHP-Website, **kann kein Update an Ort und Stelle** laufen: Datenbank und Website legt nur eine Installation an. Der Plan sagt das ausdrücklich, und statt „Aktualisieren“ steht dort **„Neu installieren mit Stack“** (dasselbe gilt, wenn die neue Version kein Update-Skript hat; dort heißt es „Neu installieren“).

Das ist eine **geführte Migration**:

1. Der Plan listet alle neuen Services (Datenbank, Website, Anwendung) wie bei einer ersten Installation.
2. Die neue Version wird **neben** dem alten Service installiert, mit dem Namen `<alter Name>-2`. Name, Angaben und die gespeicherten Geheimnisse des alten Services werden übernommen; Sie können sie überschreiben.
3. Der **alte Service bleibt unangetastet**. Seine Karte sagt: „Die neue Version läuft als kiwi-2. Löschen Sie diesen alten Dienst, wenn alles passt.“ Dort steht auch **„Alten Dienst löschen“** (mit Schnappschuss und dem Skript zum Deinstallieren).
4. Übertragen Sie Ihre Daten und Domains, prüfen Sie die neue Anwendung und löschen Sie dann den alten Service.

Zu jedem Zeitpunkt gibt es höchstens einen Nachfolger je altem Service.

## Beim Löschen: das Deinstallationsskript

Löschen Sie einen Service aus einer Store-Vorlage, läuft zuerst das **Deinstallationsskript** der installierten Version (nach dem Schnappschuss). Scheitert es oder fehlt es, wird der Service **trotzdem** gelöscht; der Fehler steht im Protokoll des Auftrags.
