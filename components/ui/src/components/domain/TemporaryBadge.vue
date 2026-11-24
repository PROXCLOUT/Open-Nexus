<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Hourglass } from 'lucide-vue-next'
import { remaining } from '@/utils/temporary'
import Badge from '@/components/ui/Badge.vue'

/** "Temporär" with the countdown to `expiresAt` ("noch 6 Tage"); without an end only the label. */
const props = defineProps<{ expiresAt?: string | null; now?: Date }>()
const { t } = useI18n()
const left = computed(() => (props.expiresAt ? remaining(props.expiresAt, props.now) : null))
const tone = computed(() => (left.value && (left.value.unit === 'expired' || left.value.unit === 'minutes' || (left.value.unit === 'hours' && left.value.n < 24)) ? 'warn' : 'info'))
</script>

<template>
  <span class="row">
    <Badge :tone="tone" :icon="Hourglass">{{ t('temporary.badge') }}</Badge>
    <span v-if="left" class="small muted">{{ t(`temporary.left.${left.unit}`, { n: left.n }) }}</span>
    <span v-else class="small muted">{{ t('temporary.no_expiry') }}</span>
  </span>
</template>
