# Server sperren

So trennen Sie einen Server sofort vom Verbund, zum Beispiel bei Verdacht auf Einbruch oder wenn Sie ihn ausmustern. Gehört zu [Server verbinden](server-verbinden.md).

> Stand: Code vollständig, aber wie das Verbinden hinter dem Schalter `NEXUS_MULTI_NODE_ENABLED` gesperrt, bis die Abnahme mit zwei Servern bestanden ist (A8 prüft die Sekunde). Entwurf: [ADR-0029](../../decisions/adr-0029-multi-node-sicher.md).

## Was Sperren bewirkt

- Der Server verschwindet aus der Liste der aufgenommenen Server auf dem Hauptserver (`admitted-nodes.json`). Nur diese Liste bestimmt, wohin sich das Relay verbindet.
- Die Firewall des Relays erlaubt die Adresse des Servers **nicht mehr** (atomar ausgetauscht). Jeder Aufruf scheitert **innerhalb einer Sekunde** mit `node.not_admitted`; es findet kein Verbindungsversuch mehr statt.
- Laufende Verbindungen werden gekappt, zwischengespeicherte Schlüssel verworfen. Der Status steht auf **revoked**.
- Sperren braucht **keine** zweite Signatur: im Notfall zählt Geschwindigkeit. Das Wiederaufnehmen braucht sie.

## Schritt für Schritt

1. **System → Server**, den Server wählen, **Sperren**. Bestätigen.
2. Prüfen Sie, dass der Status **revoked** zeigt und im Protokoll `node.revoked` steht.

## Was Sperren nicht tut

Der Server läuft weiter, und seine Kundendaten sind noch da. Wenn er kompromittiert sein könnte, beachten Sie:

1. **Kundenarbeit umziehen** (Sicherung auf einen anderen Server einspielen), solange Sie dem Server noch trauen können. Nach einer Sperre erreicht das Panel ihn nicht mehr.
2. **Zugangsdaten rotieren**, die auf dem Server lagen. Der Server selbst hat keine Zugangsdaten zum Hauptserver; nur was Sie ihm gegeben haben, ist betroffen. Nach dem Sperren zeigt die Seite des Servers die **Checkliste „Nach dem Sperren tauschen“** mit den betroffenen Projekten (aus den Zellen, die dort lagen) und den Schritten zum Abhaken:
   - je Projekt: Geheimnisse und Umgebungsvariablen der Anwendungen, Datenbank-Passwörter, Zugänge für den Mailversand (SMTP), API-Schlüssel und Tokens fremder Dienste, Deploy-Schlüssel und Git-Zugänge;
   - für den Server: Routen und DNS auf andere Server, Zertifikate, deren Schlüssel dort lagen, offene Terminal- und Dateisitzungen und SSH-Zugänge, Zugänge zu Sicherungszielen, Neuinstallation vor einem neuen Beitritt.

   Das Panel tauscht nichts davon automatisch. Die Liste gibt es auch per API: `GET /api/v1/system/nodes/{nodeId}/revoke-checklist`.
3. **Server neu aufsetzen** statt weiterverwenden. Ein später wieder angeschlossener Server braucht eine **neue** Beitrittsdatei und eine neue Aufnahme mit Passkey.
4. Port 7701 in der Firewall des Anbieters für den Hauptserver schließen, wenn der Server dauerhaft entfällt.

## Wenn etwas nicht klappt

| Meldung | Ursache | Nächster Schritt |
|---|---|---|
| Sperren scheitert, weil der Hauptserver nicht antwortet. | nexusd auf dem Hauptserver ist gestört. | `sudo opennexus status`; zur Not Port 7701 in der Firewall des Anbieters für den Server schließen. |
| Der Server erscheint nach dem Sperren wieder. | Es wurde eine neue Beitrittsdatei angewendet und aufgenommen. | Prüfen Sie im Protokoll, wer aufgenommen hat (`node.admitted`). |

Weitere Zustände: [Fehlerbehebung](fehlerbehebung.md).
