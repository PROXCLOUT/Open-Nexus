<script setup lang="ts">
import { computed, onBeforeUnmount, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Download, Power, RefreshCw, SlidersHorizontal } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Meter from '@/components/ui/Meter.vue'
import HelpDisclosure from '@/components/ui/HelpDisclosure.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import type { Job, S } from '@/api/types'

const props = defineProps<{ enabled: boolean; dirty: boolean }>()
const { t, te } = useI18n()
const { push } = useToasts()

type Runtime = S['AiRuntime']
const runtime = ref<Runtime | null>(null)
const loading = ref(false)
const jobId = ref('')
const removing = ref(false)
const error = ref('')
let timer: ReturnType<typeof setTimeout> | undefined

async function reload() {
  loading.value = true
  error.value = ''
  try {
    runtime.value = await unwrap(api.GET('/system/ai/runtime')) as Runtime
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    loading.value = false
  }
  schedule()
}
watch(() => props.enabled, () => { void reload() }, { immediate: true })

// while nexusd installs in the background the state is polled
function schedule() {
  clearTimeout(timer)
  if (runtime.value?.status === 'installing' || runtime.value?.status === 'stopping') timer = setTimeout(() => { void reload() }, 5000)
}
onBeforeUnmount(() => clearTimeout(timer))

const status = computed(() => runtime.value?.status ?? 'absent')
const statusLabel = computed(() => t(`settings.ai.runtime.status.${status.value}`))
const present = computed(() => status.value !== 'absent')
/** nexusd and control plane error codes (`ai.checksum_mismatch`) as readable text; unknown codes are shown as they are */
function codeText(code: string): string {
  const key = `settings.ai.runtime.err.${code.replace(/\./g, '_')}`
  return te(key) ? t(key) : code
}
const errorText = computed(() => (runtime.value?.error ? codeText(runtime.value.error) : ''))

async function install() {
  error.value = ''
  try {
    const job = (await unwrap(api.POST('/system/ai/runtime', { body: { action: 'install' } }))) as Job
    jobId.value = job.id
  } catch (e) { error.value = errorMessage(e) }
}

function onJob(job: Job) {
  if (job.status === 'succeeded') {
    push(t('settings.ai.runtime.done'))
    void reload()
  }
  if (job.status === 'failed') {
    const code = job.error?.code ? String(job.error.code) : ''
    error.value = code ? codeText(code) : t('settings.ai.runtime.failed')
    void reload()
  }
}

const remove = () => async () => {
  const job = (await unwrap(api.POST('/system/ai/runtime', { body: { action: 'remove', confirm: true } }))) as Job
  jobId.value = job.id
  push(t('settings.ai.runtime.removed'))
}
</script>

<template>
  <Card :title="t('settings.ai.runtime.title')">
    <p class="muted small">{{ t('settings.ai.runtime.intro') }}</p>
    <HelpDisclosure :text="t('settings.ai.runtime.help')" />
    <p class="muted small">{{ t('settings.ai.runtime.example') }}</p>
    <p v-if="!enabled" class="muted small">{{ t('settings.ai.runtime.enable_first') }}</p>
    <p v-else-if="dirty" class="muted small">{{ t('settings.ai.runtime.save_first') }}</p>
    <template v-else>
      <p class="status" role="status">
        <strong>{{ statusLabel }}</strong>
        <span v-if="runtime" class="muted"> · {{ runtime.reachable ? t('settings.ai.runtime.reachable') : t('settings.ai.runtime.unreachable') }}</span>
        <span v-if="runtime?.version" class="muted"> · {{ t('settings.ai.runtime.version', { version: runtime.version }) }}</span>
      </p>
      <div v-if="present && runtime?.memoryLimitMB" class="bars">
        <Meter :label="t('settings.ai.runtime.ram')" :value="runtime.memoryUsedMB ?? 0" :max="runtime.memoryLimitMB" :text="t('settings.ai.runtime.ram_of', { used: runtime.memoryUsedMB ?? 0, limit: runtime.memoryLimitMB })" />
        <Meter v-if="runtime.diskLimitGB" :label="t('settings.ai.runtime.disk')" :value="runtime.diskUsedGB ?? 0" :max="runtime.diskLimitGB" :text="t('settings.ai.runtime.disk_of', { used: runtime.diskUsedGB ?? 0, limit: runtime.diskLimitGB })" />
      </div>
      <p v-if="runtime?.loadedModels?.length" class="muted small">{{ t('settings.ai.runtime.loaded', { models: runtime.loadedModels.join(', ') }) }}</p>
      <p v-if="errorText" class="err" role="alert">{{ errorText }}</p>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
      <div class="row">
        <Button :icon="status === 'ready' ? SlidersHorizontal : Download" :busy="loading" :disabled="status === 'installing' || status === 'stopping'" @click="install">
          {{ status === 'ready' || status === 'stopped' ? t('settings.ai.runtime.apply') : t('settings.ai.runtime.install') }}
        </Button>
        <Button variant="ghost" :icon="Power" :disabled="status === 'absent' || status === 'stopping' || status === 'installing'" @click="removing = true">{{ t('settings.ai.runtime.remove') }}</Button>
        <Button variant="ghost" :icon="RefreshCw" :busy="loading" @click="reload">{{ t('common.refresh') }}</Button>
      </div>
      <JobProgress v-if="jobId" :job-id="jobId" class="gap" @update="onJob" @done="jobId = ''; reload()" />
    </template>
    <ConfirmDialog
      v-if="removing"
      :title="t('settings.ai.runtime.remove')"
      :text="t('settings.ai.runtime.remove_confirm')"
      :confirm-label="t('settings.ai.runtime.remove')"
      danger
      :action="remove()"
      @close="removing = false"
      @done="removing = false"
    />
  </Card>
</template>

<style scoped>
.status { margin: var(--sp-2) 0; }
.bars { display: grid; gap: var(--sp-2); margin: var(--sp-2) 0; max-width: 28rem; }
.row { display: flex; flex-wrap: wrap; gap: var(--sp-2); margin-top: var(--sp-3); }
.gap { margin-top: var(--sp-3); }
.err { color: var(--danger); font-weight: 600; }
</style>
