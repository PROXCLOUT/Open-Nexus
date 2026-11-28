import { readFileSync, readdirSync } from 'node:fs'
import { createRequire } from 'node:module'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { buildChanges, contrastRatio, getPath, setPath } from '../utils/settingsForm'

const SRC = join(__dirname, '..')
const load = (l: string): Record<string, string> => {
  const out: Record<string, string> = JSON.parse(readFileSync(join(SRC, 'i18n', `${l}.json`), 'utf8'))
  const dir = join(SRC, 'i18n', 'parts')
  for (const f of readdirSync(dir).filter((x) => x.endsWith(`.${l}.json`))) Object.assign(out, JSON.parse(readFileSync(join(dir, f), 'utf8')))
  return out
}

type Node = Record<string, unknown>
const yaml = createRequire(import.meta.url)('js-yaml') as { load: (s: string) => Node }
const spec = yaml.load(readFileSync(join(SRC, '../../../contracts/openapi.yaml'), 'utf8'))
const schemas = (spec.components as Node).schemas as Record<string, Node>

function resolve(n: Node): Node {
  if (typeof n.$ref === 'string') return resolve(schemas[n.$ref.split('/').pop() as string])
  if (Array.isArray(n.oneOf)) return resolve((n.oneOf as Node[]).find((x) => x.type !== 'null') as Node)
  return n
}

/** Leaf fields of a settings section as the form shows them (objects recurse; lists, scalars and secrets are leaves). */
function leaves(schema: Node, prefix = ''): { path: string; enum?: string[] }[] {
  const out: { path: string; enum?: string[] }[] = []
  for (const [key, raw] of Object.entries((schema.properties ?? {}) as Record<string, Node>)) {
    const n = resolve(raw)
    if (n.readOnly || raw.readOnly) continue
    const path = prefix + key
    if (n.properties && n.type === 'object' && !raw.writeOnly) out.push(...leaves(n, `${path}.`))
    else out.push({ path, enum: typeof raw.$ref === 'string' && raw.$ref.endsWith('/Locale') ? undefined : (n.enum as string[] | undefined) })
  }
  return out
}

const SECTIONS: Record<string, string> = {
  general: 'SettingsGeneral', customerDefaults: 'SettingsCustomerDefaults', hostingDefaults: 'SettingsHostingDefaults', dns: 'SettingsDns', mail: 'SettingsMail',
  backups: 'SettingsBackups', security: 'SettingsSecurity', notifications: 'SettingsNotifications', updates: 'SettingsUpdates', store: 'SettingsStore', legal: 'SettingsLegal', deletion: 'SettingsDeletion',
}

describe('settings texts (contracts/i18n.md)', () => {
  for (const lang of ['de', 'en']) {
    it(`${lang}: every section and every field has title/hint/help and label/hint/help/example (+ option labels)`, () => {
      const msgs = load(lang)
      const missing: string[] = []
      for (const [id, name] of Object.entries(SECTIONS)) {
        for (const k of ['title', 'hint', 'help']) if (!msgs[`settings.${id}.${k}`]) missing.push(`settings.${id}.${k}`)
        for (const f of leaves(schemas[name])) {
          for (const k of ['label', 'hint', 'help', 'example']) if (!msgs[`settings.${id}.${f.path}.${k}`]) missing.push(`settings.${id}.${f.path}.${k}`)
          for (const o of f.enum ?? []) if (!msgs[`settings.${id}.${f.path}.option.${o}`]) missing.push(`settings.${id}.${f.path}.option.${o}`)
        }
      }
      expect(missing).toEqual([])
    })
  }
})

describe('settings form helpers', () => {
  it('reads and writes dot paths without mutating the source', () => {
    const a = { smtp: { host: 'x' } }
    const b = setPath(a, 'smtp.port', 587)
    expect(getPath(b, 'smtp.port')).toBe(587)
    expect(getPath(a, 'smtp.port')).toBeUndefined()
  })

  it('builds a merge patch of changed fields only and never sends an untouched secret', () => {
    const fields = [{ path: 'smtp.host' }, { path: 'smtp.port' }, { path: 'smtp.password', secret: true }]
    const original = { smtp: { host: 'a', port: 25, passwordSet: true } }
    expect(buildChanges(fields, original, { ...original })).toEqual({})
    expect(buildChanges(fields, original, { smtp: { host: 'a', port: 587, passwordSet: true } })).toEqual({ smtp: { port: 587 } })
    expect(buildChanges(fields, original, { smtp: { host: 'a', port: 25, password: '' } })).toEqual({ smtp: { password: '' } })
  })

  it('computes WCAG contrast of the accent colour against white', () => {
    expect(contrastRatio('#000000', '#ffffff')).toBeCloseTo(21, 0)
    expect(contrastRatio('#2563EB', '#ffffff') ?? 0).toBeGreaterThan(4.5)
    expect(contrastRatio('#ffff00', '#ffffff') ?? 99).toBeLessThan(2)
    expect(contrastRatio('blue', '#ffffff')).toBeNull()
  })
})
