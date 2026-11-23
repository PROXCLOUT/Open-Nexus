<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, AlertTriangle, OctagonAlert, CircleHelp, ShieldOff } from 'lucide-vue-next'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import type { CheckState } from '@/views/security/util'

/** Status of a security check: always icon and text, never color alone. `unknown` reads "nicht geprüft" (never a green tick without evidence). */
const props = defineProps<{ state: CheckState }>()
const { t } = useI18n()
const MAP: Record<CheckState, { tone: Tone; icon: typeof CheckCircle2 }> = {
  ok: { tone: 'ok', icon: CheckCircle2 }, warning: { tone: 'warn', icon: AlertTriangle }, critical: { tone: 'danger', icon: OctagonAlert },
  unknown: { tone: 'neutral', icon: CircleHelp }, exception: { tone: 'info', icon: ShieldOff },
}
const m = computed(() => MAP[props.state])
</script>

<template>
  <Badge :tone="m.tone" :icon="m.icon">{{ t(`status.check.${state}`) }}</Badge>
</template>
