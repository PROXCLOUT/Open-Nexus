import { describe, expect, it } from 'vitest'
import { buildGraph } from '../views/automations/graph'
import { newStep } from '../views/automations/steps'

describe('automation graph layout', () => {
  it('lays a linear flow out top to bottom in one lane', () => {
    const g = buildGraph({ steps: [newStep('notify', 's1'), newStep('api', 's2')] })
    expect(g.nodes.map((n) => n.id)).toEqual(['trigger', 's1', 's2'])
    expect(g.nodes.map((n) => n.depth)).toEqual([0, 1, 2])
    expect(new Set(g.nodes.map((n) => n.x)).size).toBe(1)
    expect(g.edges.map((e) => `${e.from}>${e.to}`)).toEqual(['trigger>s1', 's1>s2'])
  })

  it('branches a condition into yes and no lanes', () => {
    const cond = newStep('condition', 's1')
    ;(cond.config as { then?: string; else?: string }).then = 's2'
    ;(cond.config as { then?: string; else?: string }).else = 's3'
    const g = buildGraph({ steps: [cond, newStep('notify', 's2'), newStep('notify', 's3')] })
    expect(g.edges.filter((e) => e.from === 's1').map((e) => `${e.branch}:${e.to}`)).toEqual(['yes:s2', 'no:s3'])
    const x = (id: string) => g.nodes.find((n) => n.id === id)!.x
    expect(x('s3')).toBeGreaterThan(x('s2'))
  })

  it('offers insertion only on linear edges', () => {
    const g = buildGraph({ steps: [newStep('notify', 's1'), newStep('condition', 's2'), newStep('api', 's3')] })
    expect(g.edges.filter((e) => e.insertAfter !== undefined).length).toBe(2)
    expect(g.edges.filter((e) => e.branch).every((e) => e.insertAfter === undefined)).toBe(true)
  })
})
