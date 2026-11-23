import { api, errorMessage, unwrap } from './useApi'
import { useToasts } from './useToasts'
import { i18n } from '@/i18n'
import type { Job } from '@/api/types'

/** Starts an asynchronous action, reports it honestly (accepted, then finished or failed) and calls `onDone` when the job ends. */
export function useJobAction() {
  const { push } = useToasts()
  const t = i18n.global.t
  const te = i18n.global.te

  async function run(start: () => Promise<unknown>, doneMessage: string, onDone?: (job: Job) => void) {
    try {
      const job = (await start()) as Job
      push(t('job.accepted'), 'info')
      for (let i = 0; i < 120; i++) {
        await new Promise((r) => setTimeout(r, 1500))
        const cur = await unwrap(api.GET('/jobs/{jobId}', { params: { path: { jobId: job.id } } }))
        if (cur.status === 'succeeded') { push(doneMessage); onDone?.(cur); return cur }
        if (cur.status === 'failed') {
          const code = cur.error?.code
          push(code && te(code) ? t(code, cur.error?.params ?? {}) : t('job.status.failed'), 'danger')
          onDone?.(cur)
          return cur
        }
      }
    } catch (e) {
      push(errorMessage(e), 'danger')
    }
  }
  return { run }
}
