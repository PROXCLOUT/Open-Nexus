<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import PageHeader from '@/components/domain/PageHeader.vue'
import FilesHierarchy from './FilesHierarchy.vue'

/** /files: the file browser from the top of the structure (Abonnement > Projekt > Umgebung > Service). */
const { t } = useI18n()
</script>

<template>
  <PageHeader :title="t('files.hier.title')" :subtitle="t('files.hier.subtitle')" />
  <FilesHierarchy />
</template>
