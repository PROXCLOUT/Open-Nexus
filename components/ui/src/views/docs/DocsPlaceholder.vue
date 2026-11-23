<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { BookOpen } from 'lucide-vue-next'
import PageHeader from '@/components/domain/PageHeader.vue'
import EmptyState from '@/components/ui/EmptyState.vue'

/** Placeholder: the documentation page replaces this component (route `/docs`). */
const { t } = useI18n()
</script>

<template>
  <PageHeader :title="t('nav.docs')" />
  <EmptyState :icon="BookOpen" :title="t('docs.placeholder.title')" :text="t('docs.placeholder.text')" />
</template>
