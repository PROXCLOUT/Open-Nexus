import { readFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { describe, expect, it } from 'vitest'

/**
 * UX audit 2026-11-29, leftovers: one primary action per card (subscription settings, automations) and an example in every text field
 * (the example is the placeholder, `TextField`). Reads the sources, so a new card or field that breaks the rule fails here.
 */
const view = (path: string) => readFileSync(resolve(__dirname, '../views', path), 'utf8')
const cards = (src: string) => [...src.matchAll(/<Card\b[\s\S]*?<\/Card>/g)].map((m) => m[0])
const count = (src: string, needle: string) => src.split(needle).length - 1

describe('one primary action per card', () => {
  for (const file of ['subscriptions/SubscriptionSettings.vue', 'automations/AutomationsView.vue', 'automations/AutomationView.vue']) {
    it(`${file}: at most one primary and one danger button in a card`, () => {
      const found = cards(view(file))
      expect(found.length).toBeGreaterThan(0)
      for (const card of found) {
        expect(count(card, 'variant="primary"'), card.slice(0, 120)).toBeLessThanOrEqual(1)
        expect(count(card, 'variant="danger"'), card.slice(0, 120)).toBeLessThanOrEqual(1)
      }
    })
  }
  it('deleting a subscription stays the only danger button of its card, "jetzt endgültig löschen" is secondary', () => {
    const danger = cards(view('subscriptions/SubscriptionSettings.vue')).find((c) => c.includes('subscriptions.danger'))!
    expect(count(danger, 'variant="danger"')).toBe(1)
    expect(danger).toMatch(/<Button v-if="can\('system.purge'\)" :icon="Skull"/)
  })
  it('an approval offers approve as the primary and reject as the secondary action', () => {
    const approvals = view('automations/AutomationsView.vue')
    expect(approvals).toMatch(/<Button :icon="X" @click="deciding = \{ a, approve: false \}">/)
    expect(approvals).toMatch(/variant="primary" :icon="Check"/)
  })
})

describe('examples in settings fields', () => {
  const files = ['subscriptions/SubscriptionSettings.vue', 'subscriptions/SubscriptionCreateDialog.vue', 'automations/StepEditor.vue', 'automations/AutomationView.vue', 'automations/AutomationsView.vue']
  // fields whose example comes from the catalog (per operation) or that have no free text (time of day)
  const exempt = [/v-for="b in op\.body"/]
  it('every text field has an example or a placeholder', () => {
    const missing: string[] = []
    for (const file of files) {
      for (const m of view(file).matchAll(/<TextField\b[^>]*?\/>|<TextField\b[^>]*?>/g)) {
        const tag = m[0]
        if (/\bexample=|:example=|:placeholder=|\bplaceholder=/.test(tag) || exempt.some((e) => e.test(tag))) continue
        missing.push(`${file}: ${tag.slice(0, 110)}`)
      }
    }
    expect(missing).toEqual([])
  })
})
