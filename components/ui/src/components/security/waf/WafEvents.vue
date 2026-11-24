<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldMinus } from 'lucide-vue-next'
import { api, query, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import WafExclusionDialog from './WafExclusionDialog.vue'
import { useWafDomains } from './useWafDomains'
import { exclusionFromEvent, type ExclusionForm } from './wafUtils'
import type { S } from '@/api/types'

/** Firewall events (time, rule, action, site, path, masked IP, country). "Aus Ereignis ausnehmen" opens the exclusion dialog prefilled from the row. */
type Ev = S['WafEvent']
const props = defineProps<{ domainId?: string; compact?: boolean; /** Maximum exclusion duration the parent knows; the dialog loads it itself when omitted */ perPage?: number }>()
const emit = defineEmits<{ excluded: [] }>()
const { t, te, locale } = useI18n()
const { can } = useAuth()
const { options: domainOptions, nameOf } = useWafDomains()
const manage = computed(() => can('waf.manage'))

const filters = ref<Record<string, string>>({ range: '24h', ruleId: '', action: '', domainId: '' })
const FROM_MS: Record<string, number> = { '1h': 3_600_000, '24h': 86_400_000, '7d': 7 * 86_400_000, '30d': 30 * 86_400_000 }
const table = useTable<Ev>((p) => unwrap(api.GET('/waf/events', { params: { query: query({
  page: p.page, perPage: p.perPage, q: p.q, sort: p.sort,
  from: p.range ? new Date(Date.now() - (FROM_MS[String(p.range)] ?? FROM_MS['24h'])).toISOString() : undefined,
  ruleId: p.ruleId ? Number(p.ruleId) : undefined, action: p.action || undefined, domainId: props.domainId ?? (p.domainId || undefined),
}) as never } })), { perPage: props.perPage ?? 25, filters })

const rangeOptions = computed(() => (['1h', '24h', '7d', '30d'] as const).map((r) => ({ value: r, label: t(`secwaf.ev.range.${r}`) })))
const actionOptions = computed(() => (['blocked', 'detected', 'allowed_by_exclusion'] as const).map((a) => ({ value: a, label: t(`secwaf.ev.action.${a}`) })))
const columns = computed(() => [
  { key: 'time', label: t('secwaf.col.time') },
  { key: 'rule', label: t('secwaf.col.rule') },
  { key: 'action', label: t('secwaf.col.action') },
  ...(props.domainId ? [] : [{ key: 'domainId', label: t('secwaf.col.site'), hideSmall: true }]),
  { key: 'uri', label: t('secwaf.col.path'), hideSmall: true },
  { key: 'ip', label: t('secwaf.col.ip'), hideSmall: true },
  { key: 'country', label: t('secwaf.col.country'), hideSmall: true },
  ...(manage.value ? [{ key: 'actions', label: t('common.actions'), align: 'end' as const }] : []),
])
const ruleText = (e: Ev) => (te(e.messageKey) ? t(e.messageKey) : te(`waf.rule.${e.ruleId}.title`) ? t(`waf.rule.${e.ruleId}.title`) : t('secwaf.rule.untitled'))
const tone = (a: string) => (a === 'blocked' ? 'danger' : a === 'detected' ? 'warn' : 'neutral')
function country(code?: string | null) {
  if (!code) return '–'
  try { return `${new Intl.DisplayNames([locale.value], { type: 'region' }).of(code.toUpperCase()) ?? code} (${code.toUpperCase()})` } catch { return code }
}

const excluding = ref<ExclusionForm | null>(null)
function exclude(e: Ev) { excluding.value = exclusionFromEvent(e, 90) }
function saved() { void table.reload(); emit('excluded') }
</script>

<template>
  <div class="stack">
    <template v-if="!compact">
      <p class="muted">{{ t('secwaf.ev.intro') }}</p>
      <HelpDisclosure :text="t('secwaf.ev.help')" />
    </template>
    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('secwaf.ev.title')" :empty-title="t('secwaf.ev.empty')" :empty-text="t('secwaf.ev.empty_hint')" :filtered="!!(filters.ruleId || filters.action || filters.domainId)" :searchable="false">
      <template #filters>
        <SelectField v-model="filters.range" class="flt" :label="t('secwaf.ev.period')" :options="rangeOptions" />
        <TextField v-model="filters.ruleId" class="flt" type="number" :label="t('secwaf.ev.rule_id')" :example="t('secwaf.ev.rule_id_example')" />
        <SelectField v-model="filters.action" class="flt" :label="t('secwaf.col.action')" :empty="t('common.all')" :options="actionOptions" />
        <SelectField v-if="!domainId" v-model="filters.domainId" class="flt" :label="t('secwaf.col.site')" :empty="t('common.all')" :options="domainOptions" />
      </template>
      <template #cell-time="{ row }">{{ formatDate(row.time, 'short') }}</template>
      <template #cell-rule="{ row }"><code>{{ row.ruleId }}</code> <span>{{ ruleText(row) }}</span></template>
      <template #cell-action="{ row }"><Badge :tone="tone(row.action)">{{ t(`secwaf.ev.action.${row.action}`) }}</Badge></template>
      <template #cell-domainId="{ row }">{{ nameOf(row.domainId) }}</template>
      <template #cell-uri="{ row }"><code class="path">{{ row.uri ?? '–' }}</code></template>
      <template #cell-ip="{ row }"><code>{{ row.ip }}</code> <Badge v-if="row.ipMasked !== false" :title="t('secwaf.ev.masked_hint')">{{ t('secwaf.ev.masked') }}</Badge></template>
      <template #cell-country="{ row }">{{ country(row.country) }}</template>
      <template #cell-actions="{ row }">
        <Button v-if="row.action !== 'allowed_by_exclusion'" size="s" :icon="ShieldMinus" @click="exclude(row)">{{ t('secwaf.ev.exclude') }}</Button>
      </template>
    </ListView>
    <WafExclusionDialog v-if="excluding" :prefill="excluding" :domain-id="excluding.domainId" @close="excluding = null" @saved="saved" />
  </div>
</template>

<style scoped>
.flt { min-width: 9rem; }
.path { overflow-wrap: anywhere; }
</style>
