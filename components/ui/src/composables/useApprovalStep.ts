import { computed, ref } from 'vue'
import { api } from '@/api/client'
import { envelopeFromMessage, envelopeFromPage, type ApprovalRequestState } from '@/api/gate'
import { ApiError, errorMessage, unwrap } from '@/composables/useApi'
import { usePasskeyStep } from '@/composables/usePasskeyStep'
import { i18n } from '@/i18n'
import { getAssertion, webauthnSupported } from '@/utils/webauthn'

/** Problems of a batch challenge after which the person signs once per cell instead. */
const BATCH_FALLBACK = ['approval.batch_unsupported', 'approval.batch_multi_node']

/** The link with the origin of this panel appended (nexusd's page only posts to a login origin it knows; this just picks among them). */
function withReturn(url: string): string {
  const origin = globalThis.window?.location?.origin
  return origin && origin !== 'null' ? `${url}&return=${encodeURIComponent(origin)}` : url
}

/**
 * The logic of the ApprovalDialog (second signature, N5): make the challenge, let the passkey sign it (one signature for all cells
 * when `request.batch` is set), or work with the approval page of nexusd: the page is opened in a popup and hands the envelope back by
 * `postMessage` (accepted only from the approval origin of the challenge); if the popup is blocked the person opens it by button, and
 * copy/paste of the envelope always stays possible. The dialog only shows this state.
 */
export function useApprovalStep(request: ApprovalRequestState) {
  const passkey = usePasskeyStep()
  const t = (key: string) => i18n.global.t(key) as string
  const busy = ref(false)
  const apiError = ref('')
  const supported = webauthnSupported()
  const page = ref<{ url: string; origin: string; optionsId: string; nonce: string; notAfter: string } | null>(null)
  const pasted = ref('')
  const attempted = ref(false)
  /** the popup could not be opened (blocker): show the button "Freigabeseite öffnen" */
  const popupBlocked = ref(false)
  /** the page handed the approval back by itself */
  const received = ref(false)
  let popup: Window | null = null
  let listening = false

  /** the problem to show: of the passkey step or of the server */
  const error = computed(() => passkey.error.value || apiError.value)
  const waiting = computed(() => passkey.pending.value)
  /** after a failed attempt the button says "try again" */
  const retry = computed(() => attempted.value && error.value !== '')

  /** Opens (or focuses) the approval page; must run in a click for the blocker to allow it. False if blocked. */
  function openPage(): boolean {
    const p = page.value
    if (!p || typeof globalThis.window?.open !== 'function') { popupBlocked.value = true; return false }
    // no `noopener`: the page needs `window.opener` to hand the approval back (it posts only to the login origin it knows)
    popup = window.open(withReturn(p.url), 'opennexus-approval', 'popup,width=560,height=760')
    popupBlocked.value = !popup
    return !!popup
  }

  function closePopup() {
    try { popup?.close() } catch { /* already gone */ }
    popup = null
  }

  /** A message from the approval page: only from its origin, only the exact shape; then the approval settles by itself. */
  function onMessage(ev: MessageEvent) {
    const p = page.value
    if (!p || received.value) return
    const envelope = envelopeFromMessage(ev, p.origin, p.nonce, p.notAfter, popup)
    if (!envelope) return
    received.value = true
    stopListening()
    closePopup()
    request.settle({ optionsId: p.optionsId, envelope, nonce: p.nonce, notAfter: p.notAfter })
  }

  function stopListening() {
    if (listening) { globalThis.window?.removeEventListener?.('message', onMessage); listening = false }
  }

  async function sign() {
    attempted.value = true
    apiError.value = ''
    busy.value = true
    let ch
    try {
      const body = request.batch ? { op: request.op, targets: request.batch.map((t) => ({ type: 'environment' as const, id: t.id })) } : { op: request.op, target: request.target }
      ch = await unwrap(api.POST('/auth/approval-challenge', { body }))
    } catch (e) {
      if (request.batch && e instanceof ApiError && BATCH_FALLBACK.includes(e.problem.code)) {
        request.settle('unsupported') // sign per cell
        return
      }
      apiError.value = errorMessage(e)
      return
    } finally {
      busy.value = false
    }
    if (ch.approvalUrl) {
      // the origin the page answers from: configured on the server, never taken from the message
      const origin = ch.approvalOrigin ?? new URL(ch.approvalUrl).origin
      page.value = { url: ch.approvalUrl, origin, optionsId: ch.optionsId, nonce: ch.nonce, notAfter: ch.expiresAt }
      if (!listening) { globalThis.window?.addEventListener?.('message', onMessage); listening = true }
      openPage()
      return
    }
    if (!supported) {
      apiError.value = t('approval.unsupported')
      return
    }
    const credential = await passkey.run((signal) => getAssertion(ch.publicKey, { signal }))
    if (credential) request.settle({ optionsId: ch.optionsId, credential, nonce: ch.nonce, notAfter: ch.expiresAt })
  }

  /** The text of the approval page is JSON with exactly the fields nexusd expects; anything else is refused here already. */
  function submitEnvelope() {
    apiError.value = ''
    const p = page.value
    if (!p) return
    const envelope = envelopeFromPage(pasted.value, p.nonce, p.notAfter)
    if (!envelope) {
      apiError.value = t('approval.page.invalid')
      return
    }
    stopListening()
    closePopup()
    request.settle({ optionsId: p.optionsId, envelope, nonce: p.nonce, notAfter: p.notAfter })
  }

  /** Closed by the person: stop waiting for the browser and report "dismissed". */
  function dismiss() {
    passkey.cancel()
    stopListening()
    closePopup()
    request.settle(null)
  }

  /** Dialog gone (also after settle): stop listening and waiting. */
  function cancel() {
    passkey.cancel()
    stopListening()
  }

  return { busy, waiting, error, retry, supported, page, pasted, popupBlocked, received, sign, openPage, onMessage, submitEnvelope, dismiss, cancel }
}
