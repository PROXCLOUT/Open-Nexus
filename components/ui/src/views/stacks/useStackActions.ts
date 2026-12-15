import { ref, type Ref } from 'vue'
import { useRouter } from 'vue-router'
import { i18n } from '@/i18n'
import { api, errorMessage, unwrap, type ConfirmRequest } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import type { ComposeStack, Job, Plan, StackRevision } from '@/api/types'
import { relabelRollback } from './stacks'

/**
 * Actions on one stack. Jobs that run quietly (inspect, control) show their progress through `jobId` (JobProgress in the view);
 * deploy, rollback and delete go through plan and confirm (nothing runs before the explicit confirmation).
 */
export function useStackActions(stack: Ref<ComposeStack | undefined>, reload: () => Promise<unknown> | unknown) {
  const { t } = i18n.global
  const { confirmPlan } = useDialogs()
  const { push } = useToasts()
  const router = useRouter()
  const jobId = ref('')
  const jobKind = ref<'inspect' | 'control' | ''>('')
  const busy = ref(false)
  const stackId = () => stack.value?.id ?? ''
  const path = () => ({ params: { path: { stackId: stackId() } } })

  async function start(kind: 'inspect' | 'control', request: () => Promise<unknown>) {
    busy.value = true
    try {
      const job = (await unwrap(request() as never)) as Job
      jobId.value = job.id
      jobKind.value = kind
    } catch (e) { push(errorMessage(e), 'danger') } finally { busy.value = false }
  }

  /** "Ref prüfen": for a tag pattern the concrete tag (or commit) is needed */
  const inspect = (ref?: string) => start('inspect', () => api.POST('/stacks/{stackId}/inspect', { ...path(), body: ref ? { ref } : {} }))
  const control = (action: 'start' | 'stop' | 'restart', composeService?: string) => start('control', () => api.POST('/stacks/{stackId}/control', { ...path(), body: { action, ...(composeService ? { composeService } : {}) } }))

  /** The job of `jobId` ended: the stack (status, inspection, diagnosis) is read again */
  function jobDone(job: Job) {
    jobId.value = ''
    const kind = jobKind.value
    jobKind.value = ''
    push(job.status === 'succeeded' ? t(kind === 'inspect' ? 'stacks.inspect.done' : 'stacks.control.done') : (job.error?.code && i18n.global.te(job.error.code) ? t(job.error.code, (job.error.params ?? {}) as Record<string, unknown>) : t('job.status.failed')), job.status === 'succeeded' ? 'ok' : 'danger')
    void reload()
  }

  /** Wraps a plan call: the rollback step gets its own text (see `relabelRollback`) */
  const withRollbackLabels = (request: ConfirmRequest): ConfirmRequest => async (confirm, approval, approvals) => {
    const res = await request(confirm, approval, approvals)
    const data = res.data as Plan | undefined
    return !confirm && data && Array.isArray(data.steps) ? { ...res, data: relabelRollback(data) } : res
  }

  function deploy() {
    const s = stack.value
    if (!s?.inspectedCommit) return
    const commit = s.inspectedCommit
    confirmPlan({
      title: t('stacks.deploy.title', { name: s.name }),
      request: (confirm) => api.POST('/stacks/{stackId}/deploy', { ...path(), body: confirm ? { confirm: true, commit } : {} }),
      onDone: () => { push(t('stacks.deploy.done')); void reload() },
    })
    // a failed job leaves the dialog open with the reason; the stack is read again once it is closed (the view polls)
  }

  function rollback(rev: StackRevision) {
    confirmPlan({
      title: t('stacks.rollback.title', { number: rev.number }),
      request: withRollbackLabels((confirm) => api.POST('/stacks/{stackId}/revisions/{revisionId}/rollback', { params: { path: { stackId: stackId(), revisionId: rev.id } }, body: { confirm } })),
      onDone: () => { push(t('stacks.rollback.done')); void reload() },
    })
  }

  function remove(opts: { purgeData: boolean; confirmName: string }) {
    const s = stack.value
    if (!s) return
    confirmPlan({
      title: t('stacks.delete.title', { name: s.name }),
      request: (confirm) => api.DELETE('/stacks/{stackId}', { ...path(), body: { confirm, purgeData: opts.purgeData, ...(opts.purgeData ? { confirmName: opts.confirmName } : {}) } }),
      onDone: () => { push(t('stacks.delete.done')); void router.push('/stacks') },
    })
  }

  return { jobId, busy, inspect, control, jobDone, deploy, rollback, remove }
}

export type StackActions = ReturnType<typeof useStackActions>
