# nexusd — Host-Agent

Quelle: Gesamtkonzept Kapitel 8.1.

## Rolle

`nexusd` ist der **einzige privilegierte Prozess** auf dem Host. Teil des Basis-Images, eine statische Go-Binärdatei.

- Nimmt **signierte, typisierte** Operationen an („erzeuge Zelle“, „setze Route“)
- Keine freien Shell-Befehle
- Enthält **keine** Geschäftslogik

`[Wahrscheinlich]` Go, weil Incus, Caddy und das Container-Ökosystem passende Bibliotheken mitbringen.

## Warum Agent von Tag 1

Widerspruch zum Blueprint („Ansible/SSH zuerst“): SSH mit sudo ist die breiteste Angriffsfläche; Orchestrierung zweimal zu bauen ist teuer. Auf einem eigenen OS gibt es keinen Grund für SSH-Orchestrierung.

Break-Glass-Shell nur zeitlich begrenzt, protokolliert, per Operator-Freigabe.

## Typische Operationen (Beispiele)

- Zelle erzeugen / löschen / starten / stoppen / schlafen legen
- Dataset, Netz, Limits setzen
- Route am Edge setzen
- Snapshot / Klon / Replikation anstoßen
- Host-Health und Drift melden

## Komponente

[components/nexusd/README.md](../../components/nexusd/README.md)
