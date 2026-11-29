<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { AlertTriangle, Flame, KeyRound, RotateCcw, Trash2 } from 'lucide-vue-next'
import { useBulkDelete, type DeleteFetch, type DeleteItem, type DeleteSend } from '@/composables/useBulkDelete'
import { useDeletionPolicy } from '@/composables/useDeletionPolicy'
import { usePolling } from '@/composables/usePolling'
import type { DeleteMode } from '@/views/bulk/deleteKinds'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import Badge from '@/components/ui/Badge.vue'
import PlanSteps from './PlanSteps.vue'
import BulkProgress from './BulkProgress.vue'

/**
 * "Auswahl löschen" / "Sofort endgültig löschen" for a multi-selection: reason first (deletion policy), then ONE plan for everything (what goes, what is skipped and
 * why, how many signatures), then the confirmation (for "sofort endgültig": the typed number and one passkey signature per server), then progress per item.
 * Nothing is executed before the last confirmation; the server checks the right for every single item.
 */
const props = defineProps<{ items: DeleteItem[]; mode: DeleteMode; send?: DeleteSend; fetchOp?: DeleteFetch }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t, te } = useI18n()
const { policy, reasonRequired } = useDeletionPolicy()
const flow = useBulkDelete(props.send, props.fetchOp)
const reason = ref('')
const typed = ref('')
const purge = computed(() => props.mode === 'purge_now')

const reasonOk = computed(() => reason.value.trim().length >= 3 || (!reasonRequired.value && reason.value.trim() === ''))
const countOk = computed(() => !purge.value || typed.value.trim() === String(flow.wouldChange.value))
const stage = computed(() => (flow.operation.value ? 'run' : flow.plan.value ? 'plan' : 'form'))
const busy = computed(() => ['planning', 'signing', 'starting'].includes(flow.phase.value))
const skipped = computed(() => (flow.plan.value?.items ?? []).filter((i) => i.outcome !== 'would_change').map((i) => ({ ...i, type: (i as { type?: string }).type ?? '' })))
const totals = computed(() => flow.plan.value?.deletion.totals)

usePolling(async () => { if (flow.phase.value === 'running') await flow.refresh() }, 1500)

const reasonText = (r?: { code: string; params?: Record<string, unknown> } | null) => (r ? (te(r.code) ? t(r.code, r.params ?? {}) : t('bulk.reason_unknown', { code: r.code })) : '')
const typeLabel = (type: string) => t(`bulkdelete.type.${type}`)

async function plan() { await flow.makePlan(props.items, props.mode, reason.value.trim()) }
async function run() { await flow.confirm(Number(typed.value.trim()) || undefined) }
function close() { if (flow.operation.value) emit('done'); emit('close') }
</script>

<template>
  <Dialog :title="t(purge ? 'bulkdelete.title_purge' : 'bulkdelete.title_delete', { count: items.length })" size="l" @close="close">
    <!-- 1: reason -->
    <template v-if="stage === 'form'">
      <p class="warn"><AlertTriangle :size="18" aria-hidden="true" /> <strong>{{ t(purge ? 'bulkdelete.warning_purge' : 'bulkdelete.warning_delete', { count: items.length }) }}</strong></p>
      <p class="muted">{{ t(purge ? 'bulkdelete.intro_purge' : 'bulkdelete.intro_delete') }}</p>
      <TextField
        v-model="reason" multiline :rows="3" :required="reasonRequired" data-test="bulkdelete-reason" :label="t('purge.reason')" :hint="t('bulkdelete.reason_hint')"
        :help="t('purge.reason_help')" :example="t('purge.reason_example')" :placeholder="t('purge.reason_example')"
      />
      <p v-if="policy?.operator" class="why muted small" data-test="deletion-policy">
        <KeyRound :size="14" aria-hidden="true" /> {{ t(reasonRequired ? 'deletion.policy.reason_required' : 'deletion.policy.reason_optional') }} {{ t(policy.confirmMethod === 'passkey' ? 'deletion.policy.method_passkey' : 'deletion.policy.method_password') }}
      </p>
      <p v-if="purge" class="why muted small"><KeyRound :size="14" aria-hidden="true" /> {{ t('bulkdelete.why_signatures') }}</p>
      <p v-if="flow.error.value" class="err" role="alert">{{ flow.error.value }}</p>
    </template>

    <!-- 2: one plan for the whole selection -->
    <template v-else-if="stage === 'plan' && flow.plan.value">
      <p class="muted">{{ t('plan.intro') }}</p>
      <PlanSteps :plan="{ action: flow.plan.value.action, steps: flow.plan.value.steps, destructive: true }" />
      <ul v-if="totals" class="tot plain" data-test="bulkdelete-totals">
        <li v-for="k in ['items', 'cells', 'services', 'databases', 'domains', 'backups'] as const" :key="k" :class="{ zero: !totals[k] }"><Badge :tone="k === 'items' ? 'info' : 'neutral'">{{ t(`bulkdelete.total.${k}`) }}: {{ totals[k] }}</Badge></li>
      </ul>
      <section v-if="skipped.length" class="skipped" :aria-label="t('bulkdelete.skipped_title')" data-test="bulkdelete-skipped">
        <h4>{{ t('bulkdelete.skipped_title', { count: skipped.length }) }}</h4>
        <ul class="plain">
          <li v-for="i in skipped" :key="i.id">
            <Badge :tone="i.outcome === 'forbidden' ? 'danger' : 'neutral'">{{ t(`bulk.outcome.${i.outcome}`) }}</Badge>
            <strong>{{ i.name }}</strong> <span class="muted small">({{ typeLabel(i.type) }})</span>
            <span class="small">{{ reasonText(i.reason) }}</span>
          </li>
        </ul>
      </section>
      <section v-if="purge && flow.batches.value.length" class="sigs" data-test="bulkdelete-signatures">
        <h4><KeyRound :size="14" aria-hidden="true" /> {{ t('bulkdelete.signatures_title', { count: flow.batches.value.length }) }}</h4>
        <ul class="plain small">
          <li v-for="b in flow.batches.value" :key="b.index">{{ t('bulkdelete.signature_line', { n: b.index, of: b.of, server: b.nodeName, cells: b.cells.length }) }}</li>
        </ul>
      </section>
      <p v-if="flow.nothingToDo.value" class="muted" role="status">{{ t('bulk.nothing_to_do') }}</p>
      <TextField
        v-else-if="purge" v-model="typed" required mono data-test="bulkdelete-count" :label="t('bulkdelete.type_count', { count: flow.wouldChange.value })" :hint="t('bulkdelete.type_count_hint')"
        :example="String(flow.wouldChange.value)" :placeholder="String(flow.wouldChange.value)" autocomplete="off"
      />
      <p v-if="flow.error.value" class="err" role="alert">{{ flow.error.value }}</p>
    </template>

    <!-- 3: progress per item -->
    <template v-else-if="flow.operation.value">
      <BulkProgress :operation="flow.operation.value" />
      <p v-if="flow.error.value" class="err" role="alert">{{ flow.error.value }}</p>
    </template>

    <template #footer>
      <template v-if="stage === 'form'">
        <Button variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
        <Button variant="danger" :icon="purge ? Flame : Trash2" :disabled="!reasonOk" :busy="flow.phase.value === 'planning'" data-test="bulkdelete-plan" @click="plan">{{ t('purge.show_plan') }}</Button>
      </template>
      <template v-else-if="stage === 'plan'">
        <Button variant="ghost" @click="close">{{ t('common.cancel') }}</Button>
        <Button
          variant="danger" :icon="purge ? Flame : Trash2" :disabled="flow.nothingToDo.value || !countOk" :busy="busy" data-test="bulkdelete-confirm" @click="run"
        >{{ flow.phase.value === 'signing' && flow.signing.value ? t('bulkdelete.signature_progress', { n: flow.signing.value.n, of: flow.signing.value.of, server: flow.signing.value.server }) : t(purge ? 'bulkdelete.confirm_purge' : 'bulkdelete.confirm_delete', { count: flow.wouldChange.value }) }}</Button>
      </template>
      <template v-else>
        <Button v-if="flow.phase.value === 'done' && flow.failedCount.value > 0 && !purge" variant="secondary" :icon="RotateCcw" @click="flow.retryFailed()">{{ t('bulk.retry_failed', { count: flow.failedCount.value }) }}</Button>
        <Button variant="primary" @click="close">{{ t('common.close') }}</Button>
      </template>
    </template>
  </Dialog>
</template>

<style scoped>
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--danger); margin: 0; }
.why { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; }
.tot { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.tot .zero { opacity: 0.55; }
.skipped, .sigs { border-top: 1px dashed var(--border); padding-top: var(--sp-3); display: grid; gap: var(--sp-2); }
.skipped h4, .sigs h4 { margin: 0; display: flex; gap: var(--sp-2); align-items: center; }
.skipped ul { display: grid; gap: var(--sp-1); max-height: 12rem; overflow: auto; }
.skipped li { display: flex; gap: var(--sp-2); flex-wrap: wrap; align-items: baseline; }
</style>
