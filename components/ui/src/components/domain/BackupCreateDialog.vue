<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { api, errorMessage, unwrap } from '@/composables/useApi'
import FormDialog from '@/components/ui/FormDialog.vue'
import EnvironmentPicker from './EnvironmentPicker.vue'
import type { Job } from '@/api/types'

/** Backups are created per environment (`POST /environments/{environmentId}/backups`): choose project and environment, then start. */
const props = defineProps<{ subscriptionId?: string; projectId?: string; simple?: boolean }>()
const emit = defineEmits<{ close: []; started: [job: Job] }>()
const { t } = useI18n()
const environmentId = ref('')
const busy = ref(false)
const error = ref('')

async function submit() {
  busy.value = true
  error.value = ''
  try {
    const job = (await unwrap(api.POST('/environments/{environmentId}/backups', { params: { path: { environmentId: environmentId.value } }, body: {} }))) as Job
    emit('started', job)
  } catch (e) { error.value = errorMessage(e) } finally { busy.value = false }
}
</script>

<template>
  <FormDialog :title="t('backups.create')" :submit-label="t('backups.create')" :busy="busy" :error="error" :disabled="!environmentId" size="s" @close="emit('close')" @submit="submit">
    <p class="muted">{{ simple ? t('backups.create_intro.simple') : t('backups.create_intro') }}</p>
    <EnvironmentPicker v-model="environmentId" :subscription-id="subscriptionId" :project="projectId" :simple="simple" only-active />
  </FormDialog>
</template>
