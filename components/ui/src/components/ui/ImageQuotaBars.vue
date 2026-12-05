<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import Meter from './Meter.vue'
import type { Plan } from '@/api/types'

/**
 * Resource bars of an image install plan (ADR-0028): cell + services + volumes of the environment against the plan, as the server counted them in the step
 * `plan.image_quota`. The same meter as everywhere (fill turns warning from 75 %, danger from 90 %). Over the limit the install is refused before this shows.
 */
const props = defineProps<{ plan: Plan }>()
const { t } = useI18n()

const params = computed(() => props.plan.steps.find((s) => s.key === 'plan.image_quota')?.params as Record<string, number> | undefined)
const bars = computed(() => {
  const p = params.value
  if (!p) return []
  return [
    { id: 'cpu', label: t('plan.quota_bar.cpu'), value: p.cpu, max: p.cpuMax, text: t('plan.quota_bar.of', { used: p.cpu, max: p.cpuMax }) },
    { id: 'memory', label: t('plan.quota_bar.memory'), value: p.memoryMB, max: p.memoryMax, text: t('plan.quota_bar.of_mb', { used: p.memoryMB, max: p.memoryMax }) },
    { id: 'disk', label: t('plan.quota_bar.disk'), value: p.diskGB, max: p.diskMax, text: t('plan.quota_bar.of_gb', { used: p.diskGB, max: p.diskMax }) },
  ]
})
</script>

<template>
  <div v-if="bars.length" class="bars" role="group" :aria-label="t('plan.quota_bar.title')" data-test="image-quota">
    <Meter v-for="b in bars" :key="b.id" :value="b.value" :max="b.max" :label="b.label" :text="b.text" />
  </div>
</template>

<style scoped>
.bars { display: grid; gap: var(--sp-3); padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); }
</style>
