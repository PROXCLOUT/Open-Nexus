# Private Git-Repositories für Kunden freigeben

So erlauben Sie Kunden, Dienste aus privaten GitHub-Repositories bereitzustellen.

> Stand: verfügbar (Entwicklungsstand, auf einem echten Host noch nicht geprüft; siehe ADR-0031). Standard: **aus**.

## Zwei Schalter, beide nötig

1. **Globale Einstellung** (Einstellungen → Sicherheit): **Private Git-Repos erlauben**. Aus = für alle gesperrt, auch für Sie als Betreiber. Das Ändern verlangt eine erneute Anmeldung.
2. **Zugangsschalter „Private Git-Repos“** im Tarif (Serviceplan) oder als Ausnahme je Abonnement. Standard aus. Betreiber bestehen den Schalter immer, die globale Einstellung aber nicht.

## Wie es funktioniert

- Je Dienst erzeugt nexusd einen Ed25519-Deploy-Key (nur lesend). Der private Teil liegt nur auf dem Server (`gitkeys`-Verzeichnis von nexusd, `0600`) und wird mit dem Dienst gelöscht.
- Der Abruf läuft **außerhalb der Kundenzelle** in einer Wegwerf-Instanz mit Ausgang nur zu `github.com:22`. In die Zelle kommt nur der Dateibaum, ohne `.git`.
- Nur GitHub, mit fest hinterlegtem Host-Key (kein Trust-on-first-use). Weicht der Schlüssel ab, bricht der Abruf ab.
- Die Fetch-Instanz ist ein normaler System-Container (der Server braucht keine OCI-Unterstützung). Das Image baut nexusd beim ersten Bedarf einmal selbst; dafür muss der Server `deb.debian.org` und `security.debian.org` erreichen.
- Audit-Ereignisse: `git_key.created`, `git_key.rotated`, `git_key.deleted`, `git_key.checked` (Kategorie Geheimnisse). Der Schlüssel steht in keinem Ereignis.

## Zugangsdaten in Git-Adressen

Sind verboten. Bestehende Dienste mit `user:token@` in der Adresse werden **nicht mehr bereitgestellt** (Fehler „Die gespeicherte Git-URL enthält Zugangsdaten“), und die Adresse erscheint nur als `***@`. Der Kunde muss sie ändern; das alte Token sollte bei GitHub widerrufen werden.

## Prüfen auf dem echten Host

Die Messliste steht in [ADR-0031, Abschnitt 9](../../decisions/adr-0031-private-git-repos.md).
