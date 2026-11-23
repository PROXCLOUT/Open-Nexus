<script setup lang="ts">
import { useAuth } from '@/composables/useAuth'
import ServicesView from '@/views/services/ServicesView.vue'
import ServicesHome from './ServicesHome.vue'

/** Customers get website cards, technical users the full table. */
const { simple } = useAuth()
</script>

<template>
  <ServicesHome v-if="simple" />
  <ServicesView v-else />
</template>
