<script setup lang="ts">
import { Lightbulb, ArrowRightCircle } from 'lucide-vue-next'
import { useI18n } from 'vue-i18n'

/** "Was passiert hier?" in one or two sentences, optionally "Danach …". Customer variant of the shared StepIntro idea; stays small. */
defineProps<{ what: string; after?: string }>()
const { t } = useI18n()
</script>

<template>
  <aside class="intro">
    <p><Lightbulb :size="18" aria-hidden="true" /><span><strong>{{ t('cust.intro.what') }}</strong> {{ what }}</span></p>
    <p v-if="after"><ArrowRightCircle :size="18" aria-hidden="true" /><span><strong>{{ t('cust.intro.after') }}</strong> {{ after }}</span></p>
  </aside>
</template>

<style scoped>
.intro { display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); background: var(--accent-soft); font-size: var(--fs); }
.intro p { display: flex; gap: var(--sp-2); margin: 0; align-items: flex-start; }
.intro svg { flex: none; color: var(--accent); margin-top: 0.1rem; }
</style>
