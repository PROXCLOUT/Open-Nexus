import { ref } from 'vue'
import { errorMessage, unwrap, type ApprovalSpec, type ConfirmRequest } from './useApi'
import { requestApproval, requestBatchApproval, type ApprovalAssertion } from '@/api/gate'
import type { Job, Plan } from '@/api/types'

/**
 * State machine behind PlanConfirm: show the plan first (request(false), nothing happens),
 * execute only after an explicit confirm() (request(true) -> Job).
 * With `initialPlan` (assistant proposals) the dry call is skipped and the plan is shown as given.
 */
export function usePlanConfirm(request: ConfirmRequest, initialPlan?: Plan, approvalSpec?: ApprovalSpec) {
  const plan = ref<Plan | undefined>(initialPlan)
  const jobId = ref('')
  const finished = ref<Job>()
  const error = ref('')
  const busy = ref(false)

  async function call(confirm: boolean, approval?: ApprovalAssertion, approvals?: ApprovalAssertion[]) {
    busy.value = true
    error.value = ''
    try {
      return await unwrap(approval || approvals ? request(confirm, approval, approvals) : request(confirm))
    } catch (e) {
      error.value = errorMessage(e)
    } finally {
      busy.value = false
    }
  }

  async function load() {
    if (plan.value) return
    plan.value = (await call(false)) as Plan | undefined
  }

  async function confirm() {
    if (!plan.value || jobId.value) return
    let approval: ApprovalAssertion | undefined
    let approvals: ApprovalAssertion[] | undefined
    if (approvalSpec && plan.value.steps.some((s) => s.key === 'plan.second_signature' || s.key.startsWith('plan.purge_now_second_signature'))) {
      const targets = approvalSpec.targets ? await approvalSpec.targets() : [approvalSpec.target]
      if (targets.length === 1) {
        approval = (await requestApproval(approvalSpec.op, targets[0]!)) ?? undefined
        if (!approval) return // dismissed: nothing happens
      } else if (targets.length > 1) {
        // one signature for all cells of the server (batch approval); if the server cannot (cells on several servers, approval page), one per cell
        const batch = await requestBatchApproval(approvalSpec.op, targets)
        if (batch === null) return // dismissed: nothing happens
        if (batch !== 'unsupported') approvals = [batch]
      }
      if (targets.length > 1 && !approvals) {
        approvals = [] // one signature per cell: each has its own challenge
        // several cells: "Unterschrift n von m" in the dialog (found on the real host: after two of three signatures the
        // third dialog looked like "nothing happens")
        for (const [i, target] of targets.entries()) {
          const a = await requestApproval(approvalSpec.op, target, { n: i + 1, of: targets.length })
          if (!a) return
          approvals.push(a)
        }
      }
    }
    const job = (await call(true, approval, approvals)) as Job | undefined
    if (job?.id) jobId.value = job.id
  }

  function onJobDone(job: Job) { finished.value = job }

  return { plan, jobId, finished, error, busy, load, confirm, onJobDone }
}
