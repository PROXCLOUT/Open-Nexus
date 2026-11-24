<script setup lang="ts">
import { useI18n } from 'vue-i18n'
import { TrendingUp, AlertTriangle, CheckCircle2, Hourglass, PauseCircle, GitCompareArrows } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { formatDate } from '@/utils/format'
import { formatMoney } from '@/utils/money'
import LoadState from '@/components/domain/LoadState.vue'
import StatTile from '@/components/ui/StatTile.vue'
import Card from '@/components/ui/Card.vue'
import ConnectionBadge from './ConnectionBadge.vue'

/** Operator overview: MRR (approximation from provider data), subscriptions per billing status, open mismatches. */
const { t } = useI18n()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/billing/overview')))
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <div v-if="data" class="stack">
      <Card :title="t('billing.connection.title')"><ConnectionBadge :connection="data.connection" /></Card>
      <div class="tiles">
        <StatTile :label="t('billing.overview.mrr')" :value="formatMoney(data.mrr.amount, data.currency)" :note="t('billing.overview.mrr_note', { date: formatDate(data.mrr.asOf) })" :icon="TrendingUp" />
        <StatTile :label="t('billing.status.active')" :value="data.counts.active ?? 0" :icon="CheckCircle2" tone="ok" />
        <StatTile :label="t('billing.status.trial')" :value="data.counts.trial ?? 0" :icon="Hourglass" />
        <StatTile :label="t('billing.status.past_due')" :value="data.counts.pastDue ?? 0" :icon="AlertTriangle" :tone="data.counts.pastDue ? 'warn' : undefined" to="/billing?tab=customers&late=1" />
        <StatTile :label="t('billing.status.unpaid')" :value="data.counts.unpaid ?? 0" :icon="AlertTriangle" :tone="data.counts.unpaid ? 'danger' : undefined" />
        <StatTile :label="t('billing.overview.grace_ending')" :value="data.counts.graceEnding ?? 0" :icon="Hourglass" :tone="data.counts.graceEnding ? 'warn' : undefined" />
        <StatTile :label="t('billing.overview.suspended')" :value="data.counts.suspendedForNonpayment ?? 0" :icon="PauseCircle" :note="t('billing.overview.suspended_note')" />
        <StatTile :label="t('billing.overview.mismatches')" :value="data.openMismatches" :icon="GitCompareArrows" :tone="data.openMismatches ? 'warn' : undefined" to="/security?tab=findings" />
      </div>
    </div>
  </LoadState>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); }
.tiles { display: grid; gap: var(--sp-3); grid-template-columns: repeat(auto-fit, minmax(11rem, 1fr)); }
</style>
