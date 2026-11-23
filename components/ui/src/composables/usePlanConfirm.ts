import { ref } from 'vue'
import { errorMessage, unwrap, type ConfirmRequest } from './useApi'
import type { Job, Plan } from '@/api/types'

/**
 * State machine behind PlanConfirm: show the plan first (request(false), nothing happens),
 * execute only after an explicit confirm() (request(true) -> Job).
 * With `initialPlan` (assistant proposals) the dry call is skipped and the plan is shown as given.
 */
export function usePlanConfirm(request: ConfirmRequest, initialPlan?: Plan) {
  const plan = ref<Plan | undefined>(initialPlan)
  const jobId = ref('')
  const finished = ref<Job>()
  const error = ref('')
  const busy = ref(false)

  async function call(confirm: boolean) {
    busy.value = true
    error.value = ''
    try {
      return await unwrap(request(confirm))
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
    const job = (await call(true)) as Job | undefined
    if (job?.id) jobId.value = job.id
  }

  function onJobDone(job: Job) { finished.value = job }

  return { plan, jobId, finished, error, busy, load, confirm, onJobDone }
}
