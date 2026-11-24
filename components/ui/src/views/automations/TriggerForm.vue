<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { KeyRound } from 'lucide-vue-next'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import JsonField from '@/components/ui/JsonField.vue'
import CopyField from '@/components/ui/CopyField.vue'
import Button from '@/components/ui/Button.vue'
import { newTrigger, type TriggerType } from './steps'
import type { AutomationDefinition } from '@/api/types'

/** Trigger configuration (event, schedule or webhook). Edits `draft.trigger` in place. */
const props = defineProps<{ draft: AutomationDefinition; isNew: boolean; editable: boolean }>()
const emit = defineEmits<{ dirty: []; rotate: [] }>()
const { t } = useI18n()

const setTrigger = (type: string) => { props.draft.trigger = newTrigger(type as TriggerType); emit('dirty') }
</script>

<template>
  <div class="form">
    <SelectField
      :model-value="draft.trigger.type" :label="t('automations.trigger_type')" :hint="t('automations.trigger_type_hint')" :help="t('automations.trigger_type_help')"
      :options="['event', 'webhook', 'schedule', 'integration_route'].map((x) => ({ value: x, label: t(`automations.trigger_${x}`) }))" :disabled="!editable" @update:model-value="setTrigger"
    />
    <template v-if="draft.trigger.type === 'event'">
      <TextField v-model="draft.trigger.pattern" :label="t('automations.event_pattern')" :hint="t('automations.event_pattern_hint')" :example="t('automations.event_pattern_example')" mono required :disabled="!editable" @update:model-value="emit('dirty')" />
      <JsonField v-model="draft.trigger.filter" :label="t('automations.event_filter')" :hint="t('automations.event_filter_hint')" :help="t('automations.event_filter_help')" :rows="3" @update:model-value="emit('dirty')" />
    </template>
    <template v-else-if="draft.trigger.type === 'schedule'">
      <div class="form-row">
        <TextField v-model="draft.trigger.cron" :label="t('automations.cron')" :hint="t('automations.cron_hint')" :help="t('automations.cron_help')" :example="t('automations.cron_example')" mono required :disabled="!editable" @update:model-value="emit('dirty')" />
        <TextField v-model="draft.trigger.timezone" :label="t('automations.timezone')" :hint="t('automations.timezone_hint')" :example="t('automations.timezone_example')" mono required :disabled="!editable" @update:model-value="emit('dirty')" />
      </div>
    </template>
    <template v-else-if="draft.trigger.type === 'integration_route'">
      <p class="muted">{{ t('automations.route_intro') }}</p>
      <div class="form-row">
        <TextField v-model="draft.trigger.integrationKey" :label="t('automations.route_integration')" :hint="t('automations.route_integration_hint')" :example="t('automations.route_integration_example')" mono required :disabled="!editable" @update:model-value="emit('dirty')" />
        <TextField v-model="draft.trigger.routeKey" :label="t('automations.route_key')" :hint="t('automations.route_key_hint')" :example="t('automations.route_key_example')" mono required :disabled="!editable" @update:model-value="emit('dirty')" />
      </div>
      <JsonField v-model="draft.trigger.filter" :label="t('automations.event_filter')" :hint="t('automations.event_filter_hint')" :help="t('automations.event_filter_help')" :rows="3" @update:model-value="emit('dirty')" />
    </template>
    <template v-else-if="draft.trigger.type === 'webhook'">
      <p class="muted">{{ t('automations.webhook_intro') }}</p>
      <CopyField v-if="draft.trigger.url" :label="t('automations.webhook_url')" :value="draft.trigger.url" />
      <p v-if="!isNew" class="small muted">{{ draft.trigger.secretSet ? t('automations.webhook_secret_set') : t('automations.webhook_secret_unset') }}</p>
      <div v-if="!isNew && editable"><Button size="s" :icon="KeyRound" @click="emit('rotate')">{{ t('automations.rotate_secret') }}</Button></div>
    </template>
  </div>
</template>
