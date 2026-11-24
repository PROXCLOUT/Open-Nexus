<script setup lang="ts">
import { useId } from 'vue'
import { useI18n } from 'vue-i18n'
import Dialog from './Dialog.vue'
import Button from './Button.vue'

/** Dialog around a form: Enter submits, errors are announced, the submit button shows progress. */
defineProps<{ title: string; submitLabel?: string; busy?: boolean; error?: string; size?: 's' | 'm' | 'l'; hideSubmit?: boolean; disabled?: boolean; /** Own validation messages instead of the browser's tooltips */ novalidate?: boolean }>()
const emit = defineEmits<{ close: []; submit: [] }>()
const { t } = useI18n()
// unique per dialog: dialogs can be nested ("+ Neu" inside another form)
const formId = `form-${useId()}`
</script>

<template>
  <Dialog :title="title" :size="size" @close="emit('close')">
    <form :id="formId" class="form" :novalidate="novalidate" @submit.prevent="emit('submit')">
      <slot />
      <p v-if="error" class="err" role="alert">{{ error }}</p>
    </form>
    <template #footer>
      <Button variant="ghost" @click="emit('close')">{{ t('common.cancel') }}</Button>
      <slot name="footer-extra" />
      <Button v-if="!hideSubmit" variant="primary" type="submit" :form="formId" :busy="busy" :disabled="disabled">{{ submitLabel ?? t('common.save') }}</Button>
    </template>
  </Dialog>
</template>
