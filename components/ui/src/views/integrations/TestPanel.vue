<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Eye, Send, AlertTriangle } from 'lucide-vue-next'
import { api, errorMessage, unwrap, useLoad, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge from '@/components/ui/Badge.vue'
import SelectField from '@/components/ui/SelectField.vue'
import JsonField from '@/components/ui/JsonField.vue'
import Switch from '@/components/ui/Switch.vue'
import CodeBlock from '@/components/ui/CodeBlock.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import type { S } from '@/api/types'

/** Test run of an action: the dry run shows the rendered request with secrets masked and sends nothing; the live run really calls the external system (a writing action only after an explicit confirmation). */
const props = defineProps<{ integration: S['Integration'] }>()
const { t } = useI18n()
const inputExample = '{ "issue": "42" }'
const { can } = useAuth()
const manage = computed(() => can('integration.manage'))
const path = { integrationId: props.integration.id }
const actions = useLoad(async () => (await unwrap(api.GET('/system/integrations/{integrationId}/actions', { params: { path, query: query({ perPage: 100 }) } }))).items)
const key = ref('')
const input = ref<unknown>({})
const confirmWrite = ref(false)
const busy = ref<'dry' | 'live' | ''>('')
const error = ref('')
const result = ref<S['IntegrationActionTestResult']>()
const action = computed(() => actions.data.value?.find((a) => a.key === (key.value || actions.data.value?.[0]?.key)))
const json = (v: unknown) => JSON.stringify(v ?? null, null, 2)

async function run(live: boolean) {
  const a = action.value
  if (!a) return
  busy.value = live ? 'live' : 'dry'
  error.value = ''
  try {
    result.value = await unwrap(api.POST('/system/integrations/{integrationId}/actions/{actionKey}/test', { params: { path: { ...path, actionKey: a.key } }, body: { input: (input.value ?? {}) as Record<string, unknown>, live, confirmWrite: live && confirmWrite.value } }))
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = '' }
}
</script>

<template>
  <Card :title="t('integrations.test_run.title')">
    <p class="small muted">{{ t('integrations.test_run.intro') }}</p>
    <EmptyState v-if="actions.data.value && !actions.data.value.length" :title="t('integrations.test_run.no_actions')" :text="t('integrations.test_run.no_actions_hint')" />
    <div v-else class="stack">
      <SelectField :model-value="key || action?.key" :label="t('integrations.test_run.action')" :hint="t('integrations.test_run.action_hint')" :options="(actions.data.value ?? []).map((a) => ({ value: a.key, label: `${a.name || a.key} (${a.method} ${a.pathTemplate})` }))" @update:model-value="key = $event; result = undefined" />
      <JsonField v-model="input" :label="t('integrations.test_run.input')" :hint="t('integrations.test_run.input_hint')" :help="t('integrations.test_run.input_help')" :example="inputExample" :rows="5" />
      <Switch v-if="action?.sideEffects === 'write'" v-model="confirmWrite" :label="t('integrations.test_run.confirm_write')" :hint="t('integrations.test_run.confirm_write_hint')" />
      <div v-if="manage" class="row">
        <Button :icon="Eye" :busy="busy === 'dry'" @click="run(false)">{{ t('integrations.test_run.dry') }}</Button>
        <Button variant="primary" :icon="Send" :busy="busy === 'live'" :disabled="action?.sideEffects === 'write' && !confirmWrite" @click="run(true)">{{ t('integrations.test_run.live') }}</Button>
      </div>
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </div>
  </Card>

  <Card v-if="result" :title="result.live ? t('integrations.test_run.result_live') : t('integrations.test_run.result_dry')">
    <div class="stack">
      <p v-for="w in result.warnings ?? []" :key="w.code" class="warn row" role="status"><AlertTriangle :size="16" aria-hidden="true" /> {{ t(w.code, w.params ?? {}) }}</p>
      <h3 class="sub">{{ t('integrations.test_run.request') }}</h3>
      <CodeBlock :text="json(result.request)" :label="t('integrations.test_run.request')" max-height="18rem" />
      <template v-if="result.response">
        <h3 class="sub row">{{ t('integrations.test_run.response') }} <Badge :tone="(result.response.httpStatus ?? 0) < 400 ? 'ok' : 'danger'">{{ `HTTP ${result.response.httpStatus}` }}</Badge> <span class="small faint">{{ `${result.response.durationMs} ms` }}</span></h3>
        <CodeBlock :text="json(result.response.output)" :label="t('integrations.test_run.output')" max-height="12rem" />
        <p class="small muted">{{ t('integrations.test_run.excerpt_note') }}</p>
        <CodeBlock :text="typeof result.response.bodyExcerpt === 'string' ? result.response.bodyExcerpt : json(result.response.bodyExcerpt)" :label="t('integrations.test_run.excerpt')" max-height="14rem" />
      </template>
      <p v-if="result.error" class="err" role="alert">{{ t(result.error.code ?? 'integration.unreachable', result.error.params ?? {}) }}</p>
    </div>
  </Card>
</template>

<style scoped>
.sub { font-size: var(--fs); margin: 0; }
.warn { color: var(--warn); }
</style>
