import { readFileSync } from 'node:fs'
import { join } from 'node:path'
import { describe, expect, it } from 'vitest'
import { brandCss, renderPage, sanitizeLogo, PAGES, LANGS, DEFAULT_BRAND } from '../utils/defaultPages'

const dist = join(__dirname, '..', '..', '..', 'default-pages', 'dist')
const tpl = (p: string, l: string) => readFileSync(join(dist, `${p}.${l}.html`), 'utf8')

describe('default pages preview renderer', () => {
  it('fills the draft values, escapes them and keeps no placeholder', () => {
    const out = renderPage(tpl('empty-site', 'de'), { productName: 'A&B', accent: '#ff3366', logoSvg: null, customText: 'x\n<script>' }, 'dark')
    expect(out).toContain('A&amp;B')
    expect(out).toContain('--accent:#ff3366')
    expect(out).toContain('data-theme="dark"')
    expect(out).toContain('x<br>&lt;script&gt;')
    expect(out).not.toMatch(/\{\{/)
    expect(out).not.toContain('<script>')
  })
  it('works for every page and language', () => {
    for (const p of PAGES) for (const l of LANGS) expect(renderPage(tpl(p, l), { productName: '', accent: null, logoSvg: null, customText: '' }, 'auto')).not.toMatch(/\{\{/)
  })
  it('the default logo equals the one the build ships', () => {
    expect(JSON.parse(readFileSync(join(dist, 'brand.json'), 'utf8')).logoSvg).toBe(DEFAULT_BRAND.logoSvg)
  })
  it('picks a readable text colour on the accent', () => {
    expect(brandCss('#ffff00')).toContain('--on-accent:#000000')
    expect(brandCss('#101010')).toContain('--on-accent:#ffffff')
    expect(brandCss('red')).toBe('')
  })
})

describe('logo clean-up', () => {
  it('keeps shapes and drops everything that loads, links or runs', () => {
    const out = sanitizeLogo('<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 8 8" onload="x()"><script>1</script><path d="M0 0h8v8z" fill="#fff" style="a:b"/><image href="https://x/y.png"/><use href="#a"/><circle r="2" fill="url(#g)"/></svg>')
    expect(out).toBe('<svg viewBox="0 0 8 8" focusable="false"><path d="M0 0h8v8z" fill="#fff"/><circle r="2"/></svg>')
  })
  it('refuses what is not a drawable svg', () => {
    expect(sanitizeLogo('<p>x</p>')).toBeNull()
    expect(sanitizeLogo('')).toBeNull()
    expect(sanitizeLogo('<svg><script>1</script></svg>')).toBeNull()
    expect(sanitizeLogo('<!DOCTYPE svg [<!ENTITY a "b">]><svg><path d="M0 0"/></svg>')).toBeNull()
  })
})
