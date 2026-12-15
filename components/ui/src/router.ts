import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { useAuth } from '@/composables/useAuth'
import { hasAnyCapability, moduleOfPath, moduleOn } from '@/nav'
import AppShell from '@/components/layout/AppShell.vue'
import type { ContextType } from '@/navContext'

declare module 'vue-router' {
  interface RouteMeta {
    public?: boolean
    /** i18n key of the page title (breadcrumb) */
    title?: string
    parent?: { label: string; to: string }
    /** Detail page: last breadcrumb shows the entity name */
    detail?: boolean
    /** Page needs at least one of these capabilities */
    capabilities?: string[]
    /** Object type of the route (`:id`): drives the contextual sidebar and what the assistant receives as context */
    context?: ContextType
  }
}

const page = (file: () => Promise<unknown>, meta: RouteRecordRaw['meta'], path: string, props: RouteRecordRaw['props'] = false): RouteRecordRaw =>
  ({ path, component: file, meta, props } as RouteRecordRaw)

const named = (name: string, route: RouteRecordRaw): RouteRecordRaw => ({ ...route, name })

function detailOf(parent: { label: string; to: string }, caps: string[], context?: ContextType) {
  return { title: parent.label, parent, detail: true, capabilities: caps, context }
}

/** Object routes pass only `id`; `:section` is read by the sidebar and the view from the route. */
const idOnly = (r: { params: Record<string, string | string[]> }) => ({ id: r.params.id })
const customers = { label: 'nav.customers', to: '/customers' }
const subscriptions = { label: 'nav.subscriptions', to: '/subscriptions' }
const projects = { label: 'nav.projects', to: '/projects' }
const services = { label: 'nav.services', to: '/services' }
const domains = { label: 'nav.domains', to: '/domains' }
const automations = { label: 'nav.automations', to: '/automations' }
const mail = { label: 'nav.mail', to: '/mail' }

/** Capability per section of the files workspace (Umgebung/Service) */
const SECTION_CAPS = { files: 'files.read', sftp: 'ssh.read', terminal: 'terminal.use' } as const

export const routes: RouteRecordRaw[] = [
  { path: '/login', component: () => import('@/views/LoginView.vue'), meta: { public: true } },
  // an operator without a passkey sees only this page (HP-10); the server enforces it, the guard below sends the user here
  { path: '/enrol-passkey', component: () => import('@/views/PasskeyEnrolView.vue'), meta: { title: 'enrol.title' } },
  {
    path: '/',
    component: AppShell,
    children: [
      page(() => import('@/components/customer/HomeView.vue'), { title: 'nav.overview' }, ''),
      page(() => import('@/views/customers/CustomersView.vue'), { title: 'nav.customers', capabilities: ['customer.create'] }, 'customers'),
      page(() => import('@/views/customers/CustomerView.vue'), detailOf(customers, ['customer.create'], 'customer'), 'customers/:id/:section?', idOnly),
      page(() => import('@/components/customer/SubscriptionsRoute.vue'), { title: 'nav.subscriptions', capabilities: ['subscription.read'] }, 'subscriptions'),
      page(() => import('@/views/subscriptions/SubscriptionView.vue'), detailOf(subscriptions, ['subscription.read'], 'subscription'), 'subscriptions/:id/:section?', idOnly),
      page(() => import('@/views/projects/ProjectsView.vue'), { title: 'nav.projects', capabilities: ['project.read'] }, 'projects'),
      page(() => import('@/views/projects/ProjectView.vue'), detailOf(projects, ['project.read'], 'project'), 'projects/:id/:section?', idOnly),
      // Dateien, FTP/SFTP, Terminal: eigene Ansicht je Bereich (vor der allgemeinen `:section?`-Route, die Regex-Segmente gewinnen ohnehin)
      ...(['files', 'sftp', 'terminal'] as const).flatMap((section) => [
        page(() => import('@/views/files/FilesWorkspaceView.vue'), detailOf(projects, [SECTION_CAPS[section]], 'environment'), `environments/:id/:section(${section})`, (r) => ({ id: r.params.id, scope: 'environment', section })),
        ...(section === 'sftp' ? [] : [page(() => import('@/views/files/FilesWorkspaceView.vue'), detailOf(services, [SECTION_CAPS[section]], 'service'), `services/:id/:section(${section})`, (r: { params: Record<string, string | string[]> }) => ({ id: r.params.id, scope: 'service', section }))]),
      ]),
      page(() => import('@/views/cron/CronView.vue'), detailOf(projects, ['cron.read'], 'environment'), 'environments/:id/cron', idOnly),
      page(() => import('@/views/wordpress/WordpressView.vue'), detailOf(projects, ['wordpress.read'], 'environment'), 'environments/:id/wordpress', idOnly),
      page(() => import('@/views/wordpress/WordpressSiteView.vue'), detailOf(projects, ['wordpress.read'], 'environment'), 'environments/:id/wordpress/:installId', (r) => ({ id: r.params.id, installId: r.params.installId })),
      named('system-files', page(() => import('@/views/files/FilesRootView.vue'), { title: 'nav.files', capabilities: ['files.read'] }, 'files')),
      page(() => import('@/views/projects/EnvironmentView.vue'), detailOf(projects, ['project.read'], 'environment'), 'environments/:id/:section?', idOnly),
      page(() => import('@/views/store/StoreView.vue'), { title: 'nav.store', capabilities: ['extension.read', 'extension.manage'] }, 'store'),
      page(() => import('@/views/store/StoreItemView.vue'), detailOf({ label: 'nav.store', to: '/store' }, ['extension.read', 'extension.manage']), 'store/:id', true),
      named('system-store-items', page(() => import('@/views/store-admin/StoreAdminView.vue'), { title: 'nav.storeadmin', capabilities: ['store.manage'] }, 'system/store-items')),
      named('system-store-updates', page(() => import('@/views/store-admin/StoreUpdatesView.vue'), { title: 'storeupdate.overview.title', parent: { label: 'nav.storeadmin', to: '/system/store-items' }, capabilities: ['store.read'] }, 'system/store-updates')),
      page(() => import('@/views/store-admin/StoreItemEditView.vue'), detailOf({ label: 'nav.storeadmin', to: '/system/store-items' }, ['store.manage']), 'system/store-items/:id', true),
      page(() => import('@/views/software/SoftwareView.vue'), { title: 'nav.software', capabilities: ['software.read'] }, 'software'),
      page(() => import('@/views/security/SecurityView.vue'), { title: 'nav.security' }, 'security'),
      // own account: MFA, passkeys, sessions, tokens – also for operators (their "Sicherheit" is the security centre)
      page(() => import('@/views/security/account/CustomerSecurity.vue'), { title: 'user.account_security' }, 'account/security'),
      page(() => import('@/views/security/FindingView.vue'), detailOf({ label: 'nav.security', to: '/security' }, ['security.read']), 'security/findings/:id', true),
      page(() => import('@/views/security/QuarantineView.vue'), detailOf({ label: 'nav.security', to: '/security' }, ['security.read']), 'security/quarantines/:id', true),
      named('system-settings', page(() => import('@/views/settings/SettingsHubView.vue'), { title: 'nav.settings', capabilities: ['settings.read'] }, 'system/settings')),
      named('system-settings-section', page(() => import('@/views/settings/GlobalSettingsView.vue'), { title: 'settings.page_title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['settings.read'] }, 'system/settings/:section')),
      named('monitoring', page(() => import('@/views/monitoring/MonitoringView.vue'), { title: 'sysmon.title', capabilities: ['metrics.system.read'] }, 'monitoring')),
      named('system-utilization', page(() => import('@/views/settings/UtilizationView.vue'), { title: 'util.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['system.read'] }, 'system/utilization')),
      named('system-certificates', page(() => import('@/views/system/CertificatesOverviewView.vue'), { title: 'certops.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['certificate.read'] }, 'system/certificates')),
      named('system-alerts', page(() => import('@/views/system/AlertsOverviewView.vue'), { title: 'alertops.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['monitor.read', 'alert.read'] }, 'system/alerts')),
      named('system-databases', page(() => import('@/views/system/DatabasesOverviewView.vue'), { title: 'dbops.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['service.read'] }, 'system/databases')),
      named('notifications', page(() => import('@/views/notifications/NotificationsView.vue'), { title: 'notifc.title' }, 'notifications')),
      named('system-shell', page(() => import('@/views/system/SystemShellView.vue'), { title: 'sysshell.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['terminal.use'] }, 'system/shell')),
      named('system-modules', page(() => import('@/views/settings/ModulesView.vue'), { title: 'modules.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['settings.read'] }, 'system/modules')),
      named('system-team', page(() => import('@/views/settings/TeamRolesView.vue'), { title: 'team.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['operator.team.read'] }, 'system/team')),
      named('system-default-pages', page(() => import('@/views/settings/DefaultPagesView.vue'), { title: 'defaultpages.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['settings.read'] }, 'system/default-pages')),
      page(() => import('@/views/bulk/BulkView.vue'), detailOf({ label: 'nav.audit', to: '/system/audit?tab=bulk' }, []), 'bulk/:id', true),
      page(() => import('@/views/billing/BillingView.vue'), { title: 'nav.billing', capabilities: ['billing.read'] }, 'billing'),
      page(() => import('@/views/billing/BillingReturn.vue'), { title: 'nav.billing', parent: { label: 'nav.billing', to: '/billing' }, capabilities: ['billing.read'] }, 'billing/return'),
      page(() => import('@/components/customer/ServicesRoute.vue'), { title: 'nav.services', capabilities: ['service.read'] }, 'services'),
      page(() => import('@/components/customer/NewServiceRoute.vue'), { title: 'services.new', parent: services, capabilities: ['service.manage'] }, 'services/new'),
      page(() => import('@/views/services/ServiceView.vue'), detailOf(services, ['service.read'], 'service'), 'services/:id/:section?', idOnly),
      page(() => import('@/components/customer/DomainsRoute.vue'), { title: 'nav.domains', capabilities: ['domain.read'] }, 'domains'),
      page(() => import('@/views/domains/DomainView.vue'), detailOf(domains, ['domain.read'], 'domain'), 'domains/:id/:section?', idOnly),
      page(() => import('@/components/customer/BackupsRoute.vue'), { title: 'nav.backups', capabilities: ['backup.read'] }, 'backups'),
      page(() => import('@/views/automations/AutomationsView.vue'), { title: 'nav.automations', capabilities: ['automation.read'] }, 'automations'),
      page(() => import('@/views/automations/AutomationView.vue'), { title: 'automations.new', parent: automations, capabilities: ['automation.manage'] }, 'automations/new', true),
      page(() => import('@/views/automations/AutomationView.vue'), detailOf(automations, ['automation.read']), 'automations/:id', true),
      page(() => import('@/views/automations/AutomationView.vue'), detailOf(automations, ['automation.read']), 'automations/:id/runs/:runId', true),
      { path: 'approvals', redirect: '/automations?tab=approvals' },
      named('ai', page(() => import('@/views/ai/AiView.vue'), { title: 'nav.ai', capabilities: ['ai.use', 'ai.manage'] }, 'ai')),
      page(() => import('@/views/system/PlansView.vue'), { title: 'nav.plans', capabilities: ['serviceplan.manage'] }, 'plans'),
      named('system-nodes', page(() => import('@/views/system/ServersView.vue'), { title: 'nav.servers', capabilities: ['node.manage'] }, 'system/nodes')),
      page(() => import('@/views/system/ServerView.vue'), detailOf({ label: 'nav.servers', to: '/system/nodes' }, ['node.manage']), 'system/nodes/:id', idOnly),
      { path: 'system/cells', redirect: '/system/nodes?tab=cells' },
      // System → Sicherheit: WAF, Einbruchsabwehr, Virenscan (benannte Routen; die Einstellungs-Übersicht verlinkt sie)
      { path: 'system/security', redirect: { name: 'system-security-waf' } },
      ...(['waf', 'ips', 'malware'] as const).map((tab) => ({ name: `system-security-${tab}`, path: `system/security/${tab}`, component: () => import('@/views/system/security/SecurityOpsView.vue'), meta: { title: 'secops.title', capabilities: { waf: ['waf.system.read'], ips: ['ips.read'], malware: ['malware.system.read'] }[tab] } }) as RouteRecordRaw),
      { path: 'system/ai', redirect: '/ai' },
      named('system-dns', page(() => import('@/views/system/DnsView.vue'), { title: 'dnsx.hub.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['dns.provider.read'] }, 'system/dns')),
      named('system-ingress', page(() => import('@/views/system/IngressView.vue'), { title: 'ingress.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['ingress.read'] }, 'system/ingress')),
      named('system-ssh', page(() => import('@/views/system/SshOverviewView.vue'), { title: 'sshops.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['ssh.system.read'] }, 'system/ssh')),
      named('system-cron', page(() => import('@/views/system/CronOverviewView.vue'), { title: 'cronops.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['cron.system.read'] }, 'system/cron')),
      named('system-integrations', page(() => import('@/views/integrations/IntegrationsView.vue'), { title: 'integrations.title', parent: { label: 'nav.settings', to: '/system/settings' }, capabilities: ['integration.read', 'serviceaccount.read'] }, 'system/integrations')),
      page(() => import('@/views/integrations/IntegrationView.vue'), detailOf({ label: 'integrations.title', to: '/system/integrations' }, ['integration.read']), 'system/integrations/:id'),
      named('stacks', page(() => import('@/views/stacks/StacksView.vue'), { title: 'nav.stacks', capabilities: ['stack.read'] }, 'stacks')),
      page(() => import('@/views/stacks/StackView.vue'), detailOf({ label: 'nav.stacks', to: '/stacks' }, ['stack.read']), 'stacks/:id', idOnly),
      named('system-php', page(() => import('@/views/system/PhpView.vue'), { title: 'nav.php', capabilities: ['php.system.read'] }, 'system/php')),
      { ...page(() => import('@/views/system/BackupTargetsView.vue'), { title: 'nav.backuptargets', capabilities: ['backuptarget.read'] }, 'system/backup-targets'), name: 'system-backup-targets' },
      named('system-updates', page(() => import('@/views/system/UpdatesView.vue'), { title: 'nav.updates', capabilities: ['system.update'] }, 'system/updates')),
      page(() => import('@/views/system/AuditView.vue'), { title: 'nav.audit', capabilities: ['system.read'] }, 'system/audit'),
      page(() => import('@/views/docs/DocsView.vue'), { title: 'docs.title' }, 'docs'),
      page(() => import('@/views/docs/DocsView.vue'), { title: 'docs.title' }, 'docs/:path(.*)'),
      page(() => import('@/components/customer/HelpRoute.vue'), { title: 'nav.help', capabilities: ['help.read'] }, 'help'),
      // E-Mail: Kunden und Betreiber (Domains, Postfächer, Spam, Webmail); Betreiber-Teil (Server, Warteschlange, Einstellungen) unter system/mail
      page(() => import('@/views/mail/MailView.vue'), { title: 'nav.mail', capabilities: ['mail.read'] }, 'mail'),
      page(() => import('@/views/mail/MailDomainView.vue'), detailOf(mail, ['mail.read']), 'mail/domains/:id/:section?', idOnly),
      { ...page(() => import('@/views/mail/MailOperatorView.vue'), { title: 'mailadmin.title', parent: mail, capabilities: ['mailserver.read'] }, 'system/mail'), name: 'system-mail' },
      named('settings-notifications', page(() => import('@/views/settings/NotificationSettingsView.vue'), { title: 'settings.notifications.title' }, 'settings/notifications')),
    ],
  },
  // Standalone command center: its own layout (no AppShell: no sidebar, no top bar) and its own lazy chunk
  { path: '/world', component: () => import('@/views/world/WorldView.vue'), meta: { title: 'nav.world', capabilities: ['system.read'] } },
  { path: '/set-password', component: () => import('@/views/SetPasswordView.vue'), meta: { public: true, title: 'setpw.title_invite' } },
  { path: '/:rest(.*)*', component: () => import('@/views/NotFoundView.vue'), meta: { public: true } },
]

export const router = createRouter({ history: createWebHistory(), routes })

router.beforeEach(async (to) => {
  const auth = useAuth()
  if (to.meta.public) return to.path === '/login' && auth.token.value ? '/' : true
  if (!auth.token.value) return { path: '/login', query: { redirect: to.fullPath } }
  if (!auth.me.value) {
    try { await auth.fetchMe() } catch { auth.clearSession(); return '/login' }
  }
  // mandatory operator passkey: nothing but the enrolment page until one exists
  const enrol = auth.me.value?.security?.passkeyEnrolmentRequired === true
  if (enrol && to.path !== '/enrol-passkey') return '/enrol-passkey'
  if (!enrol && to.path === '/enrol-passkey') return '/'
  // a page of a switched-off module is not there (the server answers 404 module.disabled): back to the start page
  if (!moduleOn(auth.me.value?.modules, moduleOfPath(to.path))) return '/'
  const needed = to.matched.flatMap((r) => r.meta.capabilities ?? [])
  if (needed.length && !hasAnyCapability(auth.capabilities.value, needed)) return '/'
  return true
})
