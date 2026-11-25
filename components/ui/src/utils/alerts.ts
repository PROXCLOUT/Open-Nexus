import type { S } from '@/api/types'

type Translate = (key: string, params?: Record<string, unknown>) => string

/** One plain sentence for the condition of an alert rule (metric above/below a value for some time, an event, a monitor). */
export function describeCondition(c: S['AlertCondition'] | undefined, t: Translate): string {
  if (!c) return '–'
  if (c.kind === 'metric') {
    return t('alertops.cond.metric', {
      metric: t(`alertops.metric.${c.metric ?? 'cpu'}`), op: c.operator === 'lt' ? t('alertops.cond.below') : t('alertops.cond.above'), value: c.threshold ?? 0,
      minutes: Math.max(1, Math.round((c.forSeconds ?? 300) / 60)),
    })
  }
  if (c.kind === 'event') return t('alertops.cond.event', { event: c.eventKey ?? '*', count: c.count ?? 1, minutes: Math.max(1, Math.round((c.withinSeconds ?? 300) / 60)) })
  return t('alertops.cond.monitor')
}
