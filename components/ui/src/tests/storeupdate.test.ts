import { describe, expect, it } from 'vitest'
import { readFileSync, readdirSync } from 'node:fs'
import { join } from 'node:path'
import { canConfirmUpdate, overviewState, showCard, typedInputs, updateAction, updateBody } from '../utils/storeUpdate'

const base = { updateAvailable: true }

describe('what is offered for a service from a Store template', () => {
  it('update in place, or reinstall next to the old service when the stack changed or there is no update script', () => {
    expect(updateAction({ ...base })).toBe('update')
    expect(updateAction({ ...base, blocked: 'stack_changed' })).toBe('reinstall')
    expect(updateAction({ ...base, blocked: 'no_update_script' })).toBe('reinstall')
  })

  it('nothing when up to date, nothing for the old service once its successor runs, nothing for other services', () => {
    expect(updateAction({ updateAvailable: false })).toBe('none')
    expect(updateAction({ ...base, replacedBy: { id: 'S2', name: 'kiwi-2' } })).toBe('none')
    expect(updateAction(null)).toBe('none')
    expect(updateAction(undefined)).toBe('none')
  })

  it('the card shows an update, the failure of the last one (with its snapshot) or the successor, otherwise it stays away', () => {
    expect(showCard({ ...base })).toBe(true)
    expect(showCard({ updateAvailable: false, lastFailure: { backupId: 'B1', jobId: 'J1' } })).toBe(true)
    expect(showCard({ updateAvailable: false, replacedBy: { id: 'S2', name: 'kiwi-2' } })).toBe(true)
    expect(showCard({ updateAvailable: false })).toBe(false)
    expect(showCard(undefined)).toBe(false)
  })
})

describe('what is typed for an update', () => {
  it('sends only what was typed: an empty field means "use the stored value"', () => {
    expect(typedInputs({ GITHUB_TOKEN: ' github_pat_x ', SITE_TITLE: '', OTHER: '   ', GONE: undefined })).toEqual({ GITHUB_TOKEN: ' github_pat_x ' })
    expect(updateBody(false, { GITHUB_TOKEN: '' }, false)).toEqual({ confirm: false, inputs: {} })
  })

  it('consent to new rights and network targets travels with the confirmation', () => {
    expect(updateBody(true, { A: 'x' }, true, { permissions: ['p'], egress: ['registry.npmjs.org:443'] })).toEqual({ confirm: true, inputs: { A: 'x' }, acceptPermissions: ['p'], acceptEgress: ['registry.npmjs.org:443'] })
    expect(updateBody(true, { A: 'x' }, false, { permissions: ['p'] })).toEqual({ confirm: true, inputs: { A: 'x' } })
  })

  const ask = [{ key: 'GITHUB_TOKEN', required: true, stored: false }, { key: 'COMPOSER_TOKEN', required: false, stored: true }]
  it('cannot be confirmed while a required secret is missing, a right is not consented to, or the plan is blocked', () => {
    expect(canConfirmUpdate(ask, {}, [], false, false)).toBe(false)
    expect(canConfirmUpdate(ask, { GITHUB_TOKEN: '  ' }, [], false, false)).toBe(false)
    expect(canConfirmUpdate(ask, { GITHUB_TOKEN: 'tok' }, [], false, false)).toBe(true)
    expect(canConfirmUpdate(ask, { GITHUB_TOKEN: 'tok' }, ['registry.npmjs.org:443'], false, false)).toBe(false)
    expect(canConfirmUpdate(ask, { GITHUB_TOKEN: 'tok' }, ['registry.npmjs.org:443'], true, false)).toBe(true)
    expect(canConfirmUpdate(ask, { GITHUB_TOKEN: 'tok' }, [], false, true)).toBe(false)
    expect(canConfirmUpdate([{ key: 'T', required: false, stored: true }], {}, [], false, false)).toBe(true) // stored secret: leave empty
  })
})

describe('the operator overview', () => {
  it('names the state of every service: ready, stack changed, no update script, failed, successor running', () => {
    expect(overviewState({ ...base })).toEqual({ tone: 'ok', key: 'storeupdate.overview.state_ready' })
    expect(overviewState({ ...base, blocked: 'stack_changed' })).toEqual({ tone: 'warn', key: 'storeupdate.overview.state_stack' })
    expect(overviewState({ ...base, blocked: 'no_update_script' }).key).toBe('storeupdate.overview.state_script')
    expect(overviewState({ ...base, lastFailure: { backupId: 'B' } })).toEqual({ tone: 'danger', key: 'storeupdate.overview.state_failed' })
    expect(overviewState({ ...base, blocked: 'stack_changed', replacedBy: { id: 'S2', name: 'kiwi-2' } })).toEqual({ tone: 'info', key: 'storeupdate.overview.state_replaced', name: 'kiwi-2' })
  })
})

describe('texts', () => {
  it('every plan step and error of the update exists in all four languages with the same parameters', () => {
    const dir = join(__dirname, '..', 'i18n', 'parts')
    const load = (lang: string): Record<string, string> => Object.assign({}, ...readdirSync(dir).filter((f) => f.endsWith(`.${lang}.json`)).map((f) => JSON.parse(readFileSync(join(dir, f), 'utf8'))))
    const langs = Object.fromEntries(['de', 'en', 'fr', 'es'].map((l) => [l, load(l)]))
    const keys = ['plan.store_update_versions', 'plan.store_update_notes', 'plan.store_update_snapshot', 'plan.store_update_script', 'plan.store_update_healthcheck', 'plan.store_update_inputs', 'plan.store_update_rollback',
      'plan.store_update_blocked_stack', 'plan.store_update_blocked_script', 'plan.store_update_reinstall', 'plan.store_reinstall_keep_old', 'plan.store_reinstall_script', 'plan.store_reinstall_then_delete',
      'store.update_requires_reinstall', 'store.update_failed', 'store.up_to_date', 'store.not_updatable', 'store.already_reinstalled', 'auth.passkey_required', 'storeupdate.badge', 'storeupdate.update', 'storeupdate.reinstall']
    const params = (s: string) => [...s.matchAll(/\{(\w+)\}/g)].map((m) => m[1]).sort().join(',')
    for (const k of keys) {
      for (const l of Object.keys(langs)) expect(langs[l]![k], `${l} ${k}`).toBeTruthy()
      expect(new Set(Object.values(langs).map((m) => params(m[k]!))).size, k).toBe(1)
    }
  })
})
