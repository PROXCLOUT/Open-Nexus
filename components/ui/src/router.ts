import { createRouter, createWebHistory } from 'vue-router'
import { useAuth, type ViewName } from '@/composables/useAuth'
import AppShell from '@/components/AppShell.vue'

const view = (name: ViewName) => ({ view: name })

export const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/login', component: () => import('@/views/LoginView.vue'), meta: { public: true } },
    {
      path: '/studio', component: AppShell, props: view('studio'),
      children: [
        { path: '', component: () => import('@/views/studio/OverviewView.vue') },
        { path: 'websites', component: () => import('@/views/studio/WebsitesView.vue') },
        { path: 'websites/new', component: () => import('@/views/studio/WebsiteWizard.vue') },
        { path: 'domains', component: () => import('@/views/studio/DomainsView.vue') },
        { path: 'domains/new', component: () => import('@/views/studio/DomainWizard.vue') },
        { path: 'restore', component: () => import('@/views/studio/RestoreView.vue') },
        { path: 'help', component: () => import('@/views/studio/HelpView.vue') },
      ],
    },
    {
      path: '/workbench', component: AppShell, props: view('workbench'),
      children: [
        { path: '', component: () => import('@/views/workbench/ProjectsView.vue') },
        { path: 'projects/:projectId', component: () => import('@/views/workbench/ProjectView.vue'), props: true },
        { path: 'sites/:siteId', component: () => import('@/views/workbench/SiteView.vue'), props: true },
      ],
    },
    {
      path: '/operator', component: AppShell, props: view('operator'),
      children: [
        { path: '', redirect: '/operator/nodes' },
        { path: 'nodes', component: () => import('@/views/operator/NodesView.vue') },
        { path: 'cells', component: () => import('@/views/operator/CellsView.vue') },
        { path: 'jobs', component: () => import('@/views/operator/JobsView.vue') },
        { path: 'requests', component: () => import('@/views/operator/RequestsView.vue') },
        { path: 'audit', component: () => import('@/views/operator/AuditView.vue') },
        { path: 'updates', component: () => import('@/views/operator/UpdatesView.vue') },
      ],
    },
    {
      // Personal settings, reachable from the user menu in every view; the shell shows the user's first view
      path: '/settings', component: AppShell, props: () => ({ view: useAuth().defaultView.value }),
      children: [
        { path: 'notifications', component: () => import('@/views/settings/NotificationSettingsView.vue') },
      ],
    },
    { path: '/:rest(.*)*', component: () => import('@/views/NotFoundView.vue') },
  ],
})

router.beforeEach(async (to) => {
  const auth = useAuth()
  if (to.meta.public) return auth.token.value ? '/' : true
  if (!auth.token.value) return { path: '/login', query: { redirect: to.fullPath } }
  if (!auth.me.value) {
    try { await auth.fetchMe() } catch { auth.clearSession(); return '/login' }
  }
  if (to.path === '/') return `/${auth.defaultView.value}`
  const first = to.path.split('/')[1] as ViewName
  if (['studio', 'workbench', 'operator'].includes(first) && !auth.views.value.includes(first)) {
    return `/${auth.defaultView.value}`
  }
  return true
})
