import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router'
import { useAuth } from '@/composables/useAuth'
import { hasAnyCapability } from '@/nav'
import AppShell from '@/components/layout/AppShell.vue'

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
    /** What the assistant receives as context (`:id` of the route) */
    context?: 'service' | 'subscription'
  }
}

const page = (file: () => Promise<unknown>, meta: RouteRecordRaw['meta'], path: string, props = false): RouteRecordRaw =>
  ({ path, component: file, meta, props } as RouteRecordRaw)


function detailOf(parent: { label: string; to: string }, caps: string[], context?: 'service' | 'subscription') {
  return { title: parent.label, parent, detail: true, capabilities: caps, context }
}

const customers = { label: 'nav.customers', to: '/customers' }
const subscriptions = { label: 'nav.subscriptions', to: '/subscriptions' }
const services = { label: 'nav.services', to: '/services' }
const automations = { label: 'nav.automations', to: '/automations' }

export const routes: RouteRecordRaw[] = [
  { path: '/login', component: () => import('@/views/LoginView.vue'), meta: { public: true } },
  {
    path: '/',
    component: AppShell,
    children: [
      page(() => import('@/components/customer/HomeView.vue'), { title: 'nav.overview' }, ''),
      page(() => import('@/views/customers/CustomersView.vue'), { title: 'nav.customers', capabilities: ['customer.create'] }, 'customers'),
      page(() => import('@/views/customers/CustomerView.vue'), detailOf(customers, ['customer.create']), 'customers/:id', true),
      page(() => import('@/components/customer/SubscriptionsRoute.vue'), { title: 'nav.subscriptions', capabilities: ['subscription.read'] }, 'subscriptions'),
      page(() => import('@/views/subscriptions/SubscriptionView.vue'), detailOf(subscriptions, ['subscription.read'], 'subscription'), 'subscriptions/:id', true),
      page(() => import('@/components/customer/ServicesRoute.vue'), { title: 'nav.services', capabilities: ['service.read'] }, 'services'),
      page(() => import('@/components/customer/NewServiceRoute.vue'), { title: 'services.new', parent: services, capabilities: ['service.manage'] }, 'services/new'),
      page(() => import('@/views/services/ServiceView.vue'), detailOf(services, ['service.read'], 'service'), 'services/:id', true),
      page(() => import('@/components/customer/DomainsRoute.vue'), { title: 'nav.domains', capabilities: ['domain.read'] }, 'domains'),
      { path: 'domains/:id', redirect: '/domains' },
      page(() => import('@/components/customer/BackupsRoute.vue'), { title: 'nav.backups', capabilities: ['backup.read'] }, 'backups'),
      page(() => import('@/views/automations/AutomationsView.vue'), { title: 'nav.automations', capabilities: ['automation.read'] }, 'automations'),
      page(() => import('@/views/automations/AutomationView.vue'), { title: 'automations.new', parent: automations, capabilities: ['automation.manage'] }, 'automations/new', true),
      page(() => import('@/views/automations/AutomationView.vue'), detailOf(automations, ['automation.read']), 'automations/:id', true),
      page(() => import('@/views/automations/AutomationView.vue'), detailOf(automations, ['automation.read']), 'automations/:id/runs/:runId', true),
      { path: 'approvals', redirect: '/automations?tab=approvals' },
      page(() => import('@/views/ai/AiView.vue'), { title: 'nav.ai', capabilities: ['ai.use', 'ai.manage'] }, 'ai'),
      page(() => import('@/views/world/WorldView.vue'), { title: 'nav.world', capabilities: ['system.read'] }, 'world'),
      page(() => import('@/views/system/PlansView.vue'), { title: 'nav.plans', capabilities: ['serviceplan.manage'] }, 'plans'),
      page(() => import('@/views/system/ServersView.vue'), { title: 'nav.servers', capabilities: ['node.manage'] }, 'system/nodes'),
      { path: 'system/cells', redirect: '/system/nodes?tab=cells' },
      { path: 'system/ai', redirect: '/ai' },
      page(() => import('@/views/system/UpdatesView.vue'), { title: 'nav.updates', capabilities: ['system.update'] }, 'system/updates'),
      page(() => import('@/views/system/AuditView.vue'), { title: 'nav.audit', capabilities: ['system.read'] }, 'system/audit'),
      page(() => import('@/components/customer/HelpRoute.vue'), { title: 'nav.help', capabilities: ['help.read'] }, 'help'),
      page(() => import('@/views/settings/NotificationSettingsView.vue'), { title: 'settings.notifications.title' }, 'settings/notifications'),
    ],
  },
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
  const needed = to.matched.flatMap((r) => r.meta.capabilities ?? [])
  if (needed.length && !hasAnyCapability(auth.capabilities.value, needed)) return '/'
  return true
})
