import { computed, ref, watch } from 'vue'
import { api, query, unwrap, useLoad } from '@/composables/useApi'

/** The subscriptions the signed-in person can see, with one of them selected (the first by default). */
export function useSubscriptionPick() {
  const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100, sort: 'name' }) } })).then((r) => r.items))
  const selected = ref('')
  watch(data, (list) => { if (list?.length && !list.some((s) => s.id === selected.value)) selected.value = list[0].id }, { immediate: true })
  const options = computed(() => (data.value ?? []).map((s) => ({ value: s.id, label: s.name })))
  return { subscriptions: data, selected, options, loading, error, reload }
}
