# Secrets

Quelle: Gesamtkonzept Kapitel 7.7.

| Kontext | Lösung |
|---|---|
| Einzelner Node | Verschlüsselt mit TPM-gebundenem Schlüssel; kein Extra-Dienst `[Wahrscheinlich]` |
| Cluster | **OpenBao** als gemeinsamer Secret-Speicher |
| Kunden-Passwörter | **Vaultwarden** als installierbarer Dienst — nie Maschinen-Secret-Backend |

Regel: Ein Secret wird **einmal** angezeigt, danach nur referenziert oder rotiert. MCP/Assistenten sehen Secrets nie (nur setzen/rotieren).
