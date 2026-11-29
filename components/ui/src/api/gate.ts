import { shallowRef } from 'vue'
import type { components } from './schema'

/**
 * Prompts that block an API call until the person confirmed again (`x-reauth`) or signed a second time (`x-approval`).
 * The dialogs (ReauthDialog, ApprovalDialog) live in the app shell and answer these requests; this module only
 * holds the state so that the HTTP client and the dialogs stay decoupled.
 */

export type ApprovalAssertion = components['schemas']['ApprovalAssertion']
export type ApprovalTarget = NonNullable<components['schemas']['ApprovalChallengeInput']['target']>
export type ApprovalEnvelope = components['schemas']['ApprovalEnvelope']

/**
 * The text the approval page of nexusd hands out (JSON with the fields of nexusd's `approval`) as `ApprovalEnvelope`,
 * with nonce and notAfter taken from OUR challenge (nexusd checks them against the signature anyway). Null if it is not complete.
 */
export function envelopeFromPage(text: string, nonce: string, notAfter: string): ApprovalEnvelope | null {
  let env: unknown
  try { env = JSON.parse(text.trim()) } catch { return null }
  return envelopeFromObject(env, nonce, notAfter)
}

/** Type of the message the approval page of nexusd posts to its opener (`window.opener.postMessage`). */
export const APPROVAL_MESSAGE_TYPE = 'opennexus.approval'

/**
 * The envelope of a `message` event from the approval page, or null. Accepts only the configured approval origin (and, when we know the
 * window we opened, only that window), exactly the message shape `{ type, envelope }` and a complete envelope; nonce and notAfter come from OUR challenge.
 */
export function envelopeFromMessage(ev: { origin: string; source?: unknown; data: unknown }, approvalOrigin: string, nonce: string, notAfter: string, opened?: unknown): ApprovalEnvelope | null {
  if (!approvalOrigin || ev.origin !== approvalOrigin) return null
  if (opened && ev.source !== opened) return null
  const d = ev.data
  if (typeof d !== 'object' || d === null || (d as Record<string, unknown>).type !== APPROVAL_MESSAGE_TYPE) return null
  return envelopeFromObject((d as Record<string, unknown>).envelope, nonce, notAfter)
}

function envelopeFromObject(env: unknown, nonce: string, notAfter: string): ApprovalEnvelope | null {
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

export interface ReauthPrompt {
  settle: (token: string | null) => void
  /** the deletion policy of the operator demands a passkey: password and code do not count (server: `403 auth.passkey_required`) */
  passkeyOnly?: boolean
}
export const reauthPrompt = shallowRef<ReauthPrompt | null>(null)
let reauthInFlight: Promise<string | null> | null = null

/**
 * Opens the ReauthDialog (once, concurrent callers share it); resolves with a token or null when dismissed.
 * `passkeyOnly`: the cached token (a password proof) is not good enough and is dropped, the dialog offers the passkey only.
 */
export function requestReauth(opts: { passkeyOnly?: boolean } = {}): Promise<string | null> {
  if (opts.passkeyOnly) forgetReauthToken()
  const cached = currentReauthToken()
  if (cached) return Promise.resolve(cached)
  reauthInFlight ??= new Promise<string | null>((resolve) => {
    reauthPrompt.value = {
      passkeyOnly: opts.passkeyOnly === true,
      settle: (token) => { reauthPrompt.value = null; reauthInFlight = null; resolve(token) },
    }
  })
  return reauthInFlight
}

// ── Approval (second signature) ──────────────────────────────────────────────────────────────────

/** `unsupported`: the server cannot make one signature for these cells (several servers, approval page of nexusd): sign per cell instead. */
export type ApprovalOutcome = ApprovalAssertion | null | 'unsupported'

export interface ApprovalRequestState {
  /** changes with every request: the dialog is recreated for each (several signatures in a row) */
  id: number
  op: string
  target: ApprovalTarget
  /** one signature for all of these cells (batch approval) */
  batch?: ApprovalTarget[]
  /** `server`: the node a batch signature is for ("Unterschrift n von m (Server X)") */
  step?: { n: number; of: number; server?: string }
  settle: (a: ApprovalOutcome) => void
}
let approvalSeq = 0
export const approvalPrompt = shallowRef<ApprovalRequestState | null>(null)

/** Opens the ApprovalDialog; resolves with the assertion for `approval` in the confirm body, or null when dismissed. */
export function requestApproval(op: string, target: ApprovalTarget, step?: { n: number; of: number; server?: string }): Promise<ApprovalAssertion | null> {
  return new Promise((resolve) => {
    approvalPrompt.value = { id: ++approvalSeq, op, target, step, settle: (a) => { approvalPrompt.value = null; resolve(a === 'unsupported' ? null : a) } }
  })
}

/** One signature for several cells of one server: the assertion for `approvals: [..]`, null when dismissed, 'unsupported' when it must be done per cell. */
export function requestBatchApproval(op: string, targets: ApprovalTarget[], step?: { n: number; of: number; server?: string }): Promise<ApprovalOutcome> {
  return new Promise((resolve) => {
    approvalPrompt.value = { id: ++approvalSeq, op, target: targets[0]!, batch: targets, step, settle: (a) => { approvalPrompt.value = null; resolve(a) } }
  })
}
