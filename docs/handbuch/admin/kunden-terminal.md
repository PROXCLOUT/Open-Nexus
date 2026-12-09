# Kunden-Terminal (Terminal einer Kundenumgebung)

Wie Sie als Betreiber das Terminal einer Kundenumgebung öffnen, wann Sie dabei root im Container sein dürfen und was der Kunde davon sieht. Früher stand hier das System-Terminal (Root-Shell auf dem Server); es ist entfernt.

> Stand: umgesetzt (Entwicklungsstand 2026-12-06), gegen das Fake-Backend und einen echten Pseudo-Terminal im Test geprüft. Auf einem echten Host noch nicht abgenommen.

## Worum es geht

Einstellungen › **Kunden-Terminal** öffnet das normale Terminal eines Kunden-Containers, so wie der Kunde es selbst in seiner Umgebung sieht. Sie arbeiten dort als Projektbenutzer. Mit einem Grund können Administratoren auch **root im Container** werden, nie auf dem Server.

## Wer darf das

- **Terminal öffnen:** Fähigkeit `terminal.use`.
- **Als root im Container:** zusätzlich die Fähigkeit `content.access` (nur Administratoren).
- Für Kundeninhalte gilt wie überall die Support-Freigabe des Kunden ([Betreiberzugriff](../kunden/betreiberzugriff.md)). „Als Kunde ansehen“ im Modus *Ansehen* öffnet kein Terminal.

## Öffnen

1. Einstellungen › **Kunden-Terminal**.
2. **Kunde → Abo → Projekt → Umgebung** wählen. Jede Umgebung läuft in einem eigenen Container.
3. Optional **Als root im Container** einschalten. Dann ist ein **Grund** Pflicht (mindestens 3 Zeichen).
4. Öffnen. Das Panel fragt die frische Bestätigung ab (Passwort, Code oder Passkey). Als root erscheint ein Banner: „Sie sind root im Container eines Kunden“.

Die Sitzung endet nach der eingestellten Höchstdauer (höchstens 60 Minuten). Pro Benutzer sind höchstens drei Terminals gleichzeitig offen.

## Was der Kunde sieht

Jeder Zugriff als root steht mit Ihrem **Grund** im **Zugriffsprotokoll** seines Abos (Audit `operator.terminal_root`); je nach Einstellung bekommt der Kunde eine Benachrichtigung. Root gilt nur im Container (eigener Benutzerbereich), nie auf dem Server.

## Wartung am Server selbst: SSH, nicht das Panel

Das **System-Terminal** (Root-Shell auf dem Server im Browser, ADR-0027) ist seit 2026-12-06 **ersatzlos entfernt** (Betreiberentscheidung „so wenige Funktionen wie nötig, so sicher wie möglich“). Arbeiten am Server erledigen Sie per **SSH mit Schlüssel** und `sudo`, zum Beispiel `sudo opennexus status`, `sudo opennexus logs` oder `sudo opennexus cell exec <zelle>` ([Betriebsbefehl](../../betrieb/opennexus-befehl.md)).

Die Option `--allow-host-shell` von `install.sh` und `host-setup.sh` wird nur noch mit einem Hinweis ignoriert. `host-setup.sh` räumt alte Einheiten (`opennexus-hostshell.*`) beim nächsten Lauf weg; `sudo opennexus status` meldet sie rot, solange sie noch da sind.

## Wenn etwas nicht klappt

| Meldung | Bedeutung |
|---|---|
| Höchstzahl offener Terminals erreicht | höchstens drei gleichzeitig je Benutzer; erst ein anderes schließen |
| Verbindung kommt nicht zustande | läuft der Stream-Relay (`nexus-relay`)? `sudo opennexus status` |
| Die Option „Als root im Container“ fehlt | Ihnen fehlt die Fähigkeit `content.access` |
