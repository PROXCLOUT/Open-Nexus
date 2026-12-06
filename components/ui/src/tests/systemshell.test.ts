import { describe, expect, it } from 'vitest'
import { HUB } from '@/settings/registry'
import { rootReasonValid } from '@/views/system/systemshell'
import { routes } from '@/router'
import de from '@/i18n/parts/systemshell.de.json'
import en from '@/i18n/parts/systemshell.en.json'
import fr from '@/i18n/parts/systemshell.fr.json'
import es from '@/i18n/parts/systemshell.es.json'

describe('Kunden-Terminal des Betreibers (System-Terminal entfernt, 2026-12-06)', () => {
  it('needs a reason for root inside a cell', () => {
    expect(rootReasonValid('ab')).toBe(false)
    expect(rootReasonValid('Fehlersuche')).toBe(true)
  })

  it('is a settings hub entry for terminal.use with title and description in every language', () => {
    const entry = HUB.find((e) => e.id === 'system-shell')
    expect(entry?.capabilities).toEqual(['terminal.use'])
    for (const lang of [de, en, fr, es]) {
      expect((lang as Record<string, string>)[entry!.titleKey]).toBeTruthy()
      expect((lang as Record<string, string>)[entry!.descKey]).toBeTruthy()
    }
  })

  it('has hint, help and example for every form field of the cell picker', () => {
    for (const field of ['cell.reason', 'cell.as_root', 'cell.customer', 'cell.subscription', 'cell.project', 'cell.environment']) {
      for (const lang of [de, en, fr, es]) {
        for (const part of ['hint', 'help', 'example']) expect((lang as Record<string, string>)[`sysshell.${field}_${part}`], `${field}_${part}`).toBeTruthy()
      }
    }
  })

  it('has no root shell on the host any more: no host-shell texts, no system.shell capability', () => {
    for (const lang of [de, en, fr, es]) {
      expect(Object.keys(lang).filter((k) => /warning|rule_|banner$|problem\./.test(k))).toEqual([])
    }
    const caps = routes.flatMap((r) => (r.children ?? []).flatMap((c) => (c.meta?.capabilities as string[] | undefined) ?? []))
    expect(caps).not.toContain('system.shell')
  })
})
