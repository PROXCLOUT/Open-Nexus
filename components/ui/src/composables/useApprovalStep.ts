import { computed, ref } from 'vue'
import { api } from '@/api/client'
import { envelopeFromPage, type ApprovalRequestState } from '@/api/gate'
import { ApiError, errorMessage, unwrap } from '@/composables/useApi'
import { usePasskeyStep } from '@/composables/usePasskeyStep'
import { i18n } from '@/i18n'
import { getAssertion, webauthnSupported } from '@/utils/webauthn'

/** Problems of a batch challenge after which the person signs once per cell instead. */
const BATCH_FALLBACK = ['approval.batch_unsupported', 'approval.batch_multi_node']

/**
 * The logic of the ApprovalDialog (second signature, N5): make the challenge, let the passkey sign it (one signature for all cells
 * when `request.batch` is set), or hand out the link to the approval page of nexusd. The dialog only shows this state.
 */
export function useApprovalStep(request: ApprovalRequestState) {
  const passkey = usePasskeyStep()
  const t = (key: string) => i18n.global.t(key) as string
  const busy = ref(false)
  const apiError = ref('')
  const supported = webauthnSupported()
  const page = ref<{ url: string; optionsId: string; nonce: string; notAfter: string } | null>(null)
  const pasted = ref('')
  const attempted = ref(false)

  /** the problem to show: of the passkey step or of the server */
  const error = computed(() => passkey.error.value || apiError.value)
  const waiting = computed(() => passkey.pending.value)
  /** after a failed attempt the button says "try again" */
  const retry = computed(() => attempted.value && error.value !== '')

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
      if (request.batch) { request.settle('unsupported'); return } // the approval page of nexusd signs one cell at a time
      page.value = { url: ch.approvalUrl, optionsId: ch.optionsId, nonce: ch.nonce, notAfter: ch.expiresAt }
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
    request.settle({ optionsId: p.optionsId, envelope, nonce: p.nonce, notAfter: p.notAfter })
  }

  /** Closed by the person: stop waiting for the browser and report "dismissed". */
  function dismiss() {
    passkey.cancel()
    request.settle(null)
  }

  return { busy, waiting, error, retry, supported, page, pasted, sign, submitEnvelope, dismiss, cancel: passkey.cancel }
}
