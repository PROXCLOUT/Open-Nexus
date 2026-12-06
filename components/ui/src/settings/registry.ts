import type { Component } from 'vue'
import type { RouteLocationRaw, Router } from 'vue-router'
import {
  Palette, Languages, ShieldAlert, ShieldBan, ScanSearch, KeyRound, UserCog, Code2, Globe2, TerminalSquare, Clock, Database, Network, Globe, BadgeCheck, Mail, Inbox, Filter, AppWindow,
  DatabaseBackup, Target, ListChecks, Gauge, BellRing, Bell, RefreshCw, Store, Plug, Sparkles, Server, Wrench, FolderOpen, Siren, PanelTop,
 Cable, UsersRound, Cloud, Trash2, ToggleRight,
} from 'lucide-vue-next'

/**
 * The one registry of "Alle Einstellungen" (settings hub). Every settings page of the operator is an entry; the hub, its search and
 * the status lines are all derived from this list. Other areas add their page by adding an entry here and naming their route.
 *
 * `route` is a vue-router route NAME. An entry whose route does not exist (yet) is shown disabled with "Bald verfügbar"
 * (`router.hasRoute`), so entries may be registered before the page lands.
 */
export type HubGroup = 'general' | 'security' | 'hosting' | 'mail' | 'backups' | 'monitoring' | 'updates' | 'extensions'

export const HUB_GROUPS: HubGroup[] = ['general', 'security', 'hosting', 'mail', 'backups', 'monitoring', 'updates', 'extensions']

/** All section objects of `GET /system/settings` (null while loading or when the section is not available) */
export type SettingsSnapshot = Record<string, Record<string, unknown> | undefined>
export type Translate = (key: string, params?: Record<string, unknown>) => string

export interface HubEntry {
  id: string
  group: HubGroup
  /** Route name; checked with `router.hasRoute` */
  route: string
  params?: Record<string, string>
  query?: Record<string, string>
  icon: Component
  /** i18n keys: `hub.entry.<id>.title` / `.desc` unless set */
  titleKey: string
  descKey: string
  /** The user sees the entry when they hold at least one of these capabilities */
  capabilities: string[]
  /** Generic settings section behind the entry: its fields are searchable and deep-linkable */
  section?: string
  /** Extra search words (all languages) */
  keywords?: string[]
  /** Hidden in single-owner mode (Einzelbetrieb): customers, subscriptions, plans, billing */
  singleOwnerHidden?: boolean
  /** Module switch that carries the entry: hidden while the module is off (HP-10) */
  module?: string
  /** Cheap status line from the loaded settings (null = nothing to say) */
  status?: (s: SettingsSnapshot, t: Translate) => string | null
}

const get = (o: Record<string, unknown> | undefined, path: string): unknown => path.split('.').reduce<unknown>((cur, k) => (cur && typeof cur === 'object' ? (cur as Record<string, unknown>)[k] : undefined), o)
const E = (id: string, group: HubGroup, route: string, icon: Component, capabilities: string[], extra: Partial<HubEntry> = {}): HubEntry =>
  ({ id, group, route, icon, titleKey: `hub.entry.${id}.title`, descKey: `hub.entry.${id}.desc`, capabilities, ...extra })

/** Generic form of a settings section (`views/settings/GlobalSettingsView.vue`) */
const generic = (sectionId: string, field?: string): Pick<HubEntry, 'route' | 'params' | 'query' | 'section'> =>
  ({ route: 'system-settings-section', params: { section: sectionId }, query: field ? { field } : undefined, section: sectionId })

export const HUB: HubEntry[] = [
  // Allgemein
  E('general', 'general', 'system-settings-section', Palette, ['settings.read'], {
    ...generic('general', 'branding.productName'), keywords: ['branding', 'logo', 'marke', 'name', 'farbe', 'hostname'],
    status: (s, t) => (s.general ? t('hub.status.general', { name: String(get(s.general, 'branding.productName') ?? ''), host: String(get(s.general, 'panelHostname') ?? '–') }) : null),
  }),
  E('default-pages', 'general', 'system-default-pages', PanelTop, ['settings.read'], { keywords: ['standardseite', 'default page', 'platzhalter', 'leere website', 'wartungsseite', 'index.html', 'branding'] }),
  E('region', 'general', 'system-settings-section', Languages, ['settings.read'], {
    ...generic('general', 'defaultLocale'), keywords: ['sprache', 'language', 'zeitzone', 'timezone', 'locale', 'region'],
    status: (s, t) => (s.general ? t('hub.status.region', { locale: String(get(s.general, 'defaultLocale') ?? ''), tz: String(get(s.general, 'timezone') ?? 'UTC') }) : null),
  }),
  E('customers', 'general', 'system-settings-section', UserCog, ['settings.read'], {
    ...generic('customerDefaults'), singleOwnerHidden: true, keywords: ['standard', 'kunden', 'isolation'],
  }),
  E('legal', 'general', 'system-settings-section', ListChecks, ['settings.read'], {
    ...generic('legal'), keywords: ['aufbewahrung', 'retention', 'audit', 'löschung', 'frist'],
    status: (s, t) => (s.legal ? t('hub.status.legal', { months: Number(get(s.legal, 'auditRetentionMonths') ?? 12) }) : null),
  }),

  // Sicherheit
  E('system-shell', 'security', 'system-shell', TerminalSquare, ['terminal.use'], { keywords: ['terminal', 'kundenterminal', 'customer terminal', 'shell', 'umgebung', 'zugriff'] }),
  E('modules', 'general', 'system-modules', ToggleRight, ['settings.read'], { keywords: ['module', 'schalter', 'funktionen', 'abrechnung', 'billing', 'wordpress', 'dns', 'mail', 'ki', 'ai', 'monitoring', 'integrationen', 'container', 'ausschalten', 'einschalten'] }),
  E('team', 'security', 'system-team', UsersRound, ['operator.team.read'], { keywords: ['team', 'rollen', 'roles', 'administrator', 'berechtigung', 'permission', 'betreiber', 'operator', 'support', 'techniker', 'kundeninhalte', 'content access', 'freigabe'] }),
  E('waf', 'security', 'system-security-waf', ShieldAlert, ['waf.read', 'settings.read'], {
    keywords: ['modsecurity', 'coraza', 'crs', 'firewall', 'paranoia'],
    status: (s, t) => (s.waf ? t('hub.status.waf', { mode: t(`hub.mode.${String(get(s.waf, 'defaultMode') ?? 'block')}`), level: Number(get(s.waf, 'defaultParanoia') ?? 1) }) : null),
  }),
  E('ips', 'security', 'system-security-ips', ShieldBan, ['ips.read', 'settings.read'], {
    keywords: ['fail2ban', 'crowdsec', 'einbruch', 'sperre', 'ban'],
    status: (s, t) => (s.intrusionPrevention ? t('hub.status.ips', { engine: String(get(s.intrusionPrevention, 'engine') ?? 'crowdsec') }) : null),
  }),
  E('malware', 'security', 'system-security-malware', ScanSearch, ['malware.system.read', 'settings.read'], {
    keywords: ['virenscan', 'clamav', 'yara', 'schadsoftware', 'antivirus', 'quarantäne'],
    status: (s, t) => (s.malware ? t(get(s.malware, 'engines.clamav.enabled') === false ? 'hub.status.malware_off' : 'hub.status.malware_on') : null),
  }),
  E('login', 'security', 'system-settings-section', KeyRound, ['settings.read'], {
    ...generic('security', 'mfaPolicy.operator'), keywords: ['mfa', 'passwort', 'sitzung', 'anmeldung', 'ip', 'allowlist', 'zwei-faktor', 'passkey'],
    status: (s, t) => (s.security ? t('hub.status.login', { mfa: t(`hub.mfa.${String(get(s.security, 'mfaPolicy.operator') ?? 'required')}`), hours: Number(get(s.security, 'sessionMaxAgeHours') ?? 168) }) : null),
  }),
  E('deletion', 'security', 'system-settings-section', Trash2, ['settings.read'], {
    ...generic('deletion', 'requireReason'), keywords: ['löschen', 'delete', 'grund', 'reason', 'passkey', 'bestätigung', 'confirmation', 'purge', 'endgültig', 'zurücksetzen', 'reset', 'zweite signatur'],
    status: (s, t) => (s.deletion
      ? t('hub.status.deletion', {
        reason: t(get(s.deletion, 'requireReason') === false ? 'hub.status.deletion_reason_off' : 'hub.status.deletion_reason_on'),
        method: t(get(s.deletion, 'confirmMethod') === 'passkey' ? 'hub.status.deletion_method_passkey' : 'hub.status.deletion_method_password'),
      })
      : null),
  }),
  E('support', 'security', 'system-settings-section', UserCog, ['settings.read'], {
    ...generic('security', 'impersonation.enabled'), keywords: ['support', 'impersonation', 'als kunde ansehen', 'zugriff'],
    status: (s, t) => (s.security ? t(get(s.security, 'impersonation.enabled') === false ? 'hub.status.support_off' : 'hub.status.support_on', { minutes: Number(get(s.security, 'impersonation.maxMinutes') ?? 60) }) : null),
  }),

  // Hosting
  E('php', 'hosting', 'system-php', Code2, ['settings.read', 'runtime.read'], { keywords: ['php', 'version', 'fpm', 'frankenphp', 'laufzeit', 'extensions'] }),
  E('webserver', 'hosting', 'system-settings-section', Globe2, ['settings.read'], {
    ...generic('hostingDefaults', 'defaultCacheProfile'), keywords: ['webserver', 'cache', 'bot', 'nginx', 'caddy', 'standard', 'crawler'],
    status: (s, t) => (s.hostingDefaults ? t('hub.status.webserver', { cache: String(get(s.hostingDefaults, 'defaultCacheProfile') ?? ''), bot: String(get(s.hostingDefaults, 'defaultBotProfile') ?? '') }) : null),
  }),
  E('dnsmanage', 'hosting', 'system-dns', Cloud, ['dns.provider.read'], { module: 'dns', keywords: ['dns', 'cloudflare', 'zone', 'vorlage', 'template', 'tunnel', 'konto', 'account', 'drift'] }),
  E('ingress', 'hosting', 'system-ingress', Cable, ['ingress.read'], { keywords: ['cloudflare', 'tunnel', 'cloudflared', 'token', 'ingress', 'zugang', 'internet'] }),
  E('ssh', 'hosting', 'system-ssh', TerminalSquare, ['ssh.system.read'], { keywords: ['ssh', 'sftp', 'ftp', 'schlüssel', 'shell'] }),
  E('files', 'hosting', 'system-files', FolderOpen, ['settings.read'], { keywords: ['dateien', 'datei-manager', 'upload', 'editor'] }),
  E('cron', 'hosting', 'system-cron', Clock, ['cron.system.read'], { keywords: ['cron', 'geplante aufgaben', 'zeitplan', 'jobs'] }),
  E('databases', 'hosting', 'system-databases', Database, ['service.read', 'settings.read'], { keywords: ['datenbank', 'mysql', 'mariadb', 'postgres', 'phpmyadmin', 'adminer'] }),
  E('dns', 'hosting', 'system-settings-section', Network, ['settings.read'], { module: 'dns',
    ...generic('dns', 'defaultTtl'), keywords: ['dns', 'zone', 'ttl', 'dnssec', 'nameserver', 'powerdns'],
    status: (s, t) => (s.dns ? t('hub.status.dns', { ttl: Number(get(s.dns, 'defaultTtl') ?? 3600) }) : null),
  }),
  E('serverdomains', 'hosting', 'system-nodes', Globe, ['node.manage'], { keywords: ['server-domain', 'platzhalter', 'wildcard', 'temporäre adresse', 'node'] }),
  E('certificates', 'hosting', 'system-certificates', BadgeCheck, ['certificate.read', 'settings.read'], { keywords: ['zertifikat', 'tls', 'ssl', 'let\'s encrypt', 'acme'] }),
  E('ai-local', 'hosting', 'system-settings-section', Sparkles, ['settings.read', 'ai.manage'], { module: 'ai',
    ...generic('ai', 'enabled'), keywords: ['ki', 'ai', 'ollama', 'modell', 'llm', 'assistent', 'runtime'],
    status: (s, t) => (s.ai ? t(get(s.ai, 'enabled') ? 'hub.status.ai_on' : 'hub.status.ai_off') : null),
  }),

  // Mail
  E('mail-server', 'mail', 'system-mail', Mail, ['settings.read', 'mail.read'], { module: 'mail',
    query: { tab: 'servers' }, keywords: ['mailserver', 'postfix', 'dovecot', 'smtp', 'postfach'],
  }),
  E('mail-queue', 'mail', 'system-mail', Inbox, ['settings.read', 'mail.read'], { module: 'mail', query: { tab: 'queue' }, keywords: ['queue', 'warteschlange', 'zustellung', 'bounce'] }),
  E('mail-spam', 'mail', 'system-mail', Filter, ['settings.read', 'mail.read'], { module: 'mail', query: { tab: 'spam' }, keywords: ['spam', 'rspamd', 'filter', 'greylist'] }),
  E('mail-webmail', 'mail', 'system-mail', AppWindow, ['settings.read', 'mail.read'], { module: 'mail', query: { tab: 'webmail' }, keywords: ['webmail', 'roundcube', 'snappymail'] }),
  E('mail-smtp', 'mail', 'system-settings-section', Mail, ['settings.read'], {
    ...generic('mail', 'smtp.host'), keywords: ['smtp-relay', 'testmail', 'absender', 'panel-mails'],
    status: (s, t) => (s.mail ? t(get(s.mail, 'smtp.enabled') ? 'hub.status.smtp_on' : 'hub.status.smtp_off', { host: String(get(s.mail, 'smtp.host') ?? '') }) : null),
  }),

  // Sicherungen
  E('backup-targets', 'backups', 'system-backup-targets', Target, ['backup.read', 'settings.read'], { keywords: ['sicherungsziel', 's3', 'sftp', 'restic', 'extern'] }),
  E('backup-policy', 'backups', 'system-settings-section', DatabaseBackup, ['settings.read'], {
    ...generic('backups', 'defaultSchedule.time'), keywords: ['richtlinie', 'aufbewahrung', 'zeitplan', 'restore-test', 'retention'],
    status: (s, t) => (s.backups ? t('hub.status.backups', { time: String(get(s.backups, 'defaultSchedule.time') ?? '02:00'), daily: Number(get(s.backups, 'retention.keepDaily') ?? 7) }) : null),
  }),

  // Überwachung
  E('utilization', 'monitoring', 'system-utilization', Gauge, ['system.read'], {
    keywords: ['auslastung', 'cpu', 'ram', 'speicher', 'disk', 'netzwerk', 'graph', 'schwelle', 'überbuchung', 'overcommit', 'kapazität'],
    status: (s, t) => (s.capacity ? t('hub.status.utilization', { warn: Number(get(s.capacity, 'warnAtPct') ?? 80), cpu: Number(get(s.capacity, 'overcommit.cpu') ?? 4) }) : null),
  }),
  E('alerts', 'monitoring', 'system-alerts', Siren, ['monitor.read', 'system.read'], { module: 'monitoring', keywords: ['alarm', 'monitor', 'uptime', 'schwellen', 'incident'] }),
  E('monitoring', 'monitoring', 'system-settings-section', Wrench, ['settings.read'], { module: 'monitoring',
    ...generic('monitoring', 'minIntervalSeconds'), keywords: ['überwachung', 'intervall', 'standorte', 'tls-warnung'],
    status: (s, t) => (s.monitoring ? t('hub.status.monitoring', { days: Number(get(s.monitoring, 'resultRetentionDays') ?? 30) }) : null),
  }),
  E('notifications', 'monitoring', 'settings-notifications', BellRing, ['authenticated'], { keywords: ['benachrichtigung', 'webhook', 'ruhezeit', 'digest', 'e-mail', 'kanäle'] }),
  E('notification-defaults', 'monitoring', 'system-settings-section', Bell, ['settings.read'], {
    ...generic('notifications', 'defaultMinSeverity'), keywords: ['absender', 'standard', 'zusammenfassung'],
    status: (s, t) => (s.notifications ? t('hub.status.notifications', { severity: t(`notifications.severity.${String(get(s.notifications, 'defaultMinSeverity') ?? 'warning')}`) }) : null),
  }),

  // Updates & Wartung
  E('updates', 'updates', 'system-updates', RefreshCw, ['system.update'], { keywords: ['update', 'kanal', 'wartungsfenster', 'rollback', 'version'] }),
  E('maintenance', 'updates', 'system-settings-section', Wrench, ['settings.read'], {
    ...generic('updates', 'channel'), keywords: ['wartung', 'sicherheitsupdates', 'automatisch', 'kanal'],
    status: (s, t) => (s.updates ? t('hub.status.updates', { channel: String(get(s.updates, 'channel') ?? 'stable') }) : null),
  }),

  // Erweiterungen
  E('store', 'extensions', 'system-settings-section', Store, ['settings.read'], {
    ...generic('store', 'allowCommunity'), keywords: ['store', 'herausgeber', 'community', 'paket', 'npm', 'apt'],
    status: (s, t) => (s.store ? t(get(s.store, 'allowCommunity') ? 'hub.status.store_community' : 'hub.status.store_signed') : null),
  }),
  E('store-items', 'extensions', 'system-store-items', Server, ['store.manage'], { keywords: ['katalog', 'erweiterungen verwalten', 'einträge'] }),
  E('integrations', 'extensions', 'system-integrations', Plug, ['integration.read', 'serviceaccount.read'], { module: 'integrations', keywords: ['integration', 'sso', 'webhook', 'schnittstelle', 'drittanbieter'] }),
  E('ai', 'extensions', 'ai', Sparkles, ['ai.manage'], { module: 'ai', keywords: ['ki', 'modell', 'ollama', 'assistent', 'anbieter'] }),
]

export const entryTo = (e: HubEntry): RouteLocationRaw => ({ name: e.route, params: e.params, query: e.query })
export const entryAvailable = (e: HubEntry, router: Pick<Router, 'hasRoute'>): boolean => router.hasRoute(e.route)

/** Entries a user with `has` may see (at least one capability; `authenticated` is always held). */
export const visibleEntries = (has: (c: string) => boolean, opts: { singleOwner?: boolean; modules?: Readonly<Record<string, boolean>> } = {}): HubEntry[] =>
  HUB.filter((e) => e.capabilities.some((c) => c === 'authenticated' || has(c)) && !(opts.singleOwner && e.singleOwnerHidden) && (!e.module || opts.modules?.[e.module] !== false))

export interface FieldHit { entry: HubEntry; path: string; labelKey: string }
export interface SearchableField { section: string; path: string; labelKey: string; hintKey: string }

const norm = (s: string) => s.toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '')

/**
 * Search over entries (title, description, keywords) and individual setting keys (label, hint, path of the schema).
 * `text(key)` resolves an i18n key. Entries come first; setting hits are grouped under the entry of their section.
 */
export function searchHub(query: string, entries: HubEntry[], fields: SearchableField[], text: (key: string) => string): { entries: HubEntry[]; fields: FieldHit[] } {
  const words = norm(query).split(/\s+/).filter(Boolean)
  if (!words.length) return { entries: entries, fields: [] }
  const all = (hay: string) => words.every((w) => hay.includes(w))
  const hitEntries = entries.filter((e) => all(norm([text(e.titleKey), text(e.descKey), e.id, ...(e.keywords ?? [])].join(' '))))
  const hitFields: FieldHit[] = []
  for (const f of fields) {
    if (!all(norm([text(f.labelKey), text(f.hintKey), f.path].join(' ')))) continue
    const entry = entries.find((e) => e.section === f.section && (e.query?.field === f.path || e.query?.field?.split('.')[0] === f.path.split('.')[0])) ?? entries.find((e) => e.section === f.section)
    if (entry) hitFields.push({ entry, path: f.path, labelKey: f.labelKey })
  }
  return { entries: hitEntries, fields: hitFields.slice(0, 30) }
}
