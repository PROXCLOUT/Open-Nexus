import type { Component } from 'vue'
import {
  Users, Package, ShieldCheck, Globe, Boxes, DatabaseBackup, Workflow, Sparkles, Layers, Server, RefreshCw, ScrollText, LifeBuoy, LayoutDashboard, Orbit, FolderKanban, Store, Settings2, Receipt, PackageCheck, BookOpen, PackagePlus, FolderTree, FileCode2, Mail, Activity,
} from 'lucide-vue-next'

export type NavGroupId = 'hosting' | 'automation' | 'system'

export interface NavItem {
  id: string
  to: string
  icon: Component
  /** i18n key of the label */
  label: string
  group: NavGroupId
  /** Visible when the user holds at least one of these capabilities ('authenticated' = always). */
  capabilities: string[]
  /** Second key of the `g <key>` shortcut */
  shortcut: string
  /**
   * `main`: always visible (at most MAIN_LIMIT per role, enforced by nav.test.ts); `more`: collapsed under "Mehr";
   * `footer`: help and docs at the foot of the sidebar.
   */
  tier: NavTier
}

export type NavTier = 'main' | 'more' | 'footer'
/** A role never sees more than this many always-visible entries (concept rule: customers at most 7). */
export const MAIN_LIMIT = 7

// Binding table: ADR-0007. Visibility derives from capabilities of GET /me, never from role names.
export const NAV: NavItem[] = [
  { id: 'overview', to: '/', icon: LayoutDashboard, label: 'nav.overview', group: 'hosting', capabilities: ['authenticated'], shortcut: 'o', tier: 'main' },
  { id: 'customers', to: '/customers', icon: Users, label: 'nav.customers', group: 'hosting', capabilities: ['customer.create'], shortcut: 'c', tier: 'main' },
  { id: 'subscriptions', to: '/subscriptions', icon: Package, label: 'nav.subscriptions', group: 'hosting', capabilities: ['subscription.read'], shortcut: 'a', tier: 'main' },
  { id: 'projects', to: '/projects', icon: FolderKanban, label: 'nav.projects', group: 'hosting', capabilities: ['project.read'], shortcut: 'j', tier: 'main' },
  { id: 'services', to: '/services', icon: Boxes, label: 'nav.services', group: 'hosting', capabilities: ['service.read'], shortcut: 's', tier: 'main' },
  { id: 'domains', to: '/domains', icon: Globe, label: 'nav.domains', group: 'hosting', capabilities: ['domain.read'], shortcut: 'd', tier: 'main' },
  { id: 'backups', to: '/backups', icon: DatabaseBackup, label: 'nav.backups', group: 'hosting', capabilities: ['backup.read'], shortcut: 'b', tier: 'main' },
  { id: 'mail', to: '/mail', icon: Mail, label: 'nav.mail', group: 'hosting', capabilities: ['mail.read'], shortcut: 'm', tier: 'more' },
  { id: 'files', to: '/files', icon: FolderTree, label: 'nav.files', group: 'hosting', capabilities: ['files.read'], shortcut: 'g', tier: 'more' },
  { id: 'store', to: '/store', icon: Store, label: 'nav.store', group: 'hosting', capabilities: ['extension.read', 'extension.manage'], shortcut: 't', tier: 'more' },
  { id: 'software', to: '/software', icon: PackageCheck, label: 'nav.software', group: 'hosting', capabilities: ['software.read'], shortcut: 'f', tier: 'more' },
  { id: 'automations', to: '/automations', icon: Workflow, label: 'nav.automations', group: 'automation', capabilities: ['automation.read'], shortcut: 'w', tier: 'more' },
  { id: 'ai', to: '/ai', icon: Sparkles, label: 'nav.ai', group: 'automation', capabilities: ['ai.use', 'ai.manage'], shortcut: 'k', tier: 'more' },
  // Operators: security center; everyone else: their own account security (MFA, sessions, support access).
  { id: 'security', to: '/security', icon: ShieldCheck, label: 'nav.security', group: 'system', capabilities: ['authenticated'], shortcut: 'y', tier: 'more' },
  { id: 'world', to: '/world', icon: Orbit, label: 'nav.world', group: 'system', capabilities: ['system.read'], shortcut: 'e', tier: 'more' },
  { id: 'storeadmin', to: '/system/store-items', icon: PackagePlus, label: 'nav.storeadmin', group: 'system', capabilities: ['store.manage'], shortcut: 'x', tier: 'more' },
  { id: 'plans', to: '/plans', icon: Layers, label: 'nav.plans', group: 'system', capabilities: ['serviceplan.manage'], shortcut: 'p', tier: 'more' },
  { id: 'servers', to: '/system/nodes', icon: Server, label: 'nav.servers', group: 'system', capabilities: ['node.manage'], shortcut: 'v', tier: 'more' },
  // Operators: utilisation of the whole server by customer, subscription, project, environment, service. Shortcut `g 1` (all letters are taken).
  { id: 'monitoring', to: '/monitoring', icon: Activity, label: 'nav.monitoring', group: 'system', capabilities: ['metrics.system.read'], shortcut: '1', tier: 'more' },
  { id: 'php', to: '/system/php', icon: FileCode2, label: 'nav.php', group: 'system', capabilities: ['php.system.read'], shortcut: 'q', tier: 'more' },
  { id: 'backuptargets', to: '/system/backup-targets', icon: DatabaseBackup, label: 'nav.backuptargets', group: 'system', capabilities: ['backuptarget.read'], shortcut: 'z', tier: 'more' },
  { id: 'updates', to: '/system/updates', icon: RefreshCw, label: 'nav.updates', group: 'system', capabilities: ['system.update'], shortcut: 'u', tier: 'more' },
  { id: 'billing', to: '/billing', icon: Receipt, label: 'nav.billing', group: 'system', capabilities: ['billing.read'], shortcut: 'r', tier: 'more' },
  { id: 'settings', to: '/system/settings', icon: Settings2, label: 'nav.settings', group: 'system', capabilities: ['settings.read'], shortcut: 'i', tier: 'more' },
  { id: 'audit', to: '/system/audit', icon: ScrollText, label: 'nav.audit', group: 'system', capabilities: ['system.read'], shortcut: 'l', tier: 'more' },
  { id: 'help', to: '/help', icon: LifeBuoy, label: 'nav.help', group: 'system', capabilities: ['help.read'], shortcut: 'h', tier: 'footer' },
  // Operators and developers (advanced view only, see SidebarNav): documentation at /docs.
  { id: 'docs', to: '/docs', icon: BookOpen, label: 'nav.docs', group: 'system', capabilities: ['system.read', 'service.env.read'], shortcut: 'n', tier: 'footer' },
]

export const GROUP_LABEL: Record<NavGroupId, string> = {
  hosting: 'nav.group.hosting',
  automation: 'nav.group.automation',
  system: 'nav.group.system',
}

export function hasCapability(capabilities: readonly string[], needed: string): boolean {
  return needed === 'authenticated' || capabilities.includes(needed)
}

export function hasAnyCapability(capabilities: readonly string[], needed: readonly string[]): boolean {
  return needed.some((c) => hasCapability(capabilities, c))
}

/** Items the user may see, in table order. */
export function visibleNav(capabilities: readonly string[]): NavItem[] {
  return NAV.filter((item) => hasAnyCapability(capabilities, item.capabilities))
}

export interface NavGroup { id: NavGroupId; label: string; items: NavItem[] }

/** Visible items grouped for the sidebar; empty groups disappear. */
export function groupedNav(capabilities: readonly string[]): NavGroup[] {
  const items = visibleNav(capabilities)
  return (['hosting', 'automation', 'system'] as const)
    .map((id) => ({ id, label: GROUP_LABEL[id], items: items.filter((i) => i.group === id) }))
    .filter((g) => g.items.length > 0)
}

export interface NavLayout {
  /** Always visible, in table order. */
  main: NavItem[]
  /** Rarely used areas, grouped; shown under "Mehr". */
  more: NavGroup[]
  /** Help and docs at the foot. */
  footer: NavItem[]
}

/** Sidebar layout of the global level: a short main list, the rest under "Mehr". `simple` hides the docs entry. */
export function navLayout(capabilities: readonly string[], simple = false): NavLayout {
  const items = visibleNav(capabilities).filter((i) => !(simple && i.id === 'docs'))
  const moreItems = items.filter((i) => i.tier === 'more')
  return {
    main: items.filter((i) => i.tier === 'main'),
    more: (['hosting', 'automation', 'system'] as const)
      .map((id) => ({ id, label: GROUP_LABEL[id], items: moreItems.filter((i) => i.group === id) }))
      .filter((g) => g.items.length > 0),
    footer: items.filter((i) => i.tier === 'footer'),
  }
}
