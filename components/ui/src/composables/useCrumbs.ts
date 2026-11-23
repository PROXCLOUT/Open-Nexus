import { ref, watchEffect, type Ref } from 'vue'

const detailTitle = ref('')

/** Detail pages publish their entity name for the last breadcrumb. */
export function useCrumbTitle(title: Ref<string | undefined>) {
  watchEffect(() => { detailTitle.value = title.value ?? '' })
}

export function useCrumbState() {
  return { detailTitle, clear: () => { detailTitle.value = '' } }
}
