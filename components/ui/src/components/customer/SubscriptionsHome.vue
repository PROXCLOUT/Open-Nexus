<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { Package, CheckCircle2, TriangleAlert, PauseCircle, Rocket, LifeBuoy } from 'lucide-vue-next'
import { useLoad } from '@/composables/useApi'
import { allSubscriptions } from '@/api/lists'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import Button from '@/components/ui/Button.vue'
import StateCard from './StateCard.vue'
import FriendlyEmpty from './FriendlyEmpty.vue'

/** Customer subscriptions ("Ihre Pakete") as cards in plain sentences. */
const { t } = useI18n()
const { data, loading, error, reload } = useLoad(() => allSubscriptions(true))
const look = (status: string) => ({
  active: { icon: CheckCircle2, tone: 'ok' as const }, suspended: { icon: PauseCircle, tone: 'warn' as const }, provisioning: { icon: Rocket, tone: 'info' as const },
}[status] ?? { icon: TriangleAlert, tone: 'warn' as const })
</script>

<template>
  <PageHeader :title="t('subscriptions.title')" :subtitle="t('subscriptions.subtitle.simple')" />
  <LoadState :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <FriendlyEmpty v-if="!data?.length" :icon="Package" :title="t('cust.empty.title')" :text="t('cust.empty.text')">
      <Button variant="primary" :icon="LifeBuoy" to="/help">{{ t('cust.empty.action') }}</Button>
    </FriendlyEmpty>
    <ul v-else class="plain list">
      <li v-for="s in data" :key="s.id">
        <StateCard :tone="look(s.status).tone" :icon="look(s.status).icon" :title="s.name" :text="t(`cust.sub.s_${s.status}`, { plan: s.planName ?? '' })">
          <Button variant="primary" :to="`/subscriptions/${s.id}`">{{ t('cust.sub.open') }}</Button>
        </StateCard>
      </li>
    </ul>
  </LoadState>
</template>

<style scoped>
.list { display: grid; gap: var(--sp-3); max-width: 62rem; }
</style>
