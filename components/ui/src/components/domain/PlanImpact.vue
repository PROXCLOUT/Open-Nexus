<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CircleCheck, CircleMinus } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { formatDate } from '@/utils/format'
import type { S } from '@/api/types'

/**
 * N2: what is lost when restoring or rolling back, and what stays. Same comparison as the customer time travel
 * ("Das geht verloren / Das bleibt"); numbers only where measurable.
 */
const props = defineProps<{ impact: S['PlanImpact'] }>()
const { t } = useI18n()
const { simple } = useAuth()

const since = computed(() => formatDate(props.impact.since))
const losses = computed(() => {
  const i = props.impact
  const rows: { key: string; value: number | null | undefined }[] = [
    { key: 'changed', value: i.changedFiles }, { key: 'new', value: i.newFiles }, { key: 'removed', value: i.removedFiles }, { key: 'rows', value: i.newDatabaseRows },
  ]
  return rows.filter((r) => r.value !== undefined)
})
</script>

<template>
  <div class="cmp" data-test="plan-impact">
    <section class="lose">
      <h3><CircleMinus :size="18" aria-hidden="true" /> {{ t('impact.loses') }}</h3>
      <p class="small muted">{{ simple ? t('impact.loses_hint.simple', { since }) : t('impact.loses_hint', { since }) }}</p>
      <ul>
        <li v-for="r in losses" :key="r.key">
          <template v-if="r.value === null">{{ t(`impact.${r.key}_unknown`) }}</template>
          <template v-else>{{ t(`impact.${r.key}`, { count: r.value }) }}</template>
        </li>
        <li v-for="d in impact.databases ?? []" :key="d.serviceId" class="small">{{ t('impact.database', { engine: d.engine, count: d.newRows ?? 0 }) }}</li>
      </ul>
    </section>
    <section class="keep">
      <h3><CircleCheck :size="18" aria-hidden="true" /> {{ t('impact.keeps') }}</h3>
      <ul>
        <li>{{ t('impact.keep_older', { since }) }}</li>
        <li>{{ t('impact.keep_backup') }}</li>
        <li>{{ t('impact.keep_settings') }}</li>
      </ul>
    </section>
  </div>
</template>

<style scoped>
.cmp { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 14rem), 1fr)); }
.cmp section { padding: var(--sp-3) var(--sp-4); border-radius: var(--radius); border: 1px solid var(--border); }
h3 { display: flex; gap: var(--sp-2); align-items: center; font-size: var(--fs); margin-bottom: var(--sp-2); }
p { margin: 0 0 var(--sp-2); }
ul { margin: 0; padding-left: 1.2rem; display: grid; gap: var(--sp-1); }
.keep h3 { color: var(--ok); }
.lose h3 { color: var(--warn); }
.lose { background: color-mix(in srgb, var(--warn) 7%, var(--surface)); }
</style>
