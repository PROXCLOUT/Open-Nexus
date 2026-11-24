#!/usr/bin/env node
// Builds the default pages: one file per page and language from a single template plus the strings.
//   node scripts/build-default-pages.mjs            writes components/default-pages/dist and the copy nexusd embeds
//   node scripts/build-default-pages.mjs --check    fails if the committed output differs (CI)
import { createHash } from 'node:crypto'
import { mkdirSync, readFileSync, writeFileSync, readdirSync, rmSync, existsSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const src = join(root, 'components/default-pages/src')
const targets = [join(root, 'components/default-pages/dist'), join(root, 'components/nexusd/internal/defaultpages/dist')]

const template = readFileSync(join(src, 'template.html'), 'utf8')
const logo = readFileSync(join(src, 'logo.svg'), 'utf8').trim()
const meta = JSON.parse(readFileSync(join(src, 'pages.json'), 'utf8'))
const strings = JSON.parse(readFileSync(join(src, 'strings.json'), 'utf8'))
const esc = (s) => s.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')
// Gaps between tags carry no meaning here; dropping them keeps each page well below the size limit.
const squash = (s) => s.replace(/>\s*\n\s*</g, '><').replace(/\n+/g, '\n')

const files = {}
const manifest = { languages: meta.languages, pages: [] }
for (const page of meta.pages) {
  const entry = { name: page.name, status: page.status, retryAfter: page.retryAfter, noindex: true, files: {} }
  for (const lang of meta.languages) {
    const s = strings.pages[page.name]?.[lang]
    const c = strings.common[lang]
    if (!s || !c) throw new Error(`missing strings: ${page.name}/${lang}`)
    const host = '<span class="host">{{hostname}}</span>'
    const values = {
      lang, icon: page.icon, title: esc(s.title), heading: esc(s.heading), lead: esc(s.lead).replace('{host}', host), hint: esc(s.hint),
      ownerLabel: esc(c.ownerLabel), panelLink: esc(c.panelLink), footer: esc(c.footer),
    }
    const html = squash(template.replace(/@@(\w+)@@/g, (_, k) => {
      if (!(k in values)) throw new Error(`unknown token @@${k}@@`)
      return values[k]
    }))
    const name = `${page.name}.${lang}.html`
    files[name] = html
    entry.files[lang] = { file: name, bytes: Buffer.byteLength(html), sha256: createHash('sha256').update(html).digest('hex') }
  }
  manifest.pages.push(entry)
}
files['manifest.json'] = JSON.stringify(manifest, null, 2) + '\n'
files['brand.json'] = JSON.stringify({ productName: meta.defaultBranding.productName, accent: null, logoSvg: logo }, null, 2) + '\n'

const check = process.argv.includes('--check')
let drift = false
for (const dir of targets) {
  if (check) {
    for (const [n, c] of Object.entries(files)) {
      if (!existsSync(join(dir, n)) || readFileSync(join(dir, n), 'utf8') !== c) { console.error(`out of date: ${join(dir, n)}`); drift = true }
    }
    continue
  }
  mkdirSync(dir, { recursive: true })
  for (const f of readdirSync(dir)) if (!(f in files)) rmSync(join(dir, f))
  for (const [n, c] of Object.entries(files)) writeFileSync(join(dir, n), c)
}
if (drift) process.exit(1)
console.log(`${check ? 'checked' : 'built'} ${Object.keys(files).length} files`)
