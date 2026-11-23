<script setup lang="ts">
import { useAuth } from '@/composables/useAuth'
import BillingOperator from './BillingOperator.vue'
import BillingCustomer from './BillingCustomer.vue'

/** One route, two pages: operators manage the connector, customers see "Rechnungen und Zahlung". */
const { can } = useAuth()
</script>

<template>
  <BillingOperator v-if="can('billing.manage')" />
  <BillingCustomer v-else />
</template>
