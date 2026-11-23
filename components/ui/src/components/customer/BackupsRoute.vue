<script setup lang="ts">
import { useAuth } from '@/composables/useAuth'
import BackupsView from '@/views/backups/BackupsView.vue'
import BackupsHome from './BackupsHome.vue'

/** Customers get the time-travel page, technical users the full backup list. */
const { simple } = useAuth()
</script>

<template>
  <BackupsHome v-if="simple" />
  <BackupsView v-else />
</template>
