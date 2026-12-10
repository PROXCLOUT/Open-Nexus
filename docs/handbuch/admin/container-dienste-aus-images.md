# Container-Dienste aus Images

Wie Sie ein fertiges Docker/OCI-Image als Dienst anbieten: Vorlage im Store pflegen, Digest auflösen, Registries festlegen und was Kunden dabei sehen und bekommen.

> Stand: simuliert getestet (Fake-Backend, Mock). Auf dem echten Host ist noch kein Image-Dienst gelaufen (die Referenzimages der Proben sind postgres:16 und redis:7; eigene Compose-Stacks siehe ADR-0030). Entscheidung: [ADR-0028](../../decisions/adr-0028-container-workloads.md).

## Worum geht es?

Manche Software gibt es nur als fertiges Container-Image, zum Beispiel eine Datenbank wie PostgreSQL. OpenNexus startet ein solches Image als **eigenen, eingeschränkten Dienst** in der Zelle des Kunden, mit festen Grenzen für Arbeitsspeicher, CPU und Speicher.

Wichtig vorab:

- **Nur Sie als Betreiber** legen Image-Vorlagen an und ändern sie. Kunden können kein Image eintippen (`403 image.operator_only`); sie installieren nur Ihre geprüfte Vorlage.
- Ein Image läuft **nur auf Servern, auf denen Sie es freigegeben haben** (eigene Liste je Server, Abschnitt „Auf dem Server freigeben“).
- Ein Image wird **nur über seinen festen Digest** geladen (`sha256:…`). Ein beweglicher Tag allein reicht nie.
- **Die Allowlist der Registries ist keine Vertrauenskontrolle.** Auch eine erlaubte Registry hostet beliebige Images. Vertrauen entsteht durch Ihre Prüfung der Vorlage und den festen Digest.
- Ausgaben, Logs und Beschreibungen eines Images stammen von Dritten. Das Panel zeigt sie nur als Text, nie als Seiteninhalt.
- Umgebungen mit gehärteter oder dedizierter Isolation führen noch keine Container-Dienste aus (`container.runtime_unsupported_tier`).

## Registries festlegen

*Store verwalten → Karte „Erlaubte Registries für Container-Images“.* Voreingestellt sind `docker.io`, `ghcr.io`, `registry.gitlab.com` und `quay.io`.

| Feld | Kurz | Was ist das? | Beispiel |
|---|---|---|---|
| Neue Registry | Nur der Hostname, ohne `https://` und ohne Port. | Der Name einer Registry, aus der Vorlagen Images laden dürfen. IP-Adressen und interne Namen sind nicht erlaubt. Zugangsdaten gibt es nicht: nur öffentliche Images. | `registry.example.org` |
| Erlaubt (Schalter) | An: Vorlagen dürfen hier laden. | Schalten Sie eine Registry ab, werden Vorlagen mit Images von dort nicht mehr veröffentlicht und nicht mehr installiert. | `ghcr.io` an |

## Vorlage anlegen

*Store verwalten → Neu → Art „Vorlage“ → Tab „Quelle“ → Art „Container-Image“.* Mit „Beispielvorlage ‚Example App‘ laden“ füllen Sie die Felder mit dem Beispiel aus dem Vertrag. Der Digest bleibt dabei leer: Er wird aufgelöst, nie geraten.

### Image

| Feld | Kurz | Was ist das? | Beispiel |
|---|---|---|---|
| Image-Name | Registry und Pfad, ohne Tag und Digest. | Der vollständige Name des Images in Kleinbuchstaben. Die Registry muss in der Allowlist stehen. | `docker.io/library/postgres` |
| Tag | Nur Anzeige und zum Auflösen. | Ein Tag wie `latest` bewegt sich. Gestartet wird immer der feste Digest. | `latest` |
| Digest | Pflicht: `sha256:` und 64 Zeichen. | Die Prüfsumme des Images. Sie legt fest, welche Bytes laufen. | `sha256:3f1a…` |
| Digest auflösen | Holt den Digest bei der Registry. | Der Server fragt die Registry nach den Metadaten (nichts wird gestartet oder geladen) und trägt Digest und Vertrauensstufe ein. Nur Betreiber dürfen das. | Knopf neben dem Digest |

Nach dem Auflösen sehen Sie Registry, Plattform, Einstiegspunkt, Standardbefehl, Benutzer, angebotene Ports und Datenträger, Größe und Schichten. **Alles davon sagt das Image über sich selbst**; es wird als Text angezeigt und ist Information, keine Zusicherung.

Die **Vertrauensstufe** (Offiziell, Verifiziert, Community) kommt aus der Auflösung und ist nur ein Hinweis. Bei **Community** zeigt das Panel eine Warnung, auch dem Kunden. Prüfen Sie Herkunft, Inhalt und Pflege selbst, bevor Sie veröffentlichen.

### Ports

| Feld | Kurz | Was ist das? | Beispiel |
|---|---|---|---|
| Name | Kurzer, eindeutiger Name. | Nur zur Anzeige und Zuordnung. | `panel` |
| Protokoll | TCP oder UDP. | Webseiten nutzen TCP, Spiele oft UDP. | `TCP` |
| Port im Container | 1 bis 65535. | Der Port, auf dem das Programm im Container lauscht. | `8443` |
| Öffentlich freigeben | An: von außen erreichbar, soweit der Tarif es erlaubt. | Nur für Dienste, die direkt erreichbar sein müssen (Spielserver). Ports unter 1024 und reservierte Ports sind nicht möglich. Die Freigabe ist nie ein Grund, dass die Installation scheitert. | `25565` |
| Öffentlicher Port | Wunschnummer ab 1024. | Ist sie vergeben, wählt die Plattform eine freie. | `25565` |
| Bedienoberfläche | Höchstens ein Port; HTTP oder HTTPS. | Die Adresse des Dienstes leitet auf diesen Port. Sie ist standardmäßig **nicht öffentlich**: Ihre Kunden verbinden bewusst selbst eine Adresse. | `HTTPS` |

### Datenträger

| Feld | Kurz | Was ist das? | Beispiel |
|---|---|---|---|
| Name | Kurzer, eindeutiger Name. | Nur zur Anzeige und Zuordnung. | `servers` |
| Pfad im Container | Absolut, ohne `..`, ohne doppelten Schrägstrich, nicht `/proc`, `/sys`, `/dev`, `/run`. | Dort sieht das Programm die Daten. Pfade dürfen sich nicht überlappen. | `/var/lib/postgresql/data` |
| Größe in GB | Pflicht, mindestens 1. | Der Datenträger bekommt genau diese Größe. Es gibt keinen Datenträger ohne Obergrenze, und er zählt gegen das Kontingent des Kunden. | `10` |

Daten auf dem Host (Bind-Mounts) gibt es nicht; nur diese deklarierten Datenträger.

### Umgebungsvariablen

| Feld | Kurz | Was ist das? | Beispiel |
|---|---|---|---|
| Name | Großbuchstaben, Ziffern, Unterstrich. | Systemvariablen (`PATH`) sowie `LD_…` und `NEXUS_…` sind nicht erlaubt. | `TZ` |
| Eingabefeld | Kennung eines Eingabefeldes der Vorlage. | Der Kunde füllt es bei der Installation aus. Die Kennung ist ein Name in Großbuchstaben und wird im Tab „Eingaben“ angelegt. | `TIMEZONE` |
| Fester Wert | Vorgabe, wenn das Feld leer bleibt. | Kunden sehen feste Werte nicht. Der Container bekommt nur diese Variablen, nie die Umgebungsvariablen des Kunden. | `Europe/Berlin` |

### Grenzen

| Feld | Kurz | Was ist das? | Beispiel |
|---|---|---|---|
| Arbeitsspeicher (MB) | Harte Grenze, mindestens 64. | Mehr bekommt der Dienst nie. | `4096` |
| CPU-Kerne | Harte Grenze, mindestens 0,1. | Rechenzeit des Dienstes. | `2` |
| Systemplatte (GB) | Mindestens 1. | Platz für das Dateisystem des Containers (ohne Datenträger). | `20` |

Die Installation rechnet **Zelle, andere Image-Dienste, diesen Dienst und alle Datenträger** gegen den Tarif des Kunden. Reicht der Tarif nicht, lehnt die Plattform ab (`limit.exceeded` mit Angabe der Ressource, des Höchstwerts und des Bedarfs), bevor etwas angelegt wird. Im Plan zeigen Balken den Verbrauch für CPU, Arbeitsspeicher und Speicher.

### Netz und Zustand

| Feld | Kurz | Was ist das? | Beispiel |
|---|---|---|---|
| Erlaubte Ziele im Internet | Eines pro Zeile als `host:port`, exakt. | Nur diese Ziele erreicht der Dienst von innen. Platzhalter und Portbereiche gibt es nicht; Port 25 und private Ziele sind gesperrt. | `api.papermc.io:443` |
| Zustandsprüfung | Keine, Port erreichbar oder Webadresse antwortet. | Woran die Plattform erkennt, dass der Dienst läuft. Der Port muss unter „Ports“ vorkommen. | `Port erreichbar`, `8443` |
| Selbstsigniertes Zertifikat intern | Nur wenn die Bedienoberfläche HTTPS mit eigenem Zertifikat spricht. | Die Verbindung zwischen Server und Dienst prüft das Zertifikat dann nicht. Das gilt nur für diesen internen Weg, nicht für Besucher. Das Panel warnt davor. | Beispiel-App mit HTTPS-Oberfläche |

## Veröffentlichen und installieren

1. Speichern. Eine Vorlage ohne gültigen Digest wird abgelehnt (`platform.image_unpinned`); ein Import landet immer als Entwurf.
2. *Veröffentlichen* zeigt einen Plan mit Image, Digest und, bei Community-Images, einem Hinweis. Erst nach Ihrer Bestätigung wird die Vorlage für Kunden sichtbar.
3. Der Kunde sieht beim Installieren einen Plan: Image, Grenzen, Datenträger, Verbrauch gegen den Tarif, öffentliche Ports und erlaubte Ziele. Erst nach seiner Bestätigung wird etwas angelegt.

## Logs und Terminal

- **Logs:** Das Konsolenprotokoll des Dienstes, begrenzt in Zeilen und Länge, ohne Steuerzeichen und nur als Text. Ein Hinweis erinnert daran, dass die Ausgaben nicht vertrauenswürdig sind.
- **Terminal:** „Terminal im Container öffnen“ öffnet eine Shell **im Container** des Dienstes, nicht auf dem Server. Das Terminal zeigt, ob es auf die Zelle oder auf den Container zielt. Hat das Image keine Shell, steht dort `terminal.no_shell`: dann helfen die Logs.
- Jede Sitzung wird protokolliert (`terminal.session.started`, `.ended`, `.killed` mit Ziel, nie mit Ein- oder Ausgaben). Öffnet ein Betreiber eine Sitzung in einem Kundendienst, ist das ein **Zugriff auf Kundeninhalt**: Er braucht die Rolle mit `content.access`, gibt einen Grund an, und der Kunde sieht den Zugriff (`operator.content_access`) im Zugriffsprotokoll.

## Gut zu wissen

- Eine Vorlage ist wie jede Version versioniert. Ändert sich das Image, pflegen Sie eine neue Version mit neuem Digest; nichts aktualisiert sich von selbst.
- Dateien im Container sind über den Dateimanager nicht erreichbar; das Terminal und die Datenträger sind der Weg.
- Die Egress-Liste des Beispiels ist erfunden und vor dem Veröffentlichen an einem echten Lauf zu bestätigen.

## Auf dem Server freigeben (Pflicht)

*Store verwalten → Vorlage → Tab „Versionen“ → Karte „Auf Server freigeben“.*

**Was ist das?** Jeder Server hat eine **eigene Liste freigegebener Images**. Er startet, lädt und aktualisiert nur Images, die Sie dort ausdrücklich freigegeben haben, auch wenn das Panel sie verlangt. So kann ein gehacktes Panel keine fremden Images auf Ihre Server bringen. Die Freigabe geschieht deshalb **auf dem Server**, nicht im Panel: das Panel kann die Liste nur lesen.

So gehen Sie vor, wenn Sie eine Vorlage veröffentlichen:

1. Öffnen Sie die Karte „Auf Server freigeben“. Sie zeigt je Server, ob das Image freigegeben ist, und den fertigen Befehl.
2. Führen Sie den Befehl **auf jedem Server** aus (als Administrator):

   ```
   sudo opennexus images approve 'docker.io/library/postgres@sha256:<digest>'
   ```

   Der Befehl zeigt Name und Digest groß an und verlangt zur Bestätigung die **letzten acht Zeichen des Digests**. **Vergleichen Sie den Digest vorher mit einer zweiten Quelle, nicht mit dem Panel:** die Seite der Registry (zum Beispiel die Tag-Übersicht des Herstellers), `skopeo inspect docker://<Name>:<Tag>` auf einem anderen Rechner oder die Veröffentlichung des Herstellers. Ein gehacktes Panel kann Ihnen Name und Digest seiner Wahl zeigen; nur dieser Vergleich fängt das ab. Für Skripte gibt es `--yes` (überspringt die Frage; der Vergleich bleibt Ihre Aufgabe). Der Kommentar (`--comment`) darf höchstens 200 Zeichen haben.
3. Klicken Sie im Panel auf „Erneut prüfen“. Die Karte zeigt „Auf allen Servern freigegeben“.

Weitere Befehle auf dem Server:

| Befehl | Wirkung |
|---|---|
| `opennexus images list` | zeigt die Liste dieses Servers und ob sie brauchbar ist |
| `sudo opennexus images revoke '<Schlüssel>'` | nimmt die Freigabe zurück; laufende Dienste dieses Images werden von nexusd bei der nächsten Prüfung angehalten (alle fünf Minuten; nicht gelöscht). Der Befehl sagt dazu, ob nexusd läuft. **Läuft nexusd nicht, hält nichts den Dienst an:** starten Sie nexusd (`systemctl start nexusd`) oder halten Sie die Instanz selbst an (`incus stop <Instanz>`). |

Zustände je Server in der Karte:

| Zustand | Bedeutung |
|---|---|
| Freigegeben | Das Image (Name **und** Digest) steht auf der Liste des Servers. |
| Noch nicht freigegeben | Der Befehl wurde auf diesem Server noch nicht ausgeführt. Installationen scheitern mit „nicht freigegeben“ (`image.not_approved`). |
| Liste unbrauchbar | Die Datei `/etc/opennexus/approved-images` oder ihr Ordner gehört nicht root oder ist für andere beschreibbar. nexusd ignoriert sie dann vollständig (es ist nichts freigegeben). Besitzer und Rechte reparieren: `sudo chown root:root /etc/opennexus/approved-images && sudo chmod 0644 /etc/opennexus/approved-images`. |
| Nicht erreichbar | Der Server antwortet nicht; später erneut prüfen. |

Gut zu wissen:

- Eine Freigabe gilt für **genau dieses Image und diesen Digest**. Eine neue Version des Images (neuer Digest) braucht eine neue Freigabe, bevor Sie die neue Vorlagenversion veröffentlichen.
- Die Freigabe ist **keine Prüfung des Inhalts**. Prüfen Sie Herkunft und Inhalt des Images selbst (siehe Vertrauensstufe).
- **Neustart des Servers:** Dienste aus Images starten **nicht** durch Incus (Autostart ist für sie immer aus), sondern durch nexusd, nachdem es Abweichung, Freigabe und Kernel-Fähigkeiten geprüft hat. Ist nexusd nicht aktiv, läuft nach einem Neustart kein Image-Dienst. nexusd wiederholt diese Prüfung bis zu zehn Minuten, wenn Incus oder die Zelle noch nicht bereit ist, und prüft danach alle fünf Minuten erneut.
- **Wiederanlauf nach Reparatur:** Ein Dienst, den nexusd wegen fehlender Freigabe, Abweichung oder weil er keiner Zelle mehr gehört angehalten hat, startet **nicht von selbst wieder**, auch wenn Sie die Freigabe erneuern oder die Liste reparieren. Starten Sie ihn im Panel (`workload.start`); nexusd prüft dann erneut.
- **Adressraum:** Jede Aktualisierung eines Dienstes hält seine alte Adresse 30 Minuten im gemeinsamen /24 des Servers zurück (ebenso die Adresse einer gelöschten Zelle). Sehr viele Aktualisierungen in kurzer Zeit (rund 240 in 30 Minuten) erschöpfen den Adressraum; dann scheitern neue Zellen und Aktualisierungen mit „keine freie Adresse“ bis die Sperrzeit abläuft.
- Neue Server (`scripts/host-setup.sh`) bekommen eine leere Liste. Ohne Eintrag startet dort kein Image-Dienst.
- Wer **root auf dem Server** ist, kann Images freigeben. Schützen Sie den Server-Zugang entsprechend.

## Wenn etwas nicht klappt

| Meldung | Bedeutung und Lösung |
|---|---|
| `image.registry_forbidden` | Die Registry steht nicht (mehr) in der Allowlist. Eintragen oder wieder erlauben. |
| `platform.image_unpinned` | Der Digest fehlt oder ist ungültig. „Digest auflösen“ nutzen. |
| `image.operator_only` | Nur Betreiber dürfen Images auflösen oder Image-Vorlagen pflegen. |
| `image.not_approved` | Das Image steht nicht auf der Freigabeliste dieses Servers. Befehl aus der Karte „Auf Server freigeben“ auf dem Server ausführen. |
| `image.unsupported_platform`, `image.too_large` | Das Image passt nicht zur Plattform oder ist zu groß. Ein anderes Image oder Tag wählen. |
| `image.pull_failed`, `image.digest_mismatch` | Laden fehlgeschlagen oder das Image passt nicht zum Digest. Der laufende Dienst bleibt unverändert; Digest neu auflösen und prüfen. |
| `container.volume_invalid` | Pfad, Name oder Größe eines Datenträgers prüfen (das Feld steht in der Meldung). |
| `limit.exceeded` | Der Tarif des Kunden reicht für Zelle, Dienste und Datenträger zusammen nicht. |
| `container.runtime_unsupported_tier` | Gehärtete und dedizierte Umgebungen führen noch keine Container-Dienste aus. |
| `incus.oci_unsupported` | Der Server kennt die OCI-Erweiterung noch nicht (Incus aktualisieren). |
