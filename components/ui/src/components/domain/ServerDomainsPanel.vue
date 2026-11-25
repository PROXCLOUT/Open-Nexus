<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Globe, Plus, Star, Unplug, Activity, ListTree, CheckCircle2, XCircle } from 'lucide-vue-next'
import { api, unwrap, query, errorMessage } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { useDialogs } from '@/composables/useDialogs'
import { useJobAction } from '@/composables/useJobAction'
import { usePolling } from '@/composables/usePolling'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import Button from '@/components/ui/Button.vue'
import IconButton from '@/components/ui/IconButton.vue'
import Badge from '@/components/ui/Badge.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import ServerDomainWizard from './ServerDomainWizard.vue'
import Dialog from '@/components/ui/Dialog.vue'
import CopyField from '@/components/ui/CopyField.vue'
import type { S } from '@/api/types'

/**
 * The domains of one server: status (Bereit/Prüfung/Fehler), default star, "Kunden dürfen nutzen", health check, remove (plan, then confirm).
 * A wildcard record plus one wildcard certificate carry all temporary addresses below the domain.
 */
const props = defineProps<{ nodeId: string }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { run } = useJobAction()
const { push } = useToasts()

const adding = ref(false)
const failure = ref('')
const table = useTable<S['ServerDomain']>((p) => unwrap(api.GET('/system/nodes/{nodeId}/domains', { params: { path: { nodeId: props.nodeId }, query: query(p) } })), { sort: 'hostname' })
// something is still being set up: look again often; otherwise rarely
const busyLooking = computed(() => table.items.value.some((d) => ['pending', 'verifying', 'configuring', 'disconnecting'].includes(d.status)))
usePolling(() => (busyLooking.value ? table.reload() : undefined), 8000)

const columns = computed(() => [
  { key: 'hostname', label: t('serverdomains.col.domain'), sortable: true },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'health', label: t('serverdomains.col.health'), hideSmall: true },
  { key: 'selectable', label: t('serverdomains.col.selectable'), hideSmall: true },
  { key: 'actions', label: t('common.actions'), align: 'end' as const },
])

async function patch(d: S['ServerDomain'], body: { isDefault?: boolean; customerSelectable?: boolean }) {
  failure.value = ''
  try {
    await unwrap(api.PATCH('/server-domains/{serverDomainId}', { params: { path: { serverDomainId: d.id } }, body }))
    void table.reload()
  } catch (e) { failure.value = errorMessage(e) }
}
/** The records an operator enters at the DNS provider by hand (shown after "Jetzt prüfen" and on demand). */
const records = ref<S['ServerDomain'] | null>(null)
function recordList(d: S['ServerDomain']) {
  const list: { type: string; name: string; value: string; note: string }[] = []
  if (d.dnsTarget) list.push({ type: d.dnsTarget.type, name: d.wildcard, value: d.dnsTarget.value, note: d.dnsTarget.value.endsWith('.cfargotunnel.com') ? t('serverdomains.records.proxied') : '' })
  if (d.verification?.txtName && d.verification?.txtValue) list.push({ type: 'TXT', name: d.verification.txtName, value: d.verification.txtValue, note: t('serverdomains.records.txt_note') })
  return list
}
function check(d: S['ServerDomain']) {
  void run(() => unwrap(api.POST('/server-domains/{serverDomainId}/check', { params: { path: { serverDomainId: d.id } } })), t('serverdomains.checked'), async () => {
    await table.reload()
    records.value = table.items.value.find((r) => r.id === d.id) ?? d
  })
}
function disconnect(d: S['ServerDomain']) {
  confirmPlan({
    title: t('serverdomains.disconnect_title', { hostname: d.hostname }),
    request: (confirm) => api.DELETE('/server-domains/{serverDomainId}', { params: { path: { serverDomainId: d.id } }, body: { confirm } }),
    onDone: () => { push(t('serverdomains.disconnected')); void table.reload() },
  })
}
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('serverdomains.intro') }}</p>
    <p v-if="failure" class="err" role="alert">{{ failure }}</p>
    <ListView :table="table" :columns="columns" :row-key="(d) => d.id" :caption="t('serverdomains.title')" :empty-title="t('serverdomains.empty')" :empty-text="t('serverdomains.empty_hint')" :empty-icon="Globe" :searchable="false">
      <template #actions><Button variant="primary" :icon="Plus" @click="adding = true">{{ t('serverdomains.connect') }}</Button></template>
      <template #empty-action><Button variant="primary" :icon="Plus" @click="adding = true">{{ t('serverdomains.connect') }}</Button></template>
      <template #cell-hostname="{ row }">
        <div class="stack-s">
          <span class="row"><strong>{{ row.hostname }}</strong><Badge v-if="row.isDefault" tone="info" :icon="Star">{{ t('serverdomains.default_badge') }}</Badge></span>
          <span class="small muted">{{ t('serverdomains.addresses', { count: row.temporaryAddresses ?? 0 }) }} · <code>{{ row.exampleAddress }}</code></span>
        </div>
      </template>
      <template #cell-status="{ row }">
        <div class="stack-s">
          <StatusBadge kind="serverdomain" :value="row.status" />
          <span v-if="row.lastErrorCode" class="small err">{{ t(row.lastErrorCode, { hostname: row.hostname }) }}</span>
        </div>
      </template>
      <template #cell-health="{ row }">
        <div class="stack-s small">
          <span>{{ t('serverdomains.check.record', { state: t(`serverdomains.record.${row.record?.status ?? 'unknown'}`) }) }}</span>
          <span>{{ t('serverdomains.check.certificate', { state: t(`serverdomains.certificate.${row.certificate?.status ?? 'none'}`) }) }}</span>
          <span v-if="row.certificate?.notAfter" class="muted">{{ t('serverdomains.valid_until', { date: formatDate(row.certificate.notAfter, 'short') }) }}</span>
        </div>
      </template>
      <template #cell-selectable="{ row }">
        <label class="chk"><input type="checkbox" :checked="row.customerSelectable" :aria-label="t('serverdomains.customer_selectable_for', { hostname: row.hostname })" @change="patch(row, { customerSelectable: ($event.target as HTMLInputElement).checked })" /><span class="small">{{ t('serverdomains.customer_selectable') }}</span></label>
      </template>
      <template #cell-actions="{ row }">
        <div class="row end">
          <IconButton :icon="Star" :label="row.isDefault ? t('serverdomains.is_default') : t('serverdomains.make_default')" :pressed="row.isDefault" :disabled="row.isDefault || row.status !== 'ready'" @click="patch(row, { isDefault: true })" />
          <Button size="s" variant="ghost" :icon="ListTree" @click="records = row">{{ t('serverdomains.records.button') }}</Button>
          <Button size="s" variant="ghost" :icon="Activity" @click="check(row)">{{ t('serverdomains.check_now') }}</Button>
          <Button size="s" variant="ghost" :icon="Unplug" :disabled="row.status === 'disconnecting'" @click="disconnect(row)">{{ t('serverdomains.disconnect') }}</Button>
        </div>
      </template>
    </ListView>
    <Dialog v-if="records" :title="t('serverdomains.records.title', { hostname: records.hostname })" @close="records = null">
      <p class="muted">{{ t('serverdomains.records.intro') }}</p>
      <p class="state">
        <CheckCircle2 v-if="records.record?.status === 'ok'" :size="16" class="ok" aria-hidden="true" /><XCircle v-else :size="16" class="bad" aria-hidden="true" />
        {{ t('serverdomains.check.record', { state: t(`serverdomains.record.${records.record?.status ?? 'unknown'}`) }) }}
      </p>
      <div v-for="r in recordList(records)" :key="r.type + r.name" class="rec">
        <strong>{{ r.type }}</strong>
        <CopyField :label="t('serverdomains.records.name')" :value="r.name" />
        <CopyField :label="t('serverdomains.records.value')" :value="r.value" />
        <p v-if="r.note" class="small muted">{{ r.note }}</p>
      </div>
      <p v-if="!recordList(records).length" class="small muted">{{ t('serverdomains.records.none') }}</p>
      <template #footer>
        <Button variant="ghost" :icon="Activity" @click="check(records)">{{ t('serverdomains.check_now') }}</Button>
        <Button variant="primary" @click="records = null">{{ t('common.close') }}</Button>
      </template>
    </Dialog>
    <ServerDomainWizard v-if="adding" :node-id="nodeId" @close="adding = false" @changed="table.reload()" />
  </div>
</template>

<style scoped>
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
.rec { display: grid; gap: var(--sp-2); padding: var(--sp-3) 0; border-top: 1px solid var(--border); }
.state { display: flex; gap: var(--sp-2); align-items: center; }
.ok { color: var(--ok); } .bad { color: var(--danger); }
</style>
