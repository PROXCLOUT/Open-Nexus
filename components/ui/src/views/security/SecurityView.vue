<script setup lang="ts">
import { defineAsyncComponent } from 'vue'
import { useAuth } from '@/composables/useAuth'

/** Router entry: operators with `security.read` get the security center, everybody else the security page of their own account. */
const { can } = useAuth()
const SecurityCenter = defineAsyncComponent(() => import('./SecurityCenter.vue'))
const CustomerSecurity = defineAsyncComponent(() => import('./account/CustomerSecurity.vue'))
</script>

<template>
  <SecurityCenter v-if="can('security.read') && can('system.read')" />
  <CustomerSecurity v-else />
</template>
