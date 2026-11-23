import type { EdgeKind, Layer, TopoNode, TopoStatus, TopoType } from '@/composables/useTopology'

export const LAYERS: Layer[] = ['server', 'project', 'service', 'domain', 'extern']
export const STATUSES: TopoStatus[] = ['ok', 'warning', 'critical', 'unknown']
export const TYPES: TopoType[] = ['server', 'project', 'service', 'database', 'domain', 'internet', 'backup', 'ai', 'webhook', 'automation']

const circle = (r: number) => `M${-r} 0a${r} ${r} 0 1 0 ${2 * r} 0a${r} ${r} 0 1 0 ${-2 * r} 0Z`
const poly = (pts: [number, number][]) => `M${pts.map(([x, y]) => `${x.toFixed(2)} ${y.toFixed(2)}`).join('L')}Z`
const hex = (r: number) => poly([0, 1, 2, 3, 4, 5].map((i) => [Math.cos((Math.PI / 3) * i + Math.PI / 6) * r, Math.sin((Math.PI / 3) * i + Math.PI / 6) * r]))

export interface Shape { outline: string; inner: string }

/** Distinct silhouettes per type, so the type never depends on color. */
export function shapeOf(type: TopoType, r: number): Shape {
  switch (type) {
    case 'server': return { outline: hex(r), inner: `${hex(r * 0.58)}${circle(r * 0.2)}` }
    case 'project': return { outline: circle(r), inner: `M${-r * 0.45} ${-r * 0.2}H${r * 0.45}M${-r * 0.45} ${r * 0.25}H${r * 0.45}` }
    case 'service': return { outline: circle(r), inner: circle(r * 0.35) }
    case 'database': return { outline: `M${-r} ${-r * 0.8}H${r}V${r * 0.8}H${-r}Z`, inner: `M${-r} ${-r * 0.25}H${r}M${-r} ${r * 0.3}H${r}` }
    case 'domain': return { outline: poly([[0, -r * 1.15], [r * 1.15, 0], [0, r * 1.15], [-r * 1.15, 0]]), inner: `M${-r * 0.5} 0H${r * 0.5}` }
    case 'internet': return { outline: circle(r), inner: `M${-r} 0H${r}M0 ${-r}V${r}${circle(r * 0.55)}` }
    case 'backup': return { outline: poly([[-r, -r * 0.85], [r, -r * 0.85], [r, r * 0.85], [-r, r * 0.85]]), inner: `M0 ${-r * 0.4}V${r * 0.4}M${-r * 0.4} ${r * 0.05}L0 ${r * 0.45}L${r * 0.4} ${r * 0.05}` }
    case 'ai': return { outline: `M0 ${-r * 1.2}Q0 0 ${r * 1.2} 0Q0 0 0 ${r * 1.2}Q0 0 ${-r * 1.2} 0Q0 0 0 ${-r * 1.2}Z`, inner: '' }
    case 'webhook': return { outline: circle(r), inner: `M${-r * 0.4} 0H${r * 0.4}M${r * 0.05} ${-r * 0.35}L${r * 0.4} 0L${r * 0.05} ${r * 0.35}` }
    case 'automation': return { outline: poly([[0, -r * 1.1], [r * 1.05, r * 0.8], [-r * 1.05, r * 0.8]]), inner: '' }
  }
}

/** Small glyph inside the status badge (color is never the only signal). */
export const STATUS_GLYPH: Record<TopoStatus, string> = {
  ok: 'M-2.6 0.2L-0.9 2L2.7 -2.2',
  warning: 'M0 -2.8V0.6M0 2.4V2.5',
  critical: 'M-2.4 -2.4L2.4 2.4M2.4 -2.4L-2.4 2.4',
  unknown: 'M-2.4 0H2.4',
}

export const EDGE_KINDS: EdgeKind[] = ['contains', 'routes_to', 'uses', 'replicates_to', 'sends_to', 'triggers']

type T = (key: string, params?: Record<string, unknown>) => string

export function formatMetric(key: string, v: number | string, t: T): string {
  if (typeof v === 'string') return v
  switch (key) {
    case 'memoryPercent': return `${v} %`
    case 'uptime': return v >= 86400 ? t('world.fmt.days', { n: Math.floor(v / 86400) }) : t('world.fmt.hours', { n: Math.floor(v / 3600) })
    case 'memoryMB': case 'limitMemoryMB': return v >= 1024 ? `${(v / 1024).toFixed(1)} GB` : `${v} MB`
    case 'diskGB': case 'limitDiskGB': return `${v} GB`
    case 'sizeBytes': return v >= 1e9 ? `${(v / 1e9).toFixed(1)} GB` : `${Math.round(v / 1e6)} MB`
    case 'enabled': return v ? t('world.fmt.yes') : t('world.fmt.no')
    default: return String(v)
  }
}

/** Metrics worth a line in tooltips/panels (null and internal limit keys dropped). */
export function metricRows(n: TopoNode, t: T, max = 99): { key: string; label: string; value: string }[] {
  const hidden = new Set(['maxServices', 'limitMemoryMB', 'limitDiskGB', 'url'])
  return Object.entries(n.metrics ?? {})
    .filter(([k, v]) => v !== null && v !== '' && !hidden.has(k))
    .slice(0, max)
    .map(([key, v]) => ({ key, label: t(`world.metric.${key}`), value: formatMetric(key, v as number | string, t) }))
}

/** Ratios for the small meters in the detail panel (value/limit, both known). */
export function meterRows(n: TopoNode, t: T): { key: string; label: string; ratio: number; text: string }[] {
  const m = n.metrics ?? {}
  const out: { key: string; label: string; ratio: number; text: string }[] = []
  const add = (key: string, value: unknown, limit: unknown, text: string) => {
    if (typeof value === 'number' && typeof limit === 'number' && limit > 0) out.push({ key, label: t(`world.metric.${key}`), ratio: Math.min(1, value / limit), text })
  }
  if (typeof m.memoryPercent === 'number') out.push({ key: 'memoryPercent', label: t('world.metric.memoryPercent'), ratio: Math.min(1, m.memoryPercent / 100), text: `${m.memoryPercent} %` })
  add('memoryMB', m.memoryMB, m.limitMemoryMB, `${formatMetric('memoryMB', m.memoryMB as number, t)} / ${formatMetric('memoryMB', m.limitMemoryMB as number, t)}`)
  add('diskGB', m.diskGB, m.limitDiskGB, `${m.diskGB} / ${m.limitDiskGB} GB`)
  add('services', m.services, m.maxServices, `${m.services} / ${m.maxServices}`)
  return out
}
