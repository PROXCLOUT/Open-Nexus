import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { HUB, entryAvailable } from '../settings/registry'
import { CATALOG, flowProblems, placeholdersFor, stepProblems } from '../views/automations/catalog'
import { STEP_TYPES, newStep, newTrigger } from '../views/automations/steps'

const SRC = join(__dirname, '..')
const de: Record<string, string> = {}
for (const f of readdirSync(join(SRC, 'i18n', 'parts')).filter((x) => x.endsWith('.de.json'))) Object.assign(de, JSON.parse(readFileSync(join(SRC, 'i18n', 'parts', f), 'utf8')))

describe('integrations in the settings hub', () => {
  it('the tile points at an existing route, so it is no longer "Bald verfügbar"', () => {
    const entry = HUB.find((e) => e.id === 'integrations')!
    expect(entry.route).toBe('system-integrations')
    const routerSource = readFileSync(join(SRC, 'router.ts'), 'utf8')
    expect(routerSource).toContain("named('system-integrations'")
    expect(entryAvailable(entry, { hasRoute: (n: string) => n === 'system-integrations' })).toBe(true)
    expect(entry.capabilities).toContain('integration.read')
  })
  it('the editor is a detail page below the list', () => {
    const routerSource = readFileSync(join(SRC, 'router.ts'), 'utf8')
    expect(routerSource).toMatch(/IntegrationView\.vue'\), detailOf\([^)]*\['integration\.read'\]\), 'system\/integrations\/:id'\)/)
  })
})

describe('automation editor with integrations', () => {
  it('offers both new step types exactly once and the new trigger', () => {
    expect(STEP_TYPES).toContain('integration_action')
    expect(STEP_TYPES).toContain('lookup_ref')
    expect(CATALOG.filter((e) => e.type === 'integration_action')).toHaveLength(1)
    expect(CATALOG.filter((e) => e.type === 'lookup_ref')).toHaveLength(1)
    expect(newTrigger('integration_route')).toEqual({ type: 'integration_route', integrationKey: '', routeKey: '' })
  })
  it('asks for integration and action before saving', () => {
    const step = newStep('integration_action', 's1')
    expect(stepProblems(step)).toEqual(['integration_action'])
    Object.assign(step.config, { integrationKey: 'plane', actionKey: 'create_issue' })
    expect(stepProblems(step)).toEqual([])
    const lookup = newStep('lookup_ref', 's2')
    expect(stepProblems(lookup)).toEqual(['lookup_ref'])
    Object.assign(lookup.config, { integrationKey: 'portal' })
    expect(stepProblems(lookup)).toEqual([])
    expect(flowProblems([step, lookup])).toEqual([])
  })
  it('offers the values of a route trigger and of the new steps as placeholders', () => {
    const lookup = newStep('lookup_ref', 's1')
    const values = placeholdersFor({ type: 'integration_route', integrationKey: 'portal', routeKey: 'contract_signed' }, [lookup], 1)
    expect(values).toContain('trigger.params.deliveryId')
    expect(values).toContain('steps.s1.output.found')
  })
  it('has texts for every new step type and trigger in German', () => {
    for (const type of ['integration_action', 'lookup_ref']) {
      expect(de[`automations.catalog.type.${type}.title`], type).toBeTruthy()
      expect(de[`automations.step.${type}`], type).toBeTruthy()
    }
    expect(de['automations.trigger_integration_route']).toBeTruthy()
  })
})

describe('integration texts', () => {
  it('has a hint for every field of the editor forms (hint, example or help on each input)', () => {
    const dir = join(SRC, 'views', 'integrations')
    const offenders: string[] = []
    for (const f of readdirSync(dir).filter((x) => x.endsWith('.vue'))) {
      const text = readFileSync(join(dir, f), 'utf8')
      for (const m of text.matchAll(/<(TextField|SelectField|JsonField|Switch)\b[^>]*>/g)) {
        if (!/:(hint|help|example)=/.test(m[0])) offenders.push(`${f}: ${m[0].slice(0, 90)}`)
      }
    }
    expect(offenders).toEqual([])
  })
  it('names every error code the server can answer with', () => {
    for (const code of ['integration.url_forbidden', 'integration.hook_signature_invalid', 'integration.hook_timestamp_stale', 'integrationaction.template_invalid', 'serviceaccount.human_approval_required', 'serviceaccount.capability_not_allowed', 'token.max_ttl', 'externalref.exists']) {
      expect(de[code], code).toBeTruthy()
    }
  })
  it('never shows a secret value: no field reads one back', () => {
    const connection = readFileSync(join(SRC, 'views', 'integrations', 'ConnectionPanel.vue'), 'utf8')
    expect(connection).toContain('type="password"')
    expect(connection).not.toMatch(/\bs\.value\b|valueEnc/)
  })
})
