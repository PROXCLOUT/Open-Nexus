<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Ban, ShieldPlus, ShieldCheck, LockOpen, OctagonAlert, Search } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import FilterChips from '@/components/ui/FilterChips.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import DurationField from './DurationField.vue'
import { banProblem, flag, formatDuration, jailName, secondsLeft } from './ipsFormat'
import type { S } from '@/api/types'

/** Banned addresses: filters, unban, trust (-> allowlist) and manual ban with safeguards against locking yourself out. */
type Decision = S['IpsDecision']
const { t } = useI18n()
const { push } = useToasts()
const filters = ref<Record<string, string>>({ active: 'true' })
const ip = ref('')
const table = useTable<Decision>((p) => unwrap(api.GET('/system/intrusion-prevention/decisions', { params: { query: query(p) } })), { sort: '-createdAt', filters })
const stateOptions = computed(() => [{ value: 'true', label: t('secips.dec.state_active') }, { value: 'false', label: t('secips.dec.state_expired') }])
const originOptions = computed(() => (['local', 'community', 'manual', 'console'] as const).map((o) => ({ value: o, label: t(`ips.origin.${o}`) })))
function setFilter(key: string, v: string) { filters.value = { ...filters.value, [key]: v } }
function searchIp() { setFilter('ip', ip.value.trim()) }

const columns = computed(() => [
  { key: 'target', label: t('secips.dec.col_target'), sortable: false },
  { key: 'country', label: t('secips.dec.col_country') },
  { key: 'asn', label: t('secips.dec.col_asn'), hideSmall: true },
  { key: 'scenario', label: t('secips.dec.col_scenario') },
  { key: 'origin', label: t('secips.dec.col_origin'), hideSmall: true },
  { key: 'createdAt', label: t('secips.dec.col_since'), sortable: true, hideSmall: true },
  { key: 'expiresAt', label: t('secips.dec.col_until'), sortable: true },
  { key: 'reason', label: t('secips.dec.col_reason'), hideSmall: true },
  { key: 'nodeId', label: t('secips.dec.col_node'), hideSmall: true },
  { key: 'actions', label: '', align: 'end' as const },
])
const left = (d: Decision) => (d.active ? formatDuration(Math.max(0, secondsLeft(d.expiresAt))) : '')

// Allowlist + own IP for the ban dialog warnings
const yourIp = ref<string | null>(null)
const allow = ref<string[]>([])
async function loadGuards() {
  try {
    yourIp.value = (await unwrap(api.GET('/system/intrusion-prevention/status'))).yourIp ?? null
    const list = await unwrap(api.GET('/system/intrusion-prevention/allowlist', { params: { query: query({ perPage: 200 }) } }))
    allow.value = list.items.map((x) => x.cidr)
  } catch { /* the server still enforces ips.target_protected */ }
}
onMounted(loadGuards)

// --- unban
const unbanning = ref<Decision | null>(null)
const unban = (d: Decision) => unwrap(api.DELETE('/system/intrusion-prevention/decisions/{decisionId}', { params: { path: { decisionId: d.id } } }))

// --- trust
const trusting = ref<Decision | null>(null)
const trustNote = ref('')
const trustDays = ref<number | null>(null)
const trustBusy = ref(false)
const trustError = ref('')
const trustNoteError = computed(() => (trustNote.value.trim().length >= 3 ? '' : t('secips.trust.note_required')))
function openTrust(d: Decision) { trusting.value = d; trustNote.value = ''; trustDays.value = null; trustError.value = '' }
async function trust() {
  const d = trusting.value
  if (!d || trustNoteError.value) { trustError.value = trustNoteError.value; return }
  trustBusy.value = true
  trustError.value = ''
  try {
    const body: { note: string; expiresAt?: string } = { note: trustNote.value.trim() }
    if (trustDays.value) body.expiresAt = new Date(Date.now() + trustDays.value * 1000).toISOString()
    await unwrap(api.POST('/system/intrusion-prevention/decisions/{decisionId}/trust', { params: { path: { decisionId: d.id } }, body }))
    push(t('secips.trust.done', { target: d.target }))
    trusting.value = null
    void table.reload()
  } catch (e) { trustError.value = errorMessage(e) } finally { trustBusy.value = false }
}

// --- manual ban
const banning = ref(false)
const banTarget = ref('')
const banDuration = ref<number | null>(14400)
const banReason = ref('')
const banBusy = ref(false)
const banError = ref('')
const problem = computed(() => (banTarget.value.trim() ? banProblem(banTarget.value, yourIp.value, allow.value) : null))
const blocked = computed(() => !!problem.value)
const banReasonError = computed(() => (banReason.value.trim().length >= 5 ? '' : t('secips.ban.reason_required')))
function openBan() { banning.value = true; banTarget.value = ''; banDuration.value = 14400; banReason.value = ''; banError.value = '' }
async function ban() {
  if (blocked.value || !banTarget.value.trim() || banReasonError.value || !banDuration.value) { banError.value = banReasonError.value || (problem.value ? t(`secips.ban.problem_${problem.value}`) : t('secips.ban.incomplete')); return }
  banBusy.value = true
  banError.value = ''
  try {
    await unwrap(api.POST('/system/intrusion-prevention/decisions', { body: { target: banTarget.value.trim(), durationSeconds: banDuration.value, reason: banReason.value.trim() } }))
    push(t('secips.ban.done', { target: banTarget.value.trim() }))
    banning.value = false
    void table.reload()
  } catch (e) { banError.value = errorMessage(e) } finally { banBusy.value = false }
}
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('secips.dec.what')" :next="t('secips.dec.next')" />
    <HelpDisclosure :text="t('secips.dec.explain')" />
    <ListView :table="table" :columns="columns" :row-key="(r) => r.id" :caption="t('secips.dec.caption')" :empty-title="t('secips.dec.empty')" :empty-text="t('secips.dec.empty_hint')" :empty-icon="ShieldCheck" :searchable="false" :filtered="!!filters.ip || !!filters.origin">
      <template #filters>
        <FilterChips :model-value="filters.active ?? ''" :options="stateOptions" :label="t('secips.dec.filter_state')" @update:model-value="(v: string) => setFilter('active', v)" />
        <FilterChips :model-value="filters.origin ?? ''" :options="originOptions" :label="t('secips.dec.filter_origin')" @update:model-value="(v: string) => setFilter('origin', v)" />
        <form class="ipsearch" role="search" @submit.prevent="searchIp">
          <label class="sr-only" for="secips-ip">{{ t('secips.dec.filter_ip') }}</label>
          <input id="secips-ip" v-model="ip" type="search" :placeholder="t('secips.dec.filter_ip')" autocomplete="off" />
          <Button size="s" type="submit" :icon="Search" safe>{{ t('secips.dec.search') }}</Button>
        </form>
      </template>
      <template #actions><Button variant="primary" :icon="Ban" @click="openBan">{{ t('secips.ban.button') }}</Button></template>
      <template #cell-target="{ row }"><code>{{ row.target }}</code></template>
      <template #cell-country="{ row }"><span v-if="row.country"><span aria-hidden="true">{{ flag(row.country) }}</span> {{ row.country }}</span><template v-else>–</template></template>
      <template #cell-asn="{ row }">{{ row.asn ? `AS${row.asn}` : '–' }}</template>
      <template #cell-scenario="{ row }">{{ row.scenario ? jailName(row.scenario, row.scenario) : '–' }}</template>
      <template #cell-origin="{ row }"><Badge :tone="row.origin === 'manual' ? 'info' : 'neutral'">{{ t(`ips.origin.${row.origin}`) }}</Badge></template>
      <template #cell-createdAt="{ row }">{{ formatDate(row.createdAt) }}</template>
      <template #cell-expiresAt="{ row }">
        {{ formatDate(row.expiresAt) }}
        <span v-if="row.active" class="muted small block">{{ t('secips.dec.remaining', { left: left(row) }) }}</span>
        <Badge v-else tone="neutral">{{ t('secips.dec.state_expired') }}</Badge>
      </template>
      <template #cell-reason="{ row }">{{ row.reason || '–' }}</template>
      <template #cell-nodeId="{ row }">{{ row.nodeId || '–' }}</template>
      <template #cell-actions="{ row }">
        <div class="acts">
          <Button v-if="row.active" size="s" :icon="LockOpen" @click="unbanning = row">{{ t('secips.dec.unban') }}</Button>
          <Button size="s" :icon="ShieldPlus" @click="openTrust(row)">{{ t('secips.dec.trust') }}</Button>
        </div>
      </template>
    </ListView>

    <ConfirmDialog v-if="unbanning" :title="t('secips.unban.title', { target: unbanning.target })" :text="unbanning.origin === 'community' ? t('secips.unban.text_community') : t('secips.unban.text')" :confirm-label="t('secips.dec.unban')" :action="() => unban(unbanning as Decision)" @close="unbanning = null" @done="() => { push(t('secips.unban.done')); void table.reload() }" />

    <FormDialog v-if="trusting" :title="t('secips.trust.title', { target: trusting.target })" :submit-label="t('secips.trust.submit')" :busy="trustBusy" :error="trustError" novalidate @close="trusting = null" @submit="trust">
      <p class="warn"><OctagonAlert :size="16" aria-hidden="true" /> {{ t('secips.trust.warning') }}</p>
      <TextField v-model="trustNote" :label="t('secips.trust.note')" required :error="trustError ? trustNoteError : ''" :hint="t('secips.trust.note_hint')" :help="t('secips.trust.note_help')" :example="t('secips.trust.note_example')" />
      <DurationField v-model="trustDays" :label="t('secips.trust.expires')" :min="3600" :max="31536000" :hint="t('secips.trust.expires_hint')" :help="t('secips.trust.expires_help')" :example="t('secips.trust.expires_example')" />
    </FormDialog>

    <FormDialog v-if="banning" :title="t('secips.ban.title')" :submit-label="t('secips.ban.submit')" :busy="banBusy" :error="banError" :disabled="blocked" novalidate @close="banning = false" @submit="ban">
      <p class="muted">{{ t('secips.ban.intro') }}</p>
      <TextField v-model="banTarget" :label="t('secips.ban.target')" required mono :hint="t('secips.ban.target_hint')" :help="t('secips.ban.target_help')" :example="t('secips.ban.target_example')" :error="problem ? t(`secips.ban.problem_${problem}`) : ''" />
      <p v-if="yourIp" class="muted small">{{ t('secips.ban.your_ip', { ip: yourIp }) }}</p>
      <DurationField v-model="banDuration" :label="t('secips.ban.duration')" required :min="60" :max="31536000" :hint="t('secips.ban.duration_hint')" :help="t('secips.ban.duration_help')" :example="t('secips.ban.duration_example')" />
      <TextField v-model="banReason" :label="t('secips.ban.reason')" required :error="banError && banReasonError ? banReasonError : ''" :hint="t('secips.ban.reason_hint')" :help="t('secips.ban.reason_help')" :example="t('secips.ban.reason_example')" />
    </FormDialog>
  </div>
</template>

<style scoped>
.acts { display: flex; gap: var(--sp-2); justify-content: flex-end; flex-wrap: wrap; }
.block { display: block; }
.small { font-size: var(--fs-sm); }
.warn { display: flex; gap: var(--sp-2); align-items: flex-start; color: var(--warning, var(--danger)); margin: 0; }
.ipsearch { display: flex; gap: var(--sp-2); align-items: center; }
.ipsearch input { min-height: var(--control-h); padding: 0.4rem 0.7rem; border: 1px solid var(--border-strong); border-radius: var(--radius); background: var(--surface); color: var(--text); font: inherit; max-width: 14rem; }
</style>
