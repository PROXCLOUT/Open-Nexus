import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import DiagnosisCard from '../components/domain/DiagnosisCard.vue'
import PlanImpact from '../components/domain/PlanImpact.vue'
import { diagnosisCause } from '../utils/diagnosis'
import { fromGraph, INTERNET_ID } from '../composables/useTopology'
import { useAuth } from '../composables/useAuth'
import type { S, Me } from '../api/types'

const render = (component: object, props: Record<string, unknown>) => {
  const app = createSSRApp({ render: () => h(component as never, props) })
  app.use(i18n)
  return renderToString(app)
}

const diagnosis = {
  state: 'deployment.restart_loop', causeKey: 'error_state.deployment.restart_loop.cause', params: { restarts: 5 },
  evidence: [{ source: 'service:logs', time: null, text: 'Error: connect ECONNREFUSED db:5432' }],
  nextStep: { actionId: 'service.rollback', key: 'error_state.deployment.restart_loop.next', call: { operationId: 'rollbackService', method: 'POST', path: '/services/x/rollback' } },
} as S['ErrorDiagnosis']

describe('N13 diagnosis', () => {
  beforeAll(async () => { await setLocale('de') })
  it('shows cause, evidence and a button for the next step', async () => {
    useAuth().me.value = { id: 'u', email: 'a@b.c', name: 'A', locale: 'de', memberships: [], capabilities: ['system.read'] } as Me
    const html = await render(DiagnosisCard, { diagnosis })
    expect(html).toContain('5 Neustarts')
    expect(html).toContain('ECONNREFUSED')
    expect(html).toContain('Jetzt beheben')
  })
  it('uses the plain-language variant for customers and unknown states fall back', () => {
    expect(diagnosisCause(diagnosis, true)).toContain('Ihrer Seite')
    expect(diagnosisCause({ ...diagnosis, causeKey: 'error_state.nope.cause' }, false)).toBe(i18n.global.t('error_state.unknown.cause'))
  })
})

describe('N2 impact', () => {
  it('renders lost and kept columns with real counts and "not measurable" for null', async () => {
    await setLocale('de')
    const html = await render(PlanImpact, { impact: { since: '2026-11-01T10:00:00Z', changedFiles: 12, newFiles: null, removedFiles: 0, newDatabaseRows: 40, preRestoreBackup: true } })
    expect(html).toContain('Das geht verloren')
    expect(html).toContain('Das bleibt')
    expect(html).toContain('Geänderte Dateien: 12')
    expect(html).toContain('nicht messbar')
  })
})

describe('GET /system/topology mapping', () => {
  const graph = {
    generatedAt: '2026-11-23T00:00:00Z',
    nodes: [
      { id: 'srv', type: 'server', label: 'atlas', status: 'ok', parentId: null, link: '/system/nodes' },
      { id: 'cust', type: 'customer', label: 'Nord', status: 'ok', parentId: null, link: '/customers/c' },
      { id: 'prj', type: 'project', label: 'Shop', status: 'warning', parentId: 'cust', link: '/projects/p' },
      { id: 'env', type: 'environment', label: 'production', status: 'ok', parentId: 'prj', link: '/environments/e' },
      { id: 'svc', type: 'service', label: 'web', status: 'ok', parentId: 'env', link: '/services/s', metrics: { memory: 40 } },
    ],
    edges: [{ id: 'e1', from: 'srv', to: 'prj', kind: 'contains', status: 'ok' }, { id: 'e2', from: 'svc', to: 'env', kind: 'uses', status: 'ok' }],
  } as S['TopologyGraph']
  it('drops customers/environments, re-parents to the nearest drawn ancestor and routes the internet to servers', () => {
    const t = fromGraph(graph)
    expect(t.nodes.map((n) => n.id).sort()).toEqual([INTERNET_ID, 'prj', 'srv', 'svc'].sort())
    expect(t.nodes.find((n) => n.id === 'svc')?.parentId).toBe('prj')
    expect(t.nodes.find((n) => n.id === 'svc')?.metrics).toEqual({ memoryPercent: 40 })
    expect(t.edges.some((e) => e.kind === 'routes_to' && e.to === 'srv')).toBe(true)
    expect(t.edges.some((e) => e.from === 'svc' && e.to === 'env')).toBe(false)
  })
})
