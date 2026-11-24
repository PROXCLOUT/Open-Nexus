import { computed, onMounted, ref } from 'vue'
import { api, query, unwrap } from '@/composables/useApi'
import { hostOf } from './wafUtils'

/** Domains the person may see (the API scopes the list); used for host names in event tables and for pickers. */
export function useWafDomains() {
  const domains = ref<{ id: string; hostname: string }[]>([])
  const loaded = ref(false)
  const options = computed(() => domains.value.map((d) => ({ value: d.id, label: d.hostname })))
  async function load() {
    try {
      const res = await unwrap(api.GET('/domains', { params: { query: query({ perPage: 200, sort: 'hostname' }) as never } }))
      domains.value = res.items.map((d) => ({ id: d.id, hostname: d.hostname }))
    } catch { /* the host names are a convenience: tables fall back to the id */ }
    loaded.value = true
  }
  onMounted(load)
  return { domains, options, loaded, nameOf: (id: string) => hostOf(domains.value, id) }
}
