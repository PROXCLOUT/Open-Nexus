import { describe, expect, it } from 'vitest'
import {
  ampelTone, clampSpamScore, domainStatusTone, entryProblems, fillDnsValue, fromLocalInput, isAliasSource, isListEntry, isLocalPart, LIST_MAX,
  mailboxStatusTone, parseEntries, qrInput, quotaPercent, quotaTone, safeWebmailUrl, spamLevelScore, toLocalInput, worstAmpel,
} from '../utils/mail'

describe('mailbox quota', () => {
  it('computes the percentage and never exceeds 100', () => {
    expect(quotaPercent(512, 1024)).toBe(50)
    expect(quotaPercent(2000, 1024)).toBe(100)
    expect(quotaPercent(0, 1024)).toBe(0)
    expect(quotaPercent(10, 0)).toBe(0)
    expect(quotaPercent(undefined, undefined)).toBe(0)
  })
  it('turns warning at 75 % and danger at 90 %', () => {
    expect([0, 74, 75, 89, 90, 100].map(quotaTone)).toEqual(['ok', 'ok', 'warn', 'warn', 'danger', 'danger'])
  })
})

describe('traffic light', () => {
  it('maps to tones', () => {
    expect(['green', 'yellow', 'red', 'unknown', 'x'].map(ampelTone)).toEqual(['ok', 'warn', 'danger', 'neutral', 'neutral'])
  })
  it('the worst check decides and unknown is never green', () => {
    expect(worstAmpel(['green', 'yellow', 'red'])).toBe('red')
    expect(worstAmpel(['green', 'yellow'])).toBe('yellow')
    expect(worstAmpel(['green', 'unknown'])).toBe('unknown')
    expect(worstAmpel([])).toBe('unknown')
    expect(worstAmpel(['green', 'green'])).toBe('green')
  })
  it('maps status values to tones', () => {
    expect(domainStatusTone('active')).toBe('ok')
    expect(domainStatusTone('error')).toBe('danger')
    expect(domainStatusTone('pending_deletion')).toBe('warn')
    expect(mailboxStatusTone('blocked_abuse')).toBe('danger')
    expect(mailboxStatusTone('over_quota')).toBe('warn')
    expect(mailboxStatusTone('disabled')).toBe('neutral')
  })
})

describe('spam level', () => {
  it('shows the template score and the clamped custom score', () => {
    expect(spamLevelScore('balanced')).toBe(15)
    expect(spamLevelScore('strict')).toBeLessThan(spamLevelScore('relaxed'))
    expect(spamLevelScore('custom', 12)).toBe(12)
    expect(spamLevelScore('custom', 1)).toBe(3)
    expect(spamLevelScore('custom', 99)).toBe(30)
    expect(spamLevelScore('custom', null)).toBe(15)
    expect(clampSpamScore(Number.NaN)).toBe(15)
  })
})

describe('allow and block lists', () => {
  it('parses one entry per line without duplicates', () => {
    expect(parseEntries(' A@Beispiel.de \n\nbeispiel.de, A@beispiel.de;x.org')).toEqual(['a@beispiel.de', 'beispiel.de', 'x.org'])
  })
  it('accepts addresses and domains only', () => {
    expect(isListEntry('anna@beispiel.de')).toBe(true)
    expect(isListEntry('beispiel.de')).toBe(true)
    expect(isListEntry('*.beispiel.de')).toBe(true)
    expect(isListEntry('kein eintrag')).toBe(false)
    expect(isListEntry('anna@')).toBe(false)
  })
  it('reports too many and invalid entries', () => {
    const many = Array.from({ length: LIST_MAX + 1 }, (_, i) => `d${i}.de`)
    expect(entryProblems(many).tooMany).toBe(true)
    expect(entryProblems(['a.de', 'x y']).invalid).toEqual(['x y'])
  })
})

describe('address parts', () => {
  it('checks local parts and alias sources', () => {
    expect(isLocalPart('anna.meier+news')).toBe(true)
    expect(isLocalPart('.anna')).toBe(false)
    expect(isLocalPart('a..b')).toBe(false)
    expect(isLocalPart('a b')).toBe(false)
    expect(isLocalPart('')).toBe(false)
    expect(isAliasSource('*')).toBe(true)
    expect(isAliasSource('info')).toBe(true)
    expect(isAliasSource('a@b')).toBe(false)
  })
})

describe('QR code input', () => {
  it('encodes only a non-empty, short, printable text', () => {
    expect(qrInput('https://autoconfig.beispiel.de/mail/config-v1.1.xml')).toBe('https://autoconfig.beispiel.de/mail/config-v1.1.xml')
    expect(qrInput('  x  ')).toBe('x')
    expect(qrInput('')).toBeNull()
    expect(qrInput(null)).toBeNull()
    expect(qrInput('a'.repeat(5000))).toBeNull()
    expect(qrInput('a\u0000b')).toBeNull()
  })
})

describe('webmail address', () => {
  const token = 'A'.repeat(32)
  it('allows only https addresses and the path /webmail/<token>/', () => {
    expect(safeWebmailUrl('https://webmail.beispiel.de/?_task=login&t=abc')).toContain('https://webmail.beispiel.de/')
    expect(safeWebmailUrl(`/webmail/${token}/`)).toBe(`/webmail/${token}/`)
  })
  it('rejects everything else', () => {
    for (const bad of ['http://webmail.beispiel.de/', 'javascript:alert(1)', '//evil.example/x', '/webmail/short/', `/webmail/${token}/../x`, `/dbadmin/${token}/`, 'https://user:pw@mail.beispiel.de/', 'https://localhost/', '', undefined, null]) {
      expect(safeWebmailUrl(bad as string)).toBeNull()
    }
  })
})

describe('date input', () => {
  it('round-trips minutes', () => {
    const local = toLocalInput('2026-12-24T10:30:00.000Z')
    expect(local).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}$/)
    expect(fromLocalInput(local)).toBe('2026-12-24T10:30:00.000Z')
    expect(toLocalInput(null)).toBe('')
    expect(fromLocalInput('')).toBeNull()
    expect(fromLocalInput('nonsense')).toBeNull()
  })
})

describe('required DNS records', () => {
  it('fills in the domain placeholder', () => {
    expect(fillDnsValue('v=DMARC1; rua=mailto:dmarc@{domain}', 'beispiel.de')).toBe('v=DMARC1; rua=mailto:dmarc@beispiel.de')
  })
})
