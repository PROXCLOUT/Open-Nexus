import type { S } from '@/api/types'

type Cert = Pick<S['Certificate'], 'status' | 'notAfter' | 'issuer'>

/** Days until the certificate expires (negative: already expired); null without an expiry date. */
export function certificateDays(c: Pick<Cert, 'notAfter'>, now = Date.now()): number | null {
  return c.notAfter ? Math.floor((Date.parse(c.notAfter) - now) / 86_400_000) : null
}

/** Colour of a certificate: failed/expired red, expiring within 14 days amber, issued green, everything else neutral. */
export function certificateTone(c: Cert, now = Date.now()): 'ok' | 'warn' | 'danger' | 'neutral' {
  if (c.status === 'failed' || c.status === 'expired') return 'danger'
  const days = certificateDays(c, now)
  if (c.status === 'issued') return days !== null && days < 14 ? 'warn' : 'ok'
  return c.status === 'renewing' ? 'warn' : 'neutral'
}

/** The platform renews its own ACME certificates; uploaded ones are renewed by hand (`409 certificate.not_renewable`). */
export function isRenewable(c: Pick<Cert, 'issuer' | 'status'>): boolean {
  return c.issuer !== 'custom' && c.status !== 'renewing' && c.status !== 'pending'
}
