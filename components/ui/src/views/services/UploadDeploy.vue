<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Rocket, Globe, Upload } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import Button from '@/components/ui/Button.vue'
import TextField from '@/components/ui/TextField.vue'
import JobProgress from '@/components/ui/JobProgress.vue'
import ArchiveDrop from './ArchiveDrop.vue'
import { archiveNameValid, formatBytes, startCommandValid, uploadApi, UPLOAD_MAX_BYTES, UPLOAD_START_PLACEHOLDER, type EnvLine, type UploadInfo } from './uploadForm'
import type { Job, S } from '@/api/types'

/**
 * Upload of an archive for a service with `source.type: upload`: choose (or take the given file) -> send to the relay with progress ->
 * look into the archive (detected start command, candidates, Node hint) -> the customer may correct the command -> deploy.
 * Used by the wizard (first archive, `auto`) and by the service page ("Neue Version hochladen").
 */
const props = defineProps<{ serviceId: string; file?: File | null; env?: EnvLine[]; auto?: boolean }>()
const emit = defineEmits<{ deployed: [job: Job] }>()
const { t } = useI18n()
const { push } = useToasts()

type Phase = 'choose' | 'uploading' | 'inspecting' | 'review' | 'deploying'
const phase = ref<Phase>('choose')
const chosen = ref<File | null>(props.file ?? null)
const progress = ref(0)
const error = ref('')
const jobId = ref('')
const uploadId = ref('')
const info = ref<UploadInfo | null>(null)
const command = ref('')
const abort = new AbortController()
onBeforeUnmount(() => abort.abort())

const service = useLoad(() => unwrap(api.GET('/services/{serviceId}', { params: { path: { serviceId: props.serviceId } } })))
const url = computed(() => service.data.value?.url ?? '')
const noServerDomain = computed(() => (service.data.value?.urlKind ?? 'platform') === 'platform')
const nodeVersion = computed(() => service.data.value?.app?.node?.version)
const startError = computed(() => (startCommandValid(command.value) ? '' : t('upload.start_invalid')))
const fileOk = computed(() => !!chosen.value && archiveNameValid(chosen.value.name) && chosen.value.size <= UPLOAD_MAX_BYTES)
const percent = computed(() => Math.round(progress.value * 100))
const mismatch = computed(() => !!info.value?.nodeHint && !!nodeVersion.value && info.value.nodeHint !== nodeVersion.value && Number(nodeVersion.value) < Number(info.value.nodeHint))

onMounted(() => { if (props.auto && fileOk.value) void start() })

async function start() {
  const f = chosen.value
  if (!f || !fileOk.value) return
  error.value = ''
  try {
    phase.value = 'uploading'
    progress.value = 0
    uploadId.value = await uploadApi.send(props.serviceId, f, (p) => { progress.value = p }, abort.signal)
    phase.value = 'inspecting'
    info.value = await uploadApi.inspect(props.serviceId, uploadId.value)
    command.value = info.value.startCommand ?? ''
    phase.value = 'review'
  } catch (e) {
    if (e instanceof DOMException && e.name === 'AbortError') return
    error.value = errorMessage(e)
    phase.value = 'choose'
  }
}

async function deploy() {
  if (!info.value || startError.value) return
  error.value = ''
  phase.value = 'deploying'
  try {
    const s = service.data.value
    if (props.env?.length) await unwrap(api.PATCH('/services/{serviceId}/env', { params: { path: { serviceId: props.serviceId } }, body: { set: props.env.map((e) => ({ key: e.key, value: e.value, secret: false })) } }))
    // only a changed command is stored on the service; empty or unchanged = detected again at every deployment
    const wanted = command.value.trim()
    if (s?.app?.node && wanted !== (info.value.startCommand ?? '') ) {
      const node = { ...s.app.node, startCommand: wanted || undefined } as S['NodeSettings']
      await unwrap(api.PATCH('/services/{serviceId}', { params: { path: { serviceId: props.serviceId } }, body: { app: { ...s.app, node } as S['AppSpec'] } }))
    }
    const job = (await uploadApi.deploy(props.serviceId, uploadId.value)) as Job
    jobId.value = job.id
  } catch (e) {
    error.value = errorMessage(e)
    phase.value = 'review'
  }
}
function done(job: Job) {
  push(job.status === 'succeeded' ? t('deployments.done') : t('job.status.failed'), job.status === 'succeeded' ? 'ok' : 'danger')
  phase.value = 'choose'
  chosen.value = null
  info.value = null
  jobId.value = ''
  void service.reload()
  emit('deployed', job)
}
</script>

<template>
  <div class="stack up">
    <section class="addr" :aria-label="t('upload.reachable')">
      <Globe :size="18" aria-hidden="true" />
      <div>
        <span class="small muted">{{ t('upload.reachable') }}</span>
        <a v-if="url" :href="url" target="_blank" rel="noopener noreferrer" class="url">{{ url }}</a>
      </div>
    </section>
    <p v-if="noServerDomain && service.data.value" class="note" role="status">{{ t('upload.no_server_domain') }}</p>

    <template v-if="phase === 'choose'">
      <ArchiveDrop v-model="chosen" />
      <div><Button variant="primary" :icon="Upload" :disabled="!fileOk" @click="start">{{ t('upload.send') }}</Button></div>
    </template>

    <div v-else-if="phase === 'uploading' || phase === 'inspecting'" role="status" class="prog">
      <label class="small">{{ phase === 'uploading' ? t('upload.sending', { name: chosen?.name ?? '', percent }) : t('upload.inspecting') }}
        <progress :value="phase === 'uploading' ? progress : undefined" max="1" />
      </label>
    </div>

    <template v-else-if="phase === 'review' && info">
      <p class="small muted">{{ t('upload.found', { name: chosen?.name ?? '', files: info.entries, size: formatBytes(info.unpackedBytes) }) }}</p>
      <p v-if="info.start" class="ok-note" role="status">{{ t('upload.detected', { command: info.startCommand ?? '' }) }}</p>
      <div v-else class="note" role="alert">
        <p>{{ t(info.candidates.length ? 'upload.ambiguous' : 'upload.none') }}</p>
        <ul v-if="info.candidates.length" class="plain">
          <li v-for="c in info.candidates" :key="c"><Button size="s" variant="ghost" @click="command = `node ${c}`"><code>{{ c }}</code></Button></li>
        </ul>
      </div>
      <TextField v-model="command" :label="t('upload.start')" :hint="t('upload.override_hint')" :placeholder="UPLOAD_START_PLACEHOLDER" :error="startError" mono />
      <p v-if="mismatch" class="note" role="status">{{ t('upload.node_mismatch', { want: info.nodeHint ?? '', have: nodeVersion ?? '' }) }}</p>
      <p v-if="!info.hasDependencies && info.hasPackageJson" class="small muted">{{ t('upload.no_install') }}</p>
      <div class="row">
        <Button variant="primary" :icon="Rocket" :disabled="!!startError || (!info.start && command.trim() === '')" @click="deploy">{{ t('upload.deploy') }}</Button>
        <Button variant="ghost" @click="phase = 'choose'; info = null">{{ t('upload.other_file') }}</Button>
      </div>
    </template>

    <template v-else-if="phase === 'deploying'">
      <JobProgress v-if="jobId" :job-id="jobId" @done="done" />
      <p v-else class="small muted" role="status">{{ t('upload.starting') }}</p>
    </template>

    <p v-if="error" class="err" role="alert">{{ error }}</p>
  </div>
</template>

<style scoped>
.up { max-width: 56rem; }
.addr { display: flex; gap: var(--sp-3); align-items: center; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--accent); border-radius: var(--radius-l); background: var(--accent-soft); }
.addr > div { display: grid; }
.url { font-size: var(--fs-l, 1.15rem); font-weight: 600; overflow-wrap: anywhere; }
.note { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--warn); border-radius: var(--radius); background: color-mix(in srgb, var(--warn) 10%, var(--surface)); }
.note p { margin: 0; }
.ok-note { margin: 0; padding: var(--sp-3) var(--sp-4); border: 1px solid var(--ok); border-radius: var(--radius); }
.prog progress { width: 100%; display: block; }
.row { display: flex; gap: var(--sp-2); }
</style>
