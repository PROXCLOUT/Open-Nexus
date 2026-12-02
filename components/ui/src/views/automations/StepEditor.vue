<script setup lang="ts">
import { STEP_ICONS } from './steps'
/* eslint-disable @typescript-eslint/no-explicit-any */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowUp, ArrowDown, Trash2, ChevronDown, ChevronRight } from 'lucide-vue-next'
import IconButton from '@/components/ui/IconButton.vue'
import { API_OPERATIONS, operationOf, placeholdersFor, stepProblems } from './catalog'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import JsonField from '@/components/ui/JsonField.vue'
import type { AutomationDefinition, AutomationStep } from '@/api/types'

/** One step of the vertical list: header with reorder/remove, type specific configuration form below. */
const props = defineProps<{ step: AutomationStep; index: number; total: number; others: string[]; readonly?: boolean; /** side panel mode: always open, no reorder buttons */ panel?: boolean; /** platform-wide automation: may notify the operators */ platform?: boolean; trigger?: AutomationDefinition['trigger']; steps?: AutomationStep[] }>()
const emit = defineEmits<{ up: []; down: []; remove: [] }>()
const { t } = useI18n()

const open = ref(props.panel || (!props.step.name && props.index >= 0))
const c = computed(() => props.step.config as Record<string, any>)
const icons = STEP_ICONS
const sel = (values: string[], prefix: string) => values.map((v) => ({ value: v, label: t(`${prefix}.${v}`) }))
const stepOptions = computed(() => props.others.map((id) => ({ value: id, label: id })))
const setNum = (key: string, v: string) => { c.value[key] = v === '' ? undefined : Number(v) }
const setOpt = (key: string, v: string) => { c.value[key] = v || undefined }

// API action: one operation of the catalog, its target fields and optional body fields
const ph = (path: string) => `{{${path}}}`
const op = computed(() => operationOf(c.value.operationId))
const opOptions = computed(() => API_OPERATIONS.map((o) => ({ value: o.id, label: t(`automations.catalog.op.${o.id}.title`) })))
const setOperation = (id: string) => {
  const next = operationOf(id)
  c.value.operationId = id
  c.value.params = Object.fromEntries((next?.params ?? []).map((p) => [p.name, c.value.params?.[p.name] ?? (p.placeholder ? `{{${p.placeholder}}}` : '')]))
  c.value.body = undefined
}
const setParam = (name: string, v: string) => { c.value.params = { ...c.value.params, [name]: v } }
const setBody = (name: string, v: string) => {
  const body = { ...(c.value.body ?? {}), [name]: v }
  if (!v) delete body[name]
  c.value.body = Object.keys(body).length ? body : undefined
}
const toOptions = computed(() => sel(props.platform ? ['owners', 'members', 'operators'] : ['owners', 'members'], 'automations.to'))
const problems = computed(() => stepProblems(props.step, props.others))
const values = computed(() => (props.trigger && props.steps ? placeholdersFor(props.trigger, props.steps, props.index) : []))
</script>

<template>
  <li class="step">
    <div class="head">
      <button type="button" class="toggle" :aria-expanded="open" :disabled="panel" @click="open = !open">
        <component :is="open ? ChevronDown : ChevronRight" v-if="!panel" :size="16" aria-hidden="true" />
        <span class="num" aria-hidden="true">{{ index + 1 }}</span>
        <component :is="icons[step.type]" :size="16" aria-hidden="true" />
        <strong class="truncate">{{ step.name || t(`automations.step.${step.type}`) }}</strong>
        <span v-if="!panel" class="small faint">{{ t(`automations.step.${step.type}`) }}</span>
      </button>
      <div v-if="!readonly" class="tools">
        <IconButton v-if="!panel" :icon="ArrowUp" :label="t('automations.move_up')" :disabled="index === 0" @click="emit('up')" />
        <IconButton v-if="!panel" :icon="ArrowDown" :label="t('automations.move_down')" :disabled="index === total - 1" @click="emit('down')" />
        <IconButton :icon="Trash2" :label="t('automations.remove_step')" @click="emit('remove')" />
      </div>
    </div>
    <div v-if="open" class="body form">
      <div class="form-row">
        <TextField v-model="step.name" :label="t('automations.step_name')" :example="t('automations.step_name_example')" :hint="t('automations.step_name_hint')" :disabled="readonly" />
        <SelectField v-model="step.onError" :label="t('automations.on_error')" :hint="t('automations.on_error_hint')" :help="t('automations.on_error_help')" :options="sel(['stop', 'continue'], 'automations.on_error_value')" :disabled="readonly" />
      </div>

      <template v-if="step.type === 'api'">
        <SelectField :model-value="c.operationId" :label="t('automations.cfg.operation')" :hint="t('automations.cfg.operation_hint')" :help="op ? t(`automations.catalog.op.${op.id}.what`) : t('automations.cfg.operation_help')" :options="opOptions" required :disabled="readonly" @update:model-value="setOperation" />
        <template v-if="op">
          <TextField v-for="p in op.params" :key="p.name" :model-value="c.params?.[p.name]" :label="t(`automations.cfg.param.${p.name}`)" :hint="t(`automations.cfg.param.${p.name}_hint`)" :example="p.placeholder ? t('automations.cfg.placeholder_example', { value: ph(p.placeholder) }) : t(`automations.cfg.param.${p.name}_example`)" mono required :disabled="readonly" @update:model-value="setParam(p.name, $event)" />
          <TextField v-for="b in op.body" :key="b.name" :model-value="c.body?.[b.name]" :label="t(`automations.cfg.body_field.${b.name}`)" :hint="t(`automations.cfg.body_field.${b.name}_hint`)" :required="b.required" mono :disabled="readonly" @update:model-value="setBody(b.name, $event)" />
          <p v-if="op.needsApproval" class="small warn">{{ t('automations.catalog.needs_approval') }}</p>
        </template>
      </template>

      <template v-else-if="step.type === 'http'">
        <div class="form-row">
          <SelectField v-model="c.method" :label="t('automations.cfg.method')" :options="['GET', 'POST', 'PUT', 'PATCH', 'DELETE'].map((m) => ({ value: m, label: m }))" />
          <TextField :model-value="c.timeoutSeconds" type="number" :min="1" :max="30" :label="t('automations.cfg.timeout')" :example="t('automations.cfg.timeout_example')" :hint="t('automations.cfg.timeout_hint')" @update:model-value="setNum('timeoutSeconds', $event)" />
        </div>
        <TextField v-model="c.url" :label="t('automations.cfg.url')" :hint="t('automations.cfg.url_hint')" :example="t('automations.cfg.url_example')" mono required :disabled="readonly" />
        <JsonField v-model="c.headers" :label="t('automations.cfg.headers')" :hint="t('automations.cfg.headers_hint')" :rows="3" />
        <JsonField v-model="c.body" :label="t('automations.cfg.body')" />
      </template>

      <template v-else-if="step.type === 'notify'">
        <div class="form-row">
          <SelectField v-model="c.channel" :label="t('automations.cfg.channel')" :hint="t('automations.cfg.channel_hint')" :options="sel(['notification', 'email'], 'automations.channel')" />
          <SelectField v-model="c.to" :label="t('automations.cfg.to')" :hint="t('automations.cfg.to_hint')" :options="toOptions" />
          <SelectField v-model="c.severity" :label="t('automations.cfg.severity')" :options="sel(['info', 'warning', 'critical'], 'notifications.severity')" />
        </div>
        <TextField :model-value="c.subject" :label="t('automations.cfg.subject')" :example="t('automations.cfg.subject_example')" @update:model-value="setOpt('subject', $event)" />
        <TextField v-model="c.message" :label="t('automations.cfg.message')" :hint="t('automations.cfg.template_hint')" :example="t('automations.cfg.message_example')" multiline required />
      </template>

      <template v-else-if="step.type === 'ai'">
        <div class="form-row">
          <SelectField v-model="c.task" :label="t('automations.cfg.task')" :hint="t('automations.cfg.task_hint')" :options="sel(['diagnose', 'summarize'], 'automations.task')" />
          <TextField :model-value="c.lines" type="number" :min="10" :max="1000" :label="t('automations.cfg.lines')" :example="t('automations.cfg.lines_example')" @update:model-value="setNum('lines', $event)" />
        </div>
        <TextField :model-value="c.serviceId" :label="t('automations.cfg.service_id')" :example="t('automations.cfg.service_id_example')" :hint="t('automations.cfg.template_hint')" mono @update:model-value="setOpt('serviceId', $event)" />
        <TextField :model-value="c.instruction" :label="t('automations.cfg.instruction')" :example="t('automations.cfg.instruction_example')" multiline @update:model-value="setOpt('instruction', $event)" />
        <TextField :model-value="c.modelId" :label="t('automations.cfg.model_id')" :example="t('automations.cfg.model_id_example')" mono @update:model-value="setOpt('modelId', $event)" />
      </template>

      <template v-else-if="step.type === 'approval'">
        <TextField v-model="c.message" :label="t('automations.cfg.approval_message')" :example="t('automations.cfg.approval_message_example')" :hint="t('automations.cfg.approval_hint')" :help="t('automations.cfg.approval_help')" multiline required />
        <TextField :model-value="c.timeoutMinutes" type="number" :min="5" :max="10080" :label="t('automations.cfg.timeout_minutes')" :example="t('automations.cfg.timeout_minutes_example')" :hint="t('automations.cfg.timeout_minutes_hint')" @update:model-value="setNum('timeoutMinutes', $event)" />
      </template>

      <template v-else-if="step.type === 'integration_action'">
        <div class="form-row">
          <TextField v-model="c.integrationKey" :label="t('automations.cfg.integration_key')" :hint="t('automations.cfg.integration_key_hint')" :example="t('automations.cfg.integration_key_example')" mono required :disabled="readonly" />
          <TextField v-model="c.actionKey" :label="t('automations.cfg.action_key')" :hint="t('automations.cfg.action_key_hint')" :example="t('automations.cfg.action_key_example')" mono required :disabled="readonly" />
        </div>
        <JsonField v-model="c.input" :label="t('automations.cfg.action_input')" :hint="t('automations.cfg.action_input_hint')" :help="t('automations.cfg.action_input_help')" :example="t('automations.cfg.action_input_example')" :rows="5" />
        <p class="small warn">{{ t('automations.cfg.action_write_note') }}</p>
      </template>

      <template v-else-if="step.type === 'lookup_ref'">
        <div class="form-row">
          <TextField v-model="c.integrationKey" :label="t('automations.cfg.integration_key')" :hint="t('automations.cfg.integration_key_hint')" :example="t('automations.cfg.integration_key_example')" mono required :disabled="readonly" />
          <SelectField :model-value="c.resourceType" :label="t('automations.cfg.resource_type')" :hint="t('automations.cfg.resource_type_hint')" :options="['customer', 'subscription', 'project', 'service', 'domain'].map((x) => ({ value: x, label: t(`integrations.resource.${x}`) }))" :empty="t('automations.cfg.any_type')" @update:model-value="setOpt('resourceType', $event)" />
        </div>
        <TextField v-model="c.externalId" :label="t('automations.cfg.external_id')" :hint="t('automations.cfg.external_id_hint')" :help="t('automations.cfg.external_id_help')" :example="t('automations.cfg.external_id_example')" mono required :disabled="readonly" />
      </template>

      <template v-else-if="step.type === 'wait'">
        <TextField :model-value="c.seconds" type="number" :min="10" :max="86400" :label="t('automations.cfg.seconds')" :hint="t('automations.cfg.seconds_hint')" :help="t('automations.cfg.seconds_help')" :example="t('automations.cfg.seconds_example')" required :disabled="readonly" @update:model-value="setNum('seconds', $event)" />
      </template>

      <template v-else>
        <TextField v-model="c.expression" :label="t('automations.cfg.expression')" :hint="t('automations.cfg.expression_hint')" :example="t('automations.cfg.expression_example')" :help="t('automations.cfg.expression_help')" mono required />
        <div class="form-row">
          <SelectField :model-value="c.then" :label="t('automations.cfg.then')" :hint="t('automations.cfg.then_hint')" :options="stepOptions" :empty="t('automations.cfg.next_step')" @update:model-value="setOpt('then', $event)" />
          <SelectField :model-value="c.else" :label="t('automations.cfg.else')" :options="stepOptions" :empty="t('automations.cfg.next_step')" @update:model-value="setOpt('else', $event)" />
        </div>
      </template>
      <details v-if="values.length && !readonly" class="vals">
        <summary>{{ t('automations.values.title') }}</summary>
        <p class="small muted">{{ t('automations.values.help') }}</p>
        <ul class="plain"><li v-for="v in values" :key="v"><code class="small">{{ ph(v) }}</code></li></ul>
      </details>
      <ul v-if="problems.length" class="plain probs" role="status">
        <li v-for="p in problems" :key="p" class="small warn">{{ t(`automations.problem.${p.split('.')[0]}`) }}</li>
      </ul>
    </div>
  </li>
</template>

<style scoped>
.step { background: var(--surface); border: 1px solid var(--border); border-radius: var(--radius-l); box-shadow: var(--shadow-1); list-style: none; }
.head { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-2); padding-right: var(--sp-2); }
.toggle { all: unset; flex: 1; min-width: 0; display: flex; align-items: center; gap: var(--sp-2); min-height: var(--touch); padding: 0 var(--sp-3); cursor: pointer; box-sizing: border-box; }
.toggle:focus-visible { outline: 2px solid var(--focus); outline-offset: -2px; border-radius: var(--radius-l); }
.num { display: inline-grid; place-items: center; width: 1.5rem; height: 1.5rem; border-radius: 50%; background: var(--accent-soft); color: var(--accent); font-size: var(--fs-s); font-weight: 700; flex: none; }
.tools { display: flex; flex: none; }
.warn { color: var(--warn); }
.vals { font-size: var(--fs-s); }
.vals summary { cursor: pointer; }
.probs { display: grid; gap: var(--sp-1); }
.body { padding: var(--sp-3) var(--sp-4) var(--sp-4); border-top: 1px solid var(--border); }
</style>
