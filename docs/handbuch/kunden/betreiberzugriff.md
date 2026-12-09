# Betreiberzugriff: Was der Betreiber sehen und tun kann

Eine offene Erklärung, welche Betreiberrollen was sehen und ausführen können, was wir bewusst in Kauf nehmen und wie Sie jeden Zugriff nachvollziehen.

> Stand: verfügbar (Entwicklungsstand). Grundlage: Entscheidung des Betreibers vom 2026-11-29 (Risikoliste R-03, R-12), [ADR-0021](../../decisions/adr-0021-operator-roles-content-access.md).

## Worum geht es?

Ihr Hosting läuft auf einem Server, den ein Betreiber verwaltet. Wer einen Server betreibt, kann technisch an Ihre Daten kommen. Wir sagen das offen und zeigen, welche Grenzen gelten und wo keine technische Grenze möglich ist.

## Die Betreiberrollen

| Rolle | Inhalte Ihrer Projekte (Dateien, Datenbanken, Postfächer, Protokolle) | Dienste ändern und ausrollen |
|---|---|---|
| **Administrator** | Darf lesen, **ohne** Ihre Freigabe. Jeder Zugriff steht in Ihrem Zugriffsprotokoll, auf Wunsch mit Benachrichtigung. | Ja |
| **Support** | Nur mit Ihrer **Support-Freigabe** und nur das, was Sie freigeben, für die gewählte Zeit. Auch Wege zu Inhalten (SSH-Benutzer, Cron-Aufträge, Postfach-Passwörter und Weiterleitungen, neue Mitglieder) brauchen die Freigabe. | Ja (siehe unten) |
| **Techniker** | Wie Support: nur mit Freigabe. | Ja, im Betrieb |
| **Nur lesen** | Nur mit Freigabe. | Nein |
| **Ältere eigene Rollen** (nur Altbestand; neue lassen sich seit 2026-12 nicht mehr anlegen) | Nur, wenn der Administrator der Rolle früher ausdrücklich „Kundeninhalte ohne Freigabe“ gegeben hat. Die Rechte sind eingefroren. | je nach früherer Auswahl |

## Was wir bewusst in Kauf nehmen

**Wer Dienste ändern oder ausrollen darf, kann Programme in Ihrem Container ausführen.** Ein Programm in Ihrem Container kann Ihre Dateien und Datenbanken lesen. Das lässt sich technisch nicht von der Betreuung trennen: Wer Ihre Website ausliefern oder reparieren soll, braucht diese Rechte. Deshalb gilt:

- Das ist eine **Entscheidung des Betreibers: akzeptiert (2026-11-29)**, nicht ein übersehener Fehler.
- Die Rolle Support ist **kein technischer Schutz** vor Inhalten, sondern ein organisatorischer: Sie begrenzt, was in der Oberfläche direkt angeboten wird, und sorgt dafür, dass jeder Weg sichtbar bleibt.
- Der Schutz besteht aus wenigen, namentlich bekannten Personen mit Rolle, Anmeldeschutz (Betreiber brauchen einen zweiten Faktor) und dem Protokoll unten.

## Wie Sie jeden Zugriff sehen

- **Zugriffsprotokoll** Ihres Abonnements: Jeder Zugriff auf Inhalte durch Betreiber, mit Datum, Person, Bereich und Inhaltstyp. Der Eintrag heißt „operator.content_access“.
- **Benachrichtigung:** Standardmäßig bekommen Inhaber Ihres Kunden eine Nachricht bei jedem Zugriff ohne Freigabe.
- **Als Kunde ansehen** (der Betreiber öffnet Ihr Panel in Ihrer Rolle): höchstens 60 Minuten, mit Banner, im Protokoll sichtbar.
- **Root in Ihrem Container** (Terminal im Notfall): braucht eine Begründung und steht mit dieser im Protokoll („operator.terminal_root“). Root gilt nur in Ihrem Container, nie auf dem Server.
- **Eine Root-Shell auf dem Server über das Panel gibt es nicht** (das frühere System-Terminal ist entfernt). Wartung am Server macht der Betreiber per SSH.

## Was Sie tun können

1. Öffnen Sie **Sicherheit › Support-Zugriff** und vergeben Sie Freigaben nur für das, was nötig ist, für kurze Zeit.
2. Lassen Sie die Benachrichtigung bei Betreiberzugriff **an**.
3. Prüfen Sie das Zugriffsprotokoll regelmäßig. Bei Unklarheiten fragen Sie den Betreiber über **Hilfe**.
4. Legen Sie besonders Vertrauliches (Zugangsdaten Dritter, personenbezogene Daten besonderer Kategorien) nur ab, wenn Sie dem Betreiber vertrauen: Der Betreiber ist Ihr Auftragsverarbeiter und bleibt es.

## Wie dieses Dokument zur Seite „Sicherheit › Support-Zugriff“ passt

Die Oberfläche zeigt dort eine Kurzfassung dieses Textes. Beide stammen aus derselben Entscheidung; bei Abweichungen gilt dieses Dokument.
