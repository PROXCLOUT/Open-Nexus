import { computed, type Ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'

/** Active tab kept in `?tab=`, so tabs are linkable and survive reload. Unknown ids fall back to the first allowed tab. */
export function useTabQuery(allowed: Ref<string[]>) {
  const route = useRoute()
  const router = useRouter()
  const tab = computed({
    get: () => {
      const q = route.query.tab
      const id = Array.isArray(q) ? q[0] : q
      return id && allowed.value.includes(id) ? id : (allowed.value[0] ?? '')
    },
    set: (id: string) => { void router.replace({ query: { ...route.query, tab: id } }) },
  })
  return tab
}
