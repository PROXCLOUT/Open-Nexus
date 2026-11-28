import { ref } from 'vue'
import { i18n } from '@/i18n'
import { passkeyErrorKind } from '@/utils/webauthn'

/**
 * One passkey prompt as a UI state: `pending` while the browser waits for the person ("Warte auf deinen Passkey …"), a specific
 * message per failure (cancelled / timed out, wrong domain, already registered, unknown with name and message) and a way to cancel.
 * Found on the real host: after entering the PIN "nothing happened" because the dialog showed no state at all.
 */
export function usePasskeyStep() {
  const t = (key: string, params?: Record<string, unknown>) => i18n.global.t(key, params ?? {}) as string
  const pending = ref(false)
  const failed = ref(false)
  const error = ref('')
  let controller: AbortController | null = null

  /** Runs `fn` with an abort signal; resolves with its value or `undefined` after showing the error. */
  async function run<T>(fn: (signal: AbortSignal) => Promise<T>): Promise<T | undefined> {
    controller?.abort()
    const mine = (controller = new AbortController())
    pending.value = true
    failed.value = false
    error.value = ''
    try {
      return await fn(mine.signal)
    } catch (e) {
      if (controller !== mine) return undefined // replaced by a newer attempt or dialog closed
      failed.value = true
      error.value = describe(e)
      return undefined
    } finally {
      if (controller === mine) pending.value = false
    }
  }

  function describe(e: unknown): string {
    const kind = passkeyErrorKind(e)
    if (kind !== 'unknown') return t(`passkey.error.${kind}`)
    const x = e as { name?: string; message?: string; title?: string } | null
    return t('passkey.error.unknown', { detail: [x?.name, x?.message ?? x?.title].filter(Boolean).join(': ') || String(e) })
  }

  /** The dialog was closed: stop waiting for the browser (the dialog calls this when it goes away). */
  function cancel() {
    const c = controller
    controller = null
    c?.abort()
  }

  return { pending, failed, error, run, cancel, describe }
}
