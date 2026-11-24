<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Cloud, Server, Network, HardDrive, Database, Repeat, Boxes, Folder, Download, KeyRound, CheckCircle2, XCircle, AlertTriangle, ThumbsUp } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { buildTargetBody, CREDENTIAL_FIELDS, defaultPort, ftpProblems, missingFields, recoveryKeyFile, REQUIRED_CONFIG, TARGET_TYPES, typeInfo, type FtpTls, type TargetForm, type TargetType } from '@/utils/backupTargets'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import CopyField from '@/components/ui/CopyField.vue'
import type { S } from '@/api/types'

/**
 * "Ziel hinzufügen": 1 Art, 2 Angaben, 3 Anlegen und prüfen (Repository wird angelegt, danach Rechteprüfung N5), 4 Notfallschlüssel (einmalig).
 * FTPS (explizites TLS) ist Standard; Klartext-FTP nur mit ausdrücklichem Häkchen. Die Daten sind immer von restic verschlüsselt.
 */
const emit = defineEmits<{ close: []; changed: [] }>()
const { t } = useI18n()

const icons = { Cloud, Server, Network, HardDrive, Database, Repeat, Boxes, Folder }
const step = ref(1)
const busy = ref(false)
const error = ref('')
const touched = ref(false)

const form = reactive<TargetForm>({ type: 's3', name: '', config: { ftpTls: 'explicit', port: null, pathStyle: false, appendOnly: false }, credentials: {}, customerSelectable: false, usage: 'primary', acknowledgeDeleteRisk: false })
const info = computed(() => typeInfo(form.type))
const isFtp = computed(() => form.type === 'ftp')
const tls = computed(() => (form.config.ftpTls as FtpTls) ?? 'explicit')
const problems = computed(() => (isFtp.value ? ftpProblems({ acknowledgeDeleteRisk: form.acknowledgeDeleteRisk }) : []))
const nameError = computed(() => (touched.value && form.name.trim().length < 2 ? t('backuptargets.err_name') : ''))
const missing = computed(() => missingFields(form))
const canContinue = computed(() => missing.value.length === 0 && problems.value.length === 0)

function pick(type: TargetType) {
  form.type = type
  form.credentials = {}
  const port = defaultPort(type)
  form.config.port = port
  form.config.ftpTls = 'explicit'
  form.acknowledgeDeleteRisk = false
  step.value = 2
}
function setTls(v: string) {
  form.config.ftpTls = v
  form.config.port = defaultPort('ftp', v as FtpTls)
}
function toCreate() {
  touched.value = true
  if (canContinue.value) step.value = 3
}

const created = ref<S['BackupTarget']>()
const result = ref<S['BackupTargetTestResult']>()
const recoveryKey = ref('')
const keySaved = ref(false)

async function createAndTest() {
  busy.value = true
  error.value = ''
  try {
    if (!created.value) {
      const target = await unwrap(api.POST('/system/backup-targets', { body: buildTargetBody(form) }))
      recoveryKey.value = target.recoveryKey ?? ''
      created.value = target
      emit('changed')
    }
    result.value = await unwrap(api.POST('/system/backup-targets/{backupTargetId}/test', { params: { path: { backupTargetId: created.value.id } } }))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function download() {
  const { filename, content } = recoveryKeyFile(created.value?.name ?? form.name, recoveryKey.value)
  const a = document.createElement('a')
  a.href = URL.createObjectURL(new Blob([content], { type: 'text/plain' }))
  a.download = filename
  a.click()
  URL.revokeObjectURL(a.href)
}
const checkLabel = (id: string) => t(`backuptargets.check_${id}`)
const locked = computed(() => !!created.value && !keySaved.value && !!recoveryKey.value)
const typeLabel = (x: string) => t(`backuptargets.type_${x}`)
const credLabel = (k: string) => t(`backuptargets.cred_${k}`)
const fieldLabel = (k: string) => t(`backuptargets.field_${k}`)
const providers = ['aws', 'cloudflare_r2', 'hetzner', 'wasabi', 'backblaze_s3', 'ionos', 'minio', 'garage', 'ceph', 'other']
</script>

<template>
  <Dialog :title="t('backuptargets.wizard_title')" size="l" :dismissible="!locked" @close="emit('close')">
    <p class="small muted">{{ t('common.step', { current: step, total: 4 }) }}</p>
    <div class="stack">
      <!-- 1 Art -->
      <template v-if="step === 1">
        <StepIntro :what="t('backuptargets.s1_what')" :next="t('backuptargets.s1_next')" />
        <ul class="types" role="list">
          <li v-for="ti in TARGET_TYPES" :key="ti.type">
            <button type="button" class="type" :class="{ rec: ti.recommended }" @click="pick(ti.type)">
              <component :is="icons[ti.icon]" :size="22" aria-hidden="true" />
              <strong>{{ typeLabel(ti.type) }}</strong>
              <span class="small muted">{{ t(`backuptargets.type_${ti.type}_hint`) }}</span>
              <Badge v-if="ti.recommended" tone="ok">{{ t('backuptargets.recommended') }}</Badge>
              <Badge v-if="ti.type === 'ftp'" tone="warn">{{ t('backuptargets.ftp_badge') }}</Badge>
              <Badge v-if="ti.additionalOnly" tone="info">{{ t('backuptargets.additional_only') }}</Badge>
            </button>
          </li>
        </ul>
      </template>

      <!-- 2 Angaben -->
      <form v-else-if="step === 2" id="btw2" class="form" novalidate @submit.prevent="toCreate">
        <StepIntro :what="t('backuptargets.s2_what')" :next="t('backuptargets.s2_next')" />
        <p v-if="form.type === 'ftp'" class="box tip" role="note"><Network :size="16" aria-hidden="true" /> {{ t('backuptargets.ftp_prefer_sftp') }}</p>
        <TextField v-model="form.name" :label="t('backuptargets.name')" :hint="t('backuptargets.name_hint')" :help="t('backuptargets.name_help')" :example="t('backuptargets.name_example')" :error="nameError" required />

        <template v-for="f in info.fields" :key="f">
          <SelectField v-if="f === 'provider'" :model-value="String(form.config.provider ?? 'aws')" :label="fieldLabel(f)" :options="providers.map((p) => ({ value: p, label: t(`backuptargets.provider_${p}`) }))" :hint="t('backuptargets.hint_provider')" :help="t('backuptargets.help_provider')" :example="t('backuptargets.ex_provider')" @update:model-value="(v) => (form.config.provider = v)" />
          <Switch v-else-if="f === 'pathStyle' || f === 'appendOnly'" :model-value="form.config[f] === true" :label="fieldLabel(f)" :hint="t(`backuptargets.hint_${f}`)" :help="t(`backuptargets.help_${f}`)" @update:model-value="(v) => (form.config[f] = v)" />
          <SelectField v-else-if="f === 'rcloneBackend'" :model-value="String(form.config.rcloneBackend ?? 'webdav')" :label="fieldLabel(f)" :options="['webdav', 'nextcloud', 'dropbox', 'onedrive', 'gdrive'].map((p) => ({ value: p, label: p }))" :hint="t('backuptargets.hint_rcloneBackend')" :help="t('backuptargets.help_rcloneBackend')" :example="t('backuptargets.ex_rcloneBackend')" @update:model-value="(v) => (form.config.rcloneBackend = v)" />
          <fieldset v-else-if="f === 'ftpTls'" class="tls">
            <legend>{{ fieldLabel(f) }}</legend>
            <p class="small muted">{{ t('backuptargets.hint_ftpTls') }}</p>
            <label v-for="o in ['explicit', 'implicit']" :key="o" class="radio">
              <input type="radio" name="ftpTls" :value="o" :checked="tls === o" @change="setTls(o)" />
              <span><strong>{{ t(`backuptargets.tls_${o}`) }}</strong><br /><span class="small muted">{{ t(`backuptargets.tls_${o}_hint`) }}</span></span>
            </label>
          </fieldset>
          <TextField v-else-if="f === 'port'" :model-value="form.config.port as number | null" type="number" :label="fieldLabel(f)" :hint="t('backuptargets.hint_port')" :help="t('backuptargets.help_port')" :example="form.type === 'ftp' ? '21' : '22'" @update:model-value="(v) => (form.config.port = v === '' ? null : Number(v))" />
          <TextField v-else :model-value="String(form.config[f] ?? '')" :label="fieldLabel(f)" :hint="t(`backuptargets.hint_${f}`)" :help="t(`backuptargets.help_${f}`)" :example="t(`backuptargets.ex_${f}`)" :error="touched && missing.includes(f) ? t('backuptargets.err_required') : ''" :required="REQUIRED_CONFIG[form.type]?.includes(f)" :mono="['host', 'endpoint', 'hostKeyFingerprint', 'path', 'bucket'].includes(f)" @update:model-value="(v) => (form.config[f] = v)" />
        </template>

        <h3 class="sub">{{ t('backuptargets.credentials') }}</h3>
        <p class="small muted">{{ t('backuptargets.credentials_hint') }}</p>
        <TextField v-for="c in CREDENTIAL_FIELDS[form.type]" :key="c.key" v-model="form.credentials[c.key]" :type="c.secret && !c.multiline ? 'password' : 'text'" :multiline="c.multiline" :rows="c.multiline ? 4 : undefined" autocomplete="off" :label="credLabel(c.key)" :hint="t(`backuptargets.credhint_${c.key}`)" :help="t(`backuptargets.credhelp_${c.key}`)" :example="t(`backuptargets.credex_${c.key}`)" :error="touched && missing.includes(c.key) ? t('backuptargets.err_required') : ''" :required="!(form.type === 'sftp' && c.key === 'passphrase')" :mono="c.multiline" />

        <div v-if="isFtp" class="box warnb" role="note">
          <p><AlertTriangle :size="16" aria-hidden="true" /> <strong>{{ t('backuptargets.ftp_delete_title') }}</strong></p>
          <p class="small">{{ t('backuptargets.ftp_delete_text') }}</p>
          <label class="check"><input v-model="form.acknowledgeDeleteRisk" type="checkbox" /> {{ t('backuptargets.ftp_delete_ack') }}</label>
          <p v-if="touched && problems.includes('delete_risk_unacknowledged')" class="err small" role="alert">{{ t('backuptargets.err_ack') }}</p>
        </div>

        <Switch v-model="form.customerSelectable" :label="t('backuptargets.customer_selectable')" :hint="t('backuptargets.customer_selectable_hint')" :help="t('backuptargets.customer_selectable_help')" />
      </form>

      <!-- 3 Anlegen und prüfen -->
      <template v-else-if="step === 3">
        <StepIntro :what="t('backuptargets.s3_what')" :next="t('backuptargets.s3_next')" />
        <p v-if="!created" class="small">{{ t('backuptargets.create_note', { name: form.name, type: typeLabel(form.type) }) }}</p>
        <p v-else class="ok small"><CheckCircle2 :size="16" aria-hidden="true" /> {{ t('backuptargets.created', { name: created.name }) }}</p>
        <div v-if="result" class="stack-s">
          <ul class="checks" role="list" :aria-label="t('backuptargets.checks')">
            <li v-for="c in result.checks" :key="c.id" :class="c.ok ? 'ok' : 'bad'">
              <component :is="c.ok ? CheckCircle2 : XCircle" :size="16" aria-hidden="true" /> {{ checkLabel(c.id) }}
              <span v-if="c.detail" class="small muted"> · {{ t(c.detail.key, (c.detail.params ?? {}) as Record<string, string>) }}</span>
            </li>
          </ul>
          <p class="small muted">{{ t('backuptargets.latency', { ms: result.latencyMs ?? '–' }) }}</p>
          <p v-for="(w, i) in result.warnings ?? []" :key="i" class="box warnb small" role="alert"><AlertTriangle :size="16" aria-hidden="true" /> {{ t(w.key, (w.params ?? {}) as Record<string, string>) }}</p>
          <p v-if="isFtp" class="box warnb small" role="note"><AlertTriangle :size="16" aria-hidden="true" /> {{ t('backuptargets.ftp_append_only') }}</p>
        </div>
        <p v-if="error" class="err" role="alert">{{ error }}</p>
      </template>

      <!-- 4 Notfallschlüssel -->
      <template v-else>
        <StepIntro :what="t('backuptargets.s4_what')" :next="t('backuptargets.s4_next')" />
        <div v-if="recoveryKey" class="stack-s">
          <p class="box danger" role="alert"><KeyRound :size="18" aria-hidden="true" /> {{ t('backuptargets.key_once') }}</p>
          <CopyField :label="t('backuptargets.recovery_key')" :value="recoveryKey" />
          <Button :icon="Download" @click="download">{{ t('backuptargets.key_download') }}</Button>
          <label class="check"><input v-model="keySaved" type="checkbox" /> {{ t('backuptargets.key_saved') }}</label>
        </div>
        <p v-else class="muted">{{ t('backuptargets.no_key') }}</p>
      </template>
    </div>

    <template #footer>
      <Button v-if="step === 1" variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <template v-else-if="step === 2">
        <Button variant="ghost" @click="step = 1">{{ t('common.back') }}</Button>
        <Button variant="primary" form="btw2" type="submit" :disabled="touched && !canContinue">{{ t('common.next') }}</Button>
      </template>
      <template v-else-if="step === 3">
        <Button v-if="!created" variant="ghost" @click="step = 2">{{ t('common.back') }}</Button>
        <Button v-if="!result" variant="primary" :busy="busy" @click="createAndTest">{{ created ? t('backuptargets.test_again') : t('backuptargets.create_and_test') }}</Button>
        <template v-else>
          <Button variant="ghost" :busy="busy" @click="createAndTest">{{ t('backuptargets.test_again') }}</Button>
          <Button variant="primary" @click="step = 4">{{ t('common.next') }}</Button>
        </template>
      </template>
      <Button v-else variant="primary" :icon="ThumbsUp" :disabled="locked" @click="emit('close')">{{ t('backuptargets.done') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.types { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fill, minmax(13rem, 1fr)); }
.type { width: 100%; height: 100%; display: grid; align-content: start; gap: var(--sp-1); justify-items: start; text-align: left; padding: var(--sp-3); border: 1px solid var(--border); border-radius: var(--radius); background: var(--surface); color: inherit; cursor: pointer; }
.type:hover, .type:focus-visible { border-color: var(--accent); }
.type.rec { border-color: var(--ok); }
.form { display: grid; gap: var(--sp-4); }
.sub { margin: var(--sp-2) 0 0; font-size: 1rem; }
.box { display: grid; gap: var(--sp-2); padding: var(--sp-3); border-radius: var(--radius); border: 1px solid var(--border); margin: 0; }
.box p { margin: 0; display: flex; gap: var(--sp-2); align-items: center; }
.box.danger { border-color: var(--danger); background: color-mix(in srgb, var(--danger) 10%, var(--surface)); color: var(--text); }
.box.danger strong, .box.danger svg { color: var(--danger); }
.box.warnb { border-color: var(--warn); background: color-mix(in srgb, var(--warn) 9%, var(--surface)); }
.box.tip { border-color: var(--ok); background: color-mix(in srgb, var(--ok) 8%, var(--surface)); }
.tls { border: 0; padding: 0; margin: 0; display: grid; gap: var(--sp-2); }
.tls legend { font-weight: 600; padding: 0; }
.radio { display: flex; gap: var(--sp-2); align-items: flex-start; padding: var(--sp-2); border: 1px solid var(--border); border-radius: var(--radius); }
.radio.bad { border-color: color-mix(in srgb, var(--danger) 50%, var(--border)); }
.check { display: flex; gap: var(--sp-2); align-items: flex-start; }
.checks { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-2); }
.checks li { display: flex; gap: var(--sp-2); align-items: center; }
.checks .ok { color: var(--ok); }
.checks .bad { color: var(--danger); }
.stack-s { display: grid; gap: var(--sp-3); }
.ok { color: var(--ok); display: flex; gap: var(--sp-2); align-items: center; }
</style>
