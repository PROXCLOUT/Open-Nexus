<script setup lang="ts">
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { useAuth } from '@/composables/useAuth'
import PageHeader from '@/components/domain/PageHeader.vue'
import SubscriptionTable from './SubscriptionTable.vue'

const { t } = useI18n()
const route = useRoute()
const { simple } = useAuth()
</script>

<template>
  <PageHeader :title="t('subscriptions.title')" :subtitle="simple ? t('subscriptions.subtitle.simple') : t('subscriptions.subtitle')" />
  <SubscriptionTable :open-create="route.query.new === '1'" />
</template>
