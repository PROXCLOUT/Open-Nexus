# Offene Entscheidungen

Quelle: Gesamtkonzept Kapitel 20.

| # | Frage | Optionen / Hinweis |
|---|---|---|
| 1 | Hub oder eingebettet? | Studio = Kundenoberfläche **oder** Clientportal bleibt Hülle (Kap. 10.2) |
| 2 | Wer baut es, mit welchem Budget? | Entscheidet, ob Stufe 3–5 Plan oder Wunsch ist |
| 3 | Erste echte Installation? | Welcher Server, welche Projekte als Testkunden Stufe 1 |
| 4 | ~~Mail integriert oder zuerst extern?~~ | **Entschieden (2026-11-23):** integriert, **Postfix + Dovecot + Rspamd** in Mail-Zelle; Stalwart bleibt Alternative hinter demselben Adapter; Mail-Server lokal, auf anderem Node oder extern — [ADR-0014](adr-0014-hosting-stack-dev-host.md) |
| 5 | ~~Frontend Vue 3 oder Twig + Symfony UX?~~ | **Entschieden:** Vue 3 — [ADR-0006](adr-0006-frontend-vue-i18n.md) |
| 6 | Name und Marke | „OpenNexus“ auf Konflikte prüfen `[Geraten]` |
| 7 | KI-Ziel | Nur A/B klüger machen **oder** C als Kundenprodukt (GPU früh?) |
| 8 | KI-Crawler-Default | erlauben / bremsen / sperren — **technisch konfigurierbar** (`hostingDefaults.aiCrawlerDefault`), vorläufiger Standard „bremsen“ (`slow`), Produktentscheidung bleibt offen |
| 9 | Rechtsform | Verein, Firma oder Stiftung als Träger |
| 10 | Selbstregistrierung ohne Zahlung | Aktuell nur mit aktivem Abrechnungs-Connector (`settings.signup_requires_billing`); kostenlose Test-Pläne ohne Zahlungsmittel offen ([ADR-0012](adr-0012-billing-stripe-connector.md)) |
| 11 | DNS: Zonen von Kunden im Cloudflare-Konto des Betreibers anlegen? | Nur wenn am Anbieter `accountId` gesetzt ist legt die Plattform eine fehlende Zone an (Kontingent/Kosten bei Cloudflare, [ADR-0025](adr-0025-dns-management-cloudflare.md)); Alternative: nur Import vorhandener Zonen durch Betreiber |
| 12 | DNS: Standard der Vorlagen-Vererbung | Vorläufig: keine Vererbung ohne ausdrückliche Zuweisung je Zone/Subdomain; Alternative: globale Standardvorlage automatisch für neue Zonen |
| 13 | DNS: Aufbewahrung der Zonen-Sicherungen | Vorläufig die letzten 20 je Zone; Frist/Größe offen |
| 14 | DNS: Zeitplan des Abgleichs mit Cloudflare | Vorläufig je Zone höchstens alle 6 Stunden im `nexus:reconcile`; als Einstellung offen (Phase 5) |

Status dieser Liste: **offen** — vor Stufe-1-Produktentscheidungen klären; technische Annahmen (4, 5) dürfen im Beweis (Stufe 0) vorläufig bleiben.
| 15 | Container-Workloads (ADR-0028): Incus `lts-7.0` aus Zabbly (opt-in) | Exakte Version und Schlüssel-Fingerabdruck außerhalb des Kanals bestätigen; Debian bleibt Standard bis zur bestandenen Migrationsprobe; Freigabe freier Mandanten-Images erst nach feindlichen Image-Tests; Image-Dienste in der VM-Stufe offen |
