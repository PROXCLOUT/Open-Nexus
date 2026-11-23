<script setup lang="ts">
import { useAuth } from '@/composables/useAuth'
import NewServiceView from '@/views/services/NewServiceView.vue'
import NewServiceWizard from './NewServiceWizard.vue'

/** Customers get the three-step website wizard, technical users the full service assistant. */
const { simple } = useAuth()
</script>

<template>
  <NewServiceWizard v-if="simple" />
  <NewServiceView v-else />
</template>
