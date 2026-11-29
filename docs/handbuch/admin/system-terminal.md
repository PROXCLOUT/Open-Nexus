# System-Terminal (Root-Shell auf dem Server)

Wie Sie als Inhaber im Notfall eine Shell als root direkt auf dem Server öffnen („wie per SSH als Administrator“), wie Sie sie einschalten, was dabei aufgezeichnet wird und wie Sie jede Zelle eines Kunden öffnen.

> Stand: umgesetzt gegen Fakes und einen echten Pseudo-Terminal im Test (Entwicklungsstand 2026-11-28). Auf einem echten Host noch nicht gelaufen. Entscheidung und Bedrohungsmodell: [ADR-0027](../../decisions/adr-0027-break-glass-system-terminal.md).

## Worum es geht

Das System-Terminal ist ein **Notfallzugang**: eine Login-Shell als root auf dem Server (Einstellungen › System-Terminal). Von dort geht alles, was auch per SSH geht, auch `incus exec <zelle> -- bash`, um in jede Zelle zu kommen. Es ist absichtlich unbequem: Das Panel soll nie eine dauerhafte Root-Hintertür sein.

## Wer darf das

Nur Administratoren (Fähigkeit **`system.shell`**). Support, Techniker und Nur lesen haben sie nicht; eigene Rollen können sie bekommen (im Katalog als „sensibel“ markiert). Persönliche Tokens, Dienstkonten, „Als Kunde ansehen“ und Kunden **nie**.

## Einschalten (einmalig, auf dem Server)

Standardmäßig ist die Host-Shell **aus**. Dann meldet das Panel ruhig „Die Host-Shell ist auf diesem Server ausgeschaltet“. Einschalten kann nur, wer sich am Server anmelden kann:

- **Neue Installation:** `sudo scripts/install.sh … --approval-listen <h:p> --approval-origin <https-url> --allow-host-shell` (die Freigabeseite ist Pflicht: ohne zweite Signatur gibt es keine Host-Shell). Oder `scripts/host-setup.sh … --allow-host-shell`.
- **Bestehender Host:** `sudo bash scripts/host-setup.sh --trust-key <pfad> --login-origin <url> --approval-listen <h:p> --approval-origin <https-url> --allow-host-shell` mit den bisherigen Optionen erneut ausführen (idempotent). Das schreibt `opennexus-hostshell.socket` und `opennexus-hostshell@.service` und startet nexusd mit `--allow-host-shell` neu.
- **OS-Image:** `echo NEXUSD_ALLOW_HOST_SHELL=1 | sudo tee -a /etc/opennexus/nexusd.env && sudo systemctl enable --now opennexus-hostshell.socket && sudo systemctl restart nexusd`.

**Nur für den Notfall (Entscheidung Betreiber 2026-11-29):** Schalter nur für den Anlass einschalten und danach sofort wieder aus. Ist die Host-Shell aus, zeigt die Seite Einstellungen › System-Terminal beim Versuch, sie zu öffnen, diese Anleitung. `sudo opennexus status` warnt, solange sie eingeschaltet ist.

Ausschalten: `host-setup.sh` ohne `--allow-host-shell` erneut ausführen (entfernt Socket und Einheit) bzw. `sudo systemctl disable --now opennexus-hostshell.socket`. **Wichtig:** nexusd bleibt dabei **voll gehärtet** (`ProtectSystem=strict` usw.); die Root-Shell läuft in einer eigenen Einheit, nexusd vermittelt nur den Datenstrom und zeichnet auf. Ein Neustart von nexusd beendet laufende Sitzungen. `sudo opennexus status` zeigt den Zustand (gelb: eingeschaltet).

## Öffnen

1. Einstellungen › System-Terminal › **System-Terminal öffnen**.
2. **Server**, **Grund** (10 bis 500 Zeichen, Pflicht) und **Höchstdauer** (5, 15, 30 oder 60 Minuten) wählen.
3. **Signieren und öffnen**: Das Panel fragt die frische Bestätigung ab (Passwort, Code oder Passkey) und öffnet die Freigabeseite des Servers, wo Sie mit Ihrem Genehmiger-Passkey signieren ([Freigaben einrichten](freigaben-einrichten.md)). Die Seite kehrt von selbst zurück.
4. Das Terminal erscheint mit **rotem Banner** „System-Terminal (root auf dem Host) – alles wird aufgezeichnet – endet um HH:MM“ und einem Countdown. **Beenden** schließt die Sitzung sofort.

## Was dabei passiert

- Die Sitzung endet **hart** zur gewählten Zeit (höchstens 60 Minuten) und nach **15 Minuten ohne Ein- oder Ausgabe**. Es gibt nur **eine** Sitzung gleichzeitig.
- **Alles wird aufgezeichnet** (Eingabe und Ausgabe mit Zeitstempel) unter `/var/lib/opennexus/nexusd/host-shell/` (nur root, 90 Tage). **Auch Passwörter, die Sie in der Shell eintippen oder anzeigen, stehen im Klartext in der Aufzeichnung.** Lässt sich nicht aufzeichnen, startet die Sitzung nicht.
- **Alle Betreiber** sehen im Protokoll (`system.shell.opened`, kritisch) und per Benachrichtigung, dass, wann, von wem und warum die Host-Shell geöffnet wurde; nexusd führt `nexusd.host.shell.open` und `…closed` in seiner eigenen Kette.
- Das Panel allein kann sie nicht öffnen: nexusd prüft die Signatur selbst.

## Jede Zelle öffnen („Zelle öffnen“)

Auf derselben Seite wählen Sie **Kunde → Abonnement → Projekt → Umgebung** und öffnen das normale Terminal der Zelle (Projektbenutzer). Mit der Fähigkeit `content.access` (Administrator) können Sie **Als root in der Zelle** einschalten: root nur **in der Zelle**, nie auf dem Server. Dafür ist ein **Grund** Pflicht. Der **Kunde sieht** den Zugriff mit Ihrem Grund im Zugriffsprotokoll seines Abonnements (und wird je nach Einstellung benachrichtigt).

## Wenn etwas nicht klappt

| Meldung | Bedeutung |
|---|---|
| „Die Host-Shell ist auf diesem Server ausgeschaltet“ | siehe „Einschalten“ |
| „Es ist schon eine Sitzung offen“ | höchstens eine gleichzeitig; erst beenden |
| „Die zweite Signatur wurde nicht akzeptiert“ | sie gilt kurz und nur für genau diese Aktion auf diesem Server; noch einmal signieren |
| „Es ist noch kein Genehmiger-Passkey eingerichtet“ | [Freigaben einrichten](freigaben-einrichten.md) |
| Verbindung kommt nicht zustande | läuft der Stream-Relay (`nexus-relay`)? |
