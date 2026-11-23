# Migration

Quelle: Gesamtkonzept Kapitel 15.

`[Wahrscheinlich]` Der Importer entscheidet über Verbreitung — kein Betreiber zieht 50 Sites von Hand um.

## Plesk-Import (höchste Priorität)

1. Verbindung per API/SSH, **nur lesend**
2. Inventur und Bericht (automatisch / mit Hinweis / manuell)
3. Probelauf in Zelle unter temporärer Adresse
4. Parallelbetrieb (Dateien, DB, Postfächer nachziehen)
5. Umschalten (TTL senken, Cutover, Überwachung)
6. Rückweg: alter Server führend bis Bestätigung

Passwort-Hashes von Postfächern übernehmen `[Geraten]` — früh gegen Plesk-Hash-Formate prüfen.

## Weitere Importer (Reihenfolge)

1. Coolify
2. Docker Compose
3. cPanel
4. Generisch (SFTP + SQL-Dump + IMAP-Sync)

Exportierbarkeit ist Feature: Compose, SQL-Dump, Maildir, Zonendatei.
