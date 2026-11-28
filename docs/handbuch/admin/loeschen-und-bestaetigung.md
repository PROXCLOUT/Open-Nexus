# Löschen und Bestätigung (Löschrichtlinie)

Wo: Einstellungen › Sicherheit › **Löschen & Bestätigung**. Hier legen Sie fest, ob Betreiber für zerstörerische Aktionen einen Grund nennen müssen und ob die erneute Anmeldung mit einem Passkey erfolgen muss.

> Stand: umgesetzt gegen das Fake-Backend (Entwicklungsstand 2026-11-28). Auf einem echten Host noch nicht ausprobiert.

## Was die Richtlinie regelt

Die Richtlinie gilt **nur für Betreiber** (Kunden bleiben unverändert) und für die zerstörerischen Aktionen: Löschen, Zurücksetzen, Bereinigen („Endgültig löschen nach Wartezeit“) und **Jetzt endgültig löschen**. Das sind Kunde, Abonnement, Projekt, Umgebung (Löschen, Zurücksetzen, Bereinigen, Jetzt endgültig löschen), Service, Mail-Domain und Postfach (Löschen, Jetzt endgültig löschen), Sicherung und eine entfernte Erweiterung.

| Einstellung | Standard | Wirkung |
|---|---|---|
| **Grund für Löschungen verlangen** (`deletion.requireReason`) | an | Bestätigt ein Betreiber eine solche Aktion ohne Grund (3 bis 500 Zeichen), lehnt der Server mit `422` ab. Der Plan braucht keinen Grund, nur die Bestätigung; bei „Jetzt endgültig löschen“ schon der Plan. Ist die Einstellung aus, ist der Grund freiwillig; wird trotzdem einer angegeben, wird er gespeichert. |
| **Bestätigung der Betreiber** (`deletion.confirmMethod`) | Passwort | `Passwort`: die erneute Anmeldung mit Passwort, Code oder Passkey genügt. `Nur Passkey`: sie muss mit einem Passkey (WebAuthn) erfolgen, sonst antwortet der Server `403 auth.passkey_required`. Die Passkey-Signatur der zweiten Freigabe zählt als solcher Nachweis. |

Die Prüfung läuft **auf dem Server**, nicht nur im Dialog: Ein Skript, das die API direkt aufruft, wird genauso abgewiesen.

## Was Sie beim Löschen sehen

Der Löschdialog eines Betreibers zeigt **„Ihre Regeln fürs Löschen“**: ob ein Grund verlangt wird, ob die Bestätigung ein Passkey sein muss, und den Hinweis auf die zweite Signatur. Das Feld **Grund** steht direkt darunter und muss bei Pflicht ausgefüllt sein, bevor sich der Bestätigen-Knopf aktivieren lässt. Verlangt die Richtlinie einen Passkey und Sie hatten sich eben mit dem Passwort bestätigt, öffnet sich die erneute Anmeldung **nur mit dem Passkey**.

Betreiber ohne eingerichteten Passkey können bei der Einstellung „Nur Passkey“ nicht löschen. Richten Sie vorher Passkeys ein (Konto › Sicherheit).

## Was die Richtlinie nicht abschalten kann

Für **unumkehrbare** Vorgänge verlangt nexusd (der einzige privilegierte Prozess auf dem Server) **immer** zusätzlich die zweite Signatur mit einem Passkey auf der Freigabeseite ([ADR-0017](../../decisions/adr-0017-pruefpunkt-1-entscheidungen.md), [Freigaben einrichten](freigaben-einrichten.md)). Das gilt unabhängig von dieser Richtlinie und lässt sich im Panel bewusst nicht ausschalten: Ein Schalter im Panel könnte von genau der Person ausgeschaltet werden, die aufgehalten werden soll. Die Richtlinie ergänzt diese Sperre um Nachvollziehbarkeit (Grund) und einen stärkeren Nachweis vorab (Passkey statt Passwort).

## Protokoll

- Jede bestätigte zerstörerische Aktion eines Betreibers schreibt `operator.destructive.requested` mit der Aktion (`operation`), der Art der Bestätigung (`method`: `password`, `totp`, `passkey`) und dem Grund (`reason`), **bevor** die Aktion läuft. Bei „Jetzt endgültig löschen“ steht der Grund zusätzlich im Ereignis `…purged` (`purge_reason`) und ist für den Kunden sichtbar.
- Jede Änderung der Richtlinie steht als `settings.section.changed` (Abschnitt `deletion`, Feld, vorher, nachher) im Protokoll und verlangt die erneute Anmeldung.
- Eine abgelehnte Passkey-Pflicht steht als `reauth.required` (verweigert, `required_method: passkey`).
