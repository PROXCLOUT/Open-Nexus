import type { Component } from 'vue'
import { api, unwrap, query } from '@/composables/useApi'
import type { S } from '@/api/types'
import type { Option } from './SelectField.vue'

export type EntityKind = 'customer' | 'subscription' | 'project' | 'environment'

/** Parent scope that narrows the options and is handed to the create dialog (customer → subscription → project → environment). */
export interface EntityScope { customerId?: string; subscriptionId?: string; projectId?: string }

/** Capability needed to offer "+ Neu" (the API enforces it again). Customers can only be created by operators. */
export const CREATE_CAPABILITY: Record<EntityKind, string> = {
  customer: 'customer.create',
  subscription: 'subscription.create',
  project: 'project.create',
  environment: 'project.manage',
}

/** Reads the id of the created thing from whatever the create dialog emits (`created(id)` or `saved(entity)`). */
export const idOfCreated = (payload: unknown): string => (typeof payload === 'string' ? payload : ((payload as { id?: string } | null)?.id ?? ''))

/** Lazy dialog per kind: dialogs load when first needed. */
export const CREATE_DIALOG: Record<EntityKind, () => Promise<{ default: Component }>> = {
  customer: () => import('@/views/customers/CustomerFormDialog.vue'),
  subscription: () => import('@/views/subscriptions/SubscriptionCreateDialog.vue'),
  project: () => import('@/views/projects/ProjectCreateDialog.vue'),
  environment: () => import('@/components/domain/EnvironmentCreateDialog.vue'),
}

/** Props the create dialog gets from the picker scope. */
export function dialogProps(kind: EntityKind, scope: EntityScope, done?: (payload: unknown) => void): Record<string, unknown> {
  if (kind === 'subscription') return { customerId: scope.customerId }
  if (kind === 'project') return { subscriptionId: scope.subscriptionId }
  // The environment dialog closes itself before its plan runs (the plan dialog is global): it reports the new id through a callback.
  if (kind === 'environment') return { projectId: scope.projectId, onDone: done }
  return {}
}

export interface EntityLoad { options: Option[]; items: unknown[] }

/** Loads the options of one kind (first 100, sorted by name); `filter` narrows the raw items. */
export async function loadEntities(kind: EntityKind, scope: EntityScope, filter?: (item: never) => boolean): Promise<EntityLoad> {
  const keep = <T>(items: T[]): T[] => (filter ? items.filter((i) => filter(i as never)) : items)
  if (kind === 'customer') {
    const items = keep((await unwrap(api.GET('/customers', { params: { query: query({ perPage: 100, sort: 'name' }) } }))).items)
    return { items, options: items.map((x) => ({ value: x.id, label: x.name })) }
  }
  if (kind === 'subscription') {
    const items = keep((await unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100, sort: 'name', ...(scope.customerId ? { customerId: scope.customerId } : {}) }) } }))).items)
    return { items, options: items.map((x) => ({ value: x.id, label: x.customerName && !scope.customerId ? `${x.name} (${x.customerName})` : x.name })) }
  }
  if (kind === 'project') {
    const items = keep((await unwrap(api.GET('/projects', { params: { query: query({ perPage: 100, sort: 'name', ...(scope.subscriptionId ? { subscriptionId: scope.subscriptionId } : {}) }) } }))).items)
    return { items, options: items.map((p: S['Project']) => ({ value: p.id, label: p.subscriptionName && !scope.subscriptionId ? `${p.name} (${p.subscriptionName})` : p.name })) }
  }
  if (!scope.projectId) return { items: [], options: [] }
  const items = keep((await unwrap(api.GET('/projects/{projectId}/environments', { params: { path: { projectId: scope.projectId } } }))).items)
  return { items, options: items.map((e) => ({ value: e.id, label: `${e.name}` })) }
}
