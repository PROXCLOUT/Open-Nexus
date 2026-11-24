<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Save, Activity, KeyRound, Trash2, CheckCircle2, XCircle } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import TextField from '@/components/ui/TextField.vue'
import JsonField from '@/components/ui/JsonField.vue'
import Switch from '@/components/ui/Switch.vue'
import Dialog from '@/components/ui/Dialog.vue'
import SecretDialog from '@/components/ui/SecretDialog.vue'
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import AuthFields from './AuthFields.vue'
import type { S } from '@/api/types'

/** Connection: base URL, authentication, limits and the secrets (write-only: only name and state are ever shown). */
const props = defineProps<{ integration: S['Integration'] }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const headersExample = '{ "X-Workspace": "opennexus" }'
const { push } = useToasts()
const { can } = useAuth()
const manage = computed(() => can('integration.manage'))
const i = props.integration
const lines = (v: string) => v.split(/[\s,]+/).map((x) => x.trim()).filter(Boolean)

const form = reactive({
  name: i.name, description: i.description ?? '', baseUrl: i.baseUrl, healthPath: i.healthPath ?? '', egress: (i.egressAllowlist ?? []).join('\n'),
  auth: { ...i.auth } as Record<string, unknown>, defaultHeaders: (i.defaultHeaders ?? {}) as unknown, timeout: String(i.timeoutSeconds ?? 10),
  outbound: String(i.rateLimit?.outboundPerMinute ?? 60), inbound: String(i.rateLimit?.inboundPerMinute ?? 60), retention: String(i.deliveryRetentionDays ?? 14),
  ssoEnabled: i.sso?.enabled ?? false, ssoPaths: (i.sso?.allowedPaths ?? []).join('\n'), ssoScopes: (i.sso?.allowedScopes ?? []).join('\n'),
})
const busy = ref(false)
const error = ref('')
async function save() {
  busy.value = true
  error.value = ''
  try {
    const body = {
      key: i.key, name: form.name, description: form.description || null, baseUrl: form.baseUrl, healthPath: form.healthPath || null, egressAllowlist: lines(form.egress), auth: form.auth,
      defaultHeaders: (form.defaultHeaders ?? {}) as Record<string, string>, timeoutSeconds: Number(form.timeout), rateLimit: { outboundPerMinute: Number(form.outbound), inboundPerMinute: Number(form.inbound) },
      deliveryRetentionDays: Number(form.retention), sso: { enabled: form.ssoEnabled, allowedPaths: lines(form.ssoPaths), allowedScopes: lines(form.ssoScopes) }, enabled: i.enabled,
    } as S['IntegrationInput']
    await unwrap(api.PUT('/system/integrations/{integrationId}', { params: { path: { integrationId: i.id }, header: { 'If-Match': String(i.version) } }, body }))
    push(t('integrations.saved'))
    emit('changed')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}

// Connection test
const testing = ref(false)
const result = ref<S['IntegrationTestResult']>()
async function test() {
  testing.value = true
  try { result.value = await unwrap(api.POST('/system/integrations/{integrationId}/test', { params: { path: { integrationId: i.id } } })); emit('changed') } catch (e) { push(errorMessage(e), 'danger') } finally { testing.value = false }
}

// Secrets: set a value or let OpenNexus generate one (shown once)
const setting = ref<string | null>(null)
const value = ref('')
const generated = ref('')
const secretError = ref('')
async function setSecret(generate: boolean) {
  if (!setting.value) return
  secretError.value = ''
  try {
    const r = await unwrap(api.PUT('/system/integrations/{integrationId}/secrets/{secretName}', { params: { path: { integrationId: i.id, secretName: setting.value } }, body: generate ? { generate: true } : { generate: false, value: value.value } }))
    if (generate && r.value) generated.value = r.value
    push(t('integrations.secret.saved'))
    setting.value = null
    value.value = ''
    emit('changed')
  } catch (e) { secretError.value = errorMessage(e) }
}
const newName = ref('')
const removing = ref<string | null>(null)
const removeSecret = (name: string) => async () => {
  await unwrap(api.DELETE('/system/integrations/{integrationId}/secrets/{secretName}', { params: { path: { integrationId: i.id, secretName: name } } }))
  push(t('integrations.secret.removed'))
  emit('changed')
}
</script>

<template>
  <div class="stack">
    <Card :title="t('integrations.editor.connection')">
      <form class="form" @submit.prevent="save">
        <div class="form-row">
          <TextField v-model="form.name" :label="t('integrations.name')" :hint="t('integrations.name_hint')" :example="t('integrations.name_example')" required :disabled="!manage" />
          <TextField :model-value="i.key" :label="t('integrations.key')" :hint="t('integrations.key_fixed')" mono disabled />
        </div>
        <TextField v-model="form.description" :label="t('integrations.description')" :hint="t('integrations.description_hint')" :disabled="!manage" />
        <TextField v-model="form.baseUrl" :label="t('integrations.base_url')" :hint="t('integrations.base_url_hint')" :help="t('integrations.base_url_help')" :example="t('integrations.base_url_example')" mono required :disabled="!manage" />
        <div class="form-row">
          <TextField v-model="form.healthPath" :label="t('integrations.health_path')" :hint="t('integrations.health_path_hint')" :example="t('integrations.health_path_example')" mono :disabled="!manage" />
          <TextField v-model="form.timeout" type="number" :min="1" :max="30" :label="t('integrations.timeout')" :hint="t('integrations.timeout_hint')" :example="'10'" :disabled="!manage" />
        </div>
        <TextField v-model="form.egress" :label="t('integrations.egress')" :hint="t('integrations.egress_hint')" :help="t('integrations.egress_help')" :example="t('integrations.egress_example')" mono multiline :rows="2" :disabled="!manage" />
        <AuthFields v-model="form.auth" :disabled="!manage" />
        <JsonField v-model="form.defaultHeaders" :label="t('integrations.default_headers')" :hint="t('integrations.default_headers_hint')" :help="t('integrations.default_headers_help')" :example="headersExample" :rows="3" />
        <div class="form-row">
          <TextField v-model="form.outbound" type="number" :min="1" :max="600" :label="t('integrations.rate_out')" :hint="t('integrations.rate_out_hint')" :example="'60'" :disabled="!manage" />
          <TextField v-model="form.inbound" type="number" :min="1" :max="600" :label="t('integrations.rate_in')" :hint="t('integrations.rate_in_hint')" :example="'60'" :disabled="!manage" />
          <TextField v-model="form.retention" type="number" :min="1" :max="90" :label="t('integrations.retention')" :hint="t('integrations.retention_hint')" :example="'14'" :disabled="!manage" />
        </div>
        <Switch v-model="form.ssoEnabled" :label="t('integrations.sso')" :hint="t('integrations.sso_hint')" :help="t('integrations.sso_help')" :disabled="!manage" />
        <div v-if="form.ssoEnabled" class="form-row">
          <TextField v-model="form.ssoPaths" :label="t('integrations.sso_paths')" :hint="t('integrations.sso_paths_hint')" :example="t('integrations.sso_paths_example')" mono multiline :rows="2" :disabled="!manage" />
          <TextField v-model="form.ssoScopes" :label="t('integrations.sso_scopes')" :hint="t('integrations.sso_scopes_hint')" :example="t('integrations.sso_scopes_example')" mono multiline :rows="2" :disabled="!manage" />
        </div>
        <p v-if="error" class="err" role="alert">{{ error }}</p>
        <div v-if="manage" class="row">
          <Button variant="primary" type="submit" :icon="Save" :busy="busy">{{ t('common.save') }}</Button>
          <Button :icon="Activity" :busy="testing" @click="test">{{ t('integrations.test') }}</Button>
        </div>
      </form>
      <ul v-if="result" class="checks" :aria-label="t('integrations.test_result')">
        <li v-for="c in result.checks" :key="c.name" class="row">
          <component :is="c.ok ? CheckCircle2 : XCircle" :size="16" :class="c.ok ? 'ok' : 'err'" aria-hidden="true" />
          <strong>{{ t(`integrations.check.${c.name}`) }}</strong>
          <span v-if="c.code" class="small err">{{ t(c.code) }}</span>
          <span v-if="c.httpStatus" class="small muted">{{ `HTTP ${c.httpStatus}` }}</span>
          <span v-if="c.durationMs != null" class="small faint">{{ `${c.durationMs} ms` }}</span>
        </li>
      </ul>
    </Card>

    <Card :title="t('integrations.secret.title')" flush>
      <p class="small muted pad">{{ t('integrations.secret.intro') }}</p>
      <table class="tbl">
        <caption class="sr-only">{{ t('integrations.secret.title') }}</caption>
        <thead><tr><th scope="col">{{ t('common.name') }}</th><th scope="col">{{ t('common.status') }}</th><th scope="col">{{ t('integrations.secret.used_by') }}</th><th scope="col">{{ t('integrations.secret.updated') }}</th><th scope="col" /></tr></thead>
        <tbody>
          <tr v-for="s in i.secrets" :key="s.name">
            <td><code>{{ s.name }}</code></td>
            <td><Badge :tone="s.set ? 'ok' : 'warn'" :icon="KeyRound">{{ s.set ? t('integrations.secret.set') : t('integrations.secret.unset') }}</Badge></td>
            <td class="small">{{ (s.usedBy ?? []).join(', ') || '–' }}</td>
            <td class="small">{{ s.updatedAt ? formatDate(s.updatedAt) : '–' }}</td>
            <td class="end">
              <div v-if="manage" class="row end">
                <Button size="s" variant="ghost" :icon="KeyRound" @click="setting = s.name; value = ''; secretError = ''">{{ s.set ? t('integrations.secret.replace') : t('integrations.secret.set_value') }}</Button>
                <Button v-if="s.set && !(s.usedBy ?? []).length" size="s" variant="ghost" :icon="Trash2" @click="removing = s.name">{{ t('common.remove') }}</Button>
              </div>
            </td>
          </tr>
        </tbody>
      </table>
      <form v-if="manage" class="row pad" @submit.prevent="setting = newName; value = ''; secretError = ''">
        <TextField v-model="newName" :label="t('integrations.secret.new_name')" :hint="t('integrations.secret.new_name_hint')" :example="t('integrations.secret.new_name_example')" mono />
        <Button type="submit" :disabled="!/^[a-z][a-z0-9_]{0,31}$/.test(newName)">{{ t('integrations.secret.add') }}</Button>
      </form>
    </Card>
  </div>

  <Dialog v-if="setting" :title="t('integrations.secret.set_title', { name: setting })" size="s" @close="setting = null">
    <form id="secretform" class="form" @submit.prevent="setSecret(false)">
      <TextField v-model="value" type="password" :label="t('integrations.secret.value')" :hint="t('integrations.secret.value_hint')" :help="t('integrations.secret.value_help')" autocomplete="new-password" required />
      <p v-if="secretError" class="err" role="alert">{{ secretError }}</p>
    </form>
    <template #footer>
      <Button variant="ghost" @click="setting = null">{{ t('common.cancel') }}</Button>
      <Button @click="setSecret(true)">{{ t('integrations.secret.generate') }}</Button>
      <Button variant="primary" type="submit" form="secretform" :disabled="!value">{{ t('common.save') }}</Button>
    </template>
  </Dialog>
  <SecretDialog v-if="generated" :title="t('integrations.secret.generated_title')" :secrets="{ [t('integrations.secret.value')]: generated }" :text="t('integrations.secret.generated_once')" @close="generated = ''" />
  <ConfirmDialog v-if="removing" :title="t('integrations.secret.remove_title')" :text="t('integrations.secret.remove_text', { name: removing })" :confirm-label="t('common.remove')" danger :action="removeSecret(removing)" @close="removing = null" @done="removing = null" />
</template>

<style scoped>
.pad { padding: var(--sp-3) var(--sp-5); }
.tbl { width: 100%; border-collapse: collapse; font-size: var(--fs-s); }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2) var(--sp-5); border-bottom: 1px solid var(--border); }
.tbl .end { text-align: end; }
.checks { list-style: none; margin: var(--sp-4) 0 0; padding: 0; display: grid; gap: var(--sp-2); }
.ok { color: var(--ok); }
</style>
