#!/usr/bin/env node
// Generates components/control-plane/src/System/Settings/SectionDefinitions.php from the Settings* schemas of contracts/openapi.yaml.
// Same leaf rules as components/ui/src/tests/settings.test.ts: objects recurse, lists/scalars/secrets are leaves, readOnly is skipped.
import { createRequire } from 'node:module'
import { readFileSync, writeFileSync } from 'node:fs'
import { dirname, join } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = join(dirname(fileURLToPath(import.meta.url)), '..')
const yaml = createRequire(join(root, 'components/ui/package.json'))('js-yaml')
const spec = yaml.load(readFileSync(join(root, 'contracts/openapi.yaml'), 'utf8'))
const schemas = spec.components.schemas

/** section id => schema name */
const SECTIONS = {
  general: 'SettingsGeneral', customerDefaults: 'SettingsCustomerDefaults', hostingDefaults: 'SettingsHostingDefaults', dns: 'SettingsDns', mail: 'SettingsMail',
  backups: 'SettingsBackups', security: 'SettingsSecurity', notifications: 'SettingsNotifications', updates: 'SettingsUpdates', store: 'SettingsStore', legal: 'SettingsLegal',
  capacity: 'SettingsCapacity', monitoring: 'SettingsMonitoring', waf: 'SettingsWaf', intrusionPrevention: 'SettingsIntrusionPrevention', malware: 'SettingsMalware',
  ai: 'SettingsAi', deletion: 'SettingsDeletion',
}
const KEYS = { capacity: 'settings.capacity', monitoring: 'monitoring' }
/** Changes of these fields need the re-authentication (contract: panel hostname, SMTP, security, signup, store, retention) */
const REAUTH = [/^general\.panelHostname$/, /^general\.singleOwnerMode$/, /^mail\./, /^security\./, /^customerDefaults\.selfServiceSignup$/, /^store\./, /^legal\./, /^capacity\./, /^deletion\./]
const NEW_ONLY = [/^hostingDefaults\./, /^customerDefaults\.default/, /^backups\./, /^legal\.pendingDeletionGraceDays$/, /^notifications\.default/]

const deref = (n) => (n && typeof n.$ref === 'string' ? deref(schemas[n.$ref.split('/').pop()]) : n)
const nonNull = (n) => (Array.isArray(n.oneOf) ? deref(n.oneOf.find((x) => x.type !== 'null')) : n)
const types = (n) => (Array.isArray(n.type) ? n.type : [n.type])

function fieldOf(section, path, raw) {
  const n = nonNull(deref(raw))
  const ts = types(n).filter((t) => t !== 'null')
  const nullable = types(n).includes('null') || (Array.isArray(raw.oneOf) && raw.oneOf.some((x) => x.type === 'null'))
  const f = { path, type: 'string', nullable }
  const refName = typeof raw.$ref === 'string' ? raw.$ref.split('/').pop() : ''
  if (raw.writeOnly) f.type = 'secret'
  else if (refName === 'Locale') { f.type = 'locale'; f.options = n.enum; f.default = 'de' }
  else if (n.enum) { f.type = 'enum'; f.options = n.enum }
  else if (ts[0] === 'boolean') f.type = 'boolean'
  else if (ts[0] === 'integer') f.type = 'integer'
  else if (ts[0] === 'number') f.type = 'number'
  else if (ts[0] === 'array') {
    const item = nonNull(deref(n.items ?? {}))
    f.type = path.endsWith('Allowlist') ? 'cidr_list' : item.type === 'object' ? 'object_list' : 'list'
  } else if (refName === 'Hostname') f.type = 'hostname'
  else if (n.format === 'email') f.type = 'email'
  else if (/\[01\]\\d\|2\[0-3\]/.test(n.pattern ?? '')) f.type = 'time'
  else if (path.endsWith('imezone')) f.type = 'timezone'
  else if (path.endsWith('accentColor')) f.type = 'color'
  else if (/(Url|url)$/.test(path) && path !== 'branding.supportContact.url') f.type = 'url'
  if (n.minimum !== undefined) f.min = n.minimum
  if (n.maximum !== undefined) f.max = n.maximum
  if (n.maxLength !== undefined) f.maxLength = n.maxLength
  if (n.minLength !== undefined) f.minLength = n.minLength
  if (n.pattern !== undefined && f.type !== 'time') f.pattern = n.pattern
  if (n.maxItems !== undefined) f.maxItems = n.maxItems
  const def = raw.default ?? n.default
  if (def !== undefined || f.type !== 'locale') f.default = def === undefined ? null : def
  if (f.type === 'enum' && f.default === null && !nullable) f.default = f.options[0]
  if (REAUTH.some((r) => r.test(`${section}.${path}`))) f.reauth = true
  if (NEW_ONLY.some((r) => r.test(`${section}.${path}`))) f.appliesTo = 'new_only'
  if (f.type === 'secret') f.secret = true
  return f
}

function leaves(section, schema, prefix = '') {
  const out = []
  for (const [key, raw] of Object.entries(schema.properties ?? {})) {
    const n = nonNull(deref(raw))
    if (n.readOnly || raw.readOnly) continue
    const path = prefix + key
    if (n.properties && n.type === 'object' && !raw.writeOnly) out.push(...leaves(section, n, `${path}.`))
    else out.push(fieldOf(section, path, raw))
  }
  return out
}

const php = (v, ind = 0) => {
  const pad = '    '.repeat(ind + 1)
  const end = '    '.repeat(ind)
  if (v === null) return 'null'
  if (typeof v === 'boolean') return v ? 'true' : 'false'
  if (typeof v === 'number') return String(v)
  if (typeof v === 'string') return `'${v.replace(/\\/g, '\\\\').replace(/'/g, "\\'")}'`
  if (Array.isArray(v)) return v.length === 0 ? '[]' : v.every((x) => typeof x !== 'object' || x === null) && v.length < 12 ? `[${v.map((x) => php(x)).join(', ')}]` : `[\n${v.map((x) => `${pad}${php(x, ind + 1)},`).join('\n')}\n${end}]`
  return `[\n${Object.entries(v).map(([k, x]) => `${pad}'${k}' => ${php(x, ind + 1)},`).join('\n')}\n${end}]`
}

const out = {}
for (const [id, name] of Object.entries(SECTIONS)) {
  const fields = leaves(id, schemas[name])
  out[id] = { key: KEYS[id] ?? `settings.${id}`, fields: fields.map((f) => { const { nullable, ...rest } = f; return nullable ? { ...rest, nullable: true } : rest }) }
}

const body = `<?php

declare(strict_types=1);

namespace App\\System\\Settings;

/**
 * GENERATED by scripts/gen-settings-defs.mjs from the Settings* schemas of contracts/openapi.yaml (do not edit; run \`node scripts/gen-settings-defs.mjs\`).
 * Per section: storage key and the leaf fields (type, bounds, default, options, flags). Texts are i18n keys derived from the path.
 */
final class SectionDefinitions
{
    public const SECTIONS = ${php(out, 1)};
}
`
writeFileSync(join(root, 'components/control-plane/src/System/Settings/SectionDefinitions.php'), body)
console.log('sections:', Object.entries(out).map(([k, v]) => `${k}=${v.fields.length}`).join(' '))
