# Identität

Quelle: Gesamtkonzept Kapitel 7.8.

- Eingebauter **OIDC-Provider**: Passkeys Standard, TOTP Rückfall
- OpenNexus als Login-Quelle für Nextcloud, Plane, Invoice Ninja, Webmail, Apps
- Optional: OpenNexus an externem IdP (Keycloak, Authentik, Entra ID)
- SCIM für größere Umgebungen
- Kandidat zum Einbetten: Kanidm oder Zitadel `[Geraten]`
- Passkeys Pflicht für Betreiber; Support-Zugriff zeitlich begrenzt
