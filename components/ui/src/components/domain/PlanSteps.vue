<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { DatabaseBackup, Trash2, RotateCcw, ArrowRightLeft, ListChecks, Workflow } from 'lucide-vue-next'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import type { Plan } from '@/api/types'

/** Plan steps as a small timeline (icon per kind of step; destructive steps are visually distinct). Steps arrive as i18n keys (`plan.x`). */
const props = defineProps<{ plan: Plan }>()
// With a structured `plan.impact` the loss is shown as a comparison (PlanImpact); the plain step would repeat it.
const visible = computed(() => props.plan.steps.filter((s) => !(props.plan.impact && s.key === 'plan.impact')))
const { t, te } = useI18n()

const bare = (key: string) => key.replace(/^plan\./, '')
const isDelete = (key: string) => /^(delete|purge|remove)_/.test(bare(key))

function text(step: { key: string; params?: Record<string, unknown> }) {
  const key = te(step.key) ? step.key : `plan.${step.key}`
  return te(key) ? t(key, step.params ?? {}) : step.key
}
function icon(key: string) {
  const k = bare(key)
  if (k.startsWith('backup')) return DatabaseBackup
  if (isDelete(key)) return Trash2
  if (/^(restore|rollback)/.test(k)) return RotateCcw
  if (/^(move|drain)/.test(k)) return ArrowRightLeft
  if (k.startsWith('automation_')) return Workflow
  return ListChecks
}
const steps = computed<HowStep[]>(() => visible.value.map((s, i) => ({
  id: String(i), label: text(s), icon: icon(s.key), tone: props.plan.destructive && isDelete(s.key) ? 'danger' : undefined,
})))
</script>

<template>
  <HowItWorks :steps="steps" :label="t('plan.intro')" vertical />
</template>
