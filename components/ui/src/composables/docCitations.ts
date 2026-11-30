/**
 * The assistant cites the handbook as `[Title › Section](/docs/<page>#<anchor>)`. The server only lets through links to chunks it gave the model,
 * but the panel still renders just `/docs/...` paths as internal links: anything else stays plain text (the answer is data, never markup).
 */
export type AnswerPart = { text: string } | { label: string; href: string }

const CITATION = /\[([^\]\n]{1,200})\]\((\/docs\/[\p{L}\p{N}._~\-/%]*(?:#[^\s)]{0,200})?)\)/gu

export function splitCitations(text: string): AnswerPart[] {
  const parts: AnswerPart[] = []
  let last = 0
  for (const m of text.matchAll(CITATION)) {
    const at = m.index ?? 0
    if (at > last) parts.push({ text: text.slice(last, at) })
    parts.push({ label: m[1]!, href: m[2]! })
    last = at + m[0].length
  }
  if (last < text.length) parts.push({ text: text.slice(last) })
  return parts.length ? parts : [{ text }]
}
