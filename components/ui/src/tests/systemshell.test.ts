import { describe, expect, it } from 'vitest'
import { HUB } from '@/settings/registry'
import { endTime, formValid, problemKey, reasonProblem, rootReasonValid, secondsLeft, sessionBody, SHELL_DURATIONS } from '@/views/system/systemshell'
import de from '@/i18n/parts/systemshell.de.json'
import en from '@/i18n/parts/systemshell.en.json'
import fr from '@/i18n/parts/systemshell.fr.json'
import es from '@/i18n/parts/systemshell.es.json'

describe('System-Terminal (ADR-0027)', () => {
  it('requires a reason of 10 to 500 characters without control characters', () => {
    expect(reasonProblem('kurz')).toBe('short')
    expect(reasonProblem('   zu kurz   ')).toBe('short')
    expect(reasonProblem('a'.repeat(501))).toBe('long')
    expect(reasonProblem('Plattenplatz prüfen\nund aufräumen')).toBe('control')
    expect(reasonProblem('Plattenplatz prüfen und aufräumen')).toBeNull()
  })

  it('only offers durations of at most 60 minutes and needs a server', () => {
    expect(Math.max(...SHELL_DURATIONS)).toBe(60)
    const ok = { nodeId: 'n1', reason: 'Wartung des Servers', durationMinutes: 15 }
    expect(formValid(ok)).toBe(true)
    expect(formValid({ ...ok, nodeId: '' })).toBe(false)
    expect(formValid({ ...ok, durationMinutes: 90 })).toBe(false)
    expect(formValid({ ...ok, reason: 'x' })).toBe(false)
  })

  it('builds a clean request body', () => {
    expect(sessionBody({ nodeId: 'n1', reason: '  Wartung des Servers  ', durationMinutes: 5 }, 10, 900)).toEqual({ reason: 'Wartung des Servers', durationMinutes: 5, cols: 20, rows: 200 })
  })

  it('shows the end time as HH:MM and counts down without going negative', () => {
    const d = new Date(2026, 10, 28, 9, 5, 0)
    expect(endTime(d.toISOString())).toBe('09:05')
    expect(endTime('kaputt')).toBe('--:--')
    expect(secondsLeft(d.toISOString(), d.getTime() - 90_000)).toBe(90)
    expect(secondsLeft(d.toISOString(), d.getTime() + 1000)).toBe(0)
  })

  it('needs a reason for root inside a cell', () => {
    expect(rootReasonValid('ab')).toBe(false)
    expect(rootReasonValid('Fehlersuche')).toBe(true)
  })

  it('maps the calm problems to texts that exist in every language', () => {
    for (const code of ['hostshell.disabled', 'hostshell.busy', 'approval.required', 'approval.invalid', 'approval.no_approver', 'approval.node_unknown']) {
      const key = problemKey(code)
      expect(key, code).not.toBeNull()
      for (const lang of [de, en, fr, es]) expect((lang as Record<string, string>)[key!], `${code} ${key}`).toBeTruthy()
    }
    expect(problemKey('something.else')).toBeNull()
    expect(problemKey(undefined)).toBeNull()
  })

  it('is a settings hub entry for system.shell only, with title and description in every language', () => {
    const entry = HUB.find((e) => e.id === 'system-shell')
    expect(entry?.capabilities).toEqual(['system.shell'])
    for (const lang of [de, en, fr, es]) {
      expect((lang as Record<string, string>)[entry!.titleKey]).toBeTruthy()
      expect((lang as Record<string, string>)[entry!.descKey]).toBeTruthy()
    }
  })

  it('has the banner with the end time and hint, help and example for every form field', () => {
    expect(de['sysshell.banner']).toBe('System-Terminal (root auf dem Host) – alles wird aufgezeichnet – endet um {time}')
    for (const field of ['node', 'reason', 'duration', 'cell.reason', 'cell.as_root', 'cell.customer', 'cell.subscription', 'cell.project', 'cell.environment']) {
      for (const lang of [de, en, fr, es]) {
        for (const part of ['hint', 'help', 'example']) expect((lang as Record<string, string>)[`sysshell.${field}_${part}`], `${field}_${part}`).toBeTruthy()
      }
    }
  })
})
