<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Plus, Pencil, Trash2, Upload, Radio } from 'lucide-vue-next'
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
import ConfirmDialog from '@/components/ui/ConfirmDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import JsonField from '@/components/ui/JsonField.vue'
import Switch from '@/components/ui/Switch.vue'
import LoadState from '@/components/domain/LoadState.vue'
import type { S } from '@/api/types'

/** Custom API queries (actions) and event subscriptions of an integration. Templates are logic-free: only placeholders, never code. */
type Action = S['IntegrationAction']
type Subscription = S['IntegrationSubscription']
const props = defineProps<{ integration: S['Integration'] }>()
const { t } = useI18n()
const pathExample = '/api/v1/issues/{{input.issue | urlencode}}'
const queryExample = '{ "expand": "{{input.expand}}" }'
const headersExample = '{ "X-Request-Source": "opennexus" }'
const bodyExample = '{ "name": "{{input.title}}", "description": "{{input.text | truncate:5000}}" }'
const schemaExample = '{ "type": "object", "required": ["title"] }'
const mappingExample = '{ "issueId": "$.id", "labels": "$.labels[*].name" }'
const transformExample = '{ "title": "{{event.params.subject}}", "project": "{{event.params.project}}" }'
const { push } = useToasts()
const { can } = useAuth()
const manage = computed(() => can('integration.manage'))
const path = { integrationId: props.integration.id }

const actions = useLoad(async () => (await unwrap(api.GET('/system/integrations/{integrationId}/actions', { params: { path, query: query({ perPage: 100 }) } }))).items)
const subs = useLoad(async () => (await unwrap(api.GET('/system/integrations/{integrationId}/subscriptions', { params: { path, query: query({ perPage: 100 }) } }))).items)

const editing = ref<Action | 'new' | null>(null)
const busy = ref(false)
const error = ref('')
const blank = () => ({
  key: '', name: '', description: '', method: 'GET', pathTemplate: '/', query: {} as unknown, headers: {} as unknown, bodyContentType: 'json', body: undefined as unknown, inputSchema: undefined as unknown,
  responseMapping: {} as unknown, sideEffects: 'read', safeForAutomations: false, idempotencyKeyTemplate: '', retriesMax: '0', backoff: '5', timeout: '', maxBytes: '1048576', enabled: true,
})
const form = reactive(blank())
function open(a: Action | 'new') {
  editing.value = a
  error.value = ''
  Object.assign(form, blank())
  if (a !== 'new') Object.assign(form, { key: a.key, name: a.name ?? '', description: a.description ?? '', method: a.method, pathTemplate: a.pathTemplate, query: a.query ?? {}, headers: a.headers ?? {}, bodyContentType: a.bodyContentType ?? 'json', body: a.body, inputSchema: a.inputSchema ?? undefined, responseMapping: a.responseMapping ?? {}, sideEffects: a.sideEffects, safeForAutomations: a.safeForAutomations ?? false, idempotencyKeyTemplate: a.idempotencyKeyTemplate ?? '', retriesMax: String(a.retries?.max ?? 0), backoff: String(a.retries?.backoffSeconds ?? 5), timeout: a.timeoutSeconds ? String(a.timeoutSeconds) : '', maxBytes: String(a.responseMaxBytes ?? 1048576), enabled: a.enabled ?? true })
}
async function save() {
  busy.value = true
  error.value = ''
  try {
    const body = {
      key: form.key, name: form.name || form.key, description: form.description || null, method: form.method, pathTemplate: form.pathTemplate, query: form.query ?? {}, headers: form.headers ?? {}, bodyContentType: form.bodyContentType,
      ...(form.body === undefined ? {} : { body: form.body }), inputSchema: form.inputSchema ?? null, responseMapping: form.responseMapping ?? {}, sideEffects: form.sideEffects, safeForAutomations: form.sideEffects === 'write' && form.safeForAutomations,
      idempotencyKeyTemplate: form.idempotencyKeyTemplate || null, retries: { max: Number(form.retriesMax), backoffSeconds: Number(form.backoff), on: ['timeout', 'transport', 'http_5xx', 'http_429'] },
      ...(form.timeout ? { timeoutSeconds: Number(form.timeout) } : {}), responseMaxBytes: Number(form.maxBytes), enabled: form.enabled,
    } as S['IntegrationActionInput']
    const e = editing.value
    if (e && e !== 'new') await unwrap(api.PUT('/system/integrations/{integrationId}/actions/{actionKey}', { params: { path: { ...path, actionKey: e.key } }, body }))
    else await unwrap(api.POST('/system/integrations/{integrationId}/actions', { params: { path }, body }))
    editing.value = null
    push(t('integrations.actions.saved'))
    void actions.reload()
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
}
const removing = ref<Action | null>(null)

// Subscriptions
const subEditing = ref<Subscription | 'new' | null>(null)
const sub = reactive({ name: '', eventPattern: '', minSeverity: 'info', targetKind: 'action', actionKey: '', rawPath: '/', transform: undefined as unknown, enabled: true })
function openSub(s: Subscription | 'new') {
  subEditing.value = s
  error.value = ''
  Object.assign(sub, { name: '', eventPattern: '', minSeverity: 'info', targetKind: 'action', actionKey: actions.data.value?.[0]?.key ?? '', rawPath: '/', transform: undefined, enabled: true })
  if (s !== 'new') Object.assign(sub, { name: s.name, eventPattern: s.eventPattern, minSeverity: s.filter?.minSeverity ?? 'info', targetKind: s.target.actionKey ? 'action' : 'raw', actionKey: s.target.actionKey ?? '', rawPath: s.target.rawPath ?? '/', transform: s.transform ?? undefined, enabled: s.enabled ?? true })
}
async function saveSub() {
  busy.value = true
  error.value = ''
  try {
    const body = { name: sub.name, eventPattern: sub.eventPattern, filter: { minSeverity: sub.minSeverity }, target: sub.targetKind === 'action' ? { actionKey: sub.actionKey } : { rawPath: sub.rawPath }, transform: sub.transform ?? null, enabled: sub.enabled } as S['IntegrationSubscriptionInput']
    const e = subEditing.value
    if (e && e !== 'new') await unwrap(api.PUT('/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}', { params: { path: { ...path, integrationSubscriptionId: e.id } }, body }))
    else await unwrap(api.POST('/system/integrations/{integrationId}/subscriptions', { params: { path }, body }))
    subEditing.value = null
    push(t('integrations.subs.saved'))
    void subs.reload()
  } catch (err) { error.value = errorMessage(err) } finally { busy.value = false }
}
const subRemoving = ref<Subscription | null>(null)
const removeSub = (s: Subscription) => async () => {
  await unwrap(api.DELETE('/system/integrations/{integrationId}/subscriptions/{integrationSubscriptionId}', { params: { path: { ...path, integrationSubscriptionId: s.id } } }))
  push(t('integrations.subs.removed'))
  void subs.reload()
}
</script>

<template>
  <div class="stack">
    <Card :title="t('integrations.actions.title')" flush>
      <template #actions><Button v-if="manage" variant="primary" size="s" :icon="Plus" @click="open('new')">{{ t('integrations.actions.new') }}</Button></template>
      <p class="small muted pad">{{ t('integrations.actions.intro') }}</p>
      <LoadState :loading="actions.loading.value" :error="actions.error.value" :ready="!!actions.data.value" @retry="actions.reload()">
        <EmptyState v-if="!actions.data.value?.length" :icon="Upload" :title="t('integrations.actions.empty')" :text="t('integrations.actions.empty_hint')" />
        <table v-else class="tbl">
          <caption class="sr-only">{{ t('integrations.actions.title') }}</caption>
          <thead><tr><th scope="col">{{ t('integrations.actions.action') }}</th><th scope="col">{{ t('integrations.actions.request') }}</th><th scope="col">{{ t('integrations.actions.effects') }}</th><th scope="col">{{ t('integrations.actions.last_call') }}</th><th scope="col" /></tr></thead>
          <tbody>
            <tr v-for="a in actions.data.value" :key="a.key">
              <td><strong>{{ a.name || a.key }}</strong><br /><code class="small">{{ a.key }}</code></td>
              <td><Badge>{{ a.method }}</Badge> <code class="small">{{ a.pathTemplate }}</code></td>
              <td>
                <Badge :tone="a.sideEffects === 'write' ? 'warn' : 'neutral'">{{ t(`integrations.effects.${a.sideEffects}`) }}</Badge>
                <Badge v-if="a.safeForAutomations" tone="info">{{ t('integrations.actions.safe') }}</Badge>
                <Badge v-if="!a.enabled">{{ t('integrations.actions.off') }}</Badge>
              </td>
              <td class="small">{{ a.lastCallAt ? `${formatDate(a.lastCallAt)}${a.lastStatus ? ` · HTTP ${a.lastStatus}` : ''}` : '–' }}</td>
              <td class="end"><div v-if="manage" class="row end"><Button size="s" variant="ghost" :icon="Pencil" @click="open(a)">{{ t('common.edit') }}</Button><Button size="s" variant="ghost" :icon="Trash2" @click="removing = a">{{ t('common.remove') }}</Button></div></td>
            </tr>
          </tbody>
        </table>
      </LoadState>
    </Card>

    <Card :title="t('integrations.subs.title')" flush>
      <template #actions><Button v-if="manage" size="s" :icon="Plus" :disabled="!actions.data.value?.length" @click="openSub('new')">{{ t('integrations.subs.new') }}</Button></template>
      <p class="small muted pad">{{ t('integrations.subs.intro') }}</p>
      <LoadState :loading="subs.loading.value" :error="subs.error.value" :ready="!!subs.data.value" @retry="subs.reload()">
        <EmptyState v-if="!subs.data.value?.length" :icon="Radio" :title="t('integrations.subs.empty')" :text="t('integrations.subs.empty_hint')" />
        <table v-else class="tbl">
          <caption class="sr-only">{{ t('integrations.subs.title') }}</caption>
          <thead><tr><th scope="col">{{ t('common.name') }}</th><th scope="col">{{ t('integrations.subs.pattern') }}</th><th scope="col">{{ t('integrations.subs.target') }}</th><th scope="col">{{ t('integrations.subs.last') }}</th><th scope="col" /></tr></thead>
          <tbody>
            <tr v-for="s in subs.data.value" :key="s.id">
              <td><strong>{{ s.name }}</strong> <Badge v-if="!s.enabled">{{ t('integrations.actions.off') }}</Badge></td>
              <td><code class="small">{{ s.eventPattern }}</code></td>
              <td class="small">{{ s.target.actionKey ? t('integrations.subs.via_action', { key: s.target.actionKey }) : t('integrations.subs.via_path', { path: s.target.rawPath }) }}</td>
              <td class="small"><Badge v-if="s.lastDelivery" :tone="s.lastDelivery.ok ? 'ok' : 'danger'">{{ s.lastDelivery.ok ? t('integrations.subs.ok') : t('integrations.subs.failed', { n: s.lastDelivery.consecutiveFailures ?? 1 }) }}</Badge><span v-else>–</span></td>
              <td class="end"><div v-if="manage" class="row end"><Button size="s" variant="ghost" :icon="Pencil" @click="openSub(s)">{{ t('common.edit') }}</Button><Button size="s" variant="ghost" :icon="Trash2" @click="subRemoving = s">{{ t('common.remove') }}</Button></div></td>
            </tr>
          </tbody>
        </table>
      </LoadState>
    </Card>
  </div>

  <FormDialog v-if="editing" :title="editing === 'new' ? t('integrations.actions.new') : t('integrations.actions.edit')" size="l" :busy="busy" :error="error" @close="editing = null" @submit="save">
    <div class="form-row">
      <TextField v-model="form.name" :label="t('integrations.actions.name')" :hint="t('integrations.actions.name_hint')" :example="t('integrations.actions.name_example')" />
      <TextField v-model="form.key" :label="t('integrations.key')" :hint="t('integrations.actions.key_hint')" :help="t('integrations.key_help')" :example="t('integrations.actions.key_example')" mono required :disabled="editing !== 'new'" />
    </div>
    <TextField v-model="form.description" :label="t('integrations.description')" :hint="t('integrations.actions.description_hint')" />
    <div class="form-row">
      <SelectField v-model="form.method" :label="t('integrations.actions.method')" :hint="t('integrations.actions.method_hint')" :options="['GET', 'POST', 'PUT', 'PATCH', 'DELETE'].map((x) => ({ value: x, label: x }))" />
      <SelectField v-model="form.sideEffects" :label="t('integrations.actions.effects')" :hint="t('integrations.actions.effects_hint')" :help="t('integrations.actions.effects_help')" :options="['read', 'write'].map((x) => ({ value: x, label: t(`integrations.effects.${x}`) }))" />
    </div>
    <TextField v-model="form.pathTemplate" :label="t('integrations.actions.path')" :hint="t('integrations.actions.path_hint')" :help="t('integrations.actions.path_help')" :example="pathExample" mono required />
    <JsonField v-model="form.query" :label="t('integrations.actions.query')" :hint="t('integrations.actions.query_hint')" :example="queryExample" :rows="3" />
    <JsonField v-model="form.headers" :label="t('integrations.actions.headers')" :hint="t('integrations.actions.headers_hint')" :example="headersExample" :rows="3" />
    <div v-if="form.method !== 'GET'" class="stack">
      <SelectField v-model="form.bodyContentType" :label="t('integrations.actions.content_type')" :hint="t('integrations.actions.content_type_hint')" :options="['json', 'form'].map((x) => ({ value: x, label: t(`integrations.content.${x}`) }))" />
      <JsonField v-model="form.body" :label="t('integrations.actions.body')" :hint="t('integrations.actions.body_hint')" :help="t('integrations.actions.body_help')" :example="bodyExample" :rows="6" />
    </div>
    <JsonField v-model="form.inputSchema" :label="t('integrations.actions.input_schema')" :hint="t('integrations.actions.input_schema_hint')" :help="t('integrations.actions.input_schema_help')" :example="schemaExample" :rows="4" />
    <JsonField v-model="form.responseMapping" :label="t('integrations.actions.mapping')" :hint="t('integrations.actions.mapping_hint')" :help="t('integrations.actions.mapping_help')" :example="mappingExample" :rows="4" />
    <TextField v-model="form.idempotencyKeyTemplate" :label="t('integrations.actions.idempotency')" :hint="t('integrations.actions.idempotency_hint')" :help="t('integrations.actions.idempotency_help')" :example="'nx-{{run.id}}-{{step.id}}'" mono />
    <div class="form-row">
      <TextField v-model="form.retriesMax" type="number" :min="0" :max="5" :label="t('integrations.actions.retries')" :hint="t('integrations.actions.retries_hint')" :example="'2'" />
      <TextField v-model="form.backoff" type="number" :min="1" :max="600" :label="t('integrations.actions.backoff')" :hint="t('integrations.actions.backoff_hint')" :example="'5'" />
      <TextField v-model="form.timeout" type="number" :min="1" :max="30" :label="t('integrations.actions.timeout')" :hint="t('integrations.actions.timeout_hint')" :example="'10'" />
      <TextField v-model="form.maxBytes" type="number" :min="1024" :max="1048576" :label="t('integrations.actions.max_bytes')" :hint="t('integrations.actions.max_bytes_hint')" :example="'1048576'" />
    </div>
    <Switch v-if="form.sideEffects === 'write'" v-model="form.safeForAutomations" :label="t('integrations.actions.safe')" :hint="t('integrations.actions.safe_hint')" :help="t('integrations.actions.safe_help')" />
    <Switch v-model="form.enabled" :label="t('integrations.actions.enabled')" :hint="t('integrations.actions.enabled_hint')" />
  </FormDialog>

  <FormDialog v-if="subEditing" :title="subEditing === 'new' ? t('integrations.subs.new') : t('integrations.subs.edit')" size="l" :busy="busy" :error="error" @close="subEditing = null" @submit="saveSub">
    <TextField v-model="sub.name" :label="t('common.name')" :hint="t('integrations.subs.name_hint')" :example="t('integrations.subs.name_example')" required />
    <div class="form-row">
      <TextField v-model="sub.eventPattern" :label="t('integrations.subs.pattern')" :hint="t('integrations.subs.pattern_hint')" :help="t('integrations.subs.pattern_help')" :example="'help.request_created'" mono required />
      <SelectField v-model="sub.minSeverity" :label="t('integrations.subs.severity')" :hint="t('integrations.subs.severity_hint')" :options="['info', 'warning', 'critical'].map((x) => ({ value: x, label: t(`integrations.severity.${x}`) }))" />
    </div>
    <SelectField v-model="sub.targetKind" :label="t('integrations.subs.target')" :hint="t('integrations.subs.target_hint')" :options="[{ value: 'action', label: t('integrations.subs.target_action') }, { value: 'raw', label: t('integrations.subs.target_raw') }]" />
    <SelectField v-if="sub.targetKind === 'action'" v-model="sub.actionKey" :label="t('integrations.subs.action')" :hint="t('integrations.subs.action_hint')" :options="(actions.data.value ?? []).map((a) => ({ value: a.key, label: a.name || a.key }))" required />
    <TextField v-else v-model="sub.rawPath" :label="t('integrations.subs.path')" :hint="t('integrations.subs.path_hint')" :example="'/hooks/opennexus'" mono required />
    <JsonField v-model="sub.transform" :label="t('integrations.subs.transform')" :hint="t('integrations.subs.transform_hint')" :help="t('integrations.subs.transform_help')" :example="transformExample" :rows="5" />
    <Switch v-model="sub.enabled" :label="t('integrations.subs.enabled')" :hint="t('integrations.subs.enabled_hint')" />
  </FormDialog>

  <PlanConfirm v-if="removing" :title="t('integrations.actions.remove_title', { name: removing.key })" :request="(confirm) => api.DELETE('/system/integrations/{integrationId}/actions/{actionKey}', { params: { path: { ...path, actionKey: removing!.key } }, body: { confirm } })" @close="removing = null" @done="removing = null; actions.reload()" />
  <ConfirmDialog v-if="subRemoving" :title="t('integrations.subs.remove_title')" :text="t('integrations.subs.remove_text', { name: subRemoving.name })" :confirm-label="t('common.remove')" danger :action="removeSub(subRemoving)" @close="subRemoving = null" @done="subRemoving = null" />
</template>

<style scoped>
.pad { padding: var(--sp-3) var(--sp-5); }
.tbl { width: 100%; border-collapse: collapse; font-size: var(--fs-s); }
.tbl th, .tbl td { text-align: start; padding: var(--sp-2) var(--sp-5); border-bottom: 1px solid var(--border); vertical-align: top; }
.tbl .end { text-align: end; }
</style>
