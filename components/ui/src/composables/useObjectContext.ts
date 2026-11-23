import { computed, onBeforeUnmount, ref, watch, watchEffect, type Ref } from 'vue'
import { api, unwrap } from './useApi'
import { useCrumbTitle } from './useCrumbs'
import type { ParentRef } from '@/navContext'

export type DotTone = 'ok' | 'warn' | 'danger'

/** What a detail view tells the sidebar about the loaded object (the sections themselves come from `navContext.ts`). */
export interface ObjectState {
  name: string
  /** Status badge of the header: `project` uses ProjectBadge (`kind` = family), `status` uses StatusBadge (`kind` = family) */
  status?: { badge: 'status' | 'project'; kind: string; value: string }
  parent?: ParentRef
  /** Number per section id (e.g. services: 3) */
  counts?: Record<string, number>
  /** Status dot per section id (e.g. backups: warn) */
  dots?: Record<string, DotTone>
}

const state = ref<ObjectState | null>(null)
const names = new Map<string, string>()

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
  // Parents known by id only: resolve the name asynchronously.
  watch(() => source.value?.parent, async (p) => {
    if (!p || p.name) return
    const name = await parentName(p.type, p.id)
    if (name && state.value?.parent?.id === p.id) state.value = { ...state.value, parent: { ...state.value.parent, name } }
  }, { immediate: true })
  onBeforeUnmount(() => { state.value = null })
}

export function useObjectState() {
  return { object: state }
}
