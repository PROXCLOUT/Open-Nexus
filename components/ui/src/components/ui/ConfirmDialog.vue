<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { errorMessage } from '@/composables/useApi'
import Dialog from './Dialog.vue'
import Button from './Button.vue'

/** Plain confirmation for actions that have no server-side plan (e.g. removing a member). Plan-capable actions use PlanConfirm. */
const props = defineProps<{ title: string; text: string; confirmLabel: string; danger?: boolean; action: () => Promise<unknown> }>()
const emit = defineEmits<{ close: []; done: [] }>()
const { t } = useI18n()
const busy = ref(false)
const error = ref('')

async function run() {
  busy.value = true
  error.value = ''
  try {
    await props.action()
    emit('done')
    emit('close')
  } catch (e) {
    error.value = errorMessage(e)
  } finally {
    busy.value = false
  }
}
</script>

<template>
  <Dialog :title="title" size="s" @close="emit('close')">
    <p>{{ text }}</p>
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <Button :variant="danger ? 'danger' : 'primary'" :busy="busy" @click="run">{{ confirmLabel }}</Button>
    </template>
  </Dialog>
</template>
