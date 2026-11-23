<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { HardDrive, CloudUpload } from 'lucide-vue-next'
import Badge from '@/components/ui/Badge.vue'
import type { AiLocation } from '@/api/types'

/** AI model location. Local: stays on this server. External: data goes to the named provider. */
defineProps<{ location: AiLocation; provider?: string; compact?: boolean }>()
const { t } = useI18n()
</script>

<template>
  <Badge v-if="location === 'local'" tone="ok" :icon="HardDrive">{{ compact ? t('ai.location.local_short') : t('ai.location.local') }}</Badge>
  <Badge v-else tone="warn" :icon="CloudUpload">{{ compact ? t('ai.location.external_short') : t('ai.location.external', { provider: provider ?? t('ai.location.external_unknown') }) }}</Badge>
</template>
