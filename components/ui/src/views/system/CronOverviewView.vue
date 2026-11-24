<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, CircleCheck, Clock, Hourglass, LayoutGrid, ListChecks } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { describeSchedule } from '@/utils/cron'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Operator overview: all cron jobs across subscriptions with their last run, plus the latest failures. Read only; jobs are edited in the environment. */
const { t, d, locale } = useI18n()
const overview = ref<S['CronOverview'] | null>(null)
const filters = ref<Record<string, string>>({ failing: '' })
const table = useTable<S['CronOverviewJob']>(async (p) => {
  const res = await unwrap(api.GET('/system/cron', { params: { query: query(p) } }))
  overview.value = res
  return res
}, { sort: 'name', filters })

const columns = computed(() => [
  { key: 'name', label: t('cronops.col.job'), sortable: true },
  { key: 'place', label: t('cronops.col.place'), hideSmall: true },
  { key: 'schedule', label: t('cronops.col.schedule') },
  { key: 'lastRunAt', label: t('cronops.col.last_run'), sortable: true },
])
const totals = computed(() => overview.value?.totals)
const failures = computed(() => overview.value?.recentFailures ?? [])
const human = (s: string) => describeSchedule(s, t, locale.value) || s
const when = (iso: string | null | undefined) => (iso ? d(new Date(iso), 'short') : t('cronops.never'))
const tone = { success: 'ok', failed: 'danger', timeout: 'warn' } as const
</script>

<template>
  <PageHeader :title="t('cronops.title')" :subtitle="t('cronops.subtitle')">
    <Button to="/system/settings" :icon="LayoutGrid">{{ t('hub.all_settings') }}</Button>
  </PageHeader>
  <StepIntro :what="t('cronops.intro')" :next="t('cronops.intro_next')" class="gap" />

  <div v-if="totals" class="tiles">
    <StatTile :label="t('cronops.tile.jobs')" :value="totals.jobs" :icon="Clock" />
    <StatTile :label="t('cronops.tile.enabled')" :value="totals.enabled" :icon="ListChecks" />
    <StatTile :label="t('cronops.tile.failing')" :value="totals.failing" :icon="AlertTriangle" :note="t('cronops.tile.failing_note')" :tone="totals.failing > 0 ? 'danger' : 'ok'" />
    <StatTile :label="t('cronops.tile.never')" :value="totals.neverRun" :icon="Hourglass" :note="t('cronops.tile.never_note')" />
  </div>

  <Card :title="t('cronops.failures.title')" class="gap">
    <p v-if="!failures.length" class="ok-line"><CircleCheck :size="16" aria-hidden="true" />{{ t('cronops.failures.none') }}</p>
    <ul v-else class="fails">
      <li v-for="f in failures" :key="f.jobId + f.startedAt">
        <div class="head">
          <Badge :tone="tone[f.status]" dot>{{ t(`cronops.run.${f.status}`, { code: f.exitCode }) }}</Badge>
          <RouterLink :to="`/environments/${f.environmentId}/cron`"><strong>{{ f.jobName }}</strong></RouterLink>
          <span class="small muted">{{ f.customerName }} · {{ f.subscriptionName }} · {{ f.projectName }} / {{ f.environmentName }} · {{ when(f.startedAt) }}</span>
        </div>
        <pre v-if="f.outputTail" class="out">{{ f.outputTail }}</pre>
      </li>
    </ul>
  </Card>

  <ListView
    :table="table" :columns="columns" :row-key="(j) => j.id" :caption="t('cronops.title')" :empty-title="t('cronops.empty')" :empty-text="t('cronops.empty_hint')" :empty-icon="Clock"
    :filtered="!!filters.failing" :row-to="(j) => `/environments/${j.environmentId}/cron`"
  >
    <template #filters>
      <SelectField v-model="filters.failing" class="flt" :label="t('cronops.filter.label')" :empty="t('common.all')" :options="[{ value: 'true', label: t('cronops.filter.failing') }]" />
    </template>
    <template #cell-name="{ row }">
      <strong>{{ row.name }}</strong> <Badge v-if="!row.enabled">{{ t('cronops.off') }}</Badge>
      <code class="small muted cmd">{{ row.command }}</code>
    </template>
    <template #cell-place="{ row }">{{ row.customerName }}<span class="small muted block">{{ row.subscriptionName }} · {{ row.projectName }} / {{ row.environmentName }}</span></template>
    <template #cell-schedule="{ row }">{{ human(row.schedule) }}<span class="small muted block mono">{{ row.schedule }} · {{ row.timezone }}</span></template>
    <template #cell-lastRunAt="{ row }">
      <Badge v-if="row.lastStatus" :tone="tone[row.lastStatus]" dot>{{ t(`cronops.run.${row.lastStatus}`, { code: row.lastExitCode ?? 0 }) }}</Badge>
      <span class="small muted block">{{ when(row.lastRunAt) }}</span>
    </template>
  </ListView>
</template>

<style scoped>
.gap { margin-bottom: var(--sp-4); }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(10.5rem, 1fr)); gap: var(--sp-3); margin-bottom: var(--sp-4); }
.ok-line { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
.fails { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-3); }
.head { display: flex; flex-wrap: wrap; gap: var(--sp-2) var(--sp-3); align-items: center; }
.out { margin: var(--sp-2) 0 0; padding: var(--sp-2) var(--sp-3); background: var(--surface-2, var(--bg)); border: 1px solid var(--border); border-radius: var(--radius-m, 8px); font-size: var(--fs-s); white-space: pre-wrap; overflow-wrap: anywhere; max-height: 8rem; overflow: auto; }
.block { display: block; }
.cmd { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; max-width: 28rem; }
</style>
