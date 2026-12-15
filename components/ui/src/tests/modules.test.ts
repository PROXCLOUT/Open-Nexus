import { describe, expect, it } from 'vitest'
import { moduleOfPath, moduleOn, visibleNav } from '@/nav'
import { visibleEntries } from '@/settings/registry'
import { visibleSections } from '@/navContext'
import de from '@/i18n/parts/modules.de.json'
import en from '@/i18n/parts/modules.en.json'
import fr from '@/i18n/parts/modules.fr.json'
import es from '@/i18n/parts/modules.es.json'

const IDS = ['mail', 'containers', 'monitoring', 'ai', 'integrations', 'billing', 'wordpress', 'dns', 'stacks']
const all = ['system.read', 'mail.read', 'ai.use', 'ai.manage', 'automation.read', 'billing.read', 'metrics.system.read', 'settings.read', 'integration.read', 'monitor.read', 'dns.provider.read', 'wordpress.read', 'dns.read', 'service.read']
const off = (...ids: string[]) => Object.fromEntries(IDS.map((i) => [i, !ids.includes(i)]))

describe('Modulschalter (HP-10)', () => {
  it('shows every entry while the profile has no module map and when all modules are on', () => {
    const none = visibleNav(all).map((i) => i.id)
    expect(visibleNav(all, { modules: off() }).map((i) => i.id)).toEqual(none)
  })

  it('hides the entries of a switched-off module and nothing else', () => {
    const ids = (m: string[]) => visibleNav(all, { modules: off(...m) }).map((i) => i.id)
    expect(ids(['mail'])).not.toContain('mail')
    expect(ids(['ai'])).not.toContain('ai')
    expect(ids(['integrations'])).not.toContain('automations')
    expect(ids(['billing'])).not.toContain('billing')
    expect(ids(['monitoring'])).not.toContain('monitoring')
    expect(ids(['billing'])).toContain('mail')
  })

  it('maps pages to their module (the router sends the user home when it is off)', () => {
    expect(moduleOfPath('/billing')).toBe('billing')
    expect(moduleOfPath('/billing/return')).toBe('billing')
    expect(moduleOfPath('/system/mail')).toBe('mail')
    expect(moduleOfPath('/mail/domains/abc')).toBe('mail')
    expect(moduleOfPath('/automations/new')).toBe('integrations')
    expect(moduleOfPath('/system/integrations/x')).toBe('integrations')
    expect(moduleOfPath('/environments/e1/wordpress/i1')).toBe('wordpress')
    expect(moduleOfPath('/system/dns')).toBe('dns')
    expect(moduleOfPath('/projects')).toBeNull()
    expect(moduleOfPath('/billingx')).toBeNull()
    expect(moduleOn(off('billing'), moduleOfPath('/billing'))).toBe(false)
    expect(moduleOn(undefined, 'billing')).toBe(true)
  })

  it('hides settings entries and context sections of a switched-off module', () => {
    const has = () => true
    const hub = (m: string[]) => visibleEntries(has, { modules: off(...m) }).map((e) => e.id)
    expect(hub([])).toContain('dnsmanage')
    expect(hub(['dns'])).not.toContain('dnsmanage')
    expect(hub(['mail'])).not.toContain('mail-server')
    expect(hub(['integrations'])).not.toContain('integrations')
    expect(hub([])).toContain('modules')
    const ctx = { can: has, simple: false }
    expect(visibleSections('environment', { ...ctx, modules: off() }).map((s) => s.id)).toContain('wordpress')
    expect(visibleSections('environment', { ...ctx, modules: off('wordpress') }).map((s) => s.id)).not.toContain('wordpress')
    expect(visibleSections('domain', { ...ctx, modules: off('dns') }).map((s) => s.id)).not.toContain('dns')
  })

  it('has name and description of every module and the error texts in every language', () => {
    for (const lang of [de, en, fr, es] as Record<string, string>[]) {
      for (const id of IDS) {
        expect(lang[`modules.${id}.name`], id).toBeTruthy()
        expect(lang[`modules.${id}.desc`], id).toBeTruthy()
      }
      expect(lang['module.disabled']).toBeTruthy()
      expect(lang['module.not_found']).toBeTruthy()
    }
  })
})
