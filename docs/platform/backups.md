# Backups

Quelle: Gesamtkonzept Kapitel 7.6. Prinzip: **Ein Backup zählt erst nach getestetem Restore.**

## Ebenen

1. **ZFS-Snapshots** — stündlich, täglich, vor jedem Deployment
2. **Extern verschlüsselt** — Restic → S3/SFTP oder ZFS-Replikation auf zweiten Node
3. **Unveränderliches Ziel** — Object-Lock gegen Ransomware

## Restore-Tests

Wöchentlich: zufälliges Projekt in Wegwerf-Zelle zurückspielen und prüfen. Kundensicht: „Sicherung geprüft am …“.

Control Plane sichert sich selbst; leerer Server aus externem Backup vollständig wiederherstellbar.

## FTP/FTPS als Ziel (Entscheidung)

`ftp` ist ein Sicherungsziel über das rclone-Backend unter restic (`restic -r rclone:…`). **Nur verschlüsselt:** FTPS mit explizitem TLS (Standard) oder implizitem TLS. **Unverschlüsseltes FTP gibt es nie**, auch nicht als Opt-in (Projektregel). SFTP ist für FTP-ähnliche Server die bessere Wahl. FTP kann Nur-Anhängen nicht erzwingen: Der Test meldet `backup_target.ftp_cannot_enforce_append_only`; ohne ausdrückliche Bestätigung (`acknowledgeDeleteRisk`) bleibt das Ziel `unverified` und zählt nicht als externe Kopie (N5). Daten sind immer clientseitig durch restic verschlüsselt; der Repository-Schlüssel liegt verschlüsselt in der Control Plane und wird einmalig als Notfallschlüssel ausgegeben. Handbuch: [Externe Sicherungen](../handbuch/admin/externe-sicherungen.md).
