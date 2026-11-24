<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { PRESETS, checkSchedule, describeSchedule, nextRuns, normalize } from '@/utils/cron'
import { formatDate } from '@/utils/format'
import type { S } from '@/api/types'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField, { type Option } from '@/components/ui/SelectField.vue'
import Switch from '@/components/ui/Switch.vue'

/** Create or edit one cron job: presets, plain-language preview of the schedule and the next start times. */
const props = defineProps<{ environmentId: string; job: S['CronJob'] | null; services: S['Service'][] }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t, locale } = useI18n()

const form = reactive({
  name: props.job?.name ?? '',
  schedule: props.job?.schedule ?? '0 3 * * *',
  command: props.job?.command ?? '',
  serviceId: props.job?.serviceId ?? '',
  enabled: props.job?.enabled ?? true,
  notifyOnFailure: props.job?.notifyOnFailure ?? false,
  timeoutSeconds: String(props.job?.timeoutSeconds ?? 300),
  timezone: props.job?.timezone ?? 'Europe/Berlin',
})
const busy = ref(false)
const error = ref('')

const check = computed(() => checkSchedule(form.schedule))
const scheduleError = computed(() => (check.value === 'invalid' ? t('cron.schedule_invalid') : check.value === 'too_frequent' ? t('cron.interval_too_short', { minutes: 5 }) : ''))
const human = computed(() => describeSchedule(form.schedule, t, locale.value))
const upcoming = computed(() => nextRuns(form.schedule, form.timezone, 3))
const serviceOptions = computed<Option[]>(() => props.services.filter((s) => s.kind !== 'database').map((s) => ({ value: s.id, label: s.name })))
const zones = computed<Option[]>(() => {
  const list = typeof Intl.supportedValuesOf === 'function' ? Intl.supportedValuesOf('timeZone') : ['Europe/Berlin', 'UTC']
  return [...new Set(['Europe/Berlin', 'UTC', ...list])].map((z) => ({ value: z, label: z }))
})

async function submit() {
  if (check.value !== 'ok') { error.value = scheduleError.value; return }
  busy.value = true
  error.value = ''
  const body: S['CronJobInput'] = {
    name: form.name.trim(), schedule: normalize(form.schedule), command: form.command.trim(), serviceId: form.serviceId || null,
    enabled: form.enabled, notifyOnFailure: form.notifyOnFailure, timeoutSeconds: Number(form.timeoutSeconds) || 300, timezone: form.timezone,
  }
  try {
    if (props.job) await unwrap(api.PUT('/environments/{environmentId}/cron-jobs/{cronJobId}', { params: { path: { environmentId: props.environmentId, cronJobId: props.job.id } }, body }))
    else await unwrap(api.POST('/environments/{environmentId}/cron-jobs', { params: { path: { environmentId: props.environmentId } }, body }))
    emit('saved')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="job ? t('cron.edit') : t('cron.new')" size="l" :busy="busy" :error="error" novalidate :submit-label="t('common.save')" @close="emit('close')" @submit="submit">
    <TextField v-model="form.name" :label="t('cron.name')" required :hint="t('cron.name_hint')" :example="t('cron.name_example')" />

    <div class="presets" role="group" :aria-label="t('cron.presets')">
      <button v-for="p in PRESETS" :key="p.id" type="button" class="chip" :aria-pressed="form.schedule === p.schedule" @click="form.schedule = p.schedule">{{ t(`cron.preset.${p.id}`) }}</button>
    </div>
    <TextField v-model="form.schedule" :label="t('cron.schedule')" required mono :error="scheduleError" :hint="t('cron.schedule_hint')" :example="'0 3 * * 1'" :help="t('cron.schedule_help')" />
    <p v-if="check === 'ok'" class="preview" role="status">
      <strong>{{ human }}</strong>
      <span class="muted small">{{ t('cron.next_runs') }}: {{ upcoming.map((d) => formatDate(d.toISOString())).join(' · ') }}</span>
    </p>

    <TextField v-model="form.command" :label="t('cron.command')" required mono :hint="t('cron.command_hint')" :example="'php artisan schedule:run'" :help="t('cron.command_help')" />

    <div class="form-row">
      <SelectField v-model="form.serviceId" :label="t('cron.service')" :options="serviceOptions" :empty="t('cron.service_env')" :hint="t('cron.service_hint')" />
      <SelectField v-model="form.timezone" :label="t('cron.timezone')" :options="zones" :hint="t('cron.timezone_hint')" />
      <TextField v-model="form.timeoutSeconds" type="number" :min="1" :max="3600" :label="t('cron.timeout')" :hint="t('cron.timeout_hint')" :example="'300'" />
    </div>
    <Switch v-model="form.enabled" :label="t('cron.enabled')" :hint="t('cron.enabled_hint')" />
    <Switch v-model="form.notifyOnFailure" :label="t('cron.notify')" :hint="t('cron.notify_hint')" />
  </FormDialog>
</template>

<style scoped>
.presets { display: flex; flex-wrap: wrap; gap: var(--sp-2); }
.chip { border: 1px solid var(--border-strong); background: var(--surface); color: var(--text); border-radius: 999px; min-height: 2rem; padding: 0 var(--sp-3); cursor: pointer; }
.chip[aria-pressed="true"] { background: var(--accent-soft); border-color: var(--accent); color: var(--accent); font-weight: 600; }
.chip:focus-visible { outline: 2px solid var(--focus); }
.preview { margin: 0; display: grid; gap: 2px; padding: var(--sp-3); border-radius: var(--radius); background: var(--surface-2); }
</style>
