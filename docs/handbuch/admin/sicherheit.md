# Sicherheit

Wie die Festung aufgebaut ist, welche Regeln gelten, wie Befunde, Quarantäne und Ausnahmen funktionieren und was Sie als Betreiber tun müssen.

> Stand: in Umsetzung. Der Regelkatalog (34 Regeln), die Ereignisse und die Schnittstellen für Befunde, Ausnahmen, Quarantäne, Beweise und Support-Freigaben sind festgelegt. Die Sicherheitszentrale im Panel ist noch nicht eingeblendet.

## Worum geht es?

Sicherheit ist bei OpenNexus keine einzelne Funktion, sondern drei Schichten, die jeweils allein schützen. Fällt eine Schicht aus, schützt die nächste. Die Schichten sind in [Festung, Build und Store](../../vision/festung-build-store.md) ausführlich beschrieben. Hier stehen die Bedienung und die Regeln, die Sie im Alltag brauchen.

## Die drei Schichten

| Schicht | Schutzgegenstand | Beispiele |
|---|---|---|
| **Server** | Das Fundament: Image, Netz, Agent, Update-Kette | Basisprüfung, unerwartete Ports, Audit-Kette |
| **Abonnement** | Der Kunde: Identität, Sitzungen, Rechte, Kontingente | MFA für Admins, Sitzungslänge, Befristung von Zugängen |
| **Projekt** | Die Anwendung und ihre Daten | Compose-Regeln, Datenbanken nie öffentlich, Sicherungen und Restore-Tests |

## Die 34 Regeln

Jede Regel gehört genau einer Schicht. Der vollständige Katalog mit Art, Modus und Ausnahmen steht im [Vertrag](../../../contracts/security-rules.md). Die Verteilung:

- Schicht Server: 10 Regeln, zum Beispiel Port 25 gesperrt, Image verifiziert, Audit-Kette intakt.
- Schicht Abonnement: 6 Regeln, zum Beispiel MFA für Admins, Sitzungslänge, Befristung des Support-Zugriffs.
- Schicht Projekt: 18 Regeln, zum Beispiel keine privilegierten Container, keine öffentlichen Datenbanken, Sicherungen mit bestandenem Test. Dazu gehören drei Regeln `container.*` für Container-Dienste aus Images (siehe unten).

### Regeln für Container-Dienste

Ein Container-Dienst läuft aus einem fertigen Image ([Anleitung](container-dienste-aus-images.md)). Für ihn gelten die Container-Regeln des Projekts unverändert und zusätzlich:

| Regel | Was sie sicherstellt | Ausnahme |
|---|---|---|
| `container.no_devices` | Kein Gerät, kein Proxy-Gerät und kein Host-Laufwerk in der Instanz; nur die deklarierten Datenträger. | nie |
| `container.no_nesting` | Kein Nesting, keine Privilegien, kein Host-Netz in der Instanz. | nie |
| `container.config_forbidden` | Die Instanz-Konfiguration besteht nur aus erlaubten Schlüsseln, nie aus rohen Kernel- oder Treiberoptionen. | nie |

Feste Verbote ohne eigene Regel: Kunden können kein Image angeben (nur der Betreiber über eine geprüfte Vorlage, sonst `403 image.operator_only`), ein Image ohne festen Digest wird abgelehnt, und Umgebungen mit gehärteter oder dedizierter Isolation führen noch keine Container-Dienste aus.

## Modi

Jede Regel hat einen Modus. Die Modi steigen streng an:

| Modus | Wirkung |
|---|---|
| **Beobachten** (observe) | Nur protokollieren. |
| **Warnen** (warn) | Befund erzeugen und benachrichtigen. |
| **Durchsetzen** (enforce) | Die Aktion abweisen (`422 policy.violation`). |
| **Quarantäne** (quarantine) | Abweisen und bei eindeutigem Fall den Bereich in Quarantäne setzen. |

Der wirksame Modus ist immer der strengste aus Standard, Server, Abonnement und Projekt. Verschärfen können Sie jederzeit. Lockern geht nur über eine Ausnahme.

## Ausnahmen

Eine Ausnahme lockert eine Regel befristet. Sie enthält Bereich, Regel, Begründung, verantwortliche Person und Ablaufdatum. Höchstens 90 Tage sind erlaubt. Die Ausnahme braucht Plan-und-Bestätigen und eine erneute Bestätigung.

Einige Regeln erlauben nie eine Ausnahme, etwa „Port 25 ist gesperrt“ oder „keine öffentlichen Datenbanken“. Das Panel zeigt Ihnen das an.

Jede Ausnahme wird bei Ablauf gemeldet (`policy.exception_expired`). Verlängern Sie nicht stillschweigend.

## Befunde

Ein Befund ist die Meldung, dass eine Regel verletzt ist. Er nennt:

- was passiert ist, mit Beleg und Zeitpunkt,
- Schicht, Kunde, Projekt und Server,
- die Schwere (Info, Warnung, kritisch),
- die Frist: kritisch in 24 Stunden, Warnung in 7 Tagen, Info in 30 Tagen. Wird eine Lücke aktiv ausgenutzt, verkürzt sich die Frist auf 4 Stunden,
- die empfohlene Maßnahme, etwa Token erneuern, Sitzung beenden, Port schließen oder Deployment zurücksetzen.

Befunde haben drei Zustände: offen, zur Kenntnis genommen und erledigt. Eine geführte Behebung führt die Maßnahme nach Bestätigung aus.

## Quarantäne

Quarantäne trennt eine Zelle, ein Abonnement oder einen Server vom Netz und friert ihn ein. Der Ablauf:

```text
Auslöser (Regel im Modus Quarantäne oder manuell)
    │
    ▼
1. Netz des Bereichs wird getrennt, Besucher sehen eine neutrale Wartungsseite
2. Schnappschuss von Dateisystem (und bei Bedarf Arbeitsspeicher) als Beweis
3. Tokens und Sitzungen des Bereichs werden widerrufen, Secrets zur Rotation vorgemerkt
4. Befund mit Zeitlinie, Benachrichtigung der Zuständigen
    │
    ▼
5. Wiederherstellung: sauberer Stand aus Sicherung in neuer Zelle, Vergleich
    │
    ▼
Freigabe durch einen Menschen mit Berechtigung ──► Zelle wieder im Netz
```

Die automatische Quarantäne ist nur für eindeutige Fälle vorgesehen. Alles andere erzeugt einen Befund, und ein Mensch entscheidet.

Beweise sind nur als Metadaten sichtbar. Der Download erzeugt einen Link und wird protokolliert.

### Beweise herunterladen

Unter **Sicherheit → Beweise** laden Sie den Dateisystem-Schnappschuss einer Quarantäne herunter, um ihn außerhalb der Plattform zu untersuchen. Der Weg ist derselbe wie bei Sicherungen: Passwort bestätigen, Einmal-Link (15 Minuten, nur für Sie), Datei im Browser. Bei Kundendaten brauchen Sie als Betreiber eine aktive Support-Freigabe. Die Antwort enthält die **Prüfsumme (SHA-256) der Datei** und der Strom trägt sie als `X-Nexus-Sha256`; der Download steht im Audit (`evidence.downloaded`). **Speicherabbilder** lassen sich nicht herunterladen: Sie verlassen den Server nicht (`evidence.not_downloadable`).

## Support-Zugriff

Sie als Betreiber verwalten Server und Abonnements. Kundeninhalte sehen Sie nur mit einer befristeten, begründeten Freigabe des Kunden.

- Die Freigabe ist höchstens 24 Stunden gültig.
- Sie ist für den Kunden sichtbar und widerrufbar.
- Jede Nutzung wird protokolliert. Ohne aktive Freigabe verweigert der Server den Zugriff (`403 support.access_required`).
- Im Störungsfall können Sie eine Freigabe selbst beantragen. Der Kunde bestätigt sie.

## Zweite Signatur

Unumkehrbare Aktionen verlangen zusätzlich eine Freigabe mit Passkey eines registrierten Genehmigers. Einrichtung Schritt für Schritt: [Freigaben einrichten](freigaben-einrichten.md). Der Server führt diese Aktionen nur aus, wenn die Signatur gültig ist. Diese Prüfung macht nexusd selbst, nicht die Verwaltung. Betroffen sind endgültiges Löschen von Zellen, Schnappschüssen und Servern sowie das Erneuern von Host-Schlüsseln.

Löschen ist grundsätzlich zweistufig: Zuerst wird markiert, mit Karenzzeit (Standard 7 Tage, nie unter 24 Stunden). Erst danach kann endgültig gelöscht werden.

## Audit-Kette

Jedes Ereignis ist mit dem vorherigen verkettet. Eine Lücke oder eine Änderung wird als `audit.chain_broken` gemeldet. Die Kette allein beweist aber nicht viel, wenn der Angreifer auch den Speicher kontrolliert. Deshalb gehört eine Kopie außerhalb des Servers dazu, mit Löschschutz. Details: [Protokoll und Audit](protokoll-und-audit.md).

## Was Sie als Betreiber regelmäßig tun

1. Befunde mit Frist prüfen und erledigen oder begründet zur Kenntnis nehmen.
2. Ausnahmen auf Ablauf prüfen.
3. Die Audit-Kopie und ihren Löschschutz testen.
4. Sicherungen mit bestandenem Restore-Test sicherstellen. Die Regel `backup.recent_and_tested` meldet, wenn das fehlt.
5. Kritische Meldungen sofort beantworten.

## Gut zu wissen

- Die Sicherheitsstufe eines Abonnements setzt Mindestanforderungen. Die Regeln sind für alle gleich, Ausnahmen sind die Ausnahme.
- Secrets erscheinen nie im Klartext in Protokollen, Labels oder gewöhnlichen Tabellen. Das wird beim Entstehen des Ereignisses verhindert, nicht erst bei der Anzeige.
- Kunden sehen nur ihre eigenen Befunde, in einfacher Sprache.

## Wenn etwas nicht klappt

| Meldung | Bedeutung | Nächster Schritt |
|---|---|---|
| `policy.violation` (422) | Eine Regel hat eine Aktion abgelehnt. | Lesen Sie die genannten Regel-IDs und korrigieren Sie die Einstellung. |
| `approval.required` oder `approval.invalid` | Die zweite Signatur fehlt oder ist ungültig. | Wiederholen Sie die Freigabe mit dem registrierten Passkey. |
| `audit.chain_broken` (kritisch) | Eine Lücke oder Änderung in der Kette. | Sichern Sie die Beweise, prüfen Sie den Befund. Ziehen Sie den Vorgang nicht vorschnell zurück. |
| `support.access_required` | Kein aktiver Support-Zugriff. | Beantragen Sie eine Freigabe beim Kunden. |
