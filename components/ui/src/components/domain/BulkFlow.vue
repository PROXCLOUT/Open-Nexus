<script setup lang="ts">
import { computed, onMounted, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ListChecks, Eye, ShieldCheck, Play, Ban, RotateCcw, AlertTriangle, ExternalLink } from 'lucide-vue-next'
import { api, unwrap, query } from '@/composables/useApi'
import { useBulkFlow, type BulkOnError, type BulkResource, type BulkSend, type BulkFetch } from '@/composables/useBulk'
import { usePolling } from '@/composables/usePolling'
import { useAuth } from '@/composables/useAuth'
import { BULK_ACTIONS, buildParams, paramKey, paramsComplete } from '@/views/bulk/actions'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import JsonField from '@/components/ui/JsonField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks, { type HowStep } from '@/components/ui/HowItWorks.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import PlanSteps from './PlanSteps.vue'
import BulkProgress from './BulkProgress.vue'

/**
 * Bulk action dialog: choose parameters -> preview per item (would change / skipped + reason / not allowed) ->
 * confirm exactly this plan (`planHash`) -> parent job with per-item results, retry failed, cancel.
 */
const props = defineProps<{
  resource: BulkResource
  action: string
  target: { ids?: string[]; filter?: Record<string, unknown> }
  count: number
  send?: BulkSend
  fetchOp?: BulkFetch
}>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t, te } = useI18n()
const { simple } = useAuth()

const def = computed(() => BULK_ACTIONS[props.resource].find((a) => a.id === props.action)!)
const flow = useBulkFlow(props.send, props.fetchOp)
const values = reactive<Record<string, unknown>>({})
const onError = ref<BulkOnError>('continue')
const concurrency = ref('5')
const planned = ref(false)

const plans = ref<{ value: string; label: string }[]>([])
const nodes = ref<{ value: string; label: string }[]>([])
const optionsLoading = ref(false)

onMounted(async () => {
  const needs = def.value.params.map((p) => p.kind)
  if (needs.includes('plan') || needs.includes('node')) {
    optionsLoading.value = true
    try {
      if (needs.includes('plan')) plans.value = (await unwrap(api.GET('/plans', { params: { query: query({ perPage: 100 }) } }))).items.map((p) => ({ value: p.id, label: p.name }))
      if (needs.includes('node')) nodes.value = (await unwrap(api.GET('/system/nodes', { params: { query: query({ perPage: 100 }) } }))).items.map((n) => ({ value: n.id, label: n.name }))
    } catch { /* the select stays empty; the server validates anyway */ } finally { optionsLoading.value = false }
  }
  if (!def.value.params.length) await startPlan()
})

async function startPlan() {
  planned.value = true
  await flow.makePlan({
    resource: props.resource, action: props.action, params: buildParams(def.value, values), ...props.target,
    onError: onError.value, concurrency: Number(concurrency.value) || 5,
  })
}

async function run() {
  // Options may change after the preview: they are not part of the plan hash.
  if (flow.spec.value) flow.spec.value = { ...flow.spec.value, onError: onError.value, concurrency: Number(concurrency.value) || 5 }
  await flow.confirm()
}

usePolling(async () => { if (flow.phase.value === 'running') await flow.refresh() }, 1500)

const OUT_TONE: Record<string, Tone> = { would_change: 'ok', skipped: 'neutral', forbidden: 'danger' }
const reason = (r?: { code: string; params?: Record<string, unknown> } | null) => (r ? (te(r.code) ? t(r.code, r.params ?? {}) : t('bulk.reason_unknown', { code: r.code })) : '')
const preview = (p?: Record<string, unknown>) => (p ? Object.entries(p).map(([k, v]) => `${k}: ${typeof v === 'object' ? JSON.stringify(v) : String(v)}`).join(', ') : '')
const warn = (w: { key: string; params?: Record<string, unknown> }) => (te(w.key) ? t(w.key, w.params ?? {}) : w.key)

const stage = computed(() => (flow.phase.value === 'running' || flow.phase.value === 'done' || flow.phase.value === 'starting' ? 'run' : flow.plan.value ? 'confirm' : 'params'))
const steps = computed<HowStep[]>(() => [
  { id: 'params', label: t('bulk.how.choose'), icon: ListChecks },
  { id: 'confirm', label: t('bulk.how.preview'), icon: Eye },
  { id: 'sign', label: t('bulk.how.confirm'), icon: ShieldCheck },
  { id: 'run', label: t('bulk.how.run'), icon: Play },
])
const current = computed(() => (stage.value === 'confirm' ? 'confirm' : stage.value === 'run' ? (flow.phase.value === 'done' ? 'end' : 'run') : 'params'))
const canPlan = computed(() => paramsComplete(def.value, values) && !flow.phase.value.match(/planning/))
const actionLabel = computed(() => t(`bulk.action.${props.resource}.${props.action}`))
const finished = computed(() => flow.phase.value === 'done')

function close() { if (flow.operation.value) emit('done'); emit('close') }

const enumOptions = (kind: string) => (kind === 'tier' ? ['standard', 'professional', 'enterprise'] : kind === 'role' ? ['developer', 'editor', 'readonly'] : ['off', 'security_only', 'minor'])
</script>

<template>
  <Dialog :title="t('bulk.flow_title', { action: actionLabel })" size="l" @close="close">
    <StepIntro :what="simple ? t('bulk.intro.what.simple', { count }) : t('bulk.intro.what', { count })" :next="simple ? t('bulk.intro.next.simple') : t('bulk.intro.next')" />
    <HowItWorks :steps="steps" :current="current" :label="t('bulk.how.label')" />

    <!-- 1: parameters -->
    <form v-if="stage === 'params' && def.params.length" id="bulk-params" class="form" @submit.prevent="startPlan">
      <Skeleton v-if="optionsLoading" :lines="2" />
      <template v-for="p in def.params" :key="p.id">
        <SelectField
          v-if="p.kind === 'plan'" v-model="values[p.id] as string" :label="t('bulk.param.plan_id')" :options="plans" :empty="t('bulk.choose')" required
          :hint="t('bulk.param.plan_id_hint')" :help="t('bulk.param.plan_id_help')" :example="t('bulk.param.plan_id_example')"
        />
        <SelectField
          v-else-if="p.kind === 'node'" v-model="values[p.id] as string" :label="t('bulk.param.node_id')" :options="nodes" :empty="t('bulk.choose')" required
          :hint="t('bulk.param.node_id_hint')" :help="t('bulk.param.node_id_help')" :example="t('bulk.param.node_id_example')"
        />
        <SelectField
          v-else-if="p.kind === 'tier' || p.kind === 'role' || p.kind === 'auto'" v-model="values[p.id] as string" :label="t(`bulk.param.${paramKey(p.kind === 'auto' ? 'policy' : p.id)}`)" required
          :options="enumOptions(p.kind).map((v) => ({ value: v, label: t(`bulk.param.${p.kind}.${v}`) }))" :empty="t('bulk.choose')"
          :hint="t(`bulk.param.${paramKey(p.kind === 'auto' ? 'policy' : p.id)}_hint`)" :help="t(`bulk.param.${paramKey(p.kind === 'auto' ? 'policy' : p.id)}_help`)" :example="t(`bulk.param.${paramKey(p.kind === 'auto' ? 'policy' : p.id)}_example`)"
        />
        <TextField
          v-else-if="p.kind === 'email'" v-model="values[p.id] as string" type="email" :label="t('bulk.param.email')" required
          :hint="t('bulk.param.email_hint')" :help="t('bulk.param.email_help')" :example="t('bulk.param.email_example')"
        />
        <TextField
          v-else-if="p.kind === 'text'" v-model="values[p.id] as string" mono :label="t('bulk.param.to_version')"
          :hint="t('bulk.param.to_version_hint')" :help="t('bulk.param.to_version_help')" :example="t('bulk.param.to_version_example')"
        />
        <JsonField
          v-else v-model="values[p.id]" :label="t(`bulk.param.${paramKey(p.id)}`)" :hint="t(`bulk.param.${paramKey(p.id)}_hint`)"
          :help="t(`bulk.param.${paramKey(p.id)}_help`)" :example="t(`bulk.param.${paramKey(p.id)}_example`)"
        />
      </template>
    </form>
    <Skeleton v-if="flow.phase.value === 'planning'" :lines="4" />
    <p v-if="flow.error.value && !flow.plan.value" class="err" role="alert">{{ flow.error.value }}</p>

    <!-- 2: preview -->
    <template v-if="stage === 'confirm' && flow.plan.value">
      <p v-if="flow.replanned.value" class="warn" role="alert"><AlertTriangle :size="16" aria-hidden="true" /> {{ t('bulk.replanned') }}</p>
      <ul class="tiles plain" :aria-label="t('bulk.preview.totals')">
        <li><strong>{{ flow.plan.value.totals.total }}</strong> {{ t('bulk.totals.total') }}</li>
        <li class="ok"><strong>{{ flow.plan.value.totals.wouldChange }}</strong> {{ t('bulk.outcome.would_change') }}</li>
        <li><strong>{{ flow.plan.value.totals.skipped }}</strong> {{ t('bulk.outcome.skipped') }}</li>
        <li class="bad"><strong>{{ flow.plan.value.totals.forbidden }}</strong> {{ t('bulk.outcome.forbidden') }}</li>
      </ul>
      <div class="scroll">
        <table>
          <caption class="sr-only">{{ t('bulk.preview.title') }}</caption>
          <thead><tr><th scope="col">{{ t('bulk.col.name') }}</th><th scope="col">{{ t('bulk.col.outcome') }}</th><th scope="col">{{ t('bulk.col.detail') }}</th></tr></thead>
          <tbody>
            <tr v-for="it in flow.plan.value.items" :key="it.id" :class="`o-${it.outcome}`">
              <td class="nm">{{ it.name }}</td>
              <td><Badge :tone="OUT_TONE[it.outcome]">{{ t(`bulk.outcome.${it.outcome}`) }}</Badge></td>
              <td class="small">
                <template v-if="it.outcome === 'would_change'">{{ preview(it.preview) }}</template>
                <template v-else>{{ reason(it.reason) }}</template>
                <span v-for="(w, i) in it.warnings ?? []" :key="i" class="muted block">{{ warn(w) }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <PlanSteps :plan="flow.plan.value" />
      <div class="opts">
        <SelectField
          v-model="onError" :label="t('bulk.options.on_error')" :hint="t('bulk.options.on_error_hint')" :help="t('bulk.options.on_error_help')" :example="t('bulk.options.on_error_example')"
          :options="[{ value: 'continue', label: t('bulk.on_error.continue') }, { value: 'stop', label: t('bulk.on_error.stop') }]"
        />
        <SelectField
          v-if="!simple" v-model="concurrency" :label="t('bulk.options.concurrency')" :hint="t('bulk.options.concurrency_hint')" :help="t('bulk.options.concurrency_help')" :example="t('bulk.options.concurrency_example')"
          :options="[1, 2, 5, 10].map((n) => ({ value: String(n), label: String(n) }))"
        />
      </div>
      <p v-if="flow.plan.value.destructive" class="warn"><AlertTriangle :size="16" aria-hidden="true" /> {{ t('plan.destructive_warning') }}</p>
      <p v-if="flow.nothingToDo.value" class="muted">{{ t('bulk.nothing_to_do') }}</p>
      <p v-if="flow.error.value" class="err" role="alert">{{ flow.error.value }}</p>
    </template>

    <!-- 3: progress -->
    <template v-if="stage === 'run' && flow.operation.value">
      <BulkProgress :operation="flow.operation.value" />
      <p v-if="flow.error.value" class="err" role="alert">{{ flow.error.value }}</p>
      <p v-if="finished" class="muted">
        <Button variant="ghost" size="s" :icon="ExternalLink" :to="`/bulk/${flow.operation.value.id}`" @click="close">{{ t('bulk.open_detail') }}</Button>
      </p>
    </template>
    <p v-else-if="stage === 'run'" class="muted" role="status">{{ t('bulk.starting') }}</p>

    <template #footer>
      <Button v-if="!finished" variant="ghost" @click="close">{{ stage === 'run' ? t('common.close') : t('common.cancel') }}</Button>
      <Button v-if="stage === 'params' && def.params.length" variant="primary" type="submit" form="bulk-params" :busy="flow.phase.value === 'planning'" :disabled="!canPlan">{{ t('bulk.show_preview') }}</Button>
      <Button
        v-if="stage === 'confirm'" :variant="flow.plan.value?.destructive ? 'danger' : 'primary'" :busy="flow.phase.value === 'starting'" :disabled="flow.nothingToDo.value" @click="run"
      >{{ t('bulk.confirm', { count: flow.plan.value?.totals.wouldChange ?? 0 }) }}</Button>
      <Button v-if="stage === 'run' && !finished" variant="ghost" :icon="Ban" @click="flow.cancel">{{ t('bulk.cancel') }}</Button>
      <Button v-if="finished && flow.failedCount.value > 0" :icon="RotateCcw" @click="flow.retryFailed">{{ t('bulk.retry_failed', { count: flow.failedCount.value }) }}</Button>
      <Button v-if="finished" variant="primary" @click="close">{{ t('common.close') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.tiles { display: grid; grid-template-columns: repeat(auto-fit, minmax(7.5rem, 1fr)); gap: var(--sp-2); }
.tiles li { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-2) var(--sp-3); display: grid; font-size: var(--fs-s); color: var(--text-2); }
.tiles strong { font-size: var(--fs-xl); color: var(--text); font-variant-numeric: tabular-nums; }
.tiles .ok strong { color: var(--ok); } .tiles .bad strong { color: var(--danger); }
.scroll :deep(.wrap) { max-height: none; overflow: visible; }
.scroll { overflow: auto; max-height: 20rem; border: 1px solid var(--border); border-radius: var(--radius); }
table { width: 100%; border-collapse: collapse; font-size: var(--fs-s); }
th { position: sticky; top: 0; background: var(--surface-2); text-align: left; padding: var(--sp-2) var(--sp-3); font-size: var(--fs-xs); text-transform: uppercase; letter-spacing: 0.04em; color: var(--text-2); }
td { padding: var(--sp-2) var(--sp-3); border-top: 1px solid var(--border); vertical-align: top; }
.nm { overflow-wrap: anywhere; font-weight: 600; }
.block { display: block; }
.opts { display: grid; grid-template-columns: repeat(auto-fit, minmax(14rem, 1fr)); gap: var(--sp-3); }
.warn { display: flex; gap: var(--sp-2); align-items: center; color: var(--warn); margin: 0; font-weight: 600; }
.err { margin: 0; }
</style>
