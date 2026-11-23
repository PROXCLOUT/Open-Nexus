# Beobachtbarkeit

Quelle: Gesamtkonzept Kapitel 7.9.

- Metriken und Logs: **VictoriaMetrics + VictoriaLogs**, OpenTelemetry als Eingang `[Wahrscheinlich]`
- Deutlich ressourcenschonender als Prometheus + Loki + Grafana auf einem Einzelserver
- Externe Erreichbarkeitsprüfung von zweitem Standort
- Kundensicht: Zustände in Sätzen
- Operator: Rohdaten, Abfragen, Alarmregeln
- Öffentliche Statusseite pro Installation, optional pro Projekt
