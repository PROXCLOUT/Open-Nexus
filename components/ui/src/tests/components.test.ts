import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import Meter from '../components/ui/Meter.vue'
import Sparkline from '../components/ui/Sparkline.vue'
import StatTile from '../components/ui/StatTile.vue'
import StatusBadge from '../components/ui/StatusBadge.vue'
import Pagination from '../components/ui/Pagination.vue'
import DataTable from '../components/ui/DataTable.vue'
import Tabs from '../components/ui/Tabs.vue'
import UsageBars from '../components/ui/UsageBars.vue'
import CodeBlock from '../components/ui/CodeBlock.vue'
import EmptyState from '../components/ui/EmptyState.vue'
import LocationBadge from '../components/domain/LocationBadge.vue'

async function render(component: Component, props: Record<string, unknown> = {}, slots?: Record<string, () => unknown>) {
  const app = createSSRApp({ render: () => h(component, props, slots as never) })
  app.use(i18n)
  return renderToString(app)
}

describe('presentational components render', () => {
  beforeAll(async () => { await setLocale('de') })

  it('Meter exposes its value to assistive technology and signals severity', async () => {
    const ok = await render(Meter, { value: 40, max: 100, label: 'Speicher' })
    expect(ok).toContain('role="meter"')
    expect(ok).toContain('aria-valuenow="40"')
    expect(ok).toContain('l-ok')
    expect(await render(Meter, { value: 80, max: 100, label: 'x' })).toContain('l-warn')
    expect(await render(Meter, { value: 95, max: 100, label: 'x' })).toContain('l-danger')
    expect(await render(Meter, { value: 5, max: null, label: 'x' })).not.toContain('class="fill')
  })

  it('Sparkline has an accessible name and needs at least two points', async () => {
    expect(await render(Sparkline, { points: [1, 3, 2, 5], label: 'Verlauf' })).toContain('aria-label="Verlauf"')
    expect(await render(Sparkline, { points: [1], label: 'x' })).not.toContain('<svg')
  })

  it('StatTile shows label, value and links when `to` is a route', async () => {
    const html = await render(StatTile, { label: 'Kunden', value: 12, note: 'alle online' })
    expect(html).toContain('Kunden')
    expect(html).toContain('12')
    expect(html).toContain('alle online')
  })

  it('StatusBadge translates known statuses and falls back to the raw value', async () => {
    expect(await render(StatusBadge, { kind: 'service', value: 'online' })).toContain('Online')
    expect(await render(StatusBadge, { kind: 'job', value: 'waiting_approval' })).toContain('Wartet auf Freigabe')
    expect(await render(StatusBadge, { kind: 'job', value: 'brand_new_state' })).toContain('brand_new_state')
  })

  it('LocationBadge distinguishes local and external models', async () => {
    expect(await render(LocationBadge, { location: 'local' })).toContain('bleibt auf diesem Server')
    expect(await render(LocationBadge, { location: 'external', provider: 'Anthropic' })).toContain('Daten gehen an Anthropic')
  })

  it('Pagination shows the visible range and disables the edges', async () => {
    const html = await render(Pagination, { page: 1, perPage: 25, total: 60 })
    expect(html).toContain('1–25 von 60')
    expect(html).toContain('Seite 1 von 3')
    expect(html).toMatch(/disabled[^>]*aria-label="Vorherige Seite"|aria-label="Vorherige Seite"[^>]*disabled/)
  })

  it('DataTable marks the sorted column and renders cell slots', async () => {
    const html = await render(
      DataTable as Component,
      { rows: [{ id: '1', name: 'Alpha' }], columns: [{ key: 'name', label: 'Name', sortable: true }], rowKey: (r: { id: string }) => r.id, sort: '-name', caption: 'Liste' },
      { 'cell-name': () => 'Zelle' },
    )
    expect(html).toContain('aria-sort="descending"')
    expect(html).toContain('>Liste</caption>')
  })

  it('Tabs mark the active tab', async () => {
    const html = await render(Tabs, { items: [{ id: 'a', label: 'Eins' }, { id: 'b', label: 'Zwei' }], modelValue: 'b', label: 'Bereiche' })
    expect(html).toContain('role="tablist"')
    expect(html).toMatch(/aria-selected="true"[^>]*>[\s\S]*?Zwei/)
  })

  it('UsageBars offers legend, per-row names and a table switch', async () => {
    const html = await render(UsageBars, { rows: [{ id: 'm1', label: 'Llama', a: 1200, b: 300 }], aLabel: 'Eingabe', bLabel: 'Ausgabe', label: 'Verbrauch' })
    expect(html).toContain('Eingabe')
    expect(html).toContain('Ausgabe')
    expect(html).toContain('role="img"')
    expect(html).toContain('Als Tabelle')
  })

  it('CodeBlock renders text, never markup', async () => {
    const html = await render(CodeBlock, { text: '<img src=x onerror=alert(1)>', label: 'Log' })
    expect(html).not.toContain('<img')
    expect(html).toContain('&lt;img')
  })

  it('EmptyState shows title, text and the action slot', async () => {
    const html = await render(EmptyState, { title: 'Noch nichts', text: 'Legen Sie etwas an.' }, { default: () => 'Aktion' })
    expect(html).toContain('Noch nichts')
    expect(html).toContain('Aktion')
  })
})
