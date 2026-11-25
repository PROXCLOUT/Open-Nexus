<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { BellRing, CircleCheck, Flame, LayoutGrid, Siren, VolumeX } from 'lucide-vue-next'
import { api, errorMessage, query, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { describeCondition } from '@/utils/alerts'
import PageHeader from '@/components/domain/PageHeader.vue'
import ListView from '@/components/domain/ListView.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Card from '@/components/ui/Card.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Operator overview of monitoring alerts: open incidents (acknowledge here) and the alert rules with their state. Rules are written in the API; this page shows what fires. */
const { t, d } = useI18n()
const auth = useAuth()
const { push } = useToasts()
const filters = ref<Record<string, string>>({ state: '' })
const incidents = ref<S['Incident'][]>([])
const incidentsFailed = ref(false)
const counts = ref<{ rules: number; firing: number; muted: number } | null>(null)
const acking = ref<string | null>(null)
const manage = computed(() => auth.can('monitor.manage'))

const table = useTable<S['AlertRule']>(async (p) => unwrap(api.GET('/alert-rules', { params: { query: query(p) } })), { sort: 'name', filters })
const columns = computed(() => [
  { key: 'name', label: t('alertops.col.rule'), sortable: true },
  { key: 'condition', label: t('alertops.col.condition'), hideSmall: true },
  { key: 'state', label: t('alertops.col.state') },
  { key: 'lastFiredAt', label: t('alertops.col.last_fired') },
])
const stateOptions = computed(() => ['firing', 'ok', 'muted'].map((v) => ({ value: v, label: t(`alertops.state.${v}`) })))

async function total(extra: Record<string, string> = {}): Promise<number> {
  return (await unwrap(api.GET('/alert-rules', { params: { query: query({ perPage: 1, ...extra }) } }))).total
}
async function loadAll() {
  try {
    incidents.value = (await unwrap(api.GET('/incidents', { params: { query: query({ perPage: 20, sort: '-startedAt' }) } }))).items.filter((i) => i.state !== 'resolved')
    incidentsFailed.value = false
  } catch { incidentsFailed.value = true }
  try {
    const [rules, firing, muted] = await Promise.all([total(), total({ state: 'firing' }), total({ state: 'muted' })])
    counts.value = { rules, firing, muted }
  } catch { counts.value = null }
}
onMounted(loadAll)

async function acknowledge(i: S['Incident']) {
  acking.value = i.id
  try {
    await unwrap(api.POST('/incidents/{incidentId}/acknowledge', { params: { path: { incidentId: i.id } }, body: {} }))
    push(t('alertops.acknowledged'))
    await loadAll()
  } catch (e) { push(errorMessage(e), 'danger') } finally { acking.value = null }
}
const tone = { critical: 'danger', warning: 'warn', info: 'info' } as const
const stateTone = { firing: 'danger', ok: 'ok', muted: 'neutral' } as const
const when = (iso: string | null | undefined) => (iso ? d(new Date(iso), 'long') : t('alertops.never'))
const title = (i: S['Incident']) => (i.title?.key ? t(i.title.key, (i.title.params ?? {}) as Record<string, unknown>) : t(`alertops.source.${i.sourceType}`))
</script>

<template>
  <PageHeader :title="t('alertops.title')" :subtitle="t('alertops.subtitle')">
    <Button to="/system/settings" :icon="LayoutGrid">{{ t('hub.all_settings') }}</Button>
  </PageHeader>
  <StepIntro :what="t('alertops.intro')" :next="t('alertops.intro_next')" class="gap" />

  <div class="tiles">
    <StatTile :label="t('alertops.tile.incidents')" :value="incidents.length" :icon="Siren" :tone="incidents.length > 0 ? 'danger' : 'ok'" :note="t('alertops.tile.incidents_note')" />
    <StatTile v-if="counts" :label="t('alertops.tile.firing')" :value="counts.firing" :icon="Flame" :tone="counts.firing > 0 ? 'danger' : 'ok'" />
    <StatTile v-if="counts" :label="t('alertops.tile.rules')" :value="counts.rules" :icon="BellRing" />
    <StatTile v-if="counts" :label="t('alertops.tile.muted')" :value="counts.muted" :icon="VolumeX" :note="t('alertops.tile.muted_note')" />
  </div>

  <Card :title="t('alertops.incidents.title')" class="gap">
    <p v-if="incidentsFailed" class="small danger">{{ t('alertops.incidents.failed') }}</p>
    <p v-else-if="!incidents.length" class="ok-line"><CircleCheck :size="16" aria-hidden="true" />{{ t('alertops.incidents.none') }}</p>
    <ul v-else class="incidents">
      <li v-for="i in incidents" :key="i.id">
        <div class="head">
          <Badge :tone="tone[i.severity]" dot>{{ t(`alertops.severity.${i.severity}`) }}</Badge>
          <strong>{{ title(i) }}</strong>
          <Badge v-if="i.state === 'acknowledged'" tone="info">{{ t('alertops.state.acknowledged') }}</Badge>
          <span class="small muted">{{ t('alertops.since', { time: when(i.startedAt) }) }}</span>
          <Button v-if="manage && i.state === 'open'" size="s" :disabled="acking === i.id" @click="acknowledge(i)">{{ t('alertops.acknowledge') }}</Button>
        </div>
      </li>
    </ul>
  </Card>

  <ListView
    :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('alertops.rules.title')" :empty-title="t('alertops.empty')" :empty-text="t('alertops.empty_hint')" :empty-icon="BellRing" :filtered="!!filters.state"
  >
    <template #filters>
      <SelectField v-model="filters.state" class="flt" :label="t('alertops.filter.state')" :empty="t('common.all')" :options="stateOptions" />
    </template>
    <template #cell-name="{ row }"><strong>{{ row.name }}</strong> <Badge v-if="row.enabled === false">{{ t('alertops.off') }}</Badge></template>
    <template #cell-condition="{ row }"><span class="small">{{ describeCondition(row.condition, t) }}</span></template>
    <template #cell-state="{ row }"><Badge :tone="stateTone[row.state]" dot>{{ t(`alertops.state.${row.state}`) }}</Badge></template>
    <template #cell-lastFiredAt="{ row }">{{ when(row.lastFiredAt) }}</template>
  </ListView>
</template>

<style scoped>
.gap { margin-bottom: var(--sp-4); }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(10.5rem, 1fr)); gap: var(--sp-3); margin-bottom: var(--sp-4); }
.ok-line { display: flex; gap: var(--sp-2); align-items: center; color: var(--ok); font-weight: 600; margin: 0; }
.incidents { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-3); }
.head { display: flex; flex-wrap: wrap; gap: var(--sp-2) var(--sp-3); align-items: center; }
.danger { color: var(--danger); }
</style>
