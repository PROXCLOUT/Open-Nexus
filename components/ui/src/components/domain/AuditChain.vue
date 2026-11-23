<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldCheck, OctagonAlert, Link2, Cloud } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useTable } from '@/composables/useTable'
import { formatDate } from '@/utils/format'
import ListView from './ListView.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Chain verification (prev_hash chain, gaps, offsite copy) and the signed checkpoints. "Intact" only after an actual check. */
const { t } = useI18n()
const result = ref<S['AuditVerification'] | null>(null)
const busy = ref(false)
const error = ref('')
async function verify() {
  busy.value = true
  error.value = ''
  try { result.value = await unwrap(api.GET('/system/audit/verify')) } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
const table = useTable<S['AuditCheckpoint']>((p) => unwrap(api.GET('/system/audit/checkpoints', { params: { query: query(p) } })), { sort: '-seq' })
const columns = computed(() => [
  { key: 'seq', label: 'seq', sortable: true },
  { key: 'at', label: t('audit.time') },
  { key: 'hash', label: 'hash', hideSmall: true },
  { key: 'keyId', label: t('audit.key_id'), hideSmall: true },
  { key: 'exportedAt', label: t('audit.exported') },
])
</script>

<template>
  <div class="stack">
    <StepIntro :what="t('audit.chain_what')" :next="t('audit.chain_next')" />
    <Card :title="t('audit.verify_title')">
      <template #actions><Button variant="primary" :icon="Link2" :busy="busy" @click="verify">{{ t('audit.verify_now') }}</Button></template>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <p v-else-if="!result" class="muted">{{ t('audit.not_verified') }}</p>
      <div v-else class="stack">
        <p class="res">
          <Badge v-if="result.ok" tone="ok" :icon="ShieldCheck">{{ t('audit.chain_intact') }}</Badge>
          <Badge v-else tone="danger" :icon="OctagonAlert">{{ t('audit.chain_broken') }}</Badge>
          {{ t('audit.verified_range', { from: result.fromSeq, to: result.toSeq, events: result.events, when: formatDate(result.checkedAt) }) }}
        </p>
        <p v-if="result.brokenAt" class="err" role="alert">{{ t('audit.broken_at', { seq: result.brokenAt.seq, reason: t(`audit.break.${result.brokenAt.reason}`) }) }}</p>
        <p class="res">
          <Badge :tone="result.offsite.ok ? 'ok' : 'warn'" :icon="Cloud">{{ result.offsite.ok ? t('audit.offsite_ok') : t('audit.offsite_lag') }}</Badge>
          {{ t('audit.offsite_detail', { lag: result.offsite.lagEvents, seq: result.offsite.lastExportedSeq ?? 0 }) }}
        </p>
        <p v-if="result.lastCheckpointSeq" class="small muted">{{ t('audit.last_checkpoint', { seq: result.lastCheckpointSeq }) }}</p>
      </div>
    </Card>
    <ListView :table="table" :columns="columns" :row-key="(c) => c.id" :caption="t('audit.checkpoints')" :empty-title="t('audit.checkpoints_empty')" :empty-text="t('audit.checkpoints_empty_hint')" :empty-icon="Link2" :searchable="false">
      <template #cell-at="{ row }">{{ formatDate(row.at) }}</template>
      <template #cell-hash="{ row }"><code class="small" :title="row.hash">{{ row.hash.slice(0, 22) }}…</code></template>
      <template #cell-exportedAt="{ row }"><template v-if="row.exportedAt">{{ formatDate(row.exportedAt) }}</template><Badge v-else tone="warn">{{ t('audit.not_exported') }}</Badge></template>
    </ListView>
  </div>
</template>

<style scoped>
.res { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin: 0; }
p { margin: 0; }
</style>
