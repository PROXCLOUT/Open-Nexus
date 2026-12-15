<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, AlertTriangle, XCircle, CircleDashed, Loader2, PauseCircle } from 'lucide-vue-next'
import Badge, { type Tone } from './Badge.vue'

/** One status vocabulary for the whole panel. `kind` selects the i18n family: `status.<kind>.<value>`. */
const props = defineProps<{ kind: string; value: string }>()
const { t, te } = useI18n()

const TONES: Record<string, Tone> = {
  active: 'ok', online: 'ok', healthy: 'ok', ready: 'ok', succeeded: 'ok', verified: 'ok', passed: 'ok', running: 'ok', ok: 'ok', resolved: 'ok', approved: 'ok', present: 'ok', stable: 'ok', processed: 'ok', received: 'info', duplicate: 'neutral', disabled: 'neutral',
  provisioning: 'info', starting: 'info', absent: 'neutral', configuring: 'info', disconnecting: 'warn', deploying: 'info', verifying: 'info', joining: 'info', queued: 'info', creating: 'info', in_progress: 'info', draining: 'info', pending: 'info', deleting: 'warn',
  waiting_approval: 'warn', pending_approval: 'warn', degraded: 'warn', open: 'warn', suspended: 'warn', stopped: 'neutral', sleeping: 'neutral', unknown: 'neutral', skipped: 'neutral', cancelled: 'neutral', expired: 'neutral', revoked: 'neutral', rolled_back: 'warn', used: 'neutral',
  error: 'danger', failed: 'danger', down: 'danger', offline: 'danger', unhealthy: 'danger', rejected: 'danger', unreachable: 'danger', auth_failed: 'danger',
}
const ICONS = { ok: CheckCircle2, warn: AlertTriangle, danger: XCircle, info: Loader2, neutral: CircleDashed } as const

const tone = computed<Tone>(() => TONES[props.value] ?? 'neutral')
const icon = computed(() => (props.value === 'suspended' || props.value === 'stopped' ? PauseCircle : ICONS[tone.value]))
const text = computed(() => {
  const key = `status.${props.kind}.${props.value}`
  return te(key) ? t(key) : te(`status.common.${props.value}`) ? t(`status.common.${props.value}`) : props.value
})
</script>

<template>
  <Badge :tone="tone" :icon="icon">{{ text }}</Badge>
</template>
