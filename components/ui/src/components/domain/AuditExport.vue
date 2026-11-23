<script setup lang="ts">
import { computed, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { Cloud, Save, FlaskConical, CheckCircle2, XCircle } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import LoadState from './LoadState.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import Switch from '@/components/ui/Switch.vue'
import TextField from '@/components/ui/TextField.vue'
import type { S } from '@/api/types'

/** Offsite copy of the audit chain. Credentials are write-only and only allow writing; the target must be delete-protected. */
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const manage = computed(() => can('audit.manage'))
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/system/audit/export')))

type Kind = S['AuditExportType']
const FIELDS: Record<Kind, { target: string[]; credentials: string[] }> = {
  s3: { target: ['endpoint', 'bucket', 'region', 'prefix'], credentials: ['accessKeyId', 'secretAccessKey'] },
  sftp: { target: ['host', 'port', 'path', 'hostKeyFingerprint'], credentials: ['username', 'privateKey'] },
  https: { target: ['url'], credentials: ['bearerToken'] },
}
const form = reactive<{ enabled: boolean; type: Kind; target: Record<string, string>; credentials: Record<string, string> }>({ enabled: false, type: 's3', target: {}, credentials: {} })
watch(data, (d) => {
  if (!d) return
  form.enabled = d.enabled
  form.type = d.type
  form.target = Object.fromEntries(Object.entries(d.target ?? {}).map(([k, v]) => [k, String(v ?? '')]))
  form.credentials = {}
}, { immediate: true })

const busy = ref(false)
const formError = ref('')
async function save() {
  busy.value = true
  formError.value = ''
  try {
    const target: Record<string, unknown> = {}
    for (const k of FIELDS[form.type].target) if (form.target[k]) target[k] = k === 'port' ? Number(form.target[k]) : form.target[k]
    const credentials = Object.fromEntries(Object.entries(form.credentials).filter(([k, v]) => v && FIELDS[form.type].credentials.includes(k)))
    await unwrap(api.PUT('/system/audit/export', { body: { enabled: form.enabled, type: form.type, target, credentials: Object.keys(credentials).length ? credentials : undefined } }))
    push(t('audit.export.saved'))
    void reload()
  } catch (e) { formError.value = errorMessage(e) } finally { busy.value = false }
}

const test = ref<S['AuditExportTestResult'] | null>(null)
const testing = ref(false)
async function runTest() {
  testing.value = true
  test.value = null
  try { test.value = await unwrap(api.POST('/system/audit/export/test')) } catch (e) { formError.value = errorMessage(e) } finally { testing.value = false }
}
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" :lines="5" @retry="reload">
    <div v-if="data" class="stack">
      <StepIntro :what="t('audit.export.what')" :next="t('audit.export.next')" />
      <Card :title="t('audit.export.title')">
        <div class="status">
          <Badge :tone="data.enabled ? 'ok' : 'warn'" :icon="Cloud">{{ data.enabled ? t('audit.export.on') : t('audit.export.off') }}</Badge>
          <Badge :tone="data.deleteProtection.verified ? 'ok' : 'warn'">{{ data.deleteProtection.verified ? t('audit.export.protected', { when: formatDate(data.deleteProtection.verifiedAt) }) : t('audit.export.unprotected') }}</Badge>
          <span v-if="data.lastExportedSeq != null" class="small muted">{{ t('audit.export.last_seq', { seq: data.lastExportedSeq }) }}</span>
        </div>
        <form class="form" @submit.prevent="save">
          <Switch v-model="form.enabled" :disabled="!manage" :label="t('audit.export.enabled')" :hint="t('audit.export.enabled_hint')" :help="t('audit.export.enabled_help')" :example="t('audit.export.enabled_example')" />
          <SelectField
            v-model="form.type" :disabled="!manage" :label="t('audit.export.type')" :hint="t('audit.export.type_hint')" :help="t('audit.export.type_help')" :example="t('audit.export.type_example')"
            :options="(['s3', 'sftp', 'https'] as const).map((v) => ({ value: v, label: t(`audit.export.type_${v}`) }))"
          />
          <TextField
            v-for="k in FIELDS[form.type].target" :key="`t-${form.type}-${k}`" v-model="form.target[k]" :disabled="!manage" mono :label="t(`audit.export.f.${k}`)"
            :hint="t(`audit.export.f.${k}_hint`)" :help="t(`audit.export.f.${k}_help`)" :example="t(`audit.export.f.${k}_example`)"
          />
          <TextField
            v-for="k in FIELDS[form.type].credentials" :key="`c-${form.type}-${k}`" v-model="form.credentials[k]" :disabled="!manage" type="password" autocomplete="off" mono
            :label="t(`audit.export.f.${k}`)" :hint="data.credentialsSet ? t('audit.export.credentials_set') : t('audit.export.f.credentials_hint')" :help="t('audit.export.f.credentials_help')" :example="t(`audit.export.f.${k}_example`)"
          />
          <p v-if="formError" class="err" role="alert">{{ formError }}</p>
          <div v-if="manage" class="row">
            <Button type="submit" variant="primary" :icon="Save" :busy="busy">{{ t('common.save') }}</Button>
            <Button :icon="FlaskConical" :busy="testing" @click="runTest">{{ t('audit.export.test') }}</Button>
          </div>
        </form>
      </Card>
      <Card v-if="test" :title="t('audit.export.test_result')">
        <ul class="plain checks">
          <li v-for="c in test.checks" :key="c.id">
            <component :is="c.ok ? CheckCircle2 : XCircle" :size="16" :class="c.ok ? 'ok' : 'bad'" aria-hidden="true" />
            <strong>{{ t(`audit.export.check.${c.id}`) }}</strong>
            <span class="muted small">{{ c.ok ? t('audit.export.check_ok') : t('audit.export.check_failed') }}</span>
          </li>
        </ul>
      </Card>
    </div>
  </LoadState>
</template>

<style scoped>
.status { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; margin-bottom: var(--sp-4); }
.row { display: flex; gap: var(--sp-2); flex-wrap: wrap; }
.checks { display: grid; gap: var(--sp-2); }
.checks li { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.ok { color: var(--ok); } .bad { color: var(--danger); }
</style>
