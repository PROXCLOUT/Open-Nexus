<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { CheckCircle2, AlertTriangle, XCircle, Loader2, PauseCircle, Trash2, ShieldAlert, FlaskConical, Eye, Rocket } from 'lucide-vue-next'
import Badge, { type Tone } from '@/components/ui/Badge.vue'

/** Status of projects, environments and extensions and the environment kind: icon + text + tone, never colour alone. */
const props = defineProps<{ family: 'project' | 'environment' | 'extension' | 'kind'; value: string }>()
const { t, te } = useI18n()

const TONES: Record<string, Tone> = {
  active: 'ok', provisioning: 'info', installing: 'info', suspended: 'warn', stopped: 'neutral', quarantined: 'danger', pending_deletion: 'warn', deleting: 'warn',
  error: 'danger', failed: 'danger', disabled: 'neutral', removed: 'neutral', revoked: 'danger', production: 'ok', staging: 'info', preview: 'neutral',
}
const ICONS: Record<string, unknown> = {
  active: CheckCircle2, provisioning: Loader2, installing: Loader2, suspended: PauseCircle, stopped: PauseCircle, quarantined: ShieldAlert, pending_deletion: Trash2, deleting: Trash2,
  error: XCircle, failed: XCircle, disabled: PauseCircle, removed: Trash2, revoked: ShieldAlert, production: Rocket, staging: FlaskConical, preview: Eye,
}
const tone = computed(() => TONES[props.value] ?? 'neutral')
const icon = computed(() => (ICONS[props.value] ?? AlertTriangle) as typeof CheckCircle2)
const text = computed(() => {
  const key = props.family === 'kind' ? `environment.kind.${props.value}` : `${props.family}.status.${props.value}`
  return te(key) ? t(key) : props.value
})
</script>

<template>
  <Badge :tone="tone" :icon="icon">{{ text }}</Badge>
</template>
