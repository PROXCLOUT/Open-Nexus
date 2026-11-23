<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Info, AlertTriangle, OctagonAlert } from 'lucide-vue-next'
import Badge from '@/components/ui/Badge.vue'

/** Severity of a finding or event (icon + text). */
defineProps<{ severity: 'info' | 'warning' | 'critical' }>()
const { t } = useI18n()
const ICON = { info: Info, warning: AlertTriangle, critical: OctagonAlert }
const TONE = { info: 'info', warning: 'warn', critical: 'danger' } as const
</script>

<template>
  <Badge :tone="TONE[severity]" :icon="ICON[severity]">{{ t(`severity.${severity}`) }}</Badge>
</template>
