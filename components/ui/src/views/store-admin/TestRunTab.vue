<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { FlaskConical } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import EnvironmentPicker from '@/components/domain/EnvironmentPicker.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import CodeBlock from '@/components/ui/CodeBlock.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import InputsForm from '@/components/store/InputsForm.vue'
import { inputValues, type InputField } from '@/components/store/storeAdmin'
import type { Job, S } from '@/api/types'

/**
 * Tab "Testlauf": runs install and healthcheck of a saved version in a disposable clone of the chosen environment (no data, egress
 * limited to the declared targets). The environment itself is not touched. The output arrives when the job is done (secrets as `***`).
 */
const props = defineProps<{ itemId: string; version: string; inputs: InputField[]; dirty: boolean; hasScripts: boolean }>()
const { t } = useI18n()

const environmentId = ref('')
const values = ref<Record<string, string | boolean>>({})
const busy = ref(false)
const error = ref('')
const jobId = ref('')
const result = ref<S['StoreTestRunResult'] | null>(null)
const failure = ref('')
const canRun = computed(() => !!environmentId.value && !props.dirty && props.hasScripts && !busy.value)

async function run() {
  busy.value = true
  error.value = ''
  result.value = null
  failure.value = ''
  jobId.value = ''
  try {
    const job = await unwrap(api.POST('/system/store/items/{storeItemId}/versions/{version}/test-run', {
      params: { path: { storeItemId: props.itemId, version: props.version } }, body: { environmentId: environmentId.value, inputs: inputValues(values.value, props.inputs) },
    }))
    jobId.value = job.id
  } catch (e) { error.value = errorMessage(e); busy.value = false }
}
function done(job: Job) {
  busy.value = false
  if (job.status === 'succeeded') result.value = job.result as unknown as S['StoreTestRunResult']
  else failure.value = job.error?.code ?? 'error.unknown'
}
</script>

<template>
  <div class="stack">
    <p class="muted">{{ t('storeadmin.test.intro', { version }) }}</p>
    <p v-if="dirty" class="note" role="note">{{ t('storeadmin.test.save_first') }}</p>
    <p v-else-if="!hasScripts" class="note" role="note">{{ t('storeadmin.test.no_scripts') }}</p>
    <EnvironmentPicker v-model="environmentId" only-active />
    <p class="muted small">{{ t('storeadmin.test.environment_hint') }}</p>
    <section v-if="inputs.length" class="stack-s">
      <h3>{{ t('storeadmin.test.inputs') }}</h3>
      <InputsForm v-model="values" :fields="inputs" />
    </section>
    <div><Button variant="primary" :icon="FlaskConical" :busy="busy" :disabled="!canRun" @click="run">{{ t('storeadmin.test.run') }}</Button></div>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <JobProgress v-if="jobId" :key="jobId" :job-id="jobId" @done="done" />
    <section v-if="result" class="stack-s" aria-live="polite">
      <h3>{{ t('storeadmin.test.result') }} <Badge :tone="result.passed ? 'ok' : 'danger'">{{ result.passed ? t('storeadmin.test.passed') : t('storeadmin.test.failed') }}</Badge></h3>
      <article v-for="r in result.runs" :key="r.phase" class="stack-s run">
        <h4>{{ t(`storeadmin.phase.${r.phase}`) }} <Badge :tone="r.exitCode === 0 ? 'ok' : 'danger'">{{ t('storeadmin.test.exit', { code: r.exitCode }) }}</Badge><Badge v-if="r.timedOut" tone="warn">{{ t('storeadmin.test.timed_out') }}</Badge></h4>
        <CodeBlock :text="r.stdout || t('storeadmin.test.no_output')" :label="t('storeadmin.test.stdout')" max-height="20rem" />
        <CodeBlock v-if="r.stderr" :text="r.stderr" :label="t('storeadmin.test.stderr')" max-height="12rem" />
        <p v-if="r.truncated" class="muted small">{{ t('storeadmin.test.truncated') }}</p>
      </article>
      <p v-if="!result.runs.length" class="muted">{{ t('storeadmin.test.nothing_ran') }}</p>
    </section>
    <p v-if="failure" class="err" role="alert">{{ t('storeadmin.test.job_failed', { code: failure }) }}</p>
  </div>
</template>

<style scoped>
h3, h4 { margin: 0; display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.note { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 8%, var(--surface)); }
.run { padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius-l); }
</style>
