import type { AutomationDefinition, AutomationStep } from '@/api/types'
import { operationOf } from './catalog'
import { Plug, Globe, Bell, Sparkles, UserCheck, GitBranch, Zap, Webhook, Clock, Cable, ArrowLeftRight, Search, Hourglass } from 'lucide-vue-next'

export type StepType = AutomationStep['type']
export const STEP_TYPES: StepType[] = ['api', 'http', 'notify', 'ai', 'approval', 'condition', 'wait', 'integration_action', 'lookup_ref']
export type TriggerType = AutomationDefinition['trigger']['type']

/** One icon per trigger and step type (single source for list, canvas and editor). */
export const TRIGGER_ICONS = { event: Zap, webhook: Webhook, schedule: Clock, integration_route: Cable } as const satisfies Record<TriggerType, unknown>
export const STEP_ICONS = {
  api: Plug, http: Globe, notify: Bell, ai: Sparkles, approval: UserCheck, condition: GitBranch, wait: Hourglass,
  integration_action: ArrowLeftRight, lookup_ref: Search,
} as const satisfies Record<StepType, unknown>

/** Next free step id `s1`, `s2`, ... */
export function nextStepId(steps: AutomationStep[]): string {
  let n = steps.length + 1
  while (steps.some((s) => s.id === `s${n}`)) n++
  return `s${n}`
}

export function newStep(type: StepType, id: string): AutomationStep {
  const base = { id, onError: 'stop' as const }
  switch (type) {
    case 'api': return { ...base, type, config: { operationId: 'restartService', params: { serviceId: '{{trigger.params.serviceId}}' } } }
    case 'http': return { ...base, type, config: { method: 'POST', url: 'https://', timeoutSeconds: 10 } }
    case 'notify': return { ...base, type, config: { channel: 'notification', to: 'owners', severity: 'info', message: '' } }
    case 'ai': return { ...base, type, config: { task: 'diagnose', serviceId: '{{trigger.params.serviceId}}', lines: 200 } }
    case 'approval': return { ...base, type, config: { message: '', timeoutMinutes: 60 } }
    case 'wait': return { ...base, type, config: { seconds: 60 } }
    case 'condition': return { ...base, type, config: { expression: '' } }
    case 'integration_action': return { ...base, type, config: { integrationKey: '', actionKey: '', input: {} } }
    case 'lookup_ref': return { ...base, type, config: { integrationKey: '', externalId: '{{trigger.params.portalCustomerId}}' } }
    default: throw new Error(`unknown step type ${type as string}`)
  }
}

export function newTrigger(type: TriggerType): AutomationDefinition['trigger'] {
  if (type === 'event') return { type, pattern: 'service.health_failed' }
  if (type === 'schedule') return { type, cron: '0 6 * * 1', timezone: 'Europe/Berlin' }
  if (type === 'integration_route') return { type, integrationKey: '', routeKey: '' }
  return { type: 'webhook' }
}

/** A new step from a catalog entry: an `api` step comes with its operation and the usual placeholders filled in. */
export function stepFromCatalog(type: StepType, id: string, operationId?: string): AutomationStep {
  const step = newStep(type, id)
  if (type === 'api' && operationId) {
    const op = operationOf(operationId)
    step.config = { operationId, params: Object.fromEntries((op?.params ?? []).map((p) => [p.name, p.placeholder ? `{{${p.placeholder}}}` : ''])) } as typeof step.config
  }
  return step
}

/** Moves item `from` to index `to` (clamped); returns a new array. */
export function moveItem<T>(list: T[], from: number, to: number): T[] {
  if (to < 0 || to >= list.length || from === to) return list
  const copy = [...list]
  const [x] = copy.splice(from, 1)
  copy.splice(to, 0, x)
  return copy
}

/** Short one-line summary of a trigger for lists (not translated: raw pattern / cron). */
export function triggerSummary(trigger: AutomationDefinition['trigger']): string {
  if (trigger.type === 'event') return trigger.pattern
  if (trigger.type === 'schedule') return `${trigger.cron} (${trigger.timezone})`
  return ''
}
