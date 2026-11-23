<script setup lang="ts">
import { useAuth } from '@/composables/useAuth'
import HelpView from '@/views/help/HelpView.vue'
import HelpHome from './HelpHome.vue'

/** Customers get the guided help request, operators and technical users the full view. */
const { simple, can } = useAuth()
</script>

<template>
  <HelpHome v-if="simple && !can('help.manage')" />
  <HelpView v-else />
</template>
