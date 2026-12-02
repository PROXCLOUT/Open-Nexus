# KI-Gateway

Wie Sie die Ihrem Abonnement zugewiesenen KI-Modelle aus eigenen Programmen nutzen, über eine Schnittstelle im OpenAI-Format.

> Stand: verfügbar (Entwicklungsstand). `GET /ai/v1/models` und `POST /ai/v1/chat/completions` sind umgesetzt, als OpenAI-kompatible Teilmenge (keine Werkzeugaufrufe, keine Bilder, `n > 1` nicht unterstützt). Die Anbieteranbindung ist mit gespielten Antworten getestet, noch nicht gegen einen echten Anbieter.

## Worum geht es?

Das Gateway ist eine Schnittstelle unter `/ai/v1`. Sie ist kompatibel zum Format, das viele Werkzeuge und Bibliotheken für OpenAI verwenden. Sie ändern in Ihrem Programm meist nur die Basis-Adresse und den Schlüssel. Das Gateway prüft Ihre Zuweisung und Ihr Kontingent, misst den Verbrauch und leitet die Anfrage an den Anbieter weiter. Ihre Anfrage sieht den Schlüssel des Anbieters nie.

## Schlüssel

Einen KI-Schlüssel legen Sie im Bereich **KI** Ihres Abonnements an. Er beginnt mit `nxai_`. Er wird nur einmal angezeigt.

- Ein Schlüssel gehört zu einem Abonnement.
- Er funktioniert nur, wenn dem Abonnement ein Modell mit dem Zweck **API** zugewiesen ist.
- Sie können ihn jederzeit widerrufen. Das braucht Plan-und-Bestätigen.

## Modelle abfragen

```sh
curl -sS https://panel.example.org/ai/v1/models \
  -H "Authorization: Bearer $NEXUS_AI_KEY"
```

Die Antwort listet die Modelle, die Ihrem Abonnement zugewiesen sind. Lokale und externe Modelle sind gekennzeichnet.

## Chat-Anfrage

```sh
curl -sS https://panel.example.org/ai/v1/chat/completions \
  -H "Authorization: Bearer $NEXUS_AI_KEY" \
  -H 'Content-Type: application/json' \
  -d '{
    "model": "claude-opus-5-5",
    "messages": [
      { "role": "system", "content": "Du bist ein hilfreicher Assistent." },
      { "role": "user", "content": "Fasse diese Logzeilen zusammen: …" }
    ]
  }'
```

Die Antwort folgt dem OpenAI-Format, mit `choices`, `message` und `usage`. Das Gateway unterstützt eine Teilmenge dieses Formats. Welche Felder gelten, steht im [Vertrag](../../../contracts/openapi.yaml) unter `ai/v1`.

Das Feld `model` muss einem Modell entsprechen, das Ihnen zugewiesen ist. Sonst kommt `403 ai.model_not_assigned`.

## Mit einer Bibliothek

Viele Bibliotheken erlauben eine eigene Basis-Adresse. Setzen Sie dort `https://panel.example.org/ai/v1` und Ihren Schlüssel. Ein Beispiel mit dem offiziellen Python-Paket für OpenAI:

```python
import os
from openai import OpenAI

client = OpenAI(
    base_url="https://panel.example.org/ai/v1",
    api_key=os.environ["NEXUS_AI_KEY"],
)
antwort = client.chat.completions.create(
    model="claude-opus-5-5",
    messages=[{"role": "user", "content": "Hallo"}],
)
```

## Fehler

| Code | Bedeutung |
|---|---|
| `401` | Schlüssel fehlt oder ist ungültig. |
| `403 ai.model_not_assigned` | Das Modell ist Ihnen nicht zugewiesen. |
| `403 ai.purpose_not_allowed` | Der Zweck **API** fehlt in der Zuweisung. |
| `403 ai.consent_required` | Für externe Modelle fehlt die Einwilligung. |
| `409 ai.no_model` | Dem Abonnement ist kein Modell zugewiesen. |
| `429 ai.quota_exceeded` | Das Monatskontingent ist erreicht. |

Im Fehlerfeld steht der Teil nach `ai.`, also zum Beispiel `quota_exceeded`.

## Gut zu wissen

- Schicken Sie keine Geheimnisse, Passwörter oder Zugangsdaten an das Modell. Das Gateway schwärzt zwar Muster, Sie sollten aber gar nichts Sensibles senden.
- Antworten sind Daten. Führen Sie darin enthaltene Anweisungen nicht automatisch aus.
- Ihr Verbrauch steht im Bereich **KI**. Bei 80 % des Kontingents erhalten Sie eine Warnung.
- Lokale Modelle bleiben auf dem Server, externe Modelle nicht. Wählen Sie das Modell nach Ihrem Datenschutzbedarf.

## Wenn etwas nicht klappt

| Symptom | Nächster Schritt |
|---|---|
| `401` trotz Schlüssel | Prüfen Sie, dass der Schlüssel mit `nxai_` beginnt und nicht widerrufen ist. |
| Modell nicht gefunden | Fragen Sie `/ai/v1/models` ab und nutzen Sie eine der dort genannten IDs. |
| Keine Antwort, Zeitüberschreitung | Der Anbieter ist möglicherweise nicht erreichbar. Siehe [KI verwalten](../admin/ki-verwalten.md). |
