<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { DatabaseBackup, Rocket, HeartPulse, CheckCheck } from 'lucide-vue-next'
import { api } from '@/composables/useApi'
import { useDialogs } from '@/composables/useDialogs'
import { useToasts } from '@/composables/useToasts'
import Dialog from '@/components/ui/Dialog.vue'
import Button from '@/components/ui/Button.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import HowItWorks from '@/components/ui/HowItWorks.vue'

/** Promote a staging state to production: explains the path first (backup, deploy, health check), then shows the plan. */
const props = defineProps<{ environmentId: string; name: string }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const { confirmPlan } = useDialogs()
const { push } = useToasts()

const steps = computed(() => [
  { id: 'backup', label: t('environment.promote_flow.backup'), icon: DatabaseBackup },
  { id: 'deploy', label: t('environment.promote_flow.deploy'), icon: Rocket },
  { id: 'check', label: t('environment.promote_flow.check'), icon: HeartPulse },
  { id: 'switch', label: t('environment.promote_flow.switch'), icon: CheckCheck },
])

function plan() {
  confirmPlan({
    title: t('environment.promote_title', { name: props.name }),
    request: (confirm) => api.POST('/environments/{environmentId}/promote', { params: { path: { environmentId: props.environmentId } }, body: { confirm } }),
    onDone: () => { push(t('environment.promoted')); emit('done') },
  })
  emit('close')
}
</script>

<template>
  <Dialog :title="t('environment.promote_title', { name })" size="l" @close="emit('close')">
    <StepIntro :what="t('environment.promote_what')" :next="t('environment.promote_next')" />
    <HowItWorks :steps="steps" :label="t('environment.promote_flow.label')" />
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button variant="primary" @click="plan">{{ t('environment.review_plan') }}</Button>
    </template>
  </Dialog>
</template>
