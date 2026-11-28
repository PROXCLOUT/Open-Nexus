<script setup lang="ts">
import { ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FormDialog from '@/components/ui/FormDialog.vue'
import Switch from '@/components/ui/Switch.vue'
import type { S } from '@/api/types'

/** Options of "Umgebung zurücksetzen" (both off by default); the plan and the confirmation come after. */
defineProps<{ env: S['Environment'] }>()
const emit = defineEmits<{ close: []; submit: [options: { deleteVariables: boolean; wipeFiles: boolean }] }>()
const { t } = useI18n()
const deleteVariables = ref(false)
const wipeFiles = ref(false)
</script>

<template>
  <FormDialog :title="t('envset.reset_title', { name: env.name })" :submit-label="t('envset.reset_submit')" @close="emit('close')" @submit="emit('submit', { deleteVariables, wipeFiles })">
    <p class="muted">{{ t('envset.reset_hint') }}</p>
    <Switch v-model="deleteVariables" :label="t('envset.reset_vars_label')" :hint="t('envset.reset_vars_hint')" :help="t('envset.reset_vars_help')" :example="t('envset.reset_vars_example')" data-test="reset-vars" />
    <Switch v-model="wipeFiles" :label="t('envset.reset_files_label')" :hint="t('envset.reset_files_hint')" :help="t('envset.reset_files_help')" :example="t('envset.reset_files_example')" data-test="reset-files" />
  </FormDialog>
</template>
