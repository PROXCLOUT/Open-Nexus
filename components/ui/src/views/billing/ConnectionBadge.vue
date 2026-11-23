<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, AlertTriangle, XCircle, CircleDashed } from 'lucide-vue-next'
import { formatDate } from '@/utils/format'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import type { S } from '@/api/types'

/** State of the connection to the payment provider: always text + icon, with the time of the last check (no theatre: evidence + checkedAt). */
const props = defineProps<{ connection: S['BillingConnection'] }>()
const { t } = useI18n()
const TONES: Record<string, Tone> = { ok: 'ok', unconfigured: 'neutral', key_invalid: 'danger', mode_mismatch: 'warn', unreachable: 'danger' }
const ICONS = { ok: CheckCircle2, unconfigured: CircleDashed, key_invalid: XCircle, mode_mismatch: AlertTriangle, unreachable: XCircle } as const
const icon = computed(() => ICONS[props.connection.state])
</script>

<template>
  <span class="conn">
    <Badge :tone="TONES[connection.state]" :icon="icon">{{ t(`billing.connection.${connection.state}`) }}</Badge>
    <span v-if="connection.checkedAt" class="muted small">{{ t('billing.checked_at', { date: formatDate(connection.checkedAt) }) }}</span>
    <span v-if="connection.accountName" class="muted small">{{ connection.accountName }}</span>
  </span>
</template>

<style scoped>
.conn { display: inline-flex; gap: var(--sp-2); align-items: center; flex-wrap: wrap; }
</style>
