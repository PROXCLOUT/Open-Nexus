<script setup lang="ts">
/* eslint-disable @typescript-eslint/no-explicit-any */
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowUp, ArrowDown, Trash2, ChevronDown, ChevronRight, Plug, Globe, Bell, Sparkles, UserCheck, GitBranch } from 'lucide-vue-next'
import IconButton from '@/components/ui/IconButton.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import JsonField from '@/components/ui/JsonField.vue'
import type { AutomationStep } from '@/api/types'

/** One step of the vertical list: header with reorder/remove, type specific configuration form below. */
const props = defineProps<{ step: AutomationStep; index: number; total: number; others: string[]; readonly?: boolean }>()
const emit = defineEmits<{ up: []; down: []; remove: [] }>()
const { t } = useI18n()

const open = ref(!props.step.name && props.index >= 0)
const c = computed(() => props.step.config as Record<string, any>)
const icons = { api: Plug, http: Globe, notify: Bell, ai: Sparkles, approval: UserCheck, condition: GitBranch } as const
const sel = (values: string[], prefix: string) => values.map((v) => ({ value: v, label: t(`${prefix}.${v}`) }))
const stepOptions = computed(() => props.others.map((id) => ({ value: id, label: id })))
const setNum = (key: string, v: string) => { c.value[key] = v === '' ? undefined : Number(v) }
const setOpt = (key: string, v: string) => { c.value[key] = v || undefined }
</script>

<template>
  <li class="step">
    <div class="head">
      <button type="button" class="toggle" :aria-expanded="open" @click="open = !open">
        <component :is="open ? ChevronDown : ChevronRight" :size="16" aria-hidden="true" />
        <span class="num" aria-hidden="true">{{ index + 1 }}</span>
        <component :is="icons[step.type]" :size="16" aria-hidden="true" />
        <strong class="truncate">{{ step.name || t(`automations.step.${step.type}`) }}</strong>
        <span class="small faint">{{ t(`automations.step.${step.type}`) }}</span>
      </button>
      <div v-if="!readonly" class="tools">
        <IconButton :icon="ArrowUp" :label="t('automations.move_up')" :disabled="index === 0" @click="emit('up')" />
        <IconButton :icon="ArrowDown" :label="t('automations.move_down')" :disabled="index === total - 1" @click="emit('down')" />
        <IconButton :icon="Trash2" :label="t('automations.remove_step')" @click="emit('remove')" />
      </div>
    </div>
    <div v-if="open" class="body form">
      <div class="form-row">
        <TextField v-model="step.name" :label="t('automations.step_name')" :disabled="readonly" />
        <SelectField v-model="step.onError" :label="t('automations.on_error')" :options="sel(['stop', 'continue'], 'automations.on_error_value')" :disabled="readonly" />
      </div>

      <template v-if="step.type === 'api'">
        <TextField v-model="c.operationId" :label="t('automations.cfg.operation')" :hint="t('automations.cfg.operation_hint')" mono required :disabled="readonly" />
        <JsonField v-model="c.params" :label="t('automations.cfg.params')" :hint="t('automations.cfg.json_hint')" />
        <JsonField v-model="c.body" :label="t('automations.cfg.body')" />
      </template>

      <template v-else-if="step.type === 'http'">
        <div class="form-row">
          <SelectField v-model="c.method" :label="t('automations.cfg.method')" :options="['GET', 'POST', 'PUT', 'PATCH', 'DELETE'].map((m) => ({ value: m, label: m }))" />
          <TextField :model-value="c.timeoutSeconds" type="number" :min="1" :max="60" :label="t('automations.cfg.timeout')" @update:model-value="setNum('timeoutSeconds', $event)" />
        </div>
        <TextField v-model="c.url" :label="t('automations.cfg.url')" :hint="t('automations.cfg.url_hint')" mono required :disabled="readonly" />
        <JsonField v-model="c.headers" :label="t('automations.cfg.headers')" :hint="t('automations.cfg.headers_hint')" :rows="3" />
        <JsonField v-model="c.body" :label="t('automations.cfg.body')" />
      </template>

      <template v-else-if="step.type === 'notify'">
        <div class="form-row">
          <SelectField v-model="c.channel" :label="t('automations.cfg.channel')" :options="sel(['notification', 'email'], 'automations.channel')" />
          <SelectField v-model="c.to" :label="t('automations.cfg.to')" :options="sel(['owners', 'members', 'operators'], 'automations.to')" />
          <SelectField v-model="c.severity" :label="t('automations.cfg.severity')" :options="sel(['info', 'warning', 'critical'], 'notifications.severity')" />
        </div>
        <TextField :model-value="c.subject" :label="t('automations.cfg.subject')" @update:model-value="setOpt('subject', $event)" />
        <TextField v-model="c.message" :label="t('automations.cfg.message')" :hint="t('automations.cfg.template_hint')" multiline required />
      </template>

      <template v-else-if="step.type === 'ai'">
        <div class="form-row">
          <SelectField v-model="c.task" :label="t('automations.cfg.task')" :options="sel(['diagnose', 'summarize'], 'automations.task')" />
          <TextField :model-value="c.lines" type="number" :min="10" :max="1000" :label="t('automations.cfg.lines')" @update:model-value="setNum('lines', $event)" />
        </div>
        <TextField :model-value="c.serviceId" :label="t('automations.cfg.service_id')" :hint="t('automations.cfg.template_hint')" mono @update:model-value="setOpt('serviceId', $event)" />
        <TextField :model-value="c.instruction" :label="t('automations.cfg.instruction')" multiline @update:model-value="setOpt('instruction', $event)" />
        <TextField :model-value="c.modelId" :label="t('automations.cfg.model_id')" mono @update:model-value="setOpt('modelId', $event)" />
      </template>

      <template v-else-if="step.type === 'approval'">
        <TextField v-model="c.message" :label="t('automations.cfg.approval_message')" multiline required />
        <TextField :model-value="c.timeoutMinutes" type="number" :min="1" :label="t('automations.cfg.timeout_minutes')" @update:model-value="setNum('timeoutMinutes', $event)" />
      </template>

      <template v-else>
        <TextField v-model="c.expression" :label="t('automations.cfg.expression')" :hint="t('automations.cfg.expression_hint')" mono required />
        <div class="form-row">
          <SelectField :model-value="c.then" :label="t('automations.cfg.then')" :options="stepOptions" :empty="t('automations.cfg.next_step')" @update:model-value="setOpt('then', $event)" />
          <SelectField :model-value="c.else" :label="t('automations.cfg.else')" :options="stepOptions" :empty="t('automations.cfg.next_step')" @update:model-value="setOpt('else', $event)" />
        </div>
      </template>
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
.body { padding: var(--sp-3) var(--sp-4) var(--sp-4); border-top: 1px solid var(--border); }
</style>
