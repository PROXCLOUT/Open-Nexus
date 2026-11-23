<script setup lang="ts">
import { useAuth } from '@/composables/useAuth'
import DomainsView from '@/views/domains/DomainsView.vue'
import DomainsHome from './DomainsHome.vue'

/** Customers get the card list and connect flow, technical users the full table. */
const { simple } = useAuth()
</script>

<template>
  <DomainsHome v-if="simple" />
  <DomainsView v-else />
</template>
