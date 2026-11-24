import { RotateCw, Play, Square, Rocket, Undo2, DatabaseBackup, Timer } from 'lucide-vue-next'
import type { AutomationDefinition, AutomationStep } from '@/api/types'

/**
 * The catalog of what an automation may do (ADR-0008): the typed actions of the `api` step and the other step types in plain language.
 * It mirrors the fixed catalog of the control plane (`App\Automation\Catalog`); the server checks again when saving and at every run.
 */
export type StepType = AutomationStep['type']

export interface ApiOperation {
  id: string
  icon: unknown
  /** Path parameters the operation needs: `service` and `environment` are picked from the owner's resources or filled with a placeholder */
  params: { name: string; kind: 'service' | 'environment' | 'text'; placeholder?: string }[]
  /** Optional body fields */
  body: { name: string; required?: boolean }[]
  /** The operation answers with a plan: it needs an approved approval step before it */
  needsApproval?: boolean
}

export const API_OPERATIONS: ApiOperation[] = [
  { id: 'restartService', icon: RotateCw, params: [{ name: 'serviceId', kind: 'service', placeholder: 'trigger.params.serviceId' }], body: [] },
  { id: 'startService', icon: Play, params: [{ name: 'serviceId', kind: 'service', placeholder: 'trigger.params.serviceId' }], body: [] },
  { id: 'stopService', icon: Square, params: [{ name: 'serviceId', kind: 'service', placeholder: 'trigger.params.serviceId' }], body: [] },
  { id: 'createDeployment', icon: Rocket, params: [{ name: 'serviceId', kind: 'service', placeholder: 'trigger.params.serviceId' }], body: [{ name: 'ref' }] },
  { id: 'rollbackService', icon: Undo2, params: [{ name: 'serviceId', kind: 'service', placeholder: 'trigger.params.serviceId' }], body: [{ name: 'deploymentId', required: true }], needsApproval: true },
  { id: 'createBackup', icon: DatabaseBackup, params: [{ name: 'environmentId', kind: 'environment' }], body: [{ name: 'label' }] },
  { id: 'runCronJob', icon: Timer, params: [{ name: 'environmentId', kind: 'environment' }, { name: 'cronJobId', kind: 'text' }], body: [] },
]
export const operationOf = (id: unknown): ApiOperation | undefined => API_OPERATIONS.find((o) => o.id === id)

/** Entries of the catalog picker: every API action on its own, then the other step types, in three groups. */
export type CatalogGroup = 'act' | 'inform' | 'flow'
export interface CatalogEntry { key: string; group: CatalogGroup; type: StepType; operationId?: string }
export const CATALOG: CatalogEntry[] = [
  ...API_OPERATIONS.map((o): CatalogEntry => ({ key: `op.${o.id}`, group: 'act', type: 'api', operationId: o.id })),
  { key: 'type.http', group: 'act', type: 'http' },
  { key: 'type.integration_action', group: 'act', type: 'integration_action' },
  { key: 'type.lookup_ref', group: 'flow', type: 'lookup_ref' },
  { key: 'type.ai', group: 'act', type: 'ai' },
  { key: 'type.notify', group: 'inform', type: 'notify' },
  { key: 'type.approval', group: 'flow', type: 'approval' },
  { key: 'type.condition', group: 'flow', type: 'condition' },
  { key: 'type.wait', group: 'flow', type: 'wait' },
]
export const CATALOG_GROUPS: CatalogGroup[] = ['act', 'inform', 'flow']

/** Values a step can use from the trigger and from earlier steps, as `{{ … }}` placeholders (for the "insert value" help). */
export function placeholdersFor(trigger: AutomationDefinition['trigger'], steps: AutomationStep[], index: number): string[] {
  const out = ['trigger.eventKey', 'trigger.params.service', 'trigger.params.serviceId', 'trigger.params.subscription']
  if (trigger.type === 'webhook') out.splice(0, out.length, 'trigger.params.body.field', 'trigger.params.headers.content-type')
  if (trigger.type === 'schedule') out.splice(0, out.length, 'trigger.params.scheduledAt')
  if (trigger.type === 'integration_route') out.splice(0, out.length, 'trigger.eventKey', 'trigger.params.deliveryId', 'trigger.params.customerId', 'trigger.params.subscriptionId')
  for (const s of steps.slice(0, Math.max(0, index))) {
    if (s.type === 'ai') out.push(`steps.${s.id}.output.${(s.config as { task?: string }).task === 'summarize' ? 'summary' : 'answer'}`)
    else if (s.type === 'http') out.push(`steps.${s.id}.output.body`, `steps.${s.id}.output.status`)
    else if (s.type === 'api') out.push(`steps.${s.id}.output.id`)
    else if (s.type === 'condition') out.push(`steps.${s.id}.output.result`)
    else if (s.type === 'integration_action') out.push(`steps.${s.id}.output.httpStatus`)
    else if (s.type === 'lookup_ref') out.push(`steps.${s.id}.output.found`, `steps.${s.id}.output.resourceId`, `steps.${s.id}.output.customerId`, `steps.${s.id}.output.subscriptionId`)
  }
  return out
}

/** What is still missing in a step (the server checks the same when saving): one i18n key suffix per problem. */
export function stepProblems(step: AutomationStep, laterIds: string[] = []): string[] {
  const c = step.config as Record<string, unknown>
  const empty = (v: unknown) => typeof v !== 'string' || v.trim() === ''
  const out: string[] = []
  switch (step.type) {
    case 'api': {
      const op = operationOf(c.operationId)
      if (!op) { out.push('operation'); break }
      const params = (c.params ?? {}) as Record<string, unknown>
      for (const p of op.params) if (empty(params[p.name])) out.push(`param.${p.name}`)
      const body = (c.body ?? {}) as Record<string, unknown>
      for (const b of op.body) if (b.required && empty(body[b.name])) out.push(`body.${b.name}`)
      break
    }
    case 'http': if (empty(c.url) || !String(c.url).startsWith('https://') || String(c.url).trim() === 'https://') out.push('url_https'); break
    case 'notify': if (empty(c.message)) out.push('message'); break
    case 'ai': if (c.task === 'diagnose' ? empty(c.serviceId) : empty(c.input)) out.push(c.task === 'diagnose' ? 'service' : 'input'); break
    case 'approval': if (empty(c.message)) out.push('message'); break
    case 'condition':
      if (empty(c.expression)) out.push('expression')
      for (const b of ['then', 'else'] as const) if (typeof c[b] === 'string' && c[b] !== 'end' && !laterIds.includes(c[b] as string)) out.push(`branch.${b}`)
      break
    case 'integration_action': if (empty(c.integrationKey) || empty(c.actionKey)) out.push('integration_action'); break
    case 'lookup_ref': if (empty(c.integrationKey) || empty(c.externalId)) out.push('lookup_ref'); break
    case 'wait': {
      const s = Number(c.seconds)
      if (!Number.isInteger(s) || s < 10 || s > 86400) out.push('seconds')
      break
    }
  }
  return out
}

/** Problems of the whole flow: a step that needs approval (a plan) without an approval before it, and per-step gaps. */
export function flowProblems(steps: AutomationStep[]): { stepId: string; problem: string }[] {
  const out: { stepId: string; problem: string }[] = []
  steps.forEach((s, i) => {
    const later = steps.slice(i + 1).map((x) => x.id)
    for (const p of stepProblems(s, later)) out.push({ stepId: s.id, problem: p })
    if (s.type === 'api' && operationOf((s.config as { operationId?: string }).operationId)?.needsApproval) {
      const before = steps.slice(0, i).reverse().find((x) => x.type === 'approval')
      if (!before) out.push({ stepId: s.id, problem: 'needs_approval' })
    }
  })
  return out
}
