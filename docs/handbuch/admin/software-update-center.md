# Software-Update-Center

Wie Sie sehen, welche Software wo läuft, Updates für viele Websites auf einmal einspielen und festlegen, was automatisch geschehen darf.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11). Automatisch und im Plan zuverlässig abgedeckt sind PHP-Patchstände, Erweiterungen und die Plattform. Staging-Probelauf, WordPress-Kern/Plugins/Themes und Datenbank-Nebenversionen folgen.

## Worum geht es?

Ein Ort für alles, was sich aktualisieren lässt. Sie sehen den **Bestand**, die **verfügbaren Updates** und die **Richtlinie**, die bestimmt, was von selbst passiert. Nichts ändert sich ohne Plan und Bestätigung; automatisch geschehen höchstens Sicherheitskorrekturen im Wartungsfenster.

## Bestand (Betreiber)

**System → Updates & Wartung → Software-Bestand** zeigt je Produkt die installierten Versionen mit Zahl der Websites, die neueste verfügbare Version, ob ein Sicherheitsupdate dabei ist, das Ende des Supports und die betroffenen Projekte und Services. Er stammt aus den Daten der Control Plane: PHP-Patchstände, Node.js, Datenbanken, Katalog-Vorlagen, installierte Erweiterungen und die Plattform. **Jetzt prüfen** lädt den Update-Feed neu.

## Updates einspielen

**Software-Updates** (Menü „Mehr“) listet, was Sie einspielen dürfen. Betreiber sehen alles, Kunden nur ihre Abonnements; Kunden ohne Entwicklerrolle sehen nur einen Satz je Update, keine Versionsnummern.

1. Wählen Sie ein oder mehrere Updates (Tabelle mit Auswahl, Seite oder Filter).
2. **Plan ansehen:** je Ziel *wird geändert*, *übersprungen* (mit Grund) oder *nicht erlaubt*, dazu Hinweise, mögliche Ausfallzeit und nötige Sicherung. Es ist noch nichts passiert.
3. Optionen: **jetzt** oder **im Wartungsfenster** (Standard; die Zeiten stehen an einer einzigen Stelle: Einstellungen → Updates), bei einem Fehler **weitermachen** oder **anhalten**.
4. **Bestätigen.** Der Plan ist an einen Prüfwert gebunden; hat sich inzwischen etwas geändert, wird neu geplant (`bulk.plan_changed`).
5. Je Ziel läuft ein eigener Auftrag unter einer **Sammelaktion**. PHP-Updates machen eine Zustandsprüfung und **setzen bei einem Fehler zurück**. Das Ergebnis je Ziel sehen Sie unter dem Protokoll der Sammelaktion; Fehlgeschlagene lassen sich gezielt wiederholen.

Regeln: Sprünge mit Breaking Changes nur einzeln und mit ausdrücklicher Bestätigung je Ziel; angepinnte Versionen nur mit „Pin überschreiben“; die Plattform nie zusammen mit Kundenzielen; eine Erweiterung, die mehr Rechte verlangt, wird nicht stillschweigend aktualisiert, sie braucht die Zustimmung im normalen Weg. Der **Staging-Probelauf** ist noch nicht verfügbar (Ziel wird *übersprungen*).

## Richtlinien (automatische Updates)

Je **Abonnement** und je **Projekt** gibt es eine Richtlinie (Software-Updates → Richtlinie):

| Stufe | Bedeutung |
|---|---|
| Aus | Nichts automatisch. |
| Nur Sicherheit | Sicherheitskorrekturen im Wartungsfenster (Standard). |
| Auch Nebenversionen | Zusätzlich neue Nebenversionen; bewusste Entscheidung des Kunden. |

Wirksam ist immer die **strengere** Stufe aus Server-Obergrenze (Einstellungen → Updates → `customerAutoMax`, Standard „Nur Sicherheit“), Abonnement und Projekt. Nie automatisch: Hauptversionen, Sprünge der Laufzeit oder Datenbank. **Pins** (zum Beispiel `php` auf `8.3.*`) halten eine Version fest; sie ersetzen kein EOL-Hinweis. **Ankündigung:** Vor dem automatischen Einspielen erhalten Kunden `software.update_auto_scheduled`; eingespielt wird erst nach den eingestellten Tagen (Standard 3) und nur im Wartungsfenster. Danach folgt `software.update_applied` oder `software.update_failed`.

Der Lauf `nexus:vulnerabilities:check` erledigt Ankündigung und Einspielen; ohne ihn wird nichts automatisch aktualisiert. Automatisch aktualisiert werden derzeit PHP-Patchstände.

## Sammelaktionen

Siehe [Sammelaktionen](sammelaktionen.md).
