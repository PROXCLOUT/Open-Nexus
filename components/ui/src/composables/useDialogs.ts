import { ref, shallowRef } from 'vue'
import type { ApprovalSpec, ConfirmRequest } from './useApi'
import type { Job, Plan } from '@/api/types'
import type { PurgeNowSpec } from './usePurgeNow'

/** App-wide hosts for plan/confirm and one-time-secret dialogs (rendered once in the shell). */
export interface PlanDialog { title: string; request: ConfirmRequest; initialPlan?: Plan; approval?: ApprovalSpec; onDone?: (job: Job) => void
  /** deleting with a retention period: operators with `system.purge` may choose "Endgültig löschen" instead (immediately, no retention) */
  purgeNow?: PurgeNowSpec }
export interface SecretDialogState { title: string; secrets: Record<string, string>; text?: string }

const planDialog = shallowRef<PlanDialog | null>(null)
const secretDialog = shallowRef<SecretDialogState | null>(null)
const paletteOpen = ref(false)
const purgeDialog = shallowRef<PurgeNowSpec | null>(null)

export function useDialogs() {
  return {
    planDialog,
    secretDialog,
    paletteOpen,
    purgeDialog,
    /** from a delete dialog: switch to "Endgültig löschen" */
    startPurge: () => { const spec = planDialog.value?.purgeNow; planDialog.value = null; if (spec) purgeDialog.value = spec },
    openPurgeNow: (spec: PurgeNowSpec) => { purgeDialog.value = spec },
    closePurge: () => { purgeDialog.value = null },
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
