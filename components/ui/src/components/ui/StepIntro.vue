<script setup lang="ts">
import { Info } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

/** Short orientation at the top of a wizard step or form: what happens here, and (optionally) what happens afterwards. */
defineProps<{ title?: string; what: string; next?: string }>()
const { t } = useI18n()
</script>

<template>
  <section class="intro" :aria-label="title ?? t('step.what_happens')">
    <Info :size="18" aria-hidden="true" class="ic" />
    <div class="txt">
      <strong v-if="title">{{ title }}</strong>
      <p><span class="k">{{ t('step.what_happens') }}</span> {{ what }}</p>
      <p v-if="next"><span class="k">{{ t('step.what_next') }}</span> {{ next }}</p>
    </div>
  </section>
</template>

<style scoped>
.intro { display: flex; gap: var(--sp-3); align-items: flex-start; padding: var(--sp-3) var(--sp-4); background: var(--accent-soft); border-radius: var(--radius); }
.ic { color: var(--accent); flex: none; margin-top: 2px; }
.txt { display: grid; gap: var(--sp-1); min-width: 0; }
.txt p { margin: 0; font-size: var(--fs-s); }
.k { font-weight: 650; }
</style>
