import { ref } from 'vue'
import { api, ApiError, errorMessage, unwrap } from '@/composables/useApi'
import { jobSecrets, useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { i18n } from '@/i18n'
import { safeWebmailUrl } from '@/utils/mail'
import type { Job } from '@/api/types'

/** One-time password / app password of a finished job: shown exactly once in the shared secret dialog. */
export function showJobSecrets(job: Job, title: string) {
  const s = jobSecrets(job)
  if (!s) return
  const t = i18n.global.t
  const named = Object.fromEntries(Object.entries(s).map(([k, v]) => [k === 'password' ? t('mail.password.label') : k, v]))
  useDialogs().showSecrets({ title, secrets: named, text: t('mail.onetime_password.note') })
}

/** Opens Webmail for a mailbox through a single-use address (valid for 120 seconds). */
export function useWebmail(domainId: () => string) {
  const { push } = useToasts()
  const busy = ref(false)
  /** true after an answer with `devNotice`: Webmail only runs on the real server */
  const devNotice = ref(false)

  async function open(mailboxId: string): Promise<void> {
    busy.value = true
    devNotice.value = false
    const t = i18n.global.t
    try {
      const s = await unwrap(api.POST('/mail/domains/{mailDomainId}/mailboxes/{mailboxId}/webmail-session', { params: { path: { mailDomainId: domainId(), mailboxId } } }))
      if (s.devNotice) { devNotice.value = true; return }
      const url = safeWebmailUrl(s.url)
      if (url === null) throw new Error('unexpected address')
      window.open(url, '_blank', 'noopener,noreferrer')
    } catch (e) {
      if (e instanceof ApiError && e.problem.status === 409 && e.problem.code === 'mail.webmail_disabled') push(t('mail.webmail.disabled'), 'danger')
      else push(e instanceof Error && !(e instanceof ApiError) ? t('error.network') : errorMessage(e), 'danger')
    } finally {
      busy.value = false
    }
  }
  return { open, busy, devNotice }
}
