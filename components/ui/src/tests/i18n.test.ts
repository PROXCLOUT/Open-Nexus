import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { NAV, GROUP_LABEL } from '../nav'

const SRC = join(__dirname, '..')
const locales = ['de', 'en', 'fr', 'es']
// Message files are flat: { "area.key": "text" } (vue-i18n flatJson), so `x` and `x.simple` can coexist.
const load = (l: string): Record<string, string> => {
  const out: Record<string, string> = JSON.parse(readFileSync(join(SRC, 'i18n', `${l}.json`), 'utf8'))
  // Feature areas: i18n/parts/<area>.<locale>.json, merged into the base file of the language.
  const dir = join(SRC, 'i18n', 'parts')
  try {
    for (const f of readdirSync(dir).filter((x) => x.endsWith(`.${l}.json`)).sort()) {
      const part: Record<string, string> = JSON.parse(readFileSync(join(dir, f), 'utf8'))
      for (const k of Object.keys(part)) if (k in out) throw new Error(`duplicate key ${k} (${f})`)
      Object.assign(out, part)
    }
  } catch (e) { if ((e as NodeJS.ErrnoException).code !== 'ENOENT') throw e }
  return out
}

function walk(dir: string): string[] {
  return readdirSync(dir).flatMap((f) => {
    const p = join(dir, f)
    return statSync(p).isDirectory() ? walk(p) : [p]
  })
}

const vueFiles = walk(SRC).filter((f) => f.endsWith('.vue'))
const keys = new Set(Object.keys(load('de')))
const params = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort()

describe('locale files', () => {
  const source = Object.keys(load('de')).sort()
  for (const l of locales.filter((x) => x !== 'de')) {
    it(`${l}.json has exactly the keys of de.json`, () => {
      expect(Object.keys(load(l)).sort()).toEqual(source)
    })
    it(`${l}.json uses the same {parameters} as de.json`, () => {
      const de = load('de')
      const other = load(l)
      const bad = source.filter((k) => JSON.stringify(params(de[k])) !== JSON.stringify(params(other[k])))
      expect(bad).toEqual([])
    })
  }
  it('en.json has no empty values', () => {
    expect(Object.entries(load('en')).filter(([, v]) => v === '').map(([k]) => k)).toEqual([])
  })
  it('messages contain no characters that vue-i18n treats as syntax', () => {
    const bad: string[] = []
    for (const l of locales) for (const [k, v] of Object.entries(load(l))) if (/[|@]/.test(v)) bad.push(`${l}:${k}`)
    expect(bad).toEqual([])
  })
})

describe('translation keys used in code', () => {
  it('every static t() key exists', () => {
    const missing: string[] = []
    for (const file of [...vueFiles, ...walk(SRC).filter((f) => f.endsWith('.ts') && !f.includes('tests'))]) {
      for (const m of readFileSync(file, 'utf8').matchAll(/\b\$?t\('([a-z_.-]+)'/g)) {
        if (!keys.has(m[1])) missing.push(`${file}: ${m[1]}`)
      }
    }
    expect(missing).toEqual([])
  })

  it('every navigation label and group label exists', () => {
    const labels = [...NAV.map((n) => n.label), ...Object.values(GROUP_LABEL)]
    expect(labels.filter((k) => !keys.has(k))).toEqual([])
  })

  it('every status family value used by StatusBadge has a text', () => {
    const values = ['active', 'online', 'healthy', 'ready', 'succeeded', 'verified', 'passed', 'running', 'queued', 'failed', 'error', 'offline', 'pending', 'suspended', 'stopped', 'waiting_approval', 'rolled_back']
    expect(values.filter((v) => !keys.has(`status.common.${v}`))).toEqual([])
  })

  it('simple-mode variants exist in every language wherever a `.simple` key is declared', () => {
    const simple = [...keys].filter((k) => k.endsWith('.simple'))
    expect(simple.length).toBeGreaterThan(10)
    for (const k of simple) expect(keys.has(k.replace(/\.simple$/, ''))).toBe(true)
  })
})

describe('templates', () => {
  // Heuristic: after removing mustaches, quoted attributes and tags, no letters may remain.
  it('contain no raw sentences outside t()', () => {
    const offenders: string[] = []
    for (const file of vueFiles) {
      const tpl = readFileSync(file, 'utf8').match(/<template>([\s\S]*)<\/template>\s*(?:<style|<script|$)/)?.[1] ?? ''
      const text = tpl
        .replace(/\{\{[\s\S]*?\}\}/g, ' ')
        .replace(/<!--[\s\S]*?-->/g, ' ')
        .replace(/\s(?:placeholder|aria-label|title|alt|label)="([^"]*[A-Za-zÄÖÜäöüß]{2,}[^"]*)"/g, (_, v) => { offenders.push(`${file}: attr "${v}"`); return ' ' })
        .replace(/"[^"]*"/g, '""')
        .replace(/<[^>]*>/g, ' ')
        .replace(/&[a-z#0-9]+;/g, ' ')
      for (const m of text.matchAll(/[A-Za-zÄÖÜäöüß]{2,}/g)) offenders.push(`${file}: text "${m[0]}"`)
    }
    expect(offenders).toEqual([])
  })

  it('never use v-html (logs and AI output are data, not markup)', () => {
    const offenders = vueFiles.filter((f) => /v-html/.test(readFileSync(f, 'utf8')))
    expect(offenders).toEqual([])
  })
})

// Regression: in a scoped <style>, `:global(X) .y` compiles to just `X` (Vue drops the rest), which once sized the
// <html> element to 44 px in simple mode. Global context selectors belong in a non-scoped <style> block.
import { readFileSync as readFileSync2, readdirSync as readdirSync2, statSync as statSync2 } from 'node:fs'
import { join as join2 } from 'node:path'
describe('scoped styles', () => {
  it('never combine :global(...) with a following selector', () => {
    const offenders: string[] = []
    const walk = (dir: string) => {
      for (const n of readdirSync2(dir)) {
        const f = join2(dir, n)
        if (statSync2(f).isDirectory()) walk(f)
        else if (f.endsWith('.vue')) {
          const src = readFileSync2(f, 'utf8')
          for (const m of src.matchAll(/<style[^>]*\bscoped\b[^>]*>([\s\S]*?)<\/style>/g)) {
            if (/:global\([^)]*\)\s*[.#\w[:]/.test(m[1])) offenders.push(f)
          }
        }
      }
    }
    walk(join2(__dirname, '..'))
    expect(offenders).toEqual([])
  })
})
