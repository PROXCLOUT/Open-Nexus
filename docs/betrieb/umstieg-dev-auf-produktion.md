# Umstieg der Test-VM: Dev-Stack → Produktions-Panel in `p-panel`

Für die Test-VM `OpenNexusReal`, auf der das Panel heute als **Dev-Stack** läuft (`scripts/dev.sh`: `php -S`, Vite, SQLite, Bash-Zeitgeber) und nach einem Neustart **nicht** von selbst wiederkommt. Ziel: Panel in `p-panel` (PHP-FPM, Caddy, PostgreSQL, systemd, [ADR-0022](../decisions/adr-0022-control-plane-production.md)), das bei jedem Neustart selbst startet.

> **Status: dokumentiert, nicht ausgeführt, nicht erprobt.** Weder `install-panel.sh` noch der Datenübertrag SQLite → PostgreSQL ist auf echtem Host gelaufen. Darum: **erst Phase 0 (Sicherung) und die Probe in Phase 3**, bevor die Adresse umgestellt wird. Jeder Schritt hat einen Rückweg (Abschnitt „Zurück“). Der Dev-Stack und seine Daten bleiben bis zum Schluss unverändert liegen.

## Ausgangslage

| | Heute (Dev-Stack) | Danach (Produktion) |
|---|---|---|
| Panel | `scripts/dev.sh`, Vite auf `127.0.0.1:18173`, API `php -S 127.0.0.1:8080` | Caddy + PHP-FPM in `p-panel` (10.77.0.7), über `p-edge` |
| Datenbank | SQLite `components/control-plane/var/data.db` | PostgreSQL 17 in `p-panel` (Unix-Socket, Rolle `nexus-cp`, DB `nexus`) |
| Schlüssel | `~/.config/opennexus/cp-keys/nexusd-client.{key,pub}`; Audit-Schlüssel `components/control-plane/var/audit.key` | `/etc/opennexus-cp/` (Besitzer uid 2000), nur lesend in die Zelle gehängt |
| Cloudflare Tunnel | `panel.<domain>` → `http://localhost:18173` (Vite) | `panel.<domain>` → `http://127.0.0.1:18080` (Edge-Zelle routet nach Host-Header an `p-panel`) |
| nexusd | TCP `127.0.0.1:7710` | Unix-Socket (TCP bleibt vorerst an, siehe Rückweg) |
| Autostart | keiner (Zwischenlösung: `opennexus-dev.service`, unten) | systemd in der Zelle, Zelle `boot.autostart` |

**Wichtig:** Der `APP_SECRET` des Dev-Stacks verschlüsselt gespeicherte Geheimnisse (`Secrets.php`: Integrations- und Cloudflare-Token usw.). Er muss **übernommen** werden, sonst sind diese Werte unlesbar (Schritt 4). Passkeys (WebAuthn) bleiben gültig, solange `panel.<domain>` derselbe Hostname bleibt.

## Phase 0: Sicherung (ohne Ausfall)

```bash
D=~/umstieg-$(date +%Y%m%d); mkdir -m 700 "$D"
# 1. SQLite konsistent kopieren (Dev-Stack darf laufen)
sqlite3 components/control-plane/var/data.db ".backup '$D/data.db'"
# 2. Schluessel und Umgebung
cp -a ~/.config/opennexus/cp-keys "$D/cp-keys"
cp -a components/control-plane/var/audit.key "$D/audit.key"
cp -a components/control-plane/.env.local "$D/env.local"        # enthaelt APP_SECRET, NEXUSD_URL, NEXUSD_KEY
# 3. Zustand von nexusd und der Zellen (Fallback fuer alles)
sudo tar -C /var/lib/opennexus -czf "$D/nexusd-state.tgz" nexusd
incus list --format json > "$D/incus-list.json"
# 4. Cloudflare: Public Hostnames des Tunnels abschreiben bzw. Screenshot
```

Kopie auf eine andere Maschine (`scp -r "$D" …`). Ohne diese Sicherung nicht weitermachen.

## Phase 1: Release beschaffen (nicht auf dieser VM bauen)

Das Panel bauen braucht PHP 8.4 + composer + Node und einige GB RAM: **nicht** auf der Test-VM (10,6 GB RAM, 4 GB Swap). Entweder das Release aus CI/GitHub nehmen ([release-signieren.md](release-signieren.md)) oder auf einer Build-Maschine `bash scripts/build-release.sh …` bzw. `scripts/build-panel-release.sh build` ausführen und diese Dateien auf die VM kopieren: `opennexus-panel-<v>.tar.gz`, `.entry.json`, `.entry.json.sig`, `store-pubkey.pem`.

Zum Ausprobieren ohne Installation: `sudo bash scripts/install-panel.sh --dry-run --release … --pubkey … --domain <domain> --operator-email <mail>` (liest nichts vom Host und ändert nichts).

## Phase 2: Produktions-Panel daneben aufbauen (Dev-Stack läuft weiter)

Der Dev-Stack belegt `8080`/`18173` auf dem Host; `p-panel` liegt im Zellennetz und stört nicht. Wegen des Arbeitsspeichers (10,6 GB RAM, 4 GB Swap) vorher unnötige Zellen/Prozesse beenden; `p-panel` begrenzt sich auf 2 GB.

1. **Schlüssel übernehmen** statt neu erzeugen (nexusd vertraut genau diesem öffentlichen Schlüssel; Dateien müssen der uid 2000 gehören):

   ```bash
   sudo install -d -m 0700 -o 2000 -g 2000 /etc/opennexus-cp
   sudo install -m 0400 -o 2000 -g 2000 ~/.config/opennexus/cp-keys/nexusd-client.key /etc/opennexus-cp/nexusd-client.key
   sudo install -m 0644 -o 2000 -g 2000 ~/.config/opennexus/cp-keys/nexusd-client.pub /etc/opennexus-cp/nexusd-client.pub
   sudo install -m 0400 -o 2000 -g 2000 components/control-plane/var/audit.key /etc/opennexus-cp/audit.key
   ```

   (`install-panel.sh keygen` würde neue Schlüssel erzeugen; vorhandene überschreibt es nie. Den Audit-Schlüssel zu übernehmen hält die Kette der Prüfpunkte beweisbar.)
2. **nexusd auf den neuesten Stand** (Autostart-Abgleich, `Restart=always`): `sudo install -m 0755 components/nexusd/bin/nexusd /usr/local/libexec/opennexus/nexusd` und `sudo bash scripts/host-setup.sh --trust-key /etc/opennexus-cp/nexusd-client.pub --login-origin https://panel.<domain> …` mit **denselben** Optionen wie beim ersten Lauf, **ohne** `--no-nexusd-tcp` (der Dev-Stack braucht TCP bis zum Schluss). Dann `sudo systemctl status nexusd`.
3. **Panel installieren:**

   ```bash
   sudo bash scripts/install-panel.sh --release <…>/opennexus-panel-<v>.tar.gz --pubkey <…>/store-pubkey.pem \
     --domain <domain> --operator-email <mail> --ingress tunnel
   ```

   Das legt `p-panel` an, PostgreSQL, das Schema (Migrationen), den ersten Betreiber (Einmalpasswort) und die Route `panel.<domain>` → `p-panel` in `p-edge`. **Die Route gilt erst, wenn der Tunnel darauf zeigt (Phase 4):** bis dahin ändert sich für Anwender nichts.
4. **`APP_SECRET` des Dev-Stacks übernehmen** (Wert aus `$D/env.local`, nie in Chat/Tickets):

   ```bash
   sudo incus exec p-panel -- sed -i 's|^APP_SECRET=.*|APP_SECRET=<wert-aus-env.local>|' /etc/opennexus-panel/panel.env
   sudo incus exec p-panel -- systemctl restart php8.4-fpm opennexus-worker
   ```

   (Die Zeile von Hand eintragen, nicht den Wert in eine Befehlszeile auf einem Mehrbenutzer-Host schreiben; besser mit `incus file edit p-panel/etc/opennexus-panel/panel.env`.)

## Phase 3: Daten übertragen (Probe, dann echt)

SQLite → PostgreSQL. Das Schema legt Doctrine an (Phase 2); die **Daten** kommen mit `pgloader` (Debian-Paket, **in `p-panel`**, nicht auf dem Host). Booleans, JSON und Zeitstempel müssen umgesetzt werden: **Erst an einer Kopie proben** und die Zählungen vergleichen.

```bash
# Dev-Stack anhalten, damit sich nichts mehr aendert (kein pkill-Muster)
#   sudo systemctl stop opennexus-dev   (Dev-Dienst auf der Test-VM)
#   kill -- -<pgid>                      (nur, wenn scripts/dev.sh von Hand gestartet wurde)
sqlite3 components/control-plane/var/data.db ".backup '$D/final.db'"
sudo incus file push "$D/final.db" p-panel/root/final.db
sudo incus exec p-panel -- apt-get install -y pgloader
sudo incus exec p-panel -- systemctl stop opennexus-worker opennexus-tick-fast.timer opennexus-tick-slow.timer
sudo incus exec p-panel -- runuser -u postgres -- psql -d nexus -c 'TRUNCATE users CASCADE'   # nur das vom Installer angelegte Test-Betreiberkonto
sudo incus exec p-panel -- runuser -u postgres -- pgloader --with "data only" --with "reset sequences" --with "truncate" \
     sqlite:///root/final.db pgsql:///nexus
```

> `doctrine_migration_versions` **nicht** aus SQLite übernehmen (das PostgreSQL-Schema hat seine eigenen Versionen): in `pgloader` mit `--excluding table names like 'doctrine_migration_versions'` ausschließen. Ob `pgloader` jede Spalte richtig umsetzt, ist **ungeprüft**: Probelauf in einer Wegwerf-Datenbank (`createdb nexus_probe`) und danach die Kontrolle:

```bash
for t in users customers subscriptions domains cells; do   # Tabellen nach Bedarf ergaenzen
  echo "$t: sqlite=$(sqlite3 "$D/final.db" "select count(*) from $t")  pg=$(sudo incus exec p-panel -- runuser -u postgres -- psql -d nexus -qtA -c "select count(*) from $t")"
done
sudo incus exec p-panel -- nexus-console doctrine:schema:validate
sudo incus exec p-panel -- nexus-console nexus:reconcile       # liest den Zustand von nexusd und gleicht ab
```

Stimmen die Zählungen und läuft `nexus:reconcile` ohne Fehler, Worker und Timer wieder starten (`systemctl start opennexus-worker opennexus-tick-fast.timer opennexus-tick-slow.timer`). Weicht etwas ab: **nicht** umstellen, Probe wiederholen oder die Daten von Hand ergänzen. Die Zellen selbst gehören nexusd und bleiben unberührt; nur die Zuordnung (Kunde → Zelle) steckt in der Datenbank, deshalb dürfen die Zählungen nicht abweichen.

Gesundheit prüfen, bevor Anwender umgeleitet werden:

```bash
sudo incus exec p-panel -- curl -fsS http://127.0.0.1:8081/api/v1/health                 # {"ok":true}
curl -fsS -H 'Host: panel.<domain>' http://10.77.0.2/api/v1/health                        # ueber die Edge
```

## Phase 4: Cloudflare-Tunnel umstellen

Im Cloudflare-Dashboard (*Zero Trust → Networks → Tunnels → Public Hostnames*): den Eintrag `panel.<domain>` von `http://localhost:18173` auf **`http://127.0.0.1:18080`** ändern (der Ursprung der Edge, wie bei allen Kundendomains). Die UI liefert nun Caddy aus `p-panel`. Prüfen: Anmeldung unter `https://panel.<domain>`, Passkey, eine Zelle öffnen, ein Job läuft durch (`incus exec p-panel -- journalctl -u opennexus-worker -f`).

Danach den Dev-Stack **nicht mehr starten** (zwei Panels gegen denselben nexusd erzeugen doppelte Aufträge). Seine Dateien (`var/data.db`, `.env.local`) bleiben als Rückfall liegen, bis der Betrieb eine Woche ruhig war.

## Phase 5: Neustart-Probe

```bash
sudo reboot
# nach dem Start, ohne Handarbeit:
sudo opennexus-status
```

Alles muss grün sein (nexusd, Incus, Zellen, PostgreSQL, PHP-FPM, Caddy, Worker, Timer, `https://panel.<domain>`). Erst dann gilt der Umstieg als abgeschlossen. `sudo bash scripts/host-setup.sh … --no-nexusd-tcp` (kein TCP-Listener) darf erst jetzt nachgezogen werden.

## Zurück (jederzeit bis zur Phase 5, danach mit Datenverlust seit dem Umstieg)

1. Cloudflare: `panel.<domain>` wieder auf `http://localhost:18173`.
2. Dev-Stack starten: `sudo systemctl start opennexus-dev` (Einstellungen in `~/.config/opennexus/dev.env`, nicht von Hand mit `setsid`). Er nutzt weiter `var/data.db` und `.env.local`; Änderungen, die zwischenzeitlich nur in PostgreSQL entstanden, gehen dabei verloren (der Dev-Stack kennt sie nicht).
3. Produktions-Panel anhalten, damit es nicht doppelt arbeitet: `incus exec p-panel -- systemctl disable --now opennexus-worker opennexus-tick-fast.timer opennexus-tick-slow.timer` und `incus stop p-panel` (`cell.stop` setzt `boot.autostart=false`, die Zelle bleibt aus).
4. Vollständiger Rückbau: `sudo bash scripts/host-uninstall.sh` entfernt Dienste (Zellen bleiben ohne `--purge-data`); die Sicherung aus Phase 0 stellt Schlüssel und `data.db` wieder her.

## Zwischenlösung: Dev-Stack beim Start automatisch (nur Test-VM)

Wer den Umstieg noch nicht macht, den Dev-Stack aber nach einem Neustart sofort wieder haben will: `scripts/dev-autostart/opennexus-dev.service`. **Nur für die Test-VM**, nie für einen Server mit Kundendaten (`php -S`, Vite-Entwicklungsserver, SQLite, keine Härtung, [ADR-0022](../decisions/adr-0022-control-plane-production.md) Kontext).

```bash
cp scripts/dev-autostart/dev.env.example ~/.config/opennexus/dev.env     # Hostnamen eintragen (kein Geheimnis darin)
# vorher den von Hand gestarteten Dev-Stack beenden (kill -- -<pgid>), sonst belegen zwei Stacks dieselben Ports
sudo bash scripts/dev-autostart/install-dev-autostart.sh <benutzer> --now
journalctl -u opennexus-dev -f                                           # (Mitglied der Gruppe systemd-journal) 
```

Die Einheit läuft als unprivilegierter Benutzer (Gruppe `opennexus` für den nexusd-Socket), setzt `NEXUS_REAL_NEXUSD=1` und liest `~/.config/opennexus/dev.env`; `NEXUSD_URL`/`NEXUSD_KEY` kommen wie bisher aus `components/control-plane/.env.local`. Sie wartet auf den nexusd-Socket, startet bei Absturz neu (`Restart=always`) und hat `MemoryMax=2G`/`OOMScoreAdjust=500`: bei Speichermangel stirbt zuerst der Dev-Stack, nie nexusd oder Incus. Entfernen: `sudo systemctl disable --now opennexus-dev && sudo rm /etc/systemd/system/opennexus-dev.service`. Mit dem Umstieg (Phase 4) die Einheit **deaktivieren**.

`opennexus-status` meldet eine aktivierte `opennexus-dev.service` als Hinweis (gelb), nie als grün-gleichwertig zum Produktions-Panel.
