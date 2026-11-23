# Rechnungen und Zahlung

Wie Ihr Abonnement bezahlt wird, wo Sie Rechnungen finden und was bei einer ausbleibenden Zahlung passiert.

> Stand: in Umsetzung. Die Anbindung an den Zahlungsdienst Stripe ist geplant, aber noch nicht im Code. Die Details zum Ablauf folgen. Diese Seite beschreibt das Ziel.

## Worum geht es?

Ihr Abonnement kostet einen festen Betrag je Monat oder Jahr. Die Zahlung läuft über einen Zahlungsdienst. Sie sehen Ihre Rechnungen und den Zahlungsstatus im Panel, sofern der Betreiber die Anbindung aktiviert hat.

## Was Sie sehen sollen

- Ihren aktuellen Plan und den Betrag.
- Ihre Rechnungen als Liste mit Datum und Status.
- Ob die letzte Zahlung eingegangen ist.
- Eine Zahlungsseite des Anbieters, auf der Sie Ihre Zahlungsart ändern. Die Eingabe von Kartendaten erfolgt dort, nie in unserem Panel.

## Ablauf bei ausbleibender Zahlung

Wenn eine Zahlung fehlschlägt, passiert Folgendes. Die Fristen legt der Betreiber fest, sie stehen im Panel.

```text
Zahlung schlägt fehl
    │
    ▼
Sie erhalten eine Benachrichtigung mit dem Hinweis und einem Link zur Zahlung
    │
    ▼
Zahlungsfrist läuft  ──► Ihre Daten bleiben vollständig erhalten
    │                    Ihre Websites laufen weiter
    │
    ▼ Frist abgelaufen, noch keine Zahlung
Abonnement wird gesperrt
    │   • Sie können nichts Neues anlegen
    │   • Bestehende Dienste werden angehalten, nicht gelöscht  (Details folgen)
    │   • Ihre Daten und Sicherungen bleiben erhalten
    │
    ▼ Zahlung geht ein
Abonnement wird wieder freigegeben
```

Der entscheidende Punkt: Eine ausbleibende Zahlung führt nie zu sofortigem Datenverlust. Daten werden bei einer Sperre nicht gelöscht. Eine endgültige Löschung braucht eine angekündigte Frist.

## Schritt für Schritt: Zahlungsart ändern

1. Öffnen Sie **Abonnements** und wählen Sie Ihr Abonnement.
2. Wählen Sie den Bereich für Rechnungen und Zahlung.
3. Öffnen Sie die Zahlungsseite des Anbieters und hinterlegen Sie Ihre neue Zahlungsart dort.
4. Die Bestätigung kommt zurück ins Panel. Der Status aktualisiert sich.

## Gut zu wissen

- Rechnungen sind zusätzlich über Ihren Zahlungsdienst abrufbar. Das Panel zeigt die Liste, der Anbieter bleibt die Quelle für Belege.
- Zahlungsstatus wird nur aus der geprüften Quelle übernommen, also vom Zahlungsdienst. Ein Klick im Panel allein ändert den Status nicht.
- Kartendaten gelangen nie auf unsere Server.

## Wenn etwas nicht klappt

| Problem | Nächster Schritt |
|---|---|
| Die Zahlung wurde abgelehnt. | Prüfen Sie Ihre Zahlungsart und das Limit Ihrer Karte. Hinterlegen Sie eine andere Zahlungsart. |
| Ihr Abonnement ist gesperrt, obwohl Sie bezahlt haben. | Die Freigabe kann einige Zeit dauern. Melden Sie sich über [Hilfe anfordern](hilfe-anfordern.md) mit dem Zahlungsbeleg. |
| Sie finden keine Rechnung. | Prüfen Sie den Zeitraum. Bleibt sie unauffindbar, wenden Sie sich an den Betreiber. |

Für Betreiber: [Abrechnung mit Stripe](../admin/abrechnung-stripe.md).
