<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Compass } from 'lucide-vue-next'
import EmptyState from '@/components/ui/EmptyState.vue'
import Button from '@/components/ui/Button.vue'

const { t } = useI18n()
</script>

<template>
  <main class="nf">
    <EmptyState :icon="Compass" :title="t('common.not_found')" :text="t('common.not_found_hint')">
      <Button variant="primary" to="/">{{ t('common.home') }}</Button>
    </EmptyState>
  </main>
</template>

<style scoped>
.nf { max-width: 36rem; margin: 3rem auto; padding: 0 var(--sp-4); }
</style>
