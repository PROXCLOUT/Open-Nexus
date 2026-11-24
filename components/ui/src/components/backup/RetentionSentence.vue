<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { Archive } from 'lucide-vue-next'
import type { RetentionUnit } from '@/utils/backupTargets'

/** "Sie behalten: 24 stündliche, 7 tägliche, 4 wöchentliche, 6 monatliche Sicherungen" (singular and plural as separate texts). */
const props = defineProps<{ parts: { unit: RetentionUnit; count: number }[] }>()
const { t } = useI18n()
const text = computed(() =>
  props.parts.map((p) => (p.count === 1 ? t(`backuptargets.keep_${p.unit}_one`) : t(`backuptargets.keep_${p.unit}_other`, { n: p.count }))).join(', '),
)
</script>

<template>
  <p class="sent" role="status">
    <Archive :size="16" aria-hidden="true" />
    <span v-if="parts.length"><strong>{{ t('backuptargets.keep_prefix') }}</strong> {{ text }}</span>
    <span v-else class="warn">{{ t('backuptargets.keep_none') }}</span>
  </p>
</template>

<style scoped>
.sent { display: flex; gap: var(--sp-2); align-items: center; margin: 0; }
.warn { color: var(--warn); }
</style>
