<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldCheck, Eye, Gauge, SlidersHorizontal, Package, ListChecks } from 'lucide-vue-next'
import { api, query, unwrap, useLoad } from '@/composables/useApi'
import { formatCount } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import Card from '@/components/ui/Card.vue'
import DataTable from '@/components/ui/DataTable.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StatTile from '@/components/ui/StatTile.vue'
import SecChart from '@/components/security/SecChart.vue'
import WafSettings from './WafSettings.vue'
import { RANGES, timelineLabels, type Range } from './wafUtils'

/** Overview: status tiles, history of blocked/detected requests (24 h, 7 d, 30 d), top rules and categories; below it the global settings. */
const { t, te } = useI18n()
const range = ref<Range>('24h')

const summaryOf = (r: Range) => unwrap(api.GET('/waf/events/summary', { params: { query: query({ range: r }) as never } }))
const day = useLoad(() => summaryOf('24h'))
const { data: settings } = useLoad(() => unwrap(api.GET('/system/waf')))
const long = useLoad(() => (range.value === '24h' ? summaryOf('24h') : summaryOf(range.value)))
const summary = computed(() => long.data.value)

const rangeOptions = computed(() => RANGES.map((r) => ({ value: r, label: t(`secwaf.range.${r}`) })))
const labels = computed(() => timelineLabels(summary.value?.timeline ?? [], range.value))
const series = computed(() => [
  { label: t('secwaf.ov.blocked'), values: (summary.value?.timeline ?? []).map((p) => p.blocked) },
  { label: t('secwaf.ov.detected'), values: (summary.value?.timeline ?? []).map((p) => p.detected) },
])
const modeText = computed(() => (settings.value ? t(`secwaf.mode.${settings.value.defaultMode}`) : '–'))
const num = (n: number | null | undefined) => (n === null || n === undefined ? '–' : formatCount(n))

const ruleCols = computed(() => [
  { key: 'ruleId', label: t('secwaf.col.id') }, { key: 'title', label: t('secwaf.col.title') }, { key: 'count', label: t('secwaf.col.count'), align: 'end' as const },
])
const catCols = computed(() => [{ key: 'label', label: t('secwaf.col.category') }, { key: 'count', label: t('secwaf.col.count'), align: 'end' as const }])
const topRules = computed(() => (summary.value?.topRules ?? []).map((r) => ({ ...r, title: te(`waf.rule.${r.ruleId}.title`) ? t(`waf.rule.${r.ruleId}.title`) : t('secwaf.rule.untitled') })))
const topCats = computed(() => (summary.value?.topCategories ?? []).map((c) => ({ ...c, label: c.labelKey && te(c.labelKey) ? t(c.labelKey) : te(`secwaf.cat.${c.category}`) ? t(`secwaf.cat.${c.category}`) : c.category })))
</script>

<template>
  <div class="stack">
    <LoadState :loading="day.loading.value" :error="day.error.value" :ready="!!day.data.value" @retry="day.reload">
      <div v-if="day.data.value" class="grid tiles">
        <StatTile :label="t('secwaf.tile.blocked')" :value="num(day.data.value.blocked)" :note="t('secwaf.tile.blocked_note')" :icon="ShieldCheck" />
        <StatTile :label="t('secwaf.tile.detected')" :value="num(day.data.value.detected)" :note="t('secwaf.tile.detected_note')" :icon="Eye" />
        <StatTile :label="t('secwaf.tile.mode')" :value="modeText" :note="t('secwaf.tile.mode_note')" :icon="Gauge" />
        <StatTile :label="t('secwaf.tile.paranoia')" :value="settings?.defaultParanoia ?? '–'" :note="t('secwaf.tile.paranoia_note')" :icon="SlidersHorizontal" />
        <StatTile :label="t('secwaf.tile.versions')" :value="settings?.installedCrsVersion ?? '–'" :note="t('secwaf.tile.versions_note', { coraza: settings?.corazaVersion ?? '–' })" :icon="Package" />
        <StatTile :label="t('secwaf.tile.rules')" :value="num(settings?.ruleCount)" :note="t('secwaf.tile.rules_note')" :icon="ListChecks" />
      </div>
    </LoadState>

    <Card :title="t('secwaf.ov.history')">
      <template #actions><SelectField v-model="range" class="rng" :label="t('secwaf.range.label')" :options="rangeOptions" /></template>
      <LoadState :loading="long.loading.value" :error="long.error.value" :ready="!!summary" @retry="long.reload">
        <SecChart :labels="labels" :series="series" :caption="t('secwaf.ov.chart_caption', { range: t(`secwaf.range.${range}`) })" :empty="t('secwaf.ov.chart_empty')" />
        <p class="muted note">{{ t('secwaf.ov.chart_help') }}</p>
      </LoadState>
    </Card>

    <div v-if="summary" class="grid wide">
      <Card :title="t('secwaf.ov.top_rules')" flush>
        <DataTable v-if="topRules.length" :rows="topRules" :columns="ruleCols" :row-key="(r) => String(r.ruleId)" :caption="t('secwaf.ov.top_rules')">
          <template #cell-count="{ row }">{{ formatCount(row.count) }}</template>
        </DataTable>
        <p v-else class="muted pad">{{ t('secwaf.ov.top_empty') }}</p>
      </Card>
      <Card :title="t('secwaf.ov.top_categories')" flush>
        <DataTable v-if="topCats.length" :rows="topCats" :columns="catCols" :row-key="(r) => r.category" :caption="t('secwaf.ov.top_categories')">
          <template #cell-count="{ row }">{{ formatCount(row.count) }}</template>
        </DataTable>
        <p v-else class="muted pad">{{ t('secwaf.ov.top_empty') }}</p>
      </Card>
    </div>

    <WafSettings />
  </div>
</template>

<style scoped>
.tiles { grid-template-columns: repeat(auto-fill, minmax(min(100%, 12rem), 1fr)); }
.rng { min-width: 10rem; }
.note { margin: var(--sp-2) 0 0; font-size: var(--fs-s); }
.pad { padding: var(--sp-4); margin: 0; }
</style>
