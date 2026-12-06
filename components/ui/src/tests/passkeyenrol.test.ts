import { describe, expect, it } from 'vitest'
import router from '@/router.ts?raw'
import login from '@/views/LoginView.vue?raw'
import view from '@/views/PasskeyEnrolView.vue?raw'
import { i18n, setLocale } from '../i18n'

// Mandatory operator passkey (HP-10): the server blocks everything else; the panel sends the operator to the enrolment page and explains why.
describe('operator passkey enrolment', () => {
  it('the router sends an operator without a passkey to the enrolment page and nowhere else', () => {
    expect(router).toMatch(/path: '\/enrol-passkey'/)
    expect(router).toMatch(/passkeyEnrolmentRequired === true/)
    expect(router).toMatch(/to\.path !== '\/enrol-passkey'\) return '\/enrol-passkey'/)
    expect(router).toMatch(/!enrol && to\.path === '\/enrol-passkey'\) return '\/'/)
  })

  it('the page registers the passkey through the API and offers to sign out', () => {
    expect(view).toMatch(/api\.POST\('\/me\/passkeys\/options'\)/)
    expect(view).toMatch(/api\.POST\('\/me\/passkeys'/)
    expect(view).toMatch(/ReauthDialog/)
    expect(view).toMatch(/enrol\.logout/)
  })

  it('the login screen explains the two jobs of a passkey', () => {
    expect(login).toMatch(/data-test="passkey-roles"/)
  })

  it.each(['de', 'en', 'fr', 'es'] as const)('has all texts in %s', async (lang) => {
    await setLocale(lang)
    for (const k of ['enrol.title', 'enrol.why', 'enrol.step_name', 'enrol.step_browser', 'enrol.step_done', 'enrol.roles', 'enrol.submit', 'enrol.logout', 'auth.passkey_roles', 'auth.passkey_enrolment_required', 'auth.operator_passkey_required']) {
      expect(i18n.global.te(k), `${lang}: ${k}`).toBe(true)
    }
    await setLocale('de')
  }, 30_000)
})
