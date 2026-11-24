<script setup lang="ts">
import { ref, watch } from 'vue'
import { useRoute } from 'vue-router'
import { useI18n } from 'vue-i18n'
import { Package } from 'lucide-vue-next'
import { useAuth } from '@/composables/useAuth'
import { useLoad } from '@/composables/useApi'
import { allSubscriptions } from '@/api/lists'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import EntityPicker from '@/components/ui/EntityPicker.vue'
import EmptyState from '@/components/ui/EmptyState.vue'
import Button from '@/components/ui/Button.vue'
import BackupsPanel from './BackupsPanel.vue'

const { t } = useI18n()
const route = useRoute()
const { simple } = useAuth()
const { data: subs, loading, error, reload } = useLoad(() => allSubscriptions(true))
const selected = ref(String(route.query.subscription ?? ''))
watch(subs, (list) => { if (list?.length && !list.some((s) => s.id === selected.value)) selected.value = list[0].id })
</script>

<template>
  <PageHeader :title="t('backups.title')" :subtitle="simple ? t('backups.subtitle.simple') : t('backups.subtitle')" />
  <LoadState :loading="loading" :error="error" :ready="!!subs" @retry="reload">
    <EmptyState v-if="!subs?.length" :icon="Package" :title="t('backups.no_subscription')" :text="t('backups.no_subscription_hint')">
      <Button variant="primary" to="/subscriptions">{{ t('nav.subscriptions') }}</Button>
    </EmptyState>
    <div v-else class="stack">
      <EntityPicker v-model="selected" kind="subscription" class="pick" :label="t('backups.subscription')" />
      <BackupsPanel :key="selected" :subscription-id="selected || undefined" />
    </div>
  </LoadState>
</template>

<style scoped>
.pick { max-width: 26rem; }
</style>
