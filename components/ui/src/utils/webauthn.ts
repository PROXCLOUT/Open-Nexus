import type { components } from '@/api/schema'

type S = components['schemas']

/** Base64url (without padding) helpers for the WebAuthn JSON format of the API. */
export function b64urlToBytes(value: string): Uint8Array<ArrayBuffer> {
  const pad = '='.repeat((4 - (value.length % 4)) % 4)
  const bin = atob((value + pad).replace(/-/g, '+').replace(/_/g, '/'))
  const out = new Uint8Array(new ArrayBuffer(bin.length))
  for (let i = 0; i < bin.length; i++) out[i] = bin.charCodeAt(i)
  return out
}

export function bytesToB64url(buf: ArrayBuffer | Uint8Array): string {
  const bytes = buf instanceof Uint8Array ? buf : new Uint8Array(buf)
  let bin = ''
  for (const b of bytes) bin += String.fromCharCode(b)
  return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '')
}

export function webauthnSupported(): boolean {
  return typeof window !== 'undefined' && !!window.PublicKeyCredential && !!navigator.credentials
}

type RequestOptions = S['PasskeyRequestOptions']['publicKey']
type CreationOptions = S['PasskeyCreationOptions']['publicKey']

function descriptors(list: RequestOptions['allowCredentials']): PublicKeyCredentialDescriptor[] | undefined {
  return list?.map((c) => ({ type: 'public-key', id: b64urlToBytes(c.id), transports: c.transports as AuthenticatorTransport[] | undefined }))
}

/** `navigator.credentials.get()` with the options of the API; returns the `AuthenticationResponseJSON`. */
export async function getAssertion(options: RequestOptions): Promise<S['AuthenticationResponseJSON']> {
  const cred = (await navigator.credentials.get({
    publicKey: {
      challenge: b64urlToBytes(options.challenge),
      timeout: options.timeout,
      rpId: options.rpId,
      allowCredentials: descriptors(options.allowCredentials),
      userVerification: options.userVerification ?? 'required',
    },
  })) as PublicKeyCredential | null
  if (!cred) throw new Error('webauthn cancelled')
  const r = cred.response as AuthenticatorAssertionResponse
  return {
    id: cred.id,
    rawId: bytesToB64url(cred.rawId),
    type: 'public-key',
    authenticatorAttachment: cred.authenticatorAttachment,
    response: {
      clientDataJSON: bytesToB64url(r.clientDataJSON),
      authenticatorData: bytesToB64url(r.authenticatorData),
      signature: bytesToB64url(r.signature),
      userHandle: r.userHandle ? bytesToB64url(r.userHandle) : null,
    },
    clientExtensionResults: cred.getClientExtensionResults() as Record<string, unknown>,
  }
}

/** `navigator.credentials.create()` with the options of the API; returns the `RegistrationResponseJSON`. */
export async function createCredential(options: CreationOptions): Promise<S['RegistrationResponseJSON']> {
  const cred = (await navigator.credentials.create({
    publicKey: {
      challenge: b64urlToBytes(options.challenge),
      rp: options.rp,
      user: { id: b64urlToBytes(options.user.id), name: options.user.name, displayName: options.user.displayName },
      pubKeyCredParams: options.pubKeyCredParams,
      timeout: options.timeout,
      excludeCredentials: descriptors(options.excludeCredentials),
      authenticatorSelection: options.authenticatorSelection,
      attestation: options.attestation ?? 'none',
    },
  })) as PublicKeyCredential | null
  if (!cred) throw new Error('webauthn cancelled')
  const r = cred.response as AuthenticatorAttestationResponse
  return {
    id: cred.id,
    rawId: bytesToB64url(cred.rawId),
    type: 'public-key',
    authenticatorAttachment: cred.authenticatorAttachment,
    response: {
      clientDataJSON: bytesToB64url(r.clientDataJSON),
      attestationObject: bytesToB64url(r.attestationObject),
      transports: r.getTransports?.() ?? [],
    },
    clientExtensionResults: cred.getClientExtensionResults() as Record<string, unknown>,
  }
}
