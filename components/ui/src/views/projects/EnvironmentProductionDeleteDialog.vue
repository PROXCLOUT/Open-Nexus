<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import type { S } from '@/api/types'

/** Deleting the production environment: choose the environment that becomes the new production first; the plan follows. */
const props = defineProps<{ env: S['Environment']; candidates: S['Environment'][] }>()
const emit = defineEmits<{ close: []; submit: [successorId: string] }>()
const { t } = useI18n()
const successor = ref(props.candidates.length === 1 ? props.candidates[0]!.id : '')
const options = computed(() => props.candidates.map((e) => ({ value: e.id, label: `${e.name} (${t(`environment.kind_text.${e.kind}.simple`)})` })))
</script>

<template>
  <FormDialog :title="t('envset.delete_production_title', { name: env.name })" :submit-label="t('envset.reset_submit')" :disabled="!successor" @close="emit('close')" @submit="emit('submit', successor)">
    <p class="muted">{{ t('envset.production_delete_explain') }}</p>
    <SelectField v-model="successor" required :label="t('envset.successor_label')" :hint="t('envset.successor_hint')" :help="t('envset.successor_help')" :example="t('envset.successor_example')" :options="options" :empty="t('envset.successor_empty')" />
  </FormDialog>
</template>
