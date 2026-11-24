<script setup lang="ts">
import { computed, onMounted, reactive, ref, watch } from 'vue'
import { useI18n } from 'vue-i18n'
import { ShieldCheck, ShieldAlert } from 'lucide-vue-next'
import { api, errorMessage, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { cronToFrequency, frequencyToCron, parseCron, reducesRetention, retentionParts, RETENTION_UNITS, type Frequency, type RetentionUnit } from '@/utils/backupTargets'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import Switch from '@/components/ui/Switch.vue'
import Badge from '@/components/ui/Badge.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import SchedulePreview from './SchedulePreview.vue'
import RetentionSentence from './RetentionSentence.vue'
import type { S } from '@/api/types'

/** Create or edit a backup policy: scope, schedule with preview, retention with explanation, targets with 3-2-1 status, restore test. */
const props = defineProps<{ policy?: S['BackupPolicy']; subscriptionId?: string }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t } = useI18n()
const { can } = useAuth()

const edit = !!props.policy
const initial = props.policy
const startCron = initial?.schedule?.cron as string | undefined
const startFreq = startCron ? cronToFrequency(startCron) : null
const form = reactive({
  name: initial?.name ?? '',
  enabled: initial?.enabled ?? true,
  scopeType: String((initial?.scope as { type?: string } | undefined)?.type ?? 'subscription'),
  scopeId: String((initial?.scope as { id?: string } | undefined)?.id ?? props.subscriptionId ?? ''),
  advanced: !!startCron && !startFreq,
  frequency: (startFreq?.frequency ?? 'daily') as Frequency,
  at: startFreq?.at ?? '02:30',
  weekday: startFreq?.weekday ?? 0,
  dayOfMonth: startFreq?.dayOfMonth ?? 1,
  cron: startCron ?? '30 2 * * *',
  retention: { hourly: 0, daily: 7, weekly: 4, monthly: 6, yearly: 0, ...(initial?.retention ?? {}) } as Record<RetentionUnit, number>,
  targetIds: (initial?.targetRefs.map((r) => r.id) ?? []) as string[],
  includeDatabases: initial?.includeDatabases ?? true,
  includeMail: initial?.includeMail ?? false,
  restoreEnabled: initial?.restoreTest?.enabled ?? true,
  restoreFrequency: (initial?.restoreTest?.frequency ?? 'monthly') as string,
  restoreSample: (initial?.restoreTest?.sample ?? 'random') as string,
})
const before = { ...form.retention }
const confirmReduction = ref(false)
const preview = ref<S['BackupRetentionPreview']>()
const busy = ref(false)
const error = ref('')
const touched = ref(false)

const cron = computed(() => (form.advanced ? form.cron.trim() : frequencyToCron({ frequency: form.frequency, at: form.at, weekday: form.weekday, dayOfMonth: form.dayOfMonth })))
const reduces = computed(() => edit && reducesRetention(before, form.retention))
const targets = ref<S['AvailableBackupTarget'][]>([])
onMounted(async () => {
  try { targets.value = (await unwrap(api.GET('/backup-policies/available-targets', { params: { query: query({ perPage: 100 }) } }))).items } catch (e) { error.value = errorMessage(e) }
})
const scopeTypes = computed(() => [...(can('backuptarget.manage') ? ['system'] : []), 'subscription', 'project', 'environment'])
const picked = computed(() => targets.value.filter((x) => form.targetIds.includes(x.id)))
const rule = computed(() => {
  const off = picked.value.filter((x) => x.type !== 'local')
  return { copies: picked.value.length + 1, locations: new Set(picked.value.map((x) => x.regionKey ?? x.type)).size + 1, offsite: off.length }
})
const rule321 = computed(() => rule.value.copies >= 3 && rule.value.locations >= 2 && rule.value.offsite >= 1)
const errors = computed(() => ({
  name: touched.value && form.name.trim().length < 2 ? t('backuptargets.err_name') : '',
  cron: touched.value && !parseCron(cron.value) ? t('backuptargets.err_cron') : '',
  targets: touched.value && form.targetIds.length === 0 ? t('backuptargets.err_targets') : '',
  scope: touched.value && form.scopeType !== 'system' && !form.scopeId ? t('backuptargets.err_scope') : '',
}))
const valid = computed(() => !Object.values(errors.value).some(Boolean))

watch(() => form.retention, () => { preview.value = undefined; confirmReduction.value = false }, { deep: true })
async function showPreview() {
  if (!props.policy) return
  try { preview.value = await unwrap(api.POST('/backup-policies/{backupPolicyId}/retention-preview', { params: { path: { backupPolicyId: props.policy.id } }, body: { retention: form.retention } })) } catch (e) { error.value = errorMessage(e) }
}

async function save() {
  touched.value = true
  if (!valid.value || (reduces.value && !confirmReduction.value)) return
  if (reduces.value && !preview.value) { await showPreview(); return }
  busy.value = true
  error.value = ''
  const body = {
    name: form.name.trim(), enabled: form.enabled,
    scope: form.scopeType === 'system' ? { type: 'system' } : { type: form.scopeType, id: form.scopeId },
    schedule: form.advanced ? { cron: cron.value } : { frequency: form.frequency, at: form.at, weekday: form.weekday, dayOfMonth: form.dayOfMonth },
    retention: form.retention, targetIds: form.targetIds,
    includeDatabases: form.includeDatabases, includeMail: form.includeMail,
    restoreTest: { enabled: form.restoreEnabled, frequency: form.restoreFrequency, sample: form.restoreSample },
    ...(edit ? { confirmRetentionReduction: confirmReduction.value } : {}),
  }
  try {
    if (props.policy) await unwrap(api.PATCH('/backup-policies/{backupPolicyId}', { params: { path: { backupPolicyId: props.policy.id } }, body: body as never }))
    else await unwrap(api.POST('/backup-policies', { body: body as never }))
    emit('saved')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
function toggle(id: string) {
  const i = form.targetIds.indexOf(id)
  if (i >= 0) form.targetIds.splice(i, 1)
  else form.targetIds.push(id)
}
const weekdays = [0, 1, 2, 3, 4, 5, 6]
</script>

<template>
  <FormDialog :title="edit ? t('backuptargets.policy_edit') : t('backuptargets.policy_new')" size="l" novalidate :busy="busy" :error="error" @close="emit('close')" @submit="save">
    <StepIntro :what="t('backuptargets.policy_what')" :next="t('backuptargets.policy_next')" />
    <TextField v-model="form.name" :label="t('backuptargets.policy_name')" :hint="t('backuptargets.policy_name_hint')" :help="t('backuptargets.policy_name_help')" :example="t('backuptargets.policy_name_example')" :error="errors.name" required />

    <fieldset class="grp">
      <legend>{{ t('backuptargets.scope') }}</legend>
      <SelectField v-if="!edit && !subscriptionId" :model-value="form.scopeType" :label="t('backuptargets.scope_type')" :options="scopeTypes.map((s) => ({ value: s, label: t(`backuptargets.scope_${s}`) }))" :hint="t('backuptargets.scope_hint')" :help="t('backuptargets.scope_help')" :example="t('backuptargets.scope_example')" @update:model-value="(v) => { form.scopeType = v as typeof form.scopeType; form.scopeId = '' }" />
      <p v-else class="small"><Badge>{{ t(`backuptargets.scope_${form.scopeType}`) }}</Badge></p>
      <EntityPicker v-if="!edit && form.scopeType !== 'system'" v-model="form.scopeId" :kind="form.scopeType as 'subscription' | 'project' | 'environment'" :subscription-id="subscriptionId" :label="t('backuptargets.scope_object')" :empty="t('common.choose')" :hint="t('backuptargets.scope_object_hint')" :error="errors.scope" required />
    </fieldset>

    <fieldset class="grp">
      <legend>{{ t('backuptargets.schedule') }}</legend>
      <Switch v-model="form.advanced" :label="t('backuptargets.cron_advanced')" :hint="t('backuptargets.cron_advanced_hint')" :help="t('backuptargets.cron_advanced_help')" />
      <TextField v-if="form.advanced" v-model="form.cron" :label="t('backuptargets.cron')" :hint="t('backuptargets.cron_hint')" :help="t('backuptargets.cron_help')" example="30 2 * * *" :error="errors.cron" mono required />
      <div v-else class="row3">
        <SelectField v-model="form.frequency" :label="t('backuptargets.frequency')" :options="(['hourly', 'daily', 'weekly', 'monthly'] as const).map((f) => ({ value: f, label: t(`backuptargets.freq_${f}`) }))" :hint="t('backuptargets.frequency_hint')" :help="t('backuptargets.frequency_help')" :example="t('backuptargets.freq_daily')" />
        <TextField v-model="form.at" type="time" :label="form.frequency === 'hourly' ? t('backuptargets.minute') : t('backuptargets.at')" :hint="t('backuptargets.at_hint')" :help="t('backuptargets.at_help')" example="02:30" />
        <SelectField v-if="form.frequency === 'weekly'" :model-value="String(form.weekday)" :label="t('backuptargets.weekday')" :options="weekdays.map((d) => ({ value: String(d), label: t(`backuptargets.wd_${d}`) }))" :hint="t('backuptargets.weekday_hint')" :help="t('backuptargets.weekday_help')" :example="t('backuptargets.wd_0')" @update:model-value="(v) => (form.weekday = Number(v))" />
        <TextField v-if="form.frequency === 'monthly'" :model-value="form.dayOfMonth" type="number" :min="1" :max="28" :label="t('backuptargets.day_of_month')" :hint="t('backuptargets.day_of_month_hint')" :help="t('backuptargets.day_of_month_help')" example="1" @update:model-value="(v) => (form.dayOfMonth = Number(v) || 1)" />
      </div>
      <SchedulePreview :cron="cron" />
    </fieldset>

    <fieldset class="grp">
      <legend>{{ t('backuptargets.retention') }}</legend>
      <p class="small muted">{{ t('backuptargets.retention_hint') }}</p>
      <div class="row5">
        <TextField v-for="u in RETENTION_UNITS" :key="u" :model-value="form.retention[u]" type="number" :min="0" :label="t(`backuptargets.ret_${u}`)" :hint="t(`backuptargets.ret_${u}_hint`)" :help="t(`backuptargets.ret_${u}_help`)" :example="t(`backuptargets.ret_${u}_ex`)" @update:model-value="(v) => (form.retention[u] = Math.max(0, Number(v) || 0))" />
      </div>
      <RetentionSentence :parts="retentionParts(form.retention)" />
      <div v-if="reduces" class="box warnb" role="alert">
        <p><ShieldAlert :size="16" aria-hidden="true" /> <strong>{{ t('backuptargets.reduce_title') }}</strong></p>
        <p class="small">{{ t('backuptargets.reduce_text') }}</p>
        <p v-if="preview" class="small">{{ t('backuptargets.reduce_preview', { keep: preview.keep, remove: preview.remove }) }}<template v-if="preview.lockedByObjectLock"> {{ t('backuptargets.reduce_locked', { n: preview.lockedByObjectLock }) }}</template></p>
        <label class="check"><input v-model="confirmReduction" type="checkbox" :disabled="!preview" /> {{ t('backuptargets.reduce_confirm') }}</label>
        <button v-if="!preview" type="button" class="linkbtn" @click="showPreview">{{ t('backuptargets.reduce_show') }}</button>
      </div>
    </fieldset>

    <fieldset class="grp">
      <legend>{{ t('backuptargets.targets') }}</legend>
      <p class="small muted">{{ t('backuptargets.targets_hint') }}</p>
      <ul class="tlist" role="list">
        <li v-for="x in targets" :key="x.id">
          <label class="check"><input type="checkbox" :checked="form.targetIds.includes(x.id)" @change="toggle(x.id)" /> <strong>{{ x.name }}</strong> <Badge>{{ t(`backuptargets.type_${x.type}`) }}</Badge> <Badge v-if="x.immutable" tone="ok">{{ t('backuptargets.immutable') }}</Badge></label>
        </li>
        <li v-if="!targets.length" class="muted small">{{ t('backuptargets.no_targets_available') }}</li>
      </ul>
      <p v-if="errors.targets" class="err small" role="alert">{{ errors.targets }}</p>
      <p class="rule" :class="rule321 ? 'ok' : 'warn'" role="status">
        <component :is="rule321 ? ShieldCheck : ShieldAlert" :size="16" aria-hidden="true" />
        {{ rule321 ? t('backuptargets.rule_ok') : t('backuptargets.rule_missing') }}
        <span class="small muted">{{ t('backuptargets.rule_numbers', { copies: rule.copies, locations: rule.locations, offsite: rule.offsite }) }}</span>
      </p>
    </fieldset>

    <fieldset class="grp">
      <legend>{{ t('backuptargets.content') }}</legend>
      <Switch v-model="form.includeDatabases" :label="t('backuptargets.include_databases')" :hint="t('backuptargets.include_databases_hint')" :help="t('backuptargets.include_databases_help')" />
      <Switch v-model="form.includeMail" :label="t('backuptargets.include_mail')" :hint="t('backuptargets.include_mail_hint')" :help="t('backuptargets.include_mail_help')" />
    </fieldset>

    <fieldset class="grp">
      <legend>{{ t('backuptargets.restore_test') }}</legend>
      <Switch v-model="form.restoreEnabled" :label="t('backuptargets.restore_test_on')" :hint="t('backuptargets.restore_test_hint')" :help="t('backuptargets.restore_test_help')" />
      <div v-if="form.restoreEnabled" class="row3">
        <SelectField v-model="form.restoreFrequency" :label="t('backuptargets.restore_frequency')" :options="['monthly', 'weekly'].map((f) => ({ value: f, label: t(`backuptargets.rtfreq_${f}`) }))" :hint="t('backuptargets.restore_frequency_hint')" :help="t('backuptargets.restore_frequency_help')" :example="t('backuptargets.rtfreq_monthly')" />
        <SelectField v-model="form.restoreSample" :label="t('backuptargets.restore_sample')" :options="['random', 'latest'].map((f) => ({ value: f, label: t(`backuptargets.sample_${f}`) }))" :hint="t('backuptargets.restore_sample_hint')" :help="t('backuptargets.restore_sample_help')" :example="t('backuptargets.sample_random')" />
      </div>
    </fieldset>
    <Switch v-if="edit" v-model="form.enabled" :label="t('backuptargets.policy_enabled')" :hint="t('backuptargets.policy_enabled_hint')" :help="t('backuptargets.policy_enabled_help')" />
  </FormDialog>
</template>

<style scoped>
.grp { border: 1px solid var(--border); border-radius: var(--radius); padding: var(--sp-3); display: grid; gap: var(--sp-3); margin: 0; }
.grp legend { font-weight: 600; padding: 0 var(--sp-2); }
.row3 { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(10rem, 1fr)); }
.row5 { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(8rem, 1fr)); }
.tlist { list-style: none; margin: 0; padding: 0; display: grid; gap: var(--sp-2); }
.check { display: flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
.rule { display: flex; gap: var(--sp-2); align-items: center; margin: 0; flex-wrap: wrap; }
.rule.ok { color: var(--ok); }
.rule.warn { color: var(--warn); }
.box { display: grid; gap: var(--sp-2); padding: var(--sp-3); border-radius: var(--radius); border: 1px solid var(--warn); background: color-mix(in srgb, var(--warn) 9%, var(--surface)); }
.box p { margin: 0; display: flex; gap: var(--sp-2); align-items: center; }
.linkbtn { background: none; border: 0; color: var(--accent); text-decoration: underline; cursor: pointer; justify-self: start; padding: 0; }
</style>
