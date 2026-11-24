<script setup lang="ts">
import { onMounted, ref } from 'vue'
import { api, unwrap, query } from '@/composables/useApi'
import { useAuth } from '@/composables/useAuth'
import DnsRecordsPanel from './DnsRecordsPanel.vue'
import DnsManualGuide from './DnsManualGuide.vue'
import DnsCreateZoneDialog from './DnsCreateZoneDialog.vue'
import type { Domain } from '@/api/types'

/** DNS of one domain: its zone's records when `dnsZoneId` is set, otherwise the guide for the registrar and "DNS hier verwalten". */
defineProps<{ domain: Domain }>()
const emit = defineEmits<{ changed: [] }>()
const { can, simple, isOperator } = useAuth()

const creating = ref(false)
// Operators know whether a DNS provider (other than "manual") exists; customers cannot list providers and are told by the API.
const providerKnown = ref(!isOperator.value)
const hasProvider = ref(true)
onMounted(async () => {
  if (!isOperator.value) return
  try {
    const res = await unwrap(api.GET('/dns/providers', { params: { query: query({ perPage: 50 }) } }))
    hasProvider.value = res.items.some((p) => p.type !== 'manual')
  } catch { hasProvider.value = true }
  providerKnown.value = true
})
</script>

<template>
  <DnsRecordsPanel v-if="domain.dnsZoneId" :zone-id="domain.dnsZoneId" @changed="emit('changed')" />
  <DnsManualGuide v-else :domain="domain" :simple="simple" :can-create-zone="can('dns.manage') && hasProvider && providerKnown" :no-provider="providerKnown && !hasProvider" @manage="creating = true" />
  <!-- outside the v-if: stays open (name servers to set at the registrar) while the domain reloads and switches to the records -->
  <DnsCreateZoneDialog v-if="creating" :domain="domain" :simple="simple" @close="creating = false" @created="emit('changed')" />
</template>
