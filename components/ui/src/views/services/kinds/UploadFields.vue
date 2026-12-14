<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Lock } from 'lucide-vue-next'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import ArchiveDrop from '../ArchiveDrop.vue'
import { UPLOAD_NODE_VERSIONS, UPLOAD_START_PLACEHOLDER, parseEnvLines, startCommandValid, type UploadForm } from '../uploadForm'

/** Fields of the new-service wizard for a Node.js app from an uploaded archive; edits the given form object in place. */
const props = defineProps<{ form: UploadForm }>()
const file = defineModel<File | null>('file', { default: null })
const { t } = useI18n()
const ENV_EXAMPLE = 'NODE_OPTIONS=--max-old-space-size=150'
const SYSTEM_ENV = [['PORT', props.form.port], ['PUBLIC_URL', ''], ['TRUST_PROXY', '1']] as const

const urlShown = computed(() => `${'https:'}//<${t('upload.address_word')}>`)
const startError = computed(() => (startCommandValid(props.form.startCommand) ? '' : t('upload.start_invalid')))
const envError = computed(() => {
  const e = parseEnvLines(props.form.env).error
  if (!e) return ''
  return e.reason === 'platform' ? t('upload.env_platform', { key: e.key, line: e.line }) : t('upload.env_shape', { line: e.line })
})
</script>

<template>
  <div class="fields">
    <p class="small muted">{{ t('upload.note') }}</p>
    <ArchiveDrop v-model="file" />
    <div class="form-row">
      <SelectField v-model="form.nodeVersion" :label="t('services.wizard.node_version')" :hint="t('upload.node_hint')" :options="UPLOAD_NODE_VERSIONS.map((v) => ({ value: v, label: `Node.js ${v}${v === '22' ? ' (' + t('upload.recommended') + ')' : ''}` }))" />
      <TextField v-model="form.port" type="number" :min="1" :max="65535" :label="t('services.wizard.port')" :hint="t('upload.port_hint')" required />
    </div>
    <TextField v-model="form.startCommand" :label="t('upload.start')" :hint="t('upload.start_hint')" :help="t('upload.start_help')" :placeholder="UPLOAD_START_PLACEHOLDER" :error="startError" mono />
    <TextField v-model="form.health" :label="t('services.wizard.health_path')" :hint="t('upload.health_hint')" mono />
    <TextField v-model="form.env" :label="t('upload.env')" :hint="t('upload.env_hint')" :error="envError" :placeholder="ENV_EXAMPLE" multiline :rows="3" mono />
    <section class="sys" :aria-label="t('upload.system_env')">
      <h3><Lock :size="14" aria-hidden="true" /> {{ t('upload.system_env') }}</h3>
      <dl class="kv">
        <template v-for="[k] in SYSTEM_ENV" :key="k"><dt><code>{{ k }}</code></dt><dd><code>{{ k === 'PORT' ? form.port || '…' : k === 'PUBLIC_URL' ? urlShown : '1' }}</code></dd></template>
      </dl>
      <p class="small muted">{{ t('upload.system_env_note') }}</p>
    </section>
  </div>
</template>

<style scoped>
.fields { display: grid; gap: var(--sp-4); }
.sys { display: grid; gap: var(--sp-2); padding: var(--sp-3) var(--sp-4); border: 1px solid var(--border); border-radius: var(--radius); }
.sys h3 { display: flex; gap: var(--sp-2); align-items: center; font-size: var(--fs); margin: 0; }
.sys p { margin: 0; }
</style>
