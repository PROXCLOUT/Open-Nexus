import type { ViewName } from './composables/useAuth'

export interface NavItem { to: string; label: string }

// Studio stays at five entries (max. seven); areas without an API (mail, files, billing) are hidden.
export const NAV: Record<ViewName, NavItem[]> = {
  studio: [
    { to: '/studio', label: 'studio.nav.overview' },
    { to: '/studio/websites', label: 'studio.nav.websites' },
    { to: '/studio/domains', label: 'studio.nav.domains' },
    { to: '/studio/restore', label: 'studio.nav.restore' },
    { to: '/studio/help', label: 'studio.nav.help' },
  ],
  workbench: [{ to: '/workbench', label: 'workbench.nav.projects' }],
  operator: [
    { to: '/operator/nodes', label: 'operator.nav.nodes' },
    { to: '/operator/cells', label: 'operator.nav.cells' },
    { to: '/operator/jobs', label: 'operator.nav.jobs' },
    { to: '/operator/requests', label: 'operator.nav.requests' },
    { to: '/operator/audit', label: 'operator.nav.audit' },
    { to: '/operator/updates', label: 'operator.nav.updates' },
  ],
}
