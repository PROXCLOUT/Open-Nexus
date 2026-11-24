<script setup lang="ts">
import { computed } from 'vue'
import { useRoute } from 'vue-router'
import { useAuth } from '@/composables/useAuth'
import BillingOperator from './BillingOperator.vue'
import BillingCustomer from './BillingCustomer.vue'

/**
 * One route, two pages: operators manage the connector, customers see "Rechnungen und Zahlung".
 * An operator who opens a customer from the customer list (`?customerId=`) sees that customer's page (read only: operators never open payment pages).
 */
const { can } = useAuth()
const route = useRoute()
const customerView = computed(() => !can('billing.manage') || typeof route.query.customerId === 'string')
</script>

<template>
  <BillingCustomer v-if="customerView" />
  <BillingOperator v-else />
</template>
