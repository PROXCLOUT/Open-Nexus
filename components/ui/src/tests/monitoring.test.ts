import { createSSRApp, h } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import MonitoringTable from '../views/monitoring/MonitoringTable.vue'
import { CSV_HEADER, childLevel, filterRows, levelOfPath, sortRows, sparkValues, toCsv, type MonRow } from '../utils/monitoring'

const metric = (current: number | null, extra: Partial<NonNullable<MonRow['metrics']['cpu']>> = {}) => ({ current, avg: current, max: current, limit: null, pct: null, pctOfServer: null, sparkline: [] as Array<number | null>, ...extra })
const row = (label: string, cpu: number | null, over: Partial<MonRow> = {}, mem: number | null = 100): MonRow => ({
  level: 'customer', id: label, label, context: [], pendingDeletion: false, pendingEnvironments: 0, environments: 1, drillable: true,
  metrics: { cpu: cpu === null ? null : metric(cpu, { pctOfServer: cpu / 10 }), memory: metric(mem, { limit: 1000, pct: 10 }), disk: metric(5), net_in: metric(1), net_out: metric(2), requests: null },
  ...over,
})

describe('monitoring helpers', () => {
  it('walks the hierarchy', () => {
    expect(childLevel('customer')).toBe('subscription')
    expect(childLevel('service')).toBeNull()
    expect(levelOfPath([])).toBe('customer')
    expect(levelOfPath([{ level: 'customer', id: 'c', label: 'C' }, { level: 'subscription', id: 's', label: 'S' }])).toBe('project')
  })

  it('sorts by a metric, name or share; rows without a value always come last', () => {
    const rows = [row('b', 10), row('a', 30), row('x', null), row('c', 20)]
    expect(sortRows(rows, 'cpu', 'desc', 'cpu').map((r) => r.label)).toEqual(['a', 'c', 'b', 'x'])
    expect(sortRows(rows, 'cpu', 'asc', 'cpu').map((r) => r.label)).toEqual(['b', 'c', 'a', 'x'])
    expect(sortRows(rows, 'name', 'desc', 'cpu').map((r) => r.label)).toEqual(['x', 'c', 'b', 'a'])
    expect(sortRows(rows, 'share', 'desc', 'cpu').map((r) => r.label)).toEqual(['a', 'c', 'b', 'x'])
    expect(rows.map((r) => r.label)).toEqual(['b', 'a', 'x', 'c']) // the input stays untouched
  })

  it('filters by name and parents, case-insensitive', () => {
    const rows = [row('Web', 1, { context: ['Acme', 'Shop'] }), row('Mail', 1, { context: ['Beta'] })]
    expect(filterRows(rows, 'acme').map((r) => r.label)).toEqual(['Web'])
    expect(filterRows(rows, ' MAIL ').map((r) => r.label)).toEqual(['Mail'])
    expect(filterRows(rows, '')).toHaveLength(2)
    expect(filterRows(rows, 'zzz')).toEqual([])
  })

  it('closes gaps in the sparkline instead of drawing zeros', () => {
    const r = row('a', 1)
    r.metrics.cpu!.sparkline = [null, 5, null, 7]
    expect(sparkValues(r, 'cpu')).toEqual([0, 5, 5, 7])
    expect(sparkValues(r, 'requests')).toEqual([])
  })

  it('exports every row as CSV: raw numbers, deleted rows marked, formulas defused, quotes escaped', () => {
    const csv = toCsv([row('Acme, "Inc"', 12.5, { context: ['Top'] }), row('=SUM(A1)', 1, { pendingDeletion: true })])
    const lines = csv.trim().split('\n')
    expect(lines[0]).toBe(CSV_HEADER.join(','))
    expect(lines[1].startsWith('customer,"Acme, ""Inc""",Top,no,12.5,1.25,')).toBe(true)
    expect(lines[2].startsWith("customer,'=SUM(A1),,yes,1,")).toBe(true)
    expect(lines[1].split(',').length).toBeGreaterThanOrEqual(CSV_HEADER.length)
    expect(lines[1].endsWith(',')).toBe(true) // requests: not measured = empty cell, not 0
    // checkpoint 2: a tab or carriage return in front of the formula sign is skipped by spreadsheets, so it is defused as well
    expect(toCsv([row('\t=HYPERLINK("https://evil.example","x")', 1)]).split('\n')[1].startsWith(`customer,"'\t=HYPERLINK(""https://evil.example"",""x"")",`)).toBe(true)
  })
})

describe('MonitoringTable', () => {
  beforeAll(async () => { await setLocale('de') })
  const render = (rows: MonRow[], props: Record<string, unknown> = {}) =>
    renderToString(createSSRApp({ render: () => h(MonitoringTable, { rows, sortKey: 'cpu', dir: 'desc', focus: 'cpu', caption: 'Test', ...props }) }).use(i18n))

  it('shows value, limit and share of the server; not measured is a dash, never 0', async () => {
    const html = await render([row('Acme', 50, {}, 512 * 1048576)])
    expect(html).toContain('Acme')
    expect(html).toContain('aria-sort="descending"')
    expect(html).toContain('5 %') // pctOfServer of the row
    expect(html).toContain('MB')
    expect(html).toContain('<span class="muted"')
    expect(html).not.toMatch(/Anfragen[^<]*<\/th>[\s\S]*0 \/s/)
  })

  it('offers drill-down only below the service level and marks the environments in deletion', async () => {
    const html = await render([row('Svc', 1, { level: 'service', drillable: false }), row('Cust', 1, { pendingEnvironments: 2 })])
    expect(html.match(/class="drill"/g)).toHaveLength(1)
    expect(html).toContain('2 Umgebung(en) in Löschung, nicht mitgezählt')
  })
})
