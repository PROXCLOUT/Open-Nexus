import { ref, shallowRef } from 'vue'
import type { ApprovalSpec, ConfirmRequest } from './useApi'
import type { Job, Plan } from '@/api/types'

/** App-wide hosts for plan/confirm and one-time-secret dialogs (rendered once in the shell). */
export interface PlanDialog { title: string; request: ConfirmRequest; initialPlan?: Plan; approval?: ApprovalSpec; onDone?: (job: Job) => void }
export interface SecretDialogState { title: string; secrets: Record<string, string>; text?: string }

const planDialog = shallowRef<PlanDialog | null>(null)
const secretDialog = shallowRef<SecretDialogState | null>(null)
const paletteOpen = ref(false)

export function useDialogs() {
  return {
    planDialog,
    secretDialog,
    paletteOpen,
    confirmPlan: (d: PlanDialog) => { planDialog.value = d },
    closePlan: () => { planDialog.value = null },
    showSecrets: (d: SecretDialogState) => { secretDialog.value = d },
    closeSecrets: () => { secretDialog.value = null },
  }
}

/** Secrets that a finished job returned exactly once (e.g. a new database password). */
export function jobSecrets(job: Job): Record<string, string> | null {
  const s = job.result?.secrets
  return s && Object.keys(s).length > 0 ? s : null
}
