import { computed, onBeforeUnmount, reactive, ref, watch, watchEffect, type Ref } from 'vue'
import { api, unwrap } from './useApi'
import { useCrumbTitle } from './useCrumbs'
import { CONTEXTS, type ParentRef } from '@/navContext'
import type { AccessSwitches } from '@/utils/access'

export type DotTone = 'ok' | 'warn' | 'danger'

/** What a detail view tells the sidebar about the loaded object (the sections themselves come from `navContext.ts`). */
export interface ObjectState {
  name: string
  /** Status badge of the header: `project` uses ProjectBadge (`kind` = family), `status` uses StatusBadge (`kind` = family) */
  status?: { badge: 'status' | 'project'; kind: string; value: string }
  parent?: ParentRef
  /** Number per section id (e.g. services: 3) */
  counts?: Record<string, number>
  /** Section ids that do not apply to this object (e.g. no Deployments for a database): the sidebar leaves them out */
  hidden?: string[]
  /** Opt-in section ids this object offers (`ContextSection.optIn`, e.g. `php` for a PHP website): shown only once the object is loaded and says so */
  offers?: string[]
  /** Status dot per section id (e.g. backups: warn) */
  dots?: Record<string, DotTone>
  /** Subscription the object belongs to: its access switches (`ssh`, `files`, `terminal`, `cron`) hide sections of the sidebar */
  subscriptionId?: string
  /** Ancestors, outermost first (Abonnement > Projekt > Umgebung): the breadcrumbs name them all, so the structure is the same everywhere */
  trail?: TrailRef[]
  /** i18n key of the section page (Dateien, Cron-Jobs, ...): last breadcrumb, the object name before it links back to the object */
  crumbSection?: string
}

export interface TrailRef { type: 'subscription' | 'project' | 'environment' | 'service'; id: string }

const state = ref<ObjectState | null>(null)
const names = new Map<string, string>()
const accessState = ref<{ subscriptionId: string; flags: AccessSwitches } | null>(null)
const accessCache = new Map<string, { at: number; flags: AccessSwitches }>()
const trailNames = reactive<Record<string, string>>({})

async function fetchName(ref: TrailRef): Promise<string | undefined> {
  const key = `${ref.type}:${ref.id}`
  if (trailNames[key]) return trailNames[key]
  try {
    const name = ref.type === 'subscription' ? (await unwrap(api.GET('/subscriptions/{subscriptionId}', { params: { path: { subscriptionId: ref.id } } }))).name
      : ref.type === 'project' ? (await unwrap(api.GET('/projects/{projectId}', { params: { path: { projectId: ref.id } } }))).name
        : ref.type === 'environment' ? (await unwrap(api.GET('/environments/{environmentId}', { params: { path: { environmentId: ref.id } } }))).name
          : (await unwrap(api.GET('/services/{serviceId}', { params: { path: { serviceId: ref.id } } }))).name
    trailNames[key] = name
    return name
  } catch { return undefined }
}

/** Access switches of a subscription, cached for a minute (the sidebar asks on every navigation). */
async function loadAccess(subscriptionId: string): Promise<AccessSwitches | null> {
  const hit = accessCache.get(subscriptionId)
  if (hit && Date.now() - hit.at < 60_000) return hit.flags
  try {
    const flags = (await unwrap(api.GET('/subscriptions/{subscriptionId}', { params: { path: { subscriptionId } } }))).access ?? {}
    accessCache.set(subscriptionId, { at: Date.now(), flags })
    return flags
  } catch { return null }
}

/** A changed switch is visible at once (settings page): forget what was cached. */
export function forgetAccess(subscriptionId: string) {
  accessCache.delete(subscriptionId)
  if (accessState.value?.subscriptionId === subscriptionId) accessState.value = null
}

/** Name of a parent object, fetched once (the child entities only carry the parent id). */
async function parentName(type: ParentRef['type'], id: string): Promise<string | undefined> {
  const key = `${type}:${id}`
  const hit = names.get(key)
  if (hit) return hit
  try {
    const name = type === 'project' ? (await unwrap(api.GET('/projects/{projectId}', { params: { path: { projectId: id } } }))).name
      : type === 'subscription' ? (await unwrap(api.GET('/subscriptions/{subscriptionId}', { params: { path: { subscriptionId: id } } }))).name
        : type === 'customer' ? (await unwrap(api.GET('/customers/{customerId}', { params: { path: { customerId: id } } }))).name
          : undefined
    if (name) names.set(key, name)
    return name
  } catch { return undefined }
}

/**
 * Detail views publish their object here: name (also the last breadcrumb), status, parent and per-section counts.
 * The sidebar and the mobile top bar read it. Cleared when the view goes away, so lists never show a stale object.
 */
export function useObjectContext(source: Ref<ObjectState | null | undefined>) {
  useCrumbTitle(computed(() => source.value?.name))
  watchEffect(() => { state.value = source.value ? { ...source.value } : null })
  watch(() => source.value?.subscriptionId, async (id) => {
    if (!id) { accessState.value = null; return }
    const flags = await loadAccess(id)
    if (flags && source.value?.subscriptionId === id) accessState.value = { subscriptionId: id, flags }
  }, { immediate: true })
  watch(() => source.value?.trail, (trail) => { trail?.forEach((r) => { void fetchName(r) }) }, { immediate: true })
  // Parents known by id only: resolve the name asynchronously.
  watch(() => source.value?.parent, async (p) => {
    if (!p || p.name) return
    const name = await parentName(p.type, p.id)
    if (name && state.value?.parent?.id === p.id) state.value = { ...state.value, parent: { ...state.value.parent, name } }
  }, { immediate: true })
  onBeforeUnmount(() => { state.value = null; accessState.value = null })
}

export function useObjectState() {
  return { object: state, access: computed(() => accessState.value?.flags ?? null) }
}

export interface TrailCrumb { label: string; to?: string; raw?: boolean }

/**
 * Breadcrumb chain of the current object: ancestors by name (each links to its page), then the object, then the section page.
 * Empty while the object publishes no trail (list pages, old views): the shell then keeps the route-based crumbs.
 */
export function useTrailCrumbs(t: (key: string) => string) {
  return computed<TrailCrumb[]>(() => {
    const o = state.value
    if (!o?.trail) return []
    const list: TrailCrumb[] = o.trail.map((r) => ({ label: trailNames[`${r.type}:${r.id}`] ?? '…', to: CONTEXTS[r.type].base(r.id), raw: true }))
    list.unshift({ label: t('nav.subscriptions'), to: '/subscriptions' })
    return list
  })
}
