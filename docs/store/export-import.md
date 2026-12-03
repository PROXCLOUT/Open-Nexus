# Vorlagen exportieren und importieren

Eigene Store-Einträge (`local.*`) lassen sich als eine Datei sichern, weitergeben und auf einem anderen Server wieder einlesen.
Der Import legt immer einen **Entwurf** an. Veröffentlicht wird nie automatisch: erst Testlauf, dann veröffentlichen.

## Dateiformat

Dateiname `<id>-<version>.opennexus-store.json`, höchstens 2 MB:

```json
{
  "format": "opennexus-store-item",
  "formatVersion": 1,
  "exportedAt": "2026-12-03T10:00:00Z",
  "source": { "id": "local.demo", "version": "1.0.0" },
  "item": {
    "name": "Demo", "description": "…", "icon": "package", "category": "development", "kind": "template", "changelog": null,
    "source": { "type": "script", "git": { "url": "https://…", "ref": "main" } },
    "inputs": [], "permissions": [], "egress": [], "resources": { "memoryMB": 0, "diskGB": 0, "cpu": 0 }, "timeoutSeconds": 300,
    "scripts": { "install": "…", "update": null, "uninstall": null, "healthcheck": null }
  }
}
```

**Nie enthalten:** Sichtbarkeit und Pläne, Preise, Stripe-/Preis-Kennungen, Berechtigungen (Entitlements), Installationen, Bewertungen,
Audit-Daten, Kunden, Vorgaben von Passwort-Feldern. Beim Import werden solche Felder ignoriert.

## Regeln beim Import

- Gleiche Prüfung wie beim Bearbeiten (Quelle, Eingaben, Skripte, Art). Ungültige Dateien, unbekannte `formatVersion`, falsches `format`, mehr als 2 MB: abgelehnt.
- Kennungen nur im lokalen Namensraum (`local.<name>`). Einträge des Image-Katalogs werden nie überschrieben (`409 storeitem.not_editable`).
- Neu: Entwurf 1.0.0, Sichtbarkeit „nur Betreiber“. Vorhanden und „aktualisieren“: der Entwurf wird überschrieben; ist die Arbeitsversion
  schon veröffentlicht, entsteht die nächste Version als Entwurf. Die veröffentlichte Version bleibt unverändert.
- Audit: `store.item.exported`, `store.item.imported` (Akteur, Kennung, Version, Modus).

## Oberfläche

Store-Katalog: **Vorlage importieren** (Datei wählen, Vorschau, „Entwurf aktualisieren“ oder „als neuen Eintrag“ mit neuer Kennung) und je Eintrag
**Exportieren** (Entwurf oder veröffentlichte Version; auch auf der Eintragsseite unter „Mehr“).

## Konsole

```sh
# eine Vorlage (Entwurf) in eine Datei, auf stdout (-) oder in ein Verzeichnis
bin/console nexus:store:export local.demo --out=demo.opennexus-store.json
bin/console nexus:store:export local.demo --release=published --out=-
# alle lokalen Einträge
bin/console nexus:store:export --all --out=/var/backups/store

# Import: Entwurf des vorhandenen Eintrags aktualisieren
bin/console nexus:store:import demo.opennexus-store.json
# neu anlegen, wenn es die Kennung noch nicht gibt / unter neuer Kennung
bin/console nexus:store:import demo.opennexus-store.json --create
bin/console nexus:store:import demo.opennexus-store.json --as=demo-kopie
# ein Ordner mit store-item.json und Skripten geht weiter wie bisher
bin/console nexus:store:import ./ordner local.demo --create
```

`--release` (nicht `--version`, das Symfony belegt) nimmt `head` (Standard), `published` oder eine Versionsnummer.

## API

`GET /system/store/items/{id}/export?version=head|published|<n>` (Download) und `POST /system/store/items/import`
(Bundle plus `mode` `update|new`, `newId`, `dryRun`). Siehe `contracts/openapi.yaml`.
