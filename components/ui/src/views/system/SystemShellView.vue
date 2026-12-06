<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import PageHeader from '@/components/domain/PageHeader.vue'
import OperatorCellOpen from './OperatorCellOpen.vue'

/**
 * Einstellungen › Kunden-Terminal: picks customer, subscription, project and environment and opens the terminal of that environment
 * (capability `terminal.use`; as root only with `content.access` and a reason, visible to the customer). The former root shell on the
 * host ("system terminal", ADR-0027) was removed on 2026-12-06.
 */
const { t } = useI18n()
</script>

<template>
  <PageHeader :title="t('sysshell.title')" :subtitle="t('sysshell.subtitle')" />
  <OperatorCellOpen />
</template>
