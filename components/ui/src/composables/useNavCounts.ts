import { computed, ref } from 'vue'
import { api, unwrap } from './useApi'

const counts = ref<{ openHelpRequests?: number; pendingApprovals?: number }>({})

/** Sidebar badges (open help requests, pending approvals), polled by the shell from GET /overview. */
export function useNavCounts() {
  async function refresh() {
    try {
      const o = await unwrap(api.GET('/overview'))
      counts.value = { openHelpRequests: o.counts.openHelpRequests, pendingApprovals: o.counts.pendingApprovals }
    } catch { /* badges are optional; the pages show errors themselves */ }
  }
  /** Badge number per nav item id (0 = none). */
  const badges = computed<Record<string, number>>(() => ({ help: counts.value.openHelpRequests ?? 0, automations: counts.value.pendingApprovals ?? 0 }))
  return { badges, refresh }
}
