/**
 * Turns a free-text name ("Mein Shop") into a technical identifier ("mein-shop") that matches the API pattern
 * `^[a-z][a-z0-9-]{0,39}[a-z0-9]$` (umlauts transliterated, max 41 chars, starts with a letter).
 */
export function toSlug(name: string): string {
  let s = name.trim().toLowerCase()
    .replace(/ä/g, 'ae').replace(/ö/g, 'oe').replace(/ü/g, 'ue').replace(/ß/g, 'ss')
    .normalize('NFD').replace(/[̀-ͯ]/g, '')
    .replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, '')
  s = s.replace(/^[^a-z]+/, '')
  return s.slice(0, 41).replace(/-+$/g, '')
}

export const SLUG_PATTERN = /^[a-z][a-z0-9-]{0,39}[a-z0-9]$/
