import { readFileSync, readdirSync, statSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'

const SRC = join(__dirname, '..')
const locales = ['de', 'en', 'fr', 'es']
const load = (l: string) => JSON.parse(readFileSync(join(SRC, 'i18n', `${l}.json`), 'utf8'))

function flatten(obj: Record<string, unknown>, prefix = ''): string[] {
  return Object.entries(obj).flatMap(([k, v]) =>
    typeof v === 'object' && v !== null ? flatten(v as Record<string, unknown>, `${prefix}${k}.`) : [`${prefix}${k}`])
}

function walk(dir: string): string[] {
  return readdirSync(dir).flatMap((f) => {
    const p = join(dir, f)
    return statSync(p).isDirectory() ? walk(p) : [p]
  })
}

const vueFiles = walk(SRC).filter((f) => f.endsWith('.vue'))
const keys = new Set(flatten(load('de')))

describe('locale files', () => {
  const source = flatten(load('de')).sort()
  for (const l of locales.filter((x) => x !== 'de')) {
    it(`${l}.json has exactly the keys of de.json`, () => {
      expect(flatten(load(l)).sort()).toEqual(source)
    })
  }
  it('en.json has no empty values', () => {
    expect(flatten(load('en')).filter((k) => k.split('.').reduce((o, p) => o[p], load('en')) === '')).toEqual([])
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
})
