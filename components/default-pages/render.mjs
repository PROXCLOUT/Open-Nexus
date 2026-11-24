// Reference renderer of the default pages (Node). The control plane (PHP) and nexusd (Go) implement the same rules;
// tests keep the three in step. Only the values that are passed are replaced: a missing value leaves its placeholder
// in place (the edge fills `{{hostname}}` per request).

const ESC = { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }
export const esc = (s) => String(s).replace(/[&<>"']/g, (c) => ESC[c])

const hex = /^#[0-9a-fA-F]{6}$/

function lum([r, g, b]) {
  const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4 }
  return 0.2126 * f(r) + 0.7152 * f(g) + 0.0722 * f(b)
}
const rgb = (h) => [1, 3, 5].map((i) => parseInt(h.slice(i, i + 2), 16))
export const contrast = (a, b) => { const [x, y] = [lum(rgb(a)), lum(rgb(b))].sort((p, q) => q - p); return (x + 0.05) / (y + 0.05) }

export function brandCss(accent) {
  if (!accent || !hex.test(accent)) return ''
  const on = contrast(accent, '#ffffff') >= contrast(accent, '#000000') ? '#ffffff' : '#000000'
  const [r, g, b] = rgb(accent)
  return `:root:root{--accent:${accent.toLowerCase()};--on-accent:${on};--ring:rgba(${r},${g},${b},.16)}`
}

export function customHtml(text) {
  const t = (text ?? '').trim()
  return t === '' ? '' : `<p class="custom">${esc(t).replace(/\r?\n/g, '<br>')}</p>`
}

/** @param {string} html template from dist/  @param {{hostname?:string,panelUrl?:string|null,productName?:string,accent?:string|null,logoSvg?:string|null,customText?:string|null,theme?:'light'|'dark'|null}} v @param {{productName:string,logoSvg:string}} brand */
export function render(html, v, brand) {
  let out = html
  if (v.panelUrl !== undefined) {
    out = v.panelUrl ? out.replaceAll('{{panelUrl}}', esc(v.panelUrl)) : out.replace(/<!--panel-->[\s\S]*?<!--\/panel-->/, '')
  }
  if (v.hostname !== undefined) out = out.replaceAll('{{hostname}}', esc(v.hostname))
  out = out.replaceAll('{{brandCss}}', brandCss(v.accent))
  out = out.replaceAll('{{logo}}', v.logoSvg || brand.logoSvg)
  out = out.replaceAll('{{customText}}', customHtml(v.customText))
  out = out.replaceAll('{{productName}}', esc(v.productName || brand.productName))
  if (v.theme === 'light' || v.theme === 'dark') out = out.replace('<html ', `<html data-theme="${v.theme}" `)
  return out
}
