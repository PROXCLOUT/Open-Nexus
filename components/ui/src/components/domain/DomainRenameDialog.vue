<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { ArrowRight } from 'lucide-vue-next'
import { api } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import { hostnameProblem, isIdn, normalizeHostname, renameBody } from '@/utils/hostname'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import Field from '@/components/ui/Field.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { Domain } from '@/api/types'

/**
 * "Domain ändern": a new hostname for an existing domain (not just its target). Collects the name and how long the old
 * address keeps redirecting, then shows the plan (steps and impact); only the confirmation starts the job.
 * While the API still answers 501, the plan dialog shows the shared "Bald verfügbar" text.
 */
const props = defineProps<{ domain: Domain; simple?: boolean }>()
const emit = defineEmits<{ close: []; renamed: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const hostname = ref('')
const days = ref(30)
const touched = ref(false)

const normalized = computed(() => normalizeHostname(hostname.value))
const problem = computed(() => hostnameProblem(normalized.value, props.domain.hostname))
const error = computed(() => (touched.value && problem.value ? t(`domains.rename.err.${problem.value}`) : ''))
const idnNote = computed(() => (hostname.value.trim() && isIdn(hostname.value) && !problem.value ? t('domains.rename.idn_converted', { ascii: normalized.value }) : ''))
const daysText = computed(() => (days.value === 0 ? t('domains.rename.days_zero') : t('domains.rename.days_value', { n: days.value })))

function submit() {
  touched.value = true
  if (problem.value) return
  const host = normalized.value
  const redirectDays = days.value
  confirmPlan({
    title: t('domains.rename.plan_title', { from: props.domain.hostname, to: host }),
    request: (confirm) => api.POST('/domains/{domainId}/rename', { params: { path: { domainId: props.domain.id } }, body: renameBody(host, redirectDays, confirm) }),
    onDone: () => { push(t('domains.rename.done', { hostname: host })); emit('renamed') },
  })
  emit('close')
}
</script>

<template>
  <FormDialog novalidate :title="t('domains.rename.title')" :submit-label="t('domains.rename.review')" :disabled="!hostname.trim()" @close="emit('close')" @submit="submit">
    <StepIntro :what="simple ? t('domains.rename.what.simple') : t('domains.rename.what')" :next="simple ? t('domains.rename.next.simple') : t('domains.rename.next')" />
    <p class="change" aria-live="polite">
      <code>{{ domain.hostname }}</code> <ArrowRight :size="16" aria-hidden="true" /> <code>{{ normalized || '…' }}</code>
    </p>
    <TextField
      v-model="hostname" required :label="t('domains.rename.new_name')" :error="error" :placeholder="domain.hostname" autocomplete="off" @blur="touched = true"
      :hint="idnNote || (simple ? t('domains.rename.new_name_hint.simple') : t('domains.rename.new_name_hint'))" :help="t('domains.rename.new_name_help')" :example="t('domains.rename.new_name_example')"
    />
    <Field
      v-slot="{ id, describedby }" :label="t('domains.rename.redirect')" :hint="daysText" :help="t('domains.rename.redirect_help')" :example="t('domains.rename.redirect_example')"
    >
      <input :id="id" v-model.number="days" class="slider" type="range" min="0" max="365" step="1" :aria-describedby="describedby" :aria-valuetext="daysText" />
      <div class="scale" aria-hidden="true"><span>0</span><span>90</span><span>180</span><span>270</span><span>365</span></div>
    </Field>
    <p class="note muted">{{ days === 0 ? t('domains.rename.redirect_none') : t('domains.rename.redirect_some', { n: days }) }}</p>
  </FormDialog>
</template>

<style scoped>
.change { display: flex; flex-wrap: wrap; gap: var(--sp-2); align-items: center; margin: 0; }
.slider { width: 100%; accent-color: var(--accent-fill); min-height: var(--touch); }
.scale { display: flex; justify-content: space-between; font-size: var(--fs-xs); color: var(--text-3); font-variant-numeric: tabular-nums; }
.note { margin: 0; font-size: var(--fs-s); }
</style>
