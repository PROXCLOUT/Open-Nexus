/**
 * Terminal colours in log lines. Programs like Lodestone colour their output (`␛[32m…␛[0m`); the panel shows the colours instead of
 * the codes (real host 2026-12-03). Only SGR colour and weight codes are kept; every other escape sequence is dropped.
 */
// eslint-disable-next-line no-control-regex
const SEQUENCE = /\u001b\[([0-?]*)([ -/]*)([@-~])|\u001b\][^\u0007\u001b]*(?:\u0007|\u001b\\)|\u001b[@-Z\\-_]/g

export interface AnsiSegment { text: string; classes: string[] }

interface Style { fg: string | null; bold: boolean; dim: boolean; italic: boolean; underline: boolean }

const plain = (): Style => ({ fg: null, bold: false, dim: false, italic: false, underline: false })
const NAMES = ['black', 'red', 'green', 'yellow', 'blue', 'magenta', 'cyan', 'white']

function apply(style: Style, params: string): Style {
  const codes = params === '' ? [0] : params.split(';').map((p) => Number(p) || 0)
  let s = { ...style }
  for (let i = 0; i < codes.length; i++) {
    const c = codes[i]
    if (c === 0) s = plain()
    else if (c === 1) s.bold = true
    else if (c === 2) s.dim = true
    else if (c === 3) s.italic = true
    else if (c === 4) s.underline = true
    else if (c === 22) { s.bold = false; s.dim = false }
    else if (c === 23) s.italic = false
    else if (c === 24) s.underline = false
    else if (c >= 30 && c <= 37) s.fg = NAMES[c - 30]
    else if (c >= 90 && c <= 97) s.fg = `bright-${NAMES[c - 90]}`
    else if (c === 39) s.fg = null
    else if (c === 38 || c === 48) i += codes[i + 1] === 5 ? 2 : codes[i + 1] === 2 ? 4 : 0 // 256 and true colours: skipped (no fixed palette)
  }
  return s
}

function classes(s: Style): string[] {
  return [s.fg ? `ansi-${s.fg}` : '', s.bold ? 'ansi-bold' : '', s.dim ? 'ansi-dim' : '', s.italic ? 'ansi-italic' : '', s.underline ? 'ansi-underline' : ''].filter(Boolean)
}

/** The line split into text segments with their colour classes (`ansi-green`, `ansi-bold`, …); text is never interpreted as HTML */
export function ansiSegments(text: string): AnsiSegment[] {
  const out: AnsiSegment[] = []
  let style = plain()
  let last = 0
  const push = (t: string) => { if (t !== '') out.push({ text: t, classes: classes(style) }) }
  for (const m of text.matchAll(SEQUENCE)) {
    push(text.slice(last, m.index))
    if (m[3] === 'm' && m[2] === '') style = apply(style, m[1] ?? '')
    last = (m.index ?? 0) + m[0].length
  }
  push(text.slice(last))
  return out
}

/** The plain text without any escape sequence (copying, search, AI) */
export function stripAnsi(text: string): string {
  return ansiSegments(text).map((s) => s.text).join('')
}
