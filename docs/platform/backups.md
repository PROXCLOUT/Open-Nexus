# Backups

Quelle: Gesamtkonzept Kapitel 7.6. Prinzip: **Ein Backup zählt erst nach getestetem Restore.**

## Ebenen

1. **ZFS-Snapshots** — stündlich, täglich, vor jedem Deployment
2. **Extern verschlüsselt** — Restic → S3/SFTP oder ZFS-Replikation auf zweiten Node
3. **Unveränderliches Ziel** — Object-Lock gegen Ransomware

## Restore-Tests

Wöchentlich: zufälliges Projekt in Wegwerf-Zelle zurückspielen und prüfen. Kundensicht: „Sicherung geprüft am …“.

Control Plane sichert sich selbst; leerer Server aus externem Backup vollständig wiederherstellbar.
