<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'

/** WAF exclusion for one site (domain): typed rule id, optional path, mandatory reason (>= 20 characters) and expiry. */
const props = defineProps<{ domainId: string; label: string; demo?: boolean; ruleId?: string }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const toasts = useToasts()

const rule = ref(props.ruleId ?? '')
const path = ref('')
const reason = ref('')
const days = ref('30')
const busy = ref(false)
const error = ref('')
const valid = computed(() => /^\d{3,7}$/.test(rule.value) && reason.value.trim().length >= 20)

async function submit() {
  if (!valid.value) { error.value = t('cc.act.waf.invalid'); return }
  if (props.demo) { toasts.push(t('cc.act.demo_noop'), 'info'); emit('close'); return }
  busy.value = true
  error.value = ''
  try {
    await unwrap(api.POST('/sites/{domainId}/waf/exclusions', {
      params: { path: { domainId: props.domainId } },
      body: { ruleId: Number(rule.value), target: path.value ? { pathPrefix: path.value } : {}, reason: reason.value.trim(), expiresAt: new Date(Date.now() + Number(days.value) * 86_400_000).toISOString() } as never,
    }))
    toasts.push(t('cc.act.waf.done'))
    emit('done')
    emit('close')
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('cc.act.waf.title', { site: label })" :submit-label="t('cc.act.waf.submit')" :busy="busy" :error="error" @close="emit('close')" @submit="submit">
    <p class="hint">{{ t('cc.act.waf.hint') }}</p>
    <TextField v-model="rule" :label="t('cc.act.waf.rule')" mono required autocomplete="off" placeholder="942100" />
    <TextField v-model="path" :label="t('cc.act.waf.path')" mono :placeholder="'/checkout/'" :hint="t('cc.act.waf.path_hint')" />
    <TextField v-model="reason" :label="t('cc.act.reason')" multiline :rows="3" required :hint="t('cc.act.waf.reason_hint')" />
    <SelectField v-model="days" :label="t('cc.act.waf.expiry')" :options="[{ value: '7', label: t('cc.act.days', { n: 7 }) }, { value: '30', label: t('cc.act.days', { n: 30 }) }, { value: '90', label: t('cc.act.days', { n: 90 }) }]" />
  </FormDialog>
</template>

<style scoped>.hint { margin: 0 0 var(--sp-3); color: var(--text-2); font-size: var(--fs-s); }</style>
