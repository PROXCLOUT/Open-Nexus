import type { Component } from 'vue'
import {
  LayoutDashboard, Network, Layers, Boxes, Globe, DatabaseBackup, Puzzle, ShieldHalf, Settings2, Rocket, ScrollText, KeyRound, Package, Users, Sparkles, StickyNote, RefreshCw, FolderKanban, FolderOpen, Cable, SquareTerminal, Clock, FileCode2, Newspaper, Database,
} from 'lucide-vue-next'
import { hasAnyCapability, moduleOn } from '@/nav'
import { accessAllowed, type AccessKey, type AccessSwitches } from '@/utils/access'

/**
 * Contextual sidebar: ONE configuration per object type. Inside an object the sidebar shows the sections of that
 * object (what used to be tabs) with "Zurück zu <Eltern>" on top. The route decides: `meta.context` names the type,
 * `params.id` the object and `params.section` the active section (legacy `?tab=` links keep working).
 * Hierarchy (ADR-0007/0010): Kunde → Abonnement → Projekt → Umgebung / Service.
 * Dateien, FTP/SFTP-Zugänge and Terminal (views/files, views/sftp, views/terminal) are sections of Umgebung and Service; they follow the
 * capabilities `files.read`, `ssh.read`, `terminal.use` (the terminal is hidden in the simple view).
 */
export type ContextType = 'customer' | 'subscription' | 'project' | 'environment' | 'service' | 'domain'

export interface ContextSection {
  /** Section id = value of `params.section` (the first section is the default and has no suffix) */
  id: string
  icon: Component
  /** Hidden unless the user holds one of these capabilities */
  capabilities?: string[]
  /** Hidden in the simple (customer) view */
  advanced?: boolean
  /** Hidden when the access switch of the subscription is off (operators always see it) */
  access?: AccessKey
  /** Only shown when the loaded object offers it (`ObjectState.offers`): e.g. PHP only for a website that runs PHP. Hidden while the object loads, so the entry never flaps. */
  optIn?: boolean
  /** Module switch that carries the section (hidden while the module is off, HP-10) */
  module?: string
}

export interface ContextConfig {
  type: ContextType
  /** Base path of the object, e.g. `/projects/:id` */
  base: (id: string) => string
  /** i18n key of the object type ("Projekt") */
  kind: string
  /** i18n prefix of the section labels: `<labelPrefix>.<section id>` (the former tab texts) */
  labelPrefix: string
  /** Where "Zurück" leads when the parent is unknown, and the i18n key of that list */
  list: { to: string; label: string }
  sections: ContextSection[]
}

export const CONTEXTS: Record<ContextType, ContextConfig> = {
  customer: {
    type: 'customer', base: (id) => `/customers/${id}`, kind: 'nav.ctx.kind.customer', labelPrefix: 'customers.tab', list: { to: '/customers', label: 'nav.customers' },
    sections: [
      { id: 'overview', icon: LayoutDashboard },
      { id: 'subscriptions', icon: Package },
      { id: 'users', icon: Users },
      { id: 'ai', icon: Sparkles, capabilities: ['ai.assign'] },
      { id: 'notes', icon: StickyNote },
    ],
  },
  subscription: {
    type: 'subscription', base: (id) => `/subscriptions/${id}`, kind: 'nav.ctx.kind.subscription', labelPrefix: 'subscriptions.tab', list: { to: '/subscriptions', label: 'nav.subscriptions' },
    sections: [
      { id: 'overview', icon: LayoutDashboard },
      { id: 'projects', icon: FolderKanban, capabilities: ['project.read'] },
      { id: 'services', icon: Boxes },
      { id: 'domains', icon: Globe },
      { id: 'backups', icon: DatabaseBackup },
      { id: 'files', icon: FolderOpen, capabilities: ['files.read'], access: 'files' },
      { id: 'ssh', icon: Cable, capabilities: ['ssh.read'], access: 'ssh' },
      { id: 'team', icon: Users },
      { id: 'ai', icon: Sparkles, capabilities: ['ai.use'] },
      { id: 'updates', icon: RefreshCw, capabilities: ['software.read'] },
      { id: 'settings', icon: Settings2, capabilities: ['subscription.update', 'subscription.limits', 'subscription.delete'] },
    ],
  },
  project: {
    type: 'project', base: (id) => `/projects/${id}`, kind: 'nav.ctx.kind.project', labelPrefix: 'projects.tab', list: { to: '/projects', label: 'nav.projects' },
    sections: [
      { id: 'overview', icon: LayoutDashboard },
      { id: 'environments', icon: Layers },
      { id: 'services', icon: Boxes, capabilities: ['service.read'] },
      { id: 'domains', icon: Globe, capabilities: ['domain.read'] },
      { id: 'backups', icon: DatabaseBackup, capabilities: ['backup.read'] },
      { id: 'extensions', icon: Puzzle, capabilities: ['extension.read', 'extension.manage'] },
      { id: 'egress', icon: ShieldHalf, capabilities: ['project.read'], advanced: true },
      { id: 'settings', icon: Settings2, capabilities: ['project.manage', 'project.move', 'project.delete'] },
    ],
  },
  environment: {
    type: 'environment', base: (id) => `/environments/${id}`, kind: 'nav.ctx.kind.environment', labelPrefix: 'environment.tab', list: { to: '/projects', label: 'nav.projects' },
    sections: [
      { id: 'overview', icon: LayoutDashboard },
      { id: 'services', icon: Boxes, capabilities: ['service.read'] },
      { id: 'domains', icon: Globe, capabilities: ['domain.read'] },
      { id: 'backups', icon: DatabaseBackup, capabilities: ['backup.read'] },
      { id: 'files', icon: FolderOpen, capabilities: ['files.read'], access: 'files' },
      { id: 'sftp', icon: Cable, capabilities: ['ssh.read'], access: 'ssh' },
      { id: 'cron', icon: Clock, capabilities: ['cron.read'], access: 'cron' },
      { id: 'wordpress', icon: Newspaper, capabilities: ['wordpress.read'], module: 'wordpress' },
      { id: 'terminal', icon: SquareTerminal, capabilities: ['terminal.use'], advanced: true, access: 'terminal' },
      { id: 'variables', icon: KeyRound, capabilities: ['service.env.read'], advanced: true },
      { id: 'egress', icon: ShieldHalf, advanced: true },
      { id: 'settings', icon: Settings2 },
    ],
  },
  service: {
    type: 'service', base: (id) => `/services/${id}`, kind: 'nav.ctx.kind.service', labelPrefix: 'services.tab', list: { to: '/services', label: 'nav.services' },
    sections: [
      { id: 'overview', icon: LayoutDashboard },
      { id: 'deployments', icon: Rocket, capabilities: ['service.deploy'], advanced: true },
      { id: 'logs', icon: ScrollText, capabilities: ['service.logs'], advanced: true },
      { id: 'env', icon: KeyRound, capabilities: ['service.env.read'], advanced: true },
      { id: 'domains', icon: Globe },
      { id: 'php', icon: FileCode2, capabilities: ['php.read'], optIn: true },
      { id: 'database', icon: Database, optIn: true },
      { id: 'files', icon: FolderOpen, capabilities: ['files.read'], access: 'files' },
      { id: 'terminal', icon: SquareTerminal, capabilities: ['terminal.use'], advanced: true, access: 'terminal' },
      { id: 'settings', icon: Settings2 },
    ],
  },
  domain: {
    type: 'domain', base: (id) => `/domains/${id}`, kind: 'nav.ctx.kind.domain', labelPrefix: 'domains.tab', list: { to: '/domains', label: 'nav.domains' },
    sections: [
      { id: 'overview', icon: LayoutDashboard },
      { id: 'dns', icon: Network, capabilities: ['dns.read'], module: 'dns' },
    ],
  },
}

export interface ObjectRef { type: ContextType; id: string }

/** Parent of the object as the view knows it once the entity is loaded. */
export interface ParentRef { type: ContextType; id: string; name?: string }

export interface BackTarget {
  to: string
  /** Parent object: type key + name ("Projekt Shop"); absent when the target is a list. */
  kind?: string
  name?: string
  /** i18n key of the list ("Projekte") when the parent is unknown or not reachable */
  list?: string
}

/** Route → object. Only routes carrying `meta.context` and `params.id` have a context. */
export function contextOfRoute(route: { meta: { context?: string }; params: Record<string, unknown> }): ObjectRef | null {
  const type = route.meta.context as ContextType | undefined
  const id = route.params.id
  if (!type || !(type in CONTEXTS) || typeof id !== 'string') return null
  return { type, id }
}

/** Section of the current route: legacy `?tab=` (explicit links win), else `params.section`, else the first allowed one. */
export function activeSection(
  route: { params: Record<string, unknown>; query: Record<string, unknown> },
  allowed: readonly string[],
): string {
  const raw = route.query.tab ?? route.params.section
  const id = Array.isArray(raw) ? raw[0] : raw
  return typeof id === 'string' && allowed.includes(id) ? id : (allowed[0] ?? '')
}

export interface VisibleCtx { can: (...needed: string[]) => boolean; simple: boolean; access?: AccessSwitches | null; operator?: boolean; offers?: readonly string[] | null; modules?: Readonly<Record<string, boolean>> }

export function visibleSections(type: ContextType, ctx: VisibleCtx): ContextSection[] {
  return CONTEXTS[type].sections.filter((s) => (!s.optIn || !!ctx.offers?.includes(s.id)) && moduleOn(ctx.modules, s.module) && (!s.advanced || !ctx.simple) && (!s.capabilities || ctx.can(...s.capabilities)) && (!s.access || accessAllowed(ctx.access, s.access, ctx.operator)))
}

export function sectionPath(type: ContextType, id: string, section: string): string {
  const base = CONTEXTS[type].base(id)
  return section === CONTEXTS[type].sections[0].id ? base : `${base}/${section}`
}

/** Where "← Zurück zu …" leads: the parent object when known, else the list of the type. */
export function backTarget(type: ContextType, parent: ParentRef | null | undefined, caps: readonly string[]): BackTarget {
  const list = CONTEXTS[type].list
  const fallback: BackTarget = { to: list.to, list: list.label }
  if (!parent?.id) return fallback
  // Customers cannot open the customer page (operator only): back to the list instead.
  if (parent.type === 'customer' && !hasAnyCapability(caps, ['customer.create'])) return fallback
  const p = CONTEXTS[parent.type]
  return { to: p.base(parent.id), kind: p.kind, name: parent.name }
}
