# Vertrag: Feste Sicherheitsregeln

Quelle: [Begleitdokument](../docs/vision/festung-build-store.md) 3.3 („etwa 30 fest eingebaute, getestete Regeln plus eine Ausnahme-Tabelle“) und [ADR-0010](../docs/decisions/adr-0010-project-layer-fortress.md). Die Regeln stehen im Code, nicht in einer Regelsprache; die API liefert sie nur lesend (`GET /security/rules`).

## Modell

- **Schicht** (`layer`): `server`, `subscription`, `project`. Jede Regel gehört genau einer Schicht und wird dort allein durchgesetzt („jede Schicht hält allein“); mehrfach durchgesetzte Regeln nennen alle Stellen in `enforcedBy` (`control_plane`, `nexusd`, `edge`).
- **Art** (`kind`): `preventive` greift bei der Aktion (lehnt ab oder warnt vor ihr), `detective` ist eine wiederkehrende Prüfung mit Beleg (`checkIntervalMinutes`). Nur `detective`-Prüfungen färben die Sicherheitsübersicht grün, und nur mit **frischem Ergebnis** (Alter ≤ `freshnessMinutes`, Standard 2 × Intervall, höchstens 24 h); sonst `unknown`.
- **Modus** (`mode`), aufsteigend streng: `observe` (nur protokollieren) < `warn` (Befund und Benachrichtigung) < `enforce` (Aktion ablehnen, `422 policy.violation`) < `quarantine` (ablehnen **und** bei eindeutigem Fall Bereich in Quarantäne). `allowedModes` begrenzt, was je Regel überhaupt möglich ist.
- **Decke**: Wirksamer Modus = das Strengste aus Standardmodus, Server-, Abonnement- und Projekt-Überschreibung. `PUT /security/rules/{id}/mode` darf nur verschärfen (`409 security.loosening_forbidden`). Lockern geht nur per **Ausnahme** `{scope, rule, reason, owner, expiresAt}` (`/system/policy-exceptions`, Betreiber, Plan und Bestätigung, erneute Bestätigung, höchstens 90 Tage). `exceptionAllowed: false` gilt für Regeln, bei denen eine Ausnahme nie vertretbar ist.
- Jeder Verstoß erzeugt (je nach Modus) einen **Befund** mit Schlüssel `finding.<regel-id>.title|what|action.*` (und jeweils `.simple` für Kunden) und Ereignis `policy.violation`.

## Regelkatalog (34)

Spalten: Standardmodus (**D**), erlaubte Modi (**M**: o = observe, w = warn, e = enforce, q = quarantine), Ausnahme (**A**). Titel-Schlüssel: `security.rule.<id>.title` (und `.simple`).

### Schicht Server (10)

| ID | Beschreibung | Art | Durchsetzung | D | M | A |
|---|---|---|---|---|---|---|
| `node.baseline_passed` | Ein Node erhält Produktiv-Zellen nur nach bestandener Basisprüfung (`node.baseline`) | detective, 60 min | control_plane, nexusd | e | w e | ja |
| `node.unexpected_ports` | Es sind keine unerwarteten Ports offen | detective, 15 min | nexusd | w | o w e | ja |
| `node.image_verified` | Image und Nur-Lese-Root sind verifiziert (Signatur, dm-verity-Zustand) | detective, 60 min | nexusd | e | w e | nein |
| `node.management_isolated` | Verwaltungsschnittstelle (nexusd) ist nur über den Unix-Socket und, auf Workern, über die mTLS-Schnittstelle erreichbar | detective, 60 min | nexusd | e | w e | nein |
| `node.identity_pinned` | Node-Schlüssel entspricht dem registrierten (Pinning) | detective, 5 min | control_plane | e | w e | nein |
| `egress.port25_blocked` | Ausgehender Port 25 ist für alle Zellen gesperrt | preventive | control_plane, nexusd, edge | e | e q | nein |
| `egress.default_web_dns_only` | Standard-Ausgang einer Zelle ist nur Web (80/443) und DNS | preventive | control_plane, nexusd | e | w e | ja |
| `update.security_applied` | Sicherheitskritische Updates sind innerhalb von 7 Tagen eingespielt | detective, 360 min | control_plane | w | o w | ja |
| `audit.chain_intact` | Die Prüfsummen-Kette des Audits ist lückenlos und unverändert | detective, 15 min | control_plane | e | e q | nein |
| `audit.offsite_copy` | Die Audit-Kopie außerhalb des Servers ist aktuell (Rückstand < 1000 Ereignisse) und löschgeschützt | detective, 15 min | control_plane | w | w e | ja |

### Schicht Abonnement (6)

| ID | Beschreibung | Art | Durchsetzung | D | M | A |
|---|---|---|---|---|---|---|
| `mfa.required_for_admins` | Inhaber und Admins haben MFA (Stufe `professional`: Pflicht für Admins, `enterprise`: für alle) | detective, 60 min | control_plane | w | o w e | ja |
| `session.max_age` | Sitzungen laufen spätestens nach der Höchstdauer der Stufe ab | preventive | control_plane | e | w e | ja |
| `token.max_ttl` | API-Tokens sind kurzlebig (höchstens 90 Tage) und an Bereich und Fähigkeiten gebunden | preventive | control_plane | e | w e | ja |
| `support.access_time_limited` | Zugriff des Betreibers auf Kundeninhalte nur mit aktiver, befristeter (≤ 24 h), begründeter Freigabe **oder** mit einer Betreiberrolle, die `content.access` hält ([ADR-0021](../docs/decisions/adr-0021-operator-roles-content-access.md)); jeder Zugriff ohne Freigabe wird als `operator.content_access` protokolliert und ist für den Kunden sichtbar | preventive | control_plane | e | e | nein |
| `member.removed_rotates_secrets` | Entfernen eines Mitglieds beendet dessen Zugänge und stößt die Rotation geteilter Secrets an | preventive | control_plane | e | w e | ja |
| `quota.within_limits` | Verbrauch (Projekte, Services, Domains, Datenbanken, CPU, RAM, Platte) liegt innerhalb der Limits | detective, 15 min | control_plane, nexusd | w | o w e | ja |

### Schicht Projekt (18)

| ID | Beschreibung | Art | Durchsetzung | D | M | A |
|---|---|---|---|---|---|---|
| `compose.no_privileged` | Kein privilegierter Container-Modus | preventive | control_plane, nexusd | e | w e | ja |
| `compose.no_host_network` | Kein Host-Netz | preventive | control_plane, nexusd | e | w e | ja |
| `compose.no_host_mounts` | Keine Host-Einhängungen außerhalb des Projekts (inkl. Docker-Socket) | preventive | control_plane, nexusd | e | w e | ja |
| `compose.no_added_caps` | Keine zusätzlichen Kernel-Fähigkeiten (`cap_add`) | preventive | control_plane, nexusd | e | w e | ja |
| `container.no_devices` | Kein Gerät, Proxy-Gerät oder Host-Laufwerk in einer Image-Dienst-Instanz (nur die deklarierten Volumes; [ADR-0028](../docs/decisions/adr-0028-container-workloads.md)) | preventive | control_plane, nexusd | e | e | nein |
| `container.no_nesting` | Kein `security.nesting`, kein `security.privileged` und kein Host-Netz in einer Image-Dienst-Instanz | preventive | control_plane, nexusd | e | e | nein |
| `container.config_forbidden` | Die Instanz-Konfiguration besteht nur aus Schlüsseln der Allowlist. Für Aufrufer nie `raw.*`, `linux.*`, `nvidia.*`, `security.syscalls.intercept.*`; nexusd selbst setzt ausschließlich drei feste Werte, die die Allowlist und die Abweichungsprüfung exakt prüfen: `raw.lxc` (`lxc.cap.keep = …`, Allowlist der Capabilities, plus `lxc.no_new_privs = 1`), `raw.seccomp` (vollständiges Seccomp-Profil) und `linux.sysctl.user.max_user_namespaces=0`; `security.syscalls.deny*` wird nie gesetzt und gilt als verboten (auf Incus 7.0.2 gemessen) | preventive | nexusd | e | e | nein |
| `compose.no_public_db_ports` | Keine öffentlich veröffentlichten Datenbank-Ports | preventive | control_plane, nexusd | e | w e | ja |
| `db.never_public` | Datenbanken sind nie aus dem Internet erreichbar; eigener Benutzer je Anwendung | detective, 15 min | nexusd, edge | e | e q | nein |
| `tls.required` | Jede geroutete Domain hat ein gültiges Zertifikat; HTTP leitet auf HTTPS um | detective, 60 min | edge | w | w e | ja |
| `backup.recent_and_tested` | Es gibt eine Sicherung innerhalb der Frist **und** eine mit bestandenem Restore-Test | detective, 360 min | control_plane | w | o w e | ja |
| `secrets.not_in_logs` | Secrets stehen nie in Protokollen, Labels oder gewöhnlichen Tabellen (Schwärzen an der Quelle) | preventive | control_plane, nexusd | e | e | nein |
| `secrets.repo_scan` | Im Repository und in Builds sind keine Secrets eingecheckt | detective, je Deployment | control_plane | w | o w e q | ja |
| `deploy.provenance_recorded` | Jedes Deployment hat Commit/Image-Prüfsumme, SBOM-Verweis, Auslöser und Akteur | preventive | control_plane | e | w e | ja |
| `preview.no_prod_secrets` | Staging und Vorschau erhalten nie Produktiv-Secrets oder -Datenbankzugänge | preventive | control_plane, nexusd | e | e | nein |
| `runtime.supported` | Laufzeit und Datenbank-Version werden noch unterstützt (Support-Ende angekündigt) | detective, 1440 min | control_plane | w | o w e | ja |
| `findings.no_critical_open` | Es gibt keine kritischen offenen Befunde über der Frist | detective, 60 min | control_plane | w | o w | ja |
| `extension.pinned_and_trusted` | Installierte Erweiterungen sind auf Prüfsumme festgelegt; `community` nur deklarativ oder streng isoliert | detective, 60 min | control_plane | w | w e | ja |

Die Regeln `container.*` gelten für Image-Dienste (`runtime: image`, ADR-0028). Verstöße melden nexusd und die Control Plane als `policy.violation` mit `params.rules`; `compose.no_privileged`, `compose.no_host_network`, `compose.no_host_mounts` und `compose.no_added_caps` gelten für Image-Dienste unverändert, **Ausnahmen gibt es nie** (`policyExceptions` sind für Image-Dienste unzulässig). Zusätzliche feste Verbote ohne eigene Regel-ID: freies Image-Feld für Mandanten in Phase 1 (`image.operator_only`, 403), Image ohne Digest (`platform.image_unpinned`), Image-Dienst in der VM-Stufe (`container.runtime_unsupported_tier`).

**Eigene Compose-Stacks (ADR-0030):** Für Stacks (`compose.check` mit `profile: "stack"`, `workload.deploy` mit `stack`) gelten die fünf `compose.*`-Regeln des Katalogs unverändert und **ohne Ausnahmen** (`policyExceptions` muss leer sein). Dazu kommen Regel-IDs, die nur nexusd und die Control Plane als `policy.violation` mit `params.rules` melden. Sie stehen **nicht** im Katalog: keine Schichten, keine Ausnahmen, immer `enforce`. Die Bedeutung jeder ID steht in `contracts/nexusd-ops.md`, „Eigene Compose-Stacks“:
- `compose.unsupported_key`, `compose.interpolation_forbidden`, `compose.command_string`, `compose.healthcheck_shell`;
- `compose.host_namespace`, `compose.security_override`, `compose.network_override`, `compose.build_override`;
- `compose.volume_shared`, `compose.replicas`, `compose.platform`, `compose.dependency_cycle`.

Der Zugang zu Stacks hat vier Schlüssel, die alle erfüllt sein müssen: Modul `stacks` an, Betreiberrolle, Projektschalter und der Eintrag in der root-eigenen `/etc/opennexus/approved-stacks` des Servers. Fehlt einer, greifen die festen Verbote `stack.operator_only`, `stack.not_approved` bzw. `stack.ref_not_allowed`. Das sind Fehlercodes, keine Regeln.

## Befundschlüssel

`finding.<regel-id>.title` (Titel), `.what` (Was ist passiert, Parameter siehe Regel), `.action.<aktion>` (empfohlene Maßnahme; Aktions-IDs `token.rotate`, `session.revoke`, `extension.disable`, `port.close`, `deployment.rollback`, `certificate.reissue`, `secret.rotate`, `egress.tighten`, `cell.quarantine`), je mit Fassung `.simple` für Kunden. Fälligkeit (`dueAt`) richtet sich nach Schwere (kritisch 24 h, Warnung 7 Tage, Info 30 Tage) und wird bei `exploited: true` auf 4 Stunden verkürzt.

## Tests

Pro Regel mindestens ein Test, der **Verstoß erzeugt und Reaktion prüft** (Ablehnung bzw. Befund) und einer, der den **Normalfall grün** zeigt; für `preventive`-Regeln mit zwei Schichten zusätzlich ein Test gegen nexusd allein (`compose.check`, `cell.egress.set`).
