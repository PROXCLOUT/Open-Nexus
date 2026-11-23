import { computed, type Ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { activeSection } from '@/navContext'

/**
 * Active tab/section: `?tab=` (explicit, linkable) or, on object routes, the path section (`/projects/:id/:section`) set by the
 * contextual sidebar. Unknown ids fall back to the first allowed one.
 */
export function useTabQuery(allowed: Ref<string[]>) {
  const route = useRoute()
  const router = useRouter()
  const tab = computed({
    get: () => activeSection(route, allowed.value),
    set: (id: string) => { void router.replace({ query: { ...route.query, tab: id } }) },
  })
  return tab
}
