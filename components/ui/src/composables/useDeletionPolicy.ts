import { computed, ref } from 'vue'
import { api, unwrap } from './useApi'
import type { components } from '@/api/schema'

/**
 * The deletion policy of the operator (Einstellungen → Löschen & Bestätigung) as it applies to the signed-in person: the dialogs of destructive
 * actions show it and ask for the reason when the server will. The server enforces it; this is only the explanation up front.
 */
export type DeletionPolicy = components['schemas']['DeletionPolicy']

const policy = ref<DeletionPolicy | null>(null)
let loading: Promise<void> | null = null

export function loadDeletionPolicy(force = false): Promise<void> {
  if (force) loading = null
  loading ??= unwrap(api.GET('/me/deletion-policy')).then((p) => { policy.value = p }).catch(() => { loading = null })
  return loading
}

export function resetDeletionPolicy() { policy.value = null; loading = null }

export function useDeletionPolicy() {
  void loadDeletionPolicy()
  return {
    policy,
    /** operators only: a reason is required for destructive actions */
    reasonRequired: computed(() => policy.value?.operator === true && policy.value.requireReason),
    /** operators only: the deletion policy applies at all */
    applies: computed(() => policy.value?.operator === true),
    passkeyOnly: computed(() => policy.value?.operator === true && policy.value.confirmMethod === 'passkey'),
  }
}
