<script setup lang="ts">
import { Info } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'

/**
 * Short orientation at the top of a wizard step or form: what happens here, and (optionally) what happens afterwards.
 * Collapsed to one line by default (less text on screen); open by default in the simple customer view.
 */
defineProps<{ title?: string; what: string; next?: string }>()
const { t } = useI18n()
const { simple } = useAuth()
</script>

<template>
  <details class="intro" :open="simple || undefined">
    <summary><Info :size="16" aria-hidden="true" class="ic" /><span>{{ title ?? t('step.what_happens') }}</span></summary>
    <div class="txt">
      <p>{{ what }}</p>
      <p v-if="next"><span class="k">{{ t('step.what_next') }}</span> {{ next }}</p>
    </div>
  </details>
</template>

<style scoped>
.intro { padding: var(--sp-2) var(--sp-3); background: var(--accent-soft); border-radius: var(--radius); }
summary { display: flex; gap: var(--sp-2); align-items: center; cursor: pointer; min-height: 1.75rem; font-size: var(--fs-s); font-weight: 650; color: var(--accent); list-style: none; }
summary::-webkit-details-marker { display: none; }
summary:focus-visible { outline: 2px solid var(--focus); outline-offset: 2px; }
.ic { flex: none; }
.txt { display: grid; gap: var(--sp-1); min-width: 0; padding: var(--sp-1) 0 var(--sp-1) 1.5rem; }
.txt p { margin: 0; font-size: var(--fs-s); color: var(--text); }
.k { font-weight: 650; }
</style>
