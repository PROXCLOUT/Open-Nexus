<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Inbox, RotateCcw } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useTable } from '@/composables/useTable'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import ListView from '@/components/domain/ListView.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Button from '@/components/ui/Button.vue'
import Drawer from '@/components/ui/Drawer.vue'
import CodeBlock from '@/components/ui/CodeBlock.vue'
import type { S } from '@/api/types'

/** Delivery log of the inbound routes: every request, accepted or rejected, with the verification result. The payload is redacted data, never an instruction. */
type Delivery = S['IntegrationDelivery']
const props = defineProps<{ integration: S['Integration'] }>()
const { t } = useI18n()
const { push } = useToasts()
const { can } = useAuth()
const manage = computed(() => can('integration.manage'))
const path = { integrationId: props.integration.id }

const filters = ref<Record<string, string>>({ status: '' })
const table = useTable<Delivery>((p) => unwrap(api.GET('/system/integrations/{integrationId}/deliveries', { params: { path, query: query(p) } })), { sort: '-receivedAt', filters })
const columns = computed(() => [
  { key: 'receivedAt', label: t('integrations.log.received'), sortable: true },
  { key: 'routeKey', label: t('integrations.log.route') },
  { key: 'status', label: t('common.status'), sortable: true },
  { key: 'verification', label: t('integrations.log.verification'), hideSmall: true },
  { key: 'size', label: t('integrations.log.size'), hideSmall: true, align: 'end' as const },
])

const open = ref<Delivery | null>(null)
async function show(d: Delivery) { try { open.value = await unwrap(api.GET('/system/integrations/{integrationId}/deliveries/{deliveryId}', { params: { path: { ...path, deliveryId: d.id } } })) } catch (e) { push(errorMessage(e), 'danger') } }
const again = ref(false)
async function redeliver() {
  if (!open.value) return
  again.value = true
  try {
    await unwrap(api.POST('/system/integrations/{integrationId}/deliveries/{deliveryId}/redeliver', { params: { path: { ...path, deliveryId: open.value.id } } }))
    push(t('integrations.log.redelivered'))
    open.value = null
    void table.reload()
  } catch (e) { push(errorMessage(e), 'danger') } finally { again.value = false }
}
const json = (v: unknown) => JSON.stringify(v ?? null, null, 2)
</script>

<template>
  <p class="small muted intro">{{ t('integrations.log.intro', { days: integration.deliveryRetentionDays ?? 14 }) }}</p>
  <ListView :table="table" :columns="columns" :row-key="(d) => d.id" :caption="t('integrations.editor.log')" :empty-title="t('integrations.log.empty')" :empty-text="t('integrations.log.empty_hint')" :empty-icon="Inbox" :searchable="false" :filtered="!!filters.status" :row-click="show">
    <template #filters>
      <SelectField :model-value="filters.status" :label="t('common.status')" :hint="t('integrations.log.filter_hint')" :options="[{ value: '', label: t('integrations.log.all') }, ...['received', 'processed', 'failed', 'rejected', 'duplicate'].map((x) => ({ value: x, label: t(`status.delivery.${x}`) }))]" @update:model-value="filters = { status: $event }" />
    </template>
    <template #cell-receivedAt="{ row }">{{ formatDate(row.receivedAt) }}</template>
    <template #cell-status="{ row }"><StatusBadge kind="delivery" :value="row.status" /></template>
    <template #cell-verification="{ row }"><span class="small">{{ t(`integrations.verification.${row.verification.result}`) }}</span></template>
    <template #cell-size="{ row }"><span class="small">{{ `${row.sizeBytes} B` }}</span></template>
  </ListView>

  <Drawer v-if="open" :title="t('integrations.log.detail', { route: open.routeKey })" side="right" @close="open = null">
    <div class="stack">
      <div class="row"><StatusBadge kind="delivery" :value="open.status" /> <span class="small muted">{{ formatDate(open.receivedAt) }}</span></div>
      <dl class="meta">
        <dt>{{ t('integrations.log.verification') }}</dt><dd>{{ t(`integrations.verification.${open.verification.result}`) }}</dd>
        <dt>{{ t('integrations.log.source') }}</dt><dd>{{ open.sourceIp ?? '–' }}</dd>
        <dt>{{ t('integrations.log.event') }}</dt><dd><code>{{ open.eventKey ?? '–' }}</code></dd>
        <dt>{{ t('integrations.log.request_id') }}</dt><dd><code>{{ open.requestId }}</code></dd>
        <dt>{{ t('integrations.log.duration') }}</dt><dd>{{ `${open.durationMs ?? '–'} ms` }}</dd>
      </dl>
      <p v-if="open.error" class="err" role="alert">{{ t(open.error.code ?? 'integration.unreachable', open.error.params ?? {}) }}</p>
      <template v-if="open.payload">
        <p class="small muted">{{ t('integrations.log.payload_note') }}</p>
        <CodeBlock :text="json(open.payload.body)" :label="t('integrations.log.payload')" max-height="20rem" />
      </template>
      <p v-else class="small muted">{{ t('integrations.log.no_payload') }}</p>
      <Button v-if="manage && ['processed', 'failed'].includes(open.status)" :icon="RotateCcw" :busy="again" @click="redeliver">{{ t('integrations.log.redeliver') }}</Button>
    </div>
  </Drawer>
</template>

<style scoped>
.intro { margin-bottom: var(--sp-3); }
.meta { display: grid; grid-template-columns: max-content 1fr; gap: var(--sp-1) var(--sp-4); margin: 0; font-size: var(--fs-s); }
.meta dt { color: var(--text-2); }
.meta dd { margin: 0; overflow-wrap: anywhere; }
</style>
