<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import FormDialog from '@/components/ui/FormDialog.vue'
import TextField from '@/components/ui/TextField.vue'

/** Quarantine of a project: asks for the reason, then hands over to the plan dialog (nothing runs before the confirmation there). */
const props = defineProps<{ projectId: string; label: string; demo?: boolean }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const toasts = useToasts()
const reason = ref('')
const error = ref('')

function submit() {
  const r = reason.value.trim()
  if (r.length < 5) { error.value = t('cc.act.quarantine.invalid'); return }
  if (props.demo) { toasts.push(t('cc.act.demo_noop'), 'info'); emit('close'); return }
  emit('close')
  confirmPlan({
    title: t('cc.act.quarantine.title', { project: props.label }),
    request: (confirm) => api.POST('/projects/{projectId}/quarantine', { params: { path: { projectId: props.projectId } }, body: { confirm, reason: r } as never }),
  })
}
</script>

<template>
  <FormDialog :title="t('cc.act.quarantine.title', { project: label })" :submit-label="t('cc.act.quarantine.submit')" :error="error" @close="emit('close')" @submit="submit">
    <p class="hint">{{ t('cc.act.quarantine.hint') }}</p>
    <TextField v-model="reason" :label="t('cc.act.reason')" multiline :rows="3" required />
  </FormDialog>
</template>

<style scoped>.hint { margin: 0 0 var(--sp-3); color: var(--text-2); font-size: var(--fs-s); }</style>
