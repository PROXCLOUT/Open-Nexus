<script setup lang="ts">
import { computed, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { CreditCard, ShoppingCart, FileText, Receipt, Hourglass } from 'lucide-vue-next'
import { api, unwrap, useLoad, query, errorMessage } from '@/composables/useApi'
import { useBillingCustomer } from '@/composables/useBillingCustomer'
import { useHostedSession } from '@/composables/useHostedSession'
import { useTable } from '@/composables/useTable'
import { useAuth } from '@/composables/useAuth'
import { formatDate } from '@/utils/format'
import { formatMoney, safeHttps } from '@/utils/money'
import PageHeader from '@/components/domain/PageHeader.vue'
import LoadState from '@/components/domain/LoadState.vue'
import ListView from '@/components/domain/ListView.vue'
import FriendlyEmpty from '@/components/customer/FriendlyEmpty.vue'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import FormDialog from '@/components/ui/FormDialog.vue'
import SelectField from '@/components/ui/SelectField.vue'
import TextField from '@/components/ui/TextField.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import CustomerAddressCard from '@/components/domain/CustomerAddressCard.vue'
import CustomerAddressDialog from '@/views/customers/CustomerAddressDialog.vue'
import type { S } from '@/api/types'

/** "Rechnungen und Zahlung" for customers: status in plain words, next invoice, hosted pages for paying, invoices. */
const { t } = useI18n()
const { simple, me } = useAuth()
const enabled = computed(() => !!me.value?.billingEnabled)
const { customerId, canCheckout } = useBillingCustomer()
const { busy, error: hostedError, openPortal, openCheckout } = useHostedSession(customerId)

const { data, loading, error, reload } = useLoad(() => (customerId.value && enabled.value
  ? unwrap(api.GET('/customers/{customerId}/billing', { params: { path: { customerId: customerId.value } } }))
  : Promise.resolve(undefined)))
// Own billing address and VAT ID (self-service): shown with the invoices, they print on them
const { data: profile, reload: reloadProfile } = useLoad(() => (customerId.value && enabled.value
  ? unwrap(api.GET('/customers/{customerId}', { params: { path: { customerId: customerId.value } } }))
  : Promise.resolve(undefined)))
const editingAddress = ref(false)
const table = useTable<S['Invoice']>((p) => (customerId.value && enabled.value ? unwrap(api.GET('/customers/{customerId}/invoices', { params: { path: { customerId: customerId.value }, query: query(p) } })) : Promise.resolve({ items: [], total: 0, page: 1, perPage: p.perPage })), { sort: '-issuedAt', perPage: 12 })

const TONES: Record<string, Tone> = { none: 'neutral', trial: 'info', active: 'ok', past_due: 'warn', unpaid: 'danger', canceled: 'neutral' }
const INV_TONES: Record<string, Tone> = { draft: 'neutral', open: 'warn', paid: 'ok', void: 'neutral', uncollectible: 'danger' }
const statusText = (s: string) => (simple.value ? t(`billing.status.${s}.simple`) : t(`billing.status.${s}`))

const columns = computed(() => [
  { key: 'number', label: t('invoice.number') },
  { key: 'issuedAt', label: t('invoice.date'), sortable: true },
  { key: 'total', label: t('invoice.total'), align: 'end' as const },
  { key: 'status', label: t('common.status') },
  { key: 'links', label: t('invoice.documents'), align: 'end' as const },
])

// Checkout: pick plan + interval, then go to the hosted page. The result is confirmed by webhook, never by the return.
const buying = ref(false)
const plans = ref<{ value: string; label: string }[]>([])
const form = ref({ planId: '', interval: 'month', subscriptionId: '', subscriptionName: '' })
const formError = ref('')
async function startBuy() {
  buying.value = true
  formError.value = ''
  try {
    const list = await unwrap(api.GET('/plans', { params: { query: query({ perPage: 100 }) } }))
    plans.value = list.items.map((p) => ({ value: p.id, label: p.name }))
  } catch (e) { formError.value = errorMessage(e) }
}
async function submitBuy() {
  const f = form.value
  await openCheckout({ planId: f.planId, interval: f.interval as 'month' | 'year', subscriptionId: f.subscriptionId || null, ...(f.subscriptionId ? {} : { subscriptionName: f.subscriptionName }) })
}
const existing = computed(() => (data.value?.subscriptions ?? []).map((s) => ({ value: s.subscriptionId, label: s.subscriptionName })))
</script>

<template>
  <PageHeader :title="t('billing.customer.title')" :subtitle="simple ? t('billing.customer.subtitle.simple') : t('billing.customer.subtitle')">
    <Button v-if="canCheckout" :icon="CreditCard" :busy="busy" @click="openPortal">{{ t('billing.manage_payment') }}</Button>
    <Button v-if="canCheckout" variant="primary" :icon="ShoppingCart" @click="startBuy">{{ t('billing.buy') }}</Button>
  </PageHeader>
  <div class="stack">
    <FriendlyEmpty v-if="!enabled" :icon="Receipt" :title="t('billing.off.title')" :text="t('billing.off.text')" />
    <LoadState v-else :loading="loading" :error="error" :ready="!!data || !customerId" @retry="reload">
      <FriendlyEmpty v-if="!customerId" :icon="Receipt" :title="t('billing.customer.none')" :text="t('billing.customer.none_hint')" />
      <template v-else-if="data">
        <p v-if="data.stale" class="muted" role="status">{{ t('billing.stale') }}</p>
        <FriendlyEmpty v-if="!data.subscriptions.length" :icon="Receipt" :title="t('billing.customer.empty')" :text="t('billing.customer.empty_hint')">
          <Button v-if="canCheckout" variant="primary" :icon="ShoppingCart" @click="startBuy">{{ t('billing.buy') }}</Button>
        </FriendlyEmpty>
        <div class="grid">
          <Card v-for="s in data.subscriptions" :key="s.subscriptionId" :title="s.subscriptionName">
            <template #actions><Badge :tone="TONES[s.status]">{{ t(`billing.status.${s.status}`) }}</Badge></template>
            <p class="lead">{{ statusText(s.status) }}</p>
            <dl class="facts small">
              <div v-if="s.planName"><dt>{{ t('billing.plan') }}</dt><dd>{{ s.planName }}<template v-if="s.interval"> · {{ t(`billing.interval.${s.interval}`) }}</template></dd></div>
              <div v-if="s.amount != null"><dt>{{ t('billing.price') }}</dt><dd>{{ formatMoney(s.amount, s.currency) }}</dd></div>
              <div v-if="s.nextInvoice"><dt>{{ t('billing.next_invoice') }}</dt><dd>{{ formatDate(s.nextInvoice.date, 'short') }} · {{ formatMoney(s.nextInvoice.amount, s.nextInvoice.currency) }}</dd></div>
              <div v-if="s.trialEndsAt"><dt>{{ t('billing.trial_ends') }}</dt><dd>{{ formatDate(s.trialEndsAt, 'short') }}</dd></div>
              <div v-if="s.graceEndsAt && (s.status === 'past_due' || s.status === 'unpaid')"><dt>{{ t('billing.grace_ends') }}</dt><dd>{{ formatDate(s.graceEndsAt, 'short') }}</dd></div>
              <div v-if="s.cancelAtPeriodEnd"><dt>{{ t('billing.cancel_at') }}</dt><dd>{{ formatDate(s.currentPeriodEnd, 'short') }}</dd></div>
            </dl>
            <p v-if="!simple" class="muted small">{{ t('billing.verified', { by: s.lastVerifiedBy ? t(`billing.verified_by.${s.lastVerifiedBy}`) : '–', date: formatDate(s.lastVerifiedAt) }) }}</p>
            <Button v-if="canCheckout && (s.status === 'past_due' || s.status === 'unpaid')" variant="primary" :icon="CreditCard" :busy="busy" @click="openPortal">{{ t('billing.update_payment') }}</Button>
          </Card>
          <Card v-if="data.paymentMethod" :title="t('billing.payment_method')">
            <p class="lead">{{ t('billing.card', { brand: data.paymentMethod.brand ?? '', last4: data.paymentMethod.last4 ?? '' }) }}</p>
            <p v-if="data.paymentMethod.expMonth" class="muted small">{{ t('billing.card_expires', { month: data.paymentMethod.expMonth, year: data.paymentMethod.expYear ?? '' }) }}</p>
            <p class="muted small">{{ t('billing.card_hosted') }}</p>
          </Card>
          <CustomerAddressCard v-if="profile" :customer="profile" :can-edit="profile.permissions.includes('customer.update')" :sync="data.profileSync" @edit="editingAddress = true" />
          <Card v-if="data.pendingCheckout && data.pendingCheckout.status !== 'completed'" :title="t('billing.pending.title')">
            <p class="lead"><Hourglass :size="16" aria-hidden="true" /> {{ t('billing.pending.text') }}</p>
            <Button :to="`/billing/return?customerId=${customerId}`">{{ t('billing.pending.check') }}</Button>
          </Card>
        </div>
        <section v-if="data.storeItems?.length" class="store-items" :aria-label="t('billing.store_items.title')">
          <h2 class="h">{{ t('billing.store_items.title') }}</h2>
          <p class="muted small">{{ t('billing.store_items.intro') }}</p>
          <ul class="plain">
            <li v-for="c in data.storeItems" :key="c.chargeId"><strong>{{ c.name }}</strong> <span class="muted">{{ t(`store.price.${c.interval}`, { amount: formatMoney(c.amount, c.currency) }) }}</span></li>
          </ul>
        </section>
        <h2 class="h">{{ t('billing.invoices') }}</h2>
        <ListView
          :table="table" :columns="columns" :row-key="(i) => i.id" :caption="t('billing.invoices')" :empty-title="t('billing.invoices_empty')" :empty-text="t('billing.invoices_empty_hint')" :empty-icon="FileText" :searchable="false"
        >
          <template #cell-number="{ row }">{{ row.number ?? row.id }}</template>
          <template #cell-issuedAt="{ row }">{{ formatDate(row.issuedAt, 'short') }}</template>
          <template #cell-total="{ row }">{{ formatMoney(row.total, row.currency) }}</template>
          <template #cell-status="{ row }"><Badge :tone="INV_TONES[row.status]">{{ t(`billing.invoice_status.${row.status}`) }}</Badge></template>
          <template #cell-links="{ row }">
            <a v-if="safeHttps(row.pdfUrl)" :href="safeHttps(row.pdfUrl)" target="_blank" rel="noopener noreferrer">{{ t('invoice.pdf') }}</a>
            <a v-if="safeHttps(row.hostedInvoiceUrl)" :href="safeHttps(row.hostedInvoiceUrl)" target="_blank" rel="noopener noreferrer" class="gap">{{ t('invoice.online') }}</a>
          </template>
        </ListView>
      </template>
    </LoadState>
  </div>

  <CustomerAddressDialog v-if="editingAddress && profile" :customer="profile" @close="editingAddress = false" @saved="reloadProfile(); reload()" />
  <FormDialog v-if="buying" :title="t('billing.buy_title')" :submit-label="t('billing.buy_go')" :error="formError || hostedError" :busy="busy" :disabled="!form.planId" @close="buying = false" @submit="submitBuy">
    <StepIntro :what="simple ? t('billing.buy_intro.simple') : t('billing.buy_intro')" :next="t('billing.buy_next')" />
    <SelectField
      v-model="form.planId" :label="t('billing.buy_plan')" :options="plans" :empty="t('bulk.choose')" required :hint="t('billing.buy_plan_hint')" :help="t('billing.buy_plan_help')" :example="t('billing.buy_plan_example')"
    />
    <SelectField
      v-model="form.interval" :label="t('billing.buy_interval')" :options="[{ value: 'month', label: t('billing.interval.month') }, { value: 'year', label: t('billing.interval.year') }]"
      :hint="t('billing.buy_interval_hint')" :help="t('billing.buy_interval_help')" :example="t('billing.buy_interval_example')"
    />
    <SelectField
      v-model="form.subscriptionId" :label="t('billing.buy_target')" :options="existing" :empty="t('billing.buy_target_new')" :hint="t('billing.buy_target_hint')" :help="t('billing.buy_target_help')" :example="t('billing.buy_target_example')"
    />
    <TextField
      v-if="!form.subscriptionId" v-model="form.subscriptionName" :label="t('billing.buy_name')" required :min="2" :hint="t('billing.buy_name_hint')" :help="t('billing.buy_name_help')" :example="t('billing.buy_name_example')"
    />
  </FormDialog>
</template>

<style scoped>
.stack { display: grid; gap: var(--sp-4); }
.grid { display: grid; gap: var(--sp-4); grid-template-columns: repeat(auto-fit, minmax(min(100%, 22rem), 1fr)); align-items: start; }
.lead { margin: 0 0 var(--sp-3); font-size: var(--fs-l); display: flex; gap: var(--sp-2); align-items: center; }
.facts { display: grid; gap: var(--sp-2); margin: 0 0 var(--sp-3); }
.facts div { display: flex; justify-content: space-between; gap: var(--sp-3); border-bottom: 1px solid var(--border); padding-bottom: var(--sp-1); }
.facts dt { color: var(--text-2); } .facts dd { margin: 0; font-weight: 600; text-align: right; }
.h { font-size: var(--fs-l); margin-top: var(--sp-3); }
.store-items ul { display: grid; gap: var(--sp-2); }
.gap { margin-left: var(--sp-3); }
</style>
