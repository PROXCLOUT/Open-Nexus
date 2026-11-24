<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Hourglass, RefreshCw } from 'lucide-vue-next'
import { soonMessage } from '@/composables/useApi'
import Skeleton from '@/components/ui/Skeleton.vue'
import Button from '@/components/ui/Button.vue'

/**
 * Skeleton while loading, translated error with retry, otherwise the content. Keeps the height stable to avoid layout shift.
 * A 501 answer (turned into the shared text by `errorMessage`) is the calm "Bald verfügbar" state, not an error.
 */
const props = defineProps<{ loading: boolean; error?: string; lines?: number; ready?: boolean }>()
const emit = defineEmits<{ retry: [] }>()
const { t } = useI18n()
const soon = computed(() => !!props.error && props.error === soonMessage())
</script>

<template>
  <div v-if="soon" class="soon" role="status">
    <Hourglass :size="18" aria-hidden="true" />
    <div><strong>{{ t('soon.title') }}</strong><p>{{ t('soon.text') }}</p></div>
  </div>
  <div v-else-if="error" class="errbox" role="alert">
    <span>{{ error }}</span>
    <Button size="s" :icon="RefreshCw" @click="emit('retry')">{{ t('common.retry') }}</Button>
  </div>
  <Skeleton v-else-if="loading && !ready" :lines="lines ?? 4" height="1.2rem" />
  <slot v-else />
</template>

<style scoped>
.soon { display: flex; gap: var(--sp-3); align-items: flex-start; padding: var(--sp-4); color: var(--text-2); border: 1px dashed var(--border-strong); border-radius: var(--radius); }
.soon p { margin: var(--sp-1) 0 0; }
.errbox { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); padding: var(--sp-3) var(--sp-4); color: var(--danger); border: 1px solid var(--danger); border-radius: var(--radius); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); }
</style>
