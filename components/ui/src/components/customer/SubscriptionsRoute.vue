<script setup lang="ts">
import { useAuth } from '@/composables/useAuth'
import SubscriptionsView from '@/views/subscriptions/SubscriptionsView.vue'
import SubscriptionsHome from './SubscriptionsHome.vue'

/** Customers get package cards, technical users the full table. */
const { simple } = useAuth()
</script>

<template>
  <SubscriptionsHome v-if="simple" />
  <SubscriptionsView v-else />
</template>
