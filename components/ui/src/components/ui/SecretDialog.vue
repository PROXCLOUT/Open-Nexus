<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { KeyRound } from 'lucide-vue-next'
import Dialog from './Dialog.vue'
import Button from './Button.vue'
import CopyField from './CopyField.vue'

/** One-time secret (new password, API key, webhook secret): shown once, cannot be dismissed by accident. */
defineProps<{ title: string; secrets: Record<string, string>; text?: string }>()
const emit = defineEmits<{ close: [] }>()
const { t } = useI18n()
</script>

<template>
  <Dialog :title="title" :dismissible="false" @close="emit('close')">
    <p class="note"><KeyRound :size="18" aria-hidden="true" /> {{ text ?? t('secret.once') }}</p>
    <CopyField v-for="(value, key) in secrets" :key="key" :label="String(key)" :value="value" />
    <template #footer>
      <Button variant="primary" @click="emit('close')">{{ t('secret.saved') }}</Button>
    </template>
  </Dialog>
</template>

<style scoped>
.note { display: flex; gap: var(--sp-2); align-items: flex-start; margin: 0; }
</style>
