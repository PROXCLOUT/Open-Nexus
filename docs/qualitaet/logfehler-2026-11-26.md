# Logfehler auf dem echten Host (2026-11-26, 13:00–14:10)

Anlass: Betreiber sieht „Etwas ist schiefgegangen“ und „Die Umgebung ist noch nicht bereit.“. Quellen: Control-Plane-Log (letzte Stunden), nexusd-Journal (3 h), SQLite-Datenbank (nur lesend).

| Fehler | Anzahl | Ursache | Behebung |
|---|---|---|---|
| `console.CRITICAL … nexus:reconcile … Entity of type 'App\Entity\Service' … not found` | 317 (jede Minute) | Zeile in `database_admin_sessions` zeigt auf einen gelöschten Service (Dienst `01M89Y35…`, Sitzung nie beendet). `ServiceJobs::remove` löschte Kindzeilen von Hand, aber keine Sitzungen; SQLite erzwingt `ON DELETE CASCADE` nicht (`PRAGMA foreign_keys = 0`), Postgres schon. `DatabaseAdminSessions::expire` lief in die tote Referenz, der ganze Abgleich brach ab (kein Drift-Bericht, keine Knoten-Abfrage, keine Aufbewahrung). | `Reconciler::run` führt jeden Schritt einzeln aus (try/catch, Log `Reconcile step … failed`, `failures()`), ebenso jeden Dienst bei der Gesundheitsprüfung. `expire` löscht Sitzungen toter Services und schließt Sitzungen gelöschter Umgebungen ohne Zellenaufruf. `ServiceJobs::remove` löscht Sitzungen und Pakete des Dienstes. Reparatur: `nexus:repair:orphans`. |
| `app.ERROR cell 'c-01m89yf9…' is pending deletion` (NexusdException, 502) | 9 | Die Umgebung `contao` ist gelöscht (`pending_deletion`, Frist bis 2026-12-02), ihre Services stehen aber noch `online`. Die UI ruft weiter Logs (`GET /services/{id}/logs`) bzw. `restart` auf; nexusd lehnt die Zelle zu Recht ab; die API machte daraus 502 `nexusd.error`. | `GET …/logs` antwortet bei gelöschter Umgebung `409 environment.not_ready` mit `params.status`. `ExceptionListener` übersetzt `cell.pending_deletion` immer in dasselbe 409 (kein 5xx, kein Fehlerlog mehr). `Environments::assertUsable` und die Umgebungs-Endpunkte liefern `params.status` mit. |
| „Die Umgebung ist noch nicht bereit.“ / „Etwas ist schiefgegangen.“ | – | Dieselbe gelöschte Umgebung `contao` (409 `environment.not_ready` bzw. 502 ohne Text). Reconcile-Absturz war nicht die Ursache; aktive Umgebungen (`production`, `contao2`) sind `active`. | UI: `errorMessage` nimmt bei Code + `status` den Text `<code>_<status>` (de/en/fr/es): gelöscht, wird eingerichtet, wird gelöscht, gesperrt, Quarantäne, gestoppt, Fehler – jeweils mit nächstem Schritt. |
| `webmail is not enabled: run mail.webmail.set first` (11:07), `backend failure` (10:53, `initdb.sh` fehlt) | je 1 | Webmail-Einrichtung vor der Roundcube-Korrektur (Debian 13 ohne `bin/initdb.sh`). | schon im CHANGELOG „Mail und Webmail“ behoben; nicht erneut aufgetreten. |
| nexusd-Journal | 0 Fehler | nur Warnung „no approval page configured“ beim Start. | – |

## Betrieb

Nach dem Merge Control Plane neu starten (Worker), dann einmalig die Altlast entfernen:

```
cd components/control-plane
php bin/console nexus:repair:orphans --dry-run   # zählt nur
php bin/console nexus:repair:orphans             # idempotent
```

Danach `php bin/console nexus:reconcile` – ohne Fehlermeldung. Kein neues nexusd nötig.
Offen (bewusst): `foreign_keys` für SQLite im Dev-Stack einschalten (kann bestehende Tests brechen).
