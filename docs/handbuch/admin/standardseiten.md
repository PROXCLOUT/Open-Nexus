# Standardseiten

Welche Seite Besucher sehen, wenn eine Website noch keine Inhalte hat oder ein Dienst nicht erreichbar ist, und wie Sie sie mit Ihrer eigenen Marke versehen.

> Stand: verfügbar (Entwicklungsstand) für Einstellungen, Vorschau und Verteilung an die Server. Das Laden der Seiten in die Edge und die Rückfallseite in den Website-Zellen sind als Konfiguration erzeugt und getestet, aber noch nicht auf einem echten Server erprobt.

## Worum geht es?

Eine Website ohne Einstiegsdatei (`index.html`, `index.htm` oder `index.php`) zeigt keine leere oder fehlerhafte Seite, sondern die Seite „Diese Website ist bereit“. Sobald der Inhaber eine Einstiegsdatei hochlädt, erscheint sie sofort; vorhandene Inhalte werden nie überdeckt. Für Apps gilt das nicht: Antwortet eine App nicht, zeigt die Edge „Die Website antwortet gerade nicht“.

| Seite | Wann sie erscheint | Status |
|---|---|---|
| Website ohne Inhalte | Website ohne Einstiegsdatei | 200, nicht für Suchmaschinen |
| Domain nicht verbunden | Domain zeigt auf den Server, hat aber keinen Dienst | 404 |
| Dienst angehalten | Dienst ist pausiert oder gestoppt | 503 |
| Wartung | Wartungsmodus | 503 |
| Gesperrt | Abonnement gesperrt (neutral formuliert, ohne Grund) | 503 |
| Dienst antwortet nicht | Der Dienst hinter einer Route fällt aus | 502 |

Die Seiten gibt es auf Deutsch, Englisch, Französisch und Spanisch; Besucher sehen die Sprache ihres Browsers. Sie enthalten keine Pfade, Versionen oder Kundennamen. Für Inhaber steht ein kurzer Hinweis mit Link „Zum Panel“ darauf.

## Anpassen (Betreiber)

Öffnen Sie in den Einstellungen **Standardseiten**.

1. Schalten Sie **Eigene Marke verwenden** ein.
2. Tragen Sie Name und Akzentfarbe ein und laden Sie bei Bedarf ein Logo als SVG hoch. Skripte, eingebettete Bilder, Verweise und Animationen werden dabei entfernt.
3. Wählen Sie rechts Seite und Sprache und schreiben Sie optional einen Zusatztext (höchstens 500 Zeichen, reiner Text).
4. Die Vorschau zeigt Ihre Eingaben sofort, in Hell und Dunkel.
5. **Speichern und übernehmen** überträgt die Seiten als Auftrag an alle Server. Ein ausgeschalteter Server erhält sie bei der nächsten Änderung.

**Auf Standard zurücksetzen** entfernt alle Anpassungen. Jede Änderung steht im Audit-Protokoll (nur Feldnamen, nie das Logo).

## Im Entwicklungsstack ansehen

Im Entwicklungsmodus zeigt `/__default-pages/<seite>?lang=de` (zum Beispiel `empty-site`) die Seite mit dem gespeicherten Stand. Dienste ohne Bereitstellung zeigen in der Übersicht die Karte „Noch keine Inhalte“ mit Link zur Vorschau.

## Technik

Quelle der Seiten: `components/default-pages` (eine Vorlage, `node scripts/build-default-pages.mjs` erzeugt je Seite und Sprache eine Datei; Test: `node --test` im Ordner). Vertrag: [nexusd-ops.md](../../../contracts/nexusd-ops.md), Abschnitt „Standardseiten“.
