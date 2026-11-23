# Leitprinzipien

Quelle: Gesamtkonzept Kapitel 4.

1. **Projekt zuerst, nicht Server zuerst.** Alles gehört zu einem Projekt; ein Projekt ist Besitz-, Sicherheits- und Abrechnungsgrenze.
2. **Ein Weg, etwas auszuführen.** PHP-Site, Docker-App und VM sind Varianten derselben Zelle, nicht drei Subsysteme.
3. **Einfach als Standard, tief auf Wunsch.** Jede Ressource hat eine einfache und eine erweiterte Ansicht; nie umgekehrt.
4. **Die UI ist nur ein API-Client.** Keine versteckten Endpunkte.
5. **Soll-Zustand und Abgleich** statt Shell-Befehlen. Die Datenbank beschreibt, was sein soll; der Agent stellt es her und meldet Abweichungen.
6. **Workloads überleben die Control Plane.** Fällt die Verwaltung aus, laufen Websites und Mail weiter.
7. **Das Host-System ist unveränderlich.** Keine Paketinstallation, keine Handkonfiguration, keine Ausnahmen.
8. **Ein Backup zählt erst nach getestetem Restore.**
9. **Connectoren statt Nachbauten.** Dateien, Aufgaben, Rechnungen, Verträge kommen aus Fachsystemen. Ohne Connector gibt es einen kleinen, ehrlichen Standard.
10. **Exportierbarkeit ist ein Feature.** Jedes Projekt lässt sich als Standard-Artefakte (Compose, SQL-Dump, Maildir, Zonendatei) mitnehmen.
11. **KI ist eingebaut, lokal und pro Mandant getrennt.** Keine Kundendaten verlassen den Server, kein Modell eines Kunden bedient einen anderen.
12. **Schutz und Tempo sind Werkseinstellung.** Cache, WAF und Bot-Abwehr sind an; abschalten ist die bewusste Entscheidung, nicht einschalten.
