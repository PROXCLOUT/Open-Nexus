<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { RefreshCw } from 'lucide-vue-next'
import Skeleton from '@/components/ui/Skeleton.vue'
import Button from '@/components/ui/Button.vue'

/** Skeleton while loading, translated error with retry, otherwise the content. Keeps the height stable to avoid layout shift. */
defineProps<{ loading: boolean; error?: string; lines?: number; ready?: boolean }>()
const emit = defineEmits<{ retry: [] }>()
const { t } = useI18n()
</script>

<template>
  <div v-if="error" class="errbox" role="alert">
    <span>{{ error }}</span>
    <Button size="s" :icon="RefreshCw" @click="emit('retry')">{{ t('common.retry') }}</Button>
  </div>
  <Skeleton v-else-if="loading && !ready" :lines="lines ?? 4" height="1.2rem" />
  <slot v-else />
</template>

<style scoped>
.errbox { display: flex; justify-content: space-between; align-items: center; gap: var(--sp-3); padding: var(--sp-3) var(--sp-4); color: var(--danger); border: 1px solid var(--danger); border-radius: var(--radius); background: color-mix(in srgb, var(--danger) 8%, var(--surface)); }
</style>
