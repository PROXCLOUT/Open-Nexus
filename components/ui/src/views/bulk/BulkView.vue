<script setup lang="ts">
import { computed } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Ban, RotateCcw } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { useBulkFlow, FINISHED } from '@/composables/useBulk'
import { usePolling } from '@/composables/usePolling'
import { useCrumbTitle } from '@/composables/useCrumbs'
import { formatDate } from '@/utils/format'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import BulkProgress from '@/components/domain/BulkProgress.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'

/** One bulk action: per-item results with cause and next step of failures, retry of failed items, cancel. */
const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const id = computed(() => String(route.params.id))
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/bulk/operations/{bulkId}', { params: { path: { bulkId: id.value } } })))
const flow = useBulkFlow()
const running = computed(() => !!data.value && !FINISHED.includes(data.value.status))
usePolling(async () => { if (running.value || loading.value) await reload() }, 2000)
useCrumbTitle(computed(() => (data.value ? t(`bulk.action.${data.value.resource}.${data.value.action}`) : '')))

const TONES: Record<string, Tone> = { queued: 'neutral', running: 'info', succeeded: 'ok', partial: 'warn', failed: 'danger', canceled: 'neutral' }
async function retry() {
  if (!data.value) return
  flow.operation.value = data.value
  await flow.retryFailed()
  if (flow.operation.value && flow.operation.value.id !== data.value.id) await router.push(`/bulk/${flow.operation.value.id}`)
}
async function cancel() {
  if (!data.value) return
  flow.operation.value = data.value
  await flow.cancel()
  await reload()
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <template v-if="data">
      <PageHeader :title="t(`bulk.action.${data.resource}.${data.action}`)" :subtitle="t(`bulk.resource.${data.resource}`)">
        <template #status><Badge :tone="TONES[data.status]">{{ t(`bulk.status.${data.status}`) }}</Badge></template>
        <Button v-if="running" :icon="Ban" @click="cancel">{{ t('bulk.cancel') }}</Button>
        <Button v-if="!running && data.totals.failed > 0" variant="primary" :icon="RotateCcw" @click="retry">{{ t('bulk.retry_failed', { count: data.totals.failed }) }}</Button>
      </PageHeader>
      <p v-if="flow.error.value" class="err" role="alert">{{ flow.error.value }}</p>
      <Card>
        <dl class="facts small">
          <div><dt>{{ t('bulk.col.by') }}</dt><dd>{{ data.initiatedBy?.name ?? '–' }}</dd></div>
          <div><dt>{{ t('bulk.col.started') }}</dt><dd>{{ formatDate(data.startedAt ?? data.createdAt) }}</dd></div>
          <div><dt>{{ t('bulk.col.finished') }}</dt><dd>{{ formatDate(data.finishedAt) }}</dd></div>
          <div><dt>{{ t('bulk.options.on_error') }}</dt><dd>{{ t(`bulk.on_error.${data.onError}`) }}</dd></div>
          <div v-if="data.retryOf"><dt>{{ t('bulk.detail.retry_of') }}</dt><dd><RouterLink :to="`/bulk/${data.retryOf}`">{{ data.retryOf }}</RouterLink></dd></div>
        </dl>
        <BulkProgress :operation="data" />
      </Card>
    </template>
  </LoadState>
</template>

<style scoped>
.facts { display: grid; grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); gap: var(--sp-3); margin: 0 0 var(--sp-4); }
.facts dt { color: var(--text-2); }
.facts dd { margin: 0; font-weight: 600; }
</style>
