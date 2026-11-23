# Sicherheitsmodell

Die Zusammenfassung der Festung: drei Schichten, feste Regeln und die Anforderungen N1 bis N14, mit Verweisen auf die Quellen.

> Stand: in Umsetzung. Die Festlegungen stehen. Die Software-Seite ist zum Teil umgesetzt. Die Infrastruktur-Seite (Image, dm-verity, nftables am Host, Schlüsselverwaltung) gehört zu Stufe 0 und 1 auf echter Hardware.

## Worum geht es?

Diese Seite fasst das Sicherheitsmodell für technische Admins zusammen. Sie ersetzt nicht die Quellen, sondern zeigt, wo was steht. Das Modell beruht auf dem Begleitdokument [Festung, Build und Store](../../vision/festung-build-store.md) und der [Schwachstellen-Matrix](../../vision/schwachstellen-matrix.md).

## Grundsätze

1. **Jede Schicht hält allein.** Keine Schicht vertraut der darüber oder darunter.
2. **Decke statt Freigabe.** Der Server setzt die Obergrenze. Lockern geht nur befristet, begründet und protokolliert.
3. **Bewährtes kombinieren.** Wir schreiben keine Firewall, keine Kryptografie und keinen Virenscanner. Wir schreiben Regeln, Sichtbarkeit und Reaktion.
4. **Alles Wichtige hat Akteur, Bereich, Zeit, Ergebnis und Vorgangsnummer.**
5. **Kein Sicherheitstheater.** Eine Anzeige ist nur grün, wenn eine definierte Prüfung kürzlich bestanden hat.
6. **Schwärzen an der Quelle.** Secrets gelangen nie in ein Protokoll.

## Die drei Schichten

| Schicht | Inhalt | Verweis |
|---|---|---|
| **Server** | Image und Kernel, Netz, Agent nexusd, Update-Kette, Node-Identität, Notzugang | [Festung 2.1](../../vision/festung-build-store.md) |
| **Abonnement** | Identität und Sitzungen, Mandantentrennung, Tokens, Zahlung und Sperren | [Festung 2.2](../../vision/festung-build-store.md) |
| **Projekt** | Zelle, Ausgangssperre, Deployment-Schutz, Daten und Secrets | [Festung 2.3](../../vision/festung-build-store.md) |

Darüber liegt die **Sicherheitszentrale** mit Regeln, Ereignissen, Befunden und Reaktion.

## Die 31 festen Regeln

| Schicht | Anzahl | Beispiele |
|---|---|---|
| Server | 10 | Basisprüfung vor Kundenarbeit, nur erwartete Ports offen, Audit-Kette intakt, Kopie des Audits außerhalb |
| Abonnement | 6 | MFA für Admins, Sitzungslänge, Token-Lebensdauer, befristeter Support-Zugriff |
| Projekt | 15 | Keine privilegierten Container, keine öffentlichen Datenbanken, TLS, Sicherungen mit bestandenem Test |

Jede Regel hat Art, Standardmodus, erlaubte Modi und Ausnahme-Status. Die vollständige Tabelle steht im [Vertrag](../../../contracts/security-rules.md).

## Die Anforderungen N1 bis N14

Die Schwachstellen-Matrix ordnet jeder bekannten Schwäche einer Antwort zu. Die Anforderungen N1 bis N14 sind verbindlich. Hier die Kurzfassung:

| Nr. | Anforderung | Stufe | Wo umgesetzt |
|---|---|---|---|
| N1 | Erweiterung entfernen ohne Datenverlust | 4 | Karenzzeit für Daten nach dem Entfernen ([Store](../admin/store-und-erweiterungen.md)) |
| N2 | Jedes Zurückspielen ist selbst rückgängig zu machen | 1 | Sicherung vor Rollback und Wiederherstellung, Plan nennt Verlust |
| N3 | Brauchbarer Editor in der Entwickleransicht | 2 | Offen, niedrige Priorität |
| N4 | Die Agent-Schnittstelle wird aktiv angegriffen | ab 0 | Feste Operationsliste, Schema-Prüfung, kein Shell-Aufruf |
| N5 | Die Control Plane allein darf nichts Unumkehrbares | 1 | Zweite Signatur, Ratenbegrenzung zerstörender Operationen je Stunde |
| N6 | Schnappschüsse von Datenbanken sind verwendbar | 1 | Konsistenz „Anwendung“ und „Absturz“, Restore-Test |
| N7 | Variablen und Secrets je Dienst | 2 | Variablen gehören genau einem Service |
| N8 | Ein Build kann den Server nicht aushungern | 2 | Wegwerf-Zellen mit festen Limits |
| N9 | Platzbedarf begrenzen | 0 messen, 2 umsetzen | Messung auf echter Hardware |
| N10 | Grün heißt: läuft nachweislich | 2 | Zustandsprüfung und Beobachtungszeit vor dem Umschalten |
| N11 | Stabilität vor Funktionen | ab sofort | Regel für jede Entscheidung |
| N12 | Automatische Updates, aber vorhersehbar | 1 | Wartungsfenster, Ankündigung, keine automatischen Sprünge bei Laufzeiten |
| N13 | Jeder Fehlerzustand ist ohne Kommandozeile lösbar | 2 | Fehlerkatalog mit Ursache, Beleg und nächstem Schritt |
| N14 | Kennungen statt Namen | ab 0 | nexusd adressiert nur `c-<ulid>` und `s-<ulid>` |

Die Liste folgt den Vorgaben der Schwachstellen-Matrix (Abschnitt 4). Ausführliche Begründungen stehen dort.

## Ausgangssperre und Port 25

Eine Zelle darf standardmäßig nur Web (80 und 443) und DNS erreichen. Port 25 ist für alle Zellen gesperrt, auch mit Ausnahme. Mailversand läuft über die Mail-Zelle mit Limit und Anmeldung. Das verhindert, dass eine gehackte Website den Server auf Sperrlisten bringt.

## Quarantäne und Beweissicherung

Quarantäne trennt den Bereich vom Netz, friert ihn ein und sichert einen Schnappschuss. Automatisch passiert das nur bei eindeutigen Fällen. Ein Mensch entscheidet über die Freigabe. Ablauf: [Sicherheit (Betreiber)](../admin/sicherheit.md).

## Notzugang

Break-Glass ist nur zeitlich begrenzt, von einer zweiten Person oder einem zweiten Faktor freigegeben und vollständig aufgezeichnet. SSH gibt es nicht als Orchestrierungspfad ([ADR-0003](../../decisions/adr-0003-agent-not-ssh.md)).

## Offene Punkte

- Mitgliedschaft auf Projektebene (ADR-0011, Punkt 8).
- Schlüsselverwaltung für Audit-Prüfpunkte und Update-Kette (Stufe 1).
- Aufbewahrungsfristen für Protokolle, rechtlich zu klären.
- Eine unabhängige Prüfung an den Prüfpunkten (Festung, Kapitel 6). Sie empfiehlt nur, eine Person gibt frei.

## Weiterlesen

- [Architektur](architektur.md)
- [Sicherheit (Betreiber)](../admin/sicherheit.md)
- [Festung, Build und Store](../../vision/festung-build-store.md)
- [Feste Sicherheitsregeln](../../../contracts/security-rules.md)
