<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { useI18n } from 'vue-i18n'
import { Download } from 'lucide-vue-next'
import { api, errorMessage, query, unwrap } from '@/composables/useApi'
import { useJobAction } from '@/composables/useJobAction'
import { zoneStatusTone } from '@/utils/dnsmanage'
import Dialog from '@/components/ui/Dialog.vue'
import Badge from '@/components/ui/Badge.vue'
import Button from '@/components/ui/Button.vue'
import DataTable from '@/components/ui/DataTable.vue'
import SelectField from '@/components/ui/SelectField.vue'
import Skeleton from '@/components/ui/Skeleton.vue'
import StepIntro from '@/components/ui/StepIntro.vue'
import type { S } from '@/api/types'

/** Zones of a Cloudflare account (read live) and taking one over into a subscription: its records become "extern", nothing is written to Cloudflare. */
const props = defineProps<{ provider: S['DnsProvider'] }>()
const emit = defineEmits<{ close: []; imported: [] }>()
const { t } = useI18n()
const { run } = useJobAction()

const zones = ref<S['DnsProviderZone'][]>([])
const subscriptions = ref<{ value: string; label: string }[]>([])
const subscriptionId = ref('')
const loading = ref(true)
const error = ref('')
const busy = ref<string | null>(null)

onMounted(async () => {
  try {
    const [z, s] = await Promise.all([unwrap(api.GET('/dns/providers/{dnsProviderId}/zones', { params: { path: { dnsProviderId: props.provider.id } } })), unwrap(api.GET('/subscriptions', { params: { query: query({ perPage: 100 }) } }))])
    zones.value = z.items
    subscriptions.value = s.items.map((x) => ({ value: x.id, label: x.name }))
    subscriptionId.value = subscriptions.value[0]?.value ?? ''
  } catch (e) { error.value = errorMessage(e) } finally { loading.value = false }
})

async function take(z: S['DnsProviderZone']) {
  busy.value = z.providerZoneId
  await run(() => unwrap(api.POST('/dns/providers/{dnsProviderId}/zones', { params: { path: { dnsProviderId: props.provider.id } }, body: { providerZoneId: z.providerZoneId, subscriptionId: subscriptionId.value } })), t('dnsx.imp.done'), () => { emit('imported'); emit('close') })
  busy.value = null
}
const cols = computed(() => [{ key: 'name', label: t('dnsx.imp.col.name') }, { key: 'status', label: t('dnsx.imp.col.status') }, { key: 'actions', label: '', align: 'end' as const }])
</script>

<template>
  <Dialog :title="t('dnsx.imp.title', { name: provider.name })" size="l" @close="emit('close')">
    <StepIntro :what="t('dnsx.imp.what')" :next="t('dnsx.imp.next')" />
    <Skeleton v-if="loading" :lines="4" />
    <p v-if="error" class="err" role="alert">{{ error }}</p>
    <template v-if="!loading && !error">
      <SelectField v-model="subscriptionId" required :label="t('dnsx.imp.subscription')" :options="subscriptions" :hint="t('dnsx.imp.subscription_hint')" :help="t('dnsx.imp.subscription_help')" />
      <DataTable v-if="zones.length" :rows="zones" :columns="cols" :row-key="(r) => r.providerZoneId" :caption="t('dnsx.imp.title', { name: provider.name })">
        <template #cell-name="{ row }"><code>{{ row.name }}</code></template>
        <template #cell-status="{ row }">
          <Badge :tone="zoneStatusTone(row.status)">{{ t(`dns.provider.zone_status.${row.status}`) }}</Badge>
          <Badge v-if="row.imported" tone="info">{{ t('dnsx.imp.imported') }}</Badge>
        </template>
        <template #cell-actions="{ row }"><Button v-if="!row.imported" size="s" :icon="Download" :busy="busy === row.providerZoneId" :disabled="!subscriptionId" @click="take(row)">{{ t('dnsx.imp.take') }}</Button></template>
      </DataTable>
      <p v-else class="muted">{{ t('dnsx.imp.none') }}</p>
    </template>
  </Dialog>
</template>

<style scoped>
.err { color: var(--danger); }
</style>
