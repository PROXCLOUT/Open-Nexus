import { describe, expect, it } from 'vitest'
import { ansiSegments, stripAnsi } from '@/utils/ansi'

// real host 2026-12-03: Lodestone's coloured log showed `␛[32mKEY␛[0m` in the panel
describe('ansi', () => {
  const line = '\u001b[2m2026-12-03T16:10:03Z\u001b[0m \u001b[32m INFO\u001b[0m First time setup key: \u001b[32mPZfHOfu6ZoA3JcdR\u001b[0m'
  it('turns colour codes into classes and keeps the text', () => {
    expect(ansiSegments(line)).toEqual([
      { text: '2026-12-03T16:10:03Z', classes: ['ansi-dim'] },
      { text: ' ', classes: [] },
      { text: ' INFO', classes: ['ansi-green'] },
      { text: ' First time setup key: ', classes: [] },
      { text: 'PZfHOfu6ZoA3JcdR', classes: ['ansi-green'] },
    ])
  })
  it('strips every sequence for plain text and leaves ordinary text alone', () => {
    expect(stripAnsi(line)).toBe('2026-12-03T16:10:03Z  INFO First time setup key: PZfHOfu6ZoA3JcdR')
    expect(stripAnsi('setup: done [ok] 100%')).toBe('setup: done [ok] 100%')
    expect(ansiSegments('\u001b[1;91mERR\u001b[39m x')).toEqual([{ text: 'ERR', classes: ['ansi-bright-red', 'ansi-bold'] }, { text: ' x', classes: ['ansi-bold'] }])
    expect(stripAnsi('a\u001b[2Kb\u001b]0;title\u0007c')).toBe('abc')
  })
})
