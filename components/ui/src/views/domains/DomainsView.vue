<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/domain/PageHeader.vue'
import DomainTable from './DomainTable.vue'

const { t } = useI18n()
const { simple } = useAuth()
</script>

<template>
  <PageHeader :title="t('domains.title')" :subtitle="simple ? t('domains.subtitle.simple') : t('domains.subtitle')" />
  <DomainTable />
</template>
