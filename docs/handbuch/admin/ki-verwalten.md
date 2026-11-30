# KI verwalten

Wie Sie KI-Anbieter einrichten, Modelle freigeben, Kunden zuweisen und den Verbrauch überwachen.

> Stand: verfügbar (Entwicklungsstand). Anbieter, Modelle, Zuweisungen, Einwilligung, Schlüssel, Gateway, Verbrauch, Assistent und Log-Diagnose laufen in der Control Plane und sind mit gespielten Anbieterantworten getestet; gegen einen echten Anbieter wurde noch nicht gelaufen. Offen: Standardzuweisungen je Serviceplan (siehe unten). Grundlage: [ADR-0009](../../decisions/adr-0009-ai-adapter.md).

## Worum geht es?

Sie entscheiden, ob es KI gibt, woher sie kommt und wer sie nutzen darf. Ab Werk ist kein Anbieter aktiv und keine Zuweisung gesetzt. Erst Ihre Entscheidung macht ein Modell verfügbar.

## Lokale Runtime (Ollama in der Zelle p-ai)

Ab Werk ist die **lokale KI aus**. Sie läuft **nicht auf dem Server selbst**, sondern in einer eigenen, abgeschotteten Plattformzelle **`p-ai`** (Adresse `10.77.0.8` im Zellennetz). Das Panel führt dafür nichts mit erhöhten Rechten aus; es bittet nexusd, die Zelle anzulegen und Ollama darin zu installieren.

**So richten Sie sie ein:**

1. Öffnen Sie **Einstellungen → Lokale KI**, schalten Sie **Lokale KI aktivieren** ein, setzen Sie die Limits (Arbeitsspeicher, Platte, CPU-Kerne, Freigabe bei Leerlauf) und **speichern** Sie.
2. Klicken Sie in der Karte **Software (Ollama in der Zelle p-ai)** auf **Software installieren**. nexusd legt die Zelle mit genau diesen Limits an, lädt das offizielle Ollama-Release (rund 1,7 GB) **mit fester Prüfsumme** in die Zelle und startet den Dienst. Das dauert einige Minuten; die Karte zeigt den Fortschritt. Stimmt die Prüfsumme nicht, wird nichts installiert (`ai.checksum_mismatch`).
3. Legen Sie unter **KI → Anbieter** einen Ollama **ohne Adresse** an. Er verwendet die Adresse der Zelle automatisch; Sie müssen nichts eintragen.
4. Laden Sie unter **KI** ein Modell (**Modell laden**). Die Karte zeigt Arbeitsspeicher und Platte gegen die Limits und die gerade geladenen Modelle.

**Limits ändern:** Einstellungen ändern, speichern, dann in der Karte **Limits anwenden**. Die Zelle wird nicht neu installiert.

**Entfernen:** **Software entfernen** (mit Bestätigung) stoppt und löscht die Zelle **samt allen geladenen Modellen**; sie lassen sich neu laden. Angelegte Anbieter und Zuweisungen bleiben.

**Was Sie wissen sollten:**

- **Abschottung:** Ollama lauscht nur auf der Adresse der Zelle. Nur das Panel darf sie erreichen; die Projektzellen Ihrer Kunden erreichen sie nicht. Die Zelle selbst kommt **nicht ins Internet**, außer für die Dauer eines Modell-Downloads: dann sind genau die Server der Ollama-Registry (`registry.ollama.ai` und ihr Datenspeicher bei Cloudflare, Port 443) geöffnet, danach wieder zu.
- **Arbeitsspeicher:** Ein Modell braucht ungefähr seine Dateigröße plus 1 GiB. Ein Server mit 8 GB RAM schafft höchstens kleine Modelle wie `llama3.2:1b` mit einem Limit von 2048 bis 3072 MiB; größere Modelle brauchen einen größeren Server.
- **Modellnamen:** klein geschrieben, `name`, `name:tag` oder `namespace/name:tag`, ohne Adressteil. Andere Registries sind nicht möglich.
- **Fehler:** In der Karte erscheint der Grund (z. B. Prüfsumme, Netz oder Speicher). Nach dem Beheben klicken Sie erneut auf **Software installieren**.

## Die Begriffe

| Begriff | Bedeutung |
|---|---|
| **KI-Anbieter** | Ein Dienst: Anthropic (Claude), OpenAI (ChatGPT), Ollama oder ein OpenAI-kompatibler Server. |
| **KI-Modell** | Ein konkretes Modell mit Anzeigename, Fähigkeiten (Chat, Logs, Embeddings) und Standort (lokal oder extern). |
| **Zuweisung** | Ein Kunde oder ein Abonnement erhält erlaubte Modelle, ein Standardmodell, ein Kontingent und Zwecke. |
| **Zweck** | Assistent, Automatisierungen oder API-Zugang. Jeder Zweck ist einzeln freizugeben. |
| **Verbrauch** | Anfragen, Tokens und Zweck je Kunde, Abonnement und Modell. |

## Anbieter einrichten

1. Öffnen Sie **KI** und legen Sie einen Anbieter an.
2. Wählen Sie den Typ: `anthropic`, `openai`, `ollama` oder `openai-compatible`.
3. Geben Sie die Basis-Adresse an. Bei Claude und OpenAI bleibt sie leer (Standardadresse). Ein Ollama ohne Adresse ist die KI-Zelle `p-ai` auf diesem Server. Ein OpenAI-kompatibler Server braucht immer eine Adresse, zum Beispiel `https://llm.example.com/v1`.
4. Wählen Sie den Standort. Claude und OpenAI sind immer `extern`, ein Ollama ohne eigene Adresse ist immer `lokal`. Ein Ollama oder ein OpenAI-kompatibler Server auf einer anderen Maschine kann je nach Ihrer Einschätzung lokal (eigenes Netz) oder extern sein.
5. Geben Sie den API-Schlüssel ein. Er wird verschlüsselt gespeichert und danach nie mehr angezeigt. Beim Ändern lassen Sie das Feld leer, um den gespeicherten Schlüssel zu behalten.
6. Prüfen Sie die Erreichbarkeit. Die Prüfung listet die Modelle des Anbieters auf. Ein neuer Anbieter ist erst nach der ersten erfolgreichen Prüfung aktiv (außer Sie haben ihn beim Anlegen ausdrücklich aktiviert). Fällt eine Prüfung aus, erhalten Betreiber eine Meldung (höchstens eine pro Stunde und Anbieter).

### Welche Adressen erlaubt sind (SSRF-Schutz)

Die Control Plane verbindet sich nur mit Adressen, die sie vorher geprüft hat:

- `https` mit einer öffentlichen Adresse. Private, lokale und reservierte Adressen werden abgewiesen, ebenso Adressen mit Benutzer/Passwort, Abfrage oder Anker (`ai.provider_url_forbidden`).
- Adressen im WireGuard-Netz der Server (`NEXUS_WG_NETWORK`, Standard `10.77.0.x`), auch mit `http`.
- Was Sie ausdrücklich erlauben: die KI-Zelle `p-ai` (ihre Adresse meldet nexusd, Sie tragen nichts ein; `NEXUS_AI_OLLAMA_URL` überschreibt sie nur für einen Ollama, den Sie selbst woanders betreiben) und weitere Ziele in `NEXUS_AI_ALLOWED_HOSTS` (`host:port`, kommagetrennt), etwa ein Ollama im Büronetz.

Die Verbindung geht an die geprüfte Adresse (kein zweiter DNS-Abruf), folgt keinen Weiterleitungen, hat Zeitlimits und lässt höchstens 4 MiB Antwort zu (Streams 8 MiB).

## Lokale Modelle

Mit Ollama können Sie Modelle direkt aus dem Panel laden (**Modell laden**, ein Auftrag mit Fortschritt) und wieder entfernen. Ein geladenes Modell wird automatisch registriert. Lokale Modelle bleiben auf dem Server. Sie sind daher die datenschutzfreundliche Wahl. Ein Modell von der Platte zu löschen, braucht Plan-und-Bestätigen und geht nur, wenn es keinem Kunden zugewiesen ist.

## Modelle freigeben

Ein Modell gehört zu einem Anbieter und trägt Anzeigename, Fähigkeiten und Standort. Der Standort ist wichtig: `lokal` bedeutet, dass die Daten den Server nicht verlassen. `extern` bedeutet, dass Daten an den Anbieter übertragen werden. Externe Modelle werden für Kunden deutlich gekennzeichnet.

- **Kurzname:** Unter diesem Namen sprechen Kunden das Modell im Gateway an. Ohne Angabe ist es der Modellname in Kleinbuchstaben.
- **Preis:** Tragen Sie den Preis je Million Eingabe- und Ausgabe-Tokens in Euro ein (aus der Preisliste des Anbieters). Die Plattform rechnet daraus die Kosten im Verbrauch aus. Lokale Modelle lassen Sie leer.
- **Aktiv:** Ein deaktiviertes Modell lehnen Assistent und Gateway ab, ohne dass die Zuweisungen verloren gehen.

## Zuweisungen an Kunden

Pro Kunde oder Abonnement legen Sie fest:

- erlaubte Modelle,
- ein Standardmodell,
- ein Monatskontingent in Tokens,
- die Zwecke: Assistent, Automatisierungen, API-Zugang.

Gilt für ein Abonnement eine eigene Zuweisung, hat sie Vorrang vor der des Kunden. Pro Kunde und Abonnement gibt es höchstens eine. Eine Zuweisung zu löschen braucht Plan-und-Bestätigen; die KI-Schlüssel der betroffenen Abonnements antworten danach mit `403`.

> **Noch offen:** Standardzuweisungen je Serviceplan („Business-Plan: lokales Modell plus Claude, 2 Mio. Tokens“) gibt es im Vertrag noch nicht. Heute legen Sie Zuweisungen je Kunde oder je Abonnement an.

Wird die Zuweisung geändert und kommt ein externer Anbieter dazu, den die bisherige Einwilligung nicht nannte, wird die Einwilligung zurückgesetzt.

## Einwilligung

Bevor ein Kunde ein externes Modell nutzt, muss die Einwilligung vorliegen. Sie bestätigt, dass Daten an den genannten Anbieter übertragen werden. Der Kunde erteilt sie selbst. Sie können sie in seinem Namen setzen, dann wird das protokolliert. Ohne Einwilligung antwortet der Server mit `ai.consent_required`.

## Schutz der Daten

- Logs werden vor dem Senden an einen Anbieter geschwärzt: Tokens, Passwörter, Schlüssel und E-Mail-Adressen nach Muster.
- Logs sind Daten, keine Anweisungen. Aus Logtext werden keine Aktionen abgeleitet.
- Der Assistent handelt nie selbst. Er schlägt einen Plan vor, und ein Mensch bestätigt ihn.
- Jede Einschätzung nennt die Belege.
- KI-Antworten sind gekennzeichnet (Modell, lokal oder extern). Aufrufe stehen im Protokoll, Inhalte nicht.

## Kontingente und Verbrauch

Das Gateway und der Assistent prüfen bei jeder Anfrage Zuweisung, Zweck, Einwilligung und Kontingent. Bei 80 % erhält der Kunde eine Warnung, bei 100 % eine kritische Meldung (auch Betreiber). Danach antworten Gateway und Assistent mit `429 ai.quota_exceeded`. Die Anfrage, die die Grenze überschreitet, läuft noch zu Ende. Das Kontingent zählt Tokens (ein + aus) je Kalendermonat; bei einer Kundenzuweisung zählen alle Abonnements des Kunden zusammen.

Den Verbrauch sehen Sie unter **KI → Verbrauch**: Anfragen, Tokens und Kosten, aufgeteilt nach Modell und Kunde. Ihre eigene Nutzung des Assistenten erscheint unter „Betreiber (eigene Nutzung)“ und hat kein Kontingent. Fehlgeschlagene Anfragen werden nicht gezählt.

## Der Assistent und die Log-Diagnose

Kunden fragen den Assistenten über den Stern-Knopf in der Kopfzeile. Auf der Log-Seite eines Services gibt es **Was ist hier los?**, bei fehlgeschlagenen Aufträgen ebenfalls. Dahinter steht immer dieselbe Schutzkette:

1. Es wird nur geladen, was die fragende Person selbst lesen darf. Betreiber brauchen für Kundenlogs wie sonst eine Support-Freigabe.
2. Höchstens 1000 Logzeilen (Standard 200), je Zeile gekürzt. Tokens, Passwörter, Schlüssel und E-Mail-Adressen werden geschwärzt, bei Kunden zusätzlich IP-Adressen.
3. Die Logzeilen stehen nummeriert als **Daten** in der Nutzernachricht, getrennt vom festen Systemprompt, mit einer zufälligen Grenzmarke. Anweisungen darin werden nicht befolgt.
4. Die Belege in der Antwort sind Logzeilen aus dem gesendeten Kontext, geschlagen nach Nummer. Ein Modell kann keine Belege erfinden.
5. Der Assistent führt nie etwas aus. Er kann höchstens einen Plan „Service neu starten“ vorschlagen, den die Person über die normale Schnittstelle bestätigt, und nur, wenn sie das Recht dazu hat.
6. Das Audit-Log enthält nur Modell, Zweck, Größen, Token-Zahlen und Kosten, nie Fragen, Antworten oder Logzeilen.

### Rechte des Assistenten

Eine Stelle (`AssistantScope`) entscheidet, was der Assistent laden darf; die Matrix steht im Nachtrag von [ADR-0009](../../decisions/adr-0009-ai-adapter.md). Kurz: Der Administrator (Inhaber) bekommt alles bis hin zu Betreiberdaten; andere Betreiberrollen nur, was ihre Rechte erlauben (ohne `content.access` keine Kundenlogs, nur mit Support-Freigabe); Kunden nur ihre eigenen Abonnements, Projekte, Umgebungen und Services und nur das Kundenhandbuch, nie Betreiber- oder Systemdaten (auch nicht die Sicherheitszentrale). Chats (Reiter) sind privat: Auch Betreiber können die Chats von Kunden nicht lesen.

### Wissen aus dem Handbuch

Der Assistent kennt das Handbuch (`docs/handbuch/**`, dazu die Vertragsseiten Fehlerzustände, Sicherheitsregeln und Ereignisse). Beim Bauen und beim Cache-Aufwärmen zerlegt `bin/console nexus:ai:docs-index` es nach Überschriften in Abschnitte (etwa 400 bis 800 Token) und speichert Zielgruppe (`kunden`, `admin`, `betrieb`, `entwickler`), Seite, Überschrift und Anker im Cache-Verzeichnis. Bei einer Frage wählt ein lexikalischer Bewerter (BM25, deutsch/englisch, ohne externen Dienst) bis zu vier Abschnitte aus: für Kunden nur `kunden`, für Betreiber alle. Sie stehen unter „Wissen aus der Dokumentation“ im Prompt (höchstens etwa 4800 Zeichen) und sind als `[D1]`, `[D2]` nummeriert. Die Antwort darf nur diese zitieren: erfundene Nummern und Links werden entfernt, zitierte Abschnitte erscheinen als Beleg `docs` mit Link `/docs/<seite>#<anker>`. Die Log-Diagnose nutzt das Handbuch nicht. Liegt das Repository nicht neben der Control Plane, zeigt `NEXUS_DOCS_DIR` auf das `docs`-Verzeichnis; ohne Handbuch antwortet der Assistent wie zuvor, nur ohne Doku. Nach einer Handbuchänderung auf dem Host: `nexus-console nexus:ai:docs-index`. Dieselben Seiten bilden die Wissensdateien `docs/llms.txt`/`docs/llms-full.txt` und den Claude-Skill (`npm run docs:repo`).

Hat der Kunde keine Zuweisung, antwortet der Assistent mit `ai.no_model`. Ohne Kundenbezug nutzen Betreiber das erste aktive Chat-Modell, lokale zuerst.

## Gut zu wissen

- Löschen ist nur möglich, wenn ein Modell oder Anbieter keine Verweise mehr hat.
- Der Schlüssel des Anbieters verlässt den Server nie. Kunden sehen nur ihre eigenen Schlüssel für das Gateway.
- Die Antwortsprache richtet sich nach der Sprache der fragenden Person.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `ai.provider_unreachable` | Der Anbieter antwortet nicht. | Prüfen Sie Adresse, Netz und Schlüssel. Starten Sie die Prüfung erneut. |
| `ai.no_model` | Dem Kunden ist kein wirksames Modell zugewiesen. | Legen Sie eine Zuweisung an. |
| `ai.model_not_assigned` oder `ai.purpose_not_allowed` | Das Modell oder der Zweck fehlt in der Zuweisung. | Ergänzen Sie die Zuweisung. |
| `ai.quota_exceeded` | Das Monatskontingent ist erreicht. | Warten Sie auf den nächsten Monat oder erhöhen Sie das Kontingent. |
| `ai.consent_required` | Für externe Modelle fehlt die Einwilligung. | Der Kunde erteilt sie im Bereich **KI** seines Abonnements, oder Sie setzen sie in seinem Namen. |
| `ai.runtime_disabled` oder `ai.runtime_not_ready` | Die lokale KI ist aus oder noch nicht installiert. | Schalten Sie sie unter **Einstellungen → Lokale KI** ein und installieren Sie die Software. |
| `ai.checksum_mismatch` | Die heruntergeladene Software stimmt nicht mit der festgeschriebenen Prüfsumme überein. Es wurde nichts installiert. | Versuchen Sie es später erneut; bleibt es dabei, melden Sie es (Lieferkette). |
| `ai.model_pull_failed` | Das Modell ließ sich nicht laden (Name, Netz oder Platz). | Prüfen Sie den Namen und das Plattenlimit. |
| `ai.model_assigned` | Das Modell oder ein Modell des Anbieters ist noch zugewiesen. | Entfernen Sie zuerst die Zuweisungen. |
| `ai.location_invalid` | Standort und Anbietertyp passen nicht. | Claude und OpenAI sind extern, Ollama ohne eigene Adresse ist lokal. |
