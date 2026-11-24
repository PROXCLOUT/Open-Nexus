<script setup lang="ts">
import { computed, ref, toRef, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Inbox, RotateCw, Pause, Play, Trash2, Send } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { usePolling } from '@/composables/usePolling'
import { useSelection } from '@/composables/useSelection'
import { useToasts } from '@/composables/useToasts'
import { formatAge, formatSize, reasonLabel } from '@/utils/mailadmin'
import ListView from '@/components/domain/ListView.vue'
import SelectField from '@/components/ui/SelectField.vue'
import FilterChips from '@/components/ui/FilterChips.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import QueueActionDialog from './QueueActionDialog.vue'
import type { S } from '@/api/types'

type Msg = S['MailQueueMessage']
const props = defineProps<{ servers: S['MailServer'][] }>()
const { t, locale, n } = useI18n()
const { push } = useToasts()

const serverId = ref('')
const status = ref('')
const counters = ref<S['MailQueueStatus']>()
const counterError = ref('')
const busy = ref(false)
const dialog = ref<{ action: 'delete' | 'flush'; ids?: string[]; title: string } | null>(null)

const serverOptions = computed(() => props.servers.map((s) => ({ value: s.id, label: s.name })))
const statusOptions = computed(() => (['active', 'deferred', 'held'] as const).map((v) => ({ value: v, label: t(`mailadmin.queue.status.${v}`) })))
const filters = computed({ get: () => ({ status: status.value }), set: () => undefined })
const table = useTable<Msg>(async (p) => {
  if (!serverId.value) return { items: [], total: 0, page: 1, perPage: p.perPage }
  return unwrap(api.GET('/mail/servers/{mailServerId}/queue/messages', { params: { path: { mailServerId: serverId.value }, query: query(p) } }))
}, { sort: '-ageSeconds', filters: filters as never })
const selection = useSelection<Msg>((m) => m.id, toRef(table, 'items') as never, toRef(table, 'total') as never)

async function loadCounters() {
  if (!serverId.value) return
  try {
    counters.value = await unwrap(api.GET('/mail/servers/{mailServerId}/queue', { params: { path: { mailServerId: serverId.value } } }))
    counterError.value = ''
  } catch (e) { counterError.value = errorMessage(e) }
}
async function refresh() { await Promise.all([loadCounters(), table.reload()]) }
const polling = usePolling(refresh, 15_000)

watch(() => props.servers, (s) => { if (!serverId.value && s.length) serverId.value = (s.find((x) => x.isDefault) ?? s[0]).id }, { immediate: true })
watch(serverId, () => { selection.clear(); counters.value = undefined; void polling.refresh() })

const ageUnits = computed(() => ({ s: t('mailadmin.unit.s'), m: t('mailadmin.unit.m'), h: t('mailadmin.unit.h'), d: t('mailadmin.unit.d') }))
const age = (s?: number | null) => formatAge(s, ageUnits.value)
const reason = (c?: string | null) => reasonLabel(c, t)
const columns = computed(() => [
  { key: 'id', label: t('mailadmin.queue.col.id') },
  { key: 'from', label: t('mailadmin.queue.col.from'), hideSmall: true },
  { key: 'to', label: t('mailadmin.queue.col.to') },
  { key: 'sizeBytes', label: t('mailadmin.queue.col.size'), hideSmall: true },
  { key: 'ageSeconds', label: t('mailadmin.queue.col.age'), sortable: true },
  { key: 'status', label: t('common.status') },
  { key: 'reason', label: t('mailadmin.queue.col.reason'), hideSmall: true },
])
const tone = (s: Msg['status']) => (s === 'active' ? 'info' : s === 'deferred' ? 'warn' : 'neutral')

async function act(action: 'retry' | 'hold' | 'release') {
  if (!selection.count.value) return
  busy.value = true
  try {
    const r = await unwrap(api.POST('/mail/servers/{mailServerId}/queue/actions', { params: { path: { mailServerId: serverId.value } }, body: { action, ids: [...selection.picked.value], confirm: false } })) as S['MailQueueActionResult']
    push(t('mailadmin.queue.done', { count: r.affected }))
    selection.clear()
    void refresh()
  } catch (e) { push(errorMessage(e), 'danger') } finally { busy.value = false }
}
function remove() { dialog.value = { action: 'delete', ids: [...selection.picked.value], title: t('mailadmin.queue.delete_title', { count: selection.count.value }) } }
function flush() { dialog.value = { action: 'flush', title: t('mailadmin.queue.flush_title') } }
function done(r: S['MailQueueActionResult']) {
  dialog.value = null
  push(t('mailadmin.queue.done', { count: r.affected }))
  selection.clear()
  void refresh()
}
</script>

<template>
  <div class="stack">
    <div class="filters">
      <SelectField v-model="serverId" :label="t('mailadmin.field.server')" :hint="t('mailadmin.queue.server_hint')" :example="t('mailadmin.queue.server_example')" :options="serverOptions" />
    </div>
    <p v-if="counterError" class="err" role="alert">{{ counterError }}</p>
    <div class="tiles">
      <StatTile :label="t('mailadmin.queue.active')" :value="counters ? n(counters.active) : '–'" :icon="Send" />
      <StatTile :label="t('mailadmin.queue.deferred')" :value="counters ? n(counters.deferred) : '–'" :tone="counters && counters.deferred > 0 ? 'warn' : undefined" :icon="Pause" />
      <StatTile :label="t('mailadmin.queue.oldest')" :value="counters ? age(counters.oldestAgeSeconds) : '–'" :icon="Inbox" />
    </div>
    <section v-if="counters?.topDeferReasons?.length" class="reasons" :aria-label="t('mailadmin.queue.top_reasons')">
      <h3>{{ t('mailadmin.queue.top_reasons') }}</h3>
      <ul>
        <li v-for="r in counters.topDeferReasons" :key="r.reason"><Badge tone="warn">{{ n(r.count) }}</Badge> {{ reason(r.reason) }}</li>
      </ul>
    </section>

    <ListView
      :table="table" :columns="columns" :row-key="(m: Msg) => m.id" :caption="t('mailadmin.queue.title')" :selection="selection"
      :empty-title="t('mailadmin.queue.empty')" :empty-text="t('mailadmin.queue.empty_hint')" :empty-icon="Inbox" :filtered="!!status"
    >
      <template #filters><FilterChips v-model="status" :options="statusOptions" :label="t('mailadmin.queue.filter')" /></template>
      <template #actions>
        <Button size="s" :icon="Send" :disabled="!serverId" @click="flush">{{ t('mailadmin.queue.flush') }}</Button>
      </template>
      <template #cell-id="{ row }"><code>{{ row.id }}</code></template>
      <template #cell-from="{ row }"><span class="trunc">{{ row.from || t('mailadmin.queue.bounce') }}</span></template>
      <template #cell-to="{ row }"><span class="trunc">{{ row.to.join(', ') }}</span></template>
      <template #cell-sizeBytes="{ row }">{{ formatSize(row.sizeBytes, locale) }}</template>
      <template #cell-ageSeconds="{ row }">{{ age(row.ageSeconds) }}</template>
      <template #cell-status="{ row }"><Badge :tone="tone(row.status)">{{ t(`mailadmin.queue.status.${row.status}`) }}</Badge></template>
      <template #cell-reason="{ row }">{{ reason(row.reason) }}</template>
    </ListView>

    <div v-if="selection.count.value" class="bar" role="region" :aria-label="t('mailadmin.queue.selection', { count: selection.count.value })">
      <strong>{{ t('mailadmin.queue.selection', { count: selection.count.value }) }}</strong>
      <Button size="s" :icon="RotateCw" :busy="busy" @click="act('retry')">{{ t('mailadmin.queue.retry') }}</Button>
      <Button size="s" :icon="Pause" :busy="busy" @click="act('hold')">{{ t('mailadmin.queue.hold') }}</Button>
      <Button size="s" :icon="Play" :busy="busy" @click="act('release')">{{ t('mailadmin.queue.release') }}</Button>
      <Button size="s" variant="danger" :icon="Trash2" @click="remove">{{ t('mailadmin.queue.delete') }}</Button>
      <Button size="s" variant="ghost" @click="selection.clear()">{{ t('mailadmin.queue.clear') }}</Button>
    </div>
    <QueueActionDialog v-if="dialog" :server-id="serverId" :action="dialog.action" :ids="dialog.ids" :title="dialog.title" @close="dialog = null" @done="done" />
  </div>
</template>

<style scoped>
.filters { max-width: 24rem; }
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); gap: var(--sp-3); }
.reasons h3 { font-size: var(--fs); margin: 0 0 var(--sp-2); }
.reasons ul { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-1); }
.reasons li { display: flex; gap: var(--sp-2); align-items: center; }
.trunc { display: inline-block; max-width: 16rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; vertical-align: bottom; }
.bar { position: sticky; bottom: var(--sp-3); display: flex; flex-wrap: wrap; gap: var(--sp-2); align-items: center; padding: var(--sp-3); background: var(--surface); border: 1px solid var(--border-strong); border-radius: var(--radius-l); box-shadow: var(--shadow-2); }
</style>
