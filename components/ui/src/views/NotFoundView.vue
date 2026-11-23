<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import EmptyState from '@/components/EmptyState.vue'
import Button from '@/components/Button.vue'

const { t } = useI18n()
</script>

<template>
  <main class="page">
    <EmptyState :title="t('common.not_found')" :hint="t('common.not_found_hint')">
      <Button variant="primary" to="/">{{ t('common.home') }}</Button>
    </EmptyState>
  </main>
</template>

<style scoped>
.page { max-width: 36rem; margin: 3rem auto; padding: 0 1rem; }
</style>
