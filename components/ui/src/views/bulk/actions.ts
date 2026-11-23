import type { BulkResource } from '@/composables/useBulk'

/** Parameter kinds the flow dialog knows how to render. */
export type ParamKind = 'plan' | 'node' | 'tier' | 'role' | 'email' | 'text' | 'json' | 'auto'
export interface ParamDef { id: string; kind: ParamKind; required?: boolean }
export interface ActionDef {
  id: string
  /** Capability of the single action (`x-item-capability`); the server checks it per item, the UI only offers what the user could hold. */
  cap: string
  params: ParamDef[]
  destructive?: boolean
}

/** Binding: contracts/openapi.yaml `x-item-capability` of the four /bulk operations. */
export const BULK_ACTIONS: Record<BulkResource, ActionDef[]> = {
  subscriptions: [
    { id: 'change_plan', cap: 'subscription.limits', params: [{ id: 'planId', kind: 'plan', required: true }] },
    { id: 'suspend', cap: 'subscription.suspend', params: [] },
    { id: 'resume', cap: 'subscription.suspend', params: [] },
    { id: 'set_limit_overrides', cap: 'subscription.limits', params: [{ id: 'overrides', kind: 'json', required: true }] },
    { id: 'move_node', cap: 'project.move', params: [{ id: 'nodeId', kind: 'node', required: true }] },
    { id: 'set_update_policy', cap: 'software.policy.manage', params: [{ id: 'policy', kind: 'auto', required: true }] },
    { id: 'set_security_tier', cap: 'subscription.security.manage', params: [{ id: 'securityTier', kind: 'tier', required: true }] },
    { id: 'add_member', cap: 'subscription.members.manage', params: [{ id: 'email', kind: 'email', required: true }, { id: 'role', kind: 'role', required: true }] },
    { id: 'apply_settings', cap: 'subscription.security.manage', params: [{ id: 'settings', kind: 'json', required: true }] },
    { id: 'delete', cap: 'subscription.delete', params: [], destructive: true },
  ],
  services: [
    { id: 'start', cap: 'service.control', params: [] },
    { id: 'stop', cap: 'service.control', params: [] },
    { id: 'restart', cap: 'service.control', params: [] },
    { id: 'redeploy', cap: 'service.deploy', params: [] },
    { id: 'update_software', cap: 'software.update', params: [{ id: 'toVersion', kind: 'text' }] },
  ],
  domains: [{ id: 'verify', cap: 'domain.manage', params: [] }],
  customers: [
    { id: 'suspend', cap: 'customer.suspend', params: [] },
    { id: 'resume', cap: 'customer.suspend', params: [] },
    { id: 'set_default_plan', cap: 'customer.update', params: [{ id: 'planId', kind: 'plan', required: true }] },
  ],
}

/** Actions the signed-in person could hold at all. Items they lack the capability for become `forbidden` in the plan. */
export function availableActions(resource: BulkResource, can: (...caps: string[]) => boolean): ActionDef[] {
  return BULK_ACTIONS[resource].filter((a) => can(a.cap))
}

export const paramKey = (p: string) => p.replace(/[A-Z]/g, (c) => `_${c.toLowerCase()}`)

/** Builds the request `params` from form values (`auto` is the update policy level; `json` fields are already objects). */
export function buildParams(def: ActionDef, values: Record<string, unknown>): Record<string, unknown> {
  const out: Record<string, unknown> = {}
  for (const p of def.params) {
    const v = values[p.id]
    if (v === undefined || v === '') continue
    out[p.kind === 'auto' ? 'policy' : p.id] = p.kind === 'auto' ? { auto: v } : v
  }
  return out
}

export function paramsComplete(def: ActionDef, values: Record<string, unknown>): boolean {
  return def.params.every((p) => !p.required || (values[p.id] !== undefined && values[p.id] !== ''))
}
