<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/domain/PageHeader.vue'
import ServiceTable from './ServiceTable.vue'

const { t } = useI18n()
const { simple } = useAuth()
</script>

<template>
  <PageHeader :title="t('services.title')" :subtitle="simple ? t('services.subtitle.simple') : t('services.subtitle')" />
  <ServiceTable />
</template>
