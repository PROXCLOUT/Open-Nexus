// Browser side of the default pages: renders the unfilled template with the draft values (live preview) and cleans an
// uploaded logo. Same rules as components/default-pages/render.mjs; the server sanitises again on save.

export const PAGES = ['empty-site', 'not-connected', 'service-stopped', 'maintenance', 'suspended', 'error-502'] as const
export type PageName = (typeof PAGES)[number]
export const LANGS = ['de', 'en', 'fr', 'es'] as const
export type PageLang = (typeof LANGS)[number]
export const DEFAULT_BRAND = { productName: 'OpenNexus', logoSvg: '<svg viewBox="0 0 32 32" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" focusable="false"><path d="M16 3.5 26.8 9.75v12.5L16 28.5 5.2 22.25V9.75z"/><circle cx="16" cy="16" r="3.2" fill="currentColor" stroke="none"/><path d="M16 12.8V3.5M18.8 17.6l8 4.65M13.2 17.6l-8 4.65"/></svg>' }

export const esc = (s: string): string => s.replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c] as string)

const hex = /^#[0-9a-fA-F]{6}$/
const lum = (r: number, g: number, b: number) => {
  const f = (v: number) => { const x = v / 255; return x <= 0.03928 ? x / 12.92 : ((x + 0.055) / 1.055) ** 2.4 }
  return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
}
const ratio = (a: number, b: number) => (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05)

export function brandCss(accent: string | null | undefined): string {
  if (!accent || !hex.test(accent)) return ''
  const [r, g, b] = [1, 3, 5].map((i) => parseInt(accent.slice(i, i + 2), 16))
  const l = lum(r, g, b)
  const on = ratio(l, 1) >= ratio(l, 0) ? '#ffffff' : '#000000'
  return `:root:root{--accent:${accent.toLowerCase()};--on-accent:${on};--ring:rgba(${r},${g},${b},.16)}`
}

export interface DraftBrand { productName: string; accent: string | null; logoSvg: string | null; customText: string }

export function renderPage(template: string, v: DraftBrand, theme: 'auto' | 'light' | 'dark', hostname = 'beispiel.de'): string {
  let out = template.replaceAll('{{panelUrl}}', '#').replaceAll('{{hostname}}', esc(hostname))
  out = out.replaceAll('{{brandCss}}', brandCss(v.accent)).replaceAll('{{logo}}', v.logoSvg || DEFAULT_BRAND.logoSvg)
  const t = v.customText.trim()
  out = out.replaceAll('{{customText}}', t ? `<p class="custom">${esc(t).replace(/\r?\n/g, '<br>')}</p>` : '')
  out = out.replaceAll('{{productName}}', esc(v.productName.trim() || DEFAULT_BRAND.productName))
  return theme === 'auto' ? out : out.replace('<html ', `<html data-theme="${theme}" `)
}

const SHAPES = ['svg', 'g', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon']
const ATTRS = ['viewBox', 'width', 'height', 'fill', 'stroke', 'stroke-width', 'stroke-linecap', 'stroke-linejoin', 'stroke-miterlimit', 'stroke-opacity', 'fill-opacity', 'opacity', 'fill-rule', 'clip-rule', 'd', 'cx', 'cy', 'r', 'rx', 'ry', 'x', 'y', 'x1', 'x2', 'y1', 'y2', 'points', 'transform']

const TAG = /<(\/?)([a-zA-Z][\w:-]*)((?:\s+[^\s=>/]+(?:\s*=\s*(?:"[^"]*"|'[^']*'))?)*)\s*(\/?)>/g
const ATTR = /([^\s=>/]+)(?:\s*=\s*(?:"([^"]*)"|'([^']*)'))?/g

/** Allow-list clean-up of an uploaded SVG (tokenised, no DOM needed); returns null if nothing drawable is left. */
export function sanitizeLogo(svg: string): string | null {
  const src = svg.trim()
  if (!src || src.length > 32768 || /<!(DOCTYPE|ENTITY)|<\?(?!xml)/i.test(src) || !/^(<\?xml[^>]*\?>\s*)?(<!--[\s\S]*?-->\s*)*<svg[\s>]/.test(src)) return null
  const body = src.replace(/<\?xml[^>]*\?>/, '').replace(/<!--[\s\S]*?-->/g, '').replace(/<!\[CDATA\[[\s\S]*?\]\]>/g, '')
  let out = ''
  const open: string[] = [] // names of emitted open elements
  let skip = 0 // depth inside a dropped element
  let rootDone = false
  for (const m of body.matchAll(TAG)) {
    const [, closing, rawName, rawAttrs, selfClose] = m
    const name = rawName.toLowerCase() === 'svg' ? 'svg' : rawName
    if (closing) {
      if (skip > 0) { skip--; continue }
      if (open.pop() === name) out += `</${name}>`
      continue
    }
    if (skip > 0) { if (!selfClose) skip++; continue }
    if (!SHAPES.includes(name) || (rootDone && name === 'svg') || (!rootDone && name !== 'svg')) { if (!selfClose) skip++; continue }
    rootDone = true
    let attrs = ''
    for (const a of rawAttrs.matchAll(ATTR)) {
      const val = (a[2] ?? a[3] ?? '').trim()
      if (!ATTRS.includes(a[1]) || /url\s*\(|javascript|data:|&|[<>"\\]|\/\/|https?:/i.test(val) || val.length > 4000) continue
      attrs += ` ${a[1]}="${val}"`
    }
    if (name === 'svg') attrs += ' focusable="false"'
    if (selfClose) out += `<${name}${attrs}/>`
    else { out += `<${name}${attrs}>`; open.push(name) }
  }
  while (open.length) out += `</${open.pop()}>`
  out = out.replace(/<(\w+)([^>]*)><\/\1>/g, '<$1$2/>')
  return /<(path|circle|ellipse|rect|line|polyline|polygon)\b/.test(out) && out.length <= 16384 ? out : null
}
