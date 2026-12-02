<script setup lang="ts">
import { computed } from 'vue'
import { useI18n } from 'vue-i18n'
import { MapPin, Pencil } from 'lucide-vue-next'
import Card from '@/components/ui/Card.vue'
import Button from '@/components/ui/Button.vue'
import Badge, { type Tone } from '@/components/ui/Badge.vue'
import { addressLines, hasProfile } from '@/utils/customerProfile'
import { formatDate } from '@/utils/format'
import type { Customer, S } from '@/api/types'

/** Billing address, VAT ID and billing e-mail of a customer; with the state of the last transfer to the billing provider when there is one. */
const props = defineProps<{ customer: Customer; canEdit: boolean; sync?: S['CustomerBilling']['profileSync'] }>()
defineEmits<{ edit: [] }>()
const { t, te, locale } = useI18n()
const lines = computed(() => addressLines(props.customer, locale.value))
const TONES: Record<string, Tone> = { pending: 'info', ok: 'ok', failed: 'warn' }
const reason = computed(() => (props.sync?.errorCode && te(props.sync.errorCode) ? t(props.sync.errorCode) : ''))
</script>

<template>
  <Card :title="t('customers.address_card')">
    <template v-if="canEdit" #actions><Button size="s" variant="ghost" :icon="Pencil" @click="$emit('edit')">{{ t('common.edit') }}</Button></template>
    <template v-if="hasProfile(customer)">
      <address class="lines"><span v-for="(l, i) in lines" :key="i">{{ l }}</span></address>
      <dl class="kv">
        <template v-if="customer.vatId"><dt>{{ t('customers.vat_id') }}</dt><dd class="mono">{{ customer.vatId }}</dd></template>
        <template v-if="customer.billingEmail"><dt>{{ t('customers.billing_email') }}</dt><dd>{{ customer.billingEmail }}</dd></template>
      </dl>
    </template>
    <p v-else class="muted"><MapPin :size="16" aria-hidden="true" /> {{ t('customers.address_empty') }}</p>
    <p v-if="sync" class="sync muted small">
      <Badge :tone="TONES[sync.state]">{{ t(`billing.profile_sync.${sync.state}`) }}</Badge>
      <span v-if="sync.state === 'failed'">{{ t('billing.profile_sync.failed_text', { reason }) }}</span>
      <span v-else-if="sync.syncedAt">{{ t('billing.profile_sync.last', { date: formatDate(sync.syncedAt) }) }}</span>
    </p>
  </Card>
</template>

<style scoped>
.lines { display: grid; font-style: normal; gap: 0.125rem; margin-bottom: var(--sp-3); }
.sync { display: flex; align-items: center; gap: var(--sp-2); flex-wrap: wrap; margin: var(--sp-3) 0 0; }
</style>
