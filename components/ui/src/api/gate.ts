import { shallowRef } from 'vue'
import type { components } from './schema'

/**
 * Prompts that block an API call until the person confirmed again (`x-reauth`) or signed a second time (`x-approval`).
 * The dialogs (ReauthDialog, ApprovalDialog) live in the app shell and answer these requests; this module only
 * holds the state so that the HTTP client and the dialogs stay decoupled.
 */

export type ApprovalAssertion = components['schemas']['ApprovalAssertion']
export type ApprovalTarget = components['schemas']['ApprovalChallengeInput']['target']
export type ApprovalEnvelope = components['schemas']['ApprovalEnvelope']

/**
 * The text the approval page of nexusd hands out (JSON with the fields of nexusd's `approval`) as `ApprovalEnvelope`,
 * with nonce and notAfter taken from OUR challenge (nexusd checks them against the signature anyway). Null if it is not complete.
 */
export function envelopeFromPage(text: string, nonce: string, notAfter: string): ApprovalEnvelope | null {
  let env: unknown
  try { env = JSON.parse(text.trim()) } catch { return null }
  if (typeof env !== 'object' || env === null) return null
  const e = env as Record<string, unknown>
  const fields = ['credentialId', 'clientDataJSON', 'authenticatorData', 'signature'] as const
  if (fields.some((f) => typeof e[f] !== 'string' || e[f] === '')) return null
  return {
    type: 'webauthn', credentialId: e.credentialId as string, clientDataJSON: e.clientDataJSON as string,
    authenticatorData: e.authenticatorData as string, signature: e.signature as string, nonce, notAfter,
  }
}

// ── Reauth token (X-Nexus-Reauth) ────────────────────────────────────────────────────────────────

let reauthToken: { token: string; expiresAt: number } | null = null

/** Valid reauth token (5 minutes, reusable) or null. */
export function currentReauthToken(now = Date.now()): string | null {
  if (reauthToken && reauthToken.expiresAt - 5_000 > now) return reauthToken.token
  reauthToken = null
  return null
}

export function storeReauthToken(token: string, expiresAt: string) {
  reauthToken = { token, expiresAt: Date.parse(expiresAt) || Date.now() + 5 * 60_000 }
}

export function forgetReauthToken() { reauthToken = null }

export interface ReauthPrompt { settle: (token: string | null) => void }
export const reauthPrompt = shallowRef<ReauthPrompt | null>(null)
let reauthInFlight: Promise<string | null> | null = null

/** Opens the ReauthDialog (once, concurrent callers share it); resolves with a token or null when dismissed. */
export function requestReauth(): Promise<string | null> {
  const cached = currentReauthToken()
  if (cached) return Promise.resolve(cached)
  reauthInFlight ??= new Promise<string | null>((resolve) => {
    reauthPrompt.value = {
      settle: (token) => { reauthPrompt.value = null; reauthInFlight = null; resolve(token) },
    }
  })
  return reauthInFlight
}

// ── Approval (second signature) ──────────────────────────────────────────────────────────────────

export interface ApprovalRequestState { op: string; target: ApprovalTarget; step?: { n: number; of: number }; settle: (a: ApprovalAssertion | null) => void }
export const approvalPrompt = shallowRef<ApprovalRequestState | null>(null)

/** Opens the ApprovalDialog; resolves with the assertion for `approval` in the confirm body, or null when dismissed. */
export function requestApproval(op: string, target: ApprovalTarget, step?: { n: number; of: number }): Promise<ApprovalAssertion | null> {
  return new Promise((resolve) => {
    approvalPrompt.value = { op, target, step, settle: (a) => { approvalPrompt.value = null; resolve(a) } }
  })
}
