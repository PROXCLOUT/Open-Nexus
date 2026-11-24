<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, Download, ShieldAlert } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import { formatDate } from '@/utils/format'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import PlanConfirm from '@/components/ui/PlanConfirm.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import JsonField from '@/components/ui/JsonField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import CodeBlock from '@/components/ui/CodeBlock.vue'
import Switch from '@/components/ui/Switch.vue'
import LoadState from '@/components/domain/LoadState.vue'
import type { S } from '@/api/types'

/** Inbound routes ("custom routes"): the external system calls a path of OpenNexus; the call is verified, mapped to an event and can start automations. */
type Route = S['IntegrationRoute']
const props = defineProps<{ integration: S['Integration'] }>()
const emit = defineEmits<{ changed: [] }>()
const { t } = useI18n()
const paramsExample = '{ "issueId": "$.data.id", "title": "$.data.name" }'
const payloadExample = '{ "type": "object", "required": ["event", "data"] }'
const { push } = useToasts()
const { can } = useAuth()
const manage = computed(() => can('integration.manage'))
const path = { integrationId: props.integration.id }
const routes = useLoad(async () => (await unwrap(api.GET('/system/integrations/{integrationId}/routes', { params: { path, query: query({ perPage: 100 }) } }))).items)
const lines = (v: string) => v.split(/[\s,]+/).map((x) => x.trim()).filter(Boolean)

const editing = ref<Route | 'new' | null>(null)
const busy = ref(false)
const error = ref('')
const blank = () => ({
  key: '', description: '', enabled: true, type: 'hmac', secretRef: '', signatureHeader: 'X-Signature', signatureFormat: 'prefixed_hex', signaturePrefix: 'sha256=', signedPayload: 'timestamp_dot_body', timestampHeader: 'X-Timestamp', tolerance: '300', algorithm: 'hmac-sha256',
  ipAllowlist: '', dedupeKeyPath: '$.id', dedupeWindow: '1440', maxBody: '262144', rate: '', payloadSchema: undefined as unknown, params: {} as unknown, required: '', severity: 'info', responseStatus: '202',
})
const form = reactive(blank())
function open(r: Route | 'new') {
  editing.value = r
  error.value = ''
  Object.assign(form, blank())
  if (r === 'new') return
  const v = r.verification
  Object.assign(form, {
    key: r.key, description: r.description ?? '', enabled: r.enabled ?? true, type: v.type, secretRef: v.secretRef ?? '', signatureHeader: v.signatureHeader ?? '', signatureFormat: v.signatureFormat ?? 'prefixed_hex', signaturePrefix: v.signaturePrefix ?? 'sha256=',
    signedPayload: v.signedPayload ?? 'body', timestampHeader: v.timestampHeader ?? '', tolerance: String(v.toleranceSeconds ?? 300), algorithm: v.algorithm ?? 'hmac-sha256', ipAllowlist: (r.ipAllowlist ?? []).join('\n'), dedupeKeyPath: r.dedupeKeyPath ?? '',
    dedupeWindow: String(r.dedupeWindowMinutes ?? 1440), maxBody: String(r.maxBodyBytes ?? 262144), rate: r.rateLimitPerMinute ? String(r.rateLimitPerMinute) : '', payloadSchema: r.payloadSchema ?? undefined, params: r.mapping?.params ?? {},
    required: (r.mapping?.required ?? []).join(', '), severity: r.mapping?.severity ?? 'info', responseStatus: String(r.response?.status ?? 202),
  })
}
const noTimestamp = computed(() => form.type === 'hmac' && !form.timestampHeader)
async function save() {
  busy.value = true
  error.value = ''
  try {
    const verification = form.type === 'none' ? { type: 'none' } : form.type === 'shared_token' ? { type: 'shared_token', secretRef: form.secretRef, signatureHeader: form.signatureHeader }
      : { type: 'hmac', secretRef: form.secretRef, algorithm: form.algorithm, signatureHeader: form.signatureHeader, signatureFormat: form.signatureFormat, signaturePrefix: form.signaturePrefix, signedPayload: form.signedPayload, timestampHeader: form.timestampHeader || null, toleranceSeconds: Number(form.tolerance) }
    const body = {
      key: form.key, description: form.description || null, enabled: form.enabled, verification, ipAllowlist: lines(form.ipAllowlist), dedupeKeyPath: form.dedupeKeyPath || null, dedupeWindowMinutes: Number(form.dedupeWindow), maxBodyBytes: Number(form.maxBody),
      rateLimitPerMinute: form.rate ? Number(form.rate) : null, payloadSchema: form.payloadSchema ?? null, mapping: { params: form.params ?? {}, required: lines(form.required), severity: form.severity }, response: { status: Number(form.responseStatus) },
    } as S['IntegrationRouteInput']
    const e = editing.value
    if (e && e !== 'new') await unwrap(api.PUT('/system/integrations/{integrationId}/routes/{routeKey}', { params: { path: { ...path, routeKey: e.key } }, body }))
    else await unwrap(api.POST('/system/integrations/{integrationId}/routes', { params: { path }, body }))
    editing.value = null
    push(t('integrations.routes.saved'))
    void routes.reload()
    emit('changed')
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
}
const removing = ref<Route | null>(null)
const example = computed(() => `const ts = Math.floor(Date.now() / 1000).toString()\nconst sig = 'sha256=' + crypto.createHmac('sha256', secret).update(ts + '.' + rawBody).digest('hex')\n// ${form.timestampHeader || 'X-Timestamp'}: ts\n// ${form.signatureHeader || 'X-Signature'}: sig`)
</script>

<template>
  <Card :title="t('integrations.routes.title')" flush>
    <template #actions><Button v-if="manage" variant="primary" size="s" :icon="Plus" @click="open('new')">{{ t('integrations.routes.new') }}</Button></template>
    <p class="small muted pad">{{ t('integrations.routes.intro') }}</p>
    <LoadState :loading="routes.loading.value" :error="routes.error.value" :ready="!!routes.data.value" @retry="routes.reload()">
      <EmptyState v-if="!routes.data.value?.length" :icon="Download" :title="t('integrations.routes.empty')" :text="t('integrations.routes.empty_hint')" />
      <ul v-else class="list">
        <li v-for="r in routes.data.value" :key="r.key" class="item">
          <div class="row between">
            <div class="stack-s">
              <span class="row"><strong>{{ r.key }}</strong> <Badge :tone="r.verification.type === 'none' ? 'warn' : 'ok'" :icon="ShieldAlert">{{ t(`integrations.verify.${r.verification.type}`) }}</Badge><Badge v-if="!r.enabled">{{ t('integrations.actions.off') }}</Badge></span>
              <span v-if="r.description" class="small muted">{{ r.description }}</span>
              <span class="small faint">{{ t('integrations.routes.event', { key: r.eventKey }) }} · {{ r.lastDeliveryAt ? t('integrations.routes.last', { when: formatDate(r.lastDeliveryAt) }) : t('integrations.routes.never') }}</span>
            </div>
            <div v-if="manage" class="row end"><Button size="s" variant="ghost" :icon="Pencil" @click="open(r)">{{ t('common.edit') }}</Button><Button size="s" variant="ghost" :icon="Trash2" @click="removing = r">{{ t('common.remove') }}</Button></div>
          </div>
          <CopyField :label="t('integrations.routes.url')" :value="r.url" />
          <p v-if="r.verification.type === 'hmac' && !r.verification.timestampHeader" class="small warn">{{ t('integration.route.no_timestamp') }}</p>
        </li>
      </ul>
    </LoadState>
  </Card>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('integrations.routes.new') : t('integrations.routes.edit')" size="l" :busy="busy" :error="error" @close="editing = null" @submit="save">
    <div class="form-row">
      <TextField v-model="form.key" :label="t('integrations.routes.key')" :hint="t('integrations.routes.key_hint')" :help="t('integrations.routes.key_help')" :example="'issue_updated'" mono required :disabled="editing !== 'new'" />
      <TextField v-model="form.description" :label="t('integrations.description')" :hint="t('integrations.routes.description_hint')" />
    </div>
    <h3 class="sub">{{ t('integrations.routes.verification') }}</h3>
    <SelectField v-model="form.type" :label="t('integrations.routes.verify_type')" :hint="t('integrations.routes.verify_type_hint')" :help="t('integrations.routes.verify_type_help')" :options="['hmac', 'shared_token', 'none'].map((x) => ({ value: x, label: t(`integrations.verify.${x}`) }))" />
    <template v-if="form.type !== 'none'">
      <div class="form-row">
        <TextField v-model="form.secretRef" :label="t('integrations.auth.secret_ref')" :hint="t('integrations.routes.secret_hint')" :help="t('integrations.auth.secret_ref_help')" :example="'plane_webhook'" mono required />
        <TextField v-model="form.signatureHeader" :label="t('integrations.routes.signature_header')" :hint="t('integrations.routes.signature_header_hint')" :example="'X-Plane-Signature'" mono required />
      </div>
      <template v-if="form.type === 'hmac'">
        <div class="form-row">
          <SelectField v-model="form.algorithm" :label="t('integrations.auth.algorithm')" :hint="t('integrations.auth.algorithm_hint')" :options="['hmac-sha256', 'hmac-sha512'].map((x) => ({ value: x, label: x }))" />
          <SelectField v-model="form.signatureFormat" :label="t('integrations.auth.format')" :hint="t('integrations.auth.format_hint')" :options="['hex', 'prefixed_hex', 'base64'].map((x) => ({ value: x, label: t(`integrations.format.${x}`) }))" />
          <TextField v-if="form.signatureFormat === 'prefixed_hex'" v-model="form.signaturePrefix" :label="t('integrations.routes.prefix')" :hint="t('integrations.routes.prefix_hint')" :example="'sha256='" mono />
        </div>
        <div class="form-row">
          <SelectField v-model="form.signedPayload" :label="t('integrations.routes.signed_payload')" :hint="t('integrations.routes.signed_payload_hint')" :help="t('integrations.routes.signed_payload_help')" :options="['body', 'timestamp_dot_body', 'timestamp_newline_body'].map((x) => ({ value: x, label: t(`integrations.signed.${x}`) }))" />
          <TextField v-model="form.timestampHeader" :label="t('integrations.routes.timestamp_header')" :hint="t('integrations.routes.timestamp_header_hint')" :help="t('integrations.routes.timestamp_header_help')" :example="'X-Timestamp'" mono />
          <TextField v-model="form.tolerance" type="number" :min="30" :max="3600" :label="t('integrations.routes.tolerance')" :hint="t('integrations.routes.tolerance_hint')" :example="'300'" />
        </div>
        <p v-if="noTimestamp" class="small warn" role="status">{{ t('integration.route.no_timestamp') }}</p>
        <CodeBlock :text="example" :label="t('integrations.routes.sender_example')" />
      </template>
    </template>
    <TextField v-model="form.ipAllowlist" :label="t('integrations.routes.ip_allowlist')" :hint="form.type === 'none' ? t('integrations.routes.ip_required') : t('integrations.routes.ip_allowlist_hint')" :help="t('integrations.routes.ip_allowlist_help')" :example="'203.0.113.0/24'" mono multiline :rows="2" :required="form.type === 'none'" />
    <h3 class="sub">{{ t('integrations.routes.processing') }}</h3>
    <div class="form-row">
      <TextField v-model="form.dedupeKeyPath" :label="t('integrations.routes.dedupe')" :hint="t('integrations.routes.dedupe_hint')" :help="t('integrations.routes.dedupe_help')" :example="'$.webhook_id'" mono />
      <TextField v-model="form.dedupeWindow" type="number" :min="1" :max="10080" :label="t('integrations.routes.dedupe_window')" :hint="t('integrations.routes.dedupe_window_hint')" :example="'1440'" />
    </div>
    <div class="form-row">
      <TextField v-model="form.maxBody" type="number" :min="256" :max="1048576" :label="t('integrations.routes.max_body')" :hint="t('integrations.routes.max_body_hint')" :example="'262144'" />
      <TextField v-model="form.rate" type="number" :min="1" :max="600" :label="t('integrations.routes.rate')" :hint="t('integrations.routes.rate_hint')" :example="'60'" />
    </div>
    <JsonField v-model="form.payloadSchema" :label="t('integrations.routes.schema')" :hint="t('integrations.routes.schema_hint')" :help="t('integrations.routes.schema_help')" :example="payloadExample" :rows="4" />
    <JsonField v-model="form.params" :label="t('integrations.routes.params')" :hint="t('integrations.routes.params_hint')" :help="t('integrations.routes.params_help')" :example="paramsExample" :rows="5" />
    <div class="form-row">
      <TextField v-model="form.required" :label="t('integrations.routes.required')" :hint="t('integrations.routes.required_hint')" :example="'issueId'" mono />
      <SelectField v-model="form.severity" :label="t('integrations.routes.severity')" :hint="t('integrations.routes.severity_hint')" :options="['info', 'warning', 'critical'].map((x) => ({ value: x, label: t(`integrations.severity.${x}`) }))" />
      <TextField v-model="form.responseStatus" type="number" :min="200" :max="299" :label="t('integrations.routes.response_status')" :hint="t('integrations.routes.response_status_hint')" :example="'202'" />
    </div>
    <Switch v-model="form.enabled" :label="t('integrations.routes.enabled')" :hint="t('integrations.routes.enabled_hint')" />
  </FormDialog>
  <PlanConfirm v-if="removing" :title="t('integrations.routes.remove_title', { name: removing.key })" :request="(confirm) => api.DELETE('/system/integrations/{integrationId}/routes/{routeKey}', { params: { path: { ...path, routeKey: removing!.key } }, body: { confirm } })" @close="removing = null" @done="removing = null; routes.reload(); emit('changed')" />
</template>

<style scoped>
.pad { padding: var(--sp-3) var(--sp-5); }
.list { list-style: none; margin: 0; padding: 0; }
.item { padding: var(--sp-4) var(--sp-5); border-top: 1px solid var(--border); display: grid; gap: var(--sp-3); }
.sub { font-size: var(--fs); margin: var(--sp-2) 0 0; }
.warn { color: var(--warn); }
</style>
