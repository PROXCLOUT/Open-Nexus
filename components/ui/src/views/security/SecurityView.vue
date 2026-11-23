<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import PageHeader from '@/components/domain/PageHeader.vue'

const { t } = useI18n()
</script>

<template>
  <PageHeader :title="t('nav.security')" />
</template>
