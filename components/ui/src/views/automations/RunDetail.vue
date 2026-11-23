<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RotateCcw } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from '@/components/domain/LoadState.vue'
import StatusBadge from '@/components/ui/StatusBadge.vue'
import CodeBlock from '@/components/ui/CodeBlock.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import type { S } from '@/api/types'

/** One run with per-step input, output, duration and error. Everything is shown as text. */
const props = defineProps<{ automationId: string; runId: string }>()
const emit = defineEmits<{ retried: [] }>()
const { t, te } = useI18n()
const { can } = useAuth()
const { push } = useToasts()

const { data: run, loading, error, reload } = useLoad(() => unwrap(api.GET('/automations/{automationId}/runs/{runId}', { params: { path: { automationId: props.automationId, runId: props.runId } } })))

const json = (v: unknown) => JSON.stringify(v, null, 2)
function err(e?: { code?: string; params?: Record<string, unknown> } | null) {
  if (!e?.code) return ''
  return te(e.code) ? t(e.code, (e.params ?? {}) as Record<string, unknown>) : e.code
}
async function retry() {
  try {
    await unwrap(api.POST('/automations/{automationId}/runs/{runId}/retry', { params: { path: { automationId: props.automationId, runId: props.runId } } }))
    push(t('automations.retried'))
    emit('retried')
  } catch (e) { push(errorMessage(e), 'danger') }
}
const stepOf = (s: S['StepRun']) => s
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!run" :lines="5" @retry="reload">
    <div v-if="run" class="stack">
      <div class="row between">
        <div class="row"><StatusBadge kind="run" :value="run.status" /><span class="small muted">{{ t('automations.run_started', { date: formatDate(run.startedAt) }) }} · {{ t(`automations.trigger_${run.trigger.type}`) }}<template v-if="run.durationMs != null"> · {{ `${run.durationMs} ms` }}</template></span></div>
        <Button v-if="run.status === 'failed' && can('automation.manage')" :icon="RotateCcw" @click="retry">{{ t('automations.retry') }}</Button>
      </div>
      <p v-if="run.error" class="err" role="alert">{{ err(run.error) }} <span v-if="run.error.stepId" class="small">({{ run.error.stepId }})</span></p>
      <ol class="plain stack">
        <li v-for="s in run.steps ?? []" :key="stepOf(s).stepId">
          <Card>
            <div class="row between">
              <div class="row"><strong>{{ s.stepId }}</strong><span class="small muted">{{ t(`automations.step.${s.type}`) }}</span></div>
              <div class="row"><span v-if="s.durationMs != null" class="small muted">{{ `${s.durationMs} ms` }}</span><StatusBadge kind="step" :value="s.status" /></div>
            </div>
            <p v-if="s.error" class="err small">{{ err(s.error) }}</p>
            <div class="io">
              <div v-if="s.input"><h3 class="small">{{ t('automations.input') }}</h3><CodeBlock :text="json(s.input)" :label="t('automations.input')" max-height="14rem" /></div>
              <div v-if="s.output"><h3 class="small">{{ t('automations.output') }}</h3><CodeBlock :text="json(s.output)" :label="t('automations.output')" max-height="14rem" /></div>
            </div>
          </Card>
        </li>
      </ol>
    </div>
  </LoadState>
</template>

<style scoped>
.io { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(min(100%, 18rem), 1fr)); margin-top: var(--sp-2); }
</style>
