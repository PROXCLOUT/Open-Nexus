<script setup lang="ts">
import { computed, reactive } from 'vue'
import { useI18n } from 'vue-i18n'
import { Copy, ListChecks, KeyRound, HeartPulse } from 'lucide-vue-next'
import { api } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'
import SelectField from '@/components/ui/SelectField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks from '@/components/ui/HowItWorks.vue'

/** New staging clone or preview environment: collects the data, then the plan (with "secrets are not copied") is confirmed. */
const props = defineProps<{ projectId: string; onDone?: (environmentId: string) => void }>()
const emit = defineEmits<{ close: []; created: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const form = reactive({ kind: 'staging' as 'staging' | 'preview', name: '', branch: '' })
const valid = computed(() => form.name.trim().length >= 2 && (form.kind === 'staging' || form.branch.trim().length > 0))
const steps = computed(() => [
  { id: 'clone', label: t('environment.flow.clone'), icon: Copy },
  { id: 'secrets', label: t('environment.flow.secrets'), icon: KeyRound },
  { id: 'check', label: t('environment.flow.check'), icon: HeartPulse },
  { id: 'ready', label: t('environment.flow.ready'), icon: ListChecks },
])

function submit() {
  if (!valid.value) return
  const body = { kind: form.kind, name: form.name.trim(), ...(form.kind === 'preview' ? { branch: form.branch.trim() } : {}) }
  confirmPlan({
    title: t('environment.create_title'),
    request: (confirm) => api.POST('/projects/{projectId}/environments', { params: { path: { projectId: props.projectId } }, body: { confirm, ...body } }),
    onDone: (job) => { push(t('environment.created')); props.onDone?.(job.resource?.id ?? ''); emit('created') },
  })
  emit('close')
}
</script>

<template>
  <FormDialog :title="t('environment.create_title')" :submit-label="t('environment.review_plan')" :disabled="!valid" size="l" @close="emit('close')" @submit="submit">
    <StepIntro :what="t('environment.create_what')" :next="t('environment.create_next')" />
    <HowItWorks :steps="steps" :label="t('environment.flow.label')" />
    <SelectField
      v-model="form.kind" :label="t('environment.kind_label')" :hint="t('environment.kind_hint')" :help="t('environment.kind_help')" :example="t('environment.kind_example')"
      :options="[{ value: 'staging', label: t('environment.kind.staging') }, { value: 'preview', label: t('environment.kind.preview') }]"
    />
    <TextField v-model="form.name" :label="t('environment.name')" required :hint="t('environment.name_hint')" :help="t('environment.name_help')" :example="t('environment.name_example')" />
    <TextField
      v-if="form.kind === 'preview'" v-model="form.branch" mono :label="t('environment.branch')" required :hint="t('environment.branch_hint')" :help="t('environment.branch_help')"
      :example="t('environment.branch_example')"
    />
  </FormDialog>
</template>
