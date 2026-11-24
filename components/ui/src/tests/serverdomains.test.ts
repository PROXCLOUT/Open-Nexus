import { createSSRApp, h, type Component } from 'vue'
import { renderToString } from 'vue/server-renderer'
import { beforeAll, describe, expect, it } from 'vitest'
import { i18n, setLocale } from '../i18n'
import { EXPIRY_PRESETS, expiryFor, fullAddress, labelProblem, normalizeLabel, randomLabel, remaining, RESERVED_LABELS } from '../utils/temporary'
import { LIMIT_DEFAULTS, LIMIT_KEYS } from '../utils/limits'
import TemporaryBadge from '../components/domain/TemporaryBadge.vue'
import ServerDomainWizard from '../components/domain/ServerDomainWizard.vue'

async function render(component: Component, props: Record<string, unknown> = {}) {
  const app = createSSRApp({ render: () => h(component, props) })
  app.use(i18n)
  return renderToString(app)
}

describe('temporäre Adressen: Namen', () => {
  it('würfelt lesbare, einstufige Namen im Format adjektiv-tier-xxxx', () => {
    for (let i = 0; i < 200; i++) {
      const label = randomLabel()
      expect(label).toMatch(/^[a-z]+-[a-z]+-[0-9a-f]{4}$/)
      expect(label.length).toBeLessThanOrEqual(40)
      expect(labelProblem(label)).toBeNull()
    }
    expect(randomLabel(() => 0)).toBe('amber-badger-0000')
  })

  it('prüft eigene Namen wie der Server: ein Label, Kleinbuchstaben, nicht reserviert', () => {
    expect(labelProblem('')).toBe('empty')
    expect(labelProblem('ab')).toBe('too_short')
    expect(labelProblem('a'.repeat(41))).toBe('too_long')
    for (const bad of ['a.b', 'Mein-Shop', '1shop', '-shop', 'shop-', 'sh--op', 'mein shop', 'über']) expect(labelProblem(bad), bad).toBe('invalid')
    for (const reserved of ['www', 'mail', 'admin', 'panel', 'api']) expect(labelProblem(reserved)).toBe('reserved')
    expect(RESERVED_LABELS).toContain('www')
    expect(labelProblem('mein-shop-2')).toBeNull()
  })

  it('normalisiert Eingaben und setzt die Adresse zusammen', () => {
    expect(normalizeLabel('  Mein-Shop ')).toBe('mein-shop')
    expect(fullAddress('blue-fox-4f2a', 'apps.example.com')).toBe('blue-fox-4f2a.apps.example.com')
    expect(labelProblem(normalizeLabel('blue-fox-4f2a.apps.example.com'))).toBe('invalid') // eine volle Adresse ist kein Label
  })
})

describe('temporäre Adressen: Ablauf', () => {
  const now = new Date('2026-11-24T12:00:00Z')

  it('berechnet die Voreinstellungen ab jetzt', () => {
    expect(EXPIRY_PRESETS).toEqual(['24h', '7d', '30d', 'none'])
    expect(expiryFor('24h', now)).toBe('2026-11-25T12:00:00.000Z')
    expect(expiryFor('7d', now)).toBe('2026-12-01T12:00:00.000Z')
    expect(expiryFor('30d', now)).toBe('2026-12-24T12:00:00.000Z')
    expect(expiryFor('none', now)).toBeNull()
  })

  it('zählt in der größten sinnvollen Einheit herunter', () => {
    expect(remaining('2026-12-01T12:00:00Z', now)).toEqual({ unit: 'days', n: 7 })
    expect(remaining('2026-11-25T12:00:00Z', now)).toEqual({ unit: 'hours', n: 24 })
    expect(remaining('2026-11-24T12:20:00Z', now)).toEqual({ unit: 'minutes', n: 20 })
    expect(remaining('2026-11-24T11:00:00Z', now)).toEqual({ unit: 'expired', n: 0 })
  })
})

describe('temporäre Adressen: Oberfläche', () => {
  beforeAll(async () => { await setLocale('de') })

  it('zeigt das Abzeichen „Temporär“ mit Countdown, ohne Ablauf mit dem Hinweis', async () => {
    const soon = await render(TemporaryBadge, { expiresAt: '2026-12-01T12:00:00Z', now: new Date('2026-11-24T12:00:00Z') })
    expect(soon).toContain('Temporär')
    expect(soon).toContain('noch 7 Tage')
    const open = await render(TemporaryBadge, { expiresAt: null })
    expect(open).toContain('läuft nicht ab')
    const gone = await render(TemporaryBadge, { expiresAt: '2026-11-20T00:00:00Z', now: new Date('2026-11-24T12:00:00Z') })
    expect(gone).toContain('abgelaufen')
  })

  it('erklärt im ersten Schritt Platzhalter und die eine Ebene mit Beispiel', async () => {
    const html = await render(ServerDomainWizard, { nodeId: 'N1' })
    expect(html).toContain('Was ist ein Platzhalter?')
    expect(html).toContain('*.apps.example.com')
    expect(html).toContain('blue-fox-4f2a.apps.example.com')
    expect(html).toContain('Cloudflare')
    expect(html).toContain('Schritt 1 von 4')
  })

  it('kennt das neue Limit im Plan-Formular mit Vorgabe 5', () => {
    expect(LIMIT_KEYS).toContain('maxTemporaryAddresses')
    expect(LIMIT_DEFAULTS.maxTemporaryAddresses).toBe(5)
  })
})
