import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync, readdirSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { createHash } from 'node:crypto'
import { render, contrast, brandCss } from '../render.mjs'

const dist = join(dirname(fileURLToPath(import.meta.url)), '..', 'dist')
const manifest = JSON.parse(readFileSync(join(dist, 'manifest.json'), 'utf8'))
const brand = JSON.parse(readFileSync(join(dist, 'brand.json'), 'utf8'))
const PAGES = ['empty-site', 'not-connected', 'service-stopped', 'maintenance', 'suspended', 'error-502']
const LANGS = ['de', 'en', 'fr', 'es']
const PLACEHOLDERS = ['{{hostname}}', '{{panelUrl}}', '{{productName}}', '{{logo}}', '{{brandCss}}', '{{customText}}']
const read = (p, l) => readFileSync(join(dist, `${p}.${l}.html`), 'utf8')

test('every page exists in every language and the manifest matches', () => {
  assert.deepEqual(manifest.pages.map((p) => p.name), PAGES)
  assert.deepEqual(manifest.languages, LANGS)
  for (const p of PAGES) for (const l of LANGS) {
    const e = manifest.pages.find((x) => x.name === p).files[l]
    const html = read(p, l)
    assert.equal(e.sha256, createHash('sha256').update(html).digest('hex'), `${p}.${l} hash`)
    assert.ok(html.includes(`<html lang="${l}"`), `${p}.${l} lang`)
  }
  assert.equal(readdirSync(dist).filter((f) => f.endsWith('.html')).length, PAGES.length * LANGS.length)
})

test('each page is smaller than 30 KB and carries every placeholder', () => {
  for (const p of PAGES) for (const l of LANGS) {
    const html = read(p, l)
    assert.ok(Buffer.byteLength(html) < 30 * 1024, `${p}.${l} is ${Buffer.byteLength(html)} bytes`)
    for (const ph of PLACEHOLDERS) assert.ok(html.includes(ph), `${p}.${l} lacks ${ph}`)
    assert.ok(html.includes('<!--panel-->') && html.includes('<!--/panel-->'))
    assert.ok(!html.includes('@@'), `${p}.${l} has an unreplaced token`)
  }
})

test('no external requests, no scripts, no event handlers', () => {
  for (const p of PAGES) for (const l of LANGS) {
    const html = read(p, l).replace('{{panelUrl}}', '')
    assert.ok(!/https?:\/\//i.test(html), `${p}.${l} contains an absolute URL`)
    assert.ok(!/\/\/[a-z0-9.-]+\.[a-z]{2,}/i.test(html.replace(/<!--[\s\S]*?-->/g, '')), `${p}.${l} protocol-relative URL`)
    assert.ok(!/<script|<link|<iframe|<img|<object|<embed|@import|url\(|\son[a-z]+=/i.test(html), `${p}.${l} loads or runs something`)
  }
})

test('the pages are localised and the empty page speaks to the owner without internals', () => {
  assert.match(read('empty-site', 'de'), /Diese Website ist bereit/)
  assert.match(read('error-502', 'de'), /Die Website antwortet gerade nicht/)
  assert.notEqual(read('empty-site', 'de'), read('empty-site', 'en'))
  for (const l of LANGS) assert.ok(!/\/srv\/|\/var\/|version|c-[0-9a-z]{26}/i.test(read('empty-site', l).replace(/<style>[\s\S]*?<\/style>/, '')))
})

test('status codes and retry hints follow the contract', () => {
  const by = Object.fromEntries(manifest.pages.map((p) => [p.name, p]))
  assert.equal(by['empty-site'].status, 200)
  assert.equal(by['error-502'].status, 502)
  for (const n of ['maintenance', 'service-stopped', 'suspended']) { assert.equal(by[n].status, 503); assert.ok(by[n].retryAfter > 0) }
})

test('rendering fills and escapes values, strips the panel block, applies branding with AA contrast', () => {
  const html = read('empty-site', 'de')
  const out = render(html, { hostname: '<b>x</b>.de', panelUrl: 'https://panel.example/', productName: 'Acme & Co', accent: '#ff3366', customText: 'Zeile 1\n<script>', theme: 'dark' }, brand)
  assert.ok(out.includes('&lt;b&gt;x&lt;/b&gt;.de') && !out.includes('<b>x</b>'))
  assert.ok(out.includes('Acme &amp; Co') && out.includes('href="https://panel.example/"'))
  assert.ok(out.includes('Zeile 1<br>&lt;script&gt;') && !out.includes('<script>'))
  assert.ok(out.includes('--accent:#ff3366') && out.includes('data-theme="dark"'))
  assert.ok(!/\{\{/.test(out))
  assert.ok(!render(html, { panelUrl: null }, brand).includes('class="owner"'))
  assert.ok(render(html, {}, brand).includes('{{hostname}}'), 'untouched placeholder stays for the edge')
  for (const c of ['#ffff00', '#808080', '#2459d1', '#000000', '#7a7a7a']) {
    const on = /--on-accent:(#\w+)/.exec(brandCss(c))[1]
    assert.ok(contrast(c, on) >= 4.5, `${c} on ${on}`)
  }
  assert.equal(brandCss('red'), '')
})

test('default theme colours meet AA', () => {
  const pairs = [['#596377', '#ffffff'], ['#465064', '#eff2f6'], ['#111722', '#ffffff'], ['#ffffff', '#2459d1'], ['#8f9cb2', '#0d1420'], ['#aeb9cc', '#121b2a'], ['#03121b', '#1fb6ec'], ['#e9eef7', '#0d1420']]
  for (const [a, b] of pairs) assert.ok(contrast(a, b) >= 4.5, `${a} on ${b}: ${contrast(a, b).toFixed(2)}`)
})
