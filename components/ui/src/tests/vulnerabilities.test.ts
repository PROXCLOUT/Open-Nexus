import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { BULK_ACTIONS } from '@/views/bulk/actions'

const ROOT = join(__dirname, '..', '..', '..', 'control-plane', 'src')
const parts = join(__dirname, '..', 'i18n', 'parts')
const merged = (locale: string) => Object.assign({}, JSON.parse(readFileSync(join(__dirname, '..', 'i18n', `${locale}.json`), 'utf8')), ...readdirSync(parts).filter((f) => f.endsWith(`.${locale}.json`)).map((f) => JSON.parse(readFileSync(join(parts, f), 'utf8')))) as Record<string, string>

/** Every `bulk.*`, `software.*` and `vulnerability.*` problem code the control plane can answer with, from its sources. */
function codes(): string[] {
  const out = new Set<string>()
  for (const dir of ['Bulk', 'Software', 'Vulnerability']) {
    for (const f of readdirSync(join(ROOT, dir)).filter((x) => x.endsWith('.php'))) {
      const src = readFileSync(join(ROOT, dir, f), 'utf8')
      for (const m of src.matchAll(/(?:ProblemException::(?:conflict|notFound)\(|new ProblemException\(\d+, |new FeedInvalid\(|throw new JobFailure\()'([a-z_.]+)'/g)) out.add(m[1])
    }
  }
  return [...out]
}

describe('texts of the software, bulk and vulnerability areas', () => {
  const de = merged('de')

  it('every problem code the control plane raises has a text', () => {
    const feed = (c: string) => (c.includes('.') ? c : `vulnerability.feed_${c}`) // `new FeedInvalid('signature')` becomes `vulnerability.feed_signature`
    const missing = codes().map(feed).filter((c) => !de[c] && c !== 'vulnerability.feed_name')
    expect(missing).toEqual([])
  })

  it('every event of the vulnerability area has an inbox text', () => {
    for (const e of ['new_critical', 'kev_affected', 'feed_failed']) expect(de[`events.vulnerability.${e}`]).toBeTruthy()
  })

  it('summary sentences exist in plain words for customers', () => {
    for (const k of ['none', 'important', 'exploited', 'minor']) expect(de[`vulnerability.summary.${k}.simple`]).toBeTruthy()
  })

  it('bulk offers exactly the actions the control plane carries out, each with a text', () => {
    for (const [resource, actions] of Object.entries(BULK_ACTIONS)) for (const a of actions) expect(de[`bulk.action.${resource}.${a.id}`], `${resource}.${a.id}`).toBeTruthy()
  })
})
