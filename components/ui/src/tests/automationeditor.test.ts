import { describe, expect, it } from 'vitest'
import { API_OPERATIONS, CATALOG, flowProblems, operationOf, placeholdersFor, stepProblems } from '../views/automations/catalog'
import { buildGraph } from '../views/automations/graph'
import { STEP_TYPES, moveItem, newStep, nextStepId, stepFromCatalog } from '../views/automations/steps'

describe('automation catalog', () => {
  it('offers every step type and every API action exactly once, nothing else', () => {
    const types = new Set(CATALOG.map((e) => e.type))
    expect([...types].sort()).toEqual([...STEP_TYPES].sort())
    expect(CATALOG.filter((e) => e.type === 'api').map((e) => e.operationId).sort()).toEqual(API_OPERATIONS.map((o) => o.id).sort())
    expect(new Set(CATALOG.map((e) => e.key)).size).toBe(CATALOG.length)
  })

  it('has no step for free code', () => {
    expect(STEP_TYPES).not.toContain('code')
    expect(STEP_TYPES).not.toContain('script')
  })

  it('creates an API step with its operation and the usual placeholders', () => {
    const step = stepFromCatalog('api', 's1', 'restartService')
    expect(step.config).toEqual({ operationId: 'restartService', params: { serviceId: '{{trigger.params.serviceId}}' } })
    const backup = stepFromCatalog('api', 's2', 'createBackup')
    expect(backup.config).toEqual({ operationId: 'createBackup', params: { environmentId: '' } })
  })

  it('knows which operations need an approval first', () => {
    expect(operationOf('rollbackService')?.needsApproval).toBe(true)
    expect(operationOf('restartService')?.needsApproval).toBeFalsy()
    expect(operationOf('deleteService')).toBeUndefined()
  })
})

describe('step validation in the editor', () => {
  it('reports what is missing, like the server does', () => {
    expect(stepProblems(newStep('notify', 's1'))).toEqual(['message'])
    expect(stepProblems(newStep('http', 's1'))).toEqual(['url_https'])
    expect(stepProblems(newStep('condition', 's1'))).toEqual(['expression'])
    expect(stepProblems(newStep('approval', 's1'))).toEqual(['message'])
    expect(stepProblems(stepFromCatalog('api', 's1', 'createBackup'))).toEqual(['param.environmentId'])
    expect(stepProblems(stepFromCatalog('api', 's1', 'restartService'))).toEqual([])
  })

  it('only accepts https and a wait of 10 s to 24 h', () => {
    const http = newStep('http', 's1')
    ;(http.config as { url: string }).url = 'http://example.com'
    expect(stepProblems(http)).toEqual(['url_https'])
    ;(http.config as { url: string }).url = 'https://example.com/hook'
    expect(stepProblems(http)).toEqual([])
    const wait = newStep('wait', 's2')
    expect(stepProblems(wait)).toEqual([])
    ;(wait.config as { seconds: number }).seconds = 5
    expect(stepProblems(wait)).toEqual(['seconds'])
    ;(wait.config as { seconds: number }).seconds = 90000
    expect(stepProblems(wait)).toEqual(['seconds'])
  })

  it('lets a condition jump only to a later step or to the end', () => {
    const cond = newStep('condition', 's1')
    Object.assign(cond.config, { expression: 'trigger.params.a == 1', then: 's3', else: 'end' })
    expect(stepProblems(cond, ['s2', 's3'])).toEqual([])
    expect(stepProblems(cond, ['s2'])).toEqual(['branch.then'])
  })

  it('asks for an approval step before an operation that answers with a plan', () => {
    const rollback = stepFromCatalog('api', 's2', 'rollbackService')
    Object.assign(rollback.config, { body: { deploymentId: '01J8' }, params: { serviceId: 'x' } })
    expect(flowProblems([rollback])).toEqual([{ stepId: 's2', problem: 'needs_approval' }])
    const approval = Object.assign(newStep('approval', 's1'), {})
    ;(approval.config as { message: string }).message = 'Wirklich?'
    expect(flowProblems([approval, rollback])).toEqual([])
    expect(flowProblems([rollback, approval])).toEqual([{ stepId: 's2', problem: 'needs_approval' }])
  })
})

describe('placeholders offered to a step', () => {
  it('follow the trigger and only the steps before', () => {
    const ai = newStep('ai', 'diagnose')
    const http = newStep('http', 'call')
    const notify = newStep('notify', 'tell')
    const steps = [ai, http, notify]
    expect(placeholdersFor({ type: 'event', pattern: 'service.*' }, steps, 0)).not.toContain('steps.diagnose.output.answer')
    const forNotify = placeholdersFor({ type: 'event', pattern: 'service.*' }, steps, 2)
    expect(forNotify).toContain('steps.diagnose.output.answer')
    expect(forNotify).toContain('steps.call.output.status')
    expect(forNotify).toContain('trigger.params.serviceId')
    expect(placeholdersFor({ type: 'webhook' }, steps, 0)).toEqual(['trigger.params.body.field', 'trigger.params.headers.content-type'])
    expect(placeholdersFor({ type: 'schedule', cron: '0 3 * * *', timezone: 'UTC' }, steps, 0)).toEqual(['trigger.params.scheduledAt'])
  })
})

describe('building and editing the flow', () => {
  it('numbers new steps without clashes and reorders them', () => {
    const steps = [newStep('notify', 's1'), newStep('wait', 's3')]
    expect(nextStepId(steps)).toBe('s4')
    expect(moveItem(steps, 0, 1).map((s) => s.id)).toEqual(['s3', 's1'])
    expect(moveItem(steps, 0, 5)).toBe(steps)
  })

  it('draws a wait step like any other node in the flow', () => {
    const g = buildGraph({ steps: [newStep('notify', 's1'), newStep('wait', 's2'), newStep('api', 's3')] })
    expect(g.nodes.map((n) => n.kind)).toEqual(['trigger', 'notify', 'wait', 'api'])
    expect(g.edges.map((e) => `${e.from}>${e.to}`)).toEqual(['trigger>s1', 's1>s2', 's2>s3'])
  })
})
