<script setup lang="ts">
import { useAuth } from '@/composables/useAuth'
import OverviewView from '@/views/OverviewView.vue'
import CustomerOverview from './CustomerOverview.vue'

/** Home: plain-language start page for customers (simple mode, no operator rights), the full overview for everyone else. */
const { simple, isOperator } = useAuth()
</script>

<template>
  <CustomerOverview v-if="simple && !isOperator" />
  <OverviewView v-else />
</template>
