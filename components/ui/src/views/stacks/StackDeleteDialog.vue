<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import FormDialog from '@/components/ui/FormDialog.vue'
import CopyField from '@/components/ui/CopyField.vue'
import TextField from '@/components/ui/TextField.vue'
import { deleteConfirmed, revokeCommand } from './stacks'
import type { ComposeStack } from '@/api/types'

/**
 * First step of deleting a stack: keep or purge the data. Purging asks for the name of the stack; the server shows the plan next.
 * The key at GitHub and the approval on the server are removed by the operator: the dialog says how.
 */
const props = defineProps<{ stack: ComposeStack }>()
const emit = defineEmits<{ close: []; next: [opts: { purgeData: boolean; confirmName: string }] }>()
const { t } = useI18n()
const purge = ref(false)
const typed = ref('')
const ok = computed(() => deleteConfirmed(purge.value, typed.value, props.stack.name))
const nameError = computed(() => (purge.value && typed.value !== '' && !ok.value ? t('stacks.delete.name_mismatch') : ''))

function submit() {
  if (!ok.value) return
  emit('next', { purgeData: purge.value, confirmName: typed.value.trim() })
  emit('close')
}
</script>

<template>
  <FormDialog :title="t('stacks.delete.title', { name: stack.name })" :submit-label="t('stacks.delete.continue')" :disabled="!ok" size="m" @close="emit('close')" @submit="submit">
    <p>{{ t('stacks.delete.intro') }}</p>
    <label class="chk"><input v-model="purge" type="checkbox" data-test="stack-delete-purge" /><span>{{ t('stacks.delete.purge') }}</span></label>
    <p class="small muted">{{ purge ? t('stacks.delete.purge_hint') : t('stacks.delete.keep_hint') }}</p>
    <TextField v-if="purge" v-model="typed" :label="t('stacks.delete.type_name', { name: stack.name })" :error="nameError" autocomplete="off" mono data-test="stack-delete-name" />
    <section class="stack-s" :aria-label="t('stacks.delete.after_title')">
      <p class="small"><strong>{{ t('stacks.delete.after_title') }}</strong></p>
      <p class="small muted">{{ t('stacks.delete.after_github') }}</p>
      <CopyField :label="t('stacks.delete.after_server')" :value="revokeCommand(stack.stackId)" />
    </section>
  </FormDialog>
</template>

<style scoped>
.chk { display: flex; gap: var(--sp-2); align-items: center; min-height: 2.25rem; cursor: pointer; }
.chk input { width: 1.1rem; height: 1.1rem; }
</style>
