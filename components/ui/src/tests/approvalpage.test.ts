import { describe, expect, it } from 'vitest'
import { envelopeFromPage } from '../api/gate'

// B-04: the approval page of nexusd hands the human a text; the panel only checks its shape and relays it.
const text = JSON.stringify({ type: 'webauthn', credentialId: 'cred', clientDataJSON: 'cd', authenticatorData: 'ad', signature: 'sig', nonce: 'FROM_PAGE', notAfter: 'x' })

describe('envelopeFromPage', () => {
  it('takes the signature fields of the page and nonce/notAfter of our own challenge', () => {
    expect(envelopeFromPage(`  ${text}\n`, 'N', '2026-11-24T12:00:00Z')).toEqual({
      type: 'webauthn', credentialId: 'cred', clientDataJSON: 'cd', authenticatorData: 'ad', signature: 'sig', nonce: 'N', notAfter: '2026-11-24T12:00:00Z',
    })
  })
  it('refuses incomplete or foreign text', () => {
    for (const bad of ['', 'not json', '[]', 'null', '{"credentialId":"c"}', JSON.stringify({ credentialId: 'c', clientDataJSON: 'a', authenticatorData: 'b', signature: '' }),
      JSON.stringify({ credentialId: 1, clientDataJSON: 'a', authenticatorData: 'b', signature: 'c' })]) {
      expect(envelopeFromPage(bad, 'N', 'T')).toBeNull()
    }
  })
})
