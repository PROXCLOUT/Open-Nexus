<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { useRoute } from 'vue-router'
import { Users, AlertTriangle, ExternalLink } from 'lucide-vue-next'
import { api, unwrap, useLoad } from '@/composables/useApi'
import { formatDate } from '@/utils/format'
import { formatMoney } from '@/utils/money'
import { lateSubscriptions, billingRows } from '@/utils/billingRows'
import LoadState from '@/components/domain/LoadState.vue'
import DataTable from '@/components/ui/DataTable.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import Card from '@/components/ui/Card.vue'
import FriendlyEmpty from '@/components/customer/FriendlyEmpty.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Operator view: payment state per customer and subscription, and the failed payments (open amounts, grace periods). */
const { t } = useI18n()
const route = useRoute()
const { data, loading, error, reload } = useLoad(() => unwrap(api.GET('/billing/overview')))
const onlyLate = ref(route.query.late === '1')
const rows = computed(() => billingRows(data.value?.subscriptions ?? [], onlyLate.value))
const late = computed(() => lateSubscriptions(data.value?.subscriptions ?? []))
const TONES: Record<string, Tone> = { none: 'neutral', trial: 'info', active: 'ok', past_due: 'warn', unpaid: 'danger', canceled: 'neutral' }
type Row = NonNullable<S['BillingOverview']['subscriptions']>[number]
const columns = computed(() => [
  { key: 'customerName', label: t('billing.customers.customer') },
  { key: 'subscriptionName', label: t('billing.customers.subscription') },
  { key: 'planName', label: t('billing.plan'), hideSmall: true },
  { key: 'amount', label: t('billing.price'), align: 'end' as const },
  { key: 'status', label: t('common.status') },
  { key: 'graceEndsAt', label: t('billing.grace_ends'), hideSmall: true },
  { key: 'open', label: '', align: 'end' as const },
])
const open = (r: Row) => `/billing?customerId=${r.customerId}`
</script>

<template>
  <LoadState :loading="loading" :error="error" :ready="!!data" @retry="reload">
    <div v-if="data" class="stack">
      <StepIntro :what="t('billing.customers.what')" :next="t('billing.customers.next')" />
      <Card v-if="late.length" :title="t('billing.customers.late_title')" tone="danger">
        <p class="muted small">{{ t('billing.customers.late_hint') }}</p>
        <ul class="late">
          <li v-for="r in late" :key="r.subscriptionId">
            <AlertTriangle :size="16" aria-hidden="true" />
            <span><strong>{{ r.customerName }}</strong> · {{ r.subscriptionName }} · {{ formatMoney(r.amount ?? null, r.currency) }}</span>
            <Badge :tone="TONES[r.status]">{{ r.suspendedForNonpayment ? t('billing.customers.suspended') : t(`billing.status.${r.status}`) }}</Badge>
            <span class="muted small">{{ r.graceEndsAt ? t('billing.customers.grace_until', { date: formatDate(r.graceEndsAt, 'short') }) : '' }}</span>
            <Button size="s" :to="open(r)" :icon="ExternalLink">{{ t('billing.customers.open') }}</Button>
          </li>
        </ul>
      </Card>
      <label class="check"><input v-model="onlyLate" type="checkbox" /> {{ t('billing.customers.only_late') }}</label>
      <FriendlyEmpty v-if="!rows.length" :icon="Users" :title="t('billing.customers.empty')" :text="t('billing.customers.empty_hint')" />
      <DataTable v-else :rows="rows" :columns="columns" :row-key="(r: Row) => r.subscriptionId" :caption="t('billing.customers.title')" :row-to="open">
        <template #cell-amount="{ row }">{{ formatMoney(row.amount ?? null, row.currency) }}<span v-if="row.interval" class="muted"> / {{ t(`billing.interval.${row.interval}`) }}</span></template>
        <template #cell-status="{ row }"><Badge :tone="TONES[row.status]">{{ t(`billing.status.${row.status}`) }}</Badge></template>
        <template #cell-graceEndsAt="{ row }">{{ row.graceEndsAt ? formatDate(row.graceEndsAt, 'short') : '–' }}</template>
        <template #cell-open="{ row }"><Button size="s" :to="open(row)" :icon="ExternalLink">{{ t('billing.customers.open') }}</Button></template>
      </DataTable>
    </div>
  </LoadState>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); }
.late { list-style: none; margin: var(--sp-3) 0 0; padding: 0; display: grid; gap: var(--sp-2); }
.late li { display: flex; gap: var(--sp-3); align-items: center; flex-wrap: wrap; }
.check { display: flex; gap: var(--sp-2); align-items: center; }
</style>
