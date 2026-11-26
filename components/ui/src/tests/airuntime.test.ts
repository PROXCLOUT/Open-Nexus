import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { HUB } from '@/settings/registry'
import deSettings from '@/i18n/parts/settings.de.json'
import enSettings from '@/i18n/parts/settings.en.json'
import frSettings from '@/i18n/parts/settings.fr.json'
import esSettings from '@/i18n/parts/settings.es.json'
import deHub from '@/i18n/parts/settingshub.de.json'
import enHub from '@/i18n/parts/settingshub.en.json'
import frHub from '@/i18n/parts/settingshub.fr.json'
import esHub from '@/i18n/parts/settingshub.es.json'
import deCore from '@/i18n/parts/core.de.json'
import enCore from '@/i18n/parts/core.en.json'
import frCore from '@/i18n/parts/core.fr.json'
import esCore from '@/i18n/parts/core.es.json'

type Dict = Record<string, string>
const settings: Record<string, Dict> = { de: deSettings, en: enSettings, fr: frSettings, es: esSettings }
const hub: Record<string, Dict> = { de: deHub, en: enHub, fr: frHub, es: esHub }
const core: Record<string, Dict> = { de: deCore, en: enCore, fr: frCore, es: esCore }

const card = readFileSync(join(__dirname, '../views/settings/AiRuntimeCard.vue'), 'utf8')

describe('local AI settings and card (ADR-0026)', () => {
  it('has hint, help and example for every setting in all four languages', () => {
    for (const [lang, d] of Object.entries(settings)) {
      for (const f of ['enabled', 'memoryMB', 'diskGB', 'cpu', 'keepAlive']) {
        for (const part of ['label', 'hint', 'help', 'example']) {
          expect(d[`settings.ai.${f}.${part}`], `${lang} ${f}.${part}`).toBeTruthy()
        }
      }
      expect(d['settings.ai.title'], lang).toBeTruthy()
    }
  })

  it('every text the card uses exists in all languages and the languages are not copies of each other', () => {
    const used = [...card.matchAll(/t\('(settings\.ai\.runtime\.[a-z_.]+)'/g)].map((m) => m[1])
    expect(used.length).toBeGreaterThan(10)
    for (const [lang, d] of Object.entries(settings)) {
      for (const key of used) expect(d[key], `${lang} ${key}`).toBeTruthy()
      for (const s of ['absent', 'installing', 'ready', 'stopped', 'error', 'stopping']) expect(d[`settings.ai.runtime.status.${s}`], `${lang} ${s}`).toBeTruthy()
      for (const c of ['ai_checksum_mismatch', 'ai_provision_failed', 'ai_version_unknown', 'ai_runtime_nexusd_failed', 'ai_model_pull_failed', 'op_not_implemented']) {
        expect(d[`settings.ai.runtime.err.${c}`], `${lang} ${c}`).toBeTruthy()
      }
    }
    expect(settings.fr['settings.ai.runtime.help']).not.toBe(settings.en['settings.ai.runtime.help'])
    expect(settings.es['settings.ai.cpu.hint']).not.toBe(settings.en['settings.ai.cpu.hint'])
  })

  it('does not promise the host: no loopback address, the cell is named', () => {
    for (const d of Object.values(settings)) {
      expect(d['settings.ai.runtime.intro']).not.toContain('127.0.0.1')
      expect(d['settings.ai.runtime.intro']).toContain('p-ai')
    }
  })

  it('has its own hub entry next to the existing AI entry (ids are unique)', () => {
    const ids = HUB.map((e) => e.id)
    expect(new Set(ids).size).toBe(ids.length)
    expect(ids).toContain('ai')
    expect(ids).toContain('ai-local')
    for (const d of Object.values(hub)) {
      expect(d['hub.entry.ai-local.title']).toBeTruthy()
      expect(d['hub.entry.ai-local.desc']).toBeTruthy()
      expect(d['hub.entry.ai.title']).toBeTruthy()
      expect(d['hub.status.ai_on']).toBeTruthy()
    }
  })

  it('has the plan steps of removing the runtime', () => {
    for (const d of Object.values(core)) {
      expect(d['plan.stop_ai_runtime']).toBeTruthy()
      expect(d['plan.delete_ai_models']).toBeTruthy()
      expect(d['plan.free_ai_memory']).toBeUndefined()
    }
  })
})
