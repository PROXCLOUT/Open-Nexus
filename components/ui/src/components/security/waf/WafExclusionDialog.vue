<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Info } from 'lucide-vue-next'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import { useWafDomains } from './useWafDomains'
import { MIN_REASON, emptyExclusion, exclusionInput, exclusionProblems, maxDate, type ExclusionForm } from './wafUtils'

/**
 * "Ausnahme anlegen" / "Aus Ereignis ausnehmen": typed exclusion (rule id, range or tag, optional path/parameter), mandatory reason (min. 20 characters)
 * and an expiry date within the maximum duration. For false positives only; the server builds the SecLang, nobody types it.
 */
const props = defineProps<{ domainId?: string; prefill?: ExclusionForm }>()
const emit = defineEmits<{ close: []; saved: [] }>()
const { t } = useI18n()
const { can } = useAuth()
const { push } = useToasts()
const { options: domainOptions } = useWafDomains()

const maxDays = ref(90)
const form = ref<ExclusionForm>(props.prefill ? { ...props.prefill } : emptyExclusion(90, props.domainId))
const fixedDomain = computed(() => props.domainId ?? props.prefill?.domainId ?? '')
const busy = ref(false)
const error = ref('')
const tried = ref(false)

onMounted(async () => {
  if (!can('waf.system.read')) return
  try {
    maxDays.value = (await unwrap(api.GET('/system/waf'))).exclusionMaxDays
    if (!props.prefill?.expires) form.value.expires = emptyExclusion(maxDays.value).expires
    else if (form.value.expires > maxDate(maxDays.value)) form.value.expires = maxDate(maxDays.value)
  } catch { /* the server validates the maximum anyway */ }
})

const problems = computed(() => exclusionProblems(form.value, maxDays.value, !fixedDomain.value))
const err = (k: string) => (tried.value && problems.value[k] ? t(`secwaf.ex.err.${problems.value[k]}`, { min: MIN_REASON, days: maxDays.value }) : undefined)
const kindOptions = computed(() => (['rule', 'range', 'tag'] as const).map((k) => ({ value: k, label: t(`secwaf.ex.kind.${k}`) })))
const variableOptions = computed(() => (['ARGS', 'REQUEST_COOKIES', 'REQUEST_HEADERS'] as const).map((v) => ({ value: v, label: t(`secwaf.ex.var.${v}`) })))
const reasonHint = computed(() => t('secwaf.ex.reason_counter', { count: form.value.reason.trim().length, min: MIN_REASON }))

async function submit() {
  tried.value = true
  if (Object.keys(problems.value).length) return
  busy.value = true
  error.value = ''
  try {
    const domainId = fixedDomain.value || form.value.domainId
    await unwrap(api.POST('/sites/{domainId}/waf/exclusions', { params: { path: { domainId } }, body: exclusionInput(form.value) }))
    push(t('secwaf.ex.created'))
    emit('saved')
    emit('close')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="form.fromEventId ? t('secwaf.ex.title_event') : t('secwaf.ex.title')" size="l" novalidate :submit-label="t('secwaf.ex.submit')" :busy="busy" :error="error" @close="emit('close')" @submit="submit">
    <p class="intro"><Info :size="16" aria-hidden="true" /> {{ t('secwaf.ex.intro') }}</p>
    <SelectField v-if="!fixedDomain" v-model="form.domainId" :label="t('secwaf.ex.site')" :hint="t('secwaf.ex.site_hint')" :options="domainOptions" :empty="t('common.choose')" :error="err('domainId')" required />
    <SelectField v-model="form.kind" :label="t('secwaf.ex.kind')" :hint="t('secwaf.ex.kind_hint')" :help="t('secwaf.ex.kind_help')" :options="kindOptions" />
    <TextField v-if="form.kind === 'rule'" v-model="form.ruleId" mono :label="t('secwaf.ex.rule')" :hint="t('secwaf.ex.rule_hint')" :help="t('secwaf.ex.rule_help')" :example="t('secwaf.ex.rule_example')" :error="err('ruleId')" required />
    <div v-else-if="form.kind === 'range'" class="two">
      <TextField v-model="form.from" mono :label="t('secwaf.ex.from')" :hint="t('secwaf.ex.range_hint')" :example="t('secwaf.ex.from_example')" :error="err('from')" required />
      <TextField v-model="form.to" mono :label="t('secwaf.ex.to')" :example="t('secwaf.ex.to_example')" required />
    </div>
    <TextField v-else v-model="form.tag" mono :label="t('secwaf.ex.tag')" :hint="t('secwaf.ex.tag_hint')" :help="t('secwaf.ex.tag_help')" :example="t('secwaf.ex.tag_example')" :error="err('tag')" required />
    <TextField v-model="form.pathPrefix" mono :label="t('secwaf.ex.path')" :hint="t('secwaf.ex.path_hint')" :help="t('secwaf.ex.path_help')" :example="t('secwaf.ex.path_example')" :error="err('pathPrefix')" />
    <div class="two">
      <SelectField v-model="form.variable" :label="t('secwaf.ex.variable')" :hint="t('secwaf.ex.variable_hint')" :example="t('secwaf.ex.variable_example')" :options="variableOptions" :empty="t('secwaf.ex.var.none')" />
      <TextField v-if="form.variable" v-model="form.name" mono :label="t('secwaf.ex.name')" :hint="t('secwaf.ex.name_hint')" :example="t('secwaf.ex.name_example')" :error="err('name')" />
    </div>
    <TextField v-model="form.reason" multiline :rows="3" :label="t('secwaf.ex.reason')" :hint="err('reason') ? undefined : reasonHint" :error="err('reason')" :help="t('secwaf.ex.reason_help')" :example="t('secwaf.ex.reason_example')" required />
    <TextField v-model="form.expires" type="date" :label="t('secwaf.ex.expires')" :hint="t('secwaf.ex.expires_hint', { days: maxDays, to: maxDate(maxDays) })" :help="t('secwaf.ex.expires_help')" :error="err('expires')" required />
  </FormDialog>
</template>

<style scoped>
.intro { display: flex; gap: var(--sp-2); align-items: start; margin: 0; padding: var(--sp-3); background: var(--accent-soft); border-radius: var(--radius); font-size: var(--fs-s); }
.two { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(12rem, 1fr)); }
</style>
